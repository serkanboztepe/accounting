<?php

namespace App\Filament\Resources\Agreements\Pages;

use App\Filament\Resources\Agreements\AgreementResource;
use App\Filament\Resources\Parties\PartyResource;
use App\Models\Party;
use App\Support\AgreementDesk;
use App\Support\Forms\AgreementForm;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Yeni anlaşma — tam sayfa (kullanıcı kararı 04.12; eski yandan açılan pencerenin yerine). Alanlar aynı (AgreementForm::createSchema),
 * kayıt aynı (AgreementDesk::create). Cari sayfasından gelinirse kişi dolu (?party=). Kaydedince anlaşmanın sayfasına gider.
 */
class CreateAgreement extends Page implements HasSchemas
{
    use InteractsWithSchemas;

    protected static string $resource = AgreementResource::class;

    protected static ?string $title = 'Yeni anlaşma';

    protected string $view = 'filament.resources.agreements.create';

    public array $data = [];

    public function mount(): void
    {
        abort_unless(\App\Support\Features::agreements(), 404);
        $party = Party::find((int) request()->query('party'));
        $this->form->fill([
            'party_id'             => $party?->id,
            'direction'            => AgreementForm::directionFor($party) ?? AgreementForm::lastDirection($party?->id),
            'agreement_date'       => now()->toDateString(),
            'advance_payment_type' => 'cash',
            'lines'                => [[]],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components(AgreementForm::createSchema(withParty: true))->statePath('data');
    }

    public function getBreadcrumbs(): array
    {
        return [AgreementResource::getUrl('index') => 'Anlaşmalar', 'Yeni'];
    }

    public function save(): void
    {
        $data = $this->form->getState();
        try {
            // Yalnız fiyat (miktar / para yok) → anlaşma değil özel fiyat (23.12 Boztepe Ticaret).
            $party = Party::findOrFail($data['party_id']);
            $prices = \App\Support\SpecialPrices::fromAgreement($party, $data['direction'] ?? null, $data['lines'] ?? [],
                ! empty($data['advance']) || \App\Support\Money::parse($data['budget'] ?? null) > 0);
            if ($prices !== null) {
                Notification::make()->success()->title('Özel fiyat olarak kaydedildi: ' . \App\Support\SpecialPrices::describe($prices->each->load('product')))
                    ->body('Miktar ve para olmadığı için anlaşma açılmadı. Bu kişiye satışta bu fiyat kendiliğinden gelir.')->send();
                $this->redirect(PartyResource::getUrl('edit', ['record' => $party->id]));

                return;
            }
            $agreement = AgreementDesk::create($party, $data);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            return;
        }
        Notification::make()->success()->title('Anlaşma kaydedildi: ' . $agreement->title)->send();
        $this->redirect(PartyResource::getUrl('agreement', ['record' => $agreement->party_id, 'agreement' => $agreement->id]));
    }
}
