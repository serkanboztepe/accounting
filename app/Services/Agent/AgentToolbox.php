<?php

namespace App\Services\Agent;

use App\Models\AssistantMemory;
use App\Models\Party;
use App\Services\Agent\Ops\AgentProposal;
use App\Services\Agent\Ops\OperationAdapter;
use App\Services\Agent\Tools\ReadTools;
use Illuminate\Support\Facades\Cache;
use App\Tenancy\Tenancy;

/**
 * Bir turun araç kutusu (plan v5 §2): okuma araçları + öneri/onay/soru/hafıza. Müşterinin HAM mesajı burada tutulur — onay ve
 * vazgeçme kararında ajanın söylediğine değil, bu metne bakılır. Gölge modunda yazan araçlar hiçbir şey yapmaz, yapılmış gibi döner.
 *
 * Turun dışarıya etkisi `outcome`da toplanır: gönderilecek kart, soru, onay metni. Müşteriye giden rakamlı metni kod üretir.
 */
final class AgentToolbox
{
    /** @var array{card: ?string, proposal_id: ?int, confirmed: ?string, question: ?string, cancelled: bool, notes: list<string>, handover: ?string, media: ?array{0:string,1:string}} */
    public array $outcome = ['card' => null, 'proposal_id' => null, 'confirmed' => null, 'question' => null, 'cancelled' => false, 'notes' => [], 'handover' => null, 'media' => null, 'closed' => null];

    /** Bu turda araçlardan okunan ve müşterinin yazdığı rakamlar — ajanın kendi cümlesindeki tutar bunlardan biri olmalı (04.12). @var list<float> */
    private array $seenNumbers = [];

    public function __construct(private string $phone, private string $rawMessage, private bool $shadow = false)
    {
        $this->seenNumbers = array_map('abs', Ops\Numbers::in($rawMessage));
        if (! $shadow) {
            Ops\PendingQuestions::noteReply($phone, $rawMessage); // yalnız seçenek numarası = son sorunun cevabı (12.12)
        }
    }

    /** Ajanın "bu mesaj şu bekleyen sorunun cevabı" işareti (ŞU ANKİ DURUM → [soru id]); kod bir daha sormaz. */
    private function markAnswered(array $in): void
    {
        if (! $this->shadow) {
            Ops\PendingQuestions::markAnswered($this->phone, (array) ($in['answered_questions'] ?? []));
        }
    }

    /**
     * Rakam kilidi (04.12, Ferhat: panelden düzeltilen Abdullah Uçar bakiyesi yerine konuşmadaki eski 810.866 söylendi): ajanın kendi
     * cümlesindeki PARA tutarlarından (₺ / TL / lira ile yazılan, 1.000 ve üstü) bu turda okunmamış olanlar. Kod metni (kart, onay,
     * soru) varken ajanın rakamlı cümlesi zaten gitmez (AgentTurn::replies) — denetim yalnız serbest cevaba.
     *
     * @return list<float>
     */
    public function unverifiedAmounts(string $text): array
    {
        if ($this->outcome['card'] !== null || $this->outcome['question'] !== null || $this->outcome['confirmed'] !== null || $this->outcome['media'] !== null) {
            return [];
        }
        preg_match_all('/(\d{1,3}(?:\.\d{3})+(?:,\d+)?|\d{4,}(?:,\d+)?)\s*(?:₺|tl(?!\p{L})|lira)/iu', $text, $m);
        $out = [];
        foreach ($m[1] as $raw) {
            $n = Ops\Numbers::in($raw)[0] ?? null;
            if ($n === null || $n < 1000) {
                continue;
            }
            foreach ($this->seenNumbers as $seen) {
                if (abs($n - $seen) < 0.5) {
                    continue 2;
                }
            }
            $out[] = $n;
        }
        $out = array_values(array_unique($out, SORT_REGULAR));

        return $out === [] ? [] : $this->dropOwnTotals($text, $out);
    }

    /**
     * Ajanın kendi topladığı tutar (17.12, Oktay: 3 market fişi = 3.605,30 ₺) kayıtta tek başına geçmez: aynı cevapta yazdığı
     * doğrulanmış tutarların toplamıysa doğrulanmış sayılır; yeni doğrulanan toplam bir üst toplamın parçası olabilir.
     *
     * @param  list<float>  $unverified
     * @return list<float>
     */
    private function dropOwnTotals(string $text, array $unverified): array
    {
        preg_match_all('/(\d{1,3}(?:\.\d{3})+(?:,\d+)?|\d+(?:,\d+)?)\s*(?:₺|tl(?!\p{L})|lira)/iu', $text, $m);
        $cents = fn (float $n) => (int) round($n * 100);
        $pending = array_map($cents, $unverified);
        $parts = [];
        foreach ($m[1] as $raw) {
            $c = $cents(Ops\Numbers::in($raw)[0] ?? 0);
            if ($c > 0 && ! in_array($c, $pending, true)) {
                $parts[] = $c;
            }
        }
        do {
            $changed = false;
            $sums = [0 => 0]; // toplam => kaç parça
            foreach (array_slice($parts, 0, 20) as $p) {
                foreach ($sums as $s => $k) {
                    if (count($sums) > 50000) {
                        break 2;
                    }
                    $sums[$s + $p] ??= $k + 1;
                }
            }
            foreach ($pending as $i => $c) {
                if (($sums[$c] ?? 0) >= 2) {
                    $parts[] = $c;
                    unset($pending[$i]);
                    $changed = true;
                }
            }
        } while ($changed && $pending !== []);

        return array_values(array_filter($unverified, fn ($n) => in_array($cents($n), $pending, true)));
    }

    /** Araç sonucundaki tüm rakamlar (sayı alanları ve metin içindekiler). */
    private function noteNumbers(mixed $value): void
    {
        if (is_int($value) || is_float($value)) {
            $this->seenNumbers[] = abs((float) $value);
        } elseif (is_string($value)) {
            foreach (Ops\Numbers::in($value) as $n) {
                $this->seenNumbers[] = abs($n);
            }
            if (is_numeric($value)) {
                $this->seenNumbers[] = abs((float) $value);
            }
        } elseif (is_array($value)) {
            foreach ($value as $v) {
                $this->noteNumbers($v);
            }
        }
    }

