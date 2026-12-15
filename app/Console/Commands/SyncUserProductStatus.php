<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserProduct;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncUserProductStatus extends Command
{
    protected $signature = 'products:sync-status {--handover-only : Only process elapsed 24-hour handover windows}';

    protected $description = 'Expire completed products and mark missed daily income days.';

    public function handle(): int
    {
        $now = now();
        $handoverOnly = $this->option('handover-only');

        UserProduct::query()
            ->where('status', 'active')
            ->whereHas('user', fn ($user) => $user->whereNull('team_paused_at'))
            ->where(function ($query) use ($now, $handoverOnly) {
                $query->where('handover_claim_window', true)
                    ->where('next_claim_at', '<=', $now->copy()->subHours(24));
                if (! $handoverOnly) {
                    $query->orWhere(function ($ordinary) use ($now) {
                        $ordinary->where('handover_claim_window', false)
                            ->where(fn ($due) => $due->where('expires_at', '<=', $now)
                                ->orWhere('next_claim_at', '<', $now->copy()->startOfDay()));
                    });
                }
            })
            ->chunkById(500, function ($products) use ($now, $handoverOnly): void {
                foreach ($products as $product) {
                    DB::transaction(function () use ($product, $now, $handoverOnly): void {
                        if ($product->user()->lockForUpdate()->value('team_paused_at')) {
                            return;
                        }

                        $locked = UserProduct::query()
                            ->whereKey($product->id)
                            ->lockForUpdate()
                            ->first();

                        if (! $locked || ! $locked->isActive() || ($handoverOnly && ! $locked->handover_claim_window)) {
                            return;
                        }

                        if (! $locked->handover_claim_window && $locked->effectiveExpiresAt()->lte($now)) {
                            $locked->status = 'expired';
                        } elseif (! $locked->isHourlyClaimProduct()) {
                            $locked->advanceMissedDailyClaims($now);
                        }

                        if ($locked->isDirty()) {
                            $locked->save();
                        }

                        if ($locked->status === 'expired') {
                            $this->deactivateUserIfNoActiveProducts($locked->user_id);
                        }
                    });
                }
            });

        $this->info('User product status synced.');

        return self::SUCCESS;
    }

    private function deactivateUserIfNoActiveProducts(int $userId): void
    {
        $hasActiveProduct = UserProduct::query()
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->exists();

        if (! $hasActiveProduct) {
            User::query()
                ->whereKey($userId)
                ->where('status', 'active')
                ->update([
                    'status' => 'inactive',
                ]);
        }
    }
}
