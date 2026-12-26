<?php

namespace App\Filament\Resources\Parties\Pages;

use App\Services\Whatsapp\EmployeeDraft;
use App\Support\Labels;
use App\Filament\Resources\Parties\PartyResource;
use App\Models\Agreement;
use App\Models\AgreementItem;
use App\Models\Check;
use App\Models\Contract;
use App\Models\ContractDelivery;
use App\Models\ContractPayment;
use App\Models\Invoice;
use App\Models\PartyLedgerEntry;
use App\Models\Project;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Filament\Resources\Sales\Schemas\SaleForm;
use App\Filament\Resources\Sales\Schemas\SaleReturnForm;
use App\Support\AgreementDesk;
use App\Support\Forms\AgreementForm;
use App\Support\Forms\TradeLines;
use App\Support\Money;
use App\Support\PartyStatement;
use App\Support\TradeDesk;
use Illuminate\Validation\ValidationException;
use Filament\Notifications\Notification;
use App\Support\Forms\MoneyInput;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use App\Models\Party;
use App\Support\PartyDeletion;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use App\Support\Forms\AgreementPaymentChoice;
use Filament\Schemas\Schema;

class EditParty extends EditRecord
{
    protected static string $resource = PartyResource::class;

    /** Kartta maaş günü / personel değişince maaş günü hatırlatması güncellenir ya da kapanır (tek doğru yer kart). */
    protected function afterSave(): void
    {
        EmployeeDraft::syncFromCard($this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            // Cari bilgileri (isim/telefon/not) artık üstteki ⚙ Ayarlar modalından düzenlenir —
            // sayfa gövdesi tamamen Cari Ekstresi'ne ayrıldı.
            // ⚙ Ayarlar: cari bilgileri + tip + personel (maaş, gün, kendiliğinden işleme) — yeni cariyle aynı pencere (PartyForm).
            Action::make('settings')
                ->label('Ayarlar')
                ->icon('heroicon-o-cog-6-tooth')
                ->color('gray')
                ->modalHeading('Kişi / firma bilgileri')
                ->modalSubmitActionLabel('Kaydet')
                ->modalWidth('2xl')
                ->fillForm(fn (): array => ['kind' => $this->settingsKind()]
                    + $this->record->only(['name', 'phone', 'notes', 'salary_amount', 'salary_day', 'salary_auto']))
                ->schema(\App\Filament\Resources\Parties\Schemas\PartyForm::components(requireKind: false))
                ->action(function (array $data): void {
                    // Kişisel / Ticari düzeninde "Ticari" = alım/satış/ikisi/boş hepsi; Ticari'de kaldıysa eski tip korunur (veri değişmesin).
                    if (($data['kind'] ?? null) === Party::KIND_BOTH && \App\Support\Features::personalPartyGroups()
                        && in_array($this->record->kind, [null, Party::KIND_CUSTOMER, Party::KIND_SUPPLIER], true)) {
                        unset($data['kind']);
                    }
                    $choice = $data['first_salary'] ?? null; // kolon değil — ilk ay seçimi karta işlenir (plan v4)
                    unset($data['first_salary']);
                    $this->record->update($data);
                    EmployeeDraft::applyFirstChoice($this->record, $choice);
                    EmployeeDraft::syncFromCard($this->record);
                }),

            DeleteAction::make()
                ->modalDescription(fn (Party $record) => PartyDeletion::description($record))
                // Tek tıkla carinin tüm hareketleri gitmesin (kullanıcı 21.10): "Eminim Sil" yazılmadan silinmez.
                ->schema(fn (Party $record) => PartyDeletion::blockers($record) ? [] : [PartyDeletion::confirmField()])
                ->modalSubmitActionLabel('Sil')
                // Veritabanı reddederse 500 değil, nedeni söylenir (PartyDeletion::delete).
                ->using(fn (Party $record): bool => PartyDeletion::delete($record))
                ->before(function (Party $record, DeleteAction $action) {
                    if (PartyDeletion::blockers($record)) {
                        Notification::make()->danger()->title('Silinemedi')->body(PartyDeletion::description($record))->send();
                        $action->halt();
                    }
                }),
        ];
    }

