<?php

namespace App\Filament\Pages;

use App\Models\WithdrawalCardPurchase;
use App\Services\WithdrawalCardService;
use App\Support\FilamentSupportScope;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

class WithdrawalCardRecords extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.withdrawal-cards';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-receipt-percent';
    protected static ?int $navigationSort = 82;

    public static function canAccess(): bool
    {
        return WithdrawalCards::canAccess();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return WithdrawalCards::getNavigationGroup();
    }

    public static function getNavigationLabel(): string
    {
        return __('withdrawal_cards.records');
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public function table(Table $table): Table
    {
        return $table->query(FilamentSupportScope::applyToUserOwnedQuery(WithdrawalCardPurchase::query()))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('user.username')->label(__('filament.username'))->searchable(),
                TextColumn::make('card.code')->label(__('withdrawal_cards.title'))
                    ->formatStateUsing(fn ($state) => __('withdrawal_cards.names.'.$state)),
                TextColumn::make('price')->label(__('filament.purchase_price'))->numeric(0)->suffix(' VND'),
                TextColumn::make('daily_limit')->label(__('withdrawal_cards.limit'))->numeric(0)->suffix(' VND'),
                TextColumn::make('created_at')->label(__('withdrawal_cards.purchased'))->dateTime()
                    ->timezone(WithdrawalCardService::TIMEZONE)->sortable(),
                TextColumn::make('expires_at')->label(__('svip.expires_at'))->dateTime()
                    ->timezone(WithdrawalCardService::TIMEZONE)->placeholder(__('svip.lifetime')),
            ]);
    }
}
