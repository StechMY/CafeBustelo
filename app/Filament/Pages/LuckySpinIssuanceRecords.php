<?php

namespace App\Filament\Pages;

use App\Models\LuckySpinDraw;
use App\Models\User;
use App\Services\LuckySpinService;
use App\Services\Settings\LuckySpinSettings;
use App\Support\FilamentSupportScope;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

class LuckySpinIssuanceRecords extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.lucky-spin-records';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-ticket';
    protected static ?int $navigationSort = 31;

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
        return __('lucky_spin.issued');
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public function table(Table $table): Table
    {
        $settings = LuckySpinSettings::read();
        $threshold = $settings['threshold'];
        $totals = app(LuckySpinService::class)->deposits($settings)->groupBy('user_id')
            ->selectRaw('user_id, SUM(amount) as total, MAX(paid_at) as last_paid')
            ->selectRaw('SUM(CASE WHEN paid_at < ? THEN amount ELSE 0 END) as retroactive', [$settings['first_enabled_at'] ?? null]);
        $earned = fn ($amount) => intdiv((int) round($amount * 100), $threshold * 100);
        $users = User::query()->where('is_virtual', false)->joinSub($totals, 'totals', 'users.id', '=', 'totals.user_id')
            ->select('users.*', 'totals.total', 'totals.last_paid', 'totals.retroactive')
            ->selectSub(LuckySpinDraw::selectRaw('count(*)')->whereColumn('user_id', 'users.id')->where('is_virtual', false), 'spent');

        return $table->query(FilamentSupportScope::applyToUsersQuery($users))
            ->emptyStateHeading(__('lucky_spin.no_grants'))
            ->defaultSort('last_paid', 'desc')
            ->columns([
                TextColumn::make('username')->label(__('filament.username'))->searchable()->color('primary')
                    ->action(Action::make('details')->modalHeading(fn (User $record) => $record->username)
                        ->modalSubmitAction(false)->modalCancelActionLabel(__('lucky_spin.close'))
                        ->modalContent(function (User $record) use ($settings, $threshold) {
                            abort_unless(static::canAccess() && FilamentSupportScope::canAccessUser($record), 403);
                            $rows = app(LuckySpinService::class)->deposits($settings, $record->id)
                                ->orderBy('paid_at')->orderBy('source')->orderBy('id')->get();

                            return view('filament.pages.lucky-spin-deposits', compact('rows', 'settings', 'threshold'));
                        })),
                TextColumn::make('total')->label(__('lucky_spin.total'))->numeric()->sortable(),
                TextColumn::make('earned')->label(__('lucky_spin.earned'))->state(fn (User $record) => $earned($record->total))->sortable(['total']),
                TextColumn::make('backfilled')->label(__('lucky_spin.backfill'))->state(fn (User $record) => $earned($record->retroactive))->sortable(['retroactive']),
                TextColumn::make('spent')->label(__('lucky_spin.spent'))->sortable(),
                TextColumn::make('remaining')->label(__('lucky_spin.remaining'))->state(fn (User $record) => max(0, $earned($record->total) - $record->spent)),
                TextColumn::make('last_paid')->label(__('lucky_spin.paid'))->dateTime()->timezone(LuckySpinSettings::TIMEZONE)->sortable(),
            ]);
    }
}
