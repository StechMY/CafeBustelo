<?php

namespace App\Filament\Actions;

use App\Models\Setting;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;

class LoginNoticeSettingsAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();

        $canEdit = function (): bool {
            $admin = auth('admin')->user();

            return $admin?->status === 'active' && $admin->isSuperAdmin();
        };
        $required = fn (Get $get): bool => (bool) $get('enabled');
        $tabs = [];
        foreach (Setting::LOGIN_NOTICE_LANGUAGES as $locale => $language) {
            $tabs[] = Tab::make($language)->schema([
                TextInput::make("titles.$locale")->label(__('login_notice.title'))
                    ->maxLength(100)->required($required),
                Textarea::make("bodies.$locale")->label(__('login_notice.body'))
                    ->rows(8)->maxLength(2400)->required($required),
            ]);
        }

        $this->label(__('login_notice.settings'))->icon('heroicon-o-megaphone')
            ->visible($canEdit)->authorize($canEdit)
            ->modalDescription(__('login_notice.help'))->modalWidth('2xl')
            ->modalSubmitActionLabel(__('filament-actions::edit.single.modal.actions.save.label'))
            ->fillForm(fn (): array => Setting::loginNotice())
            ->schema([
                Toggle::make('enabled')->label(__('login_notice.enabled'))->live(),
                Toggle::make('memorial')->label(__('login_notice.memorial')),
                Tabs::make('languages')->tabs($tabs),
            ])
            ->action(function (array $data) use ($canEdit): void {
                abort_unless($canEdit(), 403);
                Setting::setValue('login_notice', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                Notification::make()->title(__('login_notice.saved'))->success()->send();
            });
    }
}