    /**
     * Sayfa gövdesinden inline form + alttaki Kaydet bar'ı kaldır — düzenleme ⚙ Ayarlar modalından.
     * Gövde sadece ilişki yöneticileri (yok) kalır; Cari Ekstresi getFooter()'dan gelir.
     */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getRelationManagersContentComponent(),
        ]);
    }

    /**
     * Cari Ekstresi'ndeki tek liste bunları kullanır (grid kaldırıldı):
     *   - Üstteki butonlar → newLedgerEntry (tip argümanla)
     *   - Satıra tıkla → editLedgerEntry (Sil pencere içinde)
     * Aksiyonlar bu sayfada olduğu için, çalıştıktan sonra sayfa otomatik
     * yeniden render olur → getFooter() tekrar hesaplanır → ekstre canlı güncellenir.
     */

    /** Ödeme tarihi alanı yalnız satış ve alış satırlarında (tahsilat/ödeme paranın kendisi). */
    private const DUE_DATE_TYPES = [PartyLedgerEntry::TYPE_SALE, PartyLedgerEntry::TYPE_PURCHASE];

    /** Yalnız satışta modunda şantiye seçilen hareketler (25.12). */
    private const SITE_TYPES = [PartyLedgerEntry::TYPE_SALE, PartyLedgerEntry::TYPE_COLLECTION, PartyLedgerEntry::TYPE_SALE_RETURN];

    /**
     * Elle cari hareketi için ortak form alanları (yön/tip yok — tip butondan gelir).
     * $type null → düzenleme: alan hep var, satırın tipine göre (gizli 'type' alanı) görünür; yoksa
     * form tip bilinmeden kurulup mevcut ödeme tarihi doldurulmuyor, kaydedince siliniyordu.
     */
    protected function ledgerFormSchema(?string $type = null): array
    {
        $dueDate = DatePicker::make('due_date')
            ->label('Ödeme tarihi (opsiyonel)')
            ->helperText('Ne zaman ödenecek? O sabah WhatsApp\'tan hatırlatılır; ödendiyse hatırlatılmaz.')
            ->afterOrEqual('entry_date');

        return array_values(array_filter([
            $type === null ? Hidden::make('type')->dehydrated(false) : null,

            DatePicker::make('entry_date')
                ->label('Tarih')
                ->default(now())
                ->required(),

            match (true) {
                $type === null => $dueDate->visible(fn (Get $get) => in_array($get('type'), self::DUE_DATE_TYPES, true)),
                in_array($type, self::DUE_DATE_TYPES, true) => $dueDate,
                default => null,
            },

            // "Anlaşmadan" sekmesinde kalem işaretlendiyse anlaşma dışı tutar boş bırakılabilir.
            MoneyInput::make('amount', 'Tutar')->required(fn (Get $get) => ! AgreementForm::anyTaken($get))
                // "Hangisi için?" cümleleri tutara göre güncellensin (ödeme ve düzenleme).
                ->live(onBlur: in_array($type, [null, PartyLedgerEntry::TYPE_PAYMENT], true))
                // Yeni ödemede hazır seçim: tek anlaşmanın kalanına eşitse o, değilse "Hepsi" (08.12).
                ->afterStateUpdated(fn (Get $get, Set $set) => $type === PartyLedgerEntry::TYPE_PAYMENT
                    ? AgreementPaymentChoice::autoSelect($get, $set, $this->record, PartyLedgerEntry::TYPE_PAYMENT) : null),

            // Müşterinin şantiyesi (25.12 / 26.12): satış / tahsilatta müşterinin şantiyeleri (boş = Genel, "+" ile aç);
            // alış / ödemede bütün açık yerler. Kendi yerlerim: hepsinde bütün yerler. Panelde hep görünür, isteğe bağlı.
            \App\Support\Forms\SiteSelect::make('project_id', fn () => $this->record->id, 'Boş = Genel.')
                ->visible(fn (Get $get) => \App\Support\Features::placeSaleCustomer() && in_array($type ?? $get('type'), self::SITE_TYPES, true)),
            \App\Support\Forms\SiteSelect::creatable(Select::make('project_id'))
                ->label(Labels::project() . ' (opsiyonel)')
                ->options(fn ($state) => Project::where(fn ($q) => $q->whereIn('status', \App\Support\SiteProjects::OPEN)->orWhere('id', $state))
                    ->orderBy('name')->pluck('name', 'id'))
                ->searchable()
                ->helperText('Etiket/çıktı içindir — proje maliyet raporuna girmez.')
                ->visible(fn (Get $get) => \App\Support\Features::places()
                    && ! (\App\Support\Features::placeSaleCustomer() && in_array($type ?? $get('type'), self::SITE_TYPES, true))),

            TextInput::make('description')
                ->label('Açıklama')
                ->maxLength(255)
                ->columnSpanFull(),

            Textarea::make('notes')
                ->label('Not')
                ->rows(2)
                ->columnSpanFull(),
        ]));
    }

    /** Ödeme Yaptım: ödeme yöntemi; "Çek" seçilince birden çok çek (no, banka, vade, tutar) — Faz 2.3. */
    private function paymentMethodSchema(): array
    {
        return [
            Select::make('payment_type')->label('Ödeme yöntemi')
                ->options(['cash' => 'Nakit', 'eft' => 'EFT', 'bank_transfer' => 'Havale', 'check' => 'Çek', 'other' => 'Diğer'])
                ->default('cash')->live(),
            $this->chequesRepeater('Çeklerin toplamı ödeme tutarına eşit olmalı. Her çek vadesinden önce WhatsApp\'tan hatırlatılır.'),
        ];
    }

    /** Çoklu çek satırları (no, banka, vade, tutar) — Ödeme Yaptım ve Ödeme Aldım aynı yapıyı kullanır. */
    private function chequesRepeater(string $help): Repeater
    {
        return Repeater::make('cheques')->label('Çekler')
            ->schema([
                TextInput::make('check_number')->label('Çek no'),
                TextInput::make('bank_name')->label('Banka'),
                DatePicker::make('due_date')->label('Vade')->required(),
                MoneyInput::make('amount', 'Tutar'),
            ])
            ->columns(4)
            ->addActionLabel('Çek ekle')
            ->defaultItems(1)
            ->helperText($help)
            ->visible(fn (Get $get) => $get('payment_type') === 'check')
            ->columnSpanFull();
    }

    /**
     * Çeklerin toplamı tutarı tutmuyorsa uyarıp kaydı durdurur; tutuyorsa vadesi girilmiş çekleri döner.
     *
     * @return list<array<string, mixed>>
     */
    private function chequesOrHalt(array $data, Action $action, string $what): array
    {
        $cheques = array_values(array_filter((array) ($data['cheques'] ?? []), fn ($c) => ! empty($c['due_date'])));
        if (($data['payment_type'] ?? null) === 'check' && $cheques !== []
            && abs(array_sum(array_map(fn ($c) => Money::parse($c['amount'] ?? 0), $cheques)) - Money::parse($data['amount'] ?? 0)) > 0.01) {
            Notification::make()->danger()->title("Çeklerin toplamı {$what} tutarını tutmuyor")->send();
            $action->halt();
        }

        return ($data['payment_type'] ?? null) === 'check' ? $cheques : [];
    }

    /** Üstteki Satış/Tahsilat/Alış/Ödeme butonları bu aksiyonu tip argümanıyla mount eder. */
    public function newLedgerEntryAction(): Action
    {
        return Action::make('newLedgerEntry')
            // Esnafın ağzından: ne yaptığını ve bakiyeye etkisini söyler ("Cariyi borçlandır" yerine).
            ->modalHeading(fn (array $arguments): string => match ($arguments['type'] ?? null) {
                'satis'    => 'Satış Yaptım · ' . $this->record->name . ' borçlanır',
                'tahsilat' => 'Ödeme Aldım · ' . $this->record->name . ' borcu azalır',
                'alis'     => 'Alım Yaptım · sen borçlanırsın',
                'odeme'    => 'Ödeme Yaptım · borcun azalır',
                default    => 'Yeni Hareket',
            })
            ->modalSubmitActionLabel('Kaydet')
            ->schema(fn (array $arguments): array => $this->withAgreementTabs(self::AGREEMENT_TYPES[$arguments['type'] ?? ''] ?? null, [
                ...$this->ledgerFormSchema($arguments['type'] ?? null),
                ...(($arguments['type'] ?? null) === PartyLedgerEntry::TYPE_PAYMENT
                    ? [...$this->paymentMethodSchema(), $this->agreementChoiceField(PartyLedgerEntry::TYPE_PAYMENT, spread: true,
                        fixed: isset($arguments['agreement']) ? (int) $arguments['agreement'] : null)] : []),
            ], keep: ['entry_date'], agreementId: isset($arguments['agreement']) ? (int) $arguments['agreement'] : null))
            ->mountUsing(fn (?Schema $schema, array $arguments) => $this->fillWithAgreement($schema, $arguments, $arguments['type'] ?? null))
            ->action(function (array $data, array $arguments, Action $action): void {
                // "Anlaşmadan" sekmesinde işaretlenenler (Alım/Satış Yaptım) önce; anlaşma dışı tutar boşsa başka kayıt yok.
                [$agreementLines, $agreementProject, $priceToRest, $data] = AgreementForm::extract($data);
                $delivered = $this->deliverFromWindow($agreementLines, $agreementProject, $priceToRest,
                    self::AGREEMENT_TYPES[$arguments['type'] ?? ''] ?? '', $data['entry_date'], $action);
                if ($delivered && Money::parse($data['amount'] ?? null) <= 0) {
                    return;
                }
                // Çekle ödeme (Faz 2.3): çeklerin toplamı ödeme tutarını tutmalı — tutmazsa kaydetmeden uyar.
                $cheques = $this->chequesOrHalt($data, $action, 'ödeme');
                $isPayment = ($arguments['type'] ?? null) === PartyLedgerEntry::TYPE_PAYMENT;
                $agreementId = AgreementPaymentChoice::agreementId($data['agreement_choice'] ?? null, $this->record->id);
                $spread = $isPayment && AgreementPaymentChoice::spreads($data['agreement_choice'] ?? null);
                unset($data['cheques'], $data['agreement_choice'], $data[AgreementPaymentChoice::MANUAL]);
                $entry = $this->record->ledgerEntries()->create([
                    ...$data,
                    'type' => $arguments['type'] ?? null,
                    'agreement_id' => $isPayment ? $agreementId : null,
                    'spread' => $spread,
                ]);
                foreach ($cheques as $c) {
                    Check::create([
                        'party_id' => $this->record->id,
                        'project_id' => $data['project_id'] ?? null,
                        'party_ledger_entry_id' => $entry->id,
                        'check_number' => $c['check_number'] ?? null,
                        'bank_name' => $c['bank_name'] ?? null,
                        'issue_date' => $data['entry_date'],
                        'due_date' => $c['due_date'],
                        'amount' => Money::store($c['amount'] ?? 0),
                        'status' => 'issued',   // verdiğim çek — vade hatırlatmasına girer
                        'description' => $data['description'] ?? null,
                    ]);
                }
            });
    }

    /**
     * Kompleks (kalemli) satış — Cari Ekstresi içinden. direct_sales açıkken "Satış" butonu buna bağlanır.
     * Sale::rebuildFromLines() stok çıkışı + cari borç satırını (tek doğruluk noktası) kendisi yazar.
     */
    public function newSaleAction(): Action
    {
        return Action::make('newSale')
            ->modalHeading(fn (): string => 'Satış Yaptım · ' . $this->record->name . ' borçlanır')
            ->modalWidth('5xl')
            ->extraModalWindowAttributes(['class' => 'ha-dense-form']) // alanlar arası boşluk az (23.12)
            ->modalSubmitActionLabel('Kaydet')
            ->schema(fn (): array => array_merge(
                $this->withAgreementTabs(Agreement::DIRECTION_SALE, SaleForm::components(withParty: false, dehydrateLines: true, manualAmount: false, partyId: $this->record->id), keep: ['sale_date']),
                [
                    // Faz 2 — peşin: işaretlenirse satış toplamı kadar tahsilat (alacak) aynı anda düşer.
                    Toggle::make('collected_now')->label('Tahsil edildi (peşin)')->default(false)->live(),
                    Select::make('payment_type')->label('Ödeme Yöntemi')
                        ->options(array_filter([
                            'cash'          => 'Nakit',
                            'bank_transfer' => 'Havale',
                            'eft'           => 'EFT',
                            'check'         => \App\Support\Features::checks() ? 'Çek' : null,
                            'other'         => 'Diğer',
                        ]))
                        ->default('cash')
                        ->live()
                        ->visible(fn (Get $get) => (bool) $get('collected_now')),
                    TextInput::make('check_number')->label('Çek No')
                        ->visible(fn (Get $get) => $get('collected_now') && $get('payment_type') === 'check'),
                    TextInput::make('bank_name')->label('Banka')
                        ->visible(fn (Get $get) => $get('collected_now') && $get('payment_type') === 'check'),
                    DatePicker::make('due_date')->label('Vade')
                        ->visible(fn (Get $get) => $get('collected_now') && $get('payment_type') === 'check')
                        ->required(fn (Get $get) => $get('collected_now') && $get('payment_type') === 'check'),
                ]
            ))
            ->action(function (array $data, Action $action): void {
                [$agreementLines, $agreementProject, $priceToRest, $data] = AgreementForm::extract($data);
                $delivered = $this->deliverFromWindow($agreementLines, $agreementProject, $priceToRest, Agreement::DIRECTION_SALE,
                    $data['sale_date'], $action);
                // Peşin: anlaşmadan teslim edilenin tahsilatı da (satış penceresiyle aynı kural).
                if ($delivered && ! empty($data['collected_now'])) {
                    foreach ($delivered['documents'] as $doc) {
                        $this->collectNow((float) $doc->total_amount, $data, $data['sale_date'], 'Peşin tahsilat — anlaşma teslimatı',
                            \App\Support\AgreementBalances::agreementOfDocument('sale_id', $doc->id));
                    }
                }
                if ($delivered && ! TradeLines::hasLines($data['lines'] ?? []) && Money::parse($data['manual_amount'] ?? null) <= 0) {
                    return; // yalnız anlaşma teslimatı
                }
                $sale = Sale::create([
                    'party_id'      => $this->record->id,
                    'project_id'    => $data['project_id'] ?? null,
                    'sale_date'     => $data['sale_date'],
                    // Ürünsüz tutar alanı yalnız Satışlar tezgahı açık firmada var; diğerlerinde boş.
                    'manual_amount' => $data['manual_amount'] ?? null,
                    'discount_amount' => $data['discount_amount'] ?? null,
                    'notes'         => $data['notes'] ?? null,
                ]);

                $sale->rebuildFromLines($data['lines'] ?? []);

                // Peşin: satış toplamı kadar tahsilat (net bakiye 0). Çekse portföye ekle.
                if (! empty($data['collected_now']) && (float) $sale->total_amount > 0) {
                    $this->collectNow((float) $sale->total_amount, $data, $data['sale_date'], 'Peşin tahsilat — Satış #' . $sale->id);
                }
            });
    }

    /** Peşin tahsilat satırı (+ çekse portföye) — Satış Yaptım'ın "Tahsil edildi" seçeneği. */
    private function collectNow(float $amount, array $data, string $date, string $description, ?int $agreementId = null): void
    {
        if ($amount <= 0) {
            return;
        }
        $entry = $this->record->ledgerEntries()->create([
            'agreement_id' => $agreementId,
            'entry_date'   => $date,
            'amount'       => $amount,
            'project_id'   => $data['project_id'] ?? null,
            'description'  => $description,
            'type'         => PartyLedgerEntry::TYPE_COLLECTION,
            'payment_type' => $data['payment_type'] ?? 'cash',
        ]);

        if (($data['payment_type'] ?? null) === 'check') {
            Check::create([
                'party_id'              => $this->record->id,
                'project_id'            => $data['project_id'] ?? null,
                'party_ledger_entry_id' => $entry->id,
                'check_number'          => $data['check_number'] ?? null,
                'bank_name'             => $data['bank_name'] ?? null,
                'due_date'              => $data['due_date'] ?? $date,
                'amount'                => $amount,
                'status'                => 'portfolio',
            ]);
        }
    }

    /**
     * Stoklu alış — Cari Ekstresi içinden. Alışlar ekranı (purchases) açıkken "Alım Yaptım" buna bağlanır (satışın aynası;
     * Akkuş 21.10: caride basit alış açılıyordu, un stoğa girmiyordu). Kayıt Alışlar tezgahıyla aynı yoldan (TradeDesk):
     * ürünler stoğa girer, ürünsüz tutar da yazılabilir (nakliye, usta); peşinse alış + ödeme birlikte, bakiye değişmez.
     */
    public function newPurchaseAction(): Action
    {
        return Action::make('newPurchase')
            ->modalHeading(fn (): string => 'Alım Yaptım · ' . $this->record->name)
            ->modalSubmitActionLabel('Kaydet')
            ->modalWidth('4xl')
            ->schema(fn (): array => $this->withAgreementTabs(Agreement::DIRECTION_PURCHASE, [
                DatePicker::make('purchase_date')->label('Tarih')->default(now())->required(),
                Toggle::make('paid')
                    ->label('Peşin (parası verildi)')
                    ->helperText('Açıksa alış + ödeme birlikte yazılır, bakiye değişmez; kapalıysa sen borçlanırsın.')
                    ->default(false)
                    ->live(),
                Select::make('payment_type')
                    ->label('Ödeme')
                    ->options(Purchase::PAYMENT_TYPES)
                    ->default('cash')
                    ->visible(fn (Get $get) => (bool) $get('paid')),
                TradeLines::repeater('in'),
                // Şube/proje yalnız ürünsüz alışta: "Ürün ekle" deyince gizlenir, satır silinince geri gelir
                // (ürünlü alış işletme geneli, Serkan 16.10). "Alışı yere yaz" açık firmada (çiftlik) ürünlü alışta da görünür.
                \App\Support\Forms\SiteSelect::creatable(Select::make('project_id'))
                    ->label(fn () => Labels::project())
                    ->options(fn () => Project::whereNotIn('status', ['cancelled'])->orderBy('name')->pluck('name', 'id'))
                    ->placeholder('Genel')
                    ->helperText(fn () => \App\Support\Features::placeCost() ? 'Alışın maliyeti bu yere yazılır (ürünler stoğa da girer).' : 'Ürünsüz alışın maliyeti bu şubeye yazılır.')
                    ->visible(fn (Get $get) => \App\Support\Features::places() && (\App\Support\Features::placeCost() || empty($get('lines')))),
                MoneyInput::make('manual_amount', 'Ürünsüz tutar')
                    ->required(false)
                    ->helperText('Ürün seçmeden alış (ör. nakliye, usta, stok tutmadığın bir malzeme).'),
                TextInput::make('notes')->label('Açıklama')->maxLength(255),
            ], keep: ['purchase_date', 'paid', 'payment_type']))
            ->action(function (array $data, Action $action): void {
                [$agreementLines, $agreementProject, $priceToRest, $data] = AgreementForm::extract($data);
                $delivered = $this->deliverFromWindow($agreementLines, $agreementProject, $priceToRest, Agreement::DIRECTION_PURCHASE,
                    $data['purchase_date'], $action, ! empty($data['paid']), $data['payment_type'] ?? null);
                if ($delivered && ! TradeLines::hasLines($data['lines'] ?? []) && Money::parse($data['manual_amount'] ?? null) <= 0) {
                    return; // yalnız anlaşma teslimatı
                }
                try {
                    TradeDesk::savePurchase([
                        ...$data,
                        'mode'     => ! empty($data['paid']) ? 'cash' : 'party',
                        'party_id' => $this->record->id,
                    ]);
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
                    $action->halt();
                }
            });
    }

    // ── Anlaşmalar (Faz 6, 21.10) ─────────────────────────────────────────────────────────────────────────────
    // 🤝 Anlaşma yap → kart (Anlaşılan / Gelen / Kalan) → Teslim aldım / Teslim ettim. İş mantığı AgreementDesk'te.

    // 🤝 Anlaşma yap → tam sayfa (Agreements\Pages\CreateAgreement, ?party=) — 04.12; eskiden yandan açılan pencere.

    /**
     * 👷 Maaş / Avans (27.10, personel carisinin tek düğmesi): Maaşı işle · Avans verdim · Maaştan kes. Maaş WhatsApp'la aynı yoldan
     * yazılır (EmployeeDraft::commit: "Maaş — Ay" + avans / kesinti düşülür + istenirse ödeme; o ay kendiliğinden işlendiyse yalnız ödeme).
     */
    public function salaryAction(): Action
    {
        $months = collect(range(0, 2))->mapWithKeys(fn ($i) => [now()->startOfMonth()->subMonthsNoOverflow($i)->format('Y-m')
            => now()->startOfMonth()->subMonthsNoOverflow($i)->locale('tr')->translatedFormat('F Y')])->all();

        return Action::make('salary')
            ->modalHeading(fn (): string => '👷 Maaş / Avans · ' . $this->record->name)
            ->modalSubmitActionLabel('Kaydet')
            ->modalWidth('lg')
            ->fillForm(fn (): array => [
                // Yeni kuraldaki personel (plan v4): "Maaş ödedim" — tutar kalan maaş (maaş − avans − kesinti), ay boş = en eski borçtan.
                'what' => 'salary', 'month' => $this->payroll() ? '' : now()->format('Y-m'), 'pay' => true, 'payment_type' => 'cash',
                'date' => now()->toDateString(), 'amount' => $this->salaryDefault(),
            ])
            ->schema([
                \Filament\Forms\Components\Radio::make('what')->hiddenLabel()->inline()->live()
                    ->options(['salary' => $this->payroll() ? 'Maaş ödedim' : 'Maaşı işle', 'advance' => 'Avans verdim', 'deduction' => 'Maaştan kes'])
                    ->afterStateUpdated(fn (\Filament\Schemas\Components\Utilities\Set $set, $state) => $set('amount', $state === 'salary'
                        ? $this->salaryDefault() : null)),
                Select::make('month')->label('Hangi ayın maaşı')
                    ->options(fn () => $this->payroll() ? ['' => 'En eski borçtan (önerilen)'] + $months : $months)
                    ->required(fn () => ! $this->payroll())->selectablePlaceholder(false)
                    ->visible(fn (Get $get) => $get('what') === 'salary')->live(),
                MoneyInput::make('amount')->live(onBlur: true)
                    ->label(fn (Get $get) => match ($get('what')) { 'advance' => 'Avans tutarı', 'deduction' => 'Kesilecek tutar', default => 'Maaş' })
                    ->helperText(fn (Get $get) => $get('what') === 'salary' && (float) $this->record->salary_amount <= 0
                        ? 'Kartında maaş yazılı değil — bu tutar karta da kaydedilir.' : null),
                TextInput::make('reason')->label('Neden')->placeholder('2 gün ücretsiz izin, kırılan cam…')->maxLength(200)
                    ->required(fn (Get $get) => $get('what') === 'deduction')->visible(fn (Get $get) => $get('what') === 'deduction'),
                \Filament\Schemas\Components\Text::make(fn (Get $get) => $this->salaryPreview($get)['text'])
                    ->weight('bold')->visible(fn (Get $get) => $get('what') === 'salary'),
                Toggle::make('pay')->label('Ödemeyi de yaz')->live()
                    ->visible(fn (Get $get) => ! $this->payroll() && $get('what') === 'salary' && $this->salaryPreview($get)['net'] >= 0.01),
                Select::make('payment_type')->label('Ödeme yöntemi')
                    ->options(['cash' => 'Nakit', 'bank_transfer' => 'Havale', 'eft' => 'EFT', 'other' => 'Diğer'])->required()
                    ->visible(fn (Get $get) => $get('what') === 'advance'
                        || ($get('what') === 'salary' && ($this->payroll() || ($get('pay') && $this->salaryPreview($get)['net'] >= 0.01)))),
                DatePicker::make('date')->label('Tarih')->required(),
            ])
            ->action(function (array $data): void {
                $party = $this->record;
                $amount = Money::parse($data['amount'] ?? null);
                if ($amount <= 0) {
                    Notification::make()->danger()->title('Tutar yaz')->send();

                    return;
                }
                $note = 'Panelden girildi.';
                $payroll = $this->payroll();
                match ($data['what']) {
                    'advance' => \App\Support\SalaryLedger::locked($party, fn () => PartyLedgerEntry::create(['party_id' => $party->id,
                        'entry_date' => $data['date'], 'type' => PartyLedgerEntry::TYPE_PAYMENT, 'payment_type' => $data['payment_type'] ?? 'cash',
                        'description' => 'Avans', 'amount' => Money::store($amount), 'notes' => $note])),
                    'deduction' => \App\Support\SalaryLedger::locked($party, fn () => EmployeeDraft::deduct($party, $amount,
                        (string) ($data['reason'] ?? ''), $data['date'], $note)),
                    default => EmployeeDraft::commit(['kind' => \App\Services\Whatsapp\ExpenseExtractor::KIND_SALARY, 'party_id' => $party->id,
                        'amount' => $amount, 'date' => $data['date'], 'month' => ($data['month'] ?? '') ?: null,
                        'paid' => $payroll || (bool) ($data['pay'] ?? false), 'payment_type' => $data['payment_type'] ?? 'cash', 'source_note' => $note]),
                };
                if ($payroll) {
                    Notification::make()->success()->title('Kaydedildi')->body(EmployeeDraft::balanceText($party->fresh()))->send();

                    return;
                }
                $balance = (float) PartyStatement::build($party->fresh())['balance'];
                Notification::make()->success()->title('Kaydedildi')->body($party->name . ': ' . match (true) {
                    abs($balance) < 0.01 => 'hesap kapalı.',
                    $balance > 0 => 'sana ' . Money::format($balance) . ' ₺ borçlu (avans / kesinti sonraki maaştan düşer).',
                    default => 'ona ' . Money::format(-$balance) . ' ₺ borçlusun.',
                })->send();
            });
    }

    /**
     * Maaş penceresindeki satır: "Maaş 55.000 · Avans / kesinti −20.000 → eline geçen 35.000 ₺" ya da "bu ay ödeme yok · X sonraki aya".
     * O ayın maaşı zaten işlendiyse (kendiliğinden) yalnız şu anki borcumuz ödenir.
     *
     * @return array{text: string, net: float}
     */
    /** Yeni maaş kuralı bu personelde mi (kartında maaş + gün + kendiliğinden işle). */
    private function payroll(): bool
    {
        return \App\Support\SalaryLedger::eligible($this->record);
    }

    private function salaryDefault(): ?string
    {
        if ($this->payroll()) {
            $amount = \App\Support\SalaryLedger::defaultAmount($this->record);

            return $amount >= 0.01 ? Money::format($amount) : null;
        }

        return (float) $this->record->salary_amount > 0 ? Money::format((float) $this->record->salary_amount) : null;
    }

    private function salaryPreview(Get $get): array
    {
        $party = $this->record;
        $salary = Money::parse($get('amount'));
        if ($this->payroll()) {
            // WhatsApp kartıyla aynı dağılım (kart = kayıt).
            if ($salary < 0.01) {
                return ['net' => 0.0, 'text' => 'Tutar yaz.'];
            }
            $pv = \App\Support\SalaryLedger::preview($party, $salary, ($get('month') ?: null), $get('date') ?: now()->toDateString());

            return ['net' => $salary, 'text' => implode("\n", $pv['lines'])];
        }
        $month = \Illuminate\Support\Carbon::parse(($get('month') ?: now()->format('Y-m')) . '-01');
        if (EmployeeDraft::accrued($party, $month)) {
            $owed = max(0.0, -(float) PartyStatement::build($party)['balance']);

            return ['net' => $owed, 'text' => $month->locale('tr')->translatedFormat('F Y') . ' maaşı zaten işlenmiş — '
                . ($owed >= 0.01 ? 'ödenecek ' . Money::format($owed) . ' ₺' : 'ödenecek bir şey yok')];
        }
        $off = EmployeeDraft::deductions($party);
        $net = $salary - min($salary, $off);
        $text = 'Maaş ' . Money::format($salary) . ' ₺' . ($off >= 0.01 ? ' · Avans / kesinti −' . Money::format(min($salary, $off)) . ' ₺' : '');

        return ['net' => $net, 'text' => $text . ($net >= 0.01
            ? ' → eline geçen ' . Money::format($net) . ' ₺'
            : ' → bu ay ödeme yok' . ($off - $salary >= 0.01 ? ' · ' . Money::format($off - $salary) . ' ₺ sonraki aya kalır' : ''))];
    }

    /**
     * Firma tek yönlüyse o yön (hub "Anlaşma yönü", 31.10); değilse cari tipi müşteriyse yalnız satış, tedarikçiyse yalnız alış
     * anlaşması (27.10); ikisi de / boşsa seçilir.
     */
    /** Ayarlar penceresinde seçili tip: kişisel düzende alım/satış/boş tipli ticari kişi "Ticari" görünür. */
    private function settingsKind(): ?string
    {
        $kind = $this->record->kind ?? ($this->record->is_employee ? Party::KIND_EMPLOYEE : null);
        if (\App\Support\Features::personalPartyGroups() && ! in_array($kind, [Party::KIND_PERSONAL, Party::KIND_EMPLOYEE], true)) {
            return Party::KIND_BOTH;
        }

        return $kind;
    }

    /** + Kalem ekle (anlaşma kartında). */
    public function addAgreementItemsAction(): Action
    {
        return Action::make('addAgreementItems')
            ->modalHeading(fn (array $arguments): string => 'Kalem ekle · ' . ($this->agreementArg($arguments)?->title ?? ''))
            ->modalSubmitActionLabel('Ekle')
            ->modalWidth('3xl')
            ->fillForm(fn (array $arguments): array => ['direction' => $this->agreementArg($arguments)?->direction, 'lines' => [[]]])
            ->schema([Hidden::make('direction'), ...AgreementForm::addItemsSchema()])
            ->action(function (array $data, array $arguments, Action $action): void {
                $agreement = $this->agreementArg($arguments);
                try {
                    AgreementDesk::addItems($agreement, $data['lines'] ?? []);
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
                    $action->halt();
                }
            });
    }

    /** Fiyatı değiştir (zam): geçmiş teslimat eski fiyatta kalır, kalan yeni fiyattan. */
    public function changeAgreementPriceAction(): Action
    {
        return Action::make('changeAgreementPrice')
            ->modalHeading(fn (array $arguments): string => 'Fiyatı değiştir · ' . ($this->agreementItemArg($arguments)?->name() ?? ''))
            ->modalDescription(fn (array $arguments): ?string => ($item = $this->agreementItemArg($arguments))
                ? 'Şu anki fiyat ' . Money::format((float) $item->unit_price) . ' ₺. Gelmiş olanlar eski fiyatta kalır; kalanlar yeni fiyattan.'
                : null)
            ->modalSubmitActionLabel('Değiştir')
            ->modalWidth('md')
            ->schema([MoneyInput::make('unit_price', 'Yeni fiyat')])
            ->action(function (array $data, array $arguments): void {
                if ($item = $this->agreementItemArg($arguments)) {
                    AgreementDesk::changePrice($item, Money::parse($data['unit_price']));
                }
            });
    }

    /** Miktarı değiştir: kutu bugünkü miktarla dolu gelir; tutar ve kalan kendiliğinden. */
    public function changeAgreementQuantityAction(): Action
    {
        return Action::make('changeAgreementQuantity')
            ->modalHeading(fn (array $arguments): string => 'Miktarı değiştir · ' . ($this->agreementItemArg($arguments)?->name() ?? ''))
            ->modalDescription(fn (array $arguments): ?string => ($item = $this->agreementItemArg($arguments))
                ? ($item->isList() ? 'Şu an miktar yok (yalnız fiyat)' : 'Şu an ' . $item->quantityLabel((float) $item->quantity))
                    . ' · gelen ' . $item->quantityLabel($item->deliveredQuantity()) . '. Gelenden az olamaz.'
                : null)
            ->modalSubmitActionLabel('Değiştir')
            ->modalWidth('md')
            ->fillForm(fn (array $arguments): array => ['quantity' => $this->agreementItemArg($arguments)?->quantity])
            ->schema(fn (array $arguments): array => [
                TextInput::make('quantity')->label('Yeni miktar'
                    . (($unit = $this->agreementItemArg($arguments)?->unitName()) ? ' (' . $unit . ')' : ''))
                    ->numeric()->required()->minValue(0.01)->autofocus(),
            ])
            ->action(function (array $data, array $arguments, Action $action): void {
                try {
                    AgreementDesk::changeQuantity($this->agreementItemArg($arguments), (float) $data['quantity']);
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
                    $action->halt();
                }
                Notification::make()->success()->title('Miktar değişti')->send();
            });
    }

    /** Teslimatı olmayan kalemi sil. */
    public function deleteAgreementItemAction(): Action
    {
        return Action::make('deleteAgreementItem')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Kalemi sil · ' . ($this->agreementItemArg($arguments)?->name() ?? ''))
            ->modalSubmitActionLabel('Sil')
            ->color('danger')
            ->action(function (array $arguments, Action $action): void {
                try {
                    AgreementDesk::deleteItem($this->agreementItemArg($arguments));
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
                    $action->halt();
                }
            });
    }

    /** Anlaşmayı kapat (kalan borç doğurmaz) / yeniden aç. */
    public function toggleAgreementAction(): Action
    {
        return Action::make('toggleAgreement')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => ($this->agreementArg($arguments)?->status === Agreement::STATUS_CLOSED
                ? 'Anlaşmayı yeniden aç' : 'Anlaşmayı kapat') . ' · ' . ($this->agreementArg($arguments)?->title ?? ''))
            ->modalDescription(fn (array $arguments): string => $this->agreementArg($arguments)?->status === Agreement::STATUS_CLOSED
                ? 'Kalan kalemler yeniden teslim bekler.'
                : 'Kalan kalemler artık beklenmez. Borç yazılmaz; gelen teslimatlar olduğu gibi kalır.')
            ->modalSubmitActionLabel(fn (array $arguments): string => $this->agreementArg($arguments)?->status === Agreement::STATUS_CLOSED ? 'Aç' : 'Kapat')
            ->action(function (array $arguments): void {
                $agreement = $this->agreementArg($arguments);
                $agreement->status === Agreement::STATUS_CLOSED ? AgreementDesk::reopen($agreement) : AgreementDesk::close($agreement);
            });
    }

    // ── Özel fiyat (23.12, party_prices): kişiye söz verilen satış fiyatı; anlaşma değil. İş mantığı SpecialPrices'ta. ──

    /**
     * 🏷️ Özel fiyatlar penceresi (23.12): varsa liste (fiyatı değiştir, satırı sil, + ekle), yoksa boş bir satırla oluşturma.
     * Kaydet tek seferde: SpecialPrices::sync. Yapılmış satışlar değişmez.
     */
    /**
     * Müşterinin şantiyeleri (25.12, Yen Yapı): liste, ekle, ad düzelt, Tamamlandı / yeniden aç, sil. Kaydı olan şantiye silinirse
     * kayıtları Genel'e geçer (satırdaki çöp kutusu önce uyarır); eski sözleşme / hisse kaydı varsa silinmez (SiteProjects::delete).
     */
    public function sitesAction(): Action
    {
        $usage = fn (?int $id): array => $id ? \App\Support\SiteProjects::usage($id) : [];

        return Action::make('sites')
            ->modalHeading(fn (): string => '📍 ' . Labels::projects() . ' · ' . $this->record->name)
            ->modalDescription('Satışta bu müşteriyi seçince yalnız bunlar listelenir; boş bırakılan satış Genel yazılır. Biten '
                . mb_strtolower(Labels::project()) . ' "Tamamlandı" yapılır — listeden kalkar, eski kayıtlarda adı kalır.')
            ->modalSubmitActionLabel('Kaydet')
            ->modalWidth('2xl')
            ->fillForm(function (): array {
                $rows = \App\Support\SiteProjects::forParty($this->record)
                    ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'status' => $p->status])->values()->all();

                return ['sites' => $rows !== [] ? $rows : [['id' => null, 'name' => null, 'status' => 'active']]];
            })
            ->schema([
                Repeater::make('sites')
                    ->hiddenLabel()
                    ->table([
                        \Filament\Forms\Components\Repeater\TableColumn::make('Adı')->width('50%'),
                        \Filament\Forms\Components\Repeater\TableColumn::make('Durum')->width('25%'),
                        \Filament\Forms\Components\Repeater\TableColumn::make('Kayıt')->width('25%'),
                    ])
                    ->schema([
                        Hidden::make('id'),
                        TextInput::make('name')->hiddenLabel()->maxLength(255)->placeholder('ör. Barbaros 1084/387'),
                        Select::make('status')->hiddenLabel()
                            ->options(fn ($state) => ['active' => 'Aktif', 'completed' => 'Tamamlandı']
                                + ($state && ! in_array($state, ['active', 'completed'], true) ? [$state => \App\Support\SiteProjects::STATUS_LABELS[$state] ?? $state] : []))
                            ->default('active')
                            ->selectablePlaceholder(false),
                        \Filament\Schemas\Components\Text::make(fn (Get $get) => ($u = $usage($get('id') ? (int) $get('id') : null))
                            ? \App\Support\SiteProjects::usageText($u) : '—')->color('gray'),
                    ])
                    ->deleteAction(fn (Action $action) => $action
                        ->requiresConfirmation(fn (array $arguments, Repeater $component): bool => $usage(self::siteRowId($component, $arguments)) !== [])
                        ->modalHeading(fn (array $arguments, Repeater $component): string => '⚠️ ' . ($component->getRawItemState($arguments['item'])['name'] ?? '') . ' silinsin mi?')
                        ->modalDescription(function (array $arguments, Repeater $component) use ($usage): string {
                            $id = self::siteRowId($component, $arguments);
                            $total = $id ? \App\Support\SiteProjects::salesTotal($id) : 0;

                            return 'Bağlı kayıtlar: ' . \App\Support\SiteProjects::usageText($usage($id))
                                . ($total > 0 ? ' (satışlar toplam ' . Money::format($total) . ' ₺)' : '') . '. Kaydet\'e basınca bu kayıtlar '
                                . 'Genel\'e geçer; nereye ait oldukları kaybolur ve geri alınamaz. Bakiye değişmez. '
                                . 'Bittiyse silmek yerine "Tamamlandı" yap: adı kayıtlarda kalır.';
                        })
                        ->modalSubmitActionLabel('Evet, sil'))
                    ->reorderable(false)
                    ->defaultItems(0)
                    ->extraAttributes(\App\Support\Forms\TradeLines::keyboardNav()) // yön tuşları / Enter: satış kalemleriyle aynı
                    ->addActionLabel('+ ' . Labels::project() . ' ekle'),
            ])
            ->action(function (array $data, Action $action): void {
                try {
                    \App\Support\SiteProjects::sync($this->record, $data['sites'] ?? []);
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
                    $action->halt();
                }
                Notification::make()->success()->title(Labels::projects() . ' kaydedildi')->send();
            });
    }

    private static function siteRowId(Repeater $component, array $arguments): ?int
    {
        $id = $component->getRawItemState($arguments['item'] ?? '')['id'] ?? null;

        return $id ? (int) $id : null;
    }

    public function specialPricesAction(): Action
    {
        return Action::make('specialPrices')
            ->modalHeading(fn (): string => '🏷️ Özel fiyatlar · ' . $this->record->name)
            ->modalDescription('Bu kişiye satışta ürünü seçince bu fiyat kendiliğinden gelir. Değiştirmek ya da silmek yapılmış satışları etkilemez.')
            ->modalSubmitActionLabel('Kaydet')
            ->modalWidth('2xl')
            ->fillForm(function (): array {
                $rows = \App\Support\SpecialPrices::forParty($this->record->id)
                    ->map(fn ($p) => ['product_id' => $p->product_id, 'unit_price' => Money::format((float) $p->unit_price)])->values()->all();

                return ['prices' => $rows !== [] ? $rows : [['product_id' => null, 'unit_price' => null]]];
            })
            ->schema([
                Repeater::make('prices')
                    ->hiddenLabel()
                    ->table([
                        \Filament\Forms\Components\Repeater\TableColumn::make('Ürün')->width('60%'),
                        \Filament\Forms\Components\Repeater\TableColumn::make('Özel fiyat')->width('40%'),
                    ])
                    ->schema([
                        Select::make('product_id')
                            ->options(fn () => \App\Models\Product::active()->orderBy('name')->pluck('name', 'id'))
                            ->searchable()
                            ->selectablePlaceholder(false) // × yok: Tab ürün → fiyat tek basışta (satıştaki gibi)
                            ->live()
                            ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                                if (Money::parse($get('unit_price')) <= 0 && ($p = \App\Models\Product::find($state)) && $p->default_price !== null) {
                                    $set('unit_price', Money::format((float) $p->default_price));
                                }
                            }),
                        MoneyInput::make('unit_price', 'Özel fiyat')->required(false)
                            ->extraFieldWrapperAttributes(fn (Get $get) => ($p = \App\Models\Product::find($get('product_id'))) && $p->default_price !== null
                                ? ['title' => 'Karttaki fiyat ' . Money::format((float) $p->default_price) . ' ₺'] : []),
                    ])
                    ->reorderable(false)
                    ->defaultItems(0)
                    ->extraAttributes(\App\Support\Forms\TradeLines::keyboardNav()) // yön tuşları / Enter: satış kalemleriyle aynı
                    ->addActionLabel('+ Özel fiyat ekle'),
            ])
            ->action(function (array $data, Action $action): void {
                try {
                    \App\Support\SpecialPrices::sync($this->record, $data['prices'] ?? []);
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
                    $action->halt();
                }
                Notification::make()->success()->title('Özel fiyatlar kaydedildi')->send();
            });
    }

    /** Anlaşmayı sil (yalnız teslimatı yoksa). */
    public function deleteAgreementAction(): Action
    {
        return Action::make('deleteAgreement')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Anlaşmayı sil · ' . ($this->agreementArg($arguments)?->title ?? ''))
            ->modalDescription('Teslimatı olmayan anlaşma silinir. Peşinat yazdıysan hesap dökümünde kalır.')
            ->modalSubmitActionLabel('Sil')
            ->color('danger')
            ->action(function (array $arguments, Action $action): void {
                try {
                    AgreementDesk::delete($this->agreementArg($arguments));
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
                    $action->halt();
                }
            });
    }

    /** Basit cari hareketi tipi → anlaşma yönü (yalnız Alım Yaptım / Satış Yaptım pencerelerinde bölüm var). */
    private const AGREEMENT_TYPES = [PartyLedgerEntry::TYPE_PURCHASE => Agreement::DIRECTION_PURCHASE, PartyLedgerEntry::TYPE_SALE => Agreement::DIRECTION_SALE];

    /**
     * Alım/Satış Yaptım: açık anlaşma kalemi varsa "Anlaşmadan | Anlaşma dışı" sekmeleri; yoksa pencere aynen.
     * $agreementId: anlaşmanın kendi sayfasındaki "Teslim aldım / ettim" — yalnız o anlaşmanın kalemleri (kullanıcı 12.12: öbür anlaşmanınkiler de geliyordu).
     */
    private function withAgreementTabs(?string $direction, array $components, array $keep = [], ?int $agreementId = null): array
    {
        return $direction
            ? AgreementForm::withAgreementTabs($components, $direction, $this->record, $keep,
                $agreementId && \App\Support\Features::agreements() ? \App\Support\AgreementDesk::openItems($this->record, $direction, $agreementId) : null)
            : $components;
    }

    /**
     * Pencerede işaretlenen anlaşma kalemlerini kaydet (proje başına alış/satış belgesi). Hiç işaret yoksa null.
     * Hata → bildirim + pencere açık kalır; anlaşmadan fazla gelen → uyarı.
     */
    private function deliverFromWindow(array $lines, mixed $project, bool $priceToRest, string $direction, string $date, Action $action,
        bool $paid = false, ?string $paymentType = null): ?array
    {
        if ($lines === [] || $direction === '') {
            return null;
        }
        try {
            $result = AgreementDesk::deliver($this->record, $direction, $lines, $date, $project, $priceToRest, null, $paid, $paymentType);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
            $action->halt();
        }
        if ($result['over']) {
            Notification::make()->warning()->title('Anlaşmadan fazla')->body('⚠ ' . implode("\n", $result['over']))->persistent()->send();
        }

        return $result;
    }

    /** Argümandaki anlaşma — yalnız bu carinin (başka carinin anlaşmasına buradan dokunulmaz). */
    private function agreementArg(array $arguments): ?Agreement
    {
        return empty($arguments['agreement']) ? null
            : Agreement::where('party_id', $this->record->id)->find($arguments['agreement']);
    }

    private function agreementItemArg(array $arguments): ?AgreementItem
    {
        return empty($arguments['item']) ? null
            : AgreementItem::with('product.unit', 'agreement')->whereHas('agreement', fn ($q) => $q->where('party_id', $this->record->id))
                ->find($arguments['item']);
    }

    /**
     * Cari sayfasındaki anlaşma tablosu (26.10): Anlaşılan · Gelen · Ödenen · Borç · Gelecek mal (Diğer satırı 27.10'da kalktı).
     * Bitmiş / kapatılmış ve borcu kalmamış anlaşma arşive iner (görünmez, "Arşiv (N)" ile açılır).
     */
    private function getAgreementCards(): array
    {
        if (! \App\Support\Features::agreements()) {
            return ['active' => [], 'archived' => [], 'totals' => []];
        }
        $data = \App\Support\AgreementBalances::forParty($this->record);
        $rows = collect($data['rows']);

        return [
            'active'   => $rows->reject(fn ($r) => $r['archived'])->values()->all(),
            'archived' => $rows->filter(fn ($r) => $r['archived'])->values()->all(),
            'totals'   => \App\Support\AgreementBalances::totals($data),
        ];
    }

    /** "Hangisi için?" — bu carinin anlaşmaları (Ödeme Yaptım / Ödeme Aldım / hareketi düzenle / Bağla); $spread: "Hepsi" seçeneği de. */
    private function agreementChoiceField(\Closure|string $ledgerType, ?\Closure $editing = null, bool $spread = false, ?int $fixed = null): \Filament\Schemas\Components\Component
    {
        // Anlaşmanın kendi sayfasından "+ Ödeme yaptım / aldım" (kullanıcı 12.12): "Hangisi için?" listesi yok, ödeme o anlaşmaya.
        // Toplu ödeme / başka anlaşma cari sayfasındaki pencereden.
        if ($fixed && ($agreement = Agreement::where('party_id', $this->record->id)->find($fixed))) {
            return \Filament\Schemas\Components\Group::make([
                \Filament\Forms\Components\Hidden::make('agreement_choice')->default((string) $agreement->id),
                // Tutar yazılınca "tam eşleşen kalemi seç" (autoSelect) bu seçimi değiştirmesin.
                \Filament\Forms\Components\Hidden::make(AgreementPaymentChoice::MANUAL)->default(true)->dehydrated(false),
                \Filament\Schemas\Components\Text::make(new \Illuminate\Support\HtmlString('Bu ödeme <strong>'
                    . e(\App\Support\AgreementBalances::label($agreement)) . '</strong> anlaşmasına yazılır.')),
            ])->columnSpanFull();
        }

        return $spread
            ? AgreementPaymentChoice::fieldWithSpread(fn () => $this->record, $ledgerType, 'amount', $editing)
            : AgreementPaymentChoice::field(fn () => $this->record, $ledgerType, 'amount', $editing);
    }

    /**
     * Özetten "Ödeme yap / al" ile açılınca anlaşma seçili gelir (elle seçilmiş sayılır); değilse ödeme/tahsilatta
     * "Hepsi" seçeneği varsa o seçili gelir (08.12). Diğer alanlar varsayılanlarıyla.
     */
    private function fillWithAgreement(?Schema $schema, array $arguments, ?string $ledgerType = null): void
    {
        $schema?->fill();
        if (! $schema) {
            return;
        }
        if (in_array($ledgerType, array_keys(self::AGREEMENT_TYPES), true)) {
            return; // Alım / Satış Yaptım: "agreement" kalem listesini daraltır (withAgreementTabs); ödeme seçimi yok.
        }
        if (! empty($arguments['agreement'])) {
            $schema->fill([...$schema->getRawState(), 'agreement_choice' => (string) $arguments['agreement'], AgreementPaymentChoice::MANUAL => true]);
        } elseif ($ledgerType && ($all = AgreementPaymentChoice::initialChoice($this->record, $ledgerType))) {
            $schema->fill([...$schema->getRawState(), 'agreement_choice' => $all]);
        }
    }

    /** Argümandaki cari hareketi — yalnız bu carinin. */
    private function ledgerEntryArg(array $arguments): ?PartyLedgerEntry
    {
        return empty($arguments['entry']) ? null : PartyLedgerEntry::where('party_id', $this->record->id)->find($arguments['entry']);
    }

    /** Ekstrede anlaşmaya bağlı olmayan ödemenin yanındaki "Bağla": aynı "Hangisi için?" listesi. */
    public function linkAgreementAction(): Action
    {
        return Action::make('linkAgreement')
            ->modalHeading(fn (array $arguments): string => ($e = $this->ledgerEntryArg($arguments))
                ? $e->typeLabel() . ' ' . \App\Support\AgreementBalances::money((float) $e->amount) . ' ₺ · ' . $e->entry_date?->format('d.m.Y') : 'Bağla')
            ->modalSubmitActionLabel('Kaydet')
            ->modalWidth('2xl')
            ->fillForm(fn (array $arguments): array => [
                'amount' => $this->ledgerEntryArg($arguments)?->amount,
                'agreement_choice' => $this->ledgerEntryArg($arguments)?->spread ? AgreementPaymentChoice::ALL : $this->ledgerEntryArg($arguments)?->agreement_id,
            ])
            ->schema(fn (array $arguments): array => [
                Hidden::make('amount'),
                $this->agreementChoiceField((string) $this->ledgerEntryArg($arguments)?->type, fn () => $this->ledgerEntryArg($arguments), spread: true),
            ])
            ->action(function (array $data, array $arguments): void {
                $entry = $this->ledgerEntryArg($arguments);
                if (! $entry || ! \App\Support\AgreementBalances::directionFor((string) $entry->type)) {
                    return;
                }
                $entry->update(['agreement_id' => AgreementPaymentChoice::agreementId($data['agreement_choice'] ?? null, $this->record->id),
                    'spread' => AgreementPaymentChoice::spreads($data['agreement_choice'] ?? null)]);
                Notification::make()->success()->title('Kaydedildi')->send();
            });
    }

    /**
     * Tahsilat — ödeme yöntemi seçilir; "Çek" ise çek portföye eklenir (party_ledger_entry_id ile bağlı).
     * Model A: çek alınınca ekstre HEMEN düşer (tahsilat=alacak). Karşılıksız/tahsil Çekler ekranından yönetilir.
     */
    public function newCollectionAction(): Action
    {
        return Action::make('newCollection')
            ->modalHeading(fn (): string => 'Ödeme Aldım · ' . $this->record->name . ' borcu azalır')
            ->modalSubmitActionLabel('Kaydet')
            ->mountUsing(fn (?Schema $schema, array $arguments) => $this->fillWithAgreement($schema, $arguments, PartyLedgerEntry::TYPE_COLLECTION))
            ->schema(fn (array $arguments): array => [
                DatePicker::make('entry_date')->label('Tarih')->default(now())->required(),
                MoneyInput::make('amount', 'Tutar')->live(onBlur: true)
                    ->afterStateUpdated(fn (Get $get, Set $set) => AgreementPaymentChoice::autoSelect($get, $set, $this->record, PartyLedgerEntry::TYPE_COLLECTION)),
                Select::make('payment_type')
                    ->label('Ödeme Yöntemi')
                    ->options(array_filter([
                        'cash'          => 'Nakit',
                        'bank_transfer' => 'Havale',
                        'eft'           => 'EFT',
                        'check'         => \App\Support\Features::checks() ? 'Çek' : null,
                        'other'         => 'Diğer',
                    ]))
                    ->default('cash')
                    ->required()
                    ->live(),
                // Çekler — yalnız "Çek" seçilince; müşteri farklı vadeli birden çok çek verebilir (Yıldız 23.10).
                $this->chequesRepeater('Çeklerin toplamı tahsilat tutarına eşit olmalı. Her çek vadesinden önce WhatsApp\'tan hatırlatılır.'),
                \App\Support\Features::placeSaleCustomer()
                    ? \App\Support\Forms\SiteSelect::make('project_id', fn () => $this->record->id, 'Boş = Genel.')
                    : Select::make('project_id')
                        ->label(Labels::project() . ' (opsiyonel)')
                        ->options(fn () => Project::orderBy('name')->pluck('name', 'id'))
                        ->searchable()
                        ->helperText('Etiket/çıktı içindir — proje maliyet raporuna girmez.')
                        ->visible(fn () => \App\Support\Features::places()),
                $this->agreementChoiceField(PartyLedgerEntry::TYPE_COLLECTION, spread: true,
                    fixed: isset($arguments['agreement']) ? (int) $arguments['agreement'] : null),
                TextInput::make('description')->label('Açıklama')->maxLength(255)->columnSpanFull(),
                Textarea::make('notes')->label('Not')->rows(2)->columnSpanFull(),
            ])
            ->action(function (array $data, Action $action): void {
                $cheques = $this->chequesOrHalt($data, $action, 'tahsilat');
                $entry = $this->record->ledgerEntries()->create([
                    'agreement_id' => AgreementPaymentChoice::agreementId($data['agreement_choice'] ?? null, $this->record->id),
                    'spread'       => AgreementPaymentChoice::spreads($data['agreement_choice'] ?? null),
                    'entry_date'   => $data['entry_date'],
                    'amount'       => $data['amount'],
                    'project_id'   => $data['project_id'] ?? null,
                    'description'  => $data['description'] ?? null,
                    'notes'        => $data['notes'] ?? null,
                    'type'         => PartyLedgerEntry::TYPE_COLLECTION,
                    'payment_type' => $data['payment_type'] ?? null,
                ]);

                foreach ($cheques as $c) {
                    Check::create([
                        'party_id'              => $this->record->id,
                        'project_id'            => $data['project_id'] ?? null,
                        'party_ledger_entry_id' => $entry->id,
                        'check_number'          => $c['check_number'] ?? null,
                        'bank_name'             => $c['bank_name'] ?? null,
                        'issue_date'            => $data['entry_date'],
                        'due_date'              => $c['due_date'],
                        'amount'                => Money::store($c['amount'] ?? 0),
                        'status'                => 'portfolio',   // aldığım çek — vadesinde hatırlatılır, "Tahsil edildi" ile kapanır
                        'description'           => $data['description'] ?? null,
                    ]);
                }
            });
    }

    /**
     * İade Al (ÜST buton) — müşteri-merkezli. Tüm satışlarının iade edilebilir kalemleri tek liste;
     * her satır kendi satışına + fiyatına bağlı (LIFO/tahmin yok). Kaydederken satışa göre gruplanıp
     * her satış için processReturn çağrılır → stok geri + satis_iade (alacak) → ekstrede belirir.
     */
    public function returnEntryAction(): Action
    {
        return Action::make('returnEntry')
            ->modalHeading('İade Al')
            ->modalSubmitActionLabel('İadeyi Kaydet')
            ->fillForm(fn (): array => [
                'return_date' => now()->toDateString(),
                'lines'       => $this->record->returnableLines(),
            ])
            ->schema(SaleReturnForm::partyComponents())
            ->action(function (array $data): void {
                // Adet > 0 satırları satışa göre grupla → her satışa kendi iadesi.
                $bySale = [];
                foreach ($data['lines'] ?? [] as $line) {
                    if ((float) ($line['return_qty'] ?? 0) <= 0) {
                        continue;
                    }
                    $saleId = (int) ($line['sale_id'] ?? 0);
                    if ($saleId) {
                        $bySale[$saleId][] = $line;
                    }
                }

                foreach ($bySale as $saleId => $lines) {
                    Sale::find($saleId)?->processReturn($lines, $data['return_date'], $data['return_notes'] ?? null);
                }
            });
    }

    /**
     * İadeyi Geri Al — ekstredeki iade (satis_iade) satırından. SaleReturn silinir;
     * cascadeOnDelete ile stok girişi + satis_iade alacağı geri alınır (stok düşer, borç geri gelir).
     */
    public function cancelReturnAction(): Action
    {
        return Action::make('cancelReturn')
            ->requiresConfirmation()
            ->modalHeading('İadeyi Geri Al')
            ->modalDescription('Bu iadenin stok girişi ve alacak kaydı geri alınacak (stok tekrar düşer, borcu geri gelir). Emin misiniz?')
            ->modalSubmitActionLabel('Evet, geri al')
            ->action(function (array $arguments): void {
                SaleReturn::find($arguments['sale_return'])?->delete();
            });
    }

    /**
     * Alış / satış belgesini sil — Alışlar / Satışlar ekranı kapalı firmada (müteahhit, 22.10: anlaşmadan gelen tuğla "Aç" → 403).
     * Stok satırları ve cari kaydı belgeyle silinir (cascade); anlaşmadan düşülen miktar geri döner, anlaşma durumu yenilenir.
     */
    public function deleteDocumentAction(): Action
    {
        return Action::make('deleteDocument')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => ! empty($arguments['purchase']) ? 'Alışı sil' : 'Satışı iptal et · emin misin?')
            ->modalDescription(fn (array $arguments): string => ! empty($arguments['purchase'])
                ? 'Belge, kalemleri ve hesap kaydı silinir. Anlaşmadan geldiyse düşülen miktar anlaşmaya geri döner.'
                : 'Satış, ürünleri ve hesap kaydı silinir; ürünler stoğa geri döner, kişinin borcu o kadar düşer. Anlaşmadan geldiyse miktar anlaşmaya geri döner.')
            ->modalSubmitActionLabel(fn (array $arguments): string => ! empty($arguments['purchase']) ? 'Sil' : 'Evet, iptal et')
            ->color('danger')
            ->action(function (array $arguments): void {
                $doc = ! empty($arguments['purchase']) ? Purchase::find($arguments['purchase']) : Sale::find($arguments['sale'] ?? null);
                $this->deleteDocument($doc);
            });
    }

    /**
     * Alışı düzenle — ekstrede alış satırına tıklayınca (kullanıcı 22.10: "düzenleme ekranı açılsın, oradan düzenleyip veya silelim").
     * Proje, tarih, peşin, kalemler; "Sil" pencere içinde. Anlaşma bağı rebuildFromLines'ta ürün üzerinden korunur.
     */
    public function editPurchaseAction(): Action
    {
        return Action::make('editPurchase')
            ->modalHeading(fn (array $arguments): string => 'Alış #' . ($arguments['purchase'] ?? ''))
            ->modalSubmitActionLabel('Kaydet')
            ->slideOver()
            ->fillForm(function (array $arguments): array {
                $purchase = Purchase::findOrFail($arguments['purchase']);

                return [
                    // Projesiz alışta boş gelir → "Genel (projesiz)" bilerek seçilir (gözden kaçmasın).
                    'project_id'    => $purchase->project_id,
                    'purchase_date' => $purchase->purchase_date,
                    'paid'          => (bool) $purchase->paid,
                    'payment_type'  => $purchase->payment_type,
                    'notes'         => $purchase->notes,
                    ...AgreementForm::purchaseEditFill($purchase, AgreementForm::purchaseEditItems($purchase)),
                ];
            })
            // Alım Yaptım'ın aynısı (kullanıcı 22.10): anlaşma kalemi varsa "Anlaşmadan | Anlaşma dışı" sekmeleri, bu alıştakiler işaretli.
            ->schema(fn (array $arguments): array => AgreementForm::withAgreementTabs([
                AgreementForm::requiredProjectSelect('project_id'),
                DatePicker::make('purchase_date')->label('Tarih')->required(),
                Toggle::make('paid')->label('Peşin (parası verildi)')->live(),
                Select::make('payment_type')->label('Ödeme')->options(Purchase::PAYMENT_TYPES)->visible(fn (Get $get) => (bool) $get('paid')),
                TradeLines::repeater('in'),
                Textarea::make('notes')->label('Açıklama')->rows(2),
            ], Agreement::DIRECTION_PURCHASE, $this->record, ['project_id', 'purchase_date', 'paid', 'payment_type'],
                ($p = Purchase::find($arguments['purchase'] ?? null)) ? AgreementForm::purchaseEditItems($p) : collect(), projectField: false))
            ->action(function (array $data, array $arguments): void {
                $purchase = Purchase::findOrFail($arguments['purchase']);
                abort_if((int) $purchase->party_id !== (int) $this->record->id, 403);
                [$taken, , , $data] = AgreementForm::extract($data);
                $lines = [...AgreementForm::agreementLinesToPurchaseLines($taken, (int) $this->record->id),
                    ...array_map(fn ($l) => ['agreement_item_id' => null] + $l, $data['lines'] ?? [])];
                $project = $data['project_id'] ?? null;
                $before = $this->agreementIdsOf($purchase);
                \Illuminate\Support\Facades\DB::transaction(function () use ($purchase, $data, $lines, $project) {
                    $purchase->update([
                        'project_id'    => $project === AgreementForm::GENERAL ? null : $project,
                        'purchase_date' => $data['purchase_date'],
                        'paid'          => (bool) ($data['paid'] ?? false),
                        'payment_type'  => ($data['paid'] ?? false) ? ($data['payment_type'] ?? null) : null,
                        'notes'         => $data['notes'] ?? null,
                    ]);
                    $purchase->rebuildFromLines($lines, keepAgreementLinks: false);
                });
                Agreement::whereIn('id', $before->merge($this->agreementIdsOf($purchase))->unique())->get()
                    ->each(fn (Agreement $a) => AgreementDesk::refreshStatus($a));
                Notification::make()->success()->title('Alış güncellendi')->send();
            })
            // Sil: formu doğrulamadan (proje seçilmemiş olsa da) silme onayına geçer.
            ->extraModalFooterActions(fn (Action $action): array => [
                Action::make('deletePurchase')->label('Sil')->color('danger')
                    ->action(fn () => $this->replaceMountedAction('deleteDocument', ['purchase' => $action->getArguments()['purchase'] ?? null])),
            ]);
    }

    /** Belgeyi sil (bu carinin) + bağlı anlaşmaların durumunu yenile. */
    private function deleteDocument(Purchase|Sale|null $doc): void
    {
        if (! $doc || (int) $doc->party_id !== (int) $this->record->id) {
            return;
        }
        $agreements = $this->agreementIdsOf($doc);
        \Illuminate\Support\Facades\DB::transaction(fn () => $doc->delete());
        Agreement::whereIn('id', $agreements)->get()->each(fn (Agreement $a) => AgreementDesk::refreshStatus($a));
        Notification::make()->success()->title($doc instanceof Purchase ? 'Alış silindi' : 'Satış silindi')->send();
    }

    private function agreementIdsOf(Purchase|Sale $doc): \Illuminate\Support\Collection
    {
        return AgreementItem::whereIn('id', $doc->lines()->whereNotNull('agreement_item_id')->pluck('agreement_item_id'))
            ->pluck('agreement_id')->unique();
    }

    private function refreshAgreementsOf(Purchase|Sale $doc): void
    {
        Agreement::whereIn('id', $this->agreementIdsOf($doc))->get()->each(fn (Agreement $a) => AgreementDesk::refreshStatus($a));
    }

    /**
     * Anlaşmayı düzenle: ad, proje, not (kullanıcı 22.10: "proje seçmemişim"). "Gelen malları da taşı" → bu anlaşmadan gelen
     * alış/satışların projesi de değişir (belge + stok satırları + cari kaydı) — proje maliyeti doğru projeye geçer.
     */
    public function editAgreementAction(): Action
    {
        return Action::make('editAgreement')
            ->modalHeading(fn (array $arguments): string => 'Anlaşmayı düzenle · ' . ($this->agreementArg($arguments)?->title ?? ''))
            ->modalSubmitActionLabel('Kaydet')
            ->fillForm(function (array $arguments): array {
                $a = $this->agreementArg($arguments);

                return ['title' => $a->title, 'project_id' => $a->project_id, 'notes' => $a->notes, 'move_deliveries' => true,
                    'original_project_id' => $a->project_id, 'has_deliveries' => $a->hasDeliveries()];
            })
            ->schema([
                TextInput::make('title')->label('Anlaşma adı')->required()->maxLength(255),
                AgreementForm::projectSelect('project_id'),
                // Yalnız proje değişince ve önceden mal geldiyse (kullanıcı 26.10: proje aynıyken görünmesi kafa karıştırıyordu).
                Toggle::make('move_deliveries')
                    ->label('Gelen malları da bu projeye taşı')
                    ->helperText('Bu anlaşmadan önceden gelen alış/satışların projesi de değişir.')
                    ->visible(fn (Get $get) => \App\Support\Features::places() && $get('has_deliveries')
                        && (int) $get('project_id') !== (int) $get('original_project_id')),
                Hidden::make('original_project_id')->dehydrated(false),
                Hidden::make('has_deliveries')->dehydrated(false),
                Textarea::make('notes')->label('Not')->rows(2),
            ])
            ->action(function (array $data, array $arguments): void {
                $a = $this->agreementArg($arguments);
                $projectId = $data['project_id'] ?? null;
                \Illuminate\Support\Facades\DB::transaction(function () use ($a, $data, $projectId) {
                    $a->update(['title' => $data['title'], 'project_id' => $projectId, 'notes' => $data['notes'] ?? null]);
                    if (! ($data['move_deliveries'] ?? false) || ! \App\Support\Features::places()) {
                        return;
                    }
                    $lines = \App\Models\StockMovement::whereIn('agreement_item_id', $a->items()->pluck('id'));
                    foreach ([Purchase::class => 'purchase_id', Sale::class => 'sale_id'] as $model => $fk) {
                        foreach ($model::whereIn('id', (clone $lines)->whereNotNull($fk)->pluck($fk)->unique())->get() as $doc) {
                            $doc->update(['project_id' => $projectId]);
                            $doc->lines()->update(['project_id' => $projectId]);
                            PartyLedgerEntry::where($fk, $doc->id)->update(['project_id' => $projectId]);
                        }
                    }
                });
                Notification::make()->success()->title('Anlaşma güncellendi')->send();
            });
    }

    /**
     * Satışı Düzenle — ekstre içinden (kalem/adet/fiyat). SaleForm dolu gelir, rebuildFromLines yeniden kurar.
     * İadesi olan satış düzenlenemez (stok/bakiye bozulmasın) — önce iade "Satışı Aç"tan geri alınmalı.
     */
    public function editSaleAction(): Action
    {
        return Action::make('editSale')
            ->modalHeading('Satışı Düzenle')
            ->modalSubmitActionLabel('Kaydet')
            ->fillForm(function (array $arguments): array {
                $sale = Sale::findOrFail($arguments['sale']);

                return [
                    'project_id'    => $sale->project_id,
                    'sale_date'     => $sale->sale_date,
                    'manual_amount' => $sale->manual_amount,
                    'discount_amount' => $sale->discount_amount,
                    'notes'         => $sale->notes,
                    'lines'      => $sale->lines()->orderBy('id')->get()->map(fn ($m) => [
                        'product_id' => $m->product_id,
                        'quantity'   => \App\Support\Forms\TradeLines::inputQuantity($m->quantity),
                        'unit_price' => $m->unit_price !== null ? Money::format((float) $m->unit_price) : null,
                        'amount'     => $m->amount !== null ? Money::format((float) $m->amount) : null,
                    ])->toArray(),
                ];
            })
            // "Ürünsüz tutar" yalnız zaten ürünsüz tutarı olan satışta (eski toplu ciro, WhatsApp) — yoksa gizli (23.12); Satışlar ekranında aynen.
            ->schema(fn (array $arguments): array => SaleForm::components(withParty: false, dehydrateLines: true, partyId: $this->record->id,
                manualAmount: (float) (Sale::find($arguments['sale'] ?? null)?->manual_amount ?? 0) > 0))
            ->action(function (array $data, array $arguments): void {
                $sale = Sale::findOrFail($arguments['sale']);

                // Güvenlik ağı: iadesi olan satış düzenlenemez (buton zaten gizli ama sunucu tarafı da korur).
                if ($sale->saleReturns()->exists()) {
                    Notification::make()
                        ->danger()
                        ->title('Bu satışın iadesi var')
                        ->body('Önce hesap dökümündeki iade satırında "Geri Al" deyin, sonra düzenleyin.')
                        ->send();

                    return;
                }

                $sale->update([
                    'project_id' => $data['project_id'] ?? null,
                    'sale_date'  => $data['sale_date'],
                    'notes'      => $data['notes'] ?? null,
                    ...(array_key_exists('manual_amount', $data) ? ['manual_amount' => $data['manual_amount']] : []),
                    'discount_amount' => $data['discount_amount'] ?? null,
                ]);

                $sale->rebuildFromLines($data['lines'] ?? []);
            })
            // Satışı iptal et (23.12): pencere içinde, onay sorar (deleteDocument) — eskiden "Aç" → Satışlar sayfasına gitmek gerekiyordu.
            ->extraModalFooterActions(fn (Action $action): array => [
                Action::make('cancelSale')->label('Satışı iptal et')->color('danger')
                    ->action(fn () => $this->replaceMountedAction('deleteDocument', ['sale' => $action->getArguments()['sale'] ?? null])),
            ]);
    }

    /** Ekstre satırına tıklayınca: düzenle (Sil butonu pencere içinde). */
    public function editLedgerEntryAction(): Action
    {
        return Action::make('editLedgerEntry')
            ->modalHeading('Hareketi Düzenle')
            ->modalSubmitActionLabel('Kaydet')
            ->fillForm(function (array $arguments): array {
                $entry = PartyLedgerEntry::findOrFail($arguments['entry']);

                return [
                    'entry_date'  => $entry->entry_date,
                    'amount'      => $entry->amount,
                    'project_id'  => $entry->project_id,
                    'description' => $entry->description,
                    'notes'       => $entry->notes,
                    'due_date'    => $entry->due_date,
                    'type'        => $entry->type,
                    'payment_type' => $entry->payment_type,
                    'agreement_choice' => $entry->spread ? AgreementPaymentChoice::ALL : ($entry->agreement_id ?? AgreementPaymentChoice::OTHER),
                ];
            })
            ->schema(fn (array $arguments): array => [
                ...$this->ledgerFormSchema(),
                // Ödeme / tahsilatın yöntemi (23.12: düzenlemede görünmüyordu). Çekli satırda değişmez — çekler Çekler ekranından.
                Select::make('payment_type')->label('Yöntem')
                    ->options(fn (Get $get) => $get('payment_type') === 'check'
                        ? ['check' => 'Çek']
                        : ['cash' => 'Nakit', 'eft' => 'EFT', 'bank_transfer' => 'Havale', 'other' => 'Diğer'])
                    ->disabled(fn (Get $get) => $get('payment_type') === 'check')
                    ->dehydrated(fn (Get $get) => $get('payment_type') !== 'check')
                    ->placeholder('Belirtilmemiş')
                    ->visible(fn (Get $get) => in_array($get('type'), [PartyLedgerEntry::TYPE_PAYMENT, PartyLedgerEntry::TYPE_COLLECTION], true)),
                $this->agreementChoiceField(fn (Get $get) => $get('type'), fn () => $this->ledgerEntryArg($arguments), spread: true),
            ])
            ->action(function (array $data, array $arguments): void {
                $entry = PartyLedgerEntry::findOrFail($arguments['entry']);
                // Satışa/iadeye bağlı satırlar buradan değiştirilemez.
                abort_if($entry->sale_id !== null || $entry->sale_return_id !== null, 403);

                if ($arguments['delete'] ?? false) {
                    $entry->delete();

                    return;
                }

                if (array_key_exists('agreement_choice', $data)) {
                    $linkable = \App\Support\AgreementBalances::directionFor((string) $entry->type) !== null;
                    $data['agreement_id'] = $linkable ? AgreementPaymentChoice::agreementId($data['agreement_choice'], $this->record->id) : null;
                    $data['spread'] = $linkable && AgreementPaymentChoice::spreads($data['agreement_choice']);
                }
                unset($data['agreement_choice'], $data[AgreementPaymentChoice::MANUAL]);
                $entry->update($data);
            })
            ->extraModalFooterActions(fn (Action $action): array => [
                $action->makeModalSubmitAction('deleteLedgerEntry', arguments: ['delete' => true])
                    ->label('Sil')
                    ->color('danger'),
            ]);
    }

    public ?string $statementDateFrom = null;

    public ?string $statementDateTo = null;

    public ?string $statementProjectId = null;

    /** Ekstre anlaşma filtresi: anlaşma id'si ya da 'other' (anlaşma dışı). Bkz. PartyStatement::filterByAgreement. */
    public ?string $statementAgreement = null;

    /** Kalemli ekstre (27.10): alış / satış satırlarının altında kalemler; yazdır da aynı. */
    public bool $statementDetailed = false;

    public function mount(int | string $record): void
    {
        parent::mount($record);

        // Ekstre sabit: bu yılın 01.01'inden bugüne (bitiş açık). Önceki yıllar Açılış/Devir olur.
        $this->statementDateFrom = now()->startOfYear()->toDateString();
    }

    // Başlıkta "… düzenle" yerine sadece cari adı.
    public function getTitle(): string
    {
        return $this->record->name;
    }

    // Breadcrumb: "Cariler › {ad}" — sondaki "Düzenle" kaldırıldı.
    public function getBreadcrumbs(): array
    {
        return [
            PartyResource::getUrl('index') => 'Kişiler ve Firmalar',
            $this->record->name,
        ];
    }

    /**
     * Filtreli ekstre yazdırma URL'i (footer'daki butona verilir).
     */
    public function statementPrintUrl(): string
    {
        return route('party.statement.print', array_merge(
            ['party' => $this->record],
            $this->statementFilters(),
        ));
    }

    /**
     * Ekstre filtreleri (boş olanlar elenir) — hem getFooter hem yazdır URL'i kullanır.
     */
    private function statementFilters(): array
    {
        return array_filter([
            'date_from'  => $this->statementDateFrom,
            'date_to'    => $this->statementDateTo,
            'project_id' => $this->statementProjectId,
            'agreement'  => \App\Support\Features::agreements() ? $this->statementAgreement : null,
            'detailed'   => $this->statementDetailed ? 1 : null,
        ], fn ($v) => filled($v));
    }

    /** "Standart" — filtreyi varsayılana döndür: bu yılın 01.01'i → açık, proje yok. */
    public function clearStatementFilters(): void
    {
        $this->statementDateFrom = now()->startOfYear()->toDateString();
        $this->statementDateTo = null;
        $this->statementProjectId = null;
        $this->statementAgreement = null;
    }

    /** Anlaşma penceresi → "Dökümde gör": ekstre o anlaşmaya süzülür, tarih sınırı kalkar (anlaşmanın tüm satırları görünsün). */
    public function showAgreementInStatement(int $agreementId): void
    {
        $this->statementAgreement = (string) $agreementId;
        $this->statementDateFrom = null;
        $this->statementDateTo = null;
        $this->statementProjectId = null;
        $this->unmountAction();
        $this->js("document.getElementById('cari-ekstre')?.scrollIntoView({ behavior: 'smooth' })");
    }

    /** Ekstre anlaşma seçenekleri: carinin tüm anlaşmaları (arşiv dahil) + anlaşma dışı. Anlaşma yoksa boş (seçim görünmez). */
    private function getStatementAgreements(): array
    {
        if (! \App\Support\Features::agreements()) {
            return [];
        }
        $agreements = Agreement::where('party_id', $this->record->id)->with('project')
            ->orderByDesc('agreement_date')->orderByDesc('id')->get();
        if ($agreements->isEmpty()) {
            return [];
        }
        $directions = $agreements->pluck('direction')->unique();

        return $agreements->mapWithKeys(fn (Agreement $a) => [(string) $a->id => \App\Support\AgreementBalances::label($a)])->all()
            + ['other' => $directions->count() > 1 ? 'Anlaşma dışı' : \App\Support\AgreementBalances::otherLabel($directions->first())];
    }

    public function getFooter(): ?\Illuminate\Contracts\View\View
    {
        if (! $this->record) {
            return null;
        }

        return view('filament.resources.parties.edit-footer', [
            'party'            => $this->record,
            'statement'        => PartyStatement::build($this->record, $this->statementFilters()),
            'statementProjects' => $this->getStatementProjects(),
            'statementDateFrom' => $this->statementDateFrom,
            'statementDateTo'   => $this->statementDateTo,
            'statementProjectId' => $this->statementProjectId,
            'statementAgreements' => $this->getStatementAgreements(),
            'statementAgreement'  => $this->statementAgreement,
            // "Kalemleri göster" yalnız carinin ürün satırlı belgesi varsa (basit alış/satış yapanda anahtar yok).
            'statementHasLines'   => \App\Models\StockMovement::where('party_id', $this->record->id)
                ->where(fn ($q) => $q->whereNotNull('purchase_id')->orWhereNotNull('sale_id'))->exists(),
            'statementDetailed'   => $this->statementDetailed,
            'activityLogs'     => $this->getActivityLogs(),
            'contracts'        => $this->getContractRows(),
            'invoices'         => $this->getInvoiceRows(),
            'checks'           => $this->getCheckRows(),
            'agreements'       => $this->getAgreementCards(),
            'specialPriceCount' => \App\Models\PartyPrice::where('party_id', $this->record->id)->count(),
            'siteCount'        => \App\Support\Features::places() ? Project::where('party_id', $this->record->id)->whereIn('status', \App\Support\SiteProjects::OPEN)->count() : 0,
            // "Bağla" düğmesi yalnız o yönde seçilecek anlaşma varsa.
            'linkableTypes'    => \App\Support\Features::agreements() ? array_values(array_filter(
                [PartyLedgerEntry::TYPE_PAYMENT, PartyLedgerEntry::TYPE_COLLECTION],
                fn ($t) => \App\Support\AgreementBalances::choices($this->record, $t) !== [])) : [],
        ]);
    }

    /**
     * Bu carinin ekstresinde geçen projeler (sözleşme + gider + elle hareket) → [id => ad].
     */
    private function getStatementProjects(): array
    {
        if (! \App\Support\Features::places()) {
            return []; // projesiz kurulum: ekstrede proje filtresi yok
        }

        $party = $this->record;

        $ids = collect()
            ->merge(Contract::withoutGlobalScope('purchase')->where('party_id', $party->id)->pluck('project_id'))
            ->merge(PartyLedgerEntry::where('party_id', $party->id)->pluck('project_id'))
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return Project::whereIn('id', $ids)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * İşlem geçmişi (kullanıcı 21.10: "log gibi çalışsın, silinse de güncellense de görünsün"): bu carinin defter satırları,
     * yeniden eskiye. Eski "Aktivite Zaman Çizgisi" o an var olan kayıtlardan çiziliyordu — silinen kayıt kayboluyordu.
     */
    private function getActivityLogs(): \Illuminate\Support\Collection
    {
        return \App\Models\ActivityLog::where('party_id', $this->record->id)
            ->orderByDesc('happened_at')->orderByDesc('id')->limit(500)->get();
    }

    private function getContractRows(): array
    {
        $party = $this->record;

        return Contract::query()
            ->with(['project', 'payments', 'invoices', 'items', 'deliveries.project', 'deliveries.unit', 'deliveries.contractItem.unit'])
            ->where('party_id', $party->id)
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function (Contract $contract) {
                $paid     = (float) $contract->payments->sum('amount');
                $invoiced = (float) $contract->invoices->sum('total_amount');
                $total    = $contract->reportableTotal();

                if ($contract->invoices->count() === 0) {
                    $invoiceStatus = 'none';
                } elseif ($invoiced >= $total - 0.01) {
                    $invoiceStatus = 'complete';
                } else {
                    $invoiceStatus = 'partial';
                }

                $deliveryByProject = [];
                foreach ($contract->deliveries as $delivery) {
                    $projectId   = $delivery->project_id ?? 0;
                    $projectName = $delivery->project?->name ?? 'Projesiz';

                    if (! isset($deliveryByProject[$projectId])) {
                        $deliveryByProject[$projectId] = [
                            'project'  => $projectName,
                            'quantity' => 0,
                            'amount'   => 0,
                            'unit'     => $delivery->unit?->code ?? $delivery->contractItem?->unit?->code,
                        ];
                    }

                    $deliveryByProject[$projectId]['quantity'] += (float) $delivery->quantity;
                    $deliveryByProject[$projectId]['amount']   += (float) $delivery->amount;
                }

                return [
                    'title'               => $contract->title,
                    'project'             => $contract->project?->name,
                    'status'              => $contract->status,
                    'total'               => $total,
                    'paid'                => $paid,
                    'remaining'           => max(0, $total - $paid),
                    'invoiced'            => $invoiced,
                    'uninvoiced'          => max(0, $total - $invoiced),
                    'invoice_status'      => $invoiceStatus,
                    'delivery_by_project' => array_values($deliveryByProject),
                    'has_deliveries'      => count($deliveryByProject) > 0,
                ];
            })
            ->all();
    }

    private function getInvoiceRows(): array
    {
        $party = $this->record;

        return Invoice::query()
            ->with('contract')
            ->whereHas('contract', fn ($q) => $q->where('party_id', $party->id))
            ->orderBy('invoice_date', 'desc')
            ->get()
            ->map(fn (Invoice $invoice) => [
                'date'           => optional($invoice->invoice_date)->format('d.m.Y'),
                'invoice_number' => $invoice->invoice_number,
                'contract_title' => $invoice->contract?->title ?? '—',
                'amount'         => (float) $invoice->total_amount,
                'has_pdf'        => filled($invoice->invoice_path),
                'pdf_url'        => filled($invoice->invoice_path)
                    ? route('invoice.file', ['filename' => basename($invoice->invoice_path)])
                    : null,
            ])
            ->all();
    }

    private function getCheckRows(): array
    {
        $party = $this->record;

        return Check::query()
            ->with('project')
            ->where('party_id', $party->id)
            ->orderBy('due_date')
            ->get()
            ->map(fn (Check $check) => [
                'project'  => $check->project?->name ?? 'Projesiz',
                'due_date' => optional($check->due_date)->format('d.m.Y'),
                'amount'   => (float) $check->amount,
                'status'   => $check->status,
            ])
            ->all();
    }
}