    /** Tanımlar kurulurken açık sayılan özellik anahtarları (config/modules) — hepsi. */
    private const SCHEMA_FEATURES = ['agent_live', 'agent_shadow', 'agreements', 'assistant_pilot', 'cari_supplier', 'checks', 'contracts',
        'daily_nudge', 'dashboard', 'direct_sales', 'expenses', 'fast_save', 'land_share', 'natural_voice', 'place_cost', 'proactive_alerts',
        'projects', 'property_tax', 'purchase_contracts', 'purchases', 'quotes', 'report_monthly', 'report_project', 'report_sales',
        'report_stock', 'revenue_prompt', 'sales_contracts', 'sales_desk', 'smart_assistant', 'stock'];

    /**
     * TÜM FİRMALARDA BAYT BAYT AYNI tanımlar (23.11, maliyet): araçlar + çekirdek talimat tek ortak önek → bir firmanın turu
     * ya da `agent:warm-cache` önbelleğe yazınca hepsi okur. Bu yüzden tanımlar her özellik AÇIK sayılarak kurulur; firmanın
     * gerçek ayarı kayıtta geçerlidir (kapalı türü OperationAdapter reddeder). Ayar yalnız kurulum süresince değişir, sonra geri döner.
     */
    public static function definitions(): array
    {
        $modules = (array) config('modules', []);
        $direction = config('app.agreement_direction');
        config(['modules' => array_merge($modules, array_fill_keys(self::SCHEMA_FEATURES, true)),
            'app.agreement_direction' => \App\Support\FeatureSettings::AGREEMENT_BOTH]);
        try {
            return self::buildDefinitions();
        } finally {
            config(['modules' => $modules, 'app.agreement_direction' => $direction]);
        }
    }

