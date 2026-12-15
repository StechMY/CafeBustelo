<?php

use App\Models\TeamAssignment;
use App\Models\User;
use App\Models\UserProduct;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        // Inherited assignments never paused the member and have no restoring admin.
        TeamAssignment::where('is_current', true)->whereNotNull('restored_by')->whereNotNull('restored_at')
            ->eachById(function (TeamAssignment $assignment) {
                DB::transaction(function () use ($assignment) {
                    $user = User::whereKey($assignment->user_id)->whereNull('team_paused_at')->lockForUpdate()->first();
                    if (! $user || $user->status === 'suspended') {
                        return;
                    }

                    // Assignment creation is the pause time, even for members assigned manually later.
                    $products = UserProduct::where('user_id', $user->id)
                        ->where('handover_claim_window', false)
                        ->where('purchased_at', '<=', $assignment->created_at)
                        ->where('updated_at', '>=', $assignment->restored_at)
                        ->whereNotNull('next_claim_at')
                        ->whereIn('status', ['active', 'expired'])
                        ->lockForUpdate()->get();

                    foreach ($products as $product) {
                        if ($product->effectiveClaimIntervalHours() !== 24) {
                            continue;
                        }

                        if ($this->skippedAtMidnight($product, $assignment->restored_at)) {
                            if (! $product->isActive() && $user->status === 'inactive') {
                                // Undo only the status change made by the old final-day sync.
                                $user->forceFill(['status' => 'active'])->saveQuietly();
                            }
                            $product->status = 'active';
                            $product->missed_days--;
                            $product->next_claim_at = $product->next_claim_at->copy()->subDay();
                        }

                        if ($product->isActive()) {
                            $product->startHandoverClaimWindow($assignment->restored_at);
                            $product->save();
                        }
                    }
                }, 3);
            }, 100);
    }

    private function skippedAtMidnight(UserProduct $product, Carbon $restoredAt): bool
    {
        $consumed = $product->claimed_days + $product->missed_days;
        $previous = $product->next_claim_at->copy()->subDay();

        // The legacy 00:01 job advanced next_claim_at even on the last missed day.
        return $product->missed_days > 0
            && $product->updated_at->isSameMinute(today()->addMinute())
            && $product->updated_at->lt($product->expires_at)
            && $previous->isYesterday()
            && $restoredAt->lt(today())
            && $previous->max($restoredAt)->copy()->addHours(24)->gt(now())
            && ($product->isActive() ? $consumed < $product->effectiveTotalClaims() : $consumed === $product->effectiveTotalClaims())
            && ! $product->dailyIncomeClaims()->where('claim_day_no', '>=', $consumed)->exists();
    }

    public function down(): void
    {
        // A restored slot may already have been claimed. Never rewind payouts or progress.
    }
};
