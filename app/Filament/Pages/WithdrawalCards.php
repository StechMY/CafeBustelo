<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use App\Models\WithdrawalCard;
use App\Services\WithdrawalCardService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

class WithdrawalCards extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.withdrawal-cards';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';
    protected static ?int $navigationSort = 81;

    public static function canAccess(): bool
    {
        $admin = Filament::auth()->user();

        return $admin && ($admin->isSuperAdmin() || $admin->can('Manage:WithdrawalCard'));
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('filament.platform_management');
    }

    public static function getNavigationLabel(): string
    {
        return __('withdrawal_cards.title');
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        $rules = WithdrawalCardService::rules();
        $schedule = WithdrawalCardService::schedule();

        return __('withdrawal_cards.schedule', [
            'switch' => $schedule['enabled'] ? __('withdrawal_cards.on') : __('withdrawal_cards.off'),
            'start' => $schedule['starts_at'],
            'end' => $schedule['ends_at'] ? __('withdrawal_cards.end_at', ['time' => $schedule['ends_at']]) : __('withdrawal_cards.no_end'),
            'minimum' => number_format($rules['minimum']),
            'limit' => number_format($rules['daily_limit']),
        ]).' '.__('withdrawal_cards.settings_help')
            .(WithdrawalCardService::hasSupport() ? '' : ' '.__('withdrawal_cards.support_offline'));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('schedule')->label(__('withdrawal_cards.schedule_title'))->icon('heroicon-o-calendar-days')
                ->authorize(fn () => static::canAccess())
                ->modalDescription(__('withdrawal_cards.schedule_help'))
                ->fillForm(fn () => WithdrawalCardService::schedule())
                ->schema([
                    Toggle::make('enabled')->label(__('withdrawal_cards.enable_sales')),
                    DateTimePicker::make('starts_at')->label(__('withdrawal_cards.starts_at'))->required()
                        ->format('Y-m-d H:i:s')->timezone(config('app.timezone'))->seconds(false),
                    DateTimePicker::make('ends_at')->label(__('withdrawal_cards.ends_at'))->nullable()->after('starts_at')
                        ->format('Y-m-d H:i:s')->timezone(config('app.timezone'))->seconds(false),
                ])
                ->action(function (array $data) {
                    WithdrawalCardService::saveSchedule($data);
                    Notification::make()->title(__('withdrawal_cards.schedule_saved'))->success()->send();
                }),
            Action::make('rules')->label(__('withdrawal_cards.rules'))->icon('heroicon-o-adjustments-horizontal')
                ->authorize(fn () => static::canAccess())
                ->modalDescription(__('withdrawal_cards.rules_help'))
                ->fillForm(fn () => WithdrawalCardService::rules())
                ->schema([
                    TextInput::make('minimum')->label(__('withdraw.min_withdraw_amount'))->required()
                        ->integer()->minValue(0)->maxValue(99999999)->suffix('VND'),
                    TextInput::make('daily_limit')->label(__('withdrawal_cards.limit'))->required()
                        ->integer()->minValue(1)->maxValue(999999999999)->gte('minimum')->suffix('VND'),
                ])
                ->action(function (array $data) {
                    Setting::setValue('withdrawal_cards', json_encode([
                        'minimum' => (int) $data['minimum'], 'daily_limit' => (int) $data['daily_limit'],
                    ], JSON_THROW_ON_ERROR));
                    Notification::make()->title(__('withdrawal_cards.saved'))->success()->send();
                }),
            Action::make('records')->label(__('withdrawal_cards.records'))->color('gray')
                ->url(WithdrawalCardRecords::getUrl()),
        ];
    }

    public function table(Table $table): Table
    {
        return $table->query(WithdrawalCard::query())->defaultSort('id')->paginated(false)
            ->recordTitle(fn (WithdrawalCard $record) => __('withdrawal_cards.names.'.$record->code))
            ->columns([
                ImageColumn::make('image')->label('')->imageHeight(48)
                    ->state(fn (WithdrawalCard $record) => asset('images/withdrawal-cards/'.$record->code.'.webp')),
                TextColumn::make('code')->label(__('withdrawal_cards.title'))
                    ->formatStateUsing(fn ($state) => __('withdrawal_cards.names.'.$state))->weight('bold'),
                TextColumn::make('price')->label(__('filament.purchase_price'))->numeric(0)->suffix(' VND'),
                TextColumn::make('daily_limit')->label(__('withdrawal_cards.limit'))->numeric(0)->suffix(' VND'),
                TextColumn::make('duration_days')->label(__('withdrawal_cards.duration'))
                    ->placeholder(__('svip.lifetime'))
                    ->formatStateUsing(fn ($state) => $state.' '.__('svip.days')),
                IconColumn::make('is_active')->label(__('withdrawal_cards.on_sale'))->boolean(),
            ])
            ->recordActions([
                EditAction::make()->authorize(fn () => static::canAccess())->schema([
                    TextInput::make('price')->label(__('filament.purchase_price'))
                        ->required()->integer()->minValue(1)->maxValue(999999999999)->suffix('VND'),
                    TextInput::make('daily_limit')->label(__('withdrawal_cards.limit'))
                        ->required()->integer()->minValue(1)->maxValue(999999999999)->suffix('VND'),
                    TextInput::make('duration_days')->label(__('withdrawal_cards.duration'))
                        ->nullable()->integer()->minValue(1)->maxValue(65535)
                        ->placeholder(__('svip.lifetime')),
                    Toggle::make('is_active')->label(__('withdrawal_cards.on_sale')),
                ]),
            ]);
    }
}
