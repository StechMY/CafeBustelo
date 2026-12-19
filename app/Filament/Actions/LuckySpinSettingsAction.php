<?php

namespace App\Filament\Actions;

use App\Filament\Pages\LuckySpinDrawRecords;
use App\Filament\Pages\LuckySpinIssuanceRecords;
use App\Filament\Pages\LuckySpinPrizes;
use App\Services\Settings\LuckySpinSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Illuminate\Support\Arr;

class LuckySpinSettingsAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->label(__('lucky_spin.title'))->icon('heroicon-o-sparkles')->color('danger')
            ->visible(fn () => LuckySpinPrizes::canAccess())
            ->authorize(fn () => LuckySpinPrizes::canAccess())
            ->modalDescription(__('lucky_spin.schedule_help'))
            ->fillForm(fn () => Arr::except(LuckySpinSettings::read(), ['prizes', 'first_enabled_at']))
            ->schema([
                Toggle::make('enabled')->label(__('lucky_spin.enable')),
                DateTimePicker::make('starts_at')->label(__('lucky_spin.starts'))->required()->seconds(false),
                DateTimePicker::make('ends_at')->label(__('lucky_spin.ends'))->required()->seconds(false)->after('starts_at'),
                TextInput::make('threshold')->label(__('lucky_spin.threshold'))->required()->integer()->minValue(1)->suffix('VND'),
            ])
            ->extraModalFooterActions([
                Action::make('pool')->label(__('lucky_spin.pool'))->color('gray')->url(fn () => LuckySpinPrizes::getUrl()),
                Action::make('issued')->label(__('lucky_spin.issued'))->color('gray')->url(fn () => LuckySpinIssuanceRecords::getUrl()),
                Action::make('draws')->label(__('lucky_spin.draws'))->color('gray')->url(fn () => LuckySpinDrawRecords::getUrl()),
            ])
            ->action(function (array $data): void {
                LuckySpinSettings::save($data);
                Notification::make()->title(__('lucky_spin.saved'))->success()->send();
            });
    }
}
