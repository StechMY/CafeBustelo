<?php

namespace App\Console\Commands;

use App\Models\BankAccountReviewRequest;
use App\Services\BankAccountReviewService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class AutoApproveBankAccounts extends Command
{
    protected $signature = 'bank-accounts:auto-approve';

    protected $description = 'Approve pending bank account requests submitted at least five minutes ago.';

    public function handle(BankAccountReviewService $reviews): int
    {
        if (! config('withdrawal.auto_approve_bank_accounts')) {
            return self::SUCCESS;
        }

        $requests = BankAccountReviewRequest::query()
            ->select(['id', 'submitted_at'])
            ->where('status', BankAccountReviewRequest::STATUS_PENDING)
            ->where('submitted_at', '<=', now()->subMinutes(5))
            ->lazyById(100);

        foreach ($requests as $request) {
            try {
                $reviews->approve($request, null, 'Automatically approved by the system.');
            } catch (Throwable $exception) {
                Log::warning('Bank account auto-approval skipped.', [
                    'request_id' => $request->id,
                    'exception_class' => $exception::class,
                ]);
            }
        }

        return self::SUCCESS;
    }
}
