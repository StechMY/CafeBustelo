<?php

namespace App\Filament\Resources\Products\Tables;

use App\Models\Product;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ProductsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('image_path')
                    ->defaultImageUrl(fn (Product $record) => $record->image_path ? null : $record->image_url)
                    ->label(__('filament.image'))
                    ->disk('do_spaces')
                    ->visibility('public')
                    ->checkFileExistence(false)
                    ->extraImgAttributes(['loading' => 'lazy', 'decoding' => 'async'])
                    ->square()
                    ->size(56),

                TextColumn::make('name')
                    ->label(__('filament.name'))
                    ->searchable()
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        // Sort the numeric suffix separately so LP2 precedes LP10 across pages.
                        if ($query->getConnection()->getDriverName() === 'sqlite') {
                            $prefix = "rtrim(name, '0123456789')";
                            $number = "cast(substr(name, length($prefix) + 1) as integer)";
                        } else {
                            $prefix = "regexp_replace(name, '[0-9]+$', '')";
                            $number = "cast(regexp_substr(name, '[0-9]+$') as unsigned)";
                        }

                        return $query->orderBy(DB::raw("lower($prefix)"), $direction)
                            ->orderBy(DB::raw($number), $direction)
                            ->orderBy('name', $direction);
                    })
                    ->weight('bold')
                    ->description(fn(Product $record): string => $record->code),

                TextColumn::make('price')
                    ->label(__('filament.price'))
                    ->prefix(config('app.currency') . " ")
                    ->sortable(),

                TextColumn::make('max_purchase_per_user')
                    ->formatStateUsing(fn (Product $record) => $record->maxPurchasePerUser() ?? '∞')
                    ->label(__('filament.max_purchase_per_user'))
                    ->sortable(),

                TextColumn::make('min_vip_level')
                    ->label(__('filament.min_vip_level'))
                    ->formatStateUsing(fn($state): string => 'LV' . $state . '+')
                    ->placeholder(__('filament.no_vip_level_requirement'))
                    ->sortable(),

                TextColumn::make('daily_income')
                    ->label(__('filament.daily'))
                    ->prefix(config('app.currency') . " ")
                    ->sortable(),

                TextColumn::make('duration_days')
                    ->label(__('filament.days'))
                    ->suffix(fn(): string => ' ' . __('filament.days'))
                    ->numeric()
                    ->sortable(),
                TextColumn::make('product_type')
                    ->label(__('filament.product_type'))
                    ->badge()
                    ->formatStateUsing(fn(?string $state): string => Product::typeOptions()[$state] ?? str((string) $state)->headline())
                    ->sortable(),

                TextColumn::make('available_days')
                    ->label(__('filament.available_days'))
                    ->state(function (Product $record): string {
                        $days = $record->available_days ?? [];

                        if (!is_array($days)) {
                            $days = json_decode((string) $days, true) ?: [];
                        }

                        if ($days === []) {
                            return __('filament.everyday');
                        }

                        return collect($days)
                            ->map(fn($day) => Product::weekdayOptions()[(int) $day] ?? $day)
                            ->join(', ');
                    })
                    ->toggleable(),
                    
                TextColumn::make('stock_quantity')
                    ->label(__('filament.stock'))
                    ->state(fn(Product $record): string => $record->stock_quantity === null
                        ? __('filament.unlimited')
                        : "{$record->sold_quantity} / {$record->stock_quantity}")
                    ->toggleable(),

                TextColumn::make('daily_limit')
                    ->label(__('filament.daily_limit'))
                    ->placeholder(__('filament.unlimited'))
                    ->numeric()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('claim_interval_hours')
                    ->label(__('filament.claim_interval_hours'))
                    ->suffix(' h')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('effective_total_claims')
                    ->label(__('filament.total_claims'))
                    ->state(fn(Product $record): int => $record->effectiveTotalClaims())
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('extra_points')
                    ->label(__('filament.extra_points'))
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('total_income')
                    ->label(__('filament.total_income'))
                    ->state(fn(Product $record): float => (float) $record->daily_income * (int) $record->duration_days)
                    ->prefix(config('app.currency') . " "),

                TextColumn::make('upgrade_bonus')
                    ->label(__('filament.upgrade_bonus'))
                    ->prefix(config('app.currency') . " ")
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('invite_bonus')
                    ->label(__('filament.invite_bonus'))
                    ->prefix(config('app.currency') . " ")
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('status')
                    ->label(__('filament.status'))
                    ->badge()
                    ->color(fn(?string $state): string => match ($state) {
                        'active' => 'success',
                        'inactive' => 'gray',
                        default => 'warning',
                    })
                    ->searchable()
                    ->sortable(),

                TextColumn::make('sort_order')
                    ->label(__('filament.sort'))
                    ->numeric()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('created_at')
                    ->label(__('filament.created'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('updated_at')
                    ->label(__('filament.updated'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('deleted_at')
                    ->label(__('filament.deleted'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name', 'asc')
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'active' => __('filament.active'),
                        'inactive' => __('filament.inactive'),
                    ]),

                TrashedFilter::make(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make(),
                RestoreAction::make(),
                ForceDeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ]);
    }
}
