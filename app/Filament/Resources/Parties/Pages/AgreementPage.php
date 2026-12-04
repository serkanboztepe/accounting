<?php

namespace App\Filament\Resources\Parties\Pages;

use App\Filament\Resources\Parties\PartyResource;
use App\Models\Agreement;
use App\Models\AgreementItem;
use App\Support\AgreementDesk;
use App\Support\AgreementSummary;
use App\Support\Forms\MoneyInput;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;

/**
 * Anlaşma sayfası (kullanıcı kararı 04.12 — pencere üstüne pencere yerine tam sayfa): rakamlar, kalemler (miktar / fiyat düzelt / sil),
 * gelen mallar ve ödemeler — her satırda düzelt / sil. Carinin sayfasından türer: teslim düzenleme, ödeme, kalem eylemlerinin hepsi
 * cari sayfasındakilerin AYNISI (kişi = $this->record). Yalnız görünüm ve "Fiyatı düzelt" (zam / gelenler dahil) yeni.
 */
class AgreementPage extends EditParty
{
    protected static string $resource = PartyResource::class;

    public int $agreementId;

    public function mount(int | string $record, int | string $agreement = 0): void
    {
        parent::mount($record);
        abort_unless(\App\Support\Features::agreements(), 404);
        $this->agreementId = (int) Agreement::where('party_id', $this->record->id)->whereKey((int) $agreement)->valueOrFail('id');
    }

    public function agreement(): ?Agreement
    {
        return Agreement::where('party_id', $this->record->id)->find($this->agreementId);
    }

    public function getTitle(): string
    {
        return $this->agreement()?->title ?? 'Anlaşma';
    }

    public function getBreadcrumbs(): array
    {
        return [
            PartyResource::getUrl('index') => 'Kişiler ve Firmalar',
            PartyResource::getUrl('edit', ['record' => $this->record]) => $this->record->name,
            'Anlaşma',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToParty')->label('← ' . $this->record->name)->color('gray')
                ->url(PartyResource::getUrl('edit', ['record' => $this->record])),
        ];
    }

    public function getFooter(): ?View
    {
        $agreement = $this->agreement();
        if (! $agreement) {
            return null; // silindi: deleteAgreement sonrası cari sayfasına yönlenir
        }

        // Gövde = eski anlaşma penceresinin içeriği (proje / malzeme seçimi, toplamlar aynen) + satır düzelt / sil.
        return view('filament.resources.parties.agreement-page', ['summary' => AgreementSummary::build($agreement)]);
    }

    /**
     * Fiyatı düzelt (04.12): ○ yalnız bundan sonra (zam — gelmiş olan eski fiyatta) ● gelmiş olanlar da (yanlış yazılmış — teslimler
     * yeni fiyattan yeniden yazılır, borç kendiliğinden doğru). Önizleme gerçek yoldan geçer, geri alınır.
     */
    public function fixAgreementPriceAction(): Action
    {
        $item = fn (array $arguments): ?AgreementItem => empty($arguments['item']) ? null
            : AgreementItem::whereHas('agreement', fn ($q) => $q->where('party_id', $this->record->id))->find($arguments['item']);

        return Action::make('fixAgreementPrice')
            ->modalHeading(fn (array $arguments): string => 'Fiyatı düzelt · ' . ($item($arguments)?->name() ?? ''))
            ->modalDescription(fn (array $arguments): ?string => ($i = $item($arguments))
                ? 'Şu anki fiyat ' . Money::format((float) $i->unit_price) . ' ₺ · gelen ' . $i->quantityLabel($i->deliveredQuantity()) . '.' : null)
            ->modalSubmitActionLabel('Düzelt')
            ->modalWidth('lg')
            ->fillForm(fn (array $arguments): array => ['scope' => ($item($arguments)?->deliveredQuantity() ?? 0) > 0 ? 'all' : 'future'])
            // Eski fiyatla kapanmış kalemde "bundan sonra" anlamsız: yalnız gelenler düzeltilir.
            ->schema(fn (array $arguments): array => [
                MoneyInput::make('unit_price', 'Doğru fiyat')->live(debounce: 500),
                Radio::make('scope')->label('Hangi teslimler?')->live()
                    ->options([
                        'all'    => 'Gelmiş olanlar da düzeltilsin (fiyat yanlış yazılmış)',
                        'future' => 'Yalnız bundan sonra gelenler (zam / indirim)',
                    ])
                    ->visible(fn () => ($i = $item($arguments)) && $i->deliveredQuantity() > 0 && ! $i->isClosed()),
                Text::make(fn (Get $get) => $this->pricePreview($item($arguments), $get('unit_price'), $get('scope')))
                    ->color('gray'),
            ])
            ->action(function (array $data, array $arguments, Action $action) use ($item): void {
                $target = $item($arguments);
                $price = Money::parse($data['unit_price'] ?? null);
                try {
                    if ($target && $target->deliveredQuantity() > 0 && (($data['scope'] ?? 'future') === 'all' || $target->isClosed())) {
                        $r = AgreementDesk::correctPrice($target, (float) $price);
                        Notification::make()->success()->title(count($r['changed']) . ' teslim düzeltildi · ' . ($r['diff'] < 0 ? '' : '+') . Money::format($r['diff']) . ' ₺')
                            ->body($r['skipped'] ? 'Değiştirilmedi (elle bak): ' . implode(', ', $r['skipped']) : null)
                            ->send();
                    } else {
                        AgreementDesk::changePrice($target, (float) $price);
                        Notification::make()->success()->title('Fiyat değişti — gelecek teslimler yeni fiyattan')->send();
                    }
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
                    $action->halt();
                }
            });
    }

    private function pricePreview(?AgreementItem $item, mixed $price, ?string $scope): string
    {
        $price = Money::parse($price);
        if (! $item || $price === null || $price <= 0) {
            return '';
        }
        if (($scope !== 'all' && ! $item->isClosed()) || $item->deliveredQuantity() <= 0) {
            return 'Gelmiş teslimler değişmez; bundan sonrakiler ' . Money::format($price) . ' ₺ olur.';
        }
        try {
            $r = AgreementDesk::correctPrice($item, (float) $price, dryRun: true);
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->first();
        }

        return count($r['changed']) . ' teslim yeniden hesaplanır · borç ' . ($r['diff'] < 0 ? 'azalır ' : 'artar ') . Money::format(abs($r['diff'])) . ' ₺'
            . ($r['skipped'] ? ' · değiştirilmeyecek: ' . implode(', ', $r['skipped']) : '');
    }

    /** Anlaşma silinince sayfa kalmaz: carinin sayfasına dön. */
    public function deleteAgreementAction(): Action
    {
        return parent::deleteAgreementAction()
            ->after(fn () => $this->redirect(PartyResource::getUrl('edit', ['record' => $this->record])));
    }
}
