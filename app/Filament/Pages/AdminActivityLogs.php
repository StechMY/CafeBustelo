<?php

namespace App\Filament\Pages;

use App\Models\AdminActivityLog;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use UnitEnum;

class AdminActivityLogs extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.admin-activity-logs';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?int $navigationSort = 91;

    public static function canAccess(): bool
    {
        $admin = auth('admin')->user();

        return $admin?->status === 'active' && ($admin->isSuperAdmin() || $admin->can('View:AdminActivityLog'));
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('filament.system_management');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin_activity.title');
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);

        return $table
            ->query(AdminActivityLog::query())
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label(__('admin_activity.time'))->dateTime('Y-m-d H:i:s')->sortable(),
                TextColumn::make('admin_username')->label(__('filament.admin'))->searchable(['admin_username', 'admin_id'])
                    ->description(fn (AdminActivityLog $record) => '#'.$record->admin_id),
                TextColumn::make('event')->label(__('admin_activity.event'))->badge()
                    ->formatStateUsing(fn (string $state) => __('admin_activity.events.'.$state))
                    ->color(fn (string $state) => match ($state) {
                        'deleted', 'forceDeleted' => 'danger',
                        'created', 'restored' => 'success',
                        default => 'warning',
                    }),
                TextColumn::make('subject_type')->label(__('admin_activity.subject'))
                    ->searchable(['subject_type', 'subject_label', 'subject_id'])
                    ->formatStateUsing(fn (AdminActivityLog $record) => self::labelFor($record->subject_type).' #'.$record->subject_id)
                    ->description(fn (AdminActivityLog $record) => $record->subject_label),
                TextColumn::make('differences')->label(__('admin_activity.changes'))
                    ->state(fn (AdminActivityLog $record) => $this->describeChanges($record))
                    ->listWithLineBreaks()->limitList(3)->expandableLimitedList()->wrap(),
                TextColumn::make('ip_address')->label(__('filament.ip_address'))->searchable(),
            ])
            ->filters([
                SelectFilter::make('event')->label(__('admin_activity.event'))->options(__('admin_activity.events')),
            ]);
    }

    private function describeChanges(AdminActivityLog $record): array
    {
        $lines = [];
        $changes = $record->differences;
        // Keep the price visible in the collapsed list, even for a newly created product.
        foreach (array_intersect_key($changes, ['price' => true]) + $changes as $field => $pair) {
            $label = self::labelFor($field);
            if ($pair === null) {
                $lines[] = $label.' · '.__('admin_activity.hidden');

                continue;
            }

            $values = array_map(function ($value) use ($field): string {
                if ($value === null) {
                    return '—';
                }
                if (in_array($field, ['price', 'daily_income', 'amount', 'upgrade_bonus', 'invite_bonus'], true)) {
                    return number_format((float) $value, 2);
                }

                return is_bool($value) ? (string) (int) $value : (string) $value;
            }, $pair);
            $lines[] = $label.' · '.implode(' → ', $values);
        }

        return $lines;
    }

    private static function labelFor(string $name): string
    {
        $key = 'filament.'.Str::snake($name);

        return Lang::has($key) ? __($key) : Str::headline($name);
    }
}
