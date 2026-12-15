<?php

namespace App\Filament\Resources\Users\Tables;

use App\Filament\Actions\SetVirtualRedPacketPrizeAction;
use App\Filament\Actions\TeamTransferActions;
use App\Filament\Resources\TreasureChestClaims\TreasureChestClaimResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\TreasureKeyEntry;
use App\Models\Setting;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AdminTopUpService;
use App\Services\AdminWalletDecreaseService;
use App\Services\TreasureChestService;
use App\Support\FilamentSupportScope;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Throwable;
use App\Models\BonusCode;
use App\Services\BonusCodeService;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->label('UID')->sortable()->copyable()
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('users.id', ctype_digit($search) ? $search : -1)),

                TextColumn::make('username')
                    ->label(__('filament.username'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->copyable()
                    ->description(fn(User $record): string => ($record->name ? "{$record->name} · " : '')
                        . __('filament.register_date') . ': '
                        . ($record->created_at?->format('Y-m-d H:i') ?? '-')),

                TextColumn::make('phone')
                    ->label(__('filament.phone'))
                    ->searchable()
                    ->copyable()
                    ->placeholder('-'),

                TextColumn::make('status')
                    ->label(__('filament.status'))
                    ->badge()
                    ->searchable()
                    ->sortable()
                    ->color(fn(?string $state): string => match ($state) {
                        'active' => 'success',
                        'inactive' => 'gray',
                        'suspended' => 'danger',
                        default => 'warning',
                    }),

                TextColumn::make('teamAssignment.admin.username')
                    ->label(__('transfer.manager'))->placeholder('—')
                    ->description(fn (User $record) => $record->team_paused_at
                        ? ($record->teamAssignment?->admin_id ? __('transfer.pending') : __('transfer.unassigned'))
                        : ($record->teamAssignment?->restored_by ? __('transfer.restored') : null)),

                TextColumn::make('referral_code')
                    ->label(__('filament.referral_code'))
                    ->searchable()
                    ->copyable()
                    ->badge()
                    ->color('info'),

                TextColumn::make('referrer.username')
                    ->label(__('filament.referred_by'))
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('recharge_wallet_balance')
                    ->label(__('filament.recharge_balance'))
                    ->state(fn(User $record): float => $record->recharge_wallet_balance)
                    ->prefix(config('app.currency') . " ")
                    ->sortable(false)
                    ->toggleable(),

                TextColumn::make('withdrawable_wallet_balance')
                    ->label(__('filament.withdrawable_balance'))
                    ->state(fn(User $record): float => $record->withdrawable_wallet_balance)
                    ->prefix(config('app.currency') . " ")
                    ->sortable(false)
                    ->toggleable(),

                TextColumn::make('total_commission')
                    ->label(__('filament.commission'))
                    ->state(fn(User $record): float => $record->total_commission)
                    ->prefix(config('app.currency') . " ")
                    ->sortable(false)
                    ->toggleable(),

                TextColumn::make('current_vip_level')
                    ->label(__('filament.lv'))
                    ->state(fn(User $record): string => __('filament.lv') . $record->current_vip_level_number)
                    ->badge()
                    ->color('info')
                    ->sortable(false),

                TextColumn::make('vip_level_upgrade_times')
                    ->label(__('filament.vip_level_upgrade_times'))
                    ->state(fn(User $record): array => $record->vipLevelAchievements
                        ->map(fn($achievement): string => "LV{$achievement->level}: {$achievement->reached_at->format('Y-m-d H:i:s')}")
                        ->all())
                    ->listWithLineBreaks()
                    ->placeholder('-'),

                TextColumn::make('active_team_size')
                    ->label(__('filament.active_team'))
                    ->state(fn(User $record): int => $record->activeTeamSize())
                    ->sortable(false)
                    ->toggleable(),

                TextColumn::make('last_login_ip')
                    ->label(__('filament.last_ip'))
                    ->searchable()
                    ->default(__('filament.ip_lookup'))
                    ->color('primary')
                    ->action(Action::make('showUserIps')
                        ->modalHeading(fn (User $record): string => $record->username.' · '.__('filament.ip_login_history'))
                        ->modalContent(fn (User $record) => view('filament.resources.users.components.ip-history', [
                            'user' => $record,
                            'addresses' => $record->loginLogs()
                                ->where('ip_address', '!=', '')
                                ->select('ip_address')
                                ->selectRaw('MAX(login_at) AS last_seen, COUNT(*) AS login_count')
                                ->groupBy('ip_address')->orderByDesc('last_seen')->orderBy('ip_address')->get(),
                        ]))
                        ->modalSubmitAction(false))
                    ->toggleable(),

                TextColumn::make('last_login_at')
                    ->label(__('filament.last_login'))
                    ->dateTime()
                    ->sortable()
                    ->placeholder('-'),

                ToggleColumn::make('order_status')
                    ->label(__('filament.order'))
                    ->sortable()
                    ->onColor('success')
                    ->offColor('danger')
                    ->afterStateUpdated(function (User $record, bool $state): void {
                        Notification::make()
                            ->title(__('filament.order_status_updated'))
                            ->body($record->username . ' ' . ($state ? __('filament.can_now_buy_products') : __('filament.cannot_buy_products_now')))
                            ->success()
                            ->send();
                    }),

                ToggleColumn::make('withdraw_status')
                    ->label(__('filament.withdraw'))
                    ->sortable()
                    ->onColor('success')
                    ->offColor('danger')
                    ->afterStateUpdated(function (User $record, bool $state): void {
                        Notification::make()
                            ->title(__('filament.withdraw_status_updated'))
                            ->body($record->username . ' ' . ($state ? __('filament.can_now_withdraw') : __('filament.cannot_withdraw_now')))
                            ->success()
                            ->send();
                    }),
                ToggleColumn::make('check_in_status')
                    ->label(__('filament.check_in'))
                    ->sortable()
                    ->onColor('success')
                    ->offColor('danger')
                    ->afterStateUpdated(function (User $record, bool $state): void {
                        Notification::make()
                            ->title(__('filament.check_in_status_updated'))
                            ->body($record->username . ' ' . ($state ? __('filament.can_now_check_in') : __('filament.cannot_check_in_now')))
                            ->success()
                            ->send();
                    }),

                ToggleColumn::make('is_virtual')
                    ->label(__('filament.virtual'))
                    ->sortable()
                    ->onColor('warning')
                    ->offColor('gray')
                    ->afterStateUpdated(function (User $record, bool $state): void {
                        Notification::make()
                            ->title(__('filament.virtual_status_updated'))
                            ->body($record->username . ' ' . __('filament.is_now_marked_as') . ' ' . ($state ? __('filament.virtual') : __('filament.real')))
                            ->success()
                            ->send();
                    }),
                ToggleColumn::make('weekly_salary_status')
                    ->label(__('filament.weekly_salary'))
                    ->afterStateUpdated(function ($record, bool $state): void {
                        Notification::make()
                            ->title(__('filament.weekly_salary_status_updated'))
                            ->success()
                            ->send();
                    }),

                ToggleColumn::make('monthly_salary_status')
                    ->label(__('filament.monthly_salary'))
                    ->afterStateUpdated(function ($record, bool $state): void {
                        Notification::make()
                            ->title(__('filament.monthly_salary_status_updated'))
                            ->success()
                            ->send();
                    }),

                ToggleColumn::make('annual_salary_status')
                    ->label(__('filament.annual_salary'))
                    ->afterStateUpdated(function ($record, bool $state): void {
                        Notification::make()
                            ->title(__('filament.annual_salary_status_updated'))
                            ->success()
                            ->send();
                    }),

                TextColumn::make('accumulated_recharge')
                    ->label(__('filament.accum_recharge'))
                    ->prefix(config('app.currency') . " ")
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('created_at')
                    ->label(__('filament.created'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('team_transfer')
                    ->label(__('transfer.transfer'))
                    ->options(['pending' => __('transfer.pending'), 'unassigned' => __('transfer.unassigned')])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'pending' => $query->whereNotNull('team_paused_at')->whereHas('teamAssignment', fn ($q) => $q->whereNotNull('admin_id')),
                            'unassigned' => $query->whereNotNull('team_paused_at')->whereHas('teamAssignment', fn ($q) => $q->whereNull('admin_id')),
                            default => $query,
                        };
                    }),
                SelectFilter::make('status')
                    ->options([
                        'active' => __('filament.active'),
                        'inactive' => __('filament.inactive'),
                        // 'suspended' => __('filament.suspended'),
                    ]),

                SelectFilter::make('is_virtual')
                    ->label(__('filament.virtual_user'))
                    ->options([
                        1 => __('filament.virtual'),
                        0 => __('filament.real'),
                    ]),

                Filter::make('register_date')
                    ->label(__('filament.register_date'))
                    ->form([
                        DatePicker::make('from')
                            ->label(__('filament.start_date')),
                        DatePicker::make('until')
                            ->label(__('filament.end_date')),
                    ])
                    ->query(fn(Builder $query, array $data): Builder => $query
                        ->when(
                            $data['from'] ?? null,
                            fn(Builder $query, string $date): Builder => $query->whereDate('users.created_at', '>=', $date),
                        )
                        ->when(
                            $data['until'] ?? null,
                            fn(Builder $query, string $date): Builder => $query->whereDate('users.created_at', '<=', $date),
                        )),

                Filter::make('ip_address')
                    ->label(__('filament.search_ip_history'))
                    ->form([
                        TextInput::make('ip')
                            ->label(__('filament.ip_address'))
                            ->placeholder(__('filament.example_175_141_1_1')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $ip = $data['ip'] ?? null;

                        if (blank($ip)) {
                            return $query;
                        }

                        $ip = trim($ip);
                        $exact = (bool) filter_var($ip, FILTER_VALIDATE_IP);
                        $operator = $exact ? '=' : 'like';
                        $value = $exact ? $ip : "%{$ip}%";

                        return $query->where(function (Builder $query) use ($operator, $value): void {
                            $query
                                ->where('last_login_ip', $operator, $value)
                                ->orWhere('registered_ip', $operator, $value)
                                ->orWhereHas('loginLogs', function (Builder $query) use ($operator, $value): void {
                                    $query->where('ip_address', $operator, $value);
                                });
                        });
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->recordActions([
                TeamTransferActions::assign(),
                TeamTransferActions::restore(),
                ViewAction::make(),

                EditAction::make(),
                Action::make('login_as_user')
                    ->visible(fn (User $record) => ! $record->team_paused_at)
                    ->label(__('filament.login_as_user'))
                    ->icon('heroicon-o-arrow-right-on-rectangle')
                    ->color('warning')
                    ->url(fn(User $record): string => URL::signedRoute(
                        name: 'admin.users.impersonate',
                        parameters: [
                            'user' => $record,
                            // Keep links usable while this admin session remains active.
                            'nonce' => session()->remember(
                                'admin_impersonation_nonce.'.Auth::guard('admin')->id(),
                                fn(): string => Str::random(32),
                            ),
                        ],
                        absolute: false,
                    ))
                    ->openUrlInNewTab(),

                Action::make('toggleStatus')
                    ->visible(fn (User $record) => ! $record->team_paused_at && $record->status !== 'suspended')
                    ->label(fn(User $record): string => $record->status === 'active' ? __('filament.deactivate') : __('filament.activate'))
                    ->icon(fn(User $record): string => $record->status === 'active'
                        ? 'heroicon-o-no-symbol'
                        : 'heroicon-o-check-circle')
                    ->color(fn(User $record): string => $record->status === 'active' ? 'danger' : 'success')
                    ->requiresConfirmation()
                    ->action(function (User $record): void {
                        $record->forceFill([
                            'status' => $record->status === 'active' ? 'inactive' : 'active',
                        ])->save();

                        Notification::make()
                            ->title(__('filament.user_status_updated'))
                            ->success()
                            ->send();
                    }),

                Action::make('topUp')
                    ->label(__('filament.top_up'))
                    ->icon('heroicon-o-plus-circle')
                    ->color('success')
                    ->form([
                        Select::make('wallet_type')
                            ->label(__('filament.wallet'))
                            ->required()
                            ->default(Wallet::TYPE_RECHARGE)
                            ->options([
                                Wallet::TYPE_RECHARGE => __('filament.recharge_wallet'),
                                Wallet::TYPE_WITHDRAWABLE => __('filament.withdrawable_wallet'),
                            ])
                            ->native(false),

                        TextInput::make('amount')
                            ->label(__('filament.amount'))
                            ->prefix('RM')
                            ->required()
                            ->numeric()
                            ->minValue(0.01)
                            ->step('0.01'),

                        Checkbox::make('counts_as_recharge')
                            ->label(__('filament.count_as_accumulated_recharge'))
                            ->helperText(__('filament.only_enable_this_for_real_recharge_top_up')),

                        TextInput::make('remarks')
                            ->label(__('filament.remarks'))
                            ->maxLength(255),
                    ])
                    ->requiresConfirmation()
                    ->action(function (User $record, array $data): void {
                        try {
                            app(AdminTopUpService::class)->topUp(
                                user: $record,
                                adminUser: Filament::auth()->user(),
                                walletType: $data['wallet_type'],
                                amount: $data['amount'],
                                countsAsRecharge: (bool) ($data['counts_as_recharge'] ?? false),
                                remarks: $data['remarks'] ?? null,
                            );

                            Notification::make()
                                ->title(__('filament.top_up_completed'))
                                ->success()
                                ->send();
                        } catch (Throwable $exception) {
                            report($exception);

                            Notification::make()
                                ->title(__('filament.top_up_failed'))
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                Action::make('decreaseWallet')
                    ->label(__('filament.decrease_wallet'))
                    ->icon('heroicon-o-minus-circle')
                    ->color('danger')
                    ->form([
                        Select::make('wallet_type')
                            ->label(__('filament.wallet'))
                            ->required()
                            ->default(Wallet::TYPE_RECHARGE)
                            ->options([
                                Wallet::TYPE_RECHARGE => __('filament.recharge_wallet'),
                                Wallet::TYPE_WITHDRAWABLE => __('filament.withdrawable_wallet'),
                            ])
                            ->native(false),

                        TextInput::make('amount')
                            ->label(__('filament.amount'))
                            ->prefix('RM')
                            ->required()
                            ->numeric()
                            ->minValue(0.01)
                            ->step('0.01'),

                        TextInput::make('remarks')
                            ->label(__('filament.remarks'))
                            ->required()
                            ->maxLength(255),
                    ])
                    ->requiresConfirmation()
                    ->modalDescription(__('filament.decrease_wallet_confirmation'))
                    ->action(function (User $record, array $data): void {
                        try {
                            app(AdminWalletDecreaseService::class)->decrease(
                                user: $record,
                                adminUser: Filament::auth()->user(),
                                walletType: $data['wallet_type'],
                                amount: $data['amount'],
                                remarks: $data['remarks'],
                            );

                            Notification::make()
                                ->title(__('filament.wallet_decrease_completed'))
                                ->success()
                                ->send();
                        } catch (Throwable $exception) {
                            report($exception);

                            Notification::make()
                                ->title(__('filament.wallet_decrease_failed'))
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                Action::make('addTreasureKeys')
                    ->label(__('treasure_chest.add_keys'))
                    ->icon('heroicon-o-key')
                    ->color('warning')
                    ->visible(fn(?User $record): bool => $record?->is_virtual === true
                        && Setting::bool(TreasureChestService::SETTING_ENABLED))
                    ->authorize(fn(?User $record): bool => $record?->is_virtual === true
                        && Setting::bool(TreasureChestService::SETTING_ENABLED)
                        && TreasureChestClaimResource::canViewAny()
                        && UserResource::canEdit($record)
                        && FilamentSupportScope::canAccessUser($record))
                    ->modalHeading(fn(User $record): string => __('treasure_chest.add_keys').' · '.$record->username)
                    ->modalDescription(fn(User $record): string => __('treasure_chest.manual_keys_help', [
                        'count' => app(TreasureChestService::class)->totalKeys($record),
                    ]))
                    ->schema([
                        Hidden::make('round_number')->default(fn (): int => TreasureChestService::currentRound())->required(),
                        TextInput::make('keys')->label(__('treasure_chest.keys_to_add'))
                            ->required()->integer()->minValue(1)->maxValue(4294967295)->step(1),
                        TextInput::make('remarks')->label(__('filament.remarks'))
                            ->required()->maxLength(255),
                    ])
                    ->action(function (User $record, array $data, Action $action): void {
                        DB::transaction(function () use ($record, $data, $action): void {
                            $user = User::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
                            abort_unless($user->is_virtual && TreasureChestClaimResource::canViewAny()
                                && Setting::bool(TreasureChestService::SETTING_ENABLED)
                                && UserResource::canEdit($user) && FilamentSupportScope::canAccessUser($user), 403);
                            $round = TreasureChestService::currentRound(lock: true);
                            if ($round !== (int) $data['round_number']) {
                                Notification::make()->title(__('treasure_chest.round_changed'))->warning()->send();
                                $action->cancel();
                            }
                            TreasureKeyEntry::query()->create([
                                'round_number' => $round,
                                'user_id' => $user->id, 'keys' => $data['keys'],
                                'admin_user_id' => Filament::auth()->id(), 'remarks' => $data['remarks'],
                            ]);
                        }, 3);
                        Notification::make()->title(__('treasure_chest.keys_added'))
                            ->body(__('treasure_chest.key_count', ['count' => app(TreasureChestService::class)->totalKeys($record)]))
                            ->success()->send();
                    }),

                SetVirtualRedPacketPrizeAction::make('setNextRedPacketPrize'),

                Action::make('viewTeam')
                    ->label(__('filament.team'))
                    ->icon('heroicon-o-users')
                    ->modalHeading(fn(User $record): string => __('filament.team_of') . $record->username)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('filament.close'))
                    ->modalContent(fn(User $record) => view('filament.resources.users.components.team-tree', [
                        'record' => $record,
                        'downlineUsers' => FilamentSupportScope::isRestrictedSupport()
                            ? $record->allDownlineUsers()->whereIn('id', FilamentSupportScope::downlineUserIds())->values()
                            : $record->allDownlineUsers(),
                    ]))
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
                BulkAction::make('giveBonusCode')
                    ->label(__('filament.give_bonus_code'))
                    ->icon('heroicon-o-gift')
                    ->color('warning')
                    ->form([
                        Select::make('type')
                            ->label(__('filament.type'))
                            ->required()
                            ->default(BonusCode::TYPE_ADMIN)
                            ->options([
                                BonusCode::TYPE_ADMIN => __('filament.admin'),
                                BonusCode::TYPE_INVITE => __('filament.invite'),
                                BonusCode::TYPE_UPGRADE => __('filament.upgrade'),
                                BonusCode::TYPE_COMPENSATION => __('filament.compensation'),
                            ])
                            ->native(false),

                        TextInput::make('amount')
                            ->label(__('filament.amount'))
                            ->prefix('RM')
                            ->required()
                            ->numeric()
                            ->minValue(0.01)
                            ->step('0.01'),

                        DateTimePicker::make('expires_at')
                            ->label(__('filament.expires_at'))
                            ->seconds(false)
                            ->nullable(),

                        Textarea::make('remark')
                            ->label(__('filament.remark_reason'))
                            ->rows(3),
                    ])
                    ->action(function (Collection $records, array $data): void {
                        DB::transaction(function () use ($records, $data): void {
                            foreach ($records as $user) {
                                BonusCode::query()->create([
                                    'code' => app(BonusCodeService::class)->generateUniqueCode($data['type']),
                                    'owner_user_id' => $user->id,
                                    'issued_by_admin_user_id' => Filament::auth()->id(),
                                    'type' => $data['type'],
                                    'amount' => $data['amount'],
                                    'status' => BonusCode::STATUS_UNUSED,
                                    'expires_at' => $data['expires_at'] ?? null,
                                    'remark' => $data['remark'] ?? null,
                                ]);
                            }
                        });

                        Notification::make()
                            ->title(__('filament.bonus_codes_distributed'))
                            ->body(__('filament.users_received_bonus_codes', ['count' => $records->count()]))
                            ->success()
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }
}
