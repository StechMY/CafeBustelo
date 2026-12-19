<?php

namespace App\Filament\Pages;

use App\Models\LuckySpinDraw;
use App\Services\Settings\LuckySpinSettings;
use App\Support\FilamentSupportScope;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use UnitEnum;

class LuckySpinDrawRecords extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.lucky-spin-records';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-trophy';
    protected static ?int $navigationSort = 32;

    public static function canAccess(): bool
    {
        return LuckySpinPrizes::canAccess();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('filament.activities_and_rewards');
    }

    public static function getNavigationLabel(): string
    {
        return __('lucky_spin.draws');
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public function table(Table $table): Table
    {
        return $table->query(FilamentSupportScope::applyToUserOwnedQuery(LuckySpinDraw::query()))
            ->emptyStateHeading(__('lucky_spin.no_draws'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('user.username')->label(__('filament.username'))->searchable(),
                TextColumn::make('reward')->label(__('lucky_spin.name'))
                    ->state(fn (LuckySpinDraw $record) => LuckySpinSettings::display($record->prize)[2]),
                TextColumn::make('prize.type')->label(__('lucky_spin.type'))->formatStateUsing(fn ($state) => __('lucky_spin.types.'.$state)),
                TextColumn::make('prize.value')->label(__('lucky_spin.value'))->numeric(),
                IconColumn::make('is_virtual')->label(__('filament.virtual'))->boolean(),
                TextColumn::make('created_at')->label(__('red_packet.drawn_at'))->dateTime()->timezone(LuckySpinSettings::TIMEZONE)->sortable(),
            ])->filters([TernaryFilter::make('is_virtual')->label(__('filament.virtual'))]);
    }
}
