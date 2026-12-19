<?php

namespace App\Filament\Pages;

use App\Services\Settings\LuckySpinSettings;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use UnitEnum;

class LuckySpinPrizes extends Page
{
    protected string $view = 'filament.pages.lucky-spin-prizes';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-sparkles';
    protected static ?int $navigationSort = 30;
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $admin = Filament::auth()->user();

        return $admin && ($admin->isSuperAdmin() || $admin->can('Manage:LuckySpin'));
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('filament.activities_and_rewards');
    }

    public static function getNavigationLabel(): string
    {
        return __('lucky_spin.pool');
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return __('lucky_spin.pool_help');
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->form->fill(['prizes' => LuckySpinSettings::read()['prizes']]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Repeater::make('prizes')->hiddenLabel()->addable(false)->deletable(false)->reorderable(false)
                ->collapsible()->itemNumbers()->columns(4)
                ->itemLabel(fn (array $state) => LuckySpinSettings::display($state)[2].' · '.($state['percent'] ?? 0).'%')
                ->schema([
                    Select::make('art')->label(__('lucky_spin.icon'))->required()
                        ->options(collect(LuckySpinSettings::ART)->mapWithKeys(fn ($key) => [$key => __('lucky_spin.icons.'.$key)]))->live(),
                    Select::make('type')->label(__('lucky_spin.type'))->options(__('lucky_spin.types'))->required()->live(),
                    TextInput::make('value')->label(__('lucky_spin.value'))->numeric()->step(0.01)
                        ->required(fn (Get $get) => in_array($get('type'), ['cash', 'coupon']))
                        ->disabled(fn (Get $get) => !in_array($get('type'), ['cash', 'coupon']))
                        ->minValue(fn (Get $get) => match ($get('type')) { 'coupon' => 0.01, 'cash' => 1, default => 0 })
                        ->maxValue(fn (Get $get) => $get('type') === 'coupon' ? 100 : 999999999999)
                        ->suffix(fn (Get $get) => $get('type') === 'coupon' ? '%' : 'VND'),
                    TextInput::make('percent')->label(__('lucky_spin.percent'))->required()->numeric()->step(.01)
                        ->minValue(0)->maxValue(100)->suffix('%')->live(onBlur: true),
                    TextInput::make('name')->label(__('lucky_spin.name'))->maxLength(120)->columnSpan(2),
                    TextInput::make('label')->label(__('lucky_spin.label'))->maxLength(8),
                    TextInput::make('stock')->label(__('lucky_spin.stock'))->integer()->minValue(0)->placeholder('∞'),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        LuckySpinSettings::save(['prizes' => $this->form->getState()['prizes']]);
        $this->mount();
        Notification::make()->title(__('lucky_spin.saved'))->success()->send();
    }
}
