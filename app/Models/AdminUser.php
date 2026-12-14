<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Filament\Models\Contracts\HasName;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Traits\HasRoles;

class AdminUser extends Authenticatable implements FilamentUser, HasName
{
    use Notifiable;
    use SoftDeletes;
    use HasRoles;

    private array $managedDownlineUserIdsCache = [];

    protected $table = 'admin_users';

    protected $guard_name = 'admin';

    protected $fillable = [
        'username',
        'password',
        'role',
        'managed_user_id',
        'whatsapp',
        'status',
        'last_login_at',
        'last_login_ip',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'last_login_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function getFilamentName(): string
    {
        return $this->username;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->status === 'active';
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole('super_admin');
    }

    public function isSupport(): bool
    {
        return $this->hasRole('Support') || $this->hasRole('support');
    }

    public function canManageTeamTransfer(string $permission): bool
    {
        return $this->status === 'active'
            && ($this->isSuperAdmin() || (! $this->isSupport() && $this->can($permission)));
    }

    public function canEditSupportWhatsApp(?self $target): bool
    {
        return $this->canManageTeamTransfer('Execute:TeamTransfer')
            && ($this->isSuperAdmin() || ($target?->isSupport() && ! $target->isSuperAdmin()
                && $this->can('Update:AdminUser')));
    }

    public function managedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'managed_user_id');
    }

    public function hasDownlineRestriction(): bool
    {
        return $this->isSupport() && filled($this->managed_user_id);
    }

    public function hasTransferredTeam(): bool
    {
        return DB::table('team_transfers')->where('source_admin_id', $this->id)->exists();
    }

    public function teamBindingLocked(): bool
    {
        return $this->hasTransferredTeam()
            || TeamAssignment::where('admin_id', $this->id)->where('is_current', true)->exists();
    }

    public function managedDownlineUserIds(?int $maxDepth = null, bool $lock = false): array
    {
        if (! $this->hasDownlineRestriction()) {
            return [];
        }

        $cacheKey = $this->managed_user_id.':'.($maxDepth === null ? 'all' : $maxDepth);

        if (! $lock && array_key_exists($cacheKey, $this->managedDownlineUserIdsCache)) {
            return $this->managedDownlineUserIdsCache[$cacheKey];
        }

        $result = [];
        $parentIds = [(int) $this->managed_user_id];
        $depth = 1;

        while ($parentIds !== []) {
            if ($maxDepth !== null && $depth > $maxDepth) {
                break;
            }

            $childIds = User::query()
                ->whereIn('referrer_id', $parentIds)
                ->when($lock, fn ($query) => $query->lockForUpdate())
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $childIds = array_diff($childIds, $result, [(int) $this->managed_user_id]);

            if ($childIds === []) {
                break;
            }

            array_push($result, ...array_values($childIds));
            $parentIds = $childIds;
            $depth++;
        }

        // Management follows individual assignments. Referral ancestry stays intact.
        $overrides = TeamAssignment::query()->where('is_current', true)
            ->where(fn ($q) => $q->whereIn('user_id', $result)->orWhere('admin_id', $this->id))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['user_id', 'admin_id']);
        $assigned = $overrides->where('admin_id', $this->id)->pluck('user_id')->all();

        return $this->managedDownlineUserIdsCache[$cacheKey] = array_merge(
            array_diff($result, $overrides->pluck('user_id')->all()), $assigned,
        );
    }

    public function canAccessUserRecord(User $user): bool
    {
        if (! $this->hasDownlineRestriction()) {
            return true;
        }

        return in_array((int) $user->id, $this->managedDownlineUserIds(), true);
    }
}