    private static function buildDefinitions(): array
    {
        $entry = [
            'type' => 'object',
            'properties' => [
                'kind' => ['type' => 'string', 'enum' => [...OperationAdapter::KINDS, ...OperationAdapter::EXTENDED_KINDS],
                    'description' => 'expense = kişisiz harcama (mazot, kira, fatura) · payment = kişiye verilen para · collection = kişiden alınan para · '
                        . 'sale = kişiye satılan iş/mal · purchase = kişiden alınan iş/mal · debt_note = eski/devreden borç ya da alacak (kayıtlarda yoktu) · '
                        . 'trade_sale = ÜRÜNLER\'deki malın satışı ya da günün kasası/cirosu (items; kasa: cash_amount + card_amount, kişi yok; toplama indirim: discount) · '
                        . 'trade_purchase = ÜRÜNLER\'deki malın alışı, stoğa girer (items) · stock_count = sayım ("un 9 kaldı") · stock_setting = günlük kullanım / uyarı eşiği / alış fiyatı · '
                        . 'product_add = yeni ürün kartı · production = kendi ürettiğin mal stoğa girer · salary = personele maaş ödemesi ya da maaştan kesinti · '
                        . 'employee_setting = personel kaydı / maaşı / maaş günü · reminder = hatırlatma kur ya da değiştir · recurring_expense = düzenli gider (her gün/hafta/ay) · '
                        . 'recurring_stop = düzenli gideri durdur · product_rename = ürün kartının adı değişiyor · forget = öğretilen bilgiyi unut (memory_subject) · agreement = kişiyle ileride gelecek mal/iş için anlaşma (agreement_items, agreement_payments, yön) · '
                        . 'agreement_delivery = açık anlaşmadan mal geldi / iş yapıldı (delivery_lines; AÇIK ANLAŞMALAR\'daki kalem id\'leri). '
                        . 'Ürünlü, personelli ve anlaşmalı türler yalnız o özelliği açık işletmede çalışır; kapalıysa sistem söyler. '
                        . 'ÇEK: payment / collection (ya da ödenmiş purchase / sale) kaydına `checks` (tek tek: no, vade, tutar) ya da `check_plan` (kural: "3 çek aylık") ekle.'],
                'amount' => ['type' => 'number', 'description' => 'TL, tam tutar (120 bin → 120000)'],
                'party_id' => ['type' => ['integer', 'null'], 'description' => 'Kayıtlı kişi (KİŞİLER listesi / find_party)'],
                'party_name' => ['type' => ['string', 'null'], 'description' => 'Kişi kayıtlı değilse adı, müşterinin yazdığı gibi'],
                'new_party' => ['type' => ['boolean', 'null'], 'description' => 'true: benzer adlı kayıtlı kişi olsa da bu YENİ biri (müşteri teyit ettiyse)'],
                'date' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD; söylenmediyse null (bugün)'],
                'description' => ['type' => ['string', 'null'], 'description' => 'Kısa açıklama (ne için / ne alındı); yoksa null'],
                'paid' => ['type' => ['boolean', 'null'], 'description' => 'sale/purchase/expense: parası ödendi mi. sale/purchase için zorunlu — bilmiyorsan sor'],
                'paid_assumed' => ['type' => ['boolean', 'null'], 'description' => 'true: müşteri BU kayıt için ödendiğini söylemedi; paid ya da agreement_payments başka kayıttan, alışkanlıktan ya da belirsiz bir cevaptan çıkarıldı. Sistem kart çıkarmaz, sormanı ister'],
                'assumed' => ['type' => ['array', 'null'], 'items' => ['type' => 'string', 'enum' => ['kind', 'category', 'party', 'paid', 'amount']],
                    'description' => 'Müşterinin BU kayıt için söylediğinden ya da belgeden DEĞİL; önceki konuşmadan, başka bir sorudan, benzer kayıttan, alışkanlıktan ya da tahminle çıkardığın alanlar: kind = kaydın türü (gider/alış/ödeme…), category = gider kategorisi / ne gideri olduğu, party = kişi, paid = ödendi bilgisi, amount = tutar. Sistem kart çıkarmaz, sormanı ister'],
                'party_assumed' => ['type' => ['boolean', 'null'], 'description' => 'true: müşteri bu kişinin satışın/alışın karşı tarafı (malı alan / satan, parayı veren / alan) olduğunu söylemedi; kişiyi "X\'in işinde / şantiyesinde / evinde" gibi bir sözden, önceki kayıttan ya da tahminle çıkardın. Sistem kart çıkarmaz, sormanı ister'],
                'payment_type' => ['type' => ['string', 'null'], 'enum' => [...OperationAdapter::PAYMENT_TYPES, null], 'description' => 'Söylendiyse: cash, eft, bank_transfer, check…'],
                'purpose' => ['type' => ['string', 'null'], 'enum' => [...OperationAdapter::PURPOSES, null],
                    'description' => 'payment/collection: debt = var olan borca karşılık · advance = önden, iş/mal sonra · loan = borç verdim · on_behalf = o kişi ADINA başkasına ödendi (harç, fatura, kurs ücreti), hesabına yazılır'],
                'debt_side' => ['type' => ['string', 'null'], 'enum' => ['payable', 'receivable', null], 'description' => 'debt_note: payable = biz ona borçluyuz · receivable = o bize borçlu'],
                'project_id' => ['type' => ['integer', 'null'], 'description' => 'Yer / şantiye / şube (listeden)'],
                'project_name' => ['type' => ['string', 'null'], 'description' => 'Listede olmayan YENİ yer adı (müşteri söylediyse)'],
                'no_project' => ['type' => ['boolean', 'null'], 'description' => 'true: müşteri "genel" dedi, yere yazılmayacak'],
                'category_id' => ['type' => ['integer', 'null'], 'description' => 'expense: gider kategorisi (listeden)'],
                'category_name' => ['type' => ['string', 'null'], 'description' => 'expense: listede yoksa yeni kategori adı'],
                'due_date' => ['type' => ['string', 'null'], 'description' => 'Veresiye satış/alış/borçta ödeme günü söylendiyse YYYY-MM-DD'],
                'agreement_id' => ['type' => ['integer', 'null'], 'description' => 'payment/collection belli bir anlaşma içinse (party_overview → anlaşmalar)'],
                'allow_duplicate' => ['type' => ['boolean', 'null'], 'description' => 'true: aynı kişi/tutar yakın günde var ama müşteri AYRI ödeme olduğunu söyledi'],
                'total_ok' => ['type' => ['boolean', 'null'], 'description' => 'agreement: sistem "kalemlerin toplamı belgedeki toplamla tutmuyor" dedi ve müşteri kalemlerin doğru olduğunu söyledi'],
                'payments_skipped' => ['type' => ['boolean', 'null'], 'description' => 'agreement: sistem ödeme tutarlarını sordu ve müşteri ödeme olmadığını / geçilmesini söyledi'],
                'replace' => ['type' => ['string', 'null'], 'enum' => ['replace', 'separate', null], 'description' => 'agreement: aynı kişiyle açık anlaşma varken — replace = eskisinin yerine (eskiler kapanır) · separate = ayrı anlaşma (müşteri söylediyse)'],
                'no_agreement' => ['type' => ['boolean', 'null'], 'description' => 'payment/collection: kişinin açık anlaşması var ama müşteri bu paranın anlaşma dışı olduğunu söyledi'],
                'agreement_spread' => ['type' => ['boolean', 'null'], 'description' => 'payment/collection: müşteri parayı birden çok anlaşmaya/borca toplu verdi ("hepsine", "toplu", "kalanına say") — en eski borçtan dağıtılır. Anlaşma söylenmediyse sistem kendisi seçer; vermen gerekmez'],
                'purchase_confirmed' => ['type' => ['boolean', 'null'], 'description' => 'purchase: sistem "bu kişi müşterin" dedi, müşteri gerçekten ondan aldığını söyledi'],
                'payee_answered' => ['type' => ['boolean', 'null'], 'description' => 'expense + unnamed_payee: sistem "bu para X\'e mi gitti" dedi, müşteri ayrı gider dedi'],
                'stock_done' => ['type' => ['boolean', 'null'], 'description' => 'goods_name: müşteri bu malın stoğunu tutmadığını söyledi'],
                'past_ok' => ['type' => ['boolean', 'null'], 'description' => 'checks: vadesi geçmiş çek için müşteri "eski çek, öyle kalsın" dedi'],
                'past_checks' => ['type' => ['string', 'null'], 'enum' => ['paid', 'pending', null], 'description' => 'agreement: vadesi geçmiş çekler için müşteri cevabı — paid = ödendi · pending = bekliyor'],
            ],
            'required' => ['kind'],
        ];
        // Ürün, kasa, stok, maaş, personel, hatırlatma, düzenli gider alanları: eski asistanın şemasındaki tanımlarıyla (aynı anlam, aynı kayıt).
        $legacy = app(\App\Services\Whatsapp\ExpenseExtractor::class)->entrySchema()['properties'] ?? [];
        foreach (OperationAdapter::EXTENDED_FIELDS as $field) {
            if (isset($legacy[$field]) && ! isset($entry['properties'][$field])) {
                $entry['properties'][$field] = $legacy[$field];
            }
        }

        return [
            ...ReadTools::definitions(),
            [
                'name' => 'propose',
                'description' => 'Kayıt / silme / düzeltme ÖNER (hiçbir şey yazmaz). İşlemler sırayla sistemde denenir: eksik ya da çelişki varsa "bulgular" döner '
                    . '(düzeltip yeniden öner ya da müşteriye sor); yoksa kartı sistem hazırlar ve bu turun sonunda müşteriye gönderir — sen kartı yazma. '
                    . 'Sonuçtaki "etki" gerçek kayıttan gelir (bakiye önce → sonra): müşterinin anlattığıyla tutmuyorsa (ör. "622 kaldı" dedi ama kart başka gösteriyor) '
                    . 'öneriyi düzelt. Birbirine bağlı işlemleri TEK öneride ver (önce eski borç, sonra ödeme). Yeni öneri öncekinin yerine geçer.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'ops' => ['type' => 'array', 'description' => 'Sırayla uygulanacak işlemler', 'items' => [
                            'type' => 'object',
                            'properties' => [
                                'type' => ['type' => 'string', 'enum' => AgentProposal::OP_TYPES,
                                    'description' => 'record = yeni kayıt (entry) · delete = kayıt sil (refs) · edit = kaydı düzelt (ref + entry: doğru hâlinin TAMAMI) · '
                                        . 'target_balance = "X kaldı / X borcum var": kayıtla karşılaştır (party_id, side, amount, reason) · '
                                        . 'check_cleared = bekleyen çek ödendi / tahsil edildi (check_ids; yeni para kaydı yazılmaz) · '
                                        . 'check_endorse = elindeki ALINMIŞ çeki başkasına verdi / ciro etti (check_ids + party_id = çeki alan kişi, date söylendiyse; yeni çek açılmaz, alan kişiye ödeme yazılır) · '
                                        . 'return = iade: sattığımız mal geri geldi / aldığımız mal geri verildi (party, text, side, quantity, amount, money_back) · '
                                        . 'place_add = boş yer / şantiye / şube / tarla aç (places), para kaydı olmadan'],
                                'entry' => $entry,
                                'refs' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'delete: silinecek kayıtların ref\'leri (ör. "ledger:12")'],
                                'ref' => ['type' => ['string', 'null'], 'description' => 'edit: düzeltilecek kaydın ref\'i'],
                                'party_id' => ['type' => ['integer', 'null'], 'description' => 'target_balance: kişi · check_endorse: çeki verdiği (alan) kişi'],
                                'side' => ['type' => ['string', 'null'], 'enum' => ['we_owe', 'they_owe', 'closed', 'sale', 'purchase', null],
                                    'description' => 'target_balance: we_owe / they_owe / closed (müşterinin söylediği durum) · return: sale = bizim sattığımız geri geldi, purchase = bizim aldığımız geri gitti'],
                                'amount' => ['type' => ['number', 'null'], 'description' => 'target_balance: söylenen kalan tutar · return: iade tutarı (yalnız söylendiyse)'],
                                'check_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'check_cleared / check_endorse: çek id\'leri (party_overview → açık_çekler ya da report open_checks)'],
                                'party' => ['type' => ['string', 'null'], 'description' => 'return: kime satılmıştı / kimden alınmıştı (kayıtlı ad)'],
                                'text' => ['type' => ['string', 'null'], 'description' => 'return: mal adı ya da açıklamadaki kelime ("yem", "süt")'],
                                'date' => ['type' => ['string', 'null'], 'description' => 'return: asıl satış/alış tarihi söylendiyse YYYY-MM-DD · check_endorse: çeki verdiği gün (söylendiyse; vade DEĞİL)'],
                                'quantity' => ['type' => ['number', 'null'], 'description' => 'return: geri gelen/giden miktar; söylenmediyse null (tamamı)'],
                                'money_back' => ['type' => ['boolean', 'null'], 'description' => 'return: true = parası da geri verildi/alındı'],
                                'places' => ['type' => 'array', 'description' => 'place_add: açılacak yerler. name = yerin adı, işletmenin YERLER listesindeki ad biçimiyle '
                                    . '(ör. listede "Tarla 123/50 · 2026" varsa "Tarla 174/2 · 2026"); note = kısa not (ne ekili, dönüm, kira/kendi malı) ya da null',
                                    'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'note' => ['type' => ['string', 'null']]], 'required' => ['name']]],
                                'reason' => ['type' => ['string', 'null'], 'enum' => ['payment', 'old_debt', null],
                                    'description' => 'target_balance, fark varsa ve müşteri sebebini söylediyse: payment = yazılmamış ödeme/tahsilat · old_debt = eski borç farklıydı'],
                            ],
                            'required' => ['type'],
                        ]],
                        'open_card' => ['type' => ['string', 'null'], 'enum' => ['replace', 'separate', null],
                            'description' => 'Yalnız müşteriye GÖSTERİLMİŞ, cevap bekleyen kart varken (ŞU ANKİ DURUM): replace = bu öneri o kartın düzeltmesi/eki '
                                . '("tutar 22 değil 25", "imar durumu 8000 de ekle"), kartın yerine geçer · separate = ilgisiz YENİ bir kayıt (başka kişi/iş), '
                                . 'sıraya girer; açık kart çözülünce sistem kendisi gösterir. Açık kart yoksa boş bırak.'],
                        'answered_questions' => ['type' => 'array', 'items' => ['type' => 'string'],
                            'description' => 'Müşterinin bu mesajı CEVAP BEKLEYEN SORULARIN\'dan birinin cevabıysa o sorunun id\'si ([soru …]); değilse boş bırak.'],
                    ],
                    'required' => ['ops'],
                ],
            ],
            [
                'name' => 'confirm',
                'description' => 'Açık kartı kaydet. Yalnız müşteri BU mesajında onay verdiyse çağır. Sistem müşterinin kendi mesajına bakar: onay yoksa, kartta olmayan '
                    . 'bir rakam yazdıysa ya da kayıtlar değiştiyse reddeder ve sebebini söyler. Başarılıysa "kaydedildi" mesajını sistem gönderir.',
                'input_schema' => ['type' => 'object', 'properties' => ['proposal_id' => ['type' => 'integer', 'description' => 'ŞU ANKİ DURUM → açık öneri id']], 'required' => ['proposal_id']],
            ],
            [
                'name' => 'cancel',
                'description' => 'Açık kartı kapat (kayıt yapılmaz). Yalnız müşteri bu mesajında vazgeçtiyse ("iptal", "vazgeç", "hayır", "kaydetme").',
                'input_schema' => ['type' => 'object', 'properties' => ['proposal_id' => ['type' => 'integer']], 'required' => ['proposal_id']],
            ],
            [
                'name' => 'ask',
                'description' => 'Müşteriye TEK soru sor ve turu bitir. Bakiyeyi/kaydın türünü değiştiren bir şey belli değilse kullan. Soru kısa, müşterinin kelimeleriyle; '
                    . 'seçenek varsa 2–3 tane (sistem numaralar). Aynı soru ikinci kez sorulamaz — müşterinin verdiği cevabı yorumla.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'question' => ['type' => 'string'],
                        'options' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Kısa seçenekler (isteğe bağlı; çoğu soruda 2–3, yer/şantiye listesi gibi durumlarda hepsi — en çok 12)'],
                    ],
                    'required' => ['question'],
                ],
            ],
            [
                'name' => 'close_topic',
                'description' => 'Müşteri konuyu kapattı: açık kart YOKKEN "tamam", "ok", "anladım", "peki", "sağol", "👍" gibi yazdı — bilgiyi aldı, '
                    . 'iş istemiyor. Kısa, doğal bir cevapla turu bitirir; müşterinin artık beklemediği soruları kapatır (sistem ertesi gün yeniden sormaz). '
                    . 'Açık kart varken "tamam" onaydır → confirm. Yarım kalan kaydın sorusunu (hangi proje? kime? seçenekli soru, tutarı belli kayıt) '
                    . 'kapatma: o zaman soruyu kısaca yeniden sor (ask).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'reply' => ['type' => 'string', 'description' => 'Kısa doğal cevap: "👍", "Tamamdır 👍", "Rica ederim." — rakam tekrarlama, "kayıt yapmadım" deme'],
                        'question_ids' => ['type' => 'array', 'items' => ['type' => 'string'],
                            'description' => 'CEVAP BEKLEYEN SORULARIN\'dan müşterinin artık beklemediği bilgi soruları ([soru …]); yoksa boş'],
                    ],
                    'required' => ['reply'],
                ],
            ],
            [
                'name' => 'send_statement',
                'description' => 'Bir kişinin hesap dökümünü (ekstre) PDF olarak müşteriye gönder ve turu bitir: "Ahmet ekstre", "Yakup taş extra getir", "hesap dökümü". '
                    . 'Yalnız bakiye sorulduysa (PDF istenmediyse) party_overview ile cevap ver.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'party_id' => ['type' => 'integer'],
                    'date_from' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD (dönem söylendiyse)'],
                    'date_to' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD'],
                ], 'required' => ['party_id']],
            ],
            [
                'name' => 'hand_over',
                'description' => 'SON ÇARE: bu mesajı eski asistana devret ve turu bitir. Artık her işi kendin yapabiliyorsun; bunu yalnız `propose` bir işi iki denemede de '
                    . 'kabul etmediyse ve bulgudan nasıl düzelteceğin çıkmıyorsa kullan. Normal işlerde (para, ürün, kasa, stok, maaş, hatırlatma, anlaşma, çek, iade, ekstre) devretme.',
                'input_schema' => ['type' => 'object', 'properties' => ['reason' => ['type' => 'string', 'description' => 'Kısaca hangi iş (ör. "maaş ödemesi", "hatırlatma")']], 'required' => ['reason']],
            ],
            [
                'name' => 'remember',
                'description' => 'İşletme hakkında kalıcı, KESİN bir bilgiyi hafızaya yaz (müşteriye sormadan; sabah dökümünde görünür): takma ad ("Asansörcü = Yıldız '
                    . 'Asansör"), kim kimdir, hangi usta hangi şantiyede. Para/bakiye kararı, tek seferlik bilgi ve tahmin YAZILMAZ. Alışkanlık notu soruyu '
                    . 'atlatmaz: bakiyeyi değiştiren şey her seferinde sorulur.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'kind' => ['type' => 'string', 'enum' => array_keys(AssistantMemory::KINDS)],
                        'subject' => ['type' => 'string', 'description' => 'Kısa konu (ör. "Asansörcü")'],
                        'fact' => ['type' => 'string', 'description' => 'Tek cümle bilgi'],
                        'party_id' => ['type' => ['integer', 'null']],
                    ],
                    'required' => ['kind', 'subject', 'fact'],
                ],
            ],
            [
                'name' => 'reminder_done',
                'description' => 'Hatırlatma / yapılacak işi kapat (kart yok, hemen uygulanır; müşteriye giden metni sistem yazar). '
                    . 'done = iş bitti / ödendi / hallettim / aldım — HATIRLATMALAR listesindeki işe uyuyorsa; tekrar edende yalnız bu seferki kapanır. '
                    . 'delete = müşteri istemiyor: az önce kurulana "geri al", "sil", "gerek yok", 7 günlük "silelim mi" sorusuna "sil". '
                    . 'Para işi de söylendiyse ("QNB kredisini ödedim 25 bin") kaydı ayrıca propose et.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'reminder_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'ŞU ANKİ DURUM → HATIRLATMALAR listesindeki id\'ler'],
                        'action' => ['type' => 'string', 'enum' => ['done', 'delete']],
                        'answered_questions' => ['type' => 'array', 'items' => ['type' => 'string'],
                            'description' => 'Müşterinin bu mesajı CEVAP BEKLEYEN SORULARIN\'dan birinin cevabıysa o sorunun id\'si ([soru …]); değilse boş bırak.'],
                    ],
                    'required' => ['reminder_ids', 'action'],
                ],
            ],
        ];
    }

    public function run(string $name, array $input): array
    {
        $out = $this->dispatch($name, $input);
        $this->noteNumbers($out);

        return $out;
    }

    private function dispatch(string $name, array $input): array
    {
        if (ReadTools::has($name)) {
            return ReadTools::run($name, in_array($name, ['report', 'find_party'], true) ? ['_phone' => $this->phone] + $input : $input);
        }

        return match ($name) {
            'propose' => $this->propose($input),
            'confirm' => $this->confirm($input),
            'cancel' => $this->cancel($input),
            'ask' => $this->ask($input),
            'remember' => $this->remember($input),
            'reminder_done' => $this->reminderDone($input),
            'hand_over' => $this->handOver($input),
            'send_statement' => $this->sendStatement($input),
            'close_topic' => $this->closeTopic($input),
            default => ['hata' => 'Böyle bir araç yok: ' . $name],
        };
    }

    /** Bu turda kabul edilmiş, müşteriye gidecek yeni kart var ve ajanın ayrıca kontrol etmesi gerekmiyor (maaş kartı değil). */
    public function cardReady(): bool
    {
        $card = (string) ($this->outcome['card'] ?? '');

        return $card !== '' && ($this->outcome['proposal_id'] ?? null) !== null && empty($this->outcome['silent']) && ! str_contains($card, '👷');
    }

    /** Tur bitti mi (müşteriye gidecek kesin bir şey oluştu): soru soruldu, onay verildi ya da müşteri konuyu kapattı. */
    public function finished(): bool
    {
        return $this->outcome['closed'] !== null || $this->outcome['question'] !== null || $this->outcome['confirmed'] !== null || $this->outcome['handover'] !== null || $this->outcome['media'] !== null;
    }

    private function propose(array $in): array
    {
        $remindersOnly = self::newRemindersOnly((array) ($in['ops'] ?? []));
        // Yeni hatırlatma açık kartı kapatmaz: sorusuz yazılır, açık kart açık kalır (sıraya alınıp hemen kaydedilir).
        $openCard = $remindersOnly ? 'separate' : (in_array($in['open_card'] ?? null, ['replace', 'separate'], true) ? $in['open_card'] : null);
        $r = AgentProposal::propose($this->phone, (array) ($in['ops'] ?? []), $this->rawMessage, store: ! $this->shadow, openCard: $openCard);
        if (! $r['ok']) {
            $this->outcome['card'] = null;
            $this->outcome['proposal_id'] = null;

            return isset($r['noop']) ? ['yazılacak_bir_şey_yok' => $r['noop']] : ['bulgular' => $r['issues'], 'not' => 'Öneri kabul edilmedi, kart yok. Bulguyu çöz: kayıtta/konuşmada cevabı varsa düzeltip yeniden öner, yoksa ask ile sor.'];
        }
        $this->markAnswered($in); // soru cevabından doğan öneri: soru kapandı (kart iptal edilse de o soru cevaplanmıştır)
        if (! empty($r['already_shown'])) {
            // Aynı kart müşteriye zaten gösterilmişti (süresi dolmuştu); yeniden gönderilmez, onay bu turda alınabilir.
            $this->outcome['card'] = null;
            $this->outcome['proposal_id'] = null;

            return ['kabul' => true, 'proposal_id' => $r['proposal_id'], 'zaten_gösterildi' => true,
                'not' => 'Bu kart müşteriye zaten gösterilmişti. Müşteri bu mesajında onay verdiyse şimdi confirm çağır; vermediyse ne dediğini yorumla.'];
        }
        if (! $this->shadow && $remindersOnly) {
            // Yeni hatırlatma sorusuz kurulur (kullanıcı kararı 03.12: "evet" beklenmesin, yanlışsa geri al). Değiştirme kartla kalır.
            $c = AgentProposal::commitChosen($this->phone, (int) $r['proposal_id']);
            if ($c['ok']) {
                $this->outcome['card'] = null;
                $this->outcome['proposal_id'] = null;
                $this->outcome['confirmed'] = $c['text'];

                return ['kaydedildi' => true, 'müşteriye_giden' => $c['text'],
                    'not' => 'Hatırlatma sorusuz kuruldu; sistem bu metni gönderdi. Ekleyecek önemli bir şey yoksa bir şey yazma.'];
            }
        }
        if (! $this->shadow && Ops\ChoiceCommit::applies($this->phone, $this->rawMessage, (array) ($in['ops'] ?? []), $r)) {
            // Müşteri numaralı soruda tutarı ve kişiyi görüp seçeneği seçti: seçim onaydır, kart gösterilmeden yazılır.
            $c = AgentProposal::commitChosen($this->phone, (int) $r['proposal_id']);
            if ($c['ok']) {
                $this->resolveQuestions((int) $r['proposal_id']); // numaralı seçim sorunun cevabıdır
                $this->outcome['card'] = null;
                $this->outcome['proposal_id'] = null;
                // Atlanan eski soru burada da yeniden sorulur (12.12 deneme: "bitti → hangisi?" atlanıp numaralı seçimle kayıt yazıldı, soru unutuldu).
                $this->outcome['confirmed'] = $c['text'] . $this->pendingQuestionLine();

                return ['kaydedildi' => true, 'müşteriye_giden' => $c['text'],
                    'not' => 'Müşteri numaralı seçenekle onay verdi; sistem kaydetti ve bu metni gönderdi. Ekleyecek önemli bir şey yoksa bir şey yazma.'];
            }
        }
        if (! empty($r['queued'])) {
            // Kart sırası (03.12): yeni kayıt sırada; müşteriye önce bekleyen kart yeniden gösterilir (onay ona bağlanır).
            $this->outcome['card'] = "📥 Bunu da aldım, sırada. Önce bekleyen kaydı bitirelim:\n\n" . $r['open_card'];
            $this->outcome['proposal_id'] = (int) $r['open_id'];
            $this->outcome['silent'] = true; // müşteriye yalnız kodun metni (ajanın "sıraya aldım" cümlesi aynı şeyi tekrarlıyordu)

            return ['sıraya_alındı' => true, 'sıradaki_kart' => $r['card'], 'etki' => $r['effects'],
                'not' => 'Yeni kayıt sırada; müşteriye bekleyen kart yeniden gösteriliyor. O kart evet/iptal ile çözülünce sistem sıradakini kendisi gösterir. Sen bir şey yazma.'];
        }
        $this->outcome['card'] = $r['card'];
        $this->outcome['proposal_id'] = $r['proposal_id'] ?? null;

        return ['kabul' => true, 'proposal_id' => $r['proposal_id'] ?? null, 'kart (sistem müşteriye gönderecek)' => $r['card'], 'etki' => $r['effects'],
            'uyarılar' => $r['warnings'], 'not' => 'Kart bu turun sonunda gider. Etki müşterinin anlattığıyla tutuyorsa turu bitir (kartı tekrar yazma); tutmuyorsa düzeltip yeniden öner.'];
    }

    /** Önerinin tamamı YENİ hatırlatma mı (değiştirme ya da başka işlemle karışık değil). */
    private static function newRemindersOnly(array $ops): bool
    {
        foreach ($ops as $op) {
            $entry = (array) ($op['entry'] ?? []);
            if (($op['type'] ?? null) !== 'record' || ($entry['kind'] ?? null) !== \App\Services\Whatsapp\ExpenseExtractor::KIND_REMINDER
                || ! empty($entry['updates_reminder_id'])) {
                return false;
            }
        }

        return $ops !== [];
    }

    private function confirm(array $in): array
    {
        if ($this->shadow) {
            return ['gölge' => 'Onay gölge modunda uygulanmaz (yapılmış sayıldı).'];
        }
        if ($this->outcome['proposal_id'] !== null) {
            return ['hata' => 'Bu turda yeni önerilen kart henüz müşteriye gösterilmedi — onay sonraki mesajda alınır.'];
        }
        $r = AgentProposal::confirm($this->phone, (int) ($in['proposal_id'] ?? 0), $this->rawMessage);
        if (! $r['ok']) {
            return ['kaydedilmedi' => $r['reason']];
        }
        $this->resolveQuestions((int) ($in['proposal_id'] ?? 0));
        $next = $this->promoteNext();
        $this->outcome['confirmed'] = $r['text'] . ($next !== '' ? $next : $this->pendingQuestionLine());

        return ['kaydedildi' => true, 'müşteriye_giden' => $this->outcome['confirmed'], 'not' => 'Sistem bu metni gönderdi. Ekleyecek önemli bir şey yoksa bir şey yazma.'];
    }

    /**
     * Açık kart çözüldü: sıradaki kayıt güncel veriyle yeniden denenip kart olarak bu cevaba eklenir (03.12). Bulgu çıkarsa o kayıt
     * kapanır; müşteriye kısa not gider, ajan ayrıntıyı sorar.
     */
    private function promoteNext(): string
    {
        if ($this->shadow || ($next = AgentProposal::promote($this->phone)) === null) {
            return '';
        }
        if (isset($next['card'])) {
            $this->outcome['next_proposal_id'] = $next['proposal_id'];

            return "\n\n📋 *Sıradaki kayıt*\n" . $next['card'];
        }
        $this->outcome['notes'][] = 'sıradaki kayıt yeniden denenemedi: ' . implode(' ', $next['issues']);

        return "\n\n⚠️ Sırada bekleyen kayıt artık olduğu gibi yazılamıyor (kayıtlar değişmiş): " . mb_strimwidth(preg_replace('/\s+/u', ' ', $next['text']), 0, 160, '…')
            . "\nYazmamı istiyorsan bir daha yaz.";
    }

    private function cancel(array $in): array
    {
        if ($this->shadow) {
            return ['gölge' => 'Vazgeçme gölge modunda uygulanmaz.'];
        }
        $r = AgentProposal::cancel($this->phone, (int) ($in['proposal_id'] ?? 0), $this->rawMessage);
        if (isset($r['question'])) {
            $this->outcome['question'] = '❓ ' . $r['question'];

            return ['soruldu' => true, 'not' => 'Soru müşteriye gidiyor; tur bitti.'];
        }
        if (! $r['ok']) {
            // Açık kart yok ama bekleyen soruya "boşver / iptal" dendi: soru kapanır (bir daha sorulmaz).
            if (Ops\PendingQuestions::open($this->phone) !== [] && \App\Services\Whatsapp\ChatAssistant::hasCancel($this->rawMessage)) {
                Ops\PendingQuestions::clear($this->phone);
                $this->outcome['cancelled'] = true;

                return ['kapatıldı' => true, 'not' => 'Bekleyen soru kapandı. Müşteriye kısa bir "tamam, yazmadım" de.'];
            }

            return ['kapatılmadı' => $r['reason']];
        }
        $this->resolveQuestions((int) ($in['proposal_id'] ?? 0));
        $this->outcome['cancelled'] = true;
        if (($next = $this->promoteNext()) !== '') {
            // Sıradaki kart: kodun yazdığı metin — ajanın "tamam, yazmadım" cümlesinin altına gider.
            $this->outcome['card'] = ltrim($next);
            $this->outcome['proposal_id'] = $this->outcome['next_proposal_id'] ?? null;
            unset($this->outcome['next_proposal_id']);
        }

        return ['kapatıldı' => true, 'not' => 'Müşteriye kısa bir "tamam, yazmadım" de.'];
    }

    private function ask(array $in): array
    {
        $question = trim((string) ($in['question'] ?? ''));
        if ($question === '') {
            return ['hata' => 'Soru boş.'];
        }
        $options = array_slice(array_values(array_filter(array_map(fn ($o) => is_string($o) ? trim($o) : '', (array) ($in['options'] ?? [])), 'strlen')), 0, 12);
        // Silme kartı açıkken "1" onay sayılmaz; numaralı seçenek müşteriye boşuna bir tur daha sordurur (11.11 denemesi).
        if ($options !== [] && (int) (AgentProposal::open($this->phone)?->extracted['deletes'] ?? 0) > 0) {
            return ['hata' => 'Silme kartı açıkken numaralı seçenek verme: "1" onay sayılmaz. Seçeneksiz sor, cevabı kelimeyle iste: "Kaydı silmemi istiyorsan *evet*, silmekten vazgeçtiysen *vazgeç* yaz."'];
        }
        // Tekrar-soru kilidi (Kaya 08.11: aynı soru 5 kez): aynı soru bu numaraya son 6 saatte sorulduysa reddedilir.
        $key = Tenancy::key('agent-asked:' . sha1($this->phone));
        $asked = (array) Cache::get($key, []);
        $sig = sha1(Tools\FindParty::fold($question . ' ' . implode(' ', $options)));
        if (in_array($sig, $asked, true)) {
            return ['hata' => 'Bu soruyu az önce sordun. Müşterinin verdiği cevabı (son konuşmaya bak) yorumla: anlamı çıkıyorsa ona göre öner; çıkmıyorsa '
                . 'soruyu BAŞKA kelimelerle, somut bir örnekle sor ya da en olası yorumu kartta gösterip onayına sun.'];
        }
        if (! $this->shadow) {
            Cache::put($key, array_slice([...$asked, $sig], -20), now()->addHours(6));
        }
        $text = '❓ ' . $question;
        foreach ($options as $i => $option) {
            $text .= "\n*" . ($i + 1) . '* ' . $option;
        }
        $this->outcome['question'] = $text;
        if (! $this->shadow) {
            Ops\PendingQuestions::add($this->phone, $text, $this->rawMessage); // cevaplanmadan başka işe geçilirse unutulmasın (03.12)
        }

        return ['soruldu' => true, 'not' => 'Soru müşteriye gidiyor; tur bitti.'];
    }

    /** Onaylanan / iptal edilen önerinin tutarları — o tutarlı bekleyen soru çözülmüş sayılır. */
    private function resolveQuestions(int $proposalId): void
    {
        $x = (array) (\App\Models\WhatsappPendingExpense::find($proposalId)?->extracted ?? []);
        Ops\PendingQuestions::resolveByAmounts($this->phone, [...(array) ($x['numbers'] ?? []), ...(array) ($x['meta']['amounts'] ?? [])]);
        // Tutarı olmayan soru (belgeden doğan) kişi adıyla kapanır: kayıttaki kişi soruda geçiyorsa o iş çözüldü.
        $ids = array_filter(array_map('intval', (array) ($x['party_ids'] ?? [])));
        if ($ids !== []) {
            Ops\PendingQuestions::resolveByNames($this->phone, \App\Models\Party::whereIn('id', $ids)->pluck('name')->all());
        }
    }

    /** Kayıt bitti, sırada kart yok: cevaplanmamış soru varsa kod yeniden sorar (ajanın hatırlamasına kalmaz). */
    /**
     * "Tamam / ok / anladım" (21.12 Emre: tahsilat listesine "Tamam" → "Tamam 👍 Yeni bir kayıt yapmadım. … borcu 181.046 ₺" robot gibi,
     * "Ne kadar tahsil ettin?" sorusu açık kaldı, ertesi kaydın altında yeniden sorulacaktı). Açık kart varken çalışmaz (o zaman onay);
     * yarım kaydın sorusu (seçenekli ya da müşterinin tutar verdiği) kapanmaz — ajan yeniden sorar.
     */
    private function closeTopic(array $in): array
    {
        if (AgentProposal::open($this->phone) !== null) {
            return ['hata' => 'Açık kart var: "tamam" bu kartın onayıdır → confirm çağır (ya da müşteri vazgeçtiyse cancel).'];
        }
        $reply = trim((string) ($in['reply'] ?? ''));
        if ($reply === '' || mb_strlen($reply) > 80 || array_filter(Ops\Numbers::in($reply), fn ($n) => $n >= 100) !== []) {
            $reply = '👍';
        }
        $open = collect(Ops\PendingQuestions::open($this->phone))->keyBy('id');
        $closed = $kept = [];
        foreach ((array) ($in['question_ids'] ?? []) as $id) {
            $q = $open->get((string) $id);
            if ($q === null) {
                continue;
            }
            Ops\PendingQuestions::isHalfRecord($q) ? $kept[] = $q['id'] : $closed[] = $q['id'];
        }
        if ($kept !== []) {
            return ['hata' => 'Bu soru yarım kalan bir kaydın sorusu (' . implode(', ', $kept) . '); "tamam" ile kapatılmaz, kayıt kaybolur. '
                . 'Soruyu kısaca yeniden sor (ask) ya da müşteri vazgeçtiyse kapatma, cevabı bekle.'];
        }
        if (! $this->shadow) {
            Ops\PendingQuestions::markAnswered($this->phone, $closed);
        }
        $this->outcome['closed'] = $reply;

        return ['kapatıldı' => $closed, 'müşteriye_giden' => $reply];
    }

    private function pendingQuestionLine(): string
    {
        $q = Ops\PendingQuestions::oldest($this->phone);
        if (! $q || $this->shadow) {
            return '';
        }
        Ops\PendingQuestions::markReasked($this->phone, $q['id']); // en çok bir kez (04.12 Ferhat: aynı soru 3 kez gitti)

        return "\n\n⏳ Bir de cevap bekleyen sorum var:\n" . $q['question'];
    }

    /** Ekstre PDF'i: eski yolla aynı imzalı, 10 dakikalık bağlantı; metni ve bakiyeyi kod yazar. */
    private function sendStatement(array $in): array
    {
        $party = Party::find((int) ($in['party_id'] ?? 0));
        if (! $party) {
            return ['hata' => 'Bu id ile kişi yok — find_party ile bul.'];
        }
        $date = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
        $filters = array_filter(['date_from' => $date($in['date_from'] ?? null), 'date_to' => $date($in['date_to'] ?? null)]);
        $balance = (float) \App\Support\PartyStatement::build($party, $filters)['balance'];
        $lines = ['📄 ' . $party->name . ' — Hesap Dökümü'];
        if ($filters !== []) {
            $lines[] = 'Dönem: ' . ($filters['date_from'] ?? '…') . ' – ' . ($filters['date_to'] ?? '…');
        }
        $lines[] = \App\Support\PartyBalances::line((string) $party->name, $balance);
        if ($this->shadow) {
            return ['gölge' => 'Ekstre gölge modunda gönderilmez.'];
        }
        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('whatsapp.statement.pdf', now()->addMinutes(10), [
            'party' => $party->id,
            'file' => 'Ekstre-' . (\Illuminate\Support\Str::slug($party->name) ?: $party->id) . '.pdf',
            'detailed' => 1,
        ] + $filters + array_filter(['firm' => Tenancy::current()?->id]));
        $this->outcome['media'] = [implode("\n", $lines), $url];

        return ['gönderildi' => true, 'not' => 'PDF müşteriye gidiyor; tur bitti.'];
    }

    private function handOver(array $in): array
    {
        $this->outcome['handover'] = mb_substr(trim((string) ($in['reason'] ?? '')), 0, 120) ?: 'belirtilmedi';

        return ['devredildi' => true];
    }

    /** Hatırlatma / iş kapat: bitti ya da sil. Yalnız bu numaranın kayıtları; silme müşterinin kendi mesajında vazgeçme sözü ister. */
    private function reminderDone(array $in): array
    {
        $action = $in['action'] ?? null;
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($in['reminder_ids'] ?? [])))));
        if (! in_array($action, ['done', 'delete'], true) || $ids === []) {
            return ['hata' => 'reminder_ids ve action (done / delete) gerekli.'];
        }
        $rows = \App\Models\Reminder::whereIn('id', $ids)->where('phone', \App\Support\Phone::normalize($this->phone))
            ->where('status', '!=', 'cancelled')->get();
        if ($rows->count() !== count($ids)) {
            return ['hata' => 'Bu numarada bu id ile açık hatırlatma yok: ' . implode(', ', array_diff($ids, $rows->pluck('id')->all()))
                . ' — ŞU ANKİ DURUM → HATIRLATMALAR listesine bak.'];
        }
        if ($action === 'delete' && ! self::saysRemove($this->rawMessage)) {
            return ['hata' => 'Müşterinin mesajında silme/vazgeçme sözü yok ("geri al", "sil", "gerek yok"…) — silinmedi. Bittiyse action=done.'];
        }
        if ($this->shadow) {
            return ['gölge' => 'Gölge modunda uygulanmaz (yapılmış sayıldı).'];
        }
        foreach ($rows as $r) {
            $action === 'done' ? $r->markDone() : $r->cancelByUser();
        }
        $this->markAnswered($in);
        $this->outcome['confirmed'] = $action === 'done'
            ? '👍 Bitti olarak işaretledim: ' . $rows->map(fn (\App\Models\Reminder $r) => $r->fresh()->doneLabel())->implode(', ')
            : '🗑️ Sildim: ' . $rows->pluck('text')->implode(', ');

        return ['yapıldı' => true, 'müşteriye_giden' => $this->outcome['confirmed'], 'not' => 'Sistem bu metni gönderdi. Ekleyecek önemli bir şey yoksa bir şey yazma.'];
    }

    private static function saysRemove(string $text): bool
    {
        $lower = mb_strtolower(strtr($text, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');

        return \App\Services\Whatsapp\ChatAssistant::hasCancel($text)
            || (bool) preg_match('/geri\s*al|(^|[^\p{L}])sil|kald[ıi]r|gerek\s*(yok|kalmad)|istemiyorum|unut/u', $lower);
    }

    private function remember(array $in): array
    {
        $fact = mb_substr(trim((string) ($in['fact'] ?? '')), 0, 300);
        $subject = mb_substr(trim((string) ($in['subject'] ?? '')), 0, 100);
        if ($fact === '' || $subject === '' || ! isset(AssistantMemory::KINDS[$in['kind'] ?? ''])) {
            return ['hata' => 'kind, subject ve fact gerekli.'];
        }
        $partyId = ! empty($in['party_id']) && Party::whereKey((int) $in['party_id'])->exists() ? (int) $in['party_id'] : null;
        if ($this->shadow) {
            return ['gölge' => 'Hafıza gölge modunda yazılmaz.'];
        }
        $this->outcome['remembered'] = true; // "not ettim / kaydettim" cümlesi burada doğru
        if (AssistantMemory::where('status', 'active')->where('fact', $fact)->exists()) {
            return ['zaten_var' => true];
        }
        AssistantMemory::create(['kind' => $in['kind'], 'subject' => $subject, 'fact' => $fact, 'party_id' => $partyId, 'status' => 'active', 'source' => 'ajan']);
        $this->outcome['notes'][] = 'hafıza: ' . $fact;

        return ['yazıldı' => true];
    }
}
