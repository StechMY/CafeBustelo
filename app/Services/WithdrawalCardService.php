<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Setting;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawalCard;
use App\Models\WithdrawalCardPurchase;
use App\Models\WithdrawRequest;
use DomainException;
use Illuminate\Support\Facades\DB;

class WithdrawalCardService
{
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';

    public const START = '2026-12-22 15:00:00';

    public function __construct(private readonly WalletService $walletService) {}

    public static function available(): bool
    {
        // Keep ordinary withdrawals available if the assisted channel is offline.
        return now(self::TIMEZONE)->gte(self::START) && self::hasSupport();
    }

    public static function hasSupport(): bool
    {
        return Contact::where('status', Contact::STATUS_ACTIVE)->where('link', '<>', '')->exists();
    }

    public static function rules(): array
    {
        return json_decode(Setting::getValue('withdrawal_cards'), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function quota(User $user, ?float $vipMinimum = null): ?array
    {
        if (! self::available()) {
            return null;
        }

        $now = now(self::TIMEZONE);
        $day = $now->toDateString();
        $cards = (int) WithdrawalCardPurchase::where('user_id', $user->id)
            ->where(fn ($query) => $query->whereNull('expires_at')
                ->orWhere('expires_at', '>', $now->copy()->timezone(config('app.timezone'))))
            ->sum('daily_limit');
        $rules = self::rules();
        $limit = $cards ?: $rules['daily_limit'];
        $minimum = $cards ? ($vipMinimum ?? (float) $user->currentVipLevel()?->min_withdraw_amount) : $rules['minimum'];

        // Pending and paid requests both reserve the gross amount on the original local day.
        $used = round((float) WithdrawRequest::where('user_id', $user->id)
            ->where('self_service_day', $day)
            ->where('status', '!=', WithdrawRequest::STATUS_REJECTED)
            ->where(fn ($query) => $query->whereNull('payout_status')
                ->orWhereNotIn('payout_status', [WithdrawRequest::PAYOUT_CANCELLED, WithdrawRequest::PAYOUT_REFUNDED]))
            ->sum('amount'), 2);

        return [
            'day' => $day, 'minimum' => $minimum, 'daily_limit' => $limit,
            'used' => $used, 'remaining' => max(0, round($limit - $used, 2)),
            'card_limit' => $cards, 'support_url' => route('contact.index'),
        ];
    }

    public function purchase(User $user, WithdrawalCard $card, array $terms): WithdrawalCardPurchase
    {
        return DB::transaction(function () use ($user, $card, $terms) {
            $buyer = User::lockForUpdate()->findOrFail($user->id);
            $offer = WithdrawalCard::lockForUpdate()->findOrFail($card->id);
            if (! $buyer->isActive() || $buyer->team_paused_at || ! $buyer->canOrder() || ! $buyer->canWithdraw()) {
                throw new DomainException(__('withdrawal_cards.unavailable'));
            }
            if (! self::available() || ! $offer->is_active || $offer->terms() !== $terms) {
                throw new DomainException(__('withdrawal_cards.changed'));
            }
            if (WithdrawalCardPurchase::where('user_id', $buyer->id)->where('withdrawal_card_id', $offer->id)->exists()) {
                throw new DomainException(__('withdrawal_cards.already_owned'));
            }

            $wallet = Wallet::where('user_id', $buyer->id)->where('type', Wallet::TYPE_RECHARGE)->lockForUpdate()->first();
            if (! $wallet || $wallet->balance < $offer->price) {
                throw new DomainException(__('withdrawal_cards.insufficient'));
            }

            $purchase = WithdrawalCardPurchase::create([
                'user_id' => $buyer->id, 'withdrawal_card_id' => $offer->id,
                'price' => $offer->price, 'daily_limit' => $offer->daily_limit,
                'expires_at' => $offer->duration_days ? now()->addDays($offer->duration_days) : null,
            ]);
            $this->walletService->debit(
                $buyer, Wallet::TYPE_RECHARGE, 'withdrawal_card_purchase', $offer->price, $purchase,
                __('withdrawal_cards.names.'.$offer->code),
            );

            return $purchase;
        }, 3);
    }
}
