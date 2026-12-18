<?php

namespace App\Services\PaymentGateway;

use App\Models\AdminUser;
use App\Models\PaymentGatewayEvent;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\WithdrawalPayoutAttempt;
use App\Models\WithdrawRequest;
use App\Models\YdPayPayoutReturnEvidence;
use App\Services\Settings\YdPaySettings;
use App\Services\WalletService;
use App\Services\WithdrawService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class YdPayWithdrawalService
{
    public function __construct(
        private readonly YdPayGateway $gateway,
        private readonly PaymentGatewayEventRecorder $events,
        private readonly WithdrawService $withdrawals,
        private readonly WalletService $wallets,
    ) {}

    public function approve(WithdrawRequest $request, AdminUser $admin, ?string $reason = null, bool $instant = false, ?string $ip = null): WithdrawRequest
    {
        Gate::forUser($admin)->authorize($instant ? 'approveInstantGateway' : 'approveScheduledGateway', $request);
        $approved = DB::transaction(function () use ($request, $admin, $reason, $instant, $ip): WithdrawRequest {
            $request = WithdrawRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (! $request->isPending() || ! $this->gateway->isAvailable('withdraw')) {
                throw new RuntimeException('YDPAY withdrawal unavailable or request already reviewed.');
            }
            $this->bankCode($request->bank_code);
            $this->gateway->publicUrl('payment-gateway.ydpay.withdraw.callback');
            $this->bankAccountNumber($request->bank_account_no);
            Validator::make($request->only(['bank_name', 'bank_account_name']), [
                'bank_name' => ['required', 'string', 'max:128'],
                'bank_account_name' => ['required', 'string', 'max:128'],
            ])->validate();
            $hours = $instant ? 0 : app(YdPaySettings::class)->releaseHours();
            $approvedAt = now();
            $request->forceFill([
                'status' => 'approved', 'approval_mode' => $instant ? WithdrawRequest::APPROVAL_MODE_GATEWAY_INSTANT : WithdrawRequest::APPROVAL_MODE_GATEWAY_SCHEDULED,
                'gateway_provider' => 'ydpay', 'payout_status' => WithdrawRequest::PAYOUT_WAITING_RELEASE,
                'reviewed_by' => $admin->id, 'reviewed_at' => $approvedAt, 'admin_remark' => $reason,
                'gateway_release_at' => $approvedAt->copy()->addHours($hours), 'gateway_release_delay_hours_snapshot' => $hours,
            ])->save();
            $payload = array_filter(['delay_hours' => $hours, 'approval_mode' => $request->approval_mode, 'ip' => $ip], fn ($value) => $value !== null);
            $this->events->recordWithdrawal($instant ? 'withdrawal.approved_gateway_instant' : 'withdrawal.approved_gateway_scheduled',
                $request, actor: $admin, source: 'filament', reason: $reason, payload: $payload);
            $this->events->recordWithdrawal('withdrawal.gateway_waiting_release', $request, actor: $admin,
                source: 'filament', reason: $reason, payload: $payload);

            return $request;
        });

        if ($instant && ! $this->dispatch($approved, actor: $admin, reason: $reason)) {
            throw new RuntimeException(str_replace('QC168', 'YDPAY', __('withdraw.instant_submission_not_created')));
        }

        return $approved->fresh();
    }

    public function dispatch(WithdrawRequest $request, bool $retry = false, ?AdminUser $actor = null, ?string $reason = null): ?WithdrawalPayoutAttempt
    {
        $attempt = $this->prepareAttempt($request, $retry, $actor, $reason);

        return $attempt ? $this->submitAttempt($request, $attempt) : null;
    }

    private function prepareAttempt(WithdrawRequest $request, bool $retry, ?AdminUser $actor, ?string $reason, ?array $confirmation = null): ?WithdrawalPayoutAttempt
    {
        if (! $this->gateway->isAvailable('withdraw')) {
            return null;
        }

        return DB::transaction(function () use ($request, $retry, $actor, $reason, $confirmation): ?WithdrawalPayoutAttempt {
            $request = WithdrawRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->gateway_provider !== 'ydpay' || ! $request->isApproved()
                || $request->hasGatewayCancellationLedger() || $request->isPayoutCompleted()) {
                return null;
            }
            $latest = $request->payoutAttempts()->latest('attempt_no')->lockForUpdate()->first();
            if ($confirmation !== null) {
                if (! $this->canConfirmNotAccepted($request, $latest)
                    || $latest->merchant_order_id !== $confirmation['merchant_order_id']) {
                    throw new RuntimeException(__('ydpay.not_accepted_changed'));
                }
                $latest->forceFill(['provider_meta' => array_merge($latest->provider_meta ?? [], [
                    'not_accepted_confirmation' => $confirmation,
                ])])->save();
                $this->events->recordWithdrawal('ydpay.payout.not_accepted_confirmed', $request, $latest,
                    actor: $actor, source: 'filament', reason: $reason, payload: $confirmation);
            } elseif ($retry) {
                if ($request->payout_status !== 'failed' || $latest?->gateway_status !== 'failed') {
                    throw new RuntimeException('YDPAY retry requires a verified final failure.');
                }
            } elseif ($request->payout_status !== 'waiting_release' || ! $request->gateway_release_at
                || $request->gateway_release_at->isFuture() || $latest) {
                return null;
            }
            $bankCode = $this->bankCode($request->bank_code);
            $bankAccountNo = $this->bankAccountNumber($request->bank_account_no);
            // Round half up to whole VND without floating-point arithmetic.
            $minor = (int) $this->gateway->minorAmount($request->net_amount);
            $whole = intdiv($minor + 50, 100);
            if ($whole < 1) {
                throw new RuntimeException('YDPAY rounded payout amount must be at least 1 VND.');
            }
            $adjustment = $whole * 100 - $minor;
            $attempt = $request->payoutAttempts()->create([
                'attempt_no' => ($latest?->attempt_no ?? 0) + 1, 'provider' => 'ydpay',
                'merchant_order_id' => now()->format('YmdHis').random_int(100000000000, 999999999999),
                'amount' => (string) $whole, 'currency' => 'vnd',
                'provider_meta' => ['original_net_amount' => $request->net_amount,
                    'bank_account_no_trimmed' => $bankAccountNo !== $request->bank_account_no,
                    'rounding_adjustment' => ($adjustment < 0 ? '-' : '').'0.'.str_pad((string) abs($adjustment), 2, '0', STR_PAD_LEFT),
                    'rounding_policy' => 'half_up_vnd'],
                'payment_channel' => (string) config('services.ydpay.withdraw_gateway_id'),
                'bank_name_snapshot' => $request->bank_name, 'bank_code_snapshot' => $bankCode,
                'bank_account_name_snapshot' => $request->bank_account_name,
                'bank_account_no_snapshot' => $bankAccountNo, 'gateway_status' => 'create_pending',
            ]);
            $request->forceFill(['payout_status' => 'submitted', 'gateway_payment_status' => 'create_pending',
                'gateway_meta' => array_diff_key($request->gateway_meta ?? [], ['ydpay_status' => true,
                    'ydpay_submission_error' => true, 'ydpay_last_error' => true]),
                'gateway_fail_reason' => null, 'gateway_submitted_at' => null,
                'gateway_current_merchant_order_id' => $attempt->merchant_order_id])->save();
            $this->events->recordWithdrawal($retry ? 'withdrawal.gateway_retry' : 'withdrawal.gateway_submitted',
                $request, $attempt, actor: $actor, source: 'ydpay_dispatch', reason: $reason,
                payload: ['amount' => $attempt->amount, ...$attempt->provider_meta]);

            return $attempt;
        });
    }

    private function submitAttempt(WithdrawRequest $request, WithdrawalPayoutAttempt $attempt): WithdrawalPayoutAttempt
    {
        try {
            $fresh = $request->fresh();
            if ($fresh->payout_status !== 'submitted' || $fresh->gateway_current_merchant_order_id !== $attempt->merchant_order_id
                || $fresh->hasGatewayCancellationLedger()) {
                throw new RuntimeException(__('ydpay.not_accepted_changed'));
            }
            $response = $this->gateway->createPayout([
                'gatewayId' => $attempt->payment_channel, 'mchOrderNo' => $attempt->merchant_order_id,
                'amount' => $this->gateway->minorAmount($attempt->amount),
                'bankCode' => $attempt->bank_code_snapshot, 'bankName' => $attempt->bank_name_snapshot,
                'accountName' => $attempt->bank_account_name_snapshot, 'accountNo' => $attempt->bank_account_no_snapshot,
                'accountAttr' => '0', 'notifyUrl' => $this->gateway->publicUrl('payment-gateway.ydpay.withdraw.callback'),
            ]);
            if ($this->gateway->isSandboxResponse($response)) {
                DB::transaction(function () use ($request, $attempt, $response): void {
                    $locked = WithdrawRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
                    $locked->forceFill(['payout_status' => 'refund_review',
                        'gateway_meta' => array_merge($locked->gateway_meta ?? [], ['environment_review' => 'sandbox_response'])])->save();
                    $this->events->recordWithdrawal('ydpay.payout.sandbox_review', $locked, $attempt,
                        source: 'ydpay_dispatch', payload: $response);
                });
                throw new RuntimeException('YDPAY returned a sandbox payout. Financial review required.');
            }
            // Creation responses omit amount/order identity. Query the original order for finalization evidence.
            if (! is_scalar($response['agentpayOrderId'] ?? null) || (string) $response['agentpayOrderId'] === ''
                || (string) ($response['gatewayId'] ?? '') !== $attempt->payment_channel) {
                throw new RuntimeException('YDPAY create response order or gateway mismatch.');
            }
            DB::transaction(function () use ($request, $attempt, $response): void {
                $lockedRequest = WithdrawRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
                $lockedAttempt = WithdrawalPayoutAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                if ($lockedAttempt->gateway_order_uid && $lockedAttempt->gateway_order_uid !== (string) $response['agentpayOrderId']) {
                    throw new RuntimeException('YDPAY platform order mismatch.');
                }
                $lockedAttempt->forceFill(['gateway_order_uid' => (string) $response['agentpayOrderId'], 'submitted_at' => now()])->save();
                $lockedRequest->forceFill(['gateway_submitted_at' => $lockedRequest->gateway_submitted_at ?? now()])->save();
                $this->events->recordWithdrawal('ydpay.payout.create_response', $lockedRequest, $lockedAttempt,
                    source: 'ydpay_dispatch', payload: $response);
            });
            $this->sync($request->fresh());
        } catch (Throwable $exception) {
            $this->events->recordWithdrawal('ydpay.payout.submission_uncertain', $request, $attempt,
                source: 'ydpay_dispatch', processingResult: 'query_required');
            throw $exception;
        }

        return $attempt->fresh();
    }

    public function sync(WithdrawRequest $request, string $source = 'sync', ?AdminUser $actor = null, ?string $reason = null, ?string $ip = null): array
    {
        if ($request->gateway_provider !== 'ydpay') {
            throw new RuntimeException('YDPAY sync requires a YDPAY withdrawal.');
        }
        $attempt = $request->payoutAttempts()->where('provider', 'ydpay')
            ->where('merchant_order_id', $request->gateway_current_merchant_order_id)->firstOrFail();
        $payload = $this->gateway->query($attempt->merchant_order_id, 'withdraw');
        if (($payload['mchOrderNo'] ?? null) !== $attempt->merchant_order_id) {
            throw new RuntimeException('YDPAY query returned a different payout attempt.');
        }
        $result = $this->process($payload, 'sync');
        $this->events->recordWithdrawal('withdrawal.gateway_sync', $request->fresh(), $attempt->fresh(),
            actor: $actor, source: $source, reason: $reason, payload: array_filter(['ip' => $ip]), processingResult: $result);

        return ['accepted' => true, 'result' => $result, 'payment_status' => (string) $payload['status']];
    }

    public function retry(WithdrawRequest $request, AdminUser $admin, string $reason, ?string $ip = null): ?WithdrawalPayoutAttempt
    {
        Gate::forUser($admin)->authorize('retryGateway', $request);
        $result = $this->sync($request, 'filament_retry_check', $admin, $reason, $ip);
        if ($result['payment_status'] !== '3') {
            throw new RuntimeException('YDPAY retry requires the latest query to confirm status 3 (failed).');
        }

        return $this->dispatch($request->fresh(), true, $admin, $reason);
    }

    public function canConfirmNotAccepted(WithdrawRequest $request, ?WithdrawalPayoutAttempt $attempt = null): bool
    {
        $attempt ??= $request->payoutAttempts()->latest('attempt_no')->first();

        return $request->gateway_provider === 'ydpay' && $request->isApproved()
            && $request->payout_status === 'submitted' && ! $request->isManuallySettledPayout()
            && ! $request->hasGatewayCancellationLedger()
            && $attempt?->provider === 'ydpay' && $attempt->gateway_status === 'create_pending'
            && $request->gateway_current_merchant_order_id === $attempt->merchant_order_id
            && ! $attempt->gateway_order_uid && ! $attempt->submitted_at && ! $attempt->completed_at
            && ! data_get($attempt->provider_meta, 'not_accepted_confirmation');
    }

    public function retryNotAccepted(WithdrawRequest $request, AdminUser $admin, string $merchantOrderId,
        string $providerConfirmation, string $reason, bool $confirmed, ?string $ip = null): WithdrawalPayoutAttempt
    {
        Gate::forUser($admin)->authorize('retryGateway', $request);
        Gate::forUser($admin)->authorize('confirmGatewayUnpaid', $request);
        Validator::make(['provider_confirmation' => trim($providerConfirmation), 'reason' => trim($reason), 'confirmed' => $confirmed], [
            'provider_confirmation' => ['required', 'string', 'max:2000'],
            'reason' => ['required', 'string', 'max:1000'], 'confirmed' => ['accepted'],
        ])->validate();
        $request = $request->fresh();
        $confirmation = $this->verifyNotAccepted($request, $admin, $merchantOrderId, trim($providerConfirmation), trim($reason), $ip);
        $attempt = $this->prepareAttempt($request, true, $admin, $reason, $confirmation);
        if (! $attempt) {
            throw new RuntimeException(__('ydpay.not_accepted_changed'));
        }

        return $this->submitAttempt($request, $attempt);
    }

    public function canCancelNotAccepted(WithdrawRequest $request, ?WithdrawalPayoutAttempt $attempt = null): bool
    {
        if ($request->gateway_provider !== 'ydpay' || $request->payout_status !== WithdrawRequest::PAYOUT_SUBMITTED
            || $request->gateway_submitted_at || $request->gateway_completed_at || $request->gateway_final_amount !== null
            || ! in_array($request->gateway_payment_status, [null, WithdrawalPayoutAttempt::STATUS_CREATE_PENDING], true)
            || data_get($request->gateway_meta, 'environment_review') || data_get($request->gateway_meta, 'financial_review_reason')) {
            return false;
        }
        $attempt ??= $request->latestPayoutAttempt;

        // Do not offer cancellation while the original create request may still be in flight.
        return $attempt && $this->canConfirmNotAccepted($request, $attempt)
            && blank($attempt->gateway_payment_uid) && $attempt->gateway_final_amount === null
            && blank(data_get($attempt->provider_response, 'agentpayOrderId')) && blank(data_get($attempt->provider_response, 'status'))
            && (filled(data_get($request->gateway_meta, 'ydpay_submission_error'))
                || PaymentGatewayEvent::query()->where('withdrawal_payout_attempt_id', $attempt->id)
                    ->where('event_type', 'ydpay.payout.submission_uncertain')->exists());
    }

    public function cancelNotAccepted(WithdrawRequest $request, AdminUser $admin, string $merchantOrderId,
        ?string $providerConfirmation, ?string $reason, bool $confirmed, ?string $ip = null): WithdrawRequest
    {
        $request = $request->fresh();
        Gate::forUser($admin)->authorize('cancelGateway', $request);
        Validator::make(['provider_confirmation' => $providerConfirmation, 'reason' => $reason, 'confirmed' => $confirmed], [
            'provider_confirmation' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:1000'], 'confirmed' => ['accepted'],
        ])->validate();
        if (! $this->canCancelNotAccepted($request)) {
            throw new RuntimeException(__('ydpay.not_accepted_changed'));
        }
        $reason = filled($reason) ? trim($reason) : __('ydpay.cancel_not_accepted');
        $confirmation = $this->verifyNotAccepted($request, $admin, $merchantOrderId, trim((string) $providerConfirmation), $reason, $ip);

        return DB::transaction(function () use ($request, $admin, $merchantOrderId, $reason, $ip, $confirmation): WithdrawRequest {
            $locked = WithdrawRequest::query()->lockForUpdate()->findOrFail($request->id);
            Gate::forUser($admin)->authorize('cancelGateway', $locked);
            $attempts = $locked->payoutAttempts()->latest('attempt_no')->lockForUpdate()->get();
            $attempt = $attempts->first();
            if (! $attempt || ! $this->canCancelNotAccepted($locked, $attempt)
                || $attempt->merchant_order_id !== $merchantOrderId || $locked->amount !== $request->amount
                || $locked->user_id !== $request->user_id) {
                throw new RuntimeException(__('ydpay.not_accepted_changed'));
            }
            foreach ($attempts->skip(1) as $prior) {
                $confirmedUnaccepted = $prior->gateway_status === WithdrawalPayoutAttempt::STATUS_CREATE_PENDING
                    && data_get($prior->provider_meta, 'not_accepted_confirmation.merchant_order_id') === $prior->merchant_order_id
                    && ! $prior->gateway_order_uid && ! $prior->gateway_payment_uid && ! $prior->submitted_at;
                if ($prior->provider !== 'ydpay' || $prior->completed_at
                    || ($prior->gateway_status !== WithdrawalPayoutAttempt::STATUS_FAILED && ! $confirmedUnaccepted)) {
                    throw new RuntimeException(__('withdraw.cancel_not_safe'));
                }
            }

            $entries = WalletTransaction::query()->whereMorphedTo('reference', $locked)->lockForUpdate()->get();
            $reserve = $entries->first();
            if ($entries->count() !== 1 || $reserve->type !== 'withdraw_request_locked'
                || $reserve->direction !== WalletTransaction::DIRECTION_DEBIT || $reserve->amount !== $locked->amount
                || $reserve->user_id !== $locked->user_id || $reserve->wallet_type !== Wallet::TYPE_WITHDRAWABLE
                || ! Wallet::query()->whereKey($reserve->wallet_id)->where('user_id', $locked->user_id)->where('type', Wallet::TYPE_WITHDRAWABLE)->exists()
                || PaymentGatewayEvent::query()->where('withdraw_request_id', $locked->id)->where('event_type', 'withdrawal.gateway_completed')->exists()) {
                throw new RuntimeException(__('withdraw.manual_unlock_failed'));
            }

            $confirmation['resolution'] = 'cancel';
            $attempt->forceFill([
                'gateway_status' => WithdrawalPayoutAttempt::STATUS_CREATE_FAILED, 'failed_at' => now(),
                'provider_meta' => array_merge($attempt->provider_meta ?? [], ['not_accepted_confirmation' => $confirmation]),
            ])->save();
            $locked->forceFill(['payout_status' => WithdrawRequest::PAYOUT_CREATE_FAILED,
                'gateway_payment_status' => WithdrawalPayoutAttempt::STATUS_CREATE_FAILED])->save();
            $this->events->recordWithdrawal('ydpay.payout.not_accepted_confirmed', $locked, $attempt,
                actor: $admin, source: 'filament', reason: $reason, payload: $confirmation);

            return $this->withdrawals->cancelPayout($locked, $attempt, $admin, $reason, $ip);
        }, 3);
    }

    private function verifyNotAccepted(WithdrawRequest $request, AdminUser $admin, string $merchantOrderId,
        string $providerConfirmation, string $reason, ?string $ip): array
    {
        if (! $this->gateway->isAvailable('withdraw') || ! $this->canConfirmNotAccepted($request)
            || $request->gateway_current_merchant_order_id !== $merchantOrderId) {
            throw new RuntimeException(__('ydpay.not_accepted_changed'));
        }
        $diagnostic = null;
        try {
            // A successful query (even failed) must follow the normal status workflow instead.
            $this->sync($request, 'filament_not_accepted_check', $admin, $reason, $ip);
        } catch (YdPayGatewayException $exception) {
            $diagnostic = $exception->diagnostic;
            if (($diagnostic['payout_not_found'] ?? false) !== true) {
                throw $exception;
            }
        }
        if ($diagnostic === null) {
            throw new RuntimeException(__('ydpay.not_accepted_found'));
        }
        // The not-found reply alone is insufficient. Both actions require explicit operator confirmation.
        return [
            'merchant_order_id' => $merchantOrderId, 'provider_confirmation' => $providerConfirmation,
            'reason' => $reason, 'admin_user_id' => $admin->id, 'confirmed_at' => now()->toAtomString(),
            'ip' => $ip, 'query_diagnostic' => $diagnostic,
        ];
    }

    public function cancel(WithdrawRequest $request, AdminUser $admin, string $reason, ?string $ip = null): WithdrawRequest
    {
        Gate::forUser($admin)->authorize('cancelGateway', $request);
        $result = $this->sync($request, 'filament_cancel_check', $admin, $reason, $ip);
        if ($result['payment_status'] !== '3') {
            throw new RuntimeException('YDPAY cancellation requires the latest query to confirm status 3 (failed).');
        }

        return $this->withdrawals->cancelPayout($request->fresh(), $request->payoutAttempts()->latest('attempt_no')->firstOrFail(), $admin, $reason, $ip);
    }

    public function refundReturnedPayout(WithdrawRequest $request, AdminUser $admin, string $reason, ?string $ip = null): WalletTransaction
    {
        Gate::forUser($admin)->authorize('cancelGateway', $request);
        Gate::forUser($admin)->authorize('syncGateway', $request);
        $reason = trim($reason);
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:1000']])->validate();

        $request = $request->fresh();
        if (! $request->canRefundReturnedYdPayPayout()) {
            throw new RuntimeException(__('ydpay.returned_payout_refund_unavailable'));
        }
        $merchantOrder = $request->gateway_current_merchant_order_id;
        $result = $this->sync($request, 'filament_returned_payout_refund_check', $admin, $reason, $ip);
        if ($result['payment_status'] !== '6' || $result['result'] !== WithdrawRequest::PAYOUT_REFUND_REVIEW) {
            throw new RuntimeException(__('ydpay.returned_payout_refund_unavailable'));
        }

        return $this->refundPayoutToWallet($request, $merchantOrder, $admin, $reason, $ip);
    }

    public function confirmReturnAndRefund(WithdrawRequest $request, AdminUser $admin, array $data, ?string $ip = null): WalletTransaction
    {
        Gate::forUser($admin)->authorize('confirmYdPayReturn', $request);
        $proof = Validator::make($data, [
            'provider_order_id' => ['nullable', 'string', 'max:128'],
            'return_reference' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:\/-]*\z/'],
            'returned_amount' => ['nullable', 'numeric', 'min:0.01', 'regex:/\A[0-9]{1,16}(?:\.[0-9]{1,2})?\z/'],
            'proof_file' => ['nullable', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:4096'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ])->validate();

        $request = $request->fresh();
        if (! $request->canConfirmYdPayReturn()) {
            throw new RuntimeException(__('ydpay.returned_payout_refund_unavailable'));
        }
        $merchantOrder = $request->gateway_current_merchant_order_id;
        $result = $this->sync($request, 'filament_manual_return_refund_check', $admin, ip: $ip);
        if ($result['payment_status'] !== '2' || $result['result'] !== WithdrawRequest::PAYOUT_COMPLETED) {
            throw new RuntimeException(__('ydpay.manual_return_requires_paid_status'));
        }

        $reason = trim($proof['reason'] ?? '');

        return $this->refundPayoutToWallet($request, $merchantOrder, $admin, $reason === '' ? null : $reason, $ip, $proof);
    }

    private function refundPayoutToWallet(
        WithdrawRequest $request,
        string $merchantOrder,
        AdminUser $admin,
        ?string $reason,
        ?string $ip,
        ?array $proof = null,
    ): WalletTransaction {
        return DB::transaction(function () use ($request, $merchantOrder, $admin, $reason, $ip, $proof): WalletTransaction {
            $locked = WithdrawRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $eligible = $proof === null ? $locked->canRefundReturnedYdPayPayout() : $locked->canConfirmYdPayReturn();
            if (! $eligible || $locked->gateway_current_merchant_order_id !== $merchantOrder
                || $locked->hasGatewayCancellationLedger()) {
                throw new RuntimeException(__('ydpay.returned_payout_refund_unavailable'));
            }
            $attempt = $locked->payoutAttempts()->latest('attempt_no')->lockForUpdate()->firstOrFail();
            if ($attempt->provider !== 'ydpay' || $attempt->merchant_order_id !== $merchantOrder || ! $attempt->isCompleted()
                || $locked->payoutAttempts()->whereKeyNot($attempt->id)->where('gateway_status', 'completed')->exists()) {
                throw new RuntimeException(__('ydpay.returned_payout_refund_unavailable'));
            }

            $completed = PaymentGatewayEvent::query()->where('withdraw_request_id', $locked->id)
                ->where('withdrawal_payout_attempt_id', $attempt->id)->where('provider', 'ydpay')
                ->where('event_type', 'withdrawal.gateway_completed')->sole();
            $providerQuery = PaymentGatewayEvent::query()->where('withdraw_request_id', $locked->id)
                ->where('withdrawal_payout_attempt_id', $attempt->id)->where('provider', 'ydpay')
                ->where('source', 'ydpay_sync')
                ->where('signature_valid', true)->latest('id')->firstOrFail();
            $debit = WalletTransaction::query()->whereMorphedTo('reference', $locked)
                ->where('type', 'withdraw_request_locked')->where('direction', WalletTransaction::DIRECTION_DEBIT)
                ->where('user_id', $locked->user_id)->where('wallet_type', Wallet::TYPE_WITHDRAWABLE)->sole();
            $refundKey = 'withdraw_ydpay_returned_refund:'.$locked->id;
            $expectedStatus = $proof === null ? '6' : '2';
            $expectedEvent = $proof === null ? 'ydpay.payout.refund_review' : 'ydpay.payout.completed';
            if ($debit->amount !== $locked->amount || data_get($completed->payload, 'reserved_amount_consumed') !== $locked->amount
                || $providerQuery->event_type !== $expectedEvent
                || (string) data_get($providerQuery->payload, 'status') !== $expectedStatus
                || WalletTransaction::query()->where('idempotency_key', $refundKey)->exists()) {
                throw new RuntimeException(__('ydpay.returned_payout_refund_unavailable'));
            }

            $user = $locked->user()->lockForUpdate()->firstOrFail();
            $meta = [
                'withdrawal_payout_attempt_id' => $attempt->id,
                'merchant_order_id' => $merchantOrder,
                'original_debit_id' => $debit->id,
                'admin_user_id' => $admin->id,
                'reason' => $reason,
                'ip' => $ip,
            ];
            if ($proof === null) {
                $meta['provider_return_event_id'] = $providerQuery->id;
            } else {
                $evidence = $this->recordManualReturnEvidence($locked, $attempt, $proof);
                $meta += [
                    'manual_return_evidence_id' => $evidence->id,
                    'provider_order_id' => $attempt->gateway_order_uid,
                    'provider_return_reference' => $evidence->return_reference,
                    'provider_returned_amount' => $evidence->returned_amount,
                    'provider_query_event_id' => $providerQuery->id,
                    'provider_status_at_refund' => $expectedStatus,
                ];
            }

            $refund = $this->wallets->credit(
                user: $user,
                walletType: Wallet::TYPE_WITHDRAWABLE,
                transactionType: 'withdraw_ydpay_returned_refund',
                amount: $debit->amount,
                reference: $locked,
                remarks: 'Refund of a returned YDPAY payout',
                meta: $meta,
                idempotencyKey: $refundKey,
            );
            $locked->forceFill([
                'payout_status' => WithdrawRequest::PAYOUT_REFUNDED,
                'gateway_fail_reason' => null,
            ])->save();
            $this->events->recordWithdrawal('ydpay.payout.wallet_refunded', $locked, $attempt,
                actor: $admin, source: 'filament', reason: $reason, paymentStatus: WithdrawRequest::PAYOUT_REFUNDED,
                payload: [...$meta, 'wallet_transaction_id' => $refund->id, 'amount' => $refund->amount]);

            return $refund;
        });
    }

    private function recordManualReturnEvidence(
        WithdrawRequest $request,
        WithdrawalPayoutAttempt $attempt,
        array $proof,
    ): YdPayPayoutReturnEvidence {
        $providerOrderId = $proof['provider_order_id'] ?? null;
        if (filled($providerOrderId) && $providerOrderId !== $attempt->gateway_order_uid) {
            throw ValidationException::withMessages(['provider_order_id' => __('ydpay.manual_return_order_mismatch')]);
        }
        $returnedAmount = $proof['returned_amount'] ?? null;
        if (filled($returnedAmount) && $this->gateway->minorAmount((string) $returnedAmount) !== $this->gateway->minorAmount($attempt->amount)) {
            throw ValidationException::withMessages(['returned_amount' => __('ydpay.manual_return_amount_mismatch')]);
        }

        $file = $proof['proof_file'] ?? null;
        $contents = $file?->get();
        if ($file !== null && (! is_string($contents) || $contents === '')) {
            throw ValidationException::withMessages(['proof_file' => __('validation.uploaded', ['attribute' => __('ydpay.manual_return_file')])]);
        }

        try {
            return $request->ydpayPayoutReturnEvidence()->create([
                'return_reference' => filled($proof['return_reference'] ?? null) ? strtoupper($proof['return_reference']) : null,
                'returned_amount' => filled($returnedAmount) ? $attempt->amount : null,
                'document_mime' => $file?->getMimeType(),
                'document_sha256' => $contents === null ? null : hash('sha256', $contents),
                'document_base64' => $contents === null ? null : base64_encode($contents),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['return_reference' => __('ydpay.manual_return_duplicate_evidence')]);
        }
    }

    public function process(array $payload, string $source): string
    {
        if (! in_array($source, ['callback', 'sync'], true) || ! $this->gateway->verify($payload)
            || $this->gateway->isSandboxResponse($payload)) {
            throw new RuntimeException('Invalid YDPAY payout signature or environment.');
        }
        $attempt = WithdrawalPayoutAttempt::query()->where('provider', 'ydpay')
            ->where('merchant_order_id', $payload['mchOrderNo'] ?? '')->firstOrFail();

        return DB::transaction(function () use ($attempt, $payload, $source): string {
            $request = WithdrawRequest::query()->whereKey($attempt->withdraw_request_id)->lockForUpdate()->firstOrFail();
            $attempt = WithdrawalPayoutAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $status = (string) ($payload['status'] ?? '');
            if (data_get($request->gateway_meta, 'environment_review')) {
                throw new RuntimeException('YDPAY payout environment requires financial review.');
            }
            if ($request->gateway_provider !== 'ydpay' || $attempt->currency !== 'vnd'
                || (string) ($payload['amount'] ?? '') !== $this->gateway->minorAmount($attempt->amount)
                || ! is_scalar($payload['agentpayOrderId'] ?? null) || (string) $payload['agentpayOrderId'] === ''
                || ($attempt->gateway_order_uid && $attempt->gateway_order_uid !== (string) $payload['agentpayOrderId'])
                || (string) ($payload['gatewayId'] ?? '') !== $attempt->payment_channel
                || ($source === 'sync' && (string) ($payload['retCode'] ?? '') !== '0')
                || ! in_array($status, $source === 'callback' ? ['2', '3'] : ['0', '1', '2', '3', '4', '5', '6'], true)) {
                throw new RuntimeException('YDPAY payout evidence does not match the original attempt.');
            }
            $state = match ($status) {
                '2' => 'completed', '3' => 'failed', '6' => 'refund_review', default => 'processing'
            };
            $cancelled = $request->payout_status === 'cancelled' || $request->hasGatewayCancellationLedger();
            $current = $request->gateway_current_merchant_order_id === $attempt->merchant_order_id;
            $request->forceFill([$source === 'callback' ? 'gateway_last_callback_at' : 'gateway_last_synced_at' => now()])->save();
            if ($request->payout_status === WithdrawRequest::PAYOUT_REFUNDED) {
                $this->events->recordWithdrawal('ydpay.payout.status_after_wallet_refund', $request, $attempt,
                    source: 'ydpay_'.$source, paymentStatus: $state, payload: $payload, signatureValid: true);

                return WithdrawRequest::PAYOUT_REFUNDED;
            }
            // Out-of-order processing updates cannot undo a verified final failure.
            if ($attempt->gateway_status === 'failed' && $state === 'processing') {
                $this->events->recordWithdrawal('ydpay.payout.stale_status_ignored', $request, $attempt,
                    source: 'ydpay_'.$source, payload: $payload, signatureValid: true);

                return 'failed';
            }
            $conflict = ($state === 'completed' && ($cancelled || ! $current || $request->isManuallySettledPayout()))
                || (! $current && data_get($attempt->provider_meta, 'not_accepted_confirmation') && $state !== 'failed');
            if (! $attempt->isCompleted()) {
                $attempt->forceFill(['gateway_order_uid' => (string) $payload['agentpayOrderId'],
                    'gateway_status' => $state === 'refund_review' ? 'refund' : $state,
                    'completed_at' => $state === 'completed' ? now() : null,
                    'failed_at' => $state === 'failed' ? ($attempt->failed_at ?? now()) : $attempt->failed_at,
                    'failure_reason' => is_string($payload['transMsg'] ?? null) ? $payload['transMsg'] : null,
                    'provider_response' => $payload])->save();
            }
            if ($conflict || ($state === 'refund_review' && ! $cancelled)) {
                $request->forceFill(['payout_status' => 'refund_review', 'gateway_payment_status' => $state,
                    'gateway_fail_reason' => $cancelled
                        ? str_replace('QC168', 'YDPAY', __('withdraw.gateway_completed_after_cancel_review'))
                        : 'YDPAY financial review required.',
                    'gateway_meta' => array_merge($request->gateway_meta ?? [], [
                        'ydpay_status' => $status,
                        'financial_review_reason' => $cancelled ? 'provider_completed_after_cancel' : 'ydpay_provider_conflict',
                        'financial_review_detected_at' => now()->toAtomString(),
                        'financial_review_attempt_id' => $attempt->id,
                        'financial_review_merchant_order_id' => $attempt->merchant_order_id,
                    ])])->save();
            } elseif (! $cancelled && $current && ! $request->isPayoutCompleted() && $request->payout_status !== 'refund_review') {
                $request->forceFill(['gateway_meta' => array_merge($request->gateway_meta ?? [], ['ydpay_status' => $status])])->save();
                if ($state === 'completed') {
                    $this->withdrawals->finalizePayout($request, $attempt, 'ydpay_'.$source);
                } else {
                    $request->forceFill(['payout_status' => $state, 'gateway_payment_status' => $state,
                        'gateway_fail_reason' => $attempt->failure_reason])->save();
                }
            }
            $this->events->recordWithdrawal('ydpay.payout.'.($conflict ? 'financial_review' : $state), $request, $attempt,
                source: 'ydpay_'.$source, paymentStatus: $state, payload: $payload, signatureValid: true);

            return $conflict ? 'financial_review' : $state;
        });
    }

    private function bankAccountNumber(?string $number): string
    {
        // Clean only new attempt snapshots; retain original request/attempt history and leading zeroes.
        $number = preg_replace('/\A[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+\z/u', '', (string) $number);
        Validator::make(['bank_account_no' => $number], [
            'bank_account_no' => ['required', 'string', 'max:64'],
        ])->validate();

        return $number;
    }

    private function bankCode(?string $bin): string
    {
        // These are YDPAY's gateway 22/23 codes, not QC168/NAPAS BINs.
        $codes = ['970425' => '1', '970416' => '2', '970405' => '3', '970409' => '4', '970418' => '6',
            '970431' => '10', '970408' => '11', '970437' => '12', '458761' => '14', '970434' => '15',
            '970452' => '17', '970449' => '18', '970422' => '19', '970426' => '21', '970428' => '22',
            '970419' => '23', '970448' => '24', '970430' => '25', '970412' => '27', '970403' => '28',
            '970400' => '29', '970429' => '30', '970440' => '31', '970443' => '32', '970424' => '33',
            '970407' => '35', '970423' => '37', '970427' => '41', '970454' => '42', '970436' => '44',
            '970415' => '45', '970441' => '46', '970432' => '48'];
        if (! in_array((string) config('services.ydpay.withdraw_gateway_id'), ['22', '23'], true) || ! isset($codes[$bin])) {
            throw new RuntimeException('YDPAY requires a supported bank and confirmed VND gateway 22/23.');
        }

        return $codes[$bin];
    }
}
