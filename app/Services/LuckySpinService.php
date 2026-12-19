<?php

namespace App\Services;

use App\Models\AdminTopUp;
use App\Models\LuckySpinDraw;
use App\Models\PurchaseCoupon;
use App\Models\RechargeRequest;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Settings\LuckySpinSettings;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class LuckySpinService
{
    public function __construct(private readonly WalletService $walletService) {}

    // The original approved records include late launches and exclude reversed approvals.
    public function deposits(array $settings, ?int $userId = null): Builder
    {
        $start = Carbon::parse($settings['starts_at'], LuckySpinSettings::TIMEZONE)->timezone(config('app.timezone'));
        $end = Carbon::parse($settings['ends_at'], LuckySpinSettings::TIMEZONE)->addMinute()->timezone(config('app.timezone'));
        $now = now();
        $approved = RechargeRequest::where('status', 'approved')->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->whereBetween('reviewed_at', [$start, $now])->where('reviewed_at', '<', $end)
            ->selectRaw("id, user_id, amount, reviewed_at as paid_at, 'recharge' as source");
        $manual = AdminTopUp::where('status', 'completed')->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->where('wallet_type', Wallet::TYPE_RECHARGE)->where('counts_as_recharge', true)
            ->whereBetween('created_at', [$start, $now])->where('created_at', '<', $end)
            ->selectRaw("id, user_id, amount, created_at as paid_at, 'admin' as source");

        return DB::query()->fromSub($approved->unionAll($manual), 'deposits');
    }

    public function progress(User $user, array $settings): array
    {
        if ($user->is_virtual) {
            return ['remaining' => null, 'total' => null, 'next' => null];
        }
        $total = (int) round($this->deposits($settings, $user->id)->sum('amount') * 100);
        $threshold = $settings['threshold'] * 100;
        $used = LuckySpinDraw::where('user_id', $user->id)->where('is_virtual', false)->count();

        return [
            'remaining' => max(0, intdiv($total, $threshold) - $used),
            'total' => $total / 100,
            'next' => ((max($used, intdiv($total, $threshold)) + 1) * $threshold - $total) / 100,
        ];
    }

    public function draw(User $user, string $requestId): LuckySpinDraw
    {
        return DB::transaction(function () use ($user, $requestId): LuckySpinDraw {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = LuckySpinDraw::where('user_id', $user->id)->where('request_id', $requestId)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            // Serialize inventory checks and settings edits, including the last item in a slot.
            $settings = LuckySpinSettings::read(lock: true);
            if (! LuckySpinSettings::active($settings)) {
                throw new DomainException(__('lucky_spin.closed'));
            }
            if ($this->progress($user, $settings)['remaining'] === 0) {
                throw new DomainException(__('lucky_spin.no_spins'));
            }

            $prizes = $settings['prizes'];
            $used = !$user->is_virtual && collect($prizes)->whereNotNull('stock')->isNotEmpty()
                ? LuckySpinDraw::where('is_virtual', false)->selectRaw('slot, count(*) as sold')->groupBy('slot')->pluck('sold', 'slot')
                : [];
            $weights = [];
            foreach ($prizes as $slot => $prize) {
                if ($prize['percent'] > 0 && ($user->is_virtual || $prize['stock'] === null || ($used[$slot] ?? 0) < $prize['stock'])) {
                    $weights[$slot] = (int) round($prize['percent'] * 100);
                }
            }
            if (!$weights) {
                throw new DomainException(__('lucky_spin.sold_out'));
            }

            $ticket = random_int(1, array_sum($weights));
            foreach ($weights as $slot => $weight) {
                $ticket -= $weight;
                if ($ticket <= 0) {
                    break;
                }
            }
            $prize = $prizes[$slot];
            unset($prize['percent'], $prize['stock']);
            $draw = LuckySpinDraw::create([
                'user_id' => $user->id, 'request_id' => $requestId, 'slot' => $slot,
                'prize' => $prize, 'is_virtual' => $user->is_virtual,
            ]);
            if (!$user->is_virtual && $prize['type'] === 'cash') {
                $this->walletService->credit($user, Wallet::TYPE_WITHDRAWABLE, 'lucky_spin', $prize['value'], $draw, 'Lucky Spin');
            } elseif (!$user->is_virtual && $prize['type'] === 'coupon') {
                PurchaseCoupon::create([
                    'user_id' => $user->id, 'lucky_spin_draw_id' => $draw->id, 'discount_percent' => $prize['value'],
                ]);
            }

            return $draw;
        }, 3);
    }
}
