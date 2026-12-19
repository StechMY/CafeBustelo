<?php

namespace App\Filament\Pages;

use App\Filament\Resources\TreasureChestClaims\TreasureChestClaimResource;
use App\Models\Product;
use App\Services\Settings\TreasureChestSettings;
use App\Services\TreasureChestService;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use UnitEnum;

class TreasureChestConfiguration extends Page
{
    protected string $view = 'filament.pages.treasure-chest-configuration';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';
    protected static ?int $navigationSort = 27;

    public ?array $data = [];

    #[Locked]
    public int $roundNumber;

    public static function canAccess(): bool
    {
        return TreasureChestClaimResource::canViewAny();
    }

    public static function getNavigationLabel(): string
    {
        return __('treasure_chest.configuration');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('filament.activities_and_rewards');
    }

    public function getTitle(): string
    {
        return __('treasure_chest.configuration');
    }

    public function getSubheading(): ?string
    {
        return __('treasure_chest.round_number', ['number' => $this->roundNumber]).' · '.__('treasure_chest.configuration_help');
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->roundNumber = TreasureChestService::currentRound();
        $this->form->fill(app(TreasureChestSettings::class)->formData());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('startNewRound')
                ->label(__('treasure_chest.start_round'))->icon('heroicon-o-arrow-path')->color('danger')
                ->requiresConfirmation()->modalWidth('lg')
                ->modalHeading(fn (): string => __('treasure_chest.confirm_round', ['number' => $this->roundNumber + 1]))
                ->modalDescription(__('treasure_chest.round_warning'))
                ->modalContent(view('filament.pages.treasure-chest-round-impact'))
                ->modalSubmitActionLabel(__('treasure_chest.confirm_reset'))
                ->schema([
                    DateTimePicker::make('starts_at')->label(__('treasure_chest.starts_at'))
                        ->helperText(__('treasure_chest.round_schedule', ['timezone' => config('app.timezone')]))
                        ->format('Y-m-d H:i:s')->timezone(config('app.timezone'))->seconds(false)->nullable(),
                    DateTimePicker::make('ends_at')->label(__('treasure_chest.ends_at'))
                        ->format('Y-m-d H:i:s')->timezone(config('app.timezone'))->seconds(false)
                        ->nullable()->after(fn (): string => now(config('app.timezone'))->toDateTimeString())
                        ->after(fn (Get $get): string => $get('starts_at') ?: ''),
                ])
                ->action(function (array $data, TreasureChestService $service): void {
                    abort_unless(static::canAccess(), 403);
                    $backfill = $service->startNewRound($this->roundNumber, $data['starts_at'] ?? null, $data['ends_at'] ?? null);
                    if ($backfill === null) {
                        Notification::make()->title(__('treasure_chest.round_changed'))->warning()->send();

                        return;
                    }

                    $this->roundNumber++;
                    Notification::make()->title(__('treasure_chest.round_created', ['number' => $this->roundNumber]))
                        ->body(__('treasure_chest.round_backfill', $backfill))->success()->send();
                }),
        ];
    }

    public function form(Schema $schema): Schema
    {
        $sections = [
            Section::make(__('treasure_chest.display_settings'))->schema([
                Toggle::make('show_rewards')->label(__('treasure_chest.show_rewards'))
                    ->helperText(__('treasure_chest.show_rewards_help')),
            ]),
            Section::make(__('treasure_chest.purchase_rules'))->description(__('treasure_chest.purchase_rules_help'))->schema([
                Repeater::make('products')->label(__('treasure_chest.product'))->defaultItems(0)->maxItems(100)
                    ->addActionLabel(__('treasure_chest.add_product_rule'))->reorderable(false)->columns(2)
                    ->schema([
                        Select::make('code')->label(__('treasure_chest.product'))->required()->searchable()
                            ->options(function (): array {
                                $options = collect(app(TreasureChestSettings::class)->rules()['products'])->pluck('code', 'code')->all();
                                foreach (Product::query()->orderBy('code')->get(['code', 'name', 'price']) as $product) {
                                    $options[$product->code] = $product->code.' · '.$product->name.' · '.number_format((float) $product->price).' VND';
                                }
                                return $options;
                            })->live()->afterStateUpdated(function ($state, Set $set): void {
                                if ($product = Product::query()->where('code', $state)->first()) {
                                    $set('price', $product->price);
                                }
                            }),
                        TextInput::make('keys')->label(__('treasure_chest.keys'))->integer()->required()->minValue(1)->maxValue(4294967295),
                        TextInput::make('price')->label(__('treasure_chest.price'))->numeric()->required()->minValue(0)->step(0.01)->suffix('VND'),
                        Toggle::make('match_weekend_price')->label(__('treasure_chest.match_weekend_price'))->default(false)
                            ->helperText(__('treasure_chest.match_weekend_price_help')),
                    ]),
            ]),
        ];
        foreach (range(1, 9) as $number) {
            $sections[] = Section::make($number === 9 ? __('treasure_chest.ultimate') : __('treasure_chest.chest_number', ['number' => $number]))
                ->statePath('prizes.'.$number)->columns(4)->schema([
                    TextInput::make('threshold')->label(__('treasure_chest.threshold'))->integer()->required()->minValue(1)->maxValue(4294967295),
                    TextInput::make('amount')->label(__('golden_egg.cash_amount'))->numeric()->required()->minValue(0)->step(0.01)->suffix('VND'),
                    TextInput::make('keys')->label(__('treasure_chest.reward_keys'))->integer()->required()->minValue(0)->maxValue(4294967295),
                    TextInput::make('discount_percent')->label(__('golden_egg.discount_percent'))->numeric()->required()->minValue(0)->maxValue(100)->step(0.01)->suffix('%'),
                ]);
        }

        return $schema->statePath('data')->components($sections);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $backfill = app(TreasureChestSettings::class)->save($this->form->getState(), $this->roundNumber);
        if ($backfill === null) {
            Notification::make()->title(__('treasure_chest.round_changed'))->warning()->send();

            return;
        }
        Notification::make()->title(__('golden_egg.settings_saved'))
            ->body(__('treasure_chest.round_backfill', $backfill))->success()->send();
    }
}
