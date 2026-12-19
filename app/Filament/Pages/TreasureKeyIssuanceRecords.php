<?php

namespace App\Filament\Pages;

use App\Filament\Resources\TreasureChestClaims\TreasureChestClaimResource;
use App\Models\TreasureChestClaim;
use App\Models\TreasureKeyEntry;
use App\Models\User;
use App\Services\TreasureChestService;
use App\Support\FilamentSupportScope;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use UnitEnum;

class TreasureKeyIssuanceRecords extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.treasure-key-issuance-records';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-key';
    protected static ?int $navigationSort = 27;

    #[Locked]
    public ?User $recipient = null;

    public static function canAccess(): bool
    {
        return TreasureChestClaimResource::canViewAny();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('filament.activities_and_rewards');
    }

    public static function getNavigationLabel(): string
    {
        return __('treasure_chest.issuance_records');
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        if (request()->has('recipient')) {
            $this->recipient = FilamentSupportScope::applyToUsersQuery(User::query())
                ->findOrFail(request()->integer('recipient'));
            $this->tableFilters = [
                'round_number' => ['value' => request()->integer('round') ?: null],
                'source' => ['value' => request()->query('source')],
            ];
        }
    }

    public function getTitle(): string
    {
        return $this->recipient ? __('treasure_chest.issuance_details', ['username' => $this->recipient->username]) : static::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return __($this->recipient ? 'treasure_chest.issuance_detail_help' : 'treasure_chest.issuance_help', ['timezone' => config('app.timezone')]);
    }

    public function getBreadcrumbs(): array
    {
        return $this->recipient
            ? [static::getUrl() => static::getNavigationLabel(), $this->recipient->username]
            : parent::getBreadcrumbs();
    }

    public function getTableRecordKey(Model|array $record): string
    {
        return $this->recipient ? $record->source.'-'.$record->id : $record->round_number.'-'.$record->user_id;
    }

    private function sources(): array
    {
        return [
            'backfill' => __('treasure_chest.backfill_keys'),
            'live' => __('treasure_chest.live_keys'),
            'manual' => __('treasure_chest.history_manual'),
            'chest' => __('treasure_chest.history_chest'),
            'legacy' => __('red_packet.legacy_issuance'),
        ];
    }

    private function grants(): Builder
    {
        $fields = ['id', 'user_id', 'round_number', 'keys', 'created_at'];
        $entries = TreasureKeyEntry::query()->select($fields)->addSelect(['invited_user_id', 'user_product_id'])
            ->selectRaw("NULL AS chest_number, CASE
                WHEN is_backfill = 1 THEN 'backfill'
                WHEN is_backfill = 0 THEN 'live'
                WHEN invited_user_id IS NULL AND user_product_id IS NULL THEN 'manual'
                ELSE 'legacy' END AS source");
        $claims = TreasureChestClaim::query()->select($fields)->where('keys', '>', 0)
            ->selectRaw("NULL AS invited_user_id, NULL AS user_product_id, chest_number, 'chest' AS source");

        if ($this->recipient) {
            abort_unless(FilamentSupportScope::canAccessUser($this->recipient), 403);
            $entries->where('user_id', $this->recipient->id);
            $claims->where('user_id', $this->recipient->id);
        }

        return TreasureKeyEntry::query()->fromSub($entries->unionAll($claims), 'treasure_key_entries');
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);
        $table = $this->recipient ? $this->detailTable($table) : $this->summaryTable($table);

        return $table->filters([
            SelectFilter::make('round_number')->label(__('treasure_chest.round'))
                ->options(fn (): array => collect(range(TreasureChestService::currentRound(), 1))
                    ->mapWithKeys(fn (int $round): array => [$round => __('treasure_chest.round_number', ['number' => $round])])->all()),
            SelectFilter::make('source')->label(__('red_packet.issuance_type'))
                ->placeholder(__('red_packet.all_issuances'))->options($this->sources()),
        ], layout: FiltersLayout::AboveContent)->filtersFormColumns(2);
    }

    private function summaryTable(Table $table): Table
    {
        $query = $this->grants()->join('users', 'users.id', '=', 'treasure_key_entries.user_id')
            ->select('user_id', 'users.username', 'round_number')
            ->selectRaw('SUM(treasure_key_entries.keys) AS total_keys')
            ->groupBy('user_id', 'users.username', 'round_number');
        $columns = [
            TextColumn::make('round_number')->label(__('treasure_chest.round'))->sortable(),
            TextColumn::make('username')->label(__('filament.username'))->searchable()->sortable()->color('primary')
                ->url(fn (TreasureKeyEntry $record): string => static::getUrl([
                    'recipient' => $record->user_id, 'round' => $record->round_number,
                    'source' => $this->getTableFilterState('source')['value'] ?? null,
                ])),
            TextColumn::make('total_keys')->label(__('treasure_chest.total_keys'))->sortable(),
        ];
        foreach ($this->sources() as $source => $label) {
            $query->selectRaw("SUM(CASE WHEN source = ? THEN treasure_key_entries.keys ELSE 0 END) AS {$source}_keys", [$source]);
            $columns[] = TextColumn::make($source.'_keys')->label($label)->sortable();
        }

        return $table->query(FilamentSupportScope::applyToUserOwnedQuery($query))->columns($columns)
            ->defaultKeySort(false)->defaultSort(fn (Builder $query) => $query
                ->orderByDesc('round_number')->orderByDesc('total_keys')->orderBy('user_id'));
    }

    private function detailTable(Table $table): Table
    {
        return $table->query($this->grants()->with(['invitee:id,username', 'purchase:id,product_id,meta,purchased_at']))
            ->defaultSort('created_at', 'desc')->columns([
                TextColumn::make('round_number')->label(__('treasure_chest.round'))->sortable(),
                TextColumn::make('source')->label(__('red_packet.issuance_type'))->badge()
                    ->formatStateUsing(fn (TreasureKeyEntry $record): string => $record->chest_number
                        ? __('treasure_chest.chest_number', ['number' => $record->chest_number])
                        : $this->sources()[$record->source]),
                TextColumn::make('keys')->label(__('treasure_chest.keys'))->sortable(),
                TextColumn::make('invitee.username')->label(__('treasure_chest.invited_buyer'))->searchable()->placeholder('—'),
                TextColumn::make('product')->label(__('treasure_chest.product'))->placeholder('—')
                    ->state(function (TreasureKeyEntry $record): ?string {
                        $purchase = $record->purchase;
                        if (! $purchase) {
                            return null;
                        }
                        $labels = array_filter([$purchase->meta['product_code_snapshot'] ?? null, $purchase->meta['product_name_snapshot'] ?? null]);

                        return $labels ? implode(' · ', array_unique($labels)) : '#'.$purchase->product_id;
                    }),
                TextColumn::make('purchase.purchased_at')->label(__('filament.purchased_at'))
                    ->dateTime('Y-m-d H:i:s', config('app.timezone'))->placeholder('—'),
                TextColumn::make('created_at')->label(__('treasure_chest.issued_at'))
                    ->dateTime('Y-m-d H:i:s', config('app.timezone'))->sortable(),
            ]);
    }
}
