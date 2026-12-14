<?php

namespace App\Filament\Actions;

use App\Models\AdminUser;
use App\Models\User;
use App\Services\TeamTransferService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Validation\ValidationException;

class TeamTransferActions
{
    private static function owner(): bool
    {
        $actor = auth('admin')->user();

        return $actor?->status === 'active' && $actor->isSuperAdmin();
    }

    public static function transfer(): Action
    {
        return Action::make('transferTeam')
            ->label(__('transfer.transfer'))->icon('heroicon-o-arrows-right-left')
            ->visible(fn (AdminUser $record) => self::owner() && $record->hasDownlineRestriction()
                && ! $record->isSuperAdmin() && ! $record->hasTransferredTeam())
            ->authorize(fn () => self::owner())
            ->modalHeading(fn (AdminUser $record) => __('transfer.transfer').' · '.$record->username.' / '.$record->managedUser?->username)
            ->modalDescription(__('transfer.help'))
            ->schema([
                Select::make('targets')->label(__('transfer.targets'))->required()->multiple()->searchable()->live()
                    ->options(fn (AdminUser $record) => app(TeamTransferService::class)->recipients($record))
                    ->helperText(__('transfer.target_help'))
                    ->afterStateUpdated(function (AdminUser $record, Set $set, ?array $state) {
                        $set('confirmed', false);
                        $set('signature', '');
                        $set('summary', '');
                        if (! $state) {
                            return;
                        }
                        $service = app(TeamTransferService::class);
                        try {
                            $preview = $service->preview(auth('admin')->user(), $record, $state);
                        } catch (ValidationException $error) {
                            $set('summary', $error->getMessage());

                            return;
                        }
                        $lines = [];
                        foreach ($preview['distribution'] as $id => $count) {
                            $lines[] = $preview['labels'][$id].' × '.$count;
                        }
                        $set('summary', implode('  /  ', $lines).' · '.__('transfer.summary', [
                            'total' => array_sum($preview['distribution']) + $preview['manual'],
                            'manual' => $preview['manual'], 'excluded' => $preview['excluded'],
                        ]));
                        $set('signature', $preview['signature']);
                    }),
                Hidden::make('signature')->required(),
                Hidden::make('summary')->dehydrated(false),
                Text::make(fn (Get $get) => (string) $get('summary'))->weight('bold'),
                Checkbox::make('confirmed')->label(__('transfer.confirm'))->accepted()->required(),
            ])
            ->modalSubmitActionLabel(__('transfer.execute'))
            ->action(function (AdminUser $record, array $data, Action $action) {
                try {
                    app(TeamTransferService::class)->execute(auth('admin')->user(), $record, $data['targets'], $data['signature']);
                } catch (ValidationException $error) {
                    Notification::make()->title($error->getMessage())->danger()->send();
                    $action->halt();
                }
                Notification::make()->title(__('transfer.done'))->success()->send();
            });
    }

    public static function assign(): Action
    {
        return Action::make('assignSupport')
            ->label(__('transfer.assign'))->icon('heroicon-o-user-plus')
            ->visible(fn (User $record) => self::owner() && $record->team_paused_at
                && $record->status !== 'suspended' && ! $record->teamAssignment?->admin_id)
            ->authorize(fn () => self::owner())
            ->modalHeading(fn (User $record) => __('transfer.assign').' · '.$record->username.' #'.$record->id)
            ->schema([
                Select::make('target')->label(__('transfer.manager'))->required()->searchable()
                    ->options(fn () => app(TeamTransferService::class)->recipients())
                    ->helperText(__('transfer.target_help')),
            ])
            ->action(function (User $record, array $data) {
                app(TeamTransferService::class)->assign(auth('admin')->user(), $record, (int) $data['target']);
                Notification::make()->title(__('transfer.assigned'))->success()->send();
            });
    }

    public static function restore(): Action
    {
        return Action::make('restoreTeamMember')
            ->label(__('transfer.restore'))->icon('heroicon-o-lock-open')->color('success')
            ->visible(fn (User $record) => $record->team_paused_at && $record->status !== 'suspended'
                && $record->teamAssignment?->canRestore(auth('admin')->user()))
            ->requiresConfirmation()
            ->modalHeading(fn (User $record) => __('transfer.restore').' · '.$record->username.' #'.$record->id)
            ->modalDescription(__('transfer.restore_help'))
            ->action(function (User $record) {
                app(TeamTransferService::class)->restore(auth('admin')->user(), $record);
                Notification::make()->title(__('transfer.restored'))->success()->send();
            });
    }
}
