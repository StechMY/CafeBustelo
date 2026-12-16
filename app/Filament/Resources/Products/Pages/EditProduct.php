<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use Brick\Math\BigDecimal;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    #[Locked]
    public ?array $pendingPrices = null;

    private ?array $confirmedPrices = null;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $this->record = Product::withTrashed()->lockForUpdate()->findOrFail($record->getKey());
        $old = $this->record->price;
        $new = (string) BigDecimal::of($data['price'] ?? $old)->toScale(2);

        if ($this->confirmedPrices !== null && $this->confirmedPrices !== [$old, $new]) {
            Notification::make()->warning()->title(__('admin_activity.price_changed'))->send();
            $this->halt(true);
        }

        if ($this->confirmedPrices === null && BigDecimal::of($old)->minus($new)->abs()->multipliedBy(2)->isGreaterThan($old)) {
            $this->pendingPrices = [$old, $new];
            $this->mountAction('confirmPriceChange');
            $this->halt(true);
        }

        return parent::handleRecordUpdate($this->record, $data);
    }

    public function confirmPriceChangeAction(): Action
    {
        return Action::make('confirmPriceChange')
            ->disabled(fn (): bool => $this->pendingPrices === null)
            ->requiresConfirmation()
            ->color('danger')
            ->modalHeading(__('admin_activity.price_warning'))
            ->modalDescription(fn (): string => __('admin_activity.price_details', [
                'code' => $this->record->code,
                'currency' => config('app.currency'),
                'old' => number_format((float) $this->pendingPrices[0], 2),
                'new' => number_format((float) $this->pendingPrices[1], 2),
            ]))
            ->modalSubmitActionLabel(__('admin_activity.confirm_price'))
            ->action(function (): void {
                $this->confirmedPrices = $this->pendingPrices;
                $this->save();
                $this->pendingPrices = null;
            });
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
