<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class WithdrawRequest extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const APPROVAL_MODE_MANUAL = 'manual';

    public const APPROVAL_MODE_GATEWAY_SCHEDULED = 'gateway_scheduled';

    public const APPROVAL_MODE_GATEWAY_INSTANT = 'gateway_instant';

    public const GATEWAY_QC168 = 'qc168';

    public const PAYOUT_WAITING_RELEASE = 'waiting_release';

    public const PAYOUT_SUBMITTED = 'submitted';

    public const PAYOUT_PENDING = 'pending';

    public const PAYOUT_PREPARING = 'preparing';

    public const PAYOUT_PROCESSING = 'processing';

    public const PAYOUT_COMPLETED = 'completed';

    public const PAYOUT_CREATE_FAILED = 'create_failed';

    public const PAYOUT_FAILED = 'failed';

    public const PAYOUT_REJECTED = 'rejected';

    public const PAYOUT_OVERDUE = 'overdue';

    public const PAYOUT_REFUND_REVIEW = 'refund_review';

    public const PAYOUT_REFUNDED = 'refunded';

    public const PAYOUT_CANCELLED = 'cancelled';

    protected $fillable = [
        'user_id',
        'user_bank_account_id',

        'amount',
        'fee_amount',
        'net_amount',

        'vip_level_snapshot',
        'min_withdraw_amount_snapshot',
        'self_service_day',
        'withdraw_fee_percent_snapshot',

        'bank_name',
        'bank_code',
        'bank_account_name',
        'bank_account_no',

        'status',
        'approval_mode',
        'reviewed_by',
        'reviewed_at',
        'admin_remark',
        'gateway_provider',
        'payout_status',
        'gateway_release_at',
        'gateway_release_delay_hours_snapshot',
        'gateway_submitted_at',
        'gateway_completed_at',
        'gateway_last_callback_at',
        'gateway_last_synced_at',
        'gateway_current_merchant_order_id',
        'gateway_payment_status',
        'gateway_final_amount',
        'gateway_fail_reason',
        'gateway_meta',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $withdrawRequest): void {
            if ($withdrawRequest->isDirty('approval_mode')
                && filled($withdrawRequest->getOriginal('approval_mode'))) {
                throw new \LogicException('Withdrawal approval mode is immutable after approval.');
            }
        });

        static::deleting(function (): never {
            throw new \LogicException('Withdrawal requests cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'fee_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'vip_level_snapshot' => 'integer',
            'min_withdraw_amount_snapshot' => 'decimal:2',
            'withdraw_fee_percent_snapshot' => 'decimal:2',
            'reviewed_at' => 'datetime',
            'gateway_release_at' => 'datetime',
            'gateway_release_delay_hours_snapshot' => 'integer',
            'gateway_submitted_at' => 'datetime',
            'gateway_completed_at' => 'datetime',
            'gateway_last_callback_at' => 'datetime',
            'gateway_last_synced_at' => 'datetime',
            'gateway_final_amount' => 'decimal:2',
            'gateway_meta' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(UserBankAccount::class, 'user_bank_account_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'reviewed_by');
    }

    public function payoutAttempts(): HasMany
    {
        return $this->hasMany(WithdrawalPayoutAttempt::class);
    }

    public function latestPayoutAttempt(): HasOne
    {
        return $this->hasOne(WithdrawalPayoutAttempt::class)->latestOfMany('attempt_no');
    }

    public function gatewayCancellationTransactions(): MorphMany
    {
        return $this->morphMany(WalletTransaction::class, 'reference')
            ->where('type', 'withdraw_gateway_cancelled');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function manualApprovalEvents(): HasMany
    {
        return $this->hasMany(PaymentGatewayEvent::class)
            ->where('event_type', 'withdrawal.approved_manual');
    }

    public function canRevertManualApproval(): bool
    {
        return $this->isApproved()
            && $this->approval_mode === self::APPROVAL_MODE_MANUAL
            && $this->isPayoutCompleted()
            && $this->gateway_provider === null;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function payoutAmount(): string
    {
        return (string) $this->net_amount;
    }

    public function isPayoutCompleted(): bool
    {
        return $this->payout_status === self::PAYOUT_COMPLETED;
    }

    public function canRetryPayout(bool $usePreloadedCancellationState = false): bool
    {
        return $this->isApproved()
            && ! $this->hasGatewayCancellationLedger($usePreloadedCancellationState)
            && in_array($this->payout_status, [
                self::PAYOUT_CREATE_FAILED,
                self::PAYOUT_FAILED,
                self::PAYOUT_REJECTED,
                self::PAYOUT_OVERDUE,
            ], true);
    }

    public function canCancelPayout(bool $usePreloadedCancellationState = false): bool
    {
        return $this->canRetryPayout($usePreloadedCancellationState);
    }

    public function unlockableCreationAttempt(): ?WithdrawalPayoutAttempt
    {
        if (! $this->isApproved()
            || $this->gateway_provider !== self::GATEWAY_QC168
            || $this->payout_status !== self::PAYOUT_CREATE_FAILED
            || $this->gateway_payment_status !== WithdrawalPayoutAttempt::STATUS_CREATE_FAILED
            || blank($this->gateway_current_merchant_order_id)
            || $this->gateway_completed_at || $this->isManuallySettledPayout()
            || $this->hasGatewayCancellationLedger(true)) {
            return null;
        }

        // An earlier attempt could still pay even if the latest submission failed.
        $attempts = $this->payoutAttempts;
        $latest = $attempts->sortByDesc('attempt_no')->first();
        if ($latest?->merchant_order_id !== $this->gateway_current_merchant_order_id) {
            return null;
        }

        foreach ($attempts as $attempt) {
            if ($attempt->provider !== self::GATEWAY_QC168
                || $attempt->gateway_status !== WithdrawalPayoutAttempt::STATUS_CREATE_FAILED
                || $attempt->submitted_at || $attempt->completed_at || filled($attempt->gateway_order_uid)
                || filled($attempt->gateway_payment_uid)
                || data_get($attempt->provider_meta, 'submission_definitive_failure') !== true
                || data_get($attempt->provider_meta, 'provider_result_error') !== true
                || data_get($attempt->provider_meta, 'order_created') !== false) {
                return null;
            }
        }

        return $latest;
    }

    public function isManuallySettledPayout(): bool
    {
        return filled(data_get($this->gateway_meta, 'manual_payout.completed_at'));
    }

    public function canMarkPayoutPaid(bool $usePreloadedCancellationState = false): bool
    {
        return $this->gateway_provider === self::GATEWAY_QC168
            && ! $this->isManuallySettledPayout()
            && $this->canRetryPayout($usePreloadedCancellationState);
    }

    public function canConfirmGatewayUnpaid(bool $usePreloadedCancellationState = false): bool
    {
        return $this->isApproved()
            && $this->gateway_provider === self::GATEWAY_QC168
            && $this->payout_status === self::PAYOUT_SUBMITTED
            && $this->gateway_payment_status === WithdrawalPayoutAttempt::STATUS_CREATE_PENDING
            && filled($this->gateway_current_merchant_order_id)
            && filled($this->gateway_fail_reason)
            && ! $this->hasGatewayCancellationLedger($usePreloadedCancellationState);
    }

    public function hasGatewayCancellationLedger(bool $usePreloadedState = false): bool
    {
        if ($usePreloadedState
            && array_key_exists('gateway_cancellation_transactions_exists', $this->attributes)) {
            return (bool) $this->attributes['gateway_cancellation_transactions_exists'];
        }

        return $this->gatewayCancellationTransactions()->exists();
    }

    public function canSyncPayout(): bool
    {
        return $this->isApproved()
            && filled($this->gateway_current_merchant_order_id)
            && ! in_array($this->payout_status, [self::PAYOUT_CANCELLED, self::PAYOUT_REFUNDED], true)
            && (! $this->isPayoutCompleted() || $this->gateway_provider === 'ydpay');
    }

    public function canRefundReturnedYdPayPayout(): bool
    {
        return $this->isApproved()
            && $this->gateway_provider === 'ydpay'
            && $this->gateway_completed_at !== null
            && $this->payout_status === self::PAYOUT_REFUND_REVIEW
            && $this->gateway_payment_status === self::PAYOUT_REFUND_REVIEW
            && data_get($this->gateway_meta, 'ydpay_status') === '6'
            && filled($this->gateway_current_merchant_order_id)
            && data_get($this->gateway_meta, 'financial_review_merchant_order_id') === $this->gateway_current_merchant_order_id
            && ! $this->isManuallySettledPayout();
    }

    public function canConfirmYdPayReturn(): bool
    {
        return $this->isApproved()
            && $this->gateway_provider === 'ydpay'
            && $this->isPayoutCompleted()
            && $this->gateway_completed_at !== null
            && $this->gateway_payment_status === WithdrawalPayoutAttempt::STATUS_COMPLETED
            && filled($this->gateway_current_merchant_order_id)
            && ! $this->isManuallySettledPayout();
    }

    public function ydpayPayoutReturnEvidence(): HasOne
    {
        return $this->hasOne(YdPayPayoutReturnEvidence::class);
    }

    public function payoutStatusLabel(): string
    {
        return __('withdraw.payout_statuses.'.($this->payout_status ?: 'legacy'));
    }

    public function approvalModeLabel(): string
    {
        $mode = $this->approval_mode;

        if (! $mode
            && $this->isApproved()
            && $this->payout_status === self::PAYOUT_COMPLETED
            && ! $this->gateway_provider) {
            $mode = self::APPROVAL_MODE_MANUAL;
        }

        $label = __('withdraw.approval_modes.'.($mode ?: 'legacy'));
        if (in_array($mode, [self::APPROVAL_MODE_GATEWAY_SCHEDULED, self::APPROVAL_MODE_GATEWAY_INSTANT], true)) {
            $label = $this->gatewayProviderLabel().' · '.$label;
            if ($mode === self::APPROVAL_MODE_GATEWAY_SCHEDULED && $this->gateway_release_delay_hours_snapshot !== null) {
                $label .= ' · '.$this->gateway_release_delay_hours_snapshot.'h';
            }
        }

        return $label;
    }

    public function gatewayProviderLabel(): string
    {
        return strtoupper($this->gateway_provider ?: '-');
    }

    public function gatewayStatusLabel(): string
    {
        if ($this->gateway_provider === 'ydpay') {
            $raw = data_get($this->gateway_meta, 'ydpay_status');
            $key = 'ydpay.payout_statuses.'.($raw ?? $this->gateway_payment_status);
            if (__($key) !== $key) {
                return __($key);
            }
        }

        return $this->gateway_payment_status ?: '-';
    }

    public function scopePaid(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->where('payout_status', self::PAYOUT_COMPLETED)
                ->orWhere(function (Builder $query): void {
                    $query->where('status', self::STATUS_APPROVED)
                        ->whereNull('payout_status')
                        ->whereNull('gateway_provider');
                });
        });
    }

    public function scopeWithReservedFunds(Builder $query): Builder
    {
        return $query
            ->where(function (Builder $query): void {
                $query->where('status', self::STATUS_PENDING)
                    ->orWhere(function (Builder $query): void {
                        $query->where('status', self::STATUS_APPROVED)
                            ->whereNotIn('payout_status', [self::PAYOUT_COMPLETED, self::PAYOUT_CANCELLED, self::PAYOUT_REFUNDED])
                            ->whereNull('gateway_completed_at');
                    });
            })
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('wallet_transactions')
                    ->whereColumn('wallet_transactions.reference_id', 'withdraw_requests.id')
                    ->where('wallet_transactions.reference_type', self::class)
                    ->where('wallet_transactions.type', 'withdraw_gateway_cancelled');
            });
    }
}
