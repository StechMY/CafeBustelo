<?php

namespace App\Filament\Resources\WithdrawRequests\Actions;

use App\Models\WithdrawRequest;
use App\Services\WithdrawService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Throwable;

class UnlockFailedCreationAction
{
    public static function make(): Action
    {
        return Action::make('unlock_failed_creation')
            ->label(__('withdraw.manual_unlock'))
            ->icon('heroicon-o-lock-open')
            ->color('warning')
            ->authorize(fn (WithdrawRequest $record): bool => Gate::allows('cancelGateway', $record))
            ->visible(fn (WithdrawRequest $record): bool => $record->unlockableCreationAttempt() !== null)
            ->requiresConfirmation()
            ->modalDescription(fn (WithdrawRequest $record): string => __('withdraw.manual_unlock_confirmation', [
                'order' => $record->id,
                'amount' => config('app.currency').' '.number_format((float) $record->amount, 2),
                'user' => $record->user->username,
            ]))
            ->modalSubmitActionLabel(__('withdraw.manual_unlock'))
            ->form([Textarea::make('reason')->label(__('withdraw.manual_resolution_reason'))->required()->maxLength(1000)])
            ->action(function (WithdrawRequest $record, array $data): void {
                try {
                    app(WithdrawService::class)->unlockFailedCreation($record, Filament::auth()->user(), $data['reason'], request()->ip());
                    Notification::make()->title(__('withdraw.cancelled_and_refunded'))->success()->send();
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->title(__('withdraw.cancel_failed'))->body(__('withdraw.manual_unlock_failed'))->danger()->send();
                }

                $record->refresh();
            });
    }
}
