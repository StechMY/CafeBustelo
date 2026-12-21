<?php

namespace App\Http\Controllers;

use App\Models\Wallet;
use App\Models\WithdrawalCard;
use App\Models\WithdrawalCardPurchase;
use App\Services\WithdrawalCardService;
use App\Support\Api\ApiResponse;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WithdrawalCardController extends Controller
{
    public function index(Request $request): View|JsonResponse
    {
        $user = $request->user();
        $cardMinimum = (float) $user->currentVipLevel()?->min_withdraw_amount;
        $quota = WithdrawalCardService::quota($user, $cardMinimum);
        abort_unless($quota && ($quota['sales_open'] || $quota['has_cards']), 404);

        $owned = WithdrawalCardPurchase::where('user_id', $user->id)->get()->keyBy('withdrawal_card_id');
        $cards = WithdrawalCard::whereIn('id', $owned->keys())
            ->when($quota['sales_open'], fn ($query) => $query->orWhere('is_active', true))
            ->orderBy('id')->get()->map(function (WithdrawalCard $card) use ($owned) {
                $purchase = $owned->get($card->id);
                $expiry = $purchase?->expires_at?->timezone(WithdrawalCardService::TIMEZONE);

                return [
                    'id' => $card->id, 'code' => $card->code,
                    'name' => __('withdrawal_cards.names.'.$card->code),
                    'image' => asset('images/withdrawal-cards/'.$card->code.'.webp'),
                    'price' => $purchase?->price ?? $card->price,
                    'daily_limit' => $purchase?->daily_limit ?? $card->daily_limit,
                    'duration_days' => $purchase ? null : $card->duration_days,
                    'purchased_at' => $purchase?->created_at->timezone(WithdrawalCardService::TIMEZONE)->toIso8601String(),
                    'expires_at' => $expiry?->toIso8601String(),
                    'expired' => $expiry && $expiry->lessThanOrEqualTo(now()),
                ];
            });

        $data = [
            'quota' => $quota, 'cards' => $cards,
            'card_minimum' => $cardMinimum,
            'balance' => (float) Wallet::where('user_id', $user->id)->where('type', Wallet::TYPE_RECHARGE)->value('balance'),
        ];

        return $request->is('api/*') ? ApiResponse::success($data) : view('withdraw.cards', $data);
    }

    public function purchase(Request $request, WithdrawalCard $card, WithdrawalCardService $service): RedirectResponse|JsonResponse
    {
        abort_unless(WithdrawalCardService::available(), 404);
        $data = $request->validate([
            'confirm' => ['accepted'],
            'price' => ['required', 'integer', 'min:1'],
            'daily_limit' => ['required', 'integer', 'min:1'],
            'duration_days' => ['nullable', 'integer', 'min:1'],
            'wallet_type' => ['sometimes', 'in:recharge'],
        ]);

        try {
            $purchase = $service->purchase($request->user(), $card, [
                'price' => (int) $data['price'], 'daily_limit' => (int) $data['daily_limit'],
                'duration_days' => isset($data['duration_days']) ? (int) $data['duration_days'] : null,
            ]);
        } catch (DomainException $e) {
            return $request->is('api/*') ? ApiResponse::error($e->getMessage(), [], 409)
                : to_route('withdrawal-cards.index')->with('error', $e->getMessage());
        }

        return $request->is('api/*')
            ? ApiResponse::success(['purchase_id' => $purchase->id, 'quota' => WithdrawalCardService::quota($request->user())], __('withdrawal_cards.success'), 201)
            : to_route('withdrawal-cards.index')->with('selectedCard', $card->id)->with('success', __('withdrawal_cards.success'));
    }
}
