<?php

namespace App\Services;

use App\Models\AdminUser;
use App\Models\SvipPurchase;
use App\Models\TeamAssignment;
use App\Models\User;
use App\Models\UserProduct;
use App\Support\WhatsAppContacts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class TeamTransferService
{
    public static function registrationReferrer(string $code, bool $lock = false): User
    {
        $user = User::where('referral_code', $code)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (! $user || DB::table('team_transfers')->where('source_user_id', $user->id)->exists()
            || ($user->team_paused_at && ! $user->teamAssignment?->admin_id)) {
            throw ValidationException::withMessages(['referral_code' => __('transfer.invite_disabled')]);
        }

        return $user;
    }

    public static function inheritAssignment(User $user, User $referrer): void
    {
        $assignment = $referrer->teamAssignment;
        if ($assignment?->admin_id) {
            TeamAssignment::create($assignment->only(['team_transfer_id', 'original_root_id', 'admin_id', 'commission_user_id'])
                + ['user_id' => $user->id, 'assigned_at' => now(), 'restored_at' => now()]);
        }
    }

    public function recipients(?AdminUser $source = null): array
    {
        return AdminUser::where('status', 'active')->whereNotNull('managed_user_id')
            ->with(['roles', 'managedUser'])->orderBy('username')->get()
            ->filter(fn ($admin) => $this->eligible($admin) && $admin->managed_user_id !== $source?->managed_user_id)
            ->mapWithKeys(fn ($admin) => [$admin->id => $this->recipientLabel($admin)])
            ->all();
    }

    private function recipientLabel(AdminUser $admin): string
    {
        return $admin->username.' · '.$admin->managedUser->username;
    }

    private function eligible(AdminUser $admin): bool
    {
        return $admin->status === 'active' && $admin->isSupport() && ! $admin->isSuperAdmin()
            && $admin->managedUser && $admin->managedUser->status !== 'suspended'
            && ! $admin->managedUser->team_paused_at && ! $admin->hasTransferredTeam()
            && ! empty(WhatsAppContacts::parse($admin->whatsapp));
    }

    public function preview(AdminUser $actor, AdminUser $source, array $targets): array
    {
        $plan = $this->plan($actor, $source, $targets, false);

        return array_intersect_key($plan, array_flip(['labels', 'distribution', 'manual', 'excluded', 'signature']));
    }

    private function plan(AdminUser $actor, AdminUser $source, array $targets, bool $lock): array
    {
        $targets = array_map('intval', array_values($targets));
        sort($targets);
        $admins = AdminUser::whereKey([$actor->id, $source->id, ...$targets])->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->with(['roles', 'managedUser' => fn ($q) => $q->when($lock, fn ($q) => $q->lockForUpdate())])
            ->get()->keyBy('id');
        if (! $admins->pull($actor->id)?->canManageTeamTransfer('Execute:TeamTransfer')) {
            throw new AuthorizationException;
        }
        $source = $admins->pull($source->id);
        if (! $source?->hasDownlineRestriction() || $source->isSuperAdmin() || ! $source->managedUser
            || AdminUser::where('managed_user_id', $source->managed_user_id)->whereKeyNot($source->id)->exists()
            || DB::table('team_transfers')->where('source_admin_id', $source->id)->orWhere('source_user_id', $source->managed_user_id)->exists()) {
            throw ValidationException::withMessages(['source' => __('transfer.invalid_source')]);
        }
        if (! $targets || count($admins) !== count($targets) || ! $admins->every(fn ($admin) => $this->eligible($admin))
            || $admins->pluck('managed_user_id')->push($source->managed_user_id)->unique()->count() !== count($targets) + 1) {
            throw ValidationException::withMessages(['targets' => __('transfer.invalid_target')]);
        }

        $ids = $source->managedDownlineUserIds(lock: $lock);
        if (! $ids || $admins->pluck('managed_user_id')->intersect($ids)->isNotEmpty()
            || AdminUser::whereIn('managed_user_id', $ids)->exists()) {
            throw ValidationException::withMessages(['source' => __('transfer.invalid_source')]);
        }
        $members = User::whereKey($ids)->orderBy('id')
            ->with(['teamAssignment' => fn ($q) => $q->when($lock, fn ($q) => $q->lockForUpdate())])
            ->when($lock, fn ($q) => $q->lockForUpdate())->get(['id', 'is_virtual', 'status']);
        $products = UserProduct::whereIn('user_id', $ids)->where('status', 'active')
            ->when($lock, fn ($q) => $q->lockForUpdate())->pluck('user_id')->flip();
        $distribution = array_fill_keys($targets, 0);
        $rows = [];
        $auto = $manual = $excluded = 0;
        foreach ($members as $member) {
            if ($member->is_virtual || $member->status === 'suspended') {
                $excluded++;

                continue;
            }
            $admin = null;
            if ($member->isActive() && $products->has($member->id)) {
                $admin = $admins[$targets[$auto++ % count($targets)]];
                $distribution[$admin->id]++;
            } else {
                $manual++;
            }
            $rows[$member->id] = [
                'user_id' => $member->id,
                'original_root_id' => $member->teamAssignment?->original_root_id ?? $source->managed_user_id,
                'admin_id' => $admin?->id,
                'commission_user_id' => $admin?->managed_user_id,
            ];
        }
        if (! $rows) {
            throw ValidationException::withMessages(['source' => __('transfer.invalid_source')]);
        }
        $labels = $admins->map(fn ($admin) => $this->recipientLabel($admin))->all();
        $signature = hash_hmac('sha256', json_encode([
            $actor->id, $source->id, $source->managed_user_id, $labels, $admins->pluck('whatsapp', 'id'), $rows, $excluded,
        ], JSON_THROW_ON_ERROR), config('app.key'));

        return compact('source', 'rows', 'labels', 'distribution', 'manual', 'excluded', 'signature');
    }

    public function execute(AdminUser $actor, AdminUser $source, array $targets, string $signature): void
    {
        DB::transaction(function () use ($actor, $source, $targets, $signature) {
            $plan = $this->plan($actor, $source, $targets, true);
            if (! hash_equals($plan['signature'], $signature)) {
                throw ValidationException::withMessages(['targets' => __('transfer.changed')]);
            }
            $source = $plan['source'];
            $now = now();
            $batch = DB::table('team_transfers')->insertGetId([
                'source_admin_id' => $source->id, 'source_user_id' => $source->managed_user_id,
                'created_by' => $actor->id, 'distribution' => json_encode($plan['distribution'], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach (array_chunk($plan['rows'], 200) as $chunk) {
                $ids = array_column($chunk, 'user_id');
                TeamAssignment::whereIn('user_id', $ids)->where('is_current', true)->update(['is_current' => null]);
                TeamAssignment::insert(array_map(fn ($row) => $row + [
                    'team_transfer_id' => $batch,
                    'assigned_at' => $row['admin_id'] ? $now : null,
                    'assigned_by' => $row['admin_id'] ? $actor->id : null,
                    'created_at' => $now, 'updated_at' => $now,
                ], $chunk));
                User::whereKey($ids)->whereNull('team_paused_at')->update(['remember_token' => null, 'team_paused_at' => $now]);
                PersonalAccessToken::where('tokenable_type', (new User)->getMorphClass())->whereIn('tokenable_id', $ids)->delete();
            }
            $source->forceFill(['status' => 'inactive', 'remember_token' => null])->save();
            $source->managedUser->update(['status' => 'suspended']);
        }, 3);
    }

    public function assign(AdminUser $actor, User $member, int $target): void
    {
        DB::transaction(function () use ($actor, $member, $target) {
            if (! $actor->fresh()?->canManageTeamTransfer('AssignSupport:TeamTransfer')) {
                throw new AuthorizationException;
            }
            $admin = AdminUser::lockForUpdate()->findOrFail($target);
            $member = User::lockForUpdate()->findOrFail($member->id);
            $row = $member->teamAssignment()->lockForUpdate()->firstOrFail();
            if (! $this->eligible($admin) || $admin->managed_user_id == $row->original_root_id
                || ! $member->team_paused_at || $row->admin_id || $member->status === 'suspended' || $member->is_virtual) {
                throw ValidationException::withMessages(['target' => __('transfer.invalid_target')]);
            }
            $row->update(['admin_id' => $admin->id, 'commission_user_id' => $admin->managed_user_id,
                'assigned_by' => $actor->id, 'assigned_at' => now()]);
        }, 3);
    }

    public function restore(AdminUser $actor, User $member): void
    {
        DB::transaction(function () use ($actor, $member) {
            $actor = AdminUser::lockForUpdate()->findOrFail($actor->id);
            $member = User::lockForUpdate()->findOrFail($member->id);
            $row = $member->teamAssignment()->lockForUpdate()->firstOrFail();
            if (! $row->canRestore($actor) || ! $member->team_paused_at || $member->status === 'suspended') {
                throw new AuthorizationException;
            }
            $now = now();
            $start = $member->team_paused_at;
            $seconds = max(0, $now->timestamp - $start->timestamp);
            foreach ($member->activeProducts()->lockForUpdate()->get() as $product) {
                $expiry = $product->effectiveExpiresAt();
                if ($expiry->lte($start) || $product->purchased_at->gt($start)) {
                    continue;
                }
                if ($product->effectiveClaimIntervalHours() === 24) {
                    // Only close periods that had already ended before the pause.
                    $product->advanceMissedDailyClaims($start);
                    $product->next_claim_at = $product->next_claim_at?->copy()->addSeconds($seconds);
                    $product->expires_at = $expiry->addSeconds($seconds);
                    $product->startHandoverClaimWindow($now);
                    $product->save();

                    continue;
                }
                $next = $product->next_claim_at?->copy()->addSeconds($seconds);
                // A daily slot already due when paused must survive a midnight crossing.
                if ($next && ! $product->isHourlyClaimProduct() && $product->next_claim_at->isSameDay($start) && $next->lt($now->copy()->startOfDay())) {
                    $next = $now->copy()->startOfDay();
                }
                $product->update(['next_claim_at' => $next, 'expires_at' => $expiry->addSeconds($seconds)]);
            }
            foreach ($member->svipPurchases()->where('status', SvipPurchase::STATUS_ACTIVE)
                ->where('expires_at', '>', $start)->lockForUpdate()->get() as $svip) {
                $svip->update(['expires_at' => $svip->expires_at->addSeconds($seconds)]);
            }
            $row->update(['restored_at' => $now, 'restored_by' => $actor->id]);
            $member->forceFill(['team_paused_at' => null])->save();
        }, 3);
    }
}
