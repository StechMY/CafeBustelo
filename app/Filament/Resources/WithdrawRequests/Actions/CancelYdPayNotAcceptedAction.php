<?php

namespace App\Filament\Resources\WithdrawRequests\Actions;

use App\Models\WithdrawRequest;
use App\Services\PaymentGateway\YdPayGateway;
use App\Services\PaymentGateway\YdPayWithdrawalService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Throwable;

class CancelYdPayNotAcceptedAction
{
    public static function make(): Action
    {
        return Action::make('cancel_ydpay_not_accepted')
            ->label(__('ydpay.cancel_not_accepted'))
            ->icon('heroicon-o-arrow-uturn-left')->color('danger')
            ->authorize(fn (WithdrawRequest $record): bool => Gate::allows('cancelGateway', $record))
            ->visible(fn (WithdrawRequest $record): bool => app(YdPayWithdrawalService::class)->canCancelNotAccepted($record))
            ->disabled(fn (): bool => ! app(YdPayGateway::class)->isAvailable('withdraw'))
            ->requiresConfirmation()
            ->modalDescription(fn (WithdrawRequest $record): string => __('withdraw.manual_unlock_confirmation', [
                'order' => $record->id,
                'amount' => config('app.currency').' '.number_format((float) $record->amount, 2),
                'user' => $record->user->username,
            ]))
            ->modalSubmitActionLabel(__('ydpay.cancel_not_accepted'))
            ->form([
                TextInput::make('merchant_order_id')->label(__('withdraw.merchant_order_id'))
                    ->default(fn (WithdrawRequest $record): string => $record->gateway_current_merchant_order_id)
                    ->readOnly()->required(),
                Textarea::make('provider_confirmation')->label(__('withdraw.provider_confirmation'))
                    ->placeholder(__('ydpay.optional'))->maxLength(2000),
                Textarea::make('reason')->label(__('withdraw.cancellation_reason'))
                    ->placeholder(__('ydpay.optional'))->maxLength(1000),
                Checkbox::make('confirmed')->label(__('ydpay.cancel_not_accepted_acknowledgement'))->accepted()->required(),
            ])
            ->action(function (WithdrawRequest $record, array $data): void {
                try {
                    app(YdPayWithdrawalService::class)->cancelNotAccepted($record, Filament::auth()->user(),
                        $data['merchant_order_id'], $data['provider_confirmation'] ?? null, $data['reason'] ?? null,
                        (bool) ($data['confirmed'] ?? false), request()->ip());
                    Notification::make()->title(__('withdraw.cancelled_and_refunded'))->success()->send();
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->title(__('withdraw.cancel_failed'))->body(__('withdraw.manual_unlock_failed'))->danger()->send();
                }
                $record->refresh();
            });
    }
}
