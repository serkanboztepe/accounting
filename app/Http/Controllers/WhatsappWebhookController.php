<?php

namespace App\Http\Controllers;

use App\Models\Contract;
use App\Models\ContractPayment;
use App\Models\Expense;
use App\Models\HubAnnouncement;
use App\Models\ExpenseCategory;
use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\Project;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Reminder;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockMovement;
use App\Models\WhatsappMessage;
use App\Models\WhatsappPendingExpense;
use App\Services\Agent\AgentGate;
use App\Services\Agent\AgentShadow;
use App\Services\Agent\AgentTurn;
use App\Services\Whatsapp\AdvanceOffset;
use App\Services\Whatsapp\AgreementDeliveryDraft;
use App\Services\Whatsapp\AgreementDraft;
use App\Services\Whatsapp\AgreementQuery;
use App\Services\Whatsapp\PartyInfoDraft;
use App\Services\Whatsapp\BundleDraft;
use App\Services\Whatsapp\ChatAssistant;
use App\Services\Whatsapp\CheckSplit;
use App\Services\Whatsapp\DraftFollowUp;
use App\Services\Whatsapp\DraftGaps;
use App\Services\Whatsapp\ExpenseContext;
use App\Services\Whatsapp\ExpenseExtractor;
use App\Services\Whatsapp\TradeDraft;
use App\Services\Whatsapp\IssuedChecks;
use App\Services\Whatsapp\Understanding;
use App\Services\Whatsapp\OnBehalfChoice;
use App\Services\Whatsapp\StockChoice;
use App\Services\Whatsapp\WorkChoice;
use App\Services\Whatsapp\HubRouter;
use App\Services\Whatsapp\PartyNameCheck;
use App\Services\Whatsapp\DeferTurn;
use App\Services\Whatsapp\DraftWarnings;
use App\Services\Whatsapp\EmployeeDraft;
use App\Services\Whatsapp\MemoryDraft;
use App\Services\Whatsapp\NaturalVoice;
use App\Services\Whatsapp\RecurringDraft;
use App\Services\Whatsapp\ReturnDraft;
use App\Services\Whatsapp\WhatsappSender;
use App\Services\Whatsapp\PaymentAgreementChoice;
use App\Services\Whatsapp\ProjectChoice;
use App\Services\Whatsapp\TurnTrace;
use App\Support\Agenda;
use App\Support\Announcements;
use App\Support\DailyNudge;
use App\Support\CheckReminders;
use App\Support\ContractStatus;
use App\Support\ConversationContext;
use App\Support\ExpenseSummary;
use App\Support\Money;
use App\Support\PartyBalances;
use App\Support\Reminders;
use App\Support\Phone;
use App\Tenancy\Tenancy;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Twilio WhatsApp Sandbox webhook'u.
 *
 * Akış: müteahhit fotoğraf/metin atar → AI çıkarır → teyit metni döner →
 * müteahhit "evet" der → kayıt yazılır. Tür (kind) AI'dan gelir:
 *   expense → Expense; payment/sale/collection → cari hareketi (party_ledger_entries);
 *   balance_query → sadece cevap, kayıt yok.
 * Ödeme (payment) maliyet DEĞİLDİR — borcu düşürür. Carinin açık borcu yoksa
 * "iş/mal mı aldın, avans mı?" sorulur (çift sayımı önler). Cevap TwiML olarak döner
 * (aynı sohbette görünür, REST gönderime gerek yok).
 */
class WhatsappWebhookController extends Controller
{
    /** Geri alma taslağı (sohbet asistanı "son kaydı sil"). */
    private const KIND_UNDO = 'undo';

    /** Bu tutardan itibaren özette tutar yazıyla da gösterilir. */
    private const WORDS_FROM = 1_000_000;

    /** Cari hareketi türleri — kişi eşleşmesi "aynı kişi mi?" kontrolünden geçer. */
    private const PAID_WORDS = ['ödedim', 'odedim', 'ödendi', 'odendi', 'ödedim evet', 'nakit', 'kartla', 'kart', 'peşin', 'pesin', 'nakit ödedim', 'kartla ödedim'];

    private const UNPAID_WORDS = ['ödemedim', 'odemedim', 'ödenmedi', 'odenmedi', 'veresiye', 'veresiye aldım', 'borç', 'borca', 'sonra ödeyeceğim', 'ödemedim veresiye'];

    private const PARTY_KINDS = [ExpenseExtractor::KIND_PAYMENT, ExpenseExtractor::KIND_SALE, ExpenseExtractor::KIND_COLLECTION,
        ExpenseExtractor::KIND_DEBT_NOTE, ExpenseExtractor::KIND_PURCHASE];

    public function __invoke(Request $request, ExpenseExtractor $extractor)
    {
        $phone = (string) $request->input('From', '');
        $body = trim((string) $request->input('Body', ''));
        $numMedia = (int) $request->input('NumMedia', 0);

        // Hub (APP_ROLE=hub) veya tek panel: önce telefonun firmasını bul. Tek panelde router
        // firmayı açıp buraya geri çağırır (via_hub) — o zaman aşağıdaki firma akışı çalışır.
        if ((config('app.role') === 'hub' || Tenancy::enabled()) && ! $request->attributes->get('via_hub')) {
            return app(HubRouter::class)->forward($request);
        }

        // 0) Sadece kayıtlı telefonlar — yabancı numara AI'ya da veriye de ulaşmasın.
        if (! $this->isAllowedPhone($request, $phone)) {
            return HubRouter::unknownPhoneResponse($phone);
        }

        // İşlem geçmişi: bu mesajla yapılan her iş "WhatsApp · ad (numara)" kanalıyla yazılır.
        \App\Models\ActivityLog::via('whatsapp', self::activityActor($phone));

        // Peş peşe gelen mesajlar ("kira 20 bin" + hemen "ödeme yapıldı") aynı anda işlenince ikincisi
        // taslağı göremiyor, ayrı ayrı cevaplanıyordu → aynı telefonun mesajları sıraya girer.
        // Kilit süresi en uzun işlemden (AI 60 sn) uzun olmalı; yoksa süre dolunca ikinci mesaj araya girer (review C).
        // Arka plana bırakılan tur (DeferTurn) süresiz çalışır (5 AI turu × 60 sn + kontroller) — kilit onu kapsasın (review 4).
        $lock = Cache::lock(Tenancy::key('wa-msg:' . Phone::normalize($phone)), 360);
        // Fotoğraf okunurken gelen fotoğraf kilidi beklemez, hemen sıraya: sözleşme sayfası bekleyen ilk istek onu görsün (22.10 —
        // 12 sn kilit beklemesi yüzünden 2. sayfa sıraya geç giriyordu). Yazı mesajları eskisi gibi bekler.
        $photoBusy = $numMedia > 0 && ! $request->attributes->get('queued') && Cache::has($this->photoBusyKey($phone));
        try {
            $lock->block($photoBusy ? 0 : self::$lockWait);
        } catch (LockTimeoutException) {
            // Kilitsiz devam ETME: iki mesaj aynı taslağa aynı anda yazıp çift/yarım kayıt üretebilir (review C).
            // Twilio 15 sn bekliyor; daha uzun bekleyemeyiz → kişiye tekrar göndermesini söyle (son 7 günde en uzun 12 sn).
            // Aynı mesajın tekrarı (Twilio, ilk istek hâlâ işlenirken — firma 7 22.10 11:16: tek sözleşme fotoğrafı, okuma uzun sürdü,
            // tekrar "yeni fotoğraf" sanılıp sıraya alındı: "Fotoğrafı aldım…" + "Sırada 1 fotoğraf var" boşuna gitti) → sessizce atla.
            $retrySid = (string) $request->input('MessageSid', '');
            if ($retrySid !== '' && ! $request->attributes->get('queued') && Cache::has(Tenancy::key('wa-sid:' . $retrySid))) {
                Log::info('WhatsApp aynı mesaj işlenirken tekrar geldi — atlandı', ['sid' => $retrySid]);

                return response('<?xml version="1.0" encoding="UTF-8"?><Response></Response>', 200, ['Content-Type' => 'text/xml']);
            }
            Log::warning('WhatsApp kilit alınamadı — mesaj işlenmedi', ['phone' => Phone::normalize($phone)]);

            // Fotoğraf sıraya alınır (firma 7, 21.10: 3 çek sayfası birden atıldı → ikisine "tekrar gönder" dendi): önceki iş bitince
            // aynı istek arka planda işlenir, cevap ayrı mesaj gider. Yazı mesajı eskisi gibi (tekrar gönder) — sırası önemli olabilir.
            if ($numMedia > 0 && ! $request->attributes->get('queued')) {
                // "Bunu da aldım" yalnız sıraya giren İLK belgeye (03.12 Yıldız: 5 PDF birden → 4 kez aynı mesaj gitti).
                $first = collect($this->photoQueue($phone))->every(fn ($i) => ! empty($i['_text']));
                $this->enqueuePhoto($request, $phone);
                $this->scheduleDrain($phone);
                if (! $first || Cache::has(Tenancy::key('wa-photo-ack:' . Phone::normalize($phone)))) {
                    return response('<?xml version="1.0" encoding="UTF-8"?><Response></Response>', 200, ['Content-Type' => 'text/xml']);
                }
                // Birlikte gönderilen sözleşme sayfası öncekiyle birleşebilir — "sırayla" demek yanıltıyordu (22.10 Kamuran).
                $busy = '📷 Bunu da aldım, bakıyorum.';
                $this->logMessage($phone, 'out', $busy, false); // gelen mesaj sırası gelince kaydedilir

                return $this->twiml($busy);
            }
            if (! $request->attributes->get('queued')) {
                // Yazı da sıraya (03.12 Yıldız: fotoğrafın hemen ardından yazılan açıklamaya "tekrar gönderir misin?" deniyordu — iki kez).
                // Sırası korunur (önceki belgeden sonra işlenir); açık kart beklemez — çoğu zaman o kartın cevabıdır. Cevap sırası gelince gider.
                $this->enqueuePhoto($request, $phone, text: true);
                $this->scheduleDrain($phone);

                return response('<?xml version="1.0" encoding="UTF-8"?><Response></Response>', 200, ['Content-Type' => 'text/xml']);
            }
            $this->logMessage($phone, 'in', $body, $numMedia > 0);
            $busy = '⏳ Bir önceki mesajını hâlâ işliyorum. Bu mesajı birkaç saniye sonra tekrar gönderir misin?';
            $this->logMessage($phone, 'out', $busy, false);

            return $this->twiml($busy);
        }

        // Aynı Twilio mesajı ikinci kez gelirse (ağ tekrarı) yeniden işlenmez — çift kayıt olmasın (review G).
        $sid = (string) $request->input('MessageSid', '');
        if ($sid !== '' && ! Cache::add(Tenancy::key('wa-sid:' . $sid), true, now()->addDay())) {
            $lock->release();
            Log::info('WhatsApp aynı mesaj tekrar geldi — atlandı', ['sid' => $sid]);

            return response('<?xml version="1.0" encoding="UTF-8"?><Response></Response>', 200, ['Content-Type' => 'text/xml']);
        }

        // Twilio ~15 sn bekler: AI turu isteğin başından en geç 10 sn içinde bitmezse ertelenir ("bakıyorum").
        // İsteğin geldiği an (testte istek oluşturulduğu an); yoksa şimdi.
        // Sıraya alınmış fotoğraf zaten arka planda: süre sınırı yok (ertelenen tur iç içe çalışmaz).
        ChatAssistant::$deadline = $request->attributes->get('queued') ? null
            : (float) ($request->server('REQUEST_TIME_FLOAT') ?: microtime(true)) + self::SYNC_SECONDS;
        $deferred = false;
        try {
            $firstContact = $this->firstContact = $this->isFirstContact($phone);
            // İkinci okuma aynı gelen mesajdır — konuşma kaydına tekrar yazılmaz.
            $incoming = $request->attributes->get('reread') ? null : $this->logMessage($phone, 'in', $body, $numMedia > 0);
            $this->inboundMessageId = $incoming?->id;
            // Teşhis kaydı (WHATSAPP_TRACE): tur kimliği = gelen mesaj; davranışı değiştirmez.
            TurnTrace::begin((string) ($incoming?->id ?? ($sid !== '' ? $sid : uniqid('tur', true))), $phone, ['body' => $body,
                'num_media' => $numMedia, 'media_type' => $request->input('MediaContentType0'), 'message_sid' => $sid,
                'queued' => (bool) $request->attributes->get('queued'), 'reread' => (bool) $request->attributes->get('reread'),
                'button_payload' => $request->input('ButtonPayload')]);

            $response = $this->respond($request, $extractor, $phone, $body, $numMedia);

            // İlk kez yazan: cevabın ardından ikinci mesaj olarak KISA karşılama (ne yazabileceğini bilmeden
            // deneme-yanılmayla vazgeçmesin — Arda vakası). Uzun liste yalnız "nasıl"da: 30 satırlık rehberi alan
            // iki kişi bir daha yazmadı (Akkuş Fırın, 13 Ekim). İlk mesaj anlaşılmadıysa ("Hesap takibi") genel AI
            // cevabı + karşılama üst üste gitmesin — yalnız karşılama.
            if ($firstContact && $this->inboundKind !== 'guide') {
                $replies = $this->inboundKind === 'help' ? [] : $this->replies;
                $this->replies = [...$replies, $this->welcomeText()];
                $response = $this->twimlMany($this->replies);
            }
            // Bekleyen duyuru: ilk mesajda iptal (hoş geldin yeter, ikisi birden asla); değilse iş bitince bir kez.
            if ($firstContact) {
                $this->cancelAnnouncement($phone);
            } elseif ($this->replies !== [] && ($announcement = TurnTrace::read('announcementToSend', fn () => $this->announcementToSend($phone)))) {
                $response = $this->twimlMany([...$this->replies, $announcement->body]);
                $announcement->update(['status' => 'sent', 'sent_at' => now()]);
            }

            if ($this->touchedPartyId) {
                // Hatırlatmaya cevap olarak tahsilat/ödeme onaylandıysa ("aldım" → evet) hatırlatma kapanır.
                if ($this->committedPartyId
                    && ($reminder = TurnTrace::read('Reminder::awaitingReply', fn () => Reminder::awaitingReply(Phone::normalize($phone), $this->committedPartyId)))) {
                    $reminder->acknowledge();
                }
                ConversationContext::remember($phone, $this->touchedPartyId);
            }

            $incoming?->update(['kind' => $this->inboundKind]);
            // Sırada fotoğraf varken açık kartın altına (21.10: kullanıcı diğer fotoğrafları bekledi, sıranın cevabını beklediğini anlamadı).
            // Ajan fotoğraf turunda değil: birlikte gelen sayfalar o turda okunur, "sırada" demek yanlış (21.12 Muhasebe 2 PDF).
            if ($this->replies !== [] && ! $this->agentPhotoTurn && ($waiting = collect($this->photoQueue($phone))->filter(fn ($i) => empty($i['_text']))->count()) > 0
                && WhatsappPendingExpense::where('phone', $phone)->where('status', 'awaiting_confirmation')->exists()) {
                $last = array_key_last($this->replies);
                $line = "\n📷 Sırada {$waiting} fotoğraf var — bunu bitirince geçeceğim.";
                $this->replies[$last] = is_array($this->replies[$last]) ? [$this->replies[$last][0] . $line, $this->replies[$last][1] ?? null]
                    : $this->replies[$last] . $line;
                $response = $this->twimlMany($this->replies);
            }
            foreach ($this->replies as $reply) {
                // [metin, PDF linki] → ek olduğu kayda geçsin (analiz "hareketler gösterilmedi" sanmasın).
                $this->logMessage($phone, 'out', is_array($reply) ? $reply[0] : $reply, is_array($reply));
            }

            // Ajan gölgesi (plan v5 §8): eski yol cevabını verdi; ajan aynı mesajı arkada işler — yazmaz, göndermez.
            // Gölge hatası müşterinin cevabını asla etkilemez.
            if (AgentGate::shadow() && ! $request->attributes->get('reread') && ! $request->attributes->get('queued')) {
                $this->runShadowAfterResponse($request, $phone, $body, $numMedia, $incoming?->id);
            }

            if ($this->agentWork !== null) {
                // Ajan turu istek kapandıktan sonra çalışır; kilit o bitene kadar tutulur — sıradaki mesaj araya girmesin.
                $this->runAgentAfterResponse($phone, $incoming, $lock->owner());
                $deferred = true;
            } elseif ($this->deferredTurn !== null) {
                // Kilit arka plandaki tur bitene kadar tutulur — sıradaki mesaj araya girmesin.
                $this->runAfterResponse($phone, $incoming, $lock->owner());
                $deferred = true;
            }
            // Sırada fotoğraf varsa (meşgulken gelmişti) açık kart kapanınca işlenir.
            if (! $request->attributes->get('queued') && $this->photoQueue($phone) !== []) {
                $this->scheduleDrain($phone);
            }
            // Twilio cevabı ~15 sn bekler; geç kalan cevap (fotoğraf okuma + kontroller) düşüyordu (21.10 10:54: soru kartı hiç gitmedi) →
            // süre aşıldıysa cevap WhatsApp API ile gönderilir, Twilio'ya boş cevap.
            if (! $deferred && ! $request->attributes->get('queued') && $this->replies !== []
                && microtime(true) - (float) ($request->server('REQUEST_TIME_FLOAT') ?: microtime(true)) > self::LATE_SECONDS) {
                foreach ($this->replies as $reply) {
                    $this->deliver($phone, $reply, log: false);
                }
                Log::info('WhatsApp cevabı geç kaldı — API ile gönderildi', ['phone' => Phone::normalize($phone)]);

                return response('<?xml version="1.0" encoding="UTF-8"?><Response></Response>', 200, ['Content-Type' => 'text/xml']);
            }

            return $response;
        } finally {
            TurnTrace::finish(['replies' => $this->replies, 'inbound_kind' => $this->inboundKind, 'deferred' => $deferred],
                background: (bool) $request->attributes->get('queued'));
            ChatAssistant::$deadline = null;
            if (! $this->agentPhotoTurn) {
                Cache::forget($this->photoBusyKey($phone));
            }
            if (! $deferred) {
                $lock->release();
            }
        }
    }

    /**
     * "08.11'de Gürbüz Toprak için 120.000 ₺ ödeme zaten yazılı — *1* aynı · *2* yeni". Numaralı (09.11 Kaya: Ümit "evet", "kaydet",
     * "742 -120 olacak" yazdı, yeni/aynı kelimesini bulamadı, soru 5 kez aynen tekrarlandı). Tekrarda kısalır; 3. kezde hesabın
     * şu anki hâli gösterilir (kullanıcı neyin yazılı olduğunu görüp karar versin). "evet" yine kaydetmez (29.10 çift ödeme koruması).
     */
    private static function duplicateQuestion(array $d, string $day, int $tries = 1): string
    {
        $what = ($d['kind'] ?? null) === ExpenseExtractor::KIND_COLLECTION ? 'tahsilat' : 'ödeme';
        $party = ! empty($d['party_id']) ? Party::find($d['party_id']) : null;
        $hit = DraftWarnings::moneyDuplicate($d);
        $options = '*1* Aynı ' . $what . ", tekrar yazma\n*2* Ayrı, yeni bir " . $what . ', yaz';
        if ($tries === 2) {
            return 'Bunu iki türlü anlayabilirim, rakamla cevap verir misin?' . "\n" . $options;
        }
        $text = '⚠️ ' . $day . ' günü ' . ($party ? $party->name . ' için ' : '') . Money::format((float) $d['amount']) . ' ₺ '
            . $what . ' zaten yazılı'
            . ($hit && trim((string) $hit->description) !== '' ? ' (' . mb_substr(trim((string) $hit->description), 0, 60) . ')' : '') . '.';
        if ($tries >= 3 && $party) {
            $balance = (float) \App\Support\PartyStatement::build($party)['balance'];
            $text .= "\n📒 Şu an " . $party->name . ': ' . (abs($balance) < 0.01 ? 'hesap kapalı'
                : ($balance < 0 ? 'borcun ' . Money::format(abs($balance)) . ' ₺' : 'sana borcu ' . Money::format($balance) . ' ₺'))
                . ' (bu ' . $what . ' yazılmadan). Başka bir düzeltme gerekiyorsa vazgeçip *iptal* yaz, sonra doğrusunu yaz.';
        }

        return $text . "\n" . $options;
    }

    private static function isStaff(array $d, ?Party $party): bool
    {
        return ! empty($d['staff_hint']) || (bool) $party?->is_employee;
    }

    /** Özetin alt satırından ("Kaydedeyim mi?…", "Cevabını yaz…") hemen önce ekle; alt satır yoksa sona. */
    /** Kartta "Doğru mu?" diye soran uyarı var mı (olağandışı tutar / çift kayıt / birim fiyat) — "Doğru" cevabı o zaman onaydır. */
    private function asksDoğru(WhatsappPendingExpense $pending): bool
    {
        return $pending->status === 'awaiting_confirmation'
            && (str_contains(mb_strtolower((string) $pending->summary, 'UTF-8'), 'doğru mu') || DraftWarnings::for((array) $pending->extracted) !== []);
    }

    private static function insertBeforeFooter(string $out, string $lines): string
    {
        if (preg_match('/\n\n(Kaydedeyim mi\?|Cevabını yaz|Kısaca yaz|Cari adını yaz|Kişinin adını yaz|✅ Onaylamak|\*evet\* \/)/u', $out, $m, PREG_OFFSET_CAPTURE)) {
            return substr($out, 0, $m[0][1]) . "\n" . $lines . substr($out, $m[0][1]);
        }
        // Soru kartı: uyarı soru ile "Vazgeçmek için *iptal*." arasına.
        if (preg_match('/\nVazgeçmek için \*iptal\*\.$/u', $out, $m, PREG_OFFSET_CAPTURE)) {
            return substr($out, 0, $m[0][1]) . "\n" . $lines . substr($out, $m[0][1]);
        }

        return $out . "\n" . $lines;
    }

    /** Stoklu firmada ürünsüz alışın kartında (soru değil; cevapsız da kaydedilir). */
    // Mal mı hizmet mi AI her zaman doğru işaretlemiyor (Haiku, Yeni Yapı 19.10 "Boyacı Ahmet'e 50 bin") — satır ikisine de uyar.
    private const WHAT_BOUGHT = '📦 Mal aldıysan ne aldığını yaz (ör. *susam 50 kg*), stoğa girsin. Hizmetse (nakliye, usta…) gerek yok, *evet* yeter.';

    /** Bu süreden sonra hazırlanan cevap TwiML yerine API ile gider (Twilio ~15 sn bekler). */
    private const LATE_SECONDS = 13;

    /** Meşgul numarada sıradaki mesajın kilidi bekleme süresi (sn); testte kısaltılır. */
    public static int $lockWait = 12;

    /** Sözleşme sayfası okununca kartı göndermeden önce sonraki sayfayı bekleme süresi (sn; kullanıcı 22.10 "A'yı yapalım"). Testte 0. */
    public static float $pageWait = 10;

    /** Senkron cevap için AI'a ayrılan süre (Twilio 15 sn bekler; payı kayıt ve ağ için). */
    private const SYNC_SECONDS = 10;

    /** @var array{pending_id:?int,body:string}|null bu mesajın turu arka plana bırakıldı (DeferTurn) */
    private ?array $deferredTurn = null;

    /** @var (\Closure(): list<string>)|null ajan asistanın bu mesaj için işi (plan v5) — istek kapandıktan sonra çalışır */
    private ?\Closure $agentWork = null;

    /**
     * Ajan canlı firmada da ESKİ YOLDA kalan mesajlar (10.11, herkese açılırken): fotoğraf/belge (çek, fiş, dekont, sözleşme sayfaları —
     * ajanla henüz ölçülmedi; çok sayfa birleştirme ve çek okuma eski yolda) ve AI'sız hazır komutlar (anında, ücretsiz cevap).
     */
    private function staysOnOldPath(string $body, int $numMedia): bool
    {
        // Fotoğraf / PDF ajana gider (görseli kendisi okur). Ses, video ve başka dosyalar eski yolda ("okuyamıyorum" cevabı).
        if ($numMedia > 0) {
            $type = (string) request()->input('MediaContentType0', '');

            return ! (str_starts_with($type, 'image/') || $type === 'application/pdf');
        }
        $word = $this->word($body);

        return in_array($word, ['hatırlatmalarım', 'hatırlatmalar', 'hatirlatmalarim', 'hatirlatmalar', 'hatırlatmalarımı göster',
            'cari', 'cariler', 'carilerim', 'cari listesi', 'carim', 'kişiler', 'kişilerim', 'kişi listesi',
            'çekler', 'cekler', 'çeklerim', 'ceklerim', 'yenilikler'], true)
            || preg_match('/^iptal\s+\d{1,2}$/u', $word) === 1
            || DailyNudge::toggleWord($word) !== null;
    }

    /**
     * Az önce giden hatırlatmaya kısa cevap: "tamam" hatırlatmayı görüldü yapar, düzenli gider mesajına "iptal" o gideri geri alır — tek adım,
     * eski yolun kesin davranışı. Yalnız son giden mesaj o hatırlatmaysa ve açık kart yoksa ("evet" ajanın sorusuna cevap olabilir).
     */
    private function answersReminder(string $phone, string $body, int $numMedia): bool
    {
        if ($numMedia > 0 || ! ($this->isConfirm($body) || $this->isCancel($body)) || \App\Services\Agent\Ops\AgentProposal::open($phone) !== null) {
            return false;
        }
        $last = WhatsappMessage::where('phone', Phone::normalize($phone))->where('direction', 'out')->latest('id')->first(['kind', 'body']);
        if ($last?->kind !== 'reminder') {
            return false;
        }

        return $this->isConfirm($body) || str_contains((string) $last->body, 'Geri almak için');
    }

    /** Bu tur ajanın okuduğu bir fotoğraf/belge: "okunuyor" işareti tur bitene kadar kalır. */
    private bool $agentPhotoTurn = false;

    /** Ajan için birlikte gönderilen sayfaları bekleme süresi (sn); testte kısaltılır. Sözleşme akışındaki $pageWait'ten kısa: her fotoğraf bunu bekler. */
    // 21.12 (Yıldız "fiş okumada gecikme"): 3 → 1,5 sn. Birlikte gönderilen sayfalar ~1 sn arayla gelir; biri gelince 2 sn daha beklenir.
    public static float $agentPageWait = 1.5;

    /** Ajan fotoğraf turunda hemen giden ilk cevap (kullanıcı 21.12: "aldım bakıyorum hemen dönsün"); kart okuma bitince ayrı gider. */
    public const PHOTO_ACK = '📷 Aldım, bakıyorum…';

    /**
     * Ajana verilecek görseller: bu fotoğraf + birlikte gönderilip sıraya giren sayfalar (en çok 5). Sayfalar tek turda okunur —
     * sözleşme de çek sayfaları da tek kart olur. Sayfalar konuşma kaydına yazılır, ikinci kez işlenmez.
     *
     * @return list<array{media_type:string,data:string,caption?:string}>|null
     */
    private function agentMedia(Request $request, string $phone): ?array
    {
        $first = $this->downloadMedia($request);
        if ($first === null) {
            return null;
        }
        $images = [$first];
        foreach ($this->awaitSiblingPhotos($request, $phone, self::$agentPageWait) as $item) {
            if ($img = $this->downloadMedia(Request::create('/', 'POST', $item))) {
                $images[] = $img + (trim((string) ($item['Body'] ?? '')) !== '' ? ['caption' => trim((string) $item['Body'])] : []);
            }
            $this->logMessage($phone, 'in', (string) ($item['Body'] ?? ''), true);
            Cache::add(Tenancy::key('wa-sid:' . ($item['MessageSid'] ?? '')), true, now()->addDay());
        }

        return $images;
    }

    /** Gelen isteğin alanları — ajan mesajı eski asistana devrederse aynı mesaj bunlarla eski yolda işlenir. */
    private array $agentInput = [];

    /** Gelen mesajın konuşma kaydındaki id'si (ajan geçmişi bu mesajdan öncesini okur). */
    private ?int $inboundMessageId = null;

    /**
     * Ajan turu: Twilio cevabını aldıktan sonra aynı firmanın veritabanında çalışır, cevap(lar) WhatsApp API ile gider, konuşma kaydına
     * yazılır; mesaj kilidi en sonda bırakılır. Ajan bir şey üretemezse müşteriye "toparlayamadım" gider — cevapsız kalmaz.
     */
    private function runAgentAfterResponse(string $phone, ?WhatsappMessage $incoming, string $lockOwner): void
    {
        $firm = Tenancy::current();
        $work = $this->agentWork;
        $this->agentWork = null;
        $input = $this->agentInput;
        $lockName = Tenancy::key('wa-msg:' . Phone::normalize($phone));
        $photoBusy = $this->photoBusyKey($phone);
        $photoAck = Tenancy::key('wa-photo-ack:' . Phone::normalize($phone));

        $done = false; // bir kez: uzun yaşayan süreçte (test, kuyruk işçisi) sonraki isteklerin bitişinde yeniden çalışmasın
        app()->terminating(function () use ($firm, $work, $phone, $incoming, $lockName, $lockOwner, $input, $photoBusy, $photoAck, &$done) {
            if ($done) {
                return;
            }
            $done = true;
            $handover = null;
            $run = function () use ($work, $phone, $incoming, &$handover) {
                ChatAssistant::$deadline = null;
                \App\Models\ActivityLog::via('whatsapp', self::activityActor($phone));
                try {
                    $result = $work();
                } catch (\Throwable $e) {
                    Log::error('Ajan turu çalıştırılamadı', ['msg' => $e->getMessage()]);
                    $result = ['replies' => [AgentTurn::SORRY], 'handover' => null];
                }
                foreach ($result['replies'] as $reply) {
                    $this->deliver($phone, $reply);
                }
                $handover = $result['handover'];
                $incoming?->update(['kind' => $handover !== null ? 'agent_handover' : 'agent']);
            };
            try {
                $firm ? Tenancy::run($firm, $run) : $run();
            } catch (\Throwable $e) {
                Log::error('Ajan turu çalıştırılamadı', ['msg' => $e->getMessage()]);
            } finally {
                Cache::forget($photoBusy);
                Cache::forget($photoAck); // okuma bitti: sonra gelen fotoğrafa yine "bunu da aldım" gidebilir
                Cache::restoreLock($lockName, $lockOwner)->release();
            }
            // Ajan bu işi eski asistana devretti (maaş, hatırlatma, stok, anlaşma, çek…): kilit bırakıldı, aynı mesaj eski yolda
            // işlenir (sıradaki fotoğraf düzeniyle — süre sınırı yok, cevap API ile gider). Müşteri cevapsız kalmaz.
            if ($handover !== null) {
                $legacy = function () use ($input, $phone) {
                    unset($input['MessageSid']); // aynı mesaj: tekrar denetimine takılmasın
                    $request = Request::create('/whatsapp/webhook', 'POST', $input);
                    $request->attributes->set('via_hub', true);  // telefon/imza ilk gelişte denetlendi
                    $request->attributes->set('queued', true);   // süre sınırı yok
                    $request->attributes->set('no_agent', true); // ajana geri dönmez
                    $request->attributes->set('reread', true);   // gelen mesaj konuşma kaydına ikinci kez yazılmaz
                    $controller = app()->make(self::class);
                    app()->call([$controller, '__invoke'], ['request' => $request]);
                    foreach ($controller->replies ?: [AgentTurn::SORRY] as $reply) {
                        $this->deliver($phone, $reply, log: $controller->replies === []); // konuşma kaydını iç işlem yazdı
                    }
                };
                try {
                    $firm ? Tenancy::run($firm, $legacy) : $legacy();
                } catch (\Throwable $e) {
                    Log::error('Ajan devri: eski yol çalıştırılamadı', ['msg' => $e->getMessage()]);
                }
            }
        });
    }

    /** Ajan gölgesi: eski yol cevabını verdi; istek kapandıktan sonra ajan aynı mesajı işler — yazmaz, göndermez; hatası yutulur. */
    private function runShadowAfterResponse(Request $request, string $phone, string $body, int $numMedia, ?int $messageId): void
    {
        $firm = Tenancy::current();
        $legacy = array_map(fn ($r) => is_array($r) ? (string) $r[0] : (string) $r, $this->replies);

        $done = false;
        app()->terminating(function () use ($firm, $request, $phone, $body, $numMedia, $messageId, $legacy, &$done) {
            if ($done) {
                return;
            }
            $done = true;
            $run = fn () => app(AgentShadow::class)->observe($phone, $body, $numMedia > 0 ? $this->downloadMedia($request) : null, $legacy, $messageId);
            try {
                $firm ? Tenancy::run($firm, $run) : $run();
            } catch (\Throwable $e) {
                Log::warning('Ajan gölgesi çalışamadı', ['msg' => $e->getMessage()]);
            }
        });
    }

    /**
     * Ertelenen tur: istek kapandıktan sonra (Twilio cevabı aldı) aynı firmanın veritabanında süresiz yeniden çalışır,
     * sonuç WhatsApp API ile ayrı mesaj olarak gider; kilit en sonda bırakılır.
     */
    private function runAfterResponse(string $phone, ?WhatsappMessage $incoming, string $lockOwner): void
    {
        $firm = Tenancy::current();
        $turn = $this->deferredTurn;
        $lockName = Tenancy::key('wa-msg:' . Phone::normalize($phone));
        // Teşhis: arka plandaki devam aynı turun ikinci bölümüdür — kimlik açıkça taşınır (başka turla karışmasın).
        $trace = TurnTrace::context();
        TurnTrace::expectContinuation('deferred');

        app()->terminating(function () use ($firm, $turn, $phone, $incoming, $lockName, $lockOwner, $trace) {
            $work = function () use ($turn, $phone, $incoming, $trace) {
                $traced = TurnTrace::resume($trace, 'deferred');
                $out = null;
                try {
                    ChatAssistant::$deadline = null;
                    $this->deferredTurn = null;
                    $this->replies = [];
                    $pending = $turn['pending_id'] ? TurnTrace::read('deferred.pending', fn () => WhatsappPendingExpense::whereKey($turn['pending_id'])
                        ->where('status', 'awaiting_confirmation')->first()) : null;
                    if (! empty($turn['source'])) {
                        $this->inboundBody = $turn['source']; // sıradaki kalem: emniyetler asıl mesajı görsün
                        $this->nextItemTurn = true;
                    }
                    try {
                        $out = $this->chatTurn($pending, $phone, $turn['body']);
                    } catch (\Throwable $e) {
                        Log::error('WhatsApp ertelenen tur hatası', ['msg' => $e->getMessage()]);
                        $this->inboundKind = 'error';
                        $out = 'Şu an toparlayamadım, birazdan tekrar yazar mısın? 🙏';
                    }
                    $this->deliver($phone, $out);
                    if ($this->touchedPartyId) {
                        if ($this->committedPartyId
                            && ($reminder = TurnTrace::read('Reminder::awaitingReply', fn () => Reminder::awaitingReply(Phone::normalize($phone), $this->committedPartyId)))) {
                            $reminder->acknowledge();
                        }
                        ConversationContext::remember($phone, $this->touchedPartyId);
                    }
                    $incoming?->update(['kind' => $this->inboundKind]);
                } finally {
                    TurnTrace::suspend($traced, ['replies' => [$out], 'inbound_kind' => $this->inboundKind]);
                }
            };
            try {
                $firm ? Tenancy::run($firm, $work) : $work();
            } catch (\Throwable $e) {
                Log::error('WhatsApp ertelenen tur çalıştırılamadı', ['msg' => $e->getMessage()]);
            } finally {
                Cache::restoreLock($lockName, $lockOwner)->release();
            }
        });
    }

    /**
     * Fotoğraf sırası (firma 7, 21.10: 3 çek sayfası birden). Meşgulken gelen fotoğraf sıraya girer; açık kart (son 30 dk'da
     * onay/cevap bekleyen) kapanınca sıradaki işlenir — ekranda hep tek soru olsun (sıradaki fotoğraf açık kartın devamı sanılıp
     * tutarı/çekleri karışmıştı). İstek kapandıktan sonra çalışır, cevap ayrı mesaj gider.
     */
    /** Bu numaranın fotoğrafı şu an okunuyor işareti (kilidi tutan istek fotoğraf mı). */
    private function photoBusyKey(string $phone): string
    {
        return Tenancy::key('wa-photo-busy:' . Phone::normalize($phone));
    }

    private function photoQueueKey(string $phone): string
    {
        return Tenancy::key('wa-photo-queue:' . Phone::normalize($phone));
    }

    /** @return list<array<string, mixed>> sıradaki fotoğrafların Twilio alanları */
    private function photoQueue(string $phone): array
    {
        return (array) Cache::get($this->photoQueueKey($phone), []);
    }

    /** $reread: aynı fotoğraf sıranın BAŞINA, ikinci okuma olarak (aynı mesaj kimliği "çift mesaj" sayılmasın). */
    private function enqueuePhoto(Request $request, string $phone, bool $reread = false, bool $text = false): void
    {
        $item = $reread ? ['_reread' => 1, 'MessageSid' => $request->input('MessageSid', '') . '-r'] + $request->all()
            : ['_queued_at' => microtime(true)] + ($text ? ['_text' => 1] : []) + $request->all(); // birlikte gönderilen sayfalar (çok sayfalı sözleşme) tanınsın
        Cache::lock($this->photoQueueKey($phone) . ':w', 5)->block(5, function () use ($item, $phone, $reread) {
            $queue = $this->photoQueue($phone);
            Cache::put($this->photoQueueKey($phone), $reread ? [$item, ...$queue] : [...$queue, $item], now()->addDay());
        });
    }

    /**
     * Sözleşme sayfası okundu: kartı göndermeden en çok $pageWait sn sonraki sayfayı bekle (22.10 Gül Mobilya: 2. foto 14 sn sonra
     * geldi, ilk kart gitmişti — "iki kart garip geldi"). Bir sayfa gelince 2 sn daha (3. sayfa) bekler.
     *
     * @return list<array<string, mixed>>
     */
    private function awaitSiblingPhotos(Request $request, string $phone, ?float $wait = null): array
    {
        $deadline = microtime(true) + ($wait ?? self::$pageWait);
        $found = $this->siblingPhotos($request, $phone);
        while (microtime(true) < $deadline) {
            if ($found !== []) {
                $deadline = min($deadline, microtime(true) + 2);
            }
            usleep(500_000);
            $found = [...$found, ...$this->siblingPhotos($request, $phone)];
        }

        return array_slice($found, 0, 4);
    }

    /**
     * Bu fotoğrafla birlikte (en çok 40 sn sonra — okuma + bekleme) gelip sıraya giren fotoğraflar — sıradan alınır.
     *
     * @return list<array<string, mixed>>
     */
    private function siblingPhotos(Request $request, string $phone): array
    {
        $start = (float) ($request->input('_queued_at') ?: $request->server('REQUEST_TIME_FLOAT') ?: microtime(true));

        return Cache::lock($this->photoQueueKey($phone) . ':w', 5)->block(5, function () use ($phone, $start) {
            $take = $keep = [];
            foreach ($this->photoQueue($phone) as $item) {
                $at = (float) ($item['_queued_at'] ?? 0);
                $near = empty($item['_reread']) && empty($item['_separate']) && empty($item['_text']) && $at >= $start - 1 && $at <= $start + 40 && count($take) < 4;
                $near ? $take[] = $item : $keep[] = $item;
            }
            $keep === [] ? Cache::forget($this->photoQueueKey($phone)) : Cache::put($this->photoQueueKey($phone), $keep, now()->addDay());

            return $take;
        });
    }

    /** Sonradan gelen sayfa karta eklendi: "🔄 Kart güncellendi — N. sayfa eklendi, önceki kart geçersiz." + yeni kart (kullanıcı 22.10). */
    private function pageAdded(WhatsappPendingExpense $pending, string $phone, array $data): string|array
    {
        $out = $this->saveDraft($pending, $phone, $data);
        $head = '🔄 *Kart güncellendi* — ' . (int) ($data['pages'] ?? 2) . ". sayfa eklendi, önceki kart geçersiz.\n\n";

        return is_array($out) ? [$head . $out[0], $out[1] ?? null] : $head . $out;
    }

    /** Sayfaları tek okumada oku; aynı belge değilse (ya da okunamazsa) kardeşler sıraya geri, null. */
    private function readPagesTogether(ExpenseExtractor $extractor, ?string $text, array $first, array $siblings, string $phone): ?array
    {
        $images = [$first];
        foreach ($siblings as $item) {
            if ($img = $this->downloadMedia(Request::create('/', 'POST', $item))) {
                $images[] = $img;
            }
        }
        // Sıraya geri; $separate: AI "ayrı belge" dedi → açık kart kapanana kadar bekler, bir daha "devamı mı" sorulmaz.
        $requeue = function (bool $separate = false) use ($siblings, $phone) {
            $items = $separate ? array_map(fn ($i) => ['_separate' => 1] + $i, $siblings) : $siblings;
            Cache::lock($this->photoQueueKey($phone) . ':w', 5)->block(5, fn () => Cache::put($this->photoQueueKey($phone),
                [...$items, ...$this->photoQueue($phone)], now()->addDay()));
        };
        try {
            $all = $extractor->extract(trim(($text ?? '') . "\n(" . count($images) . ' sayfa birlikte gönderildi.)'), $images, null,
                ConversationContext::get($phone), $phone);
        } catch (\Throwable $e) {
            Log::error('WhatsApp çok sayfalı okuma hatası', ['msg' => $e->getMessage()]);
            $requeue();

            return null;
        }
        if (! AgreementDraft::handles($all) || ($all['pages_related'] ?? null) === false) {
            $requeue(separate: true);

            return null;
        }
        // Kardeş mesajlar konuşma kaydına da (sırada işlenmeyecekler).
        foreach ($siblings as $item) {
            $this->logMessage($phone, 'in', (string) ($item['Body'] ?? ''), true);
            Cache::add(Tenancy::key('wa-sid:' . ($item['MessageSid'] ?? '')), true, now()->addDay());
        }

        return ['from_document' => true, 'pages' => count($images)] + $all;
    }

    private function popPhoto(string $phone): ?array
    {
        return Cache::lock($this->photoQueueKey($phone) . ':w', 5)->block(5, function () use ($phone) {
            $queue = $this->photoQueue($phone);
            $next = array_shift($queue);
            $queue === [] ? Cache::forget($this->photoQueueKey($phone)) : Cache::put($this->photoQueueKey($phone), $queue, now()->addDay());

            return $next;
        });
    }

    private bool $drainScheduled = false;

    /** Açık kart belgeden gelen anlaşma mı — sıradaki sayfa onun devamı olabilir, beklemez (ajan önerisinde anlaşma işlemi). */
    private function isDocumentAgreementCard(WhatsappPendingExpense $open): bool
    {
        if ($open->isAgentProposal()) {
            return collect((array) ($open->extracted['ops'] ?? []))->contains(fn ($op) => ($op['entry']['kind'] ?? null) === ExpenseExtractor::KIND_AGREEMENT);
        }

        return AgreementDraft::handles($open->extracted) && ! empty($open->extracted['from_document']);
    }

    private function scheduleDrain(string $phone): void
    {
        if ($this->drainScheduled) {
            return;
        }
        $this->drainScheduled = true;
        $firm = Tenancy::current();
        $lockName = Tenancy::key('wa-msg:' . Phone::normalize($phone));
        app()->terminating(function () use ($phone, $firm, $lockName) {
            $work = function () use ($phone, $lockName) {
                for ($i = 0; $i < 20; $i++) {
                    try {
                        // Açık kart varken sıradaki foto bekler — belgeden gelen ANLAŞMA kartı hariç (sıradaki sayfa onun devamı olabilir, 22.10).
                        // Sıradaki yazı (meşgulken gelen açıklama) açık kartı beklemez — çoğu zaman o kartın cevabıdır.
                        $item = Cache::lock($lockName, 360)->block(300, fn () => ! empty(($this->photoQueue($phone)[0] ?? [])['_text']) ? $this->popPhoto($phone)
                            : (($open = WhatsappPendingExpense::where('phone', $phone)
                            ->whereIn('status', ['awaiting_confirmation', WhatsappPendingExpense::AGENT_OPEN])->where('updated_at', '>=', now()->subMinutes(30))->latest('updated_at')->first())
                            && ! ($this->isDocumentAgreementCard($open) && empty(($this->photoQueue($phone)[0] ?? [])['_separate']))
                            ? null : $this->popPhoto($phone)));
                    } catch (LockTimeoutException) {
                        return;
                    }
                    if ($item === null) {
                        return; // açık kart var (cevabı gelince yeniden denenir) ya da sıra boş
                    }
                    $request = Request::create('/whatsapp/webhook', 'POST', $item);
                    $request->attributes->set('via_hub', true); // telefon/imza ilk gelişte denetlendi
                    $request->attributes->set('queued', true);
                    $request->attributes->set('reread', ! empty($item['_reread']));
                    $controller = app()->make(self::class);
                    app()->call([$controller, '__invoke'], ['request' => $request]);
                    foreach ($controller->replies as $n => $reply) {
                        if ($n === 0 && empty($item['_reread']) && empty($item['_text'])) {
                            $reply = is_array($reply) ? ['📷 *Sıradaki fotoğraf*' . "\n" . $reply[0], $reply[1] ?? null] : '📷 *Sıradaki fotoğraf*' . "\n" . $reply;
                        }
                        $this->deliver($phone, $reply, log: false); // konuşma kaydını iç işlem yazdı
                    }
                }
            };
            try {
                $firm ? Tenancy::run($firm, $work) : $work();
            } catch (\Throwable $e) {
                Log::error('WhatsApp sıradaki fotoğraf işlenemedi', ['msg' => $e->getMessage()]);
            }
        });
    }

    /** Ertelenen cevabı WhatsApp API ile gönder + konuşma ve maliyet kaydı. */
    private function deliver(string $phone, string|array $out, bool $log = true): void
    {
        [$text, $media] = is_array($out) ? [$out[0], $out[1] ?? null] : [$out, null];
        $sender = app(WhatsappSender::class);
        $ok = $media ? $sender->sendMedia($phone, $text, $media) : $sender->sendText($phone, $text);
        if ($log) {
            $this->logMessage($phone, 'out', $text, $media !== null);
        }
        if ($ok && ($firm = Tenancy::current())) {
            try {
                \App\Models\HubMessageLog::create(['hub_firm_id' => $firm->id, 'phone' => Phone::normalize($phone), 'direction' => 'out']);
            } catch (\Throwable) {
                // maliyet kaydı yazılamadıysa cevap yine gitti
            }
        }
    }

    /** Bu mesajda konuşulan cari (bakiye, ekstre, taslak, kayıt) → sınırlı bağlam (ConversationContext). */
    private ?int $touchedPartyId = null;

    /** Bu mesajda KAYDEDİLEN (onaylanan) işlemin carisi — bekleyen hatırlatmayı kapatmak için. */
    private ?int $committedPartyId = null;

    /** Bu numaranın ilk mesajı mı (karşılama)? */
    private bool $firstContact = false;

    /** Son gelen mesajın türü (konuşma kaydı): AI türü / quick / guide / checks / error / no_draft. */
    private ?string $inboundKind = null;

    /** Gelen mesajın metni — kod emniyetleri (ör. teslim edilmemiş satış = avans) AI'dan bağımsız buna bakar. */
    private string $inboundBody = '';

    /** Sıradaki kalem işleniyor: asıl mesaj emniyetlere gider, ama K4 (kasa + gider) asıl mesajdan bütün satışı yeniden kurmasın. */
    private bool $nextItemTurn = false;

    /** @var list<string|array{0:string,1:string}> bu isteğin cevap(lar)ı — kayıt ve ilk mesaj rehberi için */
    private array $replies = [];

    private function respond(Request $request, ExpenseExtractor $extractor, string $phone, string $body, int $numMedia)
    {
        $this->inboundBody = $body;
        $this->forwardBillingReply($phone, $body, $numMedia);
        // "Dünkü ciro" / "bugünkü ciro" (mesajın tamamı): AI'sız, anında (kullanıcı 23.11 — Akkuş her gün soruyor).
        if ($numMedia === 0 && ($revenue = \App\Support\RevenueQuickAnswer::answer($body)) !== null) {
            $this->inboundKind = 'quick';

            return $this->twiml($revenue . $this->otherPhonesPending($phone)); // şube numarasının onay bekleyen kasası da söylenir
        }
        // Ajan asistan (plan v5): firma "ajan canlı" ise tur ajana gider. null = ajan bu turu almadı → eski yol aynen işler.
        // Kapalı firmada (varsayılan) bu satır hiçbir şey yapmaz.
        if (AgentGate::live() && ! $request->attributes->get('no_agent') && (string) $request->input('ButtonPayload', '') === ''
            && ! $this->staysOnOldPath($body, $numMedia)
            && ! $this->answersReminder($phone, $body, $numMedia)
            && ($work = app(AgentTurn::class)->prepare($phone, $body, $numMedia, fn () => $this->agentMedia($request, $phone), $this->inboundMessageId)) !== null) {
            // Sıradaki fotoğraf zaten arka planda: ajan burada çalışır, cevabı sırayı işleyen gönderir. Devrederse aşağıda eski yol sürer.
            if ($request->attributes->get('queued')) {
                $result = $work();
                if ($result['handover'] === null) {
                    $this->inboundKind = 'agent';

                    return $this->twimlMany($result['replies']);
                }
                goto legacy;
            }
            $this->inboundKind = 'agent';
            if ($numMedia > 0) {
                // Ajan belgeyi okurken gelen sayfalar kilidi beklemesin, sıraya girsin: birlikte gönderilenler tek turda okunur.
                $this->agentPhotoTurn = true;
                // "Aldım" işareti meşgul işaretinden ÖNCE (21.12 Muhasebe: 2 PDF aynı anda → ikincisi arada kalıp ayrıca "bunu da aldım" aldı).
                Cache::put(Tenancy::key('wa-photo-ack:' . Phone::normalize($phone)), true, now()->addMinutes(3));
                Cache::put($this->photoBusyKey($phone), true, now()->addMinutes(3));
            }
            $this->agentWork = $work; // Twilio'ya boş cevap; ajan istek kapandıktan sonra çalışır, cevabı API ile gider (runAgentAfterResponse)
            $this->agentInput = $request->all();
            $this->sendTypingIndicator((string) $request->input('MessageSid', ''));
            $this->replies = [];
            if ($numMedia > 0) {
                // Fotoğraf/belge okuması 7-12 sn sürer: müşteri beklediğini bilsin, aynı fişi yeniden göndermesin (Ferhat 20.12).
                // Birlikte gelen sayfalara ayrıca "bunu da aldım" gitmez (wa-photo-ack, yukarıda). Konuşma kaydına istek sonunda bir kez yazılır.
                return $this->twiml(self::PHOTO_ACK);
            }

            return response('<?xml version="1.0" encoding="UTF-8"?><Response></Response>', 200, ['Content-Type' => 'text/xml']);
        }
        legacy:
        // Akşam mesajının düğmeleri ("Kayıt gireceğim / Hatırlatma kur / Bugün yok") ve aç/kapa — AI'sız.
        if ($numMedia === 0) {
            $word = $this->word($body);
            // "yenilikler" şablonunun düğmesi ya da "yenilikler" yazısı → duyurunun metni (AI'sız).
            if (Announcements::isRequest((string) $request->input('ButtonPayload', ''), $word)) {
                $this->inboundKind = 'announcement';

                return $this->twiml(Announcements::answer($phone));
            }
            if ($button = DailyNudge::button((string) $request->input('ButtonPayload', ''), $word)) {
                $this->inboundKind = 'nudge_reply';

                return $this->twiml(DailyNudge::reply($button));
            }
            if (($enable = DailyNudge::toggleWord($word)) !== null) {
                $this->inboundKind = 'nudge_toggle';
                DailyNudge::setEnabled($phone, $enable);

                return $this->twiml($enable
                    ? 'Tamam, akşam mesajlarını açtım. Her akşam 19:00\'da "bugün aklında bir şey var mı?" diye soracağım. 👋'
                    : "Tamam, akşam mesajlarını kapattım. 👍\nTekrar istersen *akşam mesajı aç* yaz.");
            }
        }

        // "nasıl" / "yardım" — sektöre göre rehber, AI'sız.
        if ($numMedia === 0 && in_array($this->word($body), ['nasıl', 'nasil', 'yardım', 'yardim', 'menü', 'menu', 'neler yapabilirsin'], true)) {
            $this->inboundKind = 'guide';

            return $this->twiml($this->firstContact ? $this->welcomeText() : $this->guideText());
        }

        // "hatırlatmalarım" — bekleyen hatırlatmalar; "iptal 2" — listedeki 2. hatırlatmayı sil. AI'sız.
        if ($numMedia === 0 && in_array($this->word($body), ['hatırlatmalarım', 'hatırlatmalar', 'hatirlatmalarim', 'hatirlatmalar', 'hatırlatmalarımı göster'], true)) {
            $this->inboundKind = 'reminder_list';

            return $this->twiml(Reminders::listText($phone));
        }
        if ($numMedia === 0 && preg_match('/^iptal\s+(\d{1,2})$/u', $this->word($body), $m)) {
            $this->inboundKind = 'reminder_cancel';
            $reminder = Reminder::upcomingFor(Phone::normalize($phone))->skip((int) $m[1] - 1)->first();
            if (! $reminder) {
                return $this->twiml("Listede {$m[1]} numaralı hatırlatma yok. *hatırlatmalarım* yazıp numaraya bak.");
            }
            $reminder->update(['status' => 'cancelled', 'next_fire_at' => null]);

            return $this->twiml('❌ Hatırlatma silindi: ' . $reminder->text);
        }

        // "cari" / "cariler" tek kelime — cari listesi, AI'sız (Arda: "Cari" yazınca "anlayamadım" alıyordu).
        if ($numMedia === 0 && in_array($this->word($body), ['cari', 'cariler', 'carilerim', 'cari listesi', 'carim', 'kişiler', 'kişilerim', 'kişi listesi'], true)) {
            $this->inboundKind = ExpenseExtractor::KIND_PARTY_LIST;

            return $this->twiml($this->partyListAnswer());
        }

        // "çekler" — vadesi yaklaşan çek listesi (hatırlatmanın devamı). AI'sız, doğrudan veriden.
        // Tek "çek" bekleyen sorunun cevabı olabilir (firma 7 22.10: "el yazısı kelime çek mi?" → "çek" → çek listesi geldi) — o zaman komut değil.
        if ($numMedia === 0 && \App\Support\Features::checks()
            && in_array($this->word($body), ['çekler', 'cekler', 'çeklerim', 'ceklerim', 'çek', 'cek'], true)
            && ! (in_array($this->word($body), ['çek', 'cek'], true) && $this->draftAsking($phone))) {
            $this->inboundKind = 'checks';

            return $this->twiml(CheckReminders::listText());
        }

        // 1) Onay / iptal — bekleyen taslağa cevap mı? Yalnızca SON 30 DK içindeki taslak
        // "önceki" sayılır; terk edilmiş eski taslaklar yeni mesaja bağlam olup proje/cari
        // sızdırmasın (updated_at: aktif gidip gelme penceresi taze tutar).
        // Birden fazla açık taslak olabilir (yeni kayıt eskisini kapatmaz, yarım kalan olarak takip edilir):
        // en son dokunulan etkindir — hatırlatılan yarım kayıt da bu yüzden cevabı alır.
        // Hatırlatması gönderilmiş yarım kayıt 24 saat etkin kalır: geç gelen cevap ("8500") ona bağlansın.
        $pending = TurnTrace::read('respond.pending', fn () => WhatsappPendingExpense::where('phone', $phone)
            ->where('status', 'awaiting_confirmation')
            ->where(fn ($q) => $q->where('updated_at', '>=', now()->subMinutes(30))
                ->orWhere('followed_up_at', '>=', now()->subHours(24)))
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->first());
        // Toplu düzeltme yalnız net cevapla: "evet" (hepsi), numara ("1 3") ya da "iptal". Başka her mesaj normal işlenir, öneri
        // dokunulmadan bekler — "süt iptal olmasın, gerisi tamam" hepsini yaptırmasın (yanlış anladıysak hiçbir şey kendiliğinden olmaz).
        // "Maaş ödemesi görünmüyor" sorusu (plan v4 madde 10): 1 ödedim · 2 henüz · 3 sorma. Başka mesaj gelirse soru düşer, mesaj normal işlenir.
        if ($pending && ($pending->extracted['kind'] ?? null) === \App\Support\SalaryFollowUp::KIND) {
            if ($numMedia === 0 && ctype_digit($body) && ($res = \App\Support\SalaryFollowUp::answer($pending, (int) $body)) !== null) {
                $this->inboundKind = 'quick';

                return $this->twiml(isset($res['draft']) ? $this->saveDraft($pending, $phone, $res['draft']) : $res['text']);
            }
            $pending->update(['status' => 'superseded']);
            $pending = null;
        }
        // "Hepsini ödedim" kartı: evet → her kişi kendi kartı gibi yazılır; iptal → kapanır; başka mesaj normal işlenir.
        if ($pending && ($pending->extracted['kind'] ?? null) === \App\Support\SalaryFollowUp::BATCH) {
            if ($numMedia === 0 && $this->isConfirm($body)) {
                $this->inboundKind = 'quick';

                return $this->twiml(\App\Support\SalaryFollowUp::commitBatch($pending));
            }
            $pending->update(['status' => $this->isCancel($body) ? 'cancelled' : 'superseded']);
            if ($this->isCancel($body)) {
                return $this->twiml('Tamam, yazmadım.');
            }
            $pending = null;
        }
        if ($pending && ($pending->extracted['kind'] ?? null) === BundleDraft::KIND) {
            if ($numMedia === 0 && ($answer = BundleDraft::answer($pending, $body, $this->isConfirm($body), $this->isCancel($body))) !== null) {
                $this->inboundKind = 'quick';

                return $this->twiml($answer);
            }
            $pending = null;
        }
        // "Belgede telefonu … var — cari kartına yazayım mı?" (anlaşma kaydından sonra): yalnız *evet* / *iptal*; başka mesaj soruyu kapatır.
        if ($pending && ($pending->extracted['kind'] ?? null) === PartyInfoDraft::KIND) {
            if ($numMedia === 0 && ($this->isConfirm($body) || $this->isCancel($body))) {
                $this->inboundKind = 'quick';
                $yes = $this->isConfirm($body);
                $pending->update(['status' => $yes ? 'confirmed' : 'cancelled']);

                return $this->twiml($yes ? PartyInfoDraft::commit($pending->extracted) : 'Tamam, kişi kartına yazmadım.');
            }
            $pending->update(['status' => 'superseded']);
            $pending = null;
        }
        $this->openDraft = $pending;

        // Ses / video / belge: şimdilik okuyamıyoruz — sessizce yardım metni yerine açıkça söyle.
        // (Sesi yazıya çevirme planlı; bkz. hafıza: ses kaydı desteği.)
        $mediaType = (string) $request->input('MediaContentType0', '');
        if ($numMedia > 0 && $mediaType !== '' && ! Str::startsWith($mediaType, 'image/') && $mediaType !== 'application/pdf') {
            return $this->twiml(Str::startsWith($mediaType, 'audio/')
                ? "🎤 Sesli mesajları henüz dinleyemiyorum. Yazıyla gönderir misin? 🙏\nÖrnek: \"Ali'ye 15 bin verdim\""
                : "Şu an yazı, fotoğraf ve PDF (dekont, fatura) okuyabiliyorum. Fotoğrafını çekip gönderir misin? 📷");
        }

        // Hızlı cevaplar (evet/iptal/numara) dışında AI çağrılacak → "yazıyor…" göster.
        $quickReply = $numMedia === 0 && ($this->isConfirm($body) || $this->isCancel($body) || ctype_digit($body));
        if ($quickReply) {
            $this->inboundKind = 'quick';
        }
        if (! $quickReply && ($body !== '' || $numMedia > 0)) {
            $this->sendTypingIndicator((string) $request->input('MessageSid', ''));
        }

        $image = $numMedia > 0 ? $this->downloadMedia($request) : null;
        if ($image !== null) {
            Cache::put($this->photoBusyKey($phone), true, now()->addMinutes(3)); // okunurken gelen foto beklemesin (bkz. kilit)
        }

        // Sabah listesine "tamam" (22.12 Ferhat, kullanıcı kararı): listede tek iş varsa o iş bitti; birden çok işse hangisi sorulur.
        if (! $pending && $image === null && $this->isConfirm($body)
            && ($items = \App\Support\DailyAgenda::answerableItems($phone)) !== null && $items->isNotEmpty()) {
            $this->inboundKind = 'reminder_ack';

            return $this->twiml($this->agendaAck($phone, $items));
        }

        // Bekleyen taslak yokken gelen "evet"/"iptal"/numara: yeni kayıt SANMA (0 ₺'lik gider açılıyordu).
        // Taslak yokken "tamam" / "evet": az önce gönderilen hatırlatma(lar) görüldü (kayıt yok). Kalan
        // hatırlatmalar iptal edilmez — olay günü yine hatırlatılır.
        if (! $pending && $image === null && $this->isConfirm($body)
            && ($seen = TurnTrace::read('Reminder::allAwaitingReply', fn () => Reminder::allAwaitingReply(Phone::normalize($phone))))->isNotEmpty()) {
            $this->inboundKind = 'reminder_ack';
            // Takip edilen işin kendi hatırlatmasına (12:00 "Nokta Kırtasiye'den çıktıları al") "tamam" = iş bitti (04.12 Ferhat: listede
            // "dünden kalan" olarak kalıyordu). Yalnız EN SON tekil hatırlatma; sabah listesine "tamam" belirsiz (birden çok iş) — kapatmaz.
            $latest = $seen->sortByDesc('last_sent_at')->first();
            if ($latest && $latest->tracked && ! $latest->morningHandled()) {
                $latest->markDone();
                foreach ($seen->where('id', '!=', $latest->id) as $other) {
                    $other->markSeen();
                }

                return $this->twiml('👍 Bitti olarak işaretledim: ' . $latest->fresh()->doneLabel());
            }
            $lines = $seen->map(function (Reminder $r) {
                $r->markSeen();

                return '• ' . $r->text . ($r->next_fire_at ? ' (yine hatırlatacağım: ' . Reminders::when($r->next_fire_at) . ')' : '');
            });

            return $this->twiml("✅ Tamam.\n" . $lines->implode("\n"));
        }

        // Az önce yazılan düzenli gider mesajına "iptal" → o gider silinir (mesaj bunu söylüyor).
        if (! $pending && $image === null && $this->isCancel($body) && ($undone = RecurringDraft::undoPosted($phone)) !== null) {
            $this->inboundKind = 'undo';

            return $this->twiml($undone);
        }

        if (! $pending && $image === null && ($this->isConfirm($body) || $this->isCancel($body) || ctype_digit($body))) {
            $this->inboundKind = 'no_draft';
            // "Tamam / ok" çoğu zaman sohbet kapanışıdır (Akkuş 17.10 22:46) — yarım kalan kayıt varsa adıyla sorulur.
            if ($this->isConfirm($body)) {
                return $this->twiml($this->ackWithoutDraft($phone));
            }

            return $this->twiml($this->isCancel($body) ? '👍 İptal edilecek bekleyen bir kayıt yok.'
                : 'Bu sayı bir şeye cevap değil gibi — ne yapmak istediğini kısaca yazar mısın?');
        }

        // Kartta olmayan malın alışı: "gider" → ürün kartı açılmaz, aynı alış gider olarak yazılır (AI'sız, kesin cevap).
        if ($pending && $image === null && $this->word($body) === 'gider' && TradeDraft::canBecomeExpense($pending->extracted)) {
            $this->inboundKind = 'quick';

            return $this->twiml($this->saveDraft($pending, $phone, TradeDraft::toExpense($pending->extracted)));
        }

        // Anlaşma: "Satış anlaşması mı yaptın, alış mı?" → "sattım" / "aldım" (AI'sız, kesin cevap; 31.10).
        if ($pending && $image === null && AgreementDraft::awaitsDirection($pending->extracted)
            && ($direction = AgreementDraft::directionAnswer($this->word($body))) !== null) {
            $this->inboundKind = 'quick';

            return $this->twiml($this->saveDraft($pending, $phone, AgreementDraft::chooseDirection($pending->extracted, $direction)));
        }

        // Satış mı alış mı belirsizdi → "sattım" / "aldım" (AI'sız, kesin cevap).
        if ($pending && $image === null && DraftGaps::needsSaleOrPurchase($pending->extracted)) {
            $kind = match ($this->word($body)) {
                'sattım', 'satış', 'sattim', 'satis', 'götürdüm', 'ona götürdüm', 'verdim', 'ona verdim', 'o bana borçlu' => ExpenseExtractor::KIND_SALE,
                'aldım', 'alış', 'aldim', 'alis', 'ondan aldım', 'o getirdi', 'ben borçluyum', 'ben ona borçluyum' => ExpenseExtractor::KIND_PURCHASE,
                default => null,
            };
            if ($kind !== null) {
                $this->inboundKind = 'quick';
                // Stoklu taslakta stoklu karşılığı; kalemler yeni yöne göre yeniden hazırlanır (alışta stoğa girer, satışta düşer).
                $trade = in_array($this->kind($pending->extracted), [ExpenseExtractor::KIND_TRADE_SALE, ExpenseExtractor::KIND_TRADE_PURCHASE], true);
                if ($trade) {
                    $kind = $kind === ExpenseExtractor::KIND_SALE ? ExpenseExtractor::KIND_TRADE_SALE : ExpenseExtractor::KIND_TRADE_PURCHASE;
                }
                $data = ['kind' => $kind, 'direction_unclear' => false, 'question' => null] + $pending->extracted;
                if ($trade) {
                    $data = TradeDraft::route($data);
                }

                return $this->twiml($this->saveDraft($pending, $phone, $data));
            }
        }

        // Okunamayan yer → "not": olduğu gibi anlaşmanın notuna, kart onaya gelir (AI'sız; kullanıcı 22.10).
        if ($pending && $image === null && AgreementDraft::handles($pending->extracted) && ! empty($pending->extracted['unreadable'])
            && in_array($this->word($body), AgreementDraft::NOTE_WORDS, true)) {
            $this->inboundKind = 'quick';

            return $this->twiml($this->saveDraft($pending, $phone, AgreementDraft::noteUnreadable($pending->extracted)));
        }

        // "Bu sayfa X sözleşmesinin devamı mı? *evet* / *ayrı*" (AI emin değildi): evet → karta eklenir; ayrı → foto sıraya, kart kapanınca.
        if ($pending && $image === null && AgreementDraft::handles($pending->extracted) && ! empty($pending->extracted['page_offer'])
            && ($this->isConfirm($body) || in_array($this->word($body), ['ayrı', 'ayri', 'ayrı belge', 'değil', 'degil', 'başka'], true))) {
            $this->inboundKind = 'quick';
            $d = $pending->extracted;
            $offer = $d['page_offer'];
            unset($d['page_offer']);
            if ($this->isConfirm($body)) {
                return $this->twiml($this->pageAdded($pending, $phone, AgreementDraft::appendPage($d, $offer['data'])));
            }
            $pending->update(['extracted' => $d]);
            // _separate: açık kart kapanana kadar bekler, bir daha "devamı mı" sorulmaz.
            Cache::lock($this->photoQueueKey($phone) . ':w', 5)->block(5, fn () => Cache::put($this->photoQueueKey($phone),
                [...$this->photoQueue($phone), ['_separate' => 1] + $offer['item']], now()->addDay()));

            return $this->twiml('Tamam, ayrı belge — bu kartı bitirince ona bakacağım.' . "\n\n" . $pending->summary);
        }

        // Anlaşma belgesinde okunamayan yer soruldu → "geç": önemli değil, kart onaya gelir (AI'sız).
        if ($pending && $image === null && AgreementDraft::handles($pending->extracted) && AgreementDraft::skippable($pending->extracted)
            && in_array($this->word($body), AgreementDraft::SKIP_WORDS, true)) {
            $this->inboundKind = 'quick';

            return $this->twiml($this->saveDraft($pending, $phone, AgreementDraft::skipUnreadable($pending->extracted)));
        }

        // Anlaşma: "açık anlaşma var — *1* yerine · *2* ayrı" ve "çeklerin vadesi geçmiş — *1* ödendi · *2* bekliyor" → numara (AI'sız).
        // "Yerine / ayrı" sorusu yazıyla da cevaplanır ("ayrı anlaşma", "eskisinin yerine", "tamam kaydetme" — 25.10).
        $replaceText = $pending && $image === null && ! ctype_digit($body) && AgreementDraft::handles($pending->extracted)
            && AgreementDraft::awaitsReplace($pending->extracted) ? AgreementDraft::replaceTextChoice($pending->extracted, $body) : null;
        if ($pending && $image === null && ($replaceText !== null || ctype_digit($body)) && AgreementDraft::handles($pending->extracted)
            && (AgreementDraft::awaitsReplace($pending->extracted) || AgreementDraft::awaitsPastChecks($pending->extracted))) {
            $this->inboundKind = 'quick';
            $n = $replaceText ?? (int) $body;
            $chosen = AgreementDraft::awaitsReplace($pending->extracted)
                ? AgreementDraft::chooseReplace($pending->extracted, $n)
                : AgreementDraft::choosePastChecks($pending->extracted, $n);
            // Aynı anlaşma zaten kayıtlı → "Tamam, kaydetme": taslak kapanır, hiçbir şey yazılmaz.
            if (($chosen['replace_choice'] ?? null) === 'duplicate_skip') {
                $pending->update(['status' => 'cancelled']);

                return $this->twiml('👍 Tamam, kaydetmedim — bu anlaşma zaten kayıtlı.');
            }

            return $this->twiml($chosen === null ? 'Listede o numara yok. ' . AgreementDraft::question($pending->extracted)
                : $this->saveDraft($pending, $phone, $chosen));
        }

        // Anlaşma: "fark tam %20 KDV. *1* Fiyatlara KDV ekle · *2* Kalemler doğru" → numara (AI'sız).
        if ($pending && $image === null && ctype_digit($body) && AgreementDraft::handles($pending->extracted)
            && AgreementDraft::awaitsTotalChoice($pending->extracted)) {
            $this->inboundKind = 'quick';
            $chosen = AgreementDraft::chooseTotal($pending->extracted, (int) $body);

            return $this->twiml($chosen === null ? 'Listede o numara yok. ' . AgreementDraft::question($pending->extracted)
                : $this->saveDraft($pending, $phone, $chosen));
        }

        // Anlaşma: "11 çeke nasıl böleyim? *1* … *3* Eşit" → numara (AI'sız).
        if ($pending && $image === null && ctype_digit($body) && AgreementDraft::handles($pending->extracted)
            && AgreementDraft::awaitsSplit($pending->extracted)) {
            $this->inboundKind = 'quick';
            $chosen = AgreementDraft::chooseSplit($pending->extracted, (int) $body);

            return $this->twiml($chosen === null ? 'Listede o numara yok. ' . AgreementDraft::question($pending->extracted)
                : $this->saveDraft($pending, $phone, $chosen));
        }

        // Anlaşmadan teslim: "hangi anlaşma?" / fiyat farkı sorusuna numara (AI'sız).
        if ($pending && $image === null && ctype_digit($body) && AgreementDeliveryDraft::handles($pending->extracted)
            && AgreementDeliveryDraft::awaitsNumber($pending->extracted)) {
            $this->inboundKind = 'quick';
            $chosen = AgreementDeliveryDraft::choose($pending->extracted, (int) $body);
            if ($chosen === null) {
                return $this->twiml('Listede o numara yok. ' . AgreementDeliveryDraft::question($pending->extracted));
            }
            if (isset($chosen['cancel'])) {
                $pending->update(['status' => 'cancelled']);

                return $this->twiml($chosen['cancel']);
            }

            return $this->twiml($this->saveDraft($pending, $phone, $chosen));
        }
        // "Kaç m³ geldi?" → yalnız sayı: miktar (tutar sanılmasın — eski "tutarı eksik taslak" kuralı buraya gelmesin).
        if ($pending && $image === null && AgreementDeliveryDraft::handles($pending->extracted)
            && ($typed = $this->typedAmount($body)) !== null && ($filled = AgreementDeliveryDraft::fillNumber($pending->extracted, $typed,
                (bool) preg_match('/\b(bin|milyon|tl|lira)\b|₺/iu', $body))) !== null) {
            $this->inboundKind = 'quick';

            return $this->twiml($this->saveDraft($pending, $phone, $filled));
        }

        // Eşleşen çek o değilse ("başka") → eski soru: kime yazılmıştı (AI'sız).
        if ($pending && $image === null && $this->kind($pending->extracted) === self::KIND_CHECK_CLEARED
            && in_array($this->word($body), ['başka', 'baska', 'değil', 'degil', 'o değil', 'başka çek', 'baska cek'], true)) {
            $this->inboundKind = 'quick';

            return $this->twiml($this->saveDraft($pending, $phone, ['skip_check_match' => true] + (array) ($pending->extracted['check_original'] ?? [])));
        }

        // Birden çok vadesi gelen çek listelendi: numara / "hepsi" seçimi (AI'sız) → seçilen(ler) işaretlenir.
        if ($pending && $image === null && $this->kind($pending->extracted) === self::KIND_CHECK_CLEARED
            && count($ids = self::clearedIds($pending->extracted)) > 1) {
            $w = $this->word($body);
            $pick = in_array($w, ['hepsi', 'hepsini', 'tümü', 'tumu', 'hepsi tahsil edildi', 'hepsi ödendi'], true) ? $ids
                : (ctype_digit($w) && isset($ids[(int) $w - 1]) ? [$ids[(int) $w - 1]] : null);
            if ($pick !== null) {
                $this->inboundKind = 'quick';
                $pending->update(['extracted' => ['check_ids' => $pick, 'chosen' => true] + $pending->extracted]);

                return $this->twiml($this->commitThenNext($pending->fresh(), $phone));
            }
        }

        // K2: çek kime sorusuna "gider/masraf" → gider olarak kalsın (AI'sız).
        if ($pending && $image === null && ! empty($pending->extracted['check_payment'])
            && in_array($this->word($body), ['gider', 'masraf', 'gider yaz', 'masraf yaz'], true)) {
            $this->inboundKind = 'quick';
            $data = ['kind' => ExpenseExtractor::KIND_EXPENSE, 'check_payment' => false, 'check_answered' => true, 'question' => null] + $pending->extracted;

            return $this->twiml($this->saveDraft($pending, $phone, $data));
        }

        // Fiş: "ödedim" / "veresiye" (soru ya da alışkanlıkla yazılanı değiştirme) — AI'sız, kesin cevap.
        if ($pending && $image === null && ! empty($pending->extracted['from_document'])
            && in_array($this->kind($pending->extracted), [ExpenseExtractor::KIND_PURCHASE, ExpenseExtractor::KIND_EXPENSE], true)) {
            $w = $this->word($body);
            $paid = in_array($w, self::PAID_WORDS, true) ? true : (in_array($w, self::UNPAID_WORDS, true) ? false : null);
            if ($paid !== null) {
                $this->inboundKind = 'quick';
                $data = ['paid' => $paid, 'paid_from_habit' => false] + $pending->extracted;

                return $this->twiml($this->saveDraft($pending, $phone, $data));
            }
        }

        // Eşleşen cari ile yazılan ad farklıydı, "aynı kişi mi?" → "yeni": yazılan adla yeni cari (AI'sız, kesin cevap).
        if ($pending && $image === null && (! empty($pending->extracted['party_check']) || ! empty($pending->extracted['document_name']))
            && in_array($this->word($body), ['yeni', 'yeni cari', 'yeni kişi', 'farklı', 'farklı kişi', 'başka', 'başka kişi', 'başka biri',
                'aynı değil', 'değil', 'o değil', 'o degil', 'aynı kişi değil'], true)) {
            $this->inboundKind = 'quick';
            $data = $pending->extracted;
            $data['party_name'] = $data['party_said'];
            $data['party_id'] = Party::where('name', $data['party_said'])->value('id'); // aynı adla açılmış cari varsa o
            $data['party_said'] = null;

            return $this->twiml($this->saveDraft($pending, $phone, $data));
        }

        // Stok kartı "17 mi olsun, 5 + 17 = 22 mi?" → yalnız sayı cevabı (AI'sız; tutar sanılmasın).
        if ($pending && $image === null && $this->kind($pending->extracted) === ExpenseExtractor::KIND_STOCK_UPDATE
            && ($answered = \App\Services\Whatsapp\StockCard::answer($pending->extracted, $body)) !== null) {
            $this->inboundKind = 'quick';

            return $this->twiml($this->saveDraft($pending, $phone, ['question' => null] + $answered));
        }

        // Çift ödeme sorusunun cevabı (*1* aynı / *2* yeni, ya da kelimeyle) — AI'a gitmez; "evet" yine soruyu (kısaltarak) sorar (commitThenNext).
        if ($pending && $image === null && ! empty($pending->extracted['dup_asked'])) {
            $w = $this->word($body);
            if (in_array($w, ['2', 'yeni', 'yeni ödeme', 'yeni tahsilat', 'ayrı', 'ayri', 'farklı', 'farkli', 'başka', 'baska', 'ayrı ödeme'], true)) {
                $this->inboundKind = 'quick';
                $pending->update(['extracted' => ['dup_new' => true] + $pending->extracted]);

                return $this->twiml($this->commitThenNext($pending->fresh(), $phone));
            }
            if (in_array($w, ['1', 'aynı', 'ayni', 'aynısı', 'aynisi', 'aynı ödeme', 'aynı tahsilat', 'aynı kayıt', 'o', 'zaten yazılı', 'zaten var'], true)) {
                $this->inboundKind = 'quick';
                $pending->update(['status' => 'cancelled']);

                return $this->twiml('👍 Tamam, tekrar yazmadım — önceki kayıt duruyor.' . self::leftoverNextItem($pending));
            }
        }

        // Sohbet asistanı (deneme, ayarla açılır): yazılı mesajlar konuşmayı gören asistana gider.
        // Kesin cevaplar (evet / iptal / numara) eskisi gibi kodda kalır — onu AI'a sormaya gerek yok.
        if (ChatAssistant::enabled() && $image === null && $body !== ''
            && ! ($pending && ($this->isConfirm($body) || $this->isCancel($body) || ctype_digit($body)
                || (WorkChoice::shown($pending->extracted) && WorkChoice::match($pending->extracted, $body) !== null)
                // "Hangisi için?" yazıyla ("demir için", "anlaşmasından düş") kodda — AI'a gidince soru tekrarlanıyordu (eval 30.10, Sonnet).
                || (PaymentAgreementChoice::shown($pending->extracted) && PaymentAgreementChoice::match($pending->extracted, $body) !== null)
                // Stok sorusu cevabı ("1 20 çuval", "20 çuval") kodda — AI'a gidince soru tekrarlanıyordu (eval 21.10, Sonnet).
                || (StockChoice::shown($pending->extracted) && StockChoice::answer($pending->extracted, $body) !== null)))) {
            return $this->twiml($this->chatTurn($pending, $phone, $body));
        }

        if ($pending) {
            if ($this->isConfirm($body)) {
                return $this->twiml($this->commitThenNext($pending, $phone));
            }
            if ($this->isCancel($body)) {
                $pending->update(['status' => 'cancelled']);

                return $this->twiml('İptal edildi. ✖️' . self::leftoverNextItem($pending));
            }

            // Alacak/borç kaydı, yön belirsiz → "o bana" / "ben ona".
            if ($this->needsDebtSide($pending->extracted)) {
                $side = match ($this->word($body)) {
                    'o bana', 'bana', 'o bana borçlu', 'o borçlu', 'alacak', 'alacağım' => 'receivable',
                    'ben ona', 'ona', 'ben ona borçluyum', 'ben borçluyum', 'borç', 'borcum' => 'payable',
                    default => null,
                };
                if ($side !== null) {
                    $data = $pending->extracted;
                    $data['debt_side'] = $side;
                    $data['question'] = null; // AI'ın "kim kime borçlu?" sorusu cevaplandı

                    return $this->twiml($this->saveDraft($pending, $phone, $data));
                }
                if ($this->isConfirm($body)) {
                    return $this->twiml('Önce yönü yaz: *o bana* (o sana borçlu) ya da *ben ona* (sen ona borçlusun).');
                }
            }

            // Borç ödemesi eşleşmesi yanlış → "yeni": ayrı bir gider olarak yaz.
            if (! empty($pending->extracted['settles_expense_id'])
                && in_array($this->word($body), ['yeni', 'ayrı', 'ayri', 'yeni gider', 'ayrı gider'], true)) {
                $data = $pending->extracted;
                // Açıklama eşleşen borçtan kopyalandıysa ("Ev kira ödemesi") yeni gidere taşınmasın → kategori adı.
                $matched = Expense::find($data['settles_expense_id']);
                if ($matched && trim((string) $data['description']) === trim((string) $matched->description)) {
                    $category = ! empty($data['category_id']) ? ExpenseCategory::find($data['category_id'])?->name : null;
                    $data['description'] = $category ?? ($data['category_name'] ?? 'Gider');
                }
                $data['settles_expense_id'] = null;

                return $this->twiml($this->saveDraft($pending, $phone, $data));
            }

            // Yeni personel "bu ay için ne yapayım?" (plan v4) — tutarsız taslak 'tek sayı = tutar' kuralından ÖNCE: 1 yazma · 2 N günlük · 3 tam maaş.
            if (EmployeeDraft::firstChoiceShown($pending->extracted) && ctype_digit($body)) {
                $data = EmployeeDraft::chooseFirst($pending->extracted, (int) $body);
                TurnTrace::note('choice', 'first_salary:' . $body);
                if ($data !== null) {
                    $this->inboundKind = 'quick';

                    return $this->twiml($this->saveDraft($pending, $phone, $data));
                }

                return $this->twiml('Listede o numara yok. 1, 2 ya da 3 yaz.');
            }

            // Tutarı eksik taslak ("Kira" → "Kira tutarı ne kadar?") + sadece sayı ("20000", "20.000 tl")
            // → tutar budur. Eskiden soruyu sorup taslak açmıyor, cevaba "onay bekleyen kayıt yok" diyordu.
            $typedAmount = $this->typedAmount($body);
            // Anlaşma / anlaşmadan teslim tutarsız olabilir (fiyat listesi) — numara orada proje menüsü cevabı.
            if ($typedAmount !== null && (float) ($pending->extracted['amount'] ?? 0) <= 0
                && ! in_array($this->kind($pending->extracted), [ExpenseExtractor::KIND_REMINDER, ExpenseExtractor::KIND_AGREEMENT,
                    ExpenseExtractor::KIND_AGREEMENT_DELIVERY], true)) {
                $data = $pending->extracted;
                $data['amount'] = $typedAmount;
                $data['question'] = null;

                return $this->twiml($this->saveDraft($pending, $phone, $data));
            }

            // Sözleşmeli cariye ödeme, birden fazla aktif sözleşme → hangisi?
            if ($this->needsContractChoice($pending->extracted) && ctype_digit($body)) {
                $contract = $this->activeContracts($this->existingParty($pending->extracted))->get((int) $body - 1);
                if (! $contract) {
                    return $this->twiml('Listede o numara yok. Sözleşme numarasını yaz.');
                }
                $data = $pending->extracted;
                $data['contract_id'] = $contract->id;

                return $this->twiml($this->saveDraft($pending, $phone, $data));
            }

            // Numaralı iş durumu sorusu ("*1* Mal geldi · *2* Bağlantı / peşin · *3* Eski borcu ödedim") → seçim kayda çevrilir. Eski
            // "*1* iş/mal aldım, *2* avans" menüsünden ÖNCE (yoksa "2" orada yakalanıp kayıt yarım kalıyordu).
            // Çek okunamadı / tekrar çek / vade yok: numara bu sorunun cevabı değil (21.10: "2" iş durumu sanıldı, çeksiz kaydetti).
            if (in_array($pending->extracted['check_choice'] ?? null, ['unread', 'dup', 'due', 'direction'], true) && ctype_digit($body)) {
                return $this->twiml('❓ ' . CheckSplit::question($pending->extracted) . "\nVazgeçmek için *iptal*.");
            }
            // Çek bölme / toplam sorusu ("*1* 10 × 100.000 + son çek 187.000 · …") → kod çekleri yazar.
            if (ctype_digit($body) && CheckSplit::shown($pending->extracted)) {
                $data = CheckSplit::choose($pending->extracted, (int) $body);
                TurnTrace::note('choice', 'check_split:' . $body);
                if ($data !== null) {
                    $this->inboundKind = 'quick';

                    return $this->twiml($this->saveDraft($pending, $phone, $data));
                }

                return $this->twiml('Listede o numara yok. ' . CheckSplit::question($pending->extracted));
            }

            // Müşteriden alış mı, müşteri adına ödeme mi? ("*1* onun adına ödedim · *2* ondan aldım") — Yıldız 22.10.
            if (ctype_digit($body) && OnBehalfChoice::shown($pending->extracted)) {
                $data = OnBehalfChoice::choose($pending->extracted, (int) $body);
                TurnTrace::note('choice', 'on_behalf:' . $body);
                if ($data !== null) {
                    $this->inboundKind = 'quick';

                    return $this->twiml($this->saveDraft($pending, $phone, $data));
                }

                return $this->twiml('Listede o numara yok. ' . OnBehalfChoice::question($pending->extracted));
            }

            // Stok sorusu ("*1* Geldi — kaç? · *2* tedarikçide · *0* stok tutmuyorum"): "1 20 çuval", "20 çuval", "2", "0".
            if (StockChoice::shown($pending->extracted) && ($res = StockChoice::answer($pending->extracted, $body)) !== null) {
                TurnTrace::note('choice', 'stock:' . $body);
                if (isset($res['ask'])) {
                    $data = $pending->extracted;
                    $data['stock_need_qty'] = str_starts_with($res['ask'], 'Kaç');
                    $pending->update(['extracted' => $data]);

                    return $this->twiml('❓ ' . $res['ask'] . "\nVazgeçmek için *iptal*.");
                }
                $this->inboundKind = 'quick';

                return $this->twiml($this->saveDraft($pending, $phone, $res['data']));
            }

            // "Hangisi için?" — anlaşması olan cariye ödeme / tahsilat (26.10): numara ya da yazıyla ("demir için", "diğer").
            if (PaymentAgreementChoice::shown($pending->extracted)
                && (ctype_digit($body) || ($typedAgreement = PaymentAgreementChoice::match($pending->extracted, $body)) !== null)) {
                $data = PaymentAgreementChoice::choose($pending->extracted, ctype_digit($body) ? (int) $body : $typedAgreement);
                TurnTrace::note('choice', 'agreement:' . $body);
                if ($data !== null) {
                    $this->inboundKind = 'quick';

                    return $this->twiml($this->saveDraft($pending, $phone, $data));
                }

                return $this->twiml('Listede o numara yok. ' . PaymentAgreementChoice::question($pending->extracted));
            }

            if (WorkChoice::shown($pending->extracted)
                && (ctype_digit($body) || ($typed = WorkChoice::match($pending->extracted, $body)) !== null)) {
                $data = WorkChoice::choose($pending->extracted, ctype_digit($body) ? (int) $body : $typed);
                TurnTrace::note('choice', 'work:' . $body);
                if ($data !== null) {
                    $this->inboundKind = 'quick';

                    return $this->twiml($this->saveDraft($pending, $phone, $data));
                }

                return $this->twiml('Listede o numara yok. ' . WorkChoice::question($pending->extracted));
            }

            // Ödeme ama carinin açık borcu yok → "Ne için verdin?" sorusu bekleniyor. Serbest cevap
            // aşağıda AI düzeltmesiyle okunur (iş yaptırdım / avans / borç verdim). 1-2 eski menü
            // cevapları hâlâ geçerli.
            if ($this->needsPaymentChoice($pending->extracted)) {
                if ($body === '1') {
                    // Yapılmış iş / gelmiş mal → peşin alış (fitToModules carili gideri alışa çevirir). Önce "ne için?" sorulur: yoksa açıklama
                    // sadece "Ali'ye ödeme" kalıyor, işin ne olduğu/kategorisi görünmüyordu. Cevap
                    // düzeltme (refine) olarak işlenir → açıklama + kategori dolar, sonra özet.
                    $data = $pending->extracted;
                    $data['kind'] = ExpenseExtractor::KIND_EXPENSE;
                    $data['paid'] = true;
                    $data = ExpenseExtractor::fitToModules($data); // carili → peşin alış
                    $pending->update(['extracted' => $data]);

                    return $this->twiml("Ne için ödedin? Kısaca yaz (ör. \"sıva işçiliği\", \"kaba inşaat\").\nAtlamak için *evet*.");
                }
                if ($body === '2') {
                    $data = $pending->extracted;
                    $data['advance'] = true;
                    $pending->update(['extracted' => $data]);

                    return $this->twiml($this->commit($pending));
                }
                if ($this->isConfirm($body)) {
                    return $this->twiml("Önce ne için verdiğini kısaca yaz (ör. \"sıva yaptırdım\", \"iş yaptıracağım, avans\", \"borç verdim\").");
                }
            }

            // Sadece sayı → proje menüsünden seçim (yalnız gider taslağında menü gösterilir). Kullanıcı tüm özeti ilk mesajda
            // zaten gördü; numara = "her şey doğru + proje bu" → direkt kaydet (tek adım).
            if (ctype_digit($body) && ProjectChoice::applies($pending->extracted) && ProjectChoice::menuShown($pending->extracted)
                && empty($pending->extracted['settles_expense_id'])) {
                $data = ProjectChoice::choose($pending->extracted, (int) $body);
                TurnTrace::note('choice', 'project:' . $body);
                if ($data !== null) {
                    TurnTrace::step('choice:project', $data);
                    $pending->update(['extracted' => $data]);

                    return $this->twiml($this->commitThenNext($pending, $phone));
                }

                return $this->twiml('Listede o numara yok. Numarayı yaz (0 = genel).');
            }

            // Metin (fotoğrafsız): önceki taslağa düzeltme mi, yoksa tamamen yeni bir kayıt mı?
            // Kararı AI verir (is_new_entry) — kurallar kırılgan. Yeni giderse eski taslağın
            // proje/cari/kategorisi SIZMASIN diye taze taslak açılır.
            if ($image === null && $body !== '') {
                try {
                    $data = $extractor->extract($body, null, $pending->extracted, null, $phone);
                } catch (\Throwable $e) {
                    Log::error('WhatsApp gider düzeltme hatası', ['msg' => $e->getMessage()]);

                    $this->inboundKind = 'error';

                    return $this->twiml('Şu an okuyamadım, birazdan tekrar dener misin? 🙏');
                }

                if (! empty($data['is_new_entry'])) {
                    // Yeni gider → SIFIRDAN çıkar: previous verilince model önceki proje/cari'yi sızdırabiliyor;
                    // temiz çıkarım için previous=null ile yeniden. Eski taslak açık kalır (yarım kayıt takibi).
                    try {
                        $data = $extractor->extract($body, null, null, ConversationContext::get($phone), $phone);
                    } catch (\Throwable $e) {
                        Log::error('WhatsApp yeni gider çıkarma hatası', ['msg' => $e->getMessage()]);

                        $this->inboundKind = 'error';

                    return $this->twiml('Şu an okuyamadım, birazdan tekrar dener misin? 🙏');
                    }

                    return $this->twiml($this->saveDraft(null, $phone, $data));
                }

                // Düzeltme/ek bilgi → mevcut taslağı güncelle. AI'ın bilmediği seçimler (sözleşme,
                // avans) aynı cari için korunur — "nakit" diye düzeltince sözleşme tekrar sorulmasın.
                if (($data['party_id'] ?? null) === ($pending->extracted['party_id'] ?? null)) {
                    $data += array_intersect_key($pending->extracted, ['contract_id' => true, 'advance' => true, 'payment_purpose' => true, 'advance_declined' => true]);
                    // Kendiliğinden seçilen cari ("son aldığın yer") başka cari söylenene kadar öyle görünür.
                    if (! empty($pending->extracted['party_auto']) && ! empty($data['party_id'])) {
                        $data['party_auto'] = true;
                    }
                }

                return $this->twiml($this->saveDraft($pending, $phone, $data));
            }

            // Açık sözleşme kartına yeni sayfa (22.10 Kamuran: 2. sayfa ödeme planıydı, ayrı okundu/kayboldu): aynı belgenin devamı mı?
            // AI karar verir: devamıysa karta eklenir, emin değilse sorulur, başka belgeyse aşağıdaki eski akış (yeni kayıt).
            if ($image !== null && AgreementDraft::handles($pending->extracted) && ! empty($pending->extracted['from_document'])
                && ! $request->input('_separate')) {
                try {
                    $page = $extractor->extract($body ?: null, $image, $pending->extracted, null, $phone);
                } catch (\Throwable $e) {
                    Log::error('WhatsApp sözleşme sayfası okunamadı', ['msg' => $e->getMessage()]);
                    $this->inboundKind = 'error';

                    return $this->twiml('Şu an okuyamadım, birazdan tekrar dener misin? 🙏');
                }
                $continues = AgreementDraft::handles($page) ? ($page['continues_agreement'] ?? null) : false;
                if ($continues === true) {
                    return $this->twiml($this->pageAdded($pending, $phone, AgreementDraft::appendPage($pending->extracted, $page)));
                }
                if ($continues === null) {
                    $pending->update(['extracted' => ['page_offer' => ['data' => $page, 'item' => $request->all()]] + $pending->extracted]);
                    $this->inboundKind = 'agreement';

                    return $this->twiml('📄 Bu sayfa *' . AgreementDraft::partyLabel($pending->extracted) . '* sözleşmesinin devamı mı? '
                        . '*evet* (karta ekleyeyim) / *ayrı* (ayrı belge)');
                }
            }

            // Tutarı beklenen taslağa belge geldi (Taner: "borcum ödendi" → tutar soruldu → dekont PDF'i): belge o kaydın tamamlayıcısı.
            // Anlaşma kartı hariç: fiyat listesinde tutar 0 — başka belge karta karışmasın (devam sayfası yukarıda).
            if ($image !== null && (float) ($pending->extracted['amount'] ?? 0) <= 0
                && ! in_array($this->kind($pending->extracted), [ExpenseExtractor::KIND_REMINDER, ExpenseExtractor::KIND_AGREEMENT], true)) {
                try {
                    $data = $extractor->extract($body ?: null, $image, $pending->extracted, null, $phone);
                    $data['from_document'] = true;
                } catch (\Throwable $e) {
                    Log::error('WhatsApp belge düzeltme hatası', ['msg' => $e->getMessage()]);
                    $this->inboundKind = 'error';

                    return $this->twiml('Şu an okuyamadım, birazdan tekrar dener misin? 🙏');
                }
                // Kod emniyetleri (borç ödendi vb.) kaydı başlatan cümleyi de görsün — belgenin kendisinde yazı yok.
                $this->inboundBody = trim((string) WhatsappMessage::where('phone', Phone::normalize($phone))->where('direction', 'in')
                    ->whereNotNull('body')->where('body', '!=', '')->where('created_at', '>=', $pending->created_at->copy()->subMinute())
                    ->orderBy('id')->value('body') . ' ' . $this->inboundBody);

                return $this->twiml($this->saveDraft($pending, $phone, $data));
            }

            // Yeni fotoğraf → yeni gider (düzeltme değil): aşağıda taze başla, eski taslak yarım kayıt olarak kalır.
        }

        // 2) Yeni gider girişi (metin ve/veya fotoğraf)
        if ($image === null && $body === '') {
            $this->inboundKind = 'guide';

            return $this->twiml($this->guideText());
        }

        // İkinci okuma: ilk okumada fotoğraftaki çekler boş geldiyse (Opus ~5'te 1, 21.10) aynı fotoğraf bu talimatla bir kez daha okunur.
        $reread = (bool) $request->attributes->get('reread');
        $text = $reread ? trim(($body ?: '') . "\n(Fotoğraftaki HER çeki `checks` alanına tek tek yaz: numara, vade yazıldığı gibi, tutar.)") : ($body ?: null);
        try {
            $data = $extractor->extract($text, $image, null, ConversationContext::get($phone), $phone);
            $data['from_document'] = $image !== null;
            // Birlikte gönderilen sayfalar (Kamuran 22.10: iki foto 1 sn arayla): ilk sayfa anlaşmaysa, okunurken sıraya giren
            // kardeş sayfalar tek okumada birlikte okunur → tek kart. Başka belgeyse sıraya geri (eskisi gibi tek tek).
            if ($image !== null && ! $reread && AgreementDraft::handles($data) && ($siblings = $this->awaitSiblingPhotos($request, $phone)) !== []) {
                $data = $this->readPagesTogether($extractor, $text, $image, $siblings, $phone) ?? $data;
            }
        } catch (\Throwable $e) {
            Log::error('WhatsApp gider çıkarma hatası', ['msg' => $e->getMessage()]);
            $this->inboundKind = 'error';

            return $this->twiml('Şu an okuyamadım, birazdan tekrar dener misin? 🙏');
        }

        $out = $this->saveDraft(null, $phone, $data, $numMedia > 0 ? (string) $request->input('MediaUrl0') : null);
        if ($image !== null && ! $reread && ($open = WhatsappPendingExpense::where('phone', $phone)->where('status', 'awaiting_confirmation')
            ->latest('id')->first()) && ($open->extracted['check_choice'] ?? null) === 'unread' && $open->created_at->gte(now()->subMinutes(2))) {
            $open->update(['status' => 'superseded']);
            $this->enqueuePhoto($request, $phone, reread: true);
            $this->scheduleDrain($phone);
            Log::info('WhatsApp çekler okunamadı — fotoğraf ikinci kez okunacak');

            return $this->twiml('🔎 Çeklere bir daha bakıyorum…');
        }

        return $this->twiml($out);
    }

    /**
     * Kaydet; aynı mesajda başka kalem kaldıysa ("5400 parça, 10.000 işçilik") sıradakini hemen öner
     * (Oktay, 11 Ekim: ikinci kalem kayboluyordu, ayrıca yazmak zorunda kaldı).
     */
    private function commitThenNext(WhatsappPendingExpense $pending, string $phone): string|array
    {
        // "Bu para Asansör Osman'a mı gitti, yoksa ayrı gider mi?" → *evet* = o cariye ödeme; gider yazılmaz (30.10).
        if (! empty($pending->extracted['ask_party_id']) && $this->kind($pending->extracted) === ExpenseExtractor::KIND_EXPENSE) {
            return $this->saveDraft($pending, $phone, ExpenseExtractor::payToAskedParty($pending->extracted));
        }
        // Önce anla: "Sinan Sele mi?" sorusuna "evet" = kişi teyidi (kayıt onayı değil) → kişi netleşir, tam özet onaya gelir.
        if (! empty($pending->extracted['party_asked']) && empty($pending->extracted['party_confirmed'])
            && (int) $pending->extracted['party_asked'] === (int) ($pending->extracted['party_id'] ?? 0)) {
            return $this->saveDraft($pending, $phone, ['party_confirmed' => true, 'question' => null] + $pending->extracted);
        }
        // Önce anla: cevaplanmamış soru varken "evet" kaydetmez — soru tekrar (tahmin yok). Tutar ve çapraz kontrol sorusu da.
        // Süzgeç sorusuna "evet" (çoğu zaman "A mı B mi?" sorusuna verilen doğal cevap): aynı soru TEKRARLANMAZ — kayıt kartı gösterilir,
        // kullanıcı gördüğünü onaylar ya da düzeltir (19.10 Yeni Yapı: aynı soru üç tur döndü).
        if (! empty($pending->extracted['cross_question']) && ($pending->extracted['scale_question'] ?? null) === null) {
            return $this->saveDraft($pending, $phone, ['cross_question' => null, 'question' => null] + $pending->extracted);
        }
        if (($ask = ($pending->extracted['scale_question'] ?? null)
            ?? CheckSplit::question($pending->extracted)
            ?? (WorkChoice::shown($pending->extracted) ? ($pending->extracted['question'] ?? null) : null)
            ?? Understanding::gap($pending->extracted)) !== null) {
            return '❓ ' . $ask . "\nCevabını yaz; vazgeçmek için *iptal*.";
        }
        // K8: hatırlatılmış ve AI'ın şüphe sorusu cevaplanmamış taslak tek "evet"le kaydolmaz — önce soru.
        if ($pending->follow_ups > 0 && ($gap = DraftFollowUp::gap($pending))['code'] === DraftGaps::DETAIL
            && trim((string) ($pending->extracted['question'] ?? '')) !== '') {
            return $gap['ask'] . "\nGerek yoksa *iptal* yaz.";
        }
        // Aynı kişiye aynı tutarda ödeme/tahsilat yakın günde zaten var: düz "evet" yetmez — *yeni* / *aynı* (29.10, firma 7
        // Düzgün Yıldırım 300.000 iki kez: uyarı vardı, "evet" geçti). Cevap kontrolcüde (dup_asked).
        if (empty($pending->extracted['dup_new']) && ($day = DraftWarnings::moneyDuplicateDay($pending->extracted)) !== null) {
            $tries = (int) ($pending->extracted['dup_tries'] ?? 0) + 1;
            $pending->update(['extracted' => ['dup_asked' => true, 'dup_tries' => $tries] + $pending->extracted]);

            return self::duplicateQuestion($pending->extracted, $day, $tries);
        }
        $done = $this->commit($pending);
        $next = $pending->extracted['next_items'] ?? null;
        if (TurnTrace::read('commitThenNext.status', fn () => $pending->fresh()?->status) !== 'confirmed') {
            return $done;
        }
        // Kayıttan sonra kalıcı bilgi önerisi (Faz 2): "🧠 Bir de şunu hatırlayayım mı?" — sıradaki kalem yoksa.
        $suggest = $pending->extracted['memory_suggestion'] ?? null;
        if (! $next && is_array($suggest) && ! empty($suggest['fact'])) {
            $memory = ['kind' => ExpenseExtractor::KIND_REMEMBER, 'memory_kind' => $suggest['kind'] ?? 'note',
                'memory_subject' => $suggest['subject'] ?? null, 'memory_fact' => $suggest['fact'],
                'party_id' => $pending->extracted['party_id'] ?? null, 'memory_source' => $this->inboundBody, 'amount' => 0];
            if (MemoryDraft::blocker($memory, $phone) === null) {
                $summary = MemoryDraft::summary($memory, $phone);
                WhatsappPendingExpense::create(['phone' => $phone, 'extracted' => $memory, 'summary' => $summary, 'status' => 'awaiting_confirmation']);

                return $done . "\n\n" . str_replace('🧠 *Hatırlayayım mı?*', '🧠 *Bir de şunu hatırlayayım mı?*', $summary) . "\n*evet* / *iptal*";
            }
        }
        if (! ChatAssistant::enabled() || ! $next) {
            return $this->withLeftover($done, $phone, $pending->id);
        }

        // Sıradaki kalem asıl mesajla işlenir (review 8b: emniyetler "evet"e bakıyordu) ve kontroller atlanmaz: süre yetmezse
        // kalem arka planda hazırlanır, ayrı mesajla gelir.
        $source = (string) ($pending->extracted['source_text'] ?? '');
        $deferNext = function () use ($done, $next, $source) {
            $this->deferredTurn = ['pending_id' => null, 'body' => 'Sıradaki kalem: ' . $next, 'source' => $source];

            return $done . "\n\n➡️ Sıradaki kalemi (" . ExpenseExtractor::nextItemsLabel($next) . ') hazırlıyorum…';
        };
        if (ChatAssistant::$deadline !== null && ChatAssistant::$deadline - microtime(true) < 8) {
            return $deferNext();
        }
        try {
            $result = app(ChatAssistant::class)->respond($phone, 'Sıradaki kalem: ' . $next, null);
        } catch (DeferTurn) {
            return $deferNext();
        } catch (\Throwable $e) {
            Log::warning('WhatsApp sıradaki kalem önerilemedi', ['msg' => $e->getMessage()]);

            return $done . "\n\nAynı mesajdaki diğer kalemi (" . ExpenseExtractor::nextItemsLabel($next) . ') ayrıca yazar mısın?';
        }
        if ($result['type'] !== 'entry') {
            // Sıradaki kalem sessizce düşmesin (Oktay 19.10: "Ekle" → düzenli gider kuruldu, 18 Ekim kalemi boş cevapla kayboldu).
            $text = $result['type'] === 'reply' ? trim((string) ($result['text'] ?? '')) : '';

            return $done . "\n\n" . ($text !== '' ? $text
                : 'Aynı mesajdaki diğer kalemi (' . ExpenseExtractor::nextItemsLabel($next) . ') ayrıca yazar mısın?');
        }
        $data = $result['data'];
        $data['is_new_entry'] = true;
        $data['source_text'] = $source !== '' ? $source : null;
        $said = $this->inboundBody;
        $this->inboundBody = $source !== '' ? $source : $said;
        $this->nextItemTurn = true;
        try {
            Understanding::$deferOnTimeout = ChatAssistant::$deadline !== null;
            $out = $this->saveDraft(null, $phone, $data);
        } catch (DeferTurn) {
            return $deferNext();
        } finally {
            Understanding::$deferOnTimeout = false;
            $this->inboundBody = $said;
            $this->nextItemTurn = false;
        }

        return is_string($out) ? $done . "\n\n➡️ *Sıradaki:*\n" . $out : $done;
    }

    /**
     * Sabah listesine "tamam": tek iş → bitti; birden çok iş → hangisi bitti sorulur (iş adıyla "bitti" yazınca ajan kapatır). Her iki
     * durumda listenin taşıdığı hatırlatmalar görüldü sayılır (eski "tamam" davranışı).
     *
     * @param  \Illuminate\Support\Collection<int, Reminder>  $items
     */
    private function agendaAck(string $phone, \Illuminate\Support\Collection $items): string
    {
        $done = $items->count() === 1 ? $items->first() : null;
        if ($done) {
            $done->markDone();
        }
        foreach (Reminder::allAwaitingReply(Phone::normalize($phone)) as $seen) {
            if (! $done || $seen->id !== $done->id) {
                $seen->markSeen();
            }
        }
        if ($done) {
            return '👍 Bitti olarak işaretledim: ' . $done->fresh()->doneLabel();
        }

        return "Hangisi bitti? Biten işi adıyla *bitti* diye yaz:\n"
            . $items->map(fn (Reminder $r) => '• ' . trim((string) preg_replace('/\s+/u', ' ', (string) $r->text)))->implode("\n");
    }

    /**
     * Bekleyen taslak yokken "tamam / ok" (kullanıcı kararı 19.10; Akkuş 17.10: açıklamaya "Tamam" → "Onay bekleyen kayıt yok
     * (taslaklar 30 dk geçerli)"). Yarım kalmış (30 dk'yı geçmiş) kayıt varsa adıyla anılıp tekrar sorulur — onay sanılıp
     * sessizce kaydedilmez de, unutulmaz da; yoksa yalnız 👍.
     */
    private function ackWithoutDraft(string $phone): string
    {
        $left = WhatsappPendingExpense::where('phone', $phone)->where('status', 'awaiting_confirmation')
            ->where('updated_at', '>=', now()->subDay())->latest('updated_at')->first();
        if (! $left) {
            return '👍';
        }
        $left->touch(); // tekrar etkin: "evet" ona gider

        return 'Az önceki *' . DraftGaps::label($left->extracted) . "* henüz kaydedilmedi. Kaydedeyim mi? *evet* / *iptal*";
    }

    /**
     * Firmanın BAŞKA numarasında son 30 dk'da onay bekleyen kasa / satış / alış / gider (Akkuş 18.10 22:46: Ergenekon numarası kasayı
     * girmiş, onay bekliyordu; Emre "Ergenekon ciro ne kadar" diye sorunca "henüz kasa yok" dendi). Yalnız bilgi; kayda dokunmaz.
     */
    private function otherPhonesPending(string $phone): string
    {
        try {
            $mine = Phone::normalize($phone);
            $rows = TurnTrace::read('otherPhonesPending', fn () => WhatsappPendingExpense::where('status', 'awaiting_confirmation')->where('updated_at', '>=', now()->subMinutes(30))
                ->latest('updated_at')->limit(10)->get())
                ->filter(fn ($p) => Phone::normalize((string) $p->phone) !== $mine && in_array($this->kind($p->extracted), [ExpenseExtractor::KIND_TRADE_SALE,
                    ExpenseExtractor::KIND_SALE, ExpenseExtractor::KIND_TRADE_PURCHASE, ExpenseExtractor::KIND_PURCHASE, ExpenseExtractor::KIND_EXPENSE], true)
                    && (float) ($p->extracted['amount'] ?? 0) > 0);
        } catch (\Throwable $e) {
            Log::warning('Diğer numaraların bekleyen kayıtları okunamadı', ['msg' => $e->getMessage()]);

            return '';
        }

        return $rows->isEmpty() ? '' : "\n\n⏳ Diğer numaradan onay bekleyen (henüz sayılmadı):\n" . $rows->map(fn ($p) => '• …'
            . mb_substr(Phone::normalize((string) $p->phone), -4) . ': ' . DraftGaps::label($p->extracted)
            . (! empty($p->extracted['project_id']) && ($b = Project::whereKey($p->extracted['project_id'])->value('name')) ? ' · ' . $b : ''))->implode("\n");
    }

    /** İlk kalem iptal edilince aynı mesajdaki sıradaki iş kaybolmasın (review 8: sessizce düşüyordu). */
    private static function leftoverNextItem(WhatsappPendingExpense $pending): string
    {
        $next = $pending->extracted['next_items'] ?? null;

        return $next ? "\n➡️ Aynı mesajda bir de şu vardı: " . ExpenseExtractor::nextItemsLabel((string) $next) . ' — kaydetmemi istersen yazman yeterli.' : '';
    }

    /** İş bitti: yarım kalan en eski kayıt varsa cevabın sonunda sorulur (Oktay "kira" yazıp onaylamadı). */
    private function withLeftover(string|array $done, string $phone, int $exceptId): string|array
    {
        if (! is_string($done)) {
            return $done;
        }
        try {
            $left = DraftFollowUp::inlineCandidate($phone, $exceptId);
            if ($left === null) {
                return $done;
            }
            DraftFollowUp::markSent($left);

            return $done . "\n\n" . DraftFollowUp::inlineText($left);
        } catch (\Throwable $e) {
            Log::warning('Yarım kayıt kontrolü yapılamadı', ['error' => $e->getMessage()]);

            return $done;
        }
    }

    /** Duyuru yalnız iş bitmişse: onay bekleyen kayıt (taslak) varken araya girmez. Hata akışı bozmaz. */
    private function announcementToSend(string $phone): ?HubAnnouncement
    {
        try {
            $busy = WhatsappPendingExpense::where('phone', $phone)
                ->where('status', 'awaiting_confirmation')
                ->where('updated_at', '>=', now()->subMinutes(30))
                ->exists();

            return $busy ? null : HubAnnouncement::pendingFor($phone);
        } catch (\Throwable $e) {
            Log::warning('Duyuru kontrolü yapılamadı', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function cancelAnnouncement(string $phone): void
    {
        try {
            HubAnnouncement::pendingFor($phone)?->update(['status' => 'cancelled']);
        } catch (\Throwable) {
            // duyuru tablosu yoksa önemli değil
        }
    }

    /** Sohbet asistanının kararını uygula: cevap / taslak öner / onayla / vazgeç. Kayıt yine commit()'te. */
    private function chatTurn(?WhatsappPendingExpense $pending, string $phone, string $body): string|array
    {
        // Kasa mesajı ("Ergenekon kasa / Nakit 5900 / Pos 21540") başka türden açık taslağın düzeltmesi DEĞİLDİR:
        // alış taslağı "Hangi şube?" diye sorarken kasa yazılınca şube cevabı sanılıp kasa kaydedilmiyordu
        // (deneme seti 16.10). AI taslaksız görür → yeni kasa; eski taslak yarım kayıt olarak açık kalır.
        if ($pending && $this->kind($pending->extracted) !== ExpenseExtractor::KIND_TRADE_SALE
            && in_array(ExpenseExtractor::KIND_TRADE_SALE, ExpenseExtractor::allowedKinds(), true)
            && ExpenseExtractor::looksLikeTill($body)) {
            $pending = null;
            $fresh = true;
        }
        // Kayıt kontrolü cevabı: bu turda açılan taslak o kontrole bağlanır (onaylanınca "Düzeltildi").
        try {
            $result = app(ChatAssistant::class)->respond($phone, $body, $pending?->extracted, $fresh ?? false);
        } catch (DeferTurn $e) {
            // early = isteği erken kapatabiliyor muyuz (LiteSpeed/FPM); yoksa "bakıyorum" iş bitince gider.
            Log::info('WhatsApp tur arka plana bırakıldı', ['why' => $e->getMessage(),
                'early' => function_exists('litespeed_finish_request') || function_exists('fastcgi_finish_request')]);
            $this->deferredTurn = ['pending_id' => $pending?->id, 'body' => $body];
            $this->inboundKind = 'deferred';

            return '🔎 Bakıyorum, birkaç saniye…';
        } catch (\Throwable $e) {
            Log::error('WhatsApp sohbet asistanı hatası', ['msg' => $e->getMessage()]);
            $this->inboundKind = 'error';

            return 'Şu an okuyamadım, birazdan tekrar dener misin? 🙏';
        }

        switch ($result['type']) {
            case 'confirm':
                $this->inboundKind = 'quick';
                if (! $pending) {
                    return $this->ackWithoutDraft($phone);
                }
                if (($result['paid'] ?? null) !== null
                    && in_array($this->kind($pending->extracted), [ExpenseExtractor::KIND_EXPENSE, ExpenseExtractor::KIND_PURCHASE], true)) {
                    $pending->update(['extracted' => ['paid' => $result['paid']] + $pending->extracted]);
                }

                return $this->commitThenNext($pending, $phone);
            case 'ask_confirm':
                // "Doğru mu?" (tutar uyarısı / kontrol sorusu) → "Doğru" teyittir (Oktay 20.10: iki kez "Dogru" yazdı, kart yeniden soruldu).
                if ($pending && ChatAssistant::affirmsCheck($body) && $this->asksDoğru($pending)) {
                    $this->inboundKind = 'quick';

                    return $this->commitThenNext($pending, $phone);
                }
                $this->inboundKind = 'chat';
                // Kontrol sorusunun cevabı ("Avanstan düşecek") onay sanılınca aynı soru kartla tekrar geliyordu (firma 7, 20.10;
                // Yeni Yapı 19.10 Boyacı Ahmet). Soru bir daha sorulmaz — kayıt kartı gösterilir, kullanıcı onaylar ya da düzeltir.
                if ($pending && ! empty($pending->extracted['cross_question'])) {
                    return $this->saveDraft($pending, $phone, ['cross_question' => null, 'question' => null] + $pending->extracted);
                }

                return $pending
                    // Kart az önce gitti — tamamı tekrar gönderilmez, tek satır (kullanıcı 20.10: "cevaplar çok uzun").
                    ? '⏳ ' . DraftGaps::label($pending->extracted) . "\nKaydedeyim mi? *evet* yaz; değiştireceğin bir şey varsa onu yaz."
                    : $this->ackWithoutDraft($phone);
            case 'undo':
                $this->inboundKind = 'undo';

                return $this->undoDraft($pending, $phone, $result['replacement'] ?? null, $result['find'] ?? null);
            case 'return':
                $this->inboundKind = 'return';

                return ReturnDraft::propose($pending, $phone, $result['find'] ?? []);
            case 'cancel':
                $this->inboundKind = 'quick';
                $pending?->update(['status' => 'cancelled']);

                return $pending ? 'İptal edildi. ✖️' . self::leftoverNextItem($pending) : 'Tamam.';
            case 'entry':
                $data = $result['data'];
                if ($pending && ! empty($data['is_new_entry'])) {
                    $pending = null; // eski taslak açık kalır — iş bitince "yarım kalan var" diye sorulur
                }
                if ($pending && ($data['party_id'] ?? null) === ($pending->extracted['party_id'] ?? null)) {
                    $data += array_intersect_key($pending->extracted, ['contract_id' => true, 'advance' => true, 'payment_purpose' => true, 'advance_declined' => true]);
                    // Kendiliğinden seçilen cari ("son aldığın yer") başka cari söylenene kadar öyle görünür.
                    if (! empty($pending->extracted['party_auto']) && ! empty($data['party_id'])) {
                        $data['party_auto'] = true;
                    }
                }
                // Önce anla: belgeden okunan çekler soru-cevap turunda kaybolmasın.
                if ($pending && empty($data['checks']) && empty($data['check_plan']) && ! empty($pending->extracted['checks'])) {
                    $data['checks'] = $pending->extracted['checks'];
                    $data['check_plan'] = $pending->extracted['check_plan'] ?? null;
                }
                if ($pending && empty($data['check_plan']) && empty($data['checks']) && ! empty($pending->extracted['check_plan'])) {
                    $data['check_plan'] = $pending->extracted['check_plan']; // bölme sorusu cevaplanmadan başka soru turu
                }
                // Düzeltmede sıradaki kalem unutulmasın (Recep takası: peynir satışı düzeltme turunda kayboldu).
                if ($pending && empty($data['next_items']) && ! empty($pending->extracted['next_items'])) {
                    $data['next_items'] = $pending->extracted['next_items'];
                }
                // K4 kasa mesajındaki ayrı gider soru-cevap turunda kaybolmasın (Akkuş 03.11: "Ödeme" cevabıyla gider düştü, AI onu
                // "Sırada: 1400 TL gider" yaptı). Gider zaten kayıtta; aynı gider sıraya ikinci kez girmez.
                if ($pending && ($data['kind'] ?? null) === ExpenseExtractor::KIND_TRADE_SALE && empty($data['extra_expense'])
                    && (float) ($pending->extracted['extra_expense']['amount'] ?? 0) > 0) {
                    $data['extra_expense'] = $pending->extracted['extra_expense'];
                    if (! empty($data['next_items']) && preg_match('/gider|masraf/u', mb_strtolower((string) $data['next_items']))) {
                        $data['next_items'] = null;
                    }
                }
                // Süzgeç / ikinci göz için senkron süre yetmezse tur arka plana (DeferTurn) — kontrol atlanmaz (17.10).
                try {
                    Understanding::$deferOnTimeout = ChatAssistant::$deadline !== null;
                    $out = $this->saveDraft($pending, $phone, $data);
                } catch (DeferTurn $e) {
                    Log::info('WhatsApp tur arka plana bırakıldı', ['why' => $e->getMessage()]);
                    $this->deferredTurn = ['pending_id' => $pending?->id, 'body' => $body];
                    $this->inboundKind = 'deferred';

                    return '🔎 Bakıyorum, birkaç saniye…';
                } finally {
                    Understanding::$deferOnTimeout = false;
                }
                // Doğal konuşmada AI'ın ayrı ön metni tekrar olur — özet zaten konuşur gibi.
                $said = NaturalVoice::enabled() ? '' : trim((string) ($result['text'] ?? ''));

                return $said !== '' && is_string($out) ? $said . "\n\n" . $out : $out;
            default:
                $this->inboundKind = 'chat';

                return $result['text'] . $this->otherPhonesPending($phone);
        }
    }

    /**
     * Taslağı kaydet/güncelle ve müteahhide gidecek metni döndür.
     * Bakiye sorusu taslak açmaz — direkt cevaplanır.
     */
    /** Kişisiz "çek ödendi" → bekleyen verilmiş çekle eşleşti (kodda kalan taslak türü; AI üretmez). */
    private const KIND_CHECK_CLEARED = 'check_cleared';

    /** Bu mesaj geldiğinde açık (onay bekleyen) taslak — soru cevabının altında hatırlatılır (K7). */
    private ?WhatsappPendingExpense $openDraft = null;

    /** Kayıt açmayan soru türleri: cevap verilir, bekleyen taslak varsa altına "onay bekliyor" eklenir. */
    private const ANSWER_KINDS = [ExpenseExtractor::KIND_BALANCE_QUERY, ExpenseExtractor::KIND_TOTALS_QUERY,
        ExpenseExtractor::KIND_STATEMENT, ExpenseExtractor::KIND_EXPENSE_SUMMARY, ExpenseExtractor::KIND_AGENDA,
        ExpenseExtractor::KIND_PARTY_LIST, ExpenseExtractor::KIND_MONTH_RESULT, ExpenseExtractor::KIND_STOCK_QUERY,
        ExpenseExtractor::KIND_MEMORY_LIST, ExpenseExtractor::KIND_RECURRING_LIST];

    /**
     * Akkuş 15.10 22:13: kasa onay beklerken "toplam ciro?" soruldu, cevap bekleyen 51.517'yi anmadı (dahil sandı).
     * Soru cevabının sonuna "⏳ … onay bekliyor — kaydedeyim mi?" eklenir; taslak açık kalır, *evet* ona gider.
     */
    /** Hızlı kayıt sırasında commitThenNext → saveDraft → fastSave döngüsü olmasın. */
    private bool $fastSaving = false;

    private const CONFIRM_FOOTER = 'Kaydedeyim mi? *evet*';

    /**
     * Hızlı kayıt (modül fast_save, kullanıcı 20.10: "başka soru yoksa özeti gösterip kaydetsin, yanlışlık varsa düzelt desin —
     * pratik tak tak"): kart onaya hazırsa ve kartta soru (❓), uyarı (⚠️), kişi teyidi, proje menüsü YOKSA beklemeden kaydeder.
     * Tutar sınırı yok (kullanıcı kararı); büyük tutarda "Yazıyla" satırı kartta kalır. Geri alma / düzeltme son kayıt üzerinde.
     */
    private function fastSave(string|array $out, string $phone): string|array
    {
        if (! is_string($out) || $this->fastSaving || ! \App\Support\Features::fastSave() || ! ChatAssistant::enabled()
            || in_array($this->inboundKind, self::ANSWER_KINDS, true) || ! str_ends_with(rtrim($out), self::CONFIRM_FOOTER)
            || str_contains($out, '❓') || str_contains($out, '⚠️')) {
            return $out;
        }
        $draft = TurnTrace::read('fastSave.draft', fn () => WhatsappPendingExpense::where('phone', $phone)->where('status', 'awaiting_confirmation')->latest('updated_at')->first());
        if (! $draft || trim((string) $draft->summary) === '' || ! str_contains($out, trim((string) $draft->summary))
            || DraftGaps::reason($draft->extracted)['code'] !== DraftGaps::CONFIRM || ! empty($draft->extracted['party_check'])
            || ProjectChoice::menuShown($draft->extracted)) {
            return $out;
        }
        $this->fastSaving = true;
        TurnTrace::note('fast_save', $draft->id);
        try {
            $done = $this->commitThenNext($draft, $phone);
        } finally {
            $this->fastSaving = false;
        }
        if (! is_string($done) || TurnTrace::read('fastSave.status', fn () => $draft->fresh()?->status) !== 'confirmed') {
            return $done;
        }
        $card = rtrim(mb_substr(rtrim($out), 0, mb_strlen(rtrim($out)) - mb_strlen(self::CONFIRM_FOOTER)));
        $rest = trim((string) preg_replace('/^✅[^\n]*\n?/u', '', $done)); // "✅ Kaydedildi. X: bakiye" kartta zaten var

        return "✅ *Kaydedildi*\n" . $card . ($rest !== '' ? "\n\n" . $rest : '') . "\n\nYanlışsa düzeltmeyi yaz ya da *geri al*.";
    }

    /** Gelen mesajda projenin adı geçiyor mu (en az 4 harfli bir kelimesi — "Fatih'e" ↔ "Deneme Fatih"). */
    private function mentionsProject(int $projectId): bool
    {
        $name = (string) TurnTrace::read('mentionsProject', fn () => Project::whereKey($projectId)->value('name'), ['project_id' => $projectId]);
        $said = PartyNameCheck::words($this->inboundBody);
        foreach (PartyNameCheck::words($name) as $w) {
            if (mb_strlen($w) >= 4 && collect($said)->contains(fn ($s) => str_starts_with($s, $w) || str_starts_with($w, $s) && mb_strlen($s) >= 4)) {
                return true;
            }
        }

        return false;
    }

    /** Bu numarada soru soran (cevap bekleyen) bir taslak var mı. */
    private function draftAsking(string $phone): bool
    {
        $draft = WhatsappPendingExpense::where('phone', $phone)->where('status', 'awaiting_confirmation')->latest('updated_at')->first();

        return $draft !== null && ! empty($draft->extracted['question']);
    }

    private function saveDraft(?WhatsappPendingExpense $pending, string $phone, array $data, ?string $mediaUrl = null): string|array
    {
        // Teşhis: bu taslak hangi satırdan geldi (numaralı seçim, kısa cevap, asistan…), önceki taslak, gelen veri.
        if (TurnTrace::active()) {
            TurnTrace::note('saveDraft.from', 'WhatsappWebhookController:' . (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line'] ?? '?'));
            if ($pending) {
                TurnTrace::step('baseline:pending_before', $pending->extracted);
            }
        }
        $out = $this->saveDraftInner($pending, $phone, TurnTrace::step('saveDraft.input', $data), $mediaUrl);
        // Faz 4: çift kayıt / olağandışı tutar uyarısı — özete ⚠️ satırı (kayıt yine onayla; engellemez).
        if (is_string($out) && ! in_array($this->inboundKind, self::ANSWER_KINDS, true)
            && ($draftNow = TurnTrace::read('saveDraft.draftNow', fn () => WhatsappPendingExpense::where('phone', $phone)->where('status', 'awaiting_confirmation')->latest('updated_at')->first()))
            && trim((string) $draftNow->summary) !== '' && str_contains($out, trim((string) $draftNow->summary))
            && ($warnings = TurnTrace::read('DraftWarnings::for', fn () => DraftWarnings::for($draftNow->extracted)))) {
            $out = self::insertBeforeFooter($out, implode("\n", $warnings));
            TurnTrace::note('warnings', $warnings);
        }
        $out = $this->fastSave($out, $phone);
        // Doğal konuşma (modül): taslak özetini AI insan gibi yazar; rakam güvenliği tutmazsa kalıp aynen gider.
        // Anlaşma kartı hariç: numaralı seçenek + "okuyamadım" sorusu yeniden yazılınca bozuluyordu (firma 7 22.10: "çek mi, yoksa geç mi diyeyim?").
        if (is_string($out) && NaturalVoice::enabled() && ! in_array($this->inboundKind, self::ANSWER_KINDS, true)
            && ($open = TurnTrace::read('saveDraft.naturalVoiceDraft', fn () => WhatsappPendingExpense::where('phone', $phone)->where('status', 'awaiting_confirmation')->latest('updated_at')->first()))
            && ! AgreementDraft::handles($open->extracted) && ! AgreementDeliveryDraft::handles($open->extracted)
            && trim((string) $open->summary) !== '' && str_contains($out, trim((string) $open->summary))) {
            $before = $out;
            $out = NaturalVoice::render($out, $this->inboundBody, (float) ($open->extracted['amount'] ?? 0) ?: null);
            TurnTrace::note('natural_voice', ['before' => $before, 'after' => $out]);
        }
        // Soru cevabı: firmanın başka numarasında onay bekleyen kasa/satış/gider de söylenir (Akkuş 18.10 22:46).
        if (in_array($this->inboundKind, self::ANSWER_KINDS, true) && ($others = $this->otherPhonesPending($phone)) !== '') {
            $out = is_array($out) ? [$out[0] . $others, $out[1] ?? null] : $out . $others;
        }
        $draft = TurnTrace::read('saveDraft.openDraft', fn () => $this->openDraft?->fresh());
        if (! in_array($this->inboundKind, self::ANSWER_KINDS, true) || ! $draft || $draft->status !== 'awaiting_confirmation') {
            return $out;
        }
        $note = "\n\n⏳ Onay bekleyen: *" . DraftGaps::label($draft->extracted) . "* — kaydedeyim mi? *evet* / *iptal*";
        if (is_array($out)) {
            $out[0] = (is_string($out[0] ?? null) ? $out[0] : '') . $note;

            return $out;
        }

        return $out . $note;
    }

    private function saveDraftInner(?WhatsappPendingExpense $pending, string $phone, array $data, ?string $mediaUrl = null): string|array
    {
        // Kaydı başlatan mesaj — sıradaki kalem "evet" turunda işlenirken emniyetler bunu görür (review 8b).
        $data['source_text'] = $pending?->extracted['source_text'] ?? ($data['source_text'] ?? null) ?? ($this->inboundBody !== '' ? mb_substr($this->inboundBody, 0, 1000) : null);
        // Anlaşma (sözleşme fotoğrafı / "…'ye anlaştık"): kendi yolu — alış/ödeme emniyetleri (çek bölme, iş durumu) ona uygulanmaz.
        if (AgreementDraft::handles($data)) {
            return $this->saveAgreementDraft($pending, $phone, $data);
        }
        // Yalnız para / çek verildi → anlaşmadan "iş yapıldı" yazılmaz, o carinin ödemesi olur (30.10).
        $data = TurnTrace::step('moneyOnlyDelivery', ExpenseExtractor::moneyOnlyPurchase(ExpenseExtractor::moneyOnlyDelivery($data)));
        // Yeni kuraldaki personele para → maaş ödemesi (plan v4: "maaş mı avans mı?" yok, en eski borçtan).
        $data = EmployeeDraft::fromPayment($data);
        // "Hasan'a yarın 40 bin vereceğim" + borç zaten kayıtlı → yeni borç değil, ödeme günü hatırlatması (30.10).
        if (($future = ExpenseExtractor::futurePaymentReminder($data)) !== null) {
            [$data, $note] = $future;
            $data['source_text'] = $pending?->extracted['source_text'] ?? ($this->inboundBody !== '' ? mb_substr($this->inboundBody, 0, 1000) : null);
            if (! empty($data['event_date'])) {
                return $note . "\n\n" . $this->saveReminderDraft($pending, $phone, $data);
            }
            $text = $note . "\n\n❓ " . $data['question'] . "\nVazgeçmek için *iptal*.";
            $pending
                ? $pending->update(['extracted' => $data, 'summary' => $text])
                : WhatsappPendingExpense::create(['phone' => $phone, 'extracted' => $data, 'summary' => $text, 'status' => 'awaiting_confirmation']);

            return $text;
        }
        if (AgreementDeliveryDraft::handles($data)) {
            return $this->saveAgreementDeliveryDraft($pending, $phone, $data);
        }
        if (AgreementQuery::handles($data)) {
            return AgreementQuery::answer($data); // soru — taslak yok, bekleyen kayda dokunulmaz
        }
        // Peşin ödenip gidere yazılan firma (kişisiz) düzeltme turunda kaybolmasın — "ödenmedi" denirse cariye döner.
        if ($pending && ! empty($pending->extracted['supplier_name']) && empty($data['party_id']) && empty($data['party_name'])) {
            $data['supplier_name'] = $pending->extracted['supplier_name'];
        }
        $data = TurnTrace::step('fitToModules(2)', ExpenseExtractor::fitToModules($data));
        $data = TurnTrace::step('guardUndeliveredSale', ExpenseExtractor::guardUndeliveredSale($data, $this->inboundBody));
        $data = TurnTrace::step('guardDebtRepayment', ExpenseExtractor::guardDebtRepayment($data, $this->inboundBody));
        // Sıradaki kalemde asıl mesaj yeniden okunmaz (Akkuş 03.11: "1400 TL gider" kalemi bütün kasa satışını ikinci kez kurdu).
        if (! $this->nextItemTurn) {
            $data = TurnTrace::step('guardSaleWithExpense', ExpenseExtractor::guardSaleWithExpense($data, $this->inboundBody));
        }
        $data = TurnTrace::step('guardNightTill', ExpenseExtractor::guardNightTill($data, $this->inboundBody));
        if ($pending === null) {
            $data = TurnTrace::step('guardAssumedQuantity', ExpenseExtractor::guardAssumedQuantity($data, $this->inboundBody)); // yeni kayıtta; düzeltmede miktar önceki mesajda
        }
        $data = TurnTrace::step('guardStatedQuantity', ExpenseExtractor::guardStatedQuantity($data, $this->inboundBody));
        // Kişi bizim çalışanımız mı — AI anlamdan karar verir (is_staff: personel, çoban, şoför, "maaşından"…). Düzeltme turunda korunur.
        if ($this->kind($data) === ExpenseExtractor::KIND_PAYMENT && (! empty($data['is_staff']) || ! empty($pending?->extracted['staff_hint']))) {
            $data['staff_hint'] = true;
        }
        $data = TurnTrace::step('guardSelfParty', ExpenseExtractor::guardSelfParty(TurnTrace::step('staff_hint', $data),
            TurnTrace::read('ExpenseContext::selfNames', fn () => ExpenseContext::selfNames($phone)), $this->inboundBody));
        if ($pending === null && ChatAssistant::enabled()) {
            $data = TurnTrace::step('guardSwap', ExpenseExtractor::guardSwap($data, $this->inboundBody)); // yeni kayıtta; düzeltmede AI kuralı yeterli
        }
        // Adsız usta ödemesi (30.10): işi yapan cari varsa "Bu para Osman'a mı gitti?" (kod sorar); yoksa 100 bin+ mesleğin adıyla cariye
        // ("Asansörcü" — hesap tutulur), altı gider. Bir kez sorulduysa cevap "gider"dir.
        $data = TurnTrace::step('unnamedPayeeToParty', ExpenseExtractor::unnamedPayeeToParty($data, ! empty($pending?->extracted['ask_party_id'])));
        // Tutar ikinci mesajda gelince AI kişinin yazılışını tekrarlamıyor — "aynı kişi mi?" kaybolmasın.
        if ($pending && empty($data['party_said']) && ! empty($pending->extracted['party_said'])
            && ($data['party_id'] ?? null) === ($pending->extracted['party_id'] ?? null)) {
            $data['party_said'] = $pending->extracted['party_said'];
        }
        // Düzeltme turunda AI borç ödemesi / dekont ücretini tekrarlamayabilir — aynı kişi ve tür ise korunur.
        if ($pending && ($data['party_id'] ?? null) === ($pending->extracted['party_id'] ?? null)
            && $this->kind($data) === $this->kind($pending->extracted)) {
            $data['debt_repayment'] = ! empty($data['debt_repayment']) || ! empty($pending->extracted['debt_repayment']);
            $data['bank_fee'] = $data['bank_fee'] ?? ($pending->extracted['bank_fee'] ?? null);
            $data['from_document'] = ! empty($data['from_document']) || ! empty($pending->extracted['from_document']);
        }
        $data = TurnTrace::step('applyReceiptPayment', $this->applyReceiptPayment($pending, TurnTrace::step('carry_party_said_debt_fee', $data)));
        $data = TurnTrace::step('matchOpenCheck', $this->matchOpenCheck($data));
        $data = TurnTrace::step('askCheckParty', $this->askCheckParty($data));
        if ($this->kind($data) === self::KIND_CHECK_CLEARED) {
            return $this->saveCheckClearedDraft($pending, $phone, $data);
        }
        // "📦 Ne aldın?" sorusunun cevabı ("20 çuval un") malın alındığını söyler — "mal elinize geçti mi?" diye ayrıca sorulmaz.
        if ($pending && ! empty($pending->extracted['supplier_name']) && $this->kind($data) === ExpenseExtractor::KIND_TRADE_PURCHASE) {
            $data = TurnTrace::step('supplier_answer_done', ['work_status' => Understanding::DONE, 'work_status_known' => true, 'question' => null] + $data);
        }
        // Önce anla: iş durumu sorulmuştu, AI cevabı "biliyorum"a çevirdi → cevap soruyu gerçekten cevaplıyor mu (ikinci göz)?
        // "asansör bedeli" cevap değildir — soru tekrar (tahmin yok). Yalnız kişiyle para/borç kaydında, soru-cevap anında.
        if ($pending && ($pending->extracted['work_status_known'] ?? null) === false && ! empty($pending->extracted['question'])
            && ! empty($data['work_status_known']) && Understanding::applies($data) && empty($pending->extracted['party_asked'])
            && empty($data['work_chosen']) // numaralı seçim kesin cevaptır — ikinci göz gerekmez
            && ! Understanding::answerSettles((string) ($pending->extracted['work_question'] ?? $pending->extracted['question']), $this->inboundBody)) {
            $data['work_status_known'] = false;
            $data['question'] = $pending->extracted['question'];
            $data = TurnTrace::step('answerSettles:not_answered', $data);
        }
        // "Borçtan mı, yeni iş mi?" bir kez sorulur — cevap turunda aynı kişiyse tekrar sorulmaz.
        if ($pending && ! empty($pending->extracted['debt_asked']) && ($data['party_id'] ?? null) === ($pending->extracted['party_id'] ?? null)) {
            $data['debt_asked'] = true;
        }
        // Adı birebir tutan cari varsa taslağa baştan bağlanır (kayıtta zaten ona yazılıyordu) — avans / bakiye görünsün.
        if (in_array($this->kind($data), self::PARTY_KINDS, true) && empty($data['party_id'])
            && ($same = DraftGaps::exactParty($data['party_name'] ?? null)) !== null) {
            $data['party_id'] = $same->id;
        }
        // Önce anla (16.10): AI'ın anladığı iş durumu kayda çevrilir ("başlamadı, anlaştık" → borç DEĞİL); çekler açıklamaya.
        $data = TurnTrace::step('Understanding::apply', Understanding::apply(TurnTrace::step('debt_asked+exactParty', $data)));
        // Çek bölme hesabı kodda; toplam ödemeyle tutmazsa soru (firma 7, 20.10 Yusuf Dündar 11 çek).
        $data = TurnTrace::step('CheckSplit::prepare', CheckSplit::prepare($data, $pending?->extracted, $this->inboundBody));
        if (($checks = Understanding::checksNote($data)) && ! str_contains((string) ($data['description'] ?? ''), $checks)) {
            // Düzeltmede önceki çek notu açıklamada kalmışsa yenisiyle değişir (iki liste olmasın).
            $desc = preg_replace('/\s*—\s*\d+ çek: .*$/u', '', (string) ($data['description'] ?? ''));
            $data['description'] = trim($desc . ' — ' . $checks, ' —');
        }
        // Açıklama sütunu 255; kayıtta "Avans — " gibi önek de eklenir — taşarsa kayıt sessizce düşüyordu (firma 7, 20.10).
        if (mb_strlen((string) ($data['description'] ?? '')) > 200) {
            $data['description'] = mb_strimwidth((string) $data['description'], 0, 200, '…');
        }
        if ($pending && ! empty($pending->extracted['project_choice_done']) && $this->kind($data) === $this->kind($pending->extracted)
            && empty($data['project_id']) && empty($data['project_name'])) {
            $data['project_choice_done'] = true; // "0 = genel" seçimi düzeltme turunda kaybolmasın
            $data['project_id'] = $pending->extracted['project_id'] ?? null;
        }
        // Maliyet kaydında AI'ın seçtiği proje mesajda geçmiyorsa yok sayılır (hatırlama/tahmin yok — kullanıcı 22.10); önceki turda
        // seçilen/söylenen proje korunur.
        if (ProjectChoice::alwaysAsk($data) && ! empty($data['project_id']) && empty($data['project_choice_done']) && empty($data['from_document'])
            && (int) $data['project_id'] !== (int) ($pending?->extracted['project_id'] ?? 0) && ! $this->mentionsProject((int) $data['project_id'])) {
            $data['project_id'] = null;
        }
        $data = TurnTrace::step('ProjectChoice::prepare', ProjectChoice::prepare(TurnTrace::step('checks_note+project_carry', $data), $phone));
        $data = TurnTrace::step('AdvanceOffset::apply', AdvanceOffset::apply($data, $this->inboundBody));
        $party = in_array($this->kind($data), self::PARTY_KINDS, true) ? $this->existingParty($data) : null;
        $differs = $party && PartyNameCheck::differs($party, $data['party_said'] ?? null)
            && ! MemoryDraft::isKnownAlias($party->id, $data['party_said'] ?? null); // öğretilmiş takma ad: sorma
        // Dekonttaki resmî ad carinin adını tamamen içeriyorsa ("Evrim Hazal Doğan" ⊇ "Hazal Doğan") aynı kişi: sorma,
        // yalnız bilgi olarak göster; kullanıcı "o değil" derse yeni cari (Taner, 13 Ekim).
        $documentSame = $differs && ! empty($data['from_document']) && PartyNameCheck::containedIn($party, (string) $data['party_said']);
        $data['party_check'] = $differs && ! $documentSame;
        $data['document_name'] = $documentSame ? $data['party_said'] : null;
        $this->inboundKind = $this->kind($data);
        if (! empty($data['party_id']) && TurnTrace::read('saveDraftInner.partyExists', fn () => Party::whereKey($data['party_id'])->exists(), ['party_id' => $data['party_id']])) {
            $this->touchedPartyId = (int) $data['party_id']; // bakiye / ekstre / taslak — sınırlı bağlam
        }

        // "Kirayı ödedim" → AI açık bir borçla eşleştirdiyse doğrula: borç hâlâ açık mı, tutar sığıyor mu?
        // Tutar söylenmediyse borcun tamamı; borçtan fazlaysa yeni gider sayılır (ör. yeni ayın kirası).
        if (! empty($data['settles_expense_id'])) {
            $open = $this->openExpense((int) $data['settles_expense_id']);
            if ($open && (float) ($data['amount'] ?? 0) <= 0) {
                $data['amount'] = (float) $open->amount;
                $data['question'] = null;
            }
            if (! $open || (float) $data['amount'] > (float) $open->amount + 0.01) {
                $data['settles_expense_id'] = null;
            }
        }

        // "Ali'ye 15 bin avans / borç verdim" ya da "Ne için verdin?" cevabı → masraf/avans sorusu yok.
        if ($this->kind($data) === ExpenseExtractor::KIND_PAYMENT && in_array($data['payment_purpose'] ?? null, ['advance', 'loan'], true)) {
            $data['advance'] = true;
        }

        // Önce anla (16.10): kaydı değiştirecek bir şey tahminse taslak onaya HAZIRLANMAZ — soru gider, cevap bu taslağa işlenir.
        // Kişi sorulmuştu ve cevapta aynı cari kaldıysa ("evet Sinan Sele") kişi netleşti — tekrar sorulmaz.
        if ($pending && ! empty($data['party_id']) && (int) ($pending->extracted['party_asked'] ?? 0) === (int) $data['party_id']
            && ($data['party_certain'] ?? null) !== false) {
            $data['party_confirmed'] = true;
        }
        $data['party_confirmed'] = ! empty($data['party_confirmed']) || (! empty($pending?->extracted['party_confirmed'])
            && ($pending->extracted['party_id'] ?? null) === ($data['party_id'] ?? null));
        // "Ne için?" her yeni ödemede sorulur (kullanıcı 26.10): AI amacı az önceki ödemenin NUMARALI cevabından taşıyordu (Alim Tok
        // 25.10: 1. ödemede "2" = peşin seçildi, 2. ödemede sorulmadan yine peşin yazıldı). Aynı kişiye son 6 saatte numarayla
        // cevaplanmış ödemenin aynı amacı yeni ödemede tekrar geldiyse bu mesajdan değil, öncekinden gelmiştir → amaç bilinmiyor say.
        if ($pending === null && $this->kind($data) === ExpenseExtractor::KIND_PAYMENT && ! empty($data['party_id'])
            && ($data['work_status_known'] ?? null) === true && empty($data['work_chosen']) && ! empty($data['work_status'])
            && ($prev = TurnTrace::read('carriedPurpose', fn () => WhatsappPendingExpense::where('phone', $phone)->where('status', 'confirmed')
                ->where('updated_at', '>=', now()->subHours(6))->latest('updated_at')->first()))
            && (int) ($prev->extracted['party_id'] ?? 0) === (int) $data['party_id'] && ! empty($prev->extracted['work_chosen'])
            && ($prev->extracted['work_status'] ?? null) === $data['work_status']) {
            $data = ['work_status' => null, 'work_status_known' => false, 'advance' => false,
                'payment_purpose' => in_array($data['payment_purpose'] ?? null, ['advance', 'loan'], true) ? null : ($data['payment_purpose'] ?? null)] + $data;
            TurnTrace::note('carried_purpose_dropped', $prev->id);
        }
        // AI emin değil ve önerdiği carinin adında yazılan adla ORTAK HİÇBİR kelime yok ("Ali" ↔ "Ayhan Ergül", 25.10) → öneri
        // alakasız: cari düşer (yanlışlıkla "evet" ile ona yazılmasın), yeni kişi mi diye sorulur.
        if (! empty($data['party_id']) && ($data['party_certain'] ?? null) === false && empty($data['party_confirmed'])
            && trim((string) ($data['party_said'] ?? '')) !== ''
            && ($suggested = Party::find($data['party_id'])) && ! PartyNameCheck::sharesAnyWord($suggested, $data['party_said'])
            && ! MemoryDraft::isKnownAlias($suggested->id, $data['party_said'])) {
            $said = trim((string) $data['party_said']);
            $data = ['party_id' => null, 'party_name' => null, 'party_certain' => null,
                'question' => 'Listende "' . $said . '" yok — yeni biri mi? Tam adını yazar mısın? (Listedeki birinin adıysa onu yaz.)'] + $data;
            TurnTrace::note('unrelated_party_dropped', $suggested->id);
        }
        // Yazılandan farklı tutar ("65 tl" → 65.000) sessizce geçmesin (17.10, Emre).
        $data['scale_question'] = Understanding::amountScaleQuestion(TurnTrace::step('party_check+settles+advance+confirmed', $data), $this->inboundBody);
        // Aynı soru az önce soruldu ve cevapta tutar değişmediyse ("65 TL doğru") kullanıcı teyit etti — tekrar sorulmaz.
        if ($data['scale_question'] !== null && $data['scale_question'] === ($pending?->extracted['scale_question'] ?? null)) {
            $data['scale_question'] = null;
        }
        $data = TurnTrace::step('scale_question', $data);
        // Çapraz kontrol (17.10): kaydın anlamı kullanıcının anlattığıyla çelişiyorsa ("borcum ödendi" ↔ "borçlusunuz") dur, sor.
        // Taslak başına bir kez; cevap gelince yeniden önerilen kayıt yine kontrol edilmez (döngü yok).
        // Kayıt DEĞİŞTİYSE (cevaptan sonra başka tür/tutar) yeniden süzülür; aynı kayıt bir daha sorulmaz; taslak başına en çok 2 soru.
        $crossSig = implode('|', [$data['kind'] ?? '', round((float) ($data['amount'] ?? 0)), $data['party_id'] ?? $data['party_name'] ?? '',
            $data['payment_purpose'] ?? '', var_export($data['paid'] ?? null, true)]);
        $crossDone = array_values(array_filter((array) ($pending?->extracted['cross_asked'] ?? []), 'is_string'));
        $data['cross_asked'] = $crossDone;
        // Soru kaynağı teşhis kaydına (aynı sıra, aynı değerlendirme: ölçek → çek bölme → anlama boşluğu).
        $ask = $data['scale_question'] ?? null;
        $askSource = $ask !== null ? 'scale' : null;
        if ($ask === null && ($ask = CheckSplit::question($data)) !== null) {
            $askSource = 'check_split';
        }
        if ($ask === null && ($ask = Understanding::gap($data)) !== null) {
            $askSource = 'understanding_gap';
        }
        // Taslak başına EN ÇOK BİR kez (19.10 Yeni Yapı: cevap sonrası kayıt biraz değişince yeniden süzülüp aynı soru tekrar soruldu).
        // Önceki ödemeden düşülen iş süzülmez: tek belirsizlik "ayrıca para verdin mi?" — kart bunu zaten söylüyor, ayrıca para
        // verdiyse kullanıcı yazar (firma 7, 20.10: "Asansörcü 250 binlik iş yaptı" → her seferinde "avanstan mı, ayrıca mı?").
        // Stok sorusu numarayla cevaplandıysa (1 20 çuval / 2 / 3 / 0) anlam kesin — ikinci göz yeniden sormaz (eval 21.10: "teslim
        // alırken mi ödediniz?" diye sordu, ardından gelen "evet" o soruya gitti, kayıt gidere döndü).
        if ($ask === null && $crossDone === [] && AdvanceOffset::used($data) <= 0 && empty($data['stock_choice_done'])
            && ($cross = Understanding::crossCheck($data, $this->inboundBody, $phone)) !== null) {
            $ask = $cross;
            $askSource = 'cross_check';
            $data['cross_asked'] = [...$crossDone, $crossSig];
            $data['cross_question'] = $cross;
        }
        // "Hangisi için?" cevabı aynı taslağın devamında (düzeltme, başka soru) korunur — AI yeniden okuyunca alan düşüyordu.
        if ($pending && empty($data['is_new_entry']) && ! empty($pending->extracted['agreement_choice_done'])
            && ($data['party_id'] ?? null) == ($pending->extracted['party_id'] ?? null) && ($data['kind'] ?? null) === ($pending->extracted['kind'] ?? null)) {
            $data['agreement_choice_done'] = true;
            $data['agreement_id'] = ($data['agreement_id'] ?? null) ?: ($pending->extracted['agreement_id'] ?? null);
            if (! empty($data['agreement_id'])) {
                $data = array_merge($data, ['work_chosen' => true, 'work_status_known' => null, 'debt_repayment' => false]);
            }
        }
        // Açık borcu olmayan cariye ödeme: eski serbest "Ne için verdin?" menüsü yerine aynı numaralı soru (21.10).
        // Personel ödemesi eski soruda kalır ("Maaş mı, avans mı?").
        if ($ask === null && DraftGaps::needsPaymentChoice($data) && empty($data['work_chosen']) && empty($data['party_check'])
            && ! self::isStaff($data, DraftGaps::party($data)) && WorkChoice::applies(['work_status_known' => false] + $data)) {
            $data['work_status_known'] = false;
            $data['work_loan_option'] = true;
            $ask = 'Bu ödeme ne için: iş/mal geldi mi, önceden mi ödüyorsun, yoksa eski bir borç mu?';
            $askSource = 'payment_purpose';
        }
        // Aynı taslağın devamında (kişi cevabı, düzeltme) AI malın adını bazen düşürüyor → stok sorusu kayboluyordu (eval 21.10):
        // önceki taslağın malı ve "stok sorusu cevaplandı" bilgisi korunur. Yeni kayıtta taşınmaz.
        if ($pending && empty($data['is_new_entry'])) {
            $data['goods_name'] = ($data['goods_name'] ?? null) ?: ($pending->extracted['goods_name'] ?? null);
            $data['stock_choice_done'] = ! empty($data['stock_choice_done']) || ! empty($pending->extracted['stock_choice_done']);
            $data['on_behalf_done'] = ! empty($data['on_behalf_done']) || ! empty($pending->extracted['on_behalf_done']);
        }
        // Kartı olmayan MAL (goods_name), adet yok: "Börek unu nerede? 1 geldi (kaç?) · 2 tedarikçide · [3 eski borç] · 0 stok tutmuyorum"
        // (kullanıcı 21.10 Akkuş: "burada stok sormalıydık"). Başka soru yoksa ya da tek soru iş durumuysa ("ne için?") onun YERİNE —
        // aynı şeyi soruyorlar, iki soru üst üste gelmesin.
        $data['stock_choice'] = null;
        $workAsk = $ask !== null && $ask !== ($data['scale_question'] ?? null) && $ask !== ($data['cross_question'] ?? null)
            && CheckSplit::question($data) === null && WorkChoice::applies($data);
        if (($ask === null || $workAsk) && StockChoice::applies($data)) {
            $ask = StockChoice::question($data);
            $askSource = 'stock_choice';
            $data['stock_choice'] = true;
            $workAsk = false;
        }
        // Hiç alış yapılmamış MÜŞTERİDEN alış (Yıldız 22.10: müşteri adına ruhsat ödemesi alış yazıldı): sessiz geçmez, sorulur —
        // iş durumu sorusunun yerine (ondan aldıysak iş durumu zaten "ondan aldım" cevabıyla belli).
        $data['on_behalf_choice'] = null;
        if (($ask === null || $workAsk) && empty($data['stock_choice']) && OnBehalfChoice::applies($data)) {
            $ask = OnBehalfChoice::question($data);
            $askSource = 'on_behalf_choice';
            $data['on_behalf_choice'] = true;
            $workAsk = false;
        }
        // Anlaşması olan cariye ödeme / tahsilat: "Hangisi için?" (kullanıcı 26.10: hep sorulur). İş durumu / "ne için verdin?"
        // sorusunun YERİNE — anlaşma seçilirse o sorunun cevabı belli, "Diğer" seçilirse sonraki turda eski soru gelir.
        $data['agreement_choice'] = null;
        if (($ask === null || $workAsk || $askSource === 'payment_purpose') && PaymentAgreementChoice::applies($data)) {
            $data = PaymentAgreementChoice::prepare($data);
            $ask = PaymentAgreementChoice::question($data);
            $askSource = 'agreement_choice';
            $workAsk = false;
            // Soruya verilen cevap anlaşmayı zaten gösteriyorsa ("Bu para Ali'ye mi gitti?" → "Ali ustanın anlaşmasından düş") ikinci kez sorma (30.10).
            if (! empty($pending?->extracted['question']) && ($n = PaymentAgreementChoice::match($data, $this->inboundBody)) !== null
                && ($chosen = PaymentAgreementChoice::choose($data, $n)) !== null) {
                $data = $chosen;
                $ask = null;
                $askSource = null;
            }
        }
        // İş durumu belirsizse serbest soru yerine numaralı seçenek (kullanıcı 20.10: "yazmak zor, 1 / 2 gibi olsun").
        $data['work_choice'] = null;
        if ($workAsk) {
            // AI'ın asıl sorusu ("Asansör takıldı mı, yoksa peşin mi?") saklanır: serbest cevabı ("Takılmadı") ikinci göz onunla
            // karşılaştırır — numaralı başlık ("— ne için?") cevabı anlamsız gösteriyordu (eval 21.10, soru döngüsü).
            $data['work_question'] = str_contains($ask, '*1* ') ? ($pending?->extracted['work_question'] ?? $ask) : $ask;
            if (str_contains($data['work_question'], 'ne için?')) {
                $data['work_question'] = Understanding::workQuestion($data); // başlık değil, anlamlı soru (30.10)
            }
            $ask = WorkChoice::question($data);
            $askSource = 'work_choice:' . $askSource;
            $data['work_choice'] = true;
        }
        $data = TurnTrace::step('question_chain', $data);
        TurnTrace::note('question', ['source' => $askSource, 'text' => $ask]);
        if ($ask !== null) {
            $data['question'] = $ask;
            $data['party_asked'] = Understanding::partyUnclear($data) ? ($data['party_id'] ?? null) : null;
            $text = implode("\n", ['❓ ' . $ask, ...Understanding::checkWarnings($data)]);
            if ($pending) {
                $pending->update(['extracted' => $data, 'summary' => $text]);
            } else {
                WhatsappPendingExpense::create(['phone' => $phone, 'extracted' => $data, 'summary' => $text,
                    'media_url' => $mediaUrl, 'status' => 'awaiting_confirmation']);
            }

            return $text . "\nVazgeçmek için *iptal*.";
        }

        if ($this->kind($data) === ExpenseExtractor::KIND_HELP) {
            // Anlaşılamayan mesaj: zorla en yakın türe sokmak yerine yönlendir. Bekleyen taslağa dokunma.
            // Fotoğraf/belge geldiyse menü değil: ne olduğunu sor (21.10: sözleşme fotoğrafına yardım menüsü gitti).
            if (empty($data['reply']) && ! empty($data['from_document'])) {
                return "📄 Belgeyi aldım ama ne olduğunu tam anlayamadım. Ne yapayım?\n"
                    . 'Ör. "bu bir fiş, gider yaz", "bu sözleşme, anlaşma olarak kaydet", "bu dekont, ödeme".';
            }

            return $data['reply'] ?: $this->guideText();
        }
        // Personel bilgisi / maaş (her firmada).
        if (EmployeeDraft::handles($data)) {
            $data = EmployeeDraft::guardSalaryAmount($data, $this->inboundBody, $pending?->extracted);

            return $this->saveEmployeeDraft($pending, $phone, $data);
        }
        // İşletme hafızası (Faz 2): hatırla / unut onaylı; "neleri hatırlıyorsun" hemen cevap.
        if (MemoryDraft::handles($data)) {
            if (MemoryDraft::isAnswer($data)) {
                return MemoryDraft::listText($phone);
            }
            $data['memory_source'] = $data['memory_source'] ?? $this->inboundBody;
            // Kendiliğinden iş vaat eden not ("her gün gider ekle") kaydedilmez — soru değil, açık bilgi.
            if (($data['kind'] ?? null) === ExpenseExtractor::KIND_REMEMBER && MemoryDraft::promisesAction((string) ($data['memory_fact'] ?? ''))) {
                return (string) MemoryDraft::blocker($data, $phone);
            }

            return $this->saveConfirmDraft($pending, $phone, $data, MemoryDraft::summary($data, $phone), MemoryDraft::blocker($data, $phone));
        }
        // Düzenli gider (ekmek her gün, kira her ay): onaylı kart; liste hemen cevap.
        if (RecurringDraft::handles($data)) {
            if (RecurringDraft::isAnswer($data)) {
                return RecurringDraft::listText();
            }
            $data['recurring_source'] = $data['recurring_source'] ?? $this->inboundBody;
            $blocker = RecurringDraft::blocker($data);

            return $this->saveConfirmDraft($pending, $phone, $data, $blocker === null ? RecurringDraft::summary($data) : '', $blocker);
        }
        // Stoklu satış paketi (satış/alış belgesi, sayım, stok sorusu, ay sonucu) — yalnız o firmalarda.
        if (TradeDraft::handles($data)) {
            return $this->saveTradeDraft($pending, $phone, $data);
        }
        if ($this->kind($data) === ExpenseExtractor::KIND_AGENDA) {

            return Agenda::text($data['date_from'] ?? null, $data['date_to'] ?? null, $phone);
        }
        if ($this->kind($data) === ExpenseExtractor::KIND_PARTY_LIST) {

            return $this->partyListAnswer();
        }
        if ($this->kind($data) === ExpenseExtractor::KIND_DEBT_NOTE
            && ($data['debt_side'] ?? null) === 'unclear' && ! \App\Support\Features::supplierSide()) {
            $data['debt_side'] = 'receivable'; // tedarikçi tarafı kapalı: tek olası yön
        }
        if ($this->kind($data) === ExpenseExtractor::KIND_DEBT_NOTE
            && ($data['debt_side'] ?? null) === 'payable' && ! \App\Support\Features::supplierSide()) {
            // Düzeltmeyle yön "biz borçluyuz" çıktı: eski (ters yönlü) taslak açık kalıp sonra "kaydedeyim mi?"
            // diye hatırlatılmasın (Ferhat, 14 Ekim: Akın Dil borcu alacak olarak hatırlatıldı).
            $pending?->update(['status' => 'superseded']);

            return 'Bu hesapta borç kaydı (biz borçluyuz) açık değil; alacaklarını yazabilirsin. Örnek: "Ali\'den 40 bin alacağım var"';
        }
        if ($this->kind($data) === ExpenseExtractor::KIND_BALANCE_QUERY) {

            return $this->balanceAnswer($data);
        }
        if ($this->kind($data) === ExpenseExtractor::KIND_TOTALS_QUERY) {
            // Ciro konuşulurken kısa "genel toplam / toplamı" (Akkuş 22.10): AI alacak-borç toplamı sanabiliyor → tahmin etme, sor.
            if (in_array($data['totals_side'] ?? null, [null, 'both'], true) && empty($data['project_id'])
                && count(preg_split('/\s+/u', trim($this->inboundBody), -1, PREG_SPLIT_NO_EMPTY)) <= 3
                && TurnTrace::read('totals.afterRevenue', fn () => WhatsappMessage::where('phone', Phone::normalize($phone))->where('direction', 'in')
                    ->whereNotNull('kind')->where('created_at', '>=', now()->subMinutes(15))->latest('id')->value('kind')) === ExpenseExtractor::KIND_MONTH_RESULT) {
                $this->inboundKind = 'clarify';

                return '❓ Ciro toplamı mı, alacak–borç toplamı mı? *ciro* ya da *alacak* yaz.';
            }

            return $this->totalsAnswer($data);
        }
        if ($this->kind($data) === ExpenseExtractor::KIND_STATEMENT) {
            $answer = $this->statementAnswer($data);

            // "Ferdi'ye at": cariye biz yazamayız (Meta izni / karşı tarafın onayı yok) — sessizce kullanıcıya
            // göndermek yerine açıkça söyle ve nasıl ileteceğini anlat (Ferhat Bey gönderildi sanmıştı).
            if (! empty($data['forward_to_party']) && is_array($answer)) {
                $name = $this->existingParty($data)?->name ?? 'Bu';
                $answer[0] .= "\n\nℹ️ {$name} kişisine doğrudan mesaj atamıyorum. Ekstreyi sana gönderdim; "
                    . "PDF'e basılı tut → *İlet* ile ona gönderebilirsin.";
            }

            return $answer;
        }
        if ($this->kind($data) === ExpenseExtractor::KIND_EXPENSE_SUMMARY) {

            return ExpenseSummary::text($data['date_from'] ?? null, $data['date_to'] ?? null, $data['project_id'] ?? null);
        }

        if ($this->kind($data) === ExpenseExtractor::KIND_REMINDER
            && (! empty($data['event_date']) || Reminders::target($data, $phone))) {
            return $this->saveReminderDraft($pending, $phone, $data);
        }

        // Tutar eksik ("Kira"): soruyu sor AMA taslağı tut — cevap ("20000") bu taslağa işlensin.
        // 0 ₺ taslak onaylanamaz (commit tutarı kontrol eder).
        if ((float) ($data['amount'] ?? 0) <= 0) {
            $question = '❓ ' . ($data['question'] ?: 'Tutarı ne kadar? Sadece rakamı yazman yeterli (ör. 20000).');
            if ($pending) {
                $pending->update(['extracted' => $data, 'summary' => $question]);
            } else {
                WhatsappPendingExpense::create([
                    'phone' => $phone, 'extracted' => $data, 'summary' => $question,
                    'media_url' => $mediaUrl, 'status' => 'awaiting_confirmation',
                ]);
            }

            return $question . "\nVazgeçmek için *iptal*.";
        }

        // Hatırlatılan yarım kayıt, eksiği yalnız tutardı: kişi kaydı zaten anlatmıştı → tutar gelince
        // ikinci onay sorulmadan kaydedilir (yanlışsa "son kaydı sil"). Normal kayıtlarda özet + onay aynen.
        if ($pending && $pending->follow_ups > 0 && (float) ($pending->extracted['amount'] ?? 0) <= 0
            && (float) ($data['amount'] ?? 0) > 0 && $this->kind($data) === $this->kind($pending->extracted)
            && DraftGaps::reason($data)['code'] === DraftGaps::CONFIRM && empty($data['party_check'])) {
            $label = DraftGaps::label($data);
            $pending->update(['extracted' => $data, 'summary' => $label]);
            $done = $this->commitThenNext($pending, $phone);

            return is_string($done) ? $label . "\n" . $done . "\n\nYanlışsa *son kaydı sil* yaz." : $done;
        }

        // Anlam cümlesi kartta GÖSTERİLMEZ (kullanıcı 20.10: "bu da gereksiz, direkt alıştan başlasın") — kart yönü ve tutarı
        // zaten açıkça yazıyor; anlam yine süzgeçte ve AI'ın anlamasında kullanılır.
        $summary = $this->buildSummary($data);
        if ($warnings = Understanding::checkWarnings($data)) {
            $summary .= "\n" . implode("\n", $warnings);
        }
        if ($projectLines = ProjectChoice::lines($data)) {
            $summary .= "\n" . implode("\n", $projectLines);
        }
        // Büyük tutar yazıyla: "96 tosun 17.017000 tl" tek "tamam"la 17 milyon girdi — rakam gözden kaçmasın (yalnız kartta;
        // kart yerine soru gidiyorsa gereksiz).
        if ((float) ($data['amount'] ?? 0) >= self::WORDS_FROM && ! str_starts_with($summary, '❓')) {
            $summary .= "\n💬 Yazıyla: *" . Money::words((float) $data['amount']) . ' lira*';
        }
        // Tahsilatta cevabı kaydı değiştirmeyen AMAÇ sorusu (türünü AI söyler) sorulmaz; diğer sorular aynen.
        if (Understanding::purposeQuestionIsMoot($data)) {
            TurnTrace::note('question_dropped', ['reason' => 'collection_purpose_same_record', 'text' => $data['question']]);
            $data['question'] = null;
            $data['question_about'] = null;
        }
        // Borcumuz olan cariye borca sığan ödeme: "hangi iş için?" sorulmaz, borçtan düşer (30.10).
        if (Understanding::paymentPurposeIsMoot($data)) {
            TurnTrace::note('question_dropped', ['reason' => 'payment_to_open_debt', 'text' => $data['question']]);
            $data = array_merge($data, ['question' => null, 'question_about' => null, 'debt_repayment' => true]);
        }
        // AI şüphelendiyse ("Bu borç ona mı, ondan mı?") alanlar dolu olsa bile soruyu göster — tahmin sessizce geçmesin.
        if (! empty($data['question']) && ! $this->missingParty($data) && ! $this->needsDebtSide($data) && ! DraftGaps::needsSaleOrPurchase($data)
            && ! str_contains($summary, $data['question'])) {
            $summary .= "\n❓ " . $data['question'];
        }
        // Aynı mesajdaki ikinci kalem görünsün — kullanıcı unutulduğunu sanıp tekrar yazmasın.
        if (! empty($data['next_items'])) {
            $summary .= "\n➡️ Sırada: " . ExpenseExtractor::nextItemsLabel($data['next_items']) . ' (bunu onaylayınca sorarım)';
        }
        $footer = match (true) {
            $this->needsContractChoice($data) => "\n\nSözleşme numarasını yaz, vazgeçmek için *iptal*.",
            $this->needsPaymentChoice($data) => "\n\nKısaca yaz, vazgeçmek için *iptal*.",
            // Kişi eksik ama AI başka bir şey soruyor ("Asansör takıldı mı?") → "Cari adını yaz" yanlış talimat (firma 7, 20.10).
            $this->missingParty($data) && ! empty($data['question']) => "\n\nVazgeçmek için *iptal*.",
            $this->missingParty($data) => "\n\nKişinin adını yaz, vazgeçmek için *iptal*.",
            DraftGaps::needsSaleOrPurchase($data) => "\n\n*sattım* ya da *aldım* yaz, vazgeçmek için *iptal*.",
            DraftGaps::needsPaidAnswer($data) => "\n\nVazgeçmek için *iptal*.",
            $this->needsDebtSide($data) => "\n\n*o bana* (o sana borçlu) ya da *ben ona* (sen ona borçlusun) yaz, vazgeçmek için *iptal*.",
            ! empty($data['settles_expense_id']) => "\n\n✅ Onaylamak için *evet*. Ayrı (yeni) bir gider ise *yeni* yaz, vazgeçmek için *iptal*.",
            // Proje menüsü sorudur: numara seçince kaydeder — ayrıca "Kaydedeyim mi?" fazlalık (kullanıcı 20.10).
            ChatAssistant::enabled() && ProjectChoice::menuShown($data) => '',
            ChatAssistant::enabled() => "\n\n" . self::CONFIRM_FOOTER,
            default => "\n\n✅ Onaylamak için *evet*, vazgeçmek için *iptal* yaz.",
        };
        TurnTrace::step('card', $data);
        TurnTrace::note('card', ['summary' => $summary, 'footer' => trim($footer)]);

        if ($pending) {
            $pending->update(['extracted' => $data, 'summary' => $summary]);
        } else {
            WhatsappPendingExpense::create([
                'phone' => $phone,
                'extracted' => $data,
                'summary' => $summary,
                'media_url' => $mediaUrl,
                'status' => 'awaiting_confirmation',
            ]);
        }

        return $summary . $footer;
    }

    /**
     * K2 (Akkuş 15.10: "105.000 çek ödendi" gider sayıldı, ay sonucu eksiye düştü): çek modülü kapalı firmada carisiz
     * "çek ödendi/ödedim" bir borcun ödemesidir → kime yazıldığı sorulur (ödeme). Masrafsa kullanıcı *gider* yazar.
     */
    /**
     * Vadesi gelen çek (kullanıcı 26.10): "Ali'nin çekini tahsil ettim", "Kuşak'a 50 bin ödedim", "çek yattı" — çekin parası çek
     * alındığı / verildiği gün deftere işlendi; vadede YENİ tahsilat / ödeme yazılırsa aynı para iki kez sayılır (geçici testle
     * görüldü: bakiye 0 → "Ali'ye 20.000 borçlusun"). Kullanıcı deftere işlenip işlenmediğini bilemez, biz biliriz → bekleyen
     * çek eşleşirse kayıt yerine "çek tahsil edildi / ödendi olarak işaretlensin mi?" kartı. Kişili kayıtta çek sözü gerekmez
     * (o kişinin tutan çeki var), kişisizde gerekir. Eşleşme yoksa ya da kullanıcı "başka" derse eski yol.
     */
    private function matchOpenCheck(array $data): array
    {
        $kind = $this->kind($data);
        if (! empty($data['skip_check_match']) || ! empty($data['check_answered'])
            || ! in_array($kind, [ExpenseExtractor::KIND_COLLECTION, ExpenseExtractor::KIND_PAYMENT, ExpenseExtractor::KIND_EXPENSE], true)) {
            return $data;
        }
        $partyId = ! empty($data['party_id']) ? (int) $data['party_id'] : null;
        // Kişisiz: yalnız çekten söz edildiyse ("çek yattı", "50 bin çek ödendi"). Yeni cari adı (listede yok) eşleşmez. Gider yalnız kişisiz.
        if (($partyId === null && (! empty($data['party_name']) || ! $this->mentionsCheck($data)))
            || ($kind === ExpenseExtractor::KIND_EXPENSE && $partyId !== null)) {
            return $data;
        }
        $direction = $kind === ExpenseExtractor::KIND_COLLECTION ? \App\Support\CheckSettleMatch::RECEIVED : \App\Support\CheckSettleMatch::GIVEN;
        $amount = (float) ($data['amount'] ?? 0) > 0 ? (float) $data['amount'] : null;
        $candidates = TurnTrace::read('CheckSettleMatch::candidates', fn () => \App\Support\CheckSettleMatch::candidates($direction, $partyId, $amount)->take(6)->pluck('id')->all(),
            ['direction' => $direction, 'party_id' => $partyId, 'amount' => $amount]);
        if ($candidates === []) {
            return $data;
        }

        return ['kind' => self::KIND_CHECK_CLEARED, 'check_ids' => $candidates, 'direction' => $direction,
            'amount' => (float) \App\Models\Check::whereKey($candidates[0])->value('amount'),
            'description' => 'Çek ' . \App\Support\CheckSettleMatch::doneWord($direction), 'check_original' => $data, 'question' => null, 'confidence' => 'high'];
    }

    /** Mesajda ya da açıklamada çek geçiyor mu ("çek", "çeki", "çekin", "çekler", "çekleri", "cek"). */
    private function mentionsCheck(array $data): bool
    {
        $t = mb_strtolower(strtr($this->inboundBody . ' ' . ($data['description'] ?? ''), ['İ' => 'i', 'I' => 'ı']), 'UTF-8');

        return (bool) preg_match('/(^|[^\p{L}])[çc]ek(ler|leri|lerin|lerini|i|in|ini)?([^\p{L}]|$)/u', $t);
    }

    private function askCheckParty(array $data): array
    {
        // Modül açık/kapalı fark etmez (17.10): kişisiz "çek ödendi" önce bekleyen VERİLMİŞ çekle eşleşir (vadesi gelen çek
        // bankadan ödendi — para çek verildiği gün düşülmüştü, gider/yeni ödeme YAZILMAZ); eşleşme yoksa "kime yazılmıştı?".
        if ($this->kind($data) !== ExpenseExtractor::KIND_EXPENSE || ! empty($data['check_answered'])
            || ! empty($data['party_id']) || ! empty($data['party_name'])
            || ! in_array(ExpenseExtractor::KIND_PAYMENT, ExpenseExtractor::allowedKinds(), true)
            || (float) ($data['amount'] ?? 0) <= 0) {
            return $data;
        }
        if (! $this->mentionsCheck($data)) {
            return $data;
        }
        if (empty($data['skip_check_match']) && ($check = \App\Support\CheckReminders::matchDue((float) $data['amount'])) !== null) {
            return ['kind' => self::KIND_CHECK_CLEARED, 'check_id' => $check->id, 'amount' => (float) $check->amount,
                'description' => 'Çek ödendi', 'check_original' => $data, 'question' => null, 'confidence' => 'high'];
        }

        return array_merge($data, ['kind' => ExpenseExtractor::KIND_PAYMENT, 'check_payment' => true, 'category_id' => null,
            'category_name' => null, 'settles_expense_id' => null,
            'question' => 'Bu çek kime yazılmıştı? Adını yaz (borcun ondan düşsün). Masrafsa *gider* yaz.']);
    }

    /**
     * Fiş (belge) ödeme kuralları (Ferhat, 15 Ekim):
     *  - gider AÇIK firmada fişe "ödemedim" → gider değil, fişteki satıcının carisine veresiye alış (gider↔cari ayrılıyor);
     *  - gider KAPALI firmada fiş = satıcıdan alış; ödendi mi söylenmediyse o carinin son alışı gibi (veresiye/peşin),
     *    hiç alış yoksa sorulur ("Ödedin mi?").
     */
    private function applyReceiptPayment(?WhatsappPendingExpense $pending, array $data): array
    {
        if ($pending && empty($data['seller_name']) && ! empty($pending->extracted['seller_name'])) {
            $data['seller_name'] = $pending->extracted['seller_name'];
        }
        if (empty($data['from_document'])) {
            return $data;
        }
        $kind = $this->kind($data);
        if ($kind === ExpenseExtractor::KIND_EXPENSE && ($data['paid'] ?? null) === false && ! empty($data['seller_name'])
            && \App\Support\Features::supplierSide()) {
            $data['kind'] = ExpenseExtractor::KIND_PURCHASE;
            $data['party_id'] = Party::where('name', $data['seller_name'])->value('id');
            $data['party_name'] = $data['party_id'] ? null : $data['seller_name'];
            $data['settles_expense_id'] = null;

            return $data;
        }
        if ($kind === ExpenseExtractor::KIND_PURCHASE && empty($data['party_id']) && ! empty($data['party_name'])
            && ($existing = Party::where('name', $data['party_name'])->value('id'))) {
            $data['party_id'] = $existing; // aynı adlı cari zaten var — yeni açma, geçmişi buradan
            $data['party_name'] = null;
        }
        if ($kind === ExpenseExtractor::KIND_PURCHASE && ! \App\Support\Features::expenses() && ($data['paid'] ?? null) === null) {
            $habit = DraftGaps::purchaseHabit($this->existingParty($data));
            if ($habit !== null) {
                $data['paid'] = $habit;
                $data['paid_from_habit'] = true;
            }
        }

        return $data;
    }

    /**
     * Onaylanan taslaktan kaydı oluştur (türe göre Expense veya cari hareketi).
     */
    private function commit(WhatsappPendingExpense $pending): string
    {
        if (($pending->extracted['kind'] ?? null) === self::KIND_UNDO) {
            return $this->commitUndo($pending);
        }
        // Stok sorusu atlanamaz (hangi yoldan "evet" gelirse gelsin): cevaplanmadan kayıt yok — 0 "stok tutmuyorum" her zaman var.
        if (StockChoice::shown($pending->extracted)) {
            return '❓ ' . StockChoice::question($pending->extracted) . "\nVazgeçmek için *iptal*.";
        }
        if (OnBehalfChoice::shown($pending->extracted)) {
            return '❓ ' . OnBehalfChoice::question($pending->extracted) . "\nVazgeçmek için *iptal*.";
        }
        if (PaymentAgreementChoice::shown($pending->extracted)) {
            return '❓ ' . PaymentAgreementChoice::question($pending->extracted) . "\nVazgeçmek için *iptal*.";
        }

        TurnTrace::step('snapshot:commit', (array) $pending->extracted);
        // Bu onayla oluşan gider / cari satırları taslağa yazılır → "son kaydı sil" tam olarak bunları siler.
        self::listenForCreatedRecords();
        self::$recording = [];
        try {
            // Tek parça (review A): alış + ödeme + banka masrafı + taslak durumu birlikte yazılır ya da hiçbiri.
            $out = DB::transaction(fn () => $this->commitDraft($pending));
        } finally {
            $created = self::$recording;
            self::$recording = null;
        }
        TurnTrace::note('created_records', $created);
        if ($created !== [] && TurnTrace::read('commit.status', fn () => $pending->fresh()?->status) === 'confirmed') {
            $pending->update(['extracted' => ['created_records' => $created] + $pending->extracted]);
        }

        return $out;
    }

    /**
     * Ajan asistan köprüsü (plan v5 §2): ajan önerisindeki bir işlemi, eski biçimde hazırlanmış taslak olarak MEVCUT kayıt yoluyla
     * yazar — kayıt kuralları tek yerde kalır. Yalnız App\Services\Agent\Ops çağırır (işlem içinde); eski yol bunu kullanmaz.
     *
     * @return array{status: ?string, text: string, created: list<array{0:string,1:int}>, party_id: ?int}
     */
    public function agentCommit(WhatsappPendingExpense $draft, string $sourceText = ''): array
    {
        $this->inboundBody = $sourceText;
        $this->committedPartyId = null;
        $text = $this->commit($draft);
        $fresh = $draft->fresh();

        return ['status' => $fresh?->status, 'text' => $text, 'created' => array_values((array) ($fresh?->extracted['created_records'] ?? [])),
            'party_id' => $this->committedPartyId];
    }

    /** @var list<array{0:string,1:int}>|null commit sırasında oluşan [tür, id] */
    private static ?array $recording = null;

    private static ?int $listeningOn = null;

    private static function listenForCreatedRecords(): void
    {
        $events = spl_object_id(app('events'));
        if (self::$listeningOn === $events) {
            return;
        }
        self::$listeningOn = $events;
        Expense::created(function (Expense $e) {
            if (self::$recording !== null) {
                self::$recording[] = ['expense', $e->id];
            }
        });
        PartyLedgerEntry::created(function (PartyLedgerEntry $l) {
            if (self::$recording !== null) {
                self::$recording[] = ['ledger', $l->id];
            }
        });
        // Stoklu satış: belge silinince stok ve cari satırları birlikte gider (cascade).
        Sale::created(function (Sale $sale) {
            if (self::$recording !== null) {
                self::$recording[] = ['sale', $sale->id];
            }
        });
        Purchase::created(function (Purchase $purchase) {
            if (self::$recording !== null) {
                self::$recording[] = ['purchase', $purchase->id];
            }
        });
        // İade: başlık silinince stok ve cari satırı birlikte gider (cascade).
        SaleReturn::created(function (SaleReturn $r) {
            if (self::$recording !== null) {
                self::$recording[] = ['sale_return', $r->id];
            }
        });
        PurchaseReturn::created(function (PurchaseReturn $r) {
            if (self::$recording !== null) {
                self::$recording[] = ['purchase_return', $r->id];
            }
        });
        StockMovement::created(function (StockMovement $m) {
            if (self::$recording !== null && $m->reason === StockMovement::REASON_ADJUSTMENT) {
                self::$recording[] = ['stock', $m->id];
            }
        });
    }

    /**
     * "Son kaydı sil / yanlış girdim": bu numaradan son 24 saatte onaylanan SON kaydı göster, onayla sil.
     * Yalnız o onayın OLUŞTURDUĞU gider/cari satırları (created_records) silinir; cari/kategori kalır.
     */
    private function undoDraft(?WhatsappPendingExpense $pending, string $phone, ?array $replacement = null, ?array $find = null): string
    {
        if ($find) {
            return $this->undoFound($pending, $phone, $replacement, $find);
        }
        $last = WhatsappPendingExpense::where('phone', $phone)
            ->where('status', 'confirmed')
            ->where('updated_at', '>=', now()->subDay())
            ->latest('id')
            ->first();
        $targets = collect($last?->extracted['created_records'] ?? [])
            ->filter(fn ($t) => $this->undoModel($t) !== null)
            ->values()->all();

        if (! $last || ($last->extracted['kind'] ?? null) === self::KIND_UNDO || $targets === []) {
            return 'Buradan geri alabileceğim bir kayıt bulamadım (son 24 saatte bu numaradan girilen son kayıt silinebilir). Eski kayıtları panelden düzeltebilirsin.';
        }

        if ($replacement !== null) {
            $replacement = ExpenseExtractor::fitToModules($replacement);
            if ($this->kind($replacement) === ExpenseExtractor::KIND_HELP || (float) ($replacement['amount'] ?? 0) <= 0) {
                $replacement = null; // yazılamayacak düzeltme → yalnız silme önerilir
            }
        }

        $pending?->update(['status' => 'superseded']);
        $isSettle = collect($targets)->contains(fn ($t) => ($t[0] ?? null) === 'settle');
        // Tek satır (kullanıcı 20.10 "cevaplar çok uzun"; hızlı kayıtta kart az önce gitti — tamamı tekrar gönderilmez).
        $summary = ($isSettle ? "↩️ *Şu ödemeyi geri alayım mı?* (borç tekrar açılır)\n" : "🗑️ *Geri alayım mı?*\n") . DraftGaps::label((array) $last->extracted);
        if ($replacement !== null) {
            $summary .= "\n\n✏️ *Yerine yazacağım:*\n" . $this->shortLine($replacement);
        }
        WhatsappPendingExpense::create([
            'phone' => $phone,
            'extracted' => ['kind' => self::KIND_UNDO, 'undo_of' => $last->id, 'targets' => $targets, 'replacement' => $replacement],
            'summary' => $summary,
            'status' => 'awaiting_confirmation',
        ]);

        return $summary . ($replacement !== null ? "\n\nDüzelteyim mi? *evet* / *iptal*" : "\n*evet* / *iptal*");
    }

    /**
     * K3 (Akkuş 15.10: "kategorisiz olan yanlış, 25.113, 14.10.2026" 4 kez denendi, bulunamadı): son 60 günde tutar /
     * tarih / açıklama kelimesiyle gider, cari hareketi ve satış aranır. Tek eşleşme → göster + tek onayla sil/düzelt
     * (mevcut geri alma akışı); birden çok → kısa liste, daha belirgin yazması istenir; yoksa söylenir.
     */
    private function undoFound(?WhatsappPendingExpense $pending, string $phone, ?array $replacement, array $find): string
    {
        $since = now()->subDays(60)->toDateString();
        $amount = $find['amount'] ?? null;
        $date = $find['date'] ?? null;
        $text = $find['text'] ?? null;
        // Kişiyle (Oktay 18.10: "Akkuş fırına giden son satışı iptal et" → bulunamadı): kişi adı ya da kelime bir cariye uyuyorsa
        // o carinin kayıtları aranır; kelime açıklamada aranmaz.
        $like = (new Party)->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
        $partyIds = [];
        foreach (array_filter([$find['party'] ?? null, $text]) as $name) {
            $ids = Party::where('name', $like, '%' . $name . '%')->pluck('id')->all();
            if ($ids !== []) {
                $partyIds = $ids;
                $text = $text === $name ? null : $text;
                break;
            }
        }
        if (! empty($find['party']) && $partyIds === []) {
            return 'Listende "' . $find['party'] . '" adında biri yok. Adını listedeki gibi yazar mısın? (*kişiler* yazarsan listeyi gösteririm)';
        }
        $filter = function ($q, string $amountCol, string $dateCol, ?string $textCol, bool $hasParty = true) use ($amount, $date, $text, $since, $partyIds) {
            if (! $hasParty && $partyIds !== []) {
                return collect(); // gider kişiye bağlı değil (28.10) — kişi adıyla aranınca gider aday olmaz
            }
            $q->where($dateCol, '>=', $since);
            if ($amount) {
                $q->whereBetween($amountCol, [$amount - 0.01, $amount + 0.01]);
            }
            if ($date) {
                $q->whereDate($dateCol, $date);
            }
            if ($text) {
                $q->where($textCol, 'like', '%' . $text . '%');
            }
            if ($partyIds !== [] && $hasParty) {
                $q->whereIn('party_id', $partyIds);
            }

            return $q->orderByDesc($dateCol)->orderByDesc('id')->limit(6)->get();
        };
        $day = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('d.m');
        $hits = collect()
            ->merge($filter(Expense::query(), 'amount', 'expense_date', 'description', hasParty: false)
                ->map(fn ($e) => [['expense', $e->id], '📝 Gider — ' . $e->expense_date->format('d.m') . ' — ' . Money::format((float) $e->amount) . ' ₺ — ' . ($e->description ?: '—'), $e->expense_date]))
            // Belgeli satış/alışın carideki aynası ayrıca listelenmez — belgeyle birlikte gider.
            ->merge($filter(PartyLedgerEntry::with('party')->whereNull('sale_id')->whereNull('purchase_id')->whereNull('sale_return_id')->whereNull('purchase_return_id'), 'amount', 'entry_date', 'description')
                ->map(fn ($l) => [['ledger', $l->id], '📒 ' . (PartyLedgerEntry::TYPES[$l->type]['label'] ?? $l->type) . ' — ' . ($l->party?->name ?? '—') . ' — '
                    . $l->entry_date->format('d.m') . ' — ' . Money::format((float) $l->amount) . ' ₺ — ' . ($l->description ?: '—'), $l->entry_date]))
            // Satış / alış belgesi: silinince bağlı stok hareketleri ve cari satırı da gider (veritabanı cascade; panelin "geri al"ı gibi).
            // İadesi olan satış silinmez (iade ona bağlı).
            ->merge($filter(Sale::with('party')->whereDoesntHave('saleReturns'), 'total_amount', 'sale_date', 'notes')
                ->map(fn ($x) => [['sale', $x->id], '🧾 Satış — ' . ($x->party ? $x->party->name . ' — ' : '') . $day($x->sale_date) . ' — '
                    . Money::format((float) $x->total_amount) . ' ₺ — ' . ($x->notes ?: '—'), $x->sale_date]))
            ->merge($filter(Purchase::with('party')->whereDoesntHave('purchaseReturns'), 'total_amount', 'purchase_date', 'notes')
                ->map(fn ($x) => [['purchase', $x->id], '🛒 Alış — ' . ($x->party ? $x->party->name . ' — ' : '') . $day($x->purchase_date) . ' — '
                    . Money::format((float) $x->total_amount) . ' ₺ — ' . ($x->notes ?: '—'), $x->purchase_date]));
        // "son satışı / en son" → en yeni olan (aynı kişinin birden çok kaydı varken liste yerine).
        if (! empty($find['latest']) && $hits->count() > 1) {
            $hits = $hits->sortByDesc(fn ($h) => \Illuminate\Support\Carbon::parse($h[2])->format('Y-m-d') . sprintf('%012d', $h[0][1]))->take(1)->values();
        }

        // Mesajdaki sayı yalnız bir adayda geçiyorsa o (Oktay: "50 litre süt düş" → 30 ve 50 litrelik iki satıştan 50'lik).
        if ($hits->count() > 1 && preg_match_all('/\d+(?:[.,]\d+)*/u', (string) ($find['message'] ?? ''), $m)) {
            $nums = array_unique($m[0]);
            $narrowed = $hits->filter(fn ($h) => collect($nums)->contains(fn ($n) => preg_match('/(?<![\d.,])' . preg_quote($n, '/') . '(?![\d]|[.,]\d)/u', $h[1])))->values();
            if ($narrowed->count() === 1) {
                $hits = $narrowed;
            }
        }
        if ($hits->isEmpty()) {
            return 'Tarif ettiğin kaydı bulamadım (son 60 gün). Tutarı ya da tarihi yazar mısın? (ör. "14 Ekim 25.113 gider")';
        }
        if ($hits->count() > 1) {
            return "Birden çok kayıt buldum:\n" . $hits->take(5)->map(fn ($h, $i) => ($i + 1) . ') ' . $h[1])->implode("\n")
                . "\nHangisi olduğunu tarih ya da açıklamayla yaz (ör. \"14 Ekim'deki 25.113\").";
        }

        [$target, $line] = $hits->first();
        if ($replacement !== null) {
            $replacement = ExpenseExtractor::fitToModules($replacement);
            if ($this->kind($replacement) === ExpenseExtractor::KIND_HELP || (float) ($replacement['amount'] ?? 0) <= 0) {
                $replacement = null;
            }
        }
        $pending?->update(['status' => 'superseded']);
        $summary = "🗑️ *Şu kaydı sileceğim:*\n" . $line;
        if ($replacement !== null) {
            $summary .= "\n\n✏️ *Yerine yazacağım:*\n" . $this->shortLine($replacement);
        }
        WhatsappPendingExpense::create([
            'phone' => $phone,
            'extracted' => ['kind' => self::KIND_UNDO, 'undo_of' => null, 'targets' => [$target], 'replacement' => $replacement],
            'summary' => $summary,
            'status' => 'awaiting_confirmation',
        ]);

        return $summary . ($replacement !== null ? "\n\nDüzelteyim mi? *evet* / *iptal*" : "\n\nSileyim mi? *evet* / *iptal*");
    }

    /** Düzeltmede yeni kaydın tek satırlık özeti (bakiye yok — eski kayıt silinince değişir). */
    private function shortLine(array $d): string
    {
        $kind = $this->kind($d);
        $label = match ($kind) {
            ExpenseExtractor::KIND_EXPENSE => '📝 Gider',
            ExpenseExtractor::KIND_SALE => '🧾 Satış',
            ExpenseExtractor::KIND_PURCHASE => '🛒 Alış',
            ExpenseExtractor::KIND_PAYMENT => '💸 Ödeme (sen → o)',
            ExpenseExtractor::KIND_COLLECTION => '💰 Tahsilat (o → sana)',
            ExpenseExtractor::KIND_DEBT_NOTE => ($d['debt_side'] ?? null) === 'payable' ? '📒 Borç (sen ona borçlusun)' : '📒 Alacak (o sana borçlu)',
            ExpenseExtractor::KIND_TRADE_SALE => ! empty($d['paid']) ? '🧾 Peşin satış' : '🧾 Veresiye satış',
            ExpenseExtractor::KIND_TRADE_PURCHASE => '🛒 Alış',
            default => '📝 Kayıt',
        };
        $party = $this->existingParty($d)?->name ?? ($d['party_name'] ?? null);
        $paid = in_array($kind, [ExpenseExtractor::KIND_EXPENSE, ExpenseExtractor::KIND_PURCHASE], true) && isset($d['paid'])
            ? ($d['paid'] ? 'ödendi' : 'ödenmedi') : null;

        return implode(' — ', array_filter([$label, $party, Money::format((float) $d['amount']) . ' ₺', $d['description'] ?? null, $paid]));
    }

    private function undoModel(array $target): ?\Illuminate\Database\Eloquent\Model
    {
        return match ($target[0] ?? null) {
            'expense', 'settle' => Expense::find($target[1] ?? 0),
            'ledger' => PartyLedgerEntry::find($target[1] ?? 0),
            'sale' => Sale::find($target[1] ?? 0),
            'purchase' => Purchase::find($target[1] ?? 0),
            'sale_return' => SaleReturn::find($target[1] ?? 0),
            'purchase_return' => PurchaseReturn::find($target[1] ?? 0),
            'stock' => StockMovement::find($target[1] ?? 0),
            default => null,
        };
    }

    private function commitUndo(WhatsappPendingExpense $pending): string
    {
        try {
            $out = DB::transaction(fn () => $this->commitUndoInner($pending));

            return $out;
        } catch (UndoAborted $e) {
            // Doğrusu yazılamadı (eksik bilgi) → silme de geri alındı; eski kayıt yerinde (review B).
            return "✋ Düzeltmeyi yapamadım, eski kayıt yerinde duruyor.\n" . $e->getMessage()
                . "\nDoğru hâlini eksiksiz yazarsan düzeltirim.";
        }
    }

    private function commitUndoInner(WhatsappPendingExpense $pending): string
    {
        $partyIds = [];
        $deleted = 0;
        DB::transaction(function () use ($pending, &$partyIds, &$deleted) {
            foreach ((array) ($pending->extracted['targets'] ?? []) as $target) {
                $model = $this->undoModel($target);
                if ($model && ($target[0] ?? null) === 'settle') {
                    // Borç ödemesi geri alınır: gider silinmez, ödeme öncesi hâline döner (borç tekrar açılır).
                    $model->update(['amount' => $target[2], 'payment_status' => $target[3]]);
                    $deleted++;
                } elseif ($model) {
                    $partyIds[] = $model->party_id;
                    $model->delete();
                    $deleted++;
                }
            }
            WhatsappPendingExpense::whereKey($pending->extracted['undo_of'] ?? 0)->update(['status' => 'undone']);
            $pending->update(['status' => 'confirmed']);
        });

        if ($deleted === 0) {
            return 'O kayıt zaten silinmiş.';
        }

        // Düzeltme: eski silindi → doğrusu aynı onayla yazılır (o da geri alınabilir).
        $replacement = $pending->extracted['replacement'] ?? null;
        if (is_array($replacement)) {
            $new = WhatsappPendingExpense::create([
                'phone' => $pending->phone, 'extracted' => $replacement,
                'summary' => $this->shortLine($replacement), 'status' => 'awaiting_confirmation',
            ]);

            $out = $this->commit($new);
            if ($new->fresh()?->status !== 'confirmed') {
                throw new UndoAborted($out);
            }

            return "✏️ Düzeltildi.\n" . $out;
        }
        $party = Party::find(collect($partyIds)->filter()->last());

        $settled = collect((array) ($pending->extracted['targets'] ?? []))->contains(fn ($t) => ($t[0] ?? null) === 'settle');

        return ($settled ? '↩️ Ödeme geri alındı, borç tekrar açık.' : '🗑️ Silindi.') . ($party ? ' ' . $this->balanceLine($party->name, TurnTrace::statement('WhatsappWebhookController::commitUndoInner', $party)['balance']) : '')
            . "\nDoğrusunu yazarsan hemen kaydederim.";
    }

    private function commitDraft(WhatsappPendingExpense $pending): string
    {
        // Çift kayıt emniyeti (review 2): taslak hâlâ onay bekliyor mu — satır kilitli okunur (commit() işlemi içinde). Mesaj kilidi
        // dolsa ya da aynı onay iki kez gelse bile ikinci "evet" yeni kayıt açmaz. Mesaj tekrarından (SID) bağımsız.
        $locked = TurnTrace::read('commitDraft.locked', fn () => WhatsappPendingExpense::whereKey($pending->id)->lockForUpdate()->first());
        if (! $locked || $locked->status !== 'awaiting_confirmation') {
            return $locked?->status === 'confirmed' ? '✅ Bu kayıt zaten kaydedildi.' : 'Bu kayıt artık açık değil. Yeni bir işlem yazabilirsin.';
        }
        if (($pending->extracted['kind'] ?? null) === self::KIND_CHECK_CLEARED) {
            return $this->commitCheckCleared($pending);
        }
        if (($pending->extracted['kind'] ?? null) === ReturnDraft::KIND) {
            return ReturnDraft::commit($pending);
        }
        if (($pending->extracted['kind'] ?? null) === BundleDraft::KIND) {
            return BundleDraft::commit($pending);
        }
        if (AgreementDeliveryDraft::handles($pending->extracted)) {
            if ($question = AgreementDeliveryDraft::question($pending->extracted) ?? ProjectChoice::blocker($pending->extracted)) {
                return '❓ ' . $question . "\n\nVazgeçmek için *iptal*.";
            }
            [$text] = AgreementDeliveryDraft::commit($pending->extracted);
            $this->touchedPartyId = $this->committedPartyId = (int) $pending->extracted['party_id'];
            $pending->update(['status' => 'confirmed']);

            return $text;
        }
        if (AgreementDraft::handles($pending->extracted)) {
            // "Belgede X yazıyor — carilerindeki Y mi?" → *evet*: eşleşme teyit, sıradaki soru / kart.
            if (AgreementDraft::partyUnclear($pending->extracted)) {
                return $this->saveAgreementDraft($pending, $pending->phone, ['party_confirmed' => true] + $pending->extracted);
            }
            // "Kalemleri topladım X, belgede Y — kalemler doğruysa *evet*" → toplam teyit.
            if (AgreementDraft::totalUnclear($pending->extracted)) {
                return $this->saveAgreementDraft($pending, $pending->phone, ['total_ok' => true] + $pending->extracted);
            }
            if ($question = AgreementDraft::question($pending->extracted) ?? ProjectChoice::blocker($pending->extracted)) {
                return '❓ ' . $question . "\n\nVazgeçmek için *iptal*.";
            }
            [$text, $agreement] = AgreementDraft::commit($pending->extracted, $pending->phone);
            $this->touchedPartyId = $agreement->party_id;
            $this->committedPartyId = $agreement->party_id;
            $pending->update(['status' => 'confirmed']);
            // Belgede karşı tarafın telefonu/adresi varsa ve kartta yoksa sor (kullanıcı 22.10: "sen yazma, asistan yapayım mı desin").
            // Kartta "(yeni)" diye açılan tek proje zaten açıldı — tekrar sorulmaz.
            $projects = array_filter($pending->extracted['new_projects'] ?? [],
                fn ($p) => mb_strtolower(trim($p)) !== mb_strtolower(trim((string) ($pending->extracted['project_name'] ?? ''))));
            if ($info = PartyInfoDraft::offer($agreement->party, $pending->extracted['party_phone'] ?? null, $pending->extracted['party_address'] ?? null,
                $projects)) {
                $summary = PartyInfoDraft::summary($info);
                WhatsappPendingExpense::create(['phone' => $pending->phone, 'extracted' => $info, 'summary' => $summary, 'status' => 'awaiting_confirmation']);
                $text .= "\n\n" . $summary;
            }

            return $text;
        }
        // Taslak ile onay arasında silinen proje/cari/kategori (review H) — kayıt hatası yerine boşalır, eksikse sorulur.
        $d = ExpenseExtractor::fitToModules(ExpenseExtractor::dropUnknownIds($pending->extracted));
        if ($d !== $pending->extracted) {
            // Gider kapalıyken kalmış eski gider taslağı: kaydetmeden önce alış olarak göster ya da açıkla.
            if ($this->kind($d) === ExpenseExtractor::KIND_HELP) {
                $pending->update(['status' => 'cancelled']);

                return $d['reply'];
            }
            $pending->update(['extracted' => $d]);
        }
        $kind = $this->kind($d);

        if ($kind === ExpenseExtractor::KIND_REMINDER) {
            return $this->commitReminder($pending, $d);
        }

        if (MemoryDraft::handles($d) && ! MemoryDraft::isAnswer($d)) {
            if ($question = MemoryDraft::blocker($d, $pending->phone)) {
                return '❓ ' . $question;
            }
            [$text] = MemoryDraft::commit($d, $pending->phone);
            $pending->update(['status' => 'confirmed']);

            return $text;
        }

        if (RecurringDraft::handles($d) && ! RecurringDraft::isAnswer($d)) {
            if ($question = RecurringDraft::blocker($d)) {
                return '❓ ' . $question;
            }
            [$text] = RecurringDraft::commit($d, $pending->phone);
            $pending->update(['status' => 'confirmed']);

            return $text;
        }

        if (EmployeeDraft::handles($d)) {
            if ($question = EmployeeDraft::blocker($d) ?? ProjectChoice::blocker($d)) {
                return '❓ ' . $question;
            }
            try {
                [$text, $partyId] = EmployeeDraft::commit($d, $pending->phone);
            } catch (\App\Services\Whatsapp\SalaryChanged $e) {
                // Onay beklerken hesap değişti (başka kayıt girdi) — yazılmaz, güncel kart gösterilir.
                return "⚠️ Bu arada hesap değişti, güncel hali:\n\n" . $this->saveEmployeeDraft($pending, $pending->phone, $e->draft);
            }
            $this->touchedPartyId = $partyId ?: $this->touchedPartyId;
            $this->committedPartyId = $partyId;
            $pending->update(['status' => 'confirmed']);

            return $text;
        }

        if (TradeDraft::handles($d) && ! in_array($kind, TradeDraft::ANSWER_KINDS, true)) {
            if ($question = TradeDraft::blocker($d) ?? ProjectChoice::blocker($d)) {
                return '❓ ' . $question;
            }
            [$text, $partyId] = TradeDraft::commit($d);
            $this->touchedPartyId = $partyId ?: $this->touchedPartyId;
            $this->committedPartyId = $partyId;
            $pending->update(['status' => 'confirmed']);

            return $text;
        }

        // Eksik varsa neyin eksik olduğu söylenir ("tamam" yazınca "onay bekleyen kayıt yok" denmesin).
        $gap = DraftGaps::reason($d);
        if ($gap['code'] === DraftGaps::AMOUNT) {
            return '❓ ' . DraftGaps::label($d) . ": tutar olmadan kaydedemiyorum.\n" . $gap['ask'];
        }
        // Maliyet kaydında proje/şube seçilmeden kayıt yok — *evet* menünün yerine geçmez (kullanıcı 22.10).
        if ($question = ProjectChoice::blocker($d)) {
            return '❓ ' . $question;
        }

        if ($kind !== ExpenseExtractor::KIND_EXPENSE) {
            if ($gap['code'] !== DraftGaps::CONFIRM) {
                return $gap['code'] === DraftGaps::PARTY
                    ? '❓ ' . $gap['ask']
                    : 'Önce ' . mb_strtolower(mb_substr($gap['ask'], 0, 1)) . mb_substr($gap['ask'], 1);
            }
            if ($kind === ExpenseExtractor::KIND_PAYMENT && $this->paymentContract($d)) {
                return $this->commitContractPayment($pending, $d, $this->paymentContract($d));
            }

            return $this->commitLedger($pending, $d, $kind);
        }

        if (! empty($d['settles_expense_id'])) {
            return $this->commitSettlement($pending, $d);
        }

        // Match-first; if no existing match but the AI proposed a name, create it on confirm
        // (firstOrCreate guards against duplicates).
        $projectId = $d['project_id'] ?? null;
        if ($projectId === null && ! empty($d['project_name'])) {
            $projectId = Project::firstOrCreate(['name' => $d['project_name']], ['status' => 'active'])->id;
        }

        // Gider kişiye bağlanmaz (28.10, giderden kişi sökümü): kişili kayıt fitToModules'ta alışa döner; buraya kişiyle
        // gelen olursa (son emniyet) kişi açılmaz, adı açıklamaya yazılır.
        $name = trim((string) (! empty($d['party_id']) ? Party::whereKey($d['party_id'])->value('name') : ($d['party_name'] ?? '')));
        $description = $d['description'] ?? null;
        if ($name !== '' && ! str_contains(mb_strtolower((string) $description), mb_strtolower($name))) {
            $description = trim($name . ' — ' . $description, ' —');
        }

        $categoryId = $d['category_id'] ?? null;
        if ($categoryId === null && ! empty($d['category_name'])) {
            $categoryId = ExpenseCategory::firstOrCreate(['name' => $d['category_name']])->id;
        }

        $this->committedPartyId = null;

        Expense::create([
            'project_id' => $projectId,
            'expense_category_id' => $categoryId,
            'expense_date' => $d['date'] ?? now()->format('Y-m-d'),
            'due_date' => $d['due_date'] ?? null,
            'amount' => Money::store((float) ($d['amount'] ?? 0)),
            'payment_status' => $this->isPaid($d) ? 'paid' : 'unpaid',
            'description' => $description,
            'notes' => 'WhatsApp üzerinden girildi.',
        ]);

        $pending->update(['status' => 'confirmed']);

        return '✅ Kaydedildi: ' . Money::format((float) ($d['amount'] ?? 0)) . ' ₺ — ' . ($description ?? 'gider');
    }

    /**
     * Sözleşmeli cariye ödeme → sözleşme ödemesi (contract_payments). Böylece sözleşme raporundaki
     * "Kalan Bakiye", dashboard ve cari ekstre AYNI rakamı gösterir (cari hareketine yazılsaydı
     * sadece ekstre düşerdi). Sözleşme oluşturma panelden; ödeme WhatsApp'tan.
     */
    private function commitContractPayment(WhatsappPendingExpense $pending, array $d, Contract $contract): string
    {
        $this->touchedPartyId = $contract->party_id ?: $this->touchedPartyId;
        $this->committedPartyId = $contract->party_id;

        if (($d['payment_type'] ?? null) === 'other') {
            return 'Çekle/senetle sözleşme ödemesini şimdilik panelden gir (Sözleşme → Ödemeler): vade ve çek no gerekiyor. Nakit/havale ise *nakit* ya da *havale* yaz.';
        }

        ContractPayment::create([
            'contract_id' => $contract->id,
            'payment_date' => $d['date'] ?? now()->format('Y-m-d'),
            'payment_type' => $this->contractPaymentType($d),
            'status' => 'paid',
            'amount' => Money::store((float) ($d['amount'] ?? 0)),
            'notes' => trim(($d['description'] ?? '') . ' (WhatsApp üzerinden girildi.)'),
        ]);

        $pending->update(['status' => 'confirmed']);

        return '✅ Kaydedildi. ' . $contract->title . ' — kalan: '
            . Money::format($contract->remainingPaymentAmount()) . ' ₺';
    }

    /** WhatsApp ödeme şekli → sözleşme ödeme tipi (Nakit / Havale-EFT). Söylenmediyse havale. */
    private function contractPaymentType(array $d): string
    {
        return ($d['payment_type'] ?? null) === 'cash' ? 'cash' : 'bank_transfer';
    }

    /**
     * Ödeme / satış / tahsilat → cari hareketi. Maliyete GİRMEZ; sadece cari bakiyesini değiştirir.
     */
    private function commitLedger(WhatsappPendingExpense $pending, array $d, string $kind): string
    {
        $party = $this->resolveParty($d);
        if (! empty($d['staff_hint']) && ! $party->is_employee) {
            $party->update(['is_employee' => true]); // "personelim Fatih'e avans" (Serkan 16.10)
        }
        $this->touchedPartyId = $party->id; // yeni açılan cari dahil — "5 bin daha verdi" buna bağlansın
        $this->committedPartyId = $party->id;
        $projectId = $d['project_id'] ?? null;
        if ($projectId === null && ! empty($d['project_name'])) {
            // Müşterinin şantiyesi (25.12 / 26.12): satışta yeni şantiye bu kişiye bağlanır.
            $projectId = \App\Support\Features::placeSaleCustomer() && in_array($kind, ProjectChoice::SALE_KINDS, true)
                ? \App\Support\SiteProjects::open((string) $d['project_name'], $party->id)->id
                : Project::firstOrCreate(['name' => $d['project_name']], ['status' => 'active'])->id;
        }

        $type = $this->ledgerType($d);
        $description = $d['description'] ?? null;
        if ($kind === ExpenseExtractor::KIND_DEBT_NOTE) {
            // Ekstrede "Satış/Alış" satırı olarak görünür; ne olduğu açıklamadan anlaşılsın.
            $note = ($d['debt_side'] ?? null) === 'payable' ? 'Borç kaydı' : 'Alacak kaydı';
            $description = $note . ($this->isTrivialDebtText($description) ? '' : ' — ' . $description);
        }
        if (($kind === ExpenseExtractor::KIND_PAYMENT && ! empty($d['advance']))
            || ($kind === ExpenseExtractor::KIND_COLLECTION && ($d['payment_purpose'] ?? null) === 'advance')) {
            $label = ($d['payment_purpose'] ?? null) === 'loan' ? 'Borç verildi' : 'Avans';
            // "Avans — Avans ödemesi" / "Borç verildi — Borç verildi" tekrarı olmasın.
            $word = $label === 'Avans' ? 'avans' : 'borç';
            $description = $description && mb_stripos($description, $word) !== false
                ? $description
                : $label . ($description ? ' — ' . $description : '');
        }

        if (OnBehalfChoice::isOnBehalf($d)) {
            $description = 'Adına ödendi' . ($description ? ' — ' . $description : '');
        }

        // Kayıtlı olmayan eski borcun ödemesi (Taner/Hazal): önce eski borç, sonra ödeme — bakiye 0, ekstrede geçmiş görünür.
        if (($missing = DraftGaps::unrecordedDebt($d)) > 0) {
            PartyLedgerEntry::create([
                'party_id' => $party->id,
                'entry_date' => $d['date'] ?? now()->format('Y-m-d'),
                'type' => PartyLedgerEntry::TYPE_PURCHASE,
                'description' => 'Borç kaydı — ödemeden önce kayıtlı değildi',
                'amount' => Money::store($missing),
                'notes' => 'WhatsApp üzerinden girildi.',
            ]);
        }

        // Satışta birden fazla iş sayıldıysa her biri ayrı satır; yoksa tek satır.
        $rows = ($kind === ExpenseExtractor::KIND_SALE && ! empty($d['items']))
            ? $d['items']
            : [['description' => $description, 'amount' => (float) ($d['amount'] ?? 0)]];

        $agreementId = PaymentAgreementChoice::agreementIdFor($d, $party);
        foreach ($rows as $row) {
            PartyLedgerEntry::create([
                'party_id' => $party->id,
                'project_id' => $projectId,
                'agreement_id' => $agreementId, // yalnız ödeme / tahsilatta dolu ("Hangisi için?")
                // Toplu ödeme (08.12): anlaşmalara en eski borçtan gösterimde dağılır (AgreementBalances::spread).
                'spread' => $agreementId === null && ! empty($d['agreement_spread'])
                    && in_array($kind, [ExpenseExtractor::KIND_PAYMENT, ExpenseExtractor::KIND_COLLECTION], true),
                'entry_date' => $d['date'] ?? now()->format('Y-m-d'),
                // Ödeme tarihi yalnız satış / alacak-borç kaydında (o sabah hatırlatılır, ödendiyse hatırlatılmaz).
                'due_date' => in_array($kind, [ExpenseExtractor::KIND_SALE, ExpenseExtractor::KIND_DEBT_NOTE, ExpenseExtractor::KIND_PURCHASE], true)
                    && empty($d['paid']) ? ($d['due_date'] ?? null) : null,
                'type' => $type,
                'payment_type' => $kind === ExpenseExtractor::KIND_SALE ? null : ($d['payment_type'] ?? null),
                'description' => $row['description'] ?: null,
                'amount' => Money::store((float) $row['amount']),
                'notes' => 'WhatsApp üzerinden girildi.',
            ]);
        }

        // Avanstan düşülen kısım için ikinci kez para yazılmaz; yalnız kalan kısım ödendi/tahsil edildi.
        $cashAmount = (float) ($d['amount'] ?? 0) - AdvanceOffset::used($d);

        // Peşin alış: alış + ödeme birlikte — borç oluşmaz ama ekstrede ne alındığı görünür.
        if ($kind === ExpenseExtractor::KIND_PURCHASE && ! empty($d['paid']) && $cashAmount > 0.009) {
            PartyLedgerEntry::create([
                'party_id' => $party->id,
                'entry_date' => $d['date'] ?? now()->format('Y-m-d'),
                'type' => PartyLedgerEntry::TYPE_PAYMENT,
                'payment_type' => $d['payment_type'] ?? null,
                'description' => 'Alış ödemesi' . ($description ? ' — ' . $description : ''),
                'amount' => Money::store($cashAmount),
                'notes' => 'WhatsApp üzerinden girildi.',
            ]);
        }

        // Peşin satış ("peynir sattım, parasını aldım"): satış + tahsilat birlikte — alacak oluşmaz ama ekstrede ne satıldığı görünür.
        if ($kind === ExpenseExtractor::KIND_SALE && ! empty($d['paid']) && $cashAmount > 0.009) {
            PartyLedgerEntry::create([
                'party_id' => $party->id,
                'entry_date' => $d['date'] ?? now()->format('Y-m-d'),
                'type' => PartyLedgerEntry::TYPE_COLLECTION,
                'payment_type' => $d['payment_type'] ?? null,
                'description' => 'Satış tahsilatı' . ($description ? ' — ' . $description : ''),
                'amount' => Money::store($cashAmount),
                'notes' => 'WhatsApp üzerinden girildi.',
            ]);
        }

        // Çekle ödeme (Faz F): her çek ödeme satırına bağlı "verildi" — cari Çekler bölümünde, vadeden önce hatırlatılır.
        // Çekle tahsilat (Yıldız 23.10): aynı yapı, tahsilat satırına bağlı "alındı".
        $checksSaved = match (true) {
            in_array($kind, [ExpenseExtractor::KIND_PAYMENT, ExpenseExtractor::KIND_PURCHASE], true) => IssuedChecks::store($d, $party, $projectId),
            $kind === ExpenseExtractor::KIND_COLLECTION, $kind === ExpenseExtractor::KIND_SALE && ! empty($d['paid'])
                => IssuedChecks::store($d, $party, $projectId, received: true),
            default => 0,
        };

        // Dekonttaki banka masrafı (FAST + BSMV): gider açıksa ayrı gider; kapalıysa özette söylendi, yazılmaz.
        if (($fee = (float) ($d['bank_fee'] ?? 0)) > 0 && \App\Support\Features::expenses()) {
            Expense::create([
                'expense_category_id' => ExpenseCategory::firstOrCreate(['name' => 'Banka masrafı'])->id,
                'expense_date' => $d['date'] ?? now()->format('Y-m-d'),
                'amount' => Money::store($fee),
                'payment_status' => 'paid',
                'description' => 'Banka masrafı (FAST + BSMV) — ' . $party->name,
                'notes' => 'WhatsApp üzerinden girildi (dekont).',
            ]);
        }

        $pending->update(['status' => 'confirmed']);

        // Personel ama maaşı bilinmiyor → hemen sor (Serkan 16.10): cevabı ("45 bin, ayın 5'i") karta yazılır, maaş günü
        // hatırlatması kurulur; sonra "maaşından ne kadar kaldı" hesaplanabilir.
        $ask = $party->is_employee && ! $party->salary_amount
            ? "\n\n👷 " . $party->name . " personel olarak kayıtlı. Aylık maaşı ne kadar, ayın kaçında ödüyorsun? (ör. *45 bin, ayın 5'i*) — avansları maaşından düşer, maaş gününde hatırlatırım."
            : '';

        $balance = TurnTrace::statement('WhatsappWebhookController::commitLedger', $party)['balance'];
        // Personelde "sana borcu" değil, avans dili: kaç avans aldı, maaşından ne kaldı.
        $line = $party->is_employee && $balance > 0.009
            ? $party->name . ' toplam ' . Money::format($balance) . ' ₺ avans aldı — maaşından düşülecek'
                . ($party->salary_amount ? ' (maaşından kalan ' . Money::format(max(0, (float) $party->salary_amount - $balance)) . ' ₺).' : '.')
            : $this->balanceLine($party->name, $balance);

        $checksLine = $checksSaved > 0 ? "\n🧾 {$checksSaved} çek kaydedildi — vadesinden önce hatırlatırım." : '';

        return '✅ Kaydedildi. ' . $line . $checksLine . $ask;
    }

    /** Eşleşen çek(ler): taslaktaki id listesi (eski taslakta tek check_id). */
    private static function clearedIds(array $d): array
    {
        return array_values(array_map('intval', (array) ($d['check_ids'] ?? (isset($d['check_id']) ? [$d['check_id']] : []))));
    }

    /**
     * Vadesi gelen çek eşleşti: kayıt yerine işaretleme teyidi — yeni tahsilat / ödeme / gider YAZILMAZ (para çek alındığı /
     * verildiği gün işlendi). Tek çek → "işaretlensin mi?"; birden çok (kişisiz "çek yattı") → numaralı liste.
     */
    private function saveCheckClearedDraft(?WhatsappPendingExpense $pending, string $phone, array $data): string
    {
        $direction = $data['direction'] ?? \App\Support\CheckSettleMatch::GIVEN;
        $done = \App\Support\CheckSettleMatch::doneWord($direction);
        $checks = \App\Models\Check::with('party')->whereKey(self::clearedIds($data))->get()->sortBy(fn ($c) => array_search($c->id, self::clearedIds($data)))->values();
        $when = $direction === \App\Support\CheckSettleMatch::RECEIVED ? 'alındığında' : 'verildiğinde';

        if ($checks->count() > 1) {
            $summary = '🧾 Vadesi gelen ' . ($direction === \App\Support\CheckSettleMatch::RECEIVED ? 'aldığın' : 'verdiğin') . " çekler:\n"
                . $checks->map(fn ($c, $i) => '*' . ($i + 1) . '* ' . \App\Support\CheckSettleMatch::line($c))->implode("\n")
                . "\nHangisi *{$done}*? Para çek {$when} deftere işlenmişti, tekrar yazılmaz.";
            $footer = "\n\nNumarasını yaz, *hepsi* ya da çek değilse *başka* yaz.";
        } else {
            $summary = '🧾 ' . ($checks->first() ? \App\Support\CheckSettleMatch::line($checks->first()) : 'Çek')
                . "\nÇek *{$done}* olarak işaretlensin mi? Bu para çek {$when} deftere işlenmişti, tekrar yazılmaz.";
            $footer = "\n\n*evet* / çek değilse *başka* yaz.";
        }
        if ($pending) {
            $pending->update(['extracted' => $data, 'summary' => $summary]);
        } else {
            WhatsappPendingExpense::create(['phone' => $phone, 'extracted' => $data, 'summary' => $summary, 'status' => 'awaiting_confirmation']);
        }
        $this->inboundKind = 'check_cleared';

        return $summary . $footer;
    }

    /** Çek(ler) ödendi / tahsil edildi: yalnız çekin durumu (sözleşmeye bağlıysa sözleşme ödemesi de) — para yazılmaz. */
    private function commitCheckCleared(WhatsappPendingExpense $pending): string
    {
        $ids = self::clearedIds($pending->extracted);
        if (count($ids) > 1 && empty($pending->extracted['chosen'])) {
            return '❓ Hangi çek? Numarasını yaz ya da *hepsi* yaz.';
        }
        $checks = \App\Models\Check::with(['party', 'contractPayment'])->whereKey($ids)->whereIn('status', ['issued', 'portfolio'])->get();
        if ($checks->isEmpty()) {
            $pending->update(['status' => 'cancelled']);

            return 'Bu çek artık bekleyenler arasında değil (zaten işaretlenmiş olabilir).';
        }
        // Yön işaretlemeden ÖNCE (sonra durum "tahsil edildi" olur, alınan çek "ödendi" diye yazılıyordu).
        $lines = $checks->map(fn ($c) => ($c->party?->name ?? 'Çek') . ' — ' . Money::format((float) $c->amount) . ' ₺ çek *'
            . \App\Support\CheckSettleMatch::doneWord($c->status === 'portfolio' ? \App\Support\CheckSettleMatch::RECEIVED : \App\Support\CheckSettleMatch::GIVEN) . '* olarak işaretlendi.')
            ->implode("\n");
        foreach ($checks as $check) {
            \App\Filament\Resources\Checks\Tables\ChecksTable::settle($check);
        }
        $pending->update(['status' => 'confirmed']);

        return '✅ ' . $lines . "\nBakiye değişmedi — para çek alındığında / verildiğinde işlenmişti.";
    }

    /** Basit onaylı taslak (hafıza): özet + teyit; eksik bilgi varsa yalnız soru. */
    private function saveConfirmDraft(?WhatsappPendingExpense $pending, string $phone, array $data, string $summary, ?string $question): string
    {
        $text = $question !== null ? '❓ ' . $question : $summary;
        $footer = $question !== null ? "\n\nCevabını yaz, vazgeçmek için *iptal*." : "\n\n*evet* / *iptal*";
        if ($question === null) {
            if ($pending) {
                $pending->update(['extracted' => $data, 'summary' => $summary]);
            } else {
                WhatsappPendingExpense::create(['phone' => $phone, 'extracted' => $data, 'summary' => $summary, 'status' => 'awaiting_confirmation']);
            }
        }

        return $text . $footer;
    }

    /**
     * Anlaşma taslağı: kart + (varsa) soru. Soru varken de saklanır — cevap ("çimento torba", "geç") aynı taslağa bağlansın.
     * Düzeltme turunda AI kalemleri/ödemeleri tekrarlamazsa öncekiler korunur (12 kalemli belge her turda yeniden yazılmasın).
     */
    private function saveAgreementDraft(?WhatsappPendingExpense $pending, string $phone, array $data): string
    {
        if ($pending && AgreementDraft::handles($pending->extracted)) {
            $prev = $pending->extracted;
            // "3 bodrum kapısı 5 iç kapı alacaklıyız" (22.10 Gül Mobilya): eski sözleşme, yalnız KALAN — kalemler cevaptakiler
            // (birleştirilmez), eski ödemeler alınmaz; sözleşmenin fiyat listesi fiyat bulmak için saklanır (applyRemaining).
            if (! empty($data['remaining_only']) && empty($prev['remaining_only'])) {
                $data['contract_items'] = $prev['agreement_items'] ?? [];
            } else {
                $data['agreement_items'] = AgreementDraft::mergeItems($prev['agreement_items'] ?? [], $data['agreement_items'] ?? []);
                if (empty($data['agreement_payments']) && ! empty($prev['agreement_payments'])) {
                    $data['agreement_payments'] = $prev['agreement_payments'];
                }
            }
            $data['remaining_only'] = ! empty($data['remaining_only']) || ! empty($prev['remaining_only']);
            $data['contract_items'] = $data['contract_items'] ?? $prev['contract_items'] ?? null;
            // Kişi: cevapta yeni ad söylendiyse o ("Hüseyin Yılmaz yeni cari"); hiç kişi yoksa öncekisi.
            if (empty($data['party_id']) && trim((string) ($data['party_name'] ?? '')) === '') {
                $data['party_id'] = $prev['party_id'] ?? null;
                $data['party_name'] = $prev['party_name'] ?? null;
                $data['party_said'] = $data['party_said'] ?? $prev['party_said'] ?? null;
                $data['party_certain'] = $data['party_certain'] ?? $prev['party_certain'] ?? null;
            }
            // Bölme seçeneği bekliyordu, AI cevapta planı tekrarlamadı → plan kalır (tutar/numara cevabı).
            if (empty($data['check_plan']) && empty($data['agreement_payments']) && in_array($prev['check_choice'] ?? null, ['split', 'amount'], true)) {
                $data['check_plan'] = $prev['check_plan'];
            }
            $data['party_confirmed'] = ! empty($data['party_confirmed'])
                || (! empty($prev['party_confirmed']) && ($prev['party_id'] ?? null) === ($data['party_id'] ?? null));
            $data['has_payments'] = ! empty($data['has_payments']) || ! empty($prev['has_payments']);
            $data['document_total'] = $data['document_total'] ?? $prev['document_total'] ?? null;
            foreach (['pages', 'agreement_notes', 'party_phone', 'party_address', 'next_items'] as $k) {
                $data[$k] = $data[$k] ?? $prev[$k] ?? null; // cevapta AI tekrarlamazsa kaybolmasın
            }
            $data['total_ok'] = ! empty($data['total_ok']) || ! empty($prev['total_ok']);
            $data['payments_skipped'] = ! empty($data['payments_skipped']) || ! empty($prev['payments_skipped']);
            foreach (['replace_choice', 'replace_ids', 'past_checks'] as $k) {
                $data[$k] = $data[$k] ?? $prev[$k] ?? null; // verilen karar düzeltme turunda kaybolmasın
            }
            $data['from_document'] = ! empty($data['from_document']) || ! empty($prev['from_document']);
            // Yön bir kez belli olduysa (kullanıcı "sattım" dedi ya da ilk cümle söyledi) düzeltme turunda yeniden sorulmaz (31.10).
            if (! empty($prev['direction_chosen']) && ! empty($data['agreement_direction_unclear'])
                || empty($prev['agreement_direction_unclear']) && ! empty($data['agreement_direction_unclear'])) {
                $data['agreement_direction'] = $prev['agreement_direction'] ?? $data['agreement_direction'] ?? null;
                $data['agreement_direction_unclear'] = false;
            }
            $data['direction_chosen'] = ! empty($data['direction_chosen']) || ! empty($prev['direction_chosen']);
            // AI cevapta projeyi tekrarlamazsa önceki (belgeden / menüden) kalır; "0 = genel" seçimi de kaybolmaz.
            if (empty($data['project_id']) && empty($data['project_name'])) {
                $data['project_id'] = $prev['project_id'] ?? null;
                $data['project_choice_done'] = ! empty($prev['project_choice_done']);
            }
        }
        $data = AgreementDraft::applyCheckPlan(AgreementDraft::applyRemaining($data));
        $question = AgreementDraft::question($data);
        $data['question'] = $question;
        // Proje menüsü yalnız sorular bitince (numara cevabı soruyla karışmasın).
        $data = $question === null ? ProjectChoice::prepare($data, $phone)
            : array_merge($data, ['project_suggested' => false, 'project_needed' => false]);
        $card = AgreementDraft::summary($data) . (($pl = ProjectChoice::lines($data)) ? "\n" . implode("\n", $pl) : '')
            // Aynı mesajdaki teslim ("…anlaştık, 3000 tuğla gitti", 31.10) görünsün — onaydan sonra sıradaki iş olarak işlenir.
            . (! empty($data['next_items']) ? "\n➡️ Sırada: " . ExpenseExtractor::nextItemsLabel($data['next_items']) . ' (bunu onaylayınca sorarım)' : '');
        // Kişi bilinmiyorsa kart anlamsız — yalnız soru.
        $summary = empty($data['party_id']) && trim((string) ($data['party_name'] ?? '')) === '' ? '❓ ' . $question
            : $card . ($question !== null ? "\n\n❓ " . $question : '');
        $footer = match (true) {
            $question !== null => "\n\nVazgeçmek için *iptal*.",
            ProjectChoice::menuShown($data) => '',
            default => "\n\nKaydedeyim mi? *evet* / *iptal*",
        };

        if ($pending) {
            $pending->update(['extracted' => $data, 'summary' => $summary]);
        } else {
            // Aynı cariye yeni sözleşme kartı: o carinin eski açık anlaşma kartları kapanır (22.10 Gül Mobilya üç kez atıldı — eskiler
            // "yarım kalan" diye hatırlatılıyordu).
            $party = mb_strtolower(trim(AgreementDraft::partyLabel($data)));
            WhatsappPendingExpense::where('phone', $phone)->where('status', 'awaiting_confirmation')->get()
                ->filter(fn ($p) => AgreementDraft::handles($p->extracted) && $party !== ''
                    && mb_strtolower(trim(AgreementDraft::partyLabel($p->extracted))) === $party)
                ->each(fn ($p) => $p->update(['status' => 'superseded']));
            WhatsappPendingExpense::create(['phone' => $phone, 'extracted' => $data, 'summary' => $summary, 'status' => 'awaiting_confirmation']);
        }

        return $summary . $footer;
    }

    /**
     * Anlaşmadan teslim taslağı: kart + (varsa) soru (hangi kalem / miktar / fiyat farkı). Düzeltme turunda AI kalemi tekrarlamazsa
     * önceki satırlar korunur, söylenen miktar/fiyat aynı kaleme işlenir.
     */
    private function saveAgreementDeliveryDraft(?WhatsappPendingExpense $pending, string $phone, array $data): string
    {
        // Proje mesajda geçmiyorsa AI'ın seçtiği proje yok sayılır — sorulur (22.10 Gül Mobilya: "320 dolap teslim aldım" → bir önceki
        // teslimatın projesi "Deneme Fatih" sessizce yazıldı). Menüden seçim ve önceki turun seçimi aşağıda korunur.
        if (! empty($data['project_id']) && empty($data['project_choice_done']) && ! $this->mentionsProject((int) $data['project_id'])) {
            $data['project_id'] = null;
        }
        if ($pending && AgreementDeliveryDraft::handles($pending->extracted)) {
            $prev = $pending->extracted['delivery_lines'] ?? [];
            $new = $data['delivery_lines'] ?? [];
            if ($new === []) {
                $data['delivery_lines'] = $prev;
                $data['delivery_candidates'] = $data['delivery_candidates'] ?: ($pending->extracted['delivery_candidates'] ?? []);
            } elseif (count($new) < count($prev)) {
                $byId = collect($new)->keyBy('agreement_item_id');
                $data['delivery_lines'] = array_map(fn ($l) => $byId->has($l['agreement_item_id'])
                    ? array_merge($l, array_filter($byId[$l['agreement_item_id']], fn ($v) => $v !== null)) : $l, $prev);
            }
            $data['project_id'] = $data['project_id'] ?? $pending->extracted['project_id'] ?? null;
            $data['project_choice_done'] = ! empty($data['project_choice_done']) || ! empty($pending->extracted['project_choice_done']);
        }
        $data = AgreementDeliveryDraft::prepare($data);
        if (($data['delivery_lines'] ?? []) === []) {
            // Listede olmayan kalem: tahmin yok — kullanıcıya anlaşmayı sor (taslak açılmaz).
            return 'Bu teslimatı hangi anlaşmaya yazacağımı bulamadım. Kimden ne geldiğini anlaşmadaki adıyla yazar mısın? '
                . '(Anlaşma dışıysa tutarıyla: "Kuşaktan 20 m³ beton aldım 80 bin")';
        }
        $question = AgreementDeliveryDraft::question($data);
        $data['question'] = $question;
        // Projesiz anlaşmadan gelen mal: proje sorulur (anlaşmanın projesi varsa oraya, sorulmaz). Sorular bitince.
        // Her zaman sorulur (kullanıcı 22.10); anlaşmanın projesi menüde "(anlaşmadaki)" işaretli, seçim kullanıcının.
        $data['project_hint'] = AgreementDeliveryDraft::agreementProjectId($data);
        $data = $question === null ? ProjectChoice::prepare($data, $phone)
            : array_merge($data, ['project_suggested' => false, 'project_needed' => false]);
        $summary = ! empty(array_filter(array_column($data['delivery_lines'], 'agreement_item_id')))
            ? AgreementDeliveryDraft::summary($data) . (($pl = ProjectChoice::lines($data)) && ProjectChoice::menuShown($data) ? "\n" . implode("\n", $pl) : '')
                . ($question !== null ? "\n\n❓ " . $question : '')
            : '❓ ' . $question;
        $footer = match (true) {
            $question !== null => "\n\nVazgeçmek için *iptal*.",
            ProjectChoice::menuShown($data) => '',
            default => "\n\nKaydedeyim mi? *evet* / *iptal*",
        };

        if ($pending) {
            $pending->update(['extracted' => $data, 'summary' => $summary]);
        } else {
            WhatsappPendingExpense::create(['phone' => $phone, 'extracted' => $data, 'summary' => $summary, 'status' => 'awaiting_confirmation']);
        }

        return $summary . $footer;
    }

    /** Personel ayarı / maaş taslağı: özet + teyit (eksikse soru). */
    private function saveEmployeeDraft(?WhatsappPendingExpense $pending, string $phone, array $data): string
    {
        $data = EmployeeDraft::withFingerprint($data); // kart = kayıt: onayda yeniden hesaplanır
        $question = EmployeeDraft::blocker($data);
        $summary = $question !== null && ! EmployeeDraft::party($data) && empty($data['party_name'])
            ? '❓ ' . $question
            : EmployeeDraft::summary($data) . (($pl = ProjectChoice::lines($data)) ? "\n" . implode("\n", $pl) : '')
                . ($question !== null ? "\n❓ " . $question : '');
        $footer = $question !== null
            ? "\n\nCevabını yaz, vazgeçmek için *iptal*."
            : (ProjectChoice::menuShown($data) ? '' : "\n\nKaydedeyim mi? *evet*");

        if ($pending) {
            $pending->update(['extracted' => $data, 'summary' => $summary]);
        } else {
            WhatsappPendingExpense::create(['phone' => $phone, 'extracted' => $data, 'summary' => $summary, 'status' => 'awaiting_confirmation']);
        }

        return $summary . $footer;
    }

    /** Stoklu satış taslağı: soru türleri doğrudan cevaplanır; kayıt türleri özet + teyit (eksik varsa soru). */
    private function saveTradeDraft(?WhatsappPendingExpense $pending, string $phone, array $data): string
    {
        if (in_array($this->kind($data), TradeDraft::ANSWER_KINDS, true)) {

            return TradeDraft::answer($data);
        }

        $question = TradeDraft::blocker($data) ?? ProjectChoice::blocker($data);
        // Sayım / ayar: eksik varsa (ürün, adet) yalnız soru — özet ürünsüz kurulamaz.
        $summary = $question !== null && in_array($this->kind($data), [ExpenseExtractor::KIND_STOCK_COUNT, ExpenseExtractor::KIND_STOCK_SETTING], true)
            ? '❓ ' . $question
            : TradeDraft::summary($data) . (($pl = ProjectChoice::lines($data)) ? "\n" . implode("\n", $pl) : '')
                . ($question !== null && ProjectChoice::blocker($data) === null ? "\n❓ " . $question : '');
        if ($question === null && (float) ($data['amount'] ?? 0) >= self::WORDS_FROM) {
            $summary .= "\n💬 Yazıyla: *" . Money::words((float) $data['amount']) . ' lira*';
        }
        // Aynı mesajdaki ikinci iş görünsün (buildSummary'deki gibi) — kullanıcı unutulduğunu sanıp tekrar yazmasın.
        if (! empty($data['next_items']) && ! str_starts_with($summary, '❓')) {
            $summary .= "\n➡️ Sırada: " . ExpenseExtractor::nextItemsLabel($data['next_items']) . ' (bunu onaylayınca sorarım)';
        }
        $footer = $question !== null
            ? "\n\nCevabını yaz, vazgeçmek için *iptal*."
            : (ChatAssistant::enabled()
                ? (ProjectChoice::menuShown($data) ? '' : "\n\nKaydedeyim mi? *evet*")
                : "\n\n✅ Onaylamak için *evet*, vazgeçmek için *iptal* yaz.");

        if ($pending) {
            $pending->update(['extracted' => $data, 'summary' => $summary]);
        } else {
            WhatsappPendingExpense::create(['phone' => $phone, 'extracted' => $data, 'summary' => $summary, 'status' => 'awaiting_confirmation']);
        }

        return $summary . $footer;
    }

    /**
     * Hatırlatma taslağı: hatırlatma saatleri KODDA hesaplanır (Reminder::alarmsFor) ve özette
     * gösterilir — kural her seferinde aynı uygulansın, kullanıcı ne zaman hatırlatılacağını görsün.
     */
    private function saveReminderDraft(?WhatsappPendingExpense $pending, string $phone, array $data): string
    {
        // Personelin maaş hatırlatması = kartın maaş günü (tek doğru yer kart; hatırlatma ondan kurulur).
        if (! empty($data['event_date']) && ($employee = EmployeeDraft::salaryReminderParty($data))) {
            $out = $this->saveDraft($pending, $phone, array_filter([
                'kind' => ExpenseExtractor::KIND_EMPLOYEE_SETTING,
                'party_id' => $employee->id,
                'salary_day' => \Illuminate\Support\Carbon::parse($data['event_date'])->day,
                'salary_amount' => (float) ($data['amount'] ?? 0) > 0 ? (float) $data['amount'] : null,
                'confidence' => 'high',
            ], fn ($v) => $v !== null));

            return is_array($out) ? implode("\n\n", $out) : $out;
        }
        // Kayıtlı hatırlatmayı değiştirme ("hatırlatmaları 10'da yap", Ferhat 25.10): eski/yeni kartı, onayla AYNI kayıt değişir.
        $target = Reminders::target($data, $phone);
        if (! $target) {
            $data['updates_reminder_id'] = null;
        }
        $reminder = $target ? Reminders::updated($target, $data) : Reminders::fromDraft($data, $phone);
        $data['question'] = null;

        $text = $reminder->next_fire_at
            ? ($target ? Reminders::changeSummary($target, $reminder) : Reminders::summary($reminder))
                . "\n\n✅ Onaylamak için *evet*, vazgeçmek için *iptal* yaz."
            : "❓ Bu zaman geçmiş görünüyor. Ne zaman hatırlatayım?\nVazgeçmek için *iptal*.";

        if ($pending) {
            $pending->update(['extracted' => $data, 'summary' => $text]);
        } else {
            WhatsappPendingExpense::create(['phone' => $phone, 'extracted' => $data, 'summary' => $text, 'status' => 'awaiting_confirmation']);
        }

        return $text;
    }

    private function commitReminder(WhatsappPendingExpense $pending, array $d): string
    {
        if ($target = Reminders::target($d, $pending->phone)) {
            $updated = Reminders::updated($target, $d);
            if (! $updated->next_fire_at) {
                return '❓ Bu zaman geçmiş görünüyor. Ne zaman hatırlatayım?';
            }
            $target->fill($updated->only(['text', 'event_date', 'event_time', 'notify_time', 'lead_minutes', 'anchor_day', 'repeat']));
            $target->forceFill(['next_fire_at' => $updated->next_fire_at, 'attempts' => 0, 'status' => 'active'])->save();
            $pending->update(['status' => 'confirmed']);

            return '✅ Hatırlatma güncellendi: ' . $target->text
                . "\n⏰ Sıradaki hatırlatma: " . Reminders::when($target->next_fire_at)
                . "\nTüm hatırlatmaların için *hatırlatmalarım* yaz.";
        }
        if (empty($d['event_date'])) {
            return '❓ Ne zaman hatırlatayım?';
        }

        $reminder = Reminders::fromDraft($d, $pending->phone);
        if (! Reminders::schedulable($reminder)) {
            return '❓ Bu zaman geçmiş görünüyor. Ne zaman hatırlatayım?';
        }

        // Erteleme ("yarın tekrar hatırlat"): az önce gönderilen aynı hatırlatma cevaplanmış sayılır — ama
        // olayın kalan hatırlatması varsa (düğünün "o gün" hatırlatması) o korunur, sadece işaretlenir.
        $previous = Reminder::awaitingReply($reminder->phone);
        if ($previous && mb_strtolower($previous->text) === mb_strtolower($reminder->text)) {
            $previous->next_fire_at
                ? $previous->update(['acknowledged_at' => now()])
                : $previous->acknowledge();
        }

        $reminder->save();
        $pending->update(['status' => 'confirmed']);

        if ($reminder->tracked) {
            return Reminders::savedText($reminder); // sorusuz kurulan (ajan): kart yok, ne kurulduğu tek bakışta
        }

        return '✅ Tamam, hatırlatacağım: ' . $reminder->text
            . "\n⏰ İlk hatırlatma: " . Reminders::when($reminder->next_fire_at)
            . "\nTüm hatırlatmaların için *hatırlatmalarım* yaz.";
    }

    /** Alacak/borç kaydında yön belirsiz (AI tahmin etmedi) — kullanıcıya sorulur. */
    private function needsDebtSide(array $d): bool
    {
        return DraftGaps::needsDebtSide($d);
    }

    /** Hâlâ ödenmemiş (unpaid / partial) gider; değilse null. */
    private function openExpense(int $id): ?Expense
    {
        return TurnTrace::read('openExpense', fn () => Expense::whereKey($id)->whereIn('payment_status', ['unpaid', 'partial'])->first(), ['expense_id' => $id]);
    }

    /** "Kirayı ödedim" → açık borcun ödemesi (yeni gider açılmaz); kısmi ödemede kalan gösterilir. */
    private function buildSettlementSummary(array $d, Expense $open): string
    {
        $amount = (float) $d['amount'];
        $remaining = (float) $open->amount - $amount;
        $who = '';

        $lines = ['💸 *Borç ödemesi — kontrol et:*'];
        $lines[] = '• Borç: ' . $open->expense_date->format('d.m.Y') . ' — ' . ($open->description ?: 'gider')
            . ' (' . Money::format((float) $open->amount) . ' ₺' . $who . ')';
        $lines[] = '• Ödenen: ' . Money::format($amount) . ' ₺';
        $lines[] = $remaining >= 0.01
            ? '• Kalan borç: ' . Money::format($remaining) . ' ₺'
            : '• Borç kapanır ✅';
        // Kişisiz borç + ödemede isim var ("Tuncay'a kira ödedim") → isim özette görünür (Arda'da görünmediği için kullanıcı
        // eşleşmeyi tanımadı, "yeni" deyip kirayı ikinci kez yazdı). 28.10: gider kişiye bağlanmaz, yalnız gösterilir.
        $payee = $this->existingParty($d)?->name ?? ($d['party_name'] ?? null);
        if ($payee) {
            $lines[] = '• Kime: *' . $payee . '*';
        }
        $lines[] = 'Yeni gider açılmaz (bu masraf zaten yazılı).';

        return implode("\n", $lines);
    }

    /**
     * Açık borcu öde: tamamı → gider "ödendi"; kısmi → gider ikiye bölünür (ödenen kısım "ödendi" +
     * kalan "ödenmedi"). Toplam gider değişmez — maliyet iki kez sayılmaz, kalan borç doğru görünür.
     * Gider tablosunda "ödenen tutar" alanı olmadığı için kısmi ödeme bölmeyle tutulur.
     */
    private function commitSettlement(WhatsappPendingExpense $pending, array $d): string
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($pending, $d) {
            $open = Expense::whereKey($d['settles_expense_id'])->whereIn('payment_status', ['unpaid', 'partial'])->lockForUpdate()->first();
            if (! $open) {
                return 'Bu borç bu arada kapanmış görünüyor. Yeni gider olarak yazmak için tekrar gönder.';
            }
            // "Son kaydı sil" bu ödemeyi geri alabilsin: borcun ödeme öncesi hâli (kalan parça ayrıca 'expense' olarak kaydolur).
            if (self::$recording !== null) {
                self::$recording[] = ['settle', $open->id, (string) $open->amount, $open->payment_status];
            }

            $paid = (float) $d['amount'];
            $remaining = round((float) $open->amount - $paid, 2);

            // 28.10: gidere kişi bağlanmaz (giderden kişi sökümü) — eskiden ödeme yapılan kişi burada gidere eklenirdi.
            if ($remaining < -0.01) {
                return 'Ödenen tutar borçtan fazla. Tutarı kontrol edip tekrar yazar mısın?';
            }

            if ($remaining >= 0.01) {
                $open->replicate()->fill([
                    'amount' => Money::store($remaining),
                    'payment_status' => 'unpaid',
                    'description' => str_ends_with((string) $open->description, '(kalan)')
                        ? $open->description
                        : trim(($open->description ?: 'Gider') . ' (kalan)'),
                ])->save();
                $open->amount = Money::store($paid);
            }
            $open->payment_status = 'paid';
            $open->save();
            $this->committedPartyId = null;

            $pending->update(['status' => 'confirmed']);

            return $remaining >= 0.01
                ? '✅ ' . Money::format($paid) . ' ₺ ödendi. Kalan borç: ' . Money::format($remaining) . ' ₺ (' . ($open->description ?: 'gider') . ')'
                : '✅ Borç kapandı: ' . ($open->description ?: 'gider') . ' — ' . Money::format($paid) . ' ₺';
        });
    }

    /** "Alacak", "Borç kaydı" gibi açıklama yeni bilgi taşımaz — "Alacak kaydı — Alacak" tekrarı olmasın. */
    private function isTrivialDebtText(?string $text): bool
    {
        $t = trim(mb_strtolower(strtr((string) $text, ['İ' => 'i', 'I' => 'ı'])));

        return $t === '' || in_array($t, ['alacak', 'borç', 'borc', 'alacak kaydı', 'borç kaydı', 'alacağım', 'borcum'], true);
    }

    private const LEDGER_TYPES = [
        ExpenseExtractor::KIND_PAYMENT => PartyLedgerEntry::TYPE_PAYMENT,
        ExpenseExtractor::KIND_SALE => PartyLedgerEntry::TYPE_SALE,
        ExpenseExtractor::KIND_COLLECTION => PartyLedgerEntry::TYPE_COLLECTION,
    ];

    /**
     * Alacak/borç kaydı ("Ali'den 40 bin alacağım var") yalnız cari bakiyesini değiştirir: alacak →
     * satış satırı (cari borçlanır), borç → alış satırı. İkisi de maliyete/rapora girmez.
     */
    private function ledgerType(array $d): string
    {
        if ($this->kind($d) === ExpenseExtractor::KIND_DEBT_NOTE) {
            return ($d['debt_side'] ?? null) === 'payable' ? PartyLedgerEntry::TYPE_PURCHASE : PartyLedgerEntry::TYPE_SALE;
        }
        if ($this->kind($d) === ExpenseExtractor::KIND_PURCHASE) {
            return PartyLedgerEntry::TYPE_PURCHASE;
        }

        return self::LEDGER_TYPES[$this->kind($d)];
    }

    /**
     * Teyit metni — tür gider değilse cari hareketi özeti (yön + bakiye öncesi/sonrası).
     */
    private function buildSummary(array $d): string
    {
        $kind = $this->kind($d);
        if ($kind !== ExpenseExtractor::KIND_EXPENSE) {
            return $this->buildLedgerSummary($d, $kind);
        }
        if (! empty($d['settles_expense_id']) && ($open = $this->openExpense((int) $d['settles_expense_id']))) {
            return $this->buildSettlementSummary($d, $open);
        }

        // Sade kart (kullanıcı 20.10: "cevaplar çok uzun"): tutar + açıklama + durum tek satırda; boş alan ("Cari: —",
        // "Kategori: —") ve bugünün tarihi yazılmaz. Proje / şube menüsü genel mekanizmada (ProjectChoice::lines, özetin sonuna).
        $party = $d['party_id'] ? Party::find($d['party_id']) : null;
        $partyText = $party?->name ?? (! empty($d['party_name']) ? $d['party_name'] . ' (yeni)' : null);
        $category = $d['category_id'] ? ExpenseCategory::find($d['category_id']) : null;
        $categoryText = $category?->name ?? (! empty($d['category_name']) ? $d['category_name'] . ' (yeni)' : null);

        $lines = [];
        $lines[] = '📝 *Gider*: ' . Money::format((float) ($d['amount'] ?? 0)) . ' ₺'
            . (! empty($d['description']) ? ' — ' . $d['description'] : '')
            . ' · ' . ($this->isPaid($d) ? 'ödendi' : 'ödenmedi (borç)')
            . (($d['confidence'] ?? 'high') === 'low' ? "\n⚠️ Tutardan emin değilim, doğrular mısın?" : '');
        if (($d['paid'] ?? null) === null) {
            $lines[] = '• Ödemediysen *ödenmedi* yaz.';
        }
        if (($date = self::dateLine($d)) !== '') {
            $lines[] = $date;
        }
        if ($categoryText !== null) {
            $lines[] = '• Kategori: ' . $categoryText;
        }
        if ($partyText !== null) {
            $lines[] = '• Kişi: ' . $partyText;
        }

        if (! empty($d['due_date'])) {
            $lines[] = '• Ödeme tarihi: ' . \Illuminate\Support\Carbon::parse($d['due_date'])->locale('tr')->translatedFormat('j F Y');
        }

        // Stoklu firmada firmadan ürünsüz alış: ne alındığı sorulur (engellemez) — stoktakiler stoğa girsin (Akkuş 18.10 Bizim Toptan).
        if (! empty($d['supplier_name'])) {
            $lines[] = '• Firma: ' . $d['supplier_name'] . ' (peşin ödendiği için hesap açılmaz)';
            if (empty($d['is_service'])) {
                $lines[] = self::WHAT_BOUGHT;
            }
        }


        // Sözleşmeli cariye gider: işin maliyeti zaten sözleşmede → çift maliyet riski.
        if ($party && $this->activeContracts($party)->isNotEmpty()) {
            $lines[] = '';
            $lines[] = '⚠️ ' . $party->name . ' ile sözleşmen var. Bu, sözleşmedeki işin parasıysa *iptal* yaz ve '
                . 'ödeme olarak gönder (ör. "… ödedim"), yoksa maliyet iki kez sayılır. Sözleşme dışı ek işse devam et.';
        }


        if (! empty($d['question'])) {
            $lines[] = '';
            $lines[] = '❓ ' . $d['question'] . ' (cevabını yazıp tekrar gönderebilirsin)';
        }

        return implode("\n", $lines);
    }

    /**
     * Ödeme/satış/tahsilat teyidi. Yön açıkça yazılır ("Sen → Ahmet" / "Ahmet → sana") —
     * "ödedim" ile "ödedi" tek harf; AI yanlış anlarsa müteahhit burada görür.
     */
    private function buildLedgerSummary(array $d, string $kind): string
    {
        $amount = (float) ($d['amount'] ?? 0);
        $party = $this->existingParty($d);
        $name = $party?->name ?? ($d['party_name'] ?? null);

        if ($name === null) {
            return '❓ ' . ($d['question'] ?: match (true) {
                $kind === ExpenseExtractor::KIND_DEBT_NOTE && ($d['debt_side'] ?? null) === 'payable' => 'Kime borcun var? Adını yazar mısın?',
                $kind === ExpenseExtractor::KIND_DEBT_NOTE && ($d['debt_side'] ?? null) === 'unclear' => 'Kiminle olan borç/alacak? Adını yazar mısın?',
                $kind === ExpenseExtractor::KIND_DEBT_NOTE => 'Kimden alacağın var? Adını yazar mısın?',
                default => 'Kime/kimden olduğunu yazar mısın? (kişi ya da firma adı)',
            });
        }

        $staff = self::isStaff($d, $party);
        $label = $party ? $name . ($staff && ! $party->is_employee ? ' 👷 (personel olarak işaretlenecek)' : '')
            : $name . ($staff ? ' 👷 (yeni personel)' : ' (yeni kişi)');
        if (DraftGaps::needsSaleOrPurchase($d)) {
            return '📦 ' . $label . ': ' . Money::format($amount) . ' ₺' . (! empty($d['description']) ? ', ' . $d['description'] : '')
                . " — *kim kime verdi?*\n• Sen mi ona götürdün (*sattım* → " . $name . ' sana borçlanır), yoksa ondan mı aldın (*aldım* → sen ona borçlanırsın)?';
        }
        $before = $party ? TurnTrace::statement('WhatsappWebhookController::buildLedgerSummary', $party)['balance'] : 0.0;
        $used = AdvanceOffset::used($d);
        // Ekstre konvansiyonu: bakiye > 0 → cari bize borçlu, < 0 → biz cariye borçluyuz.
        $after = match ($kind) {
            ExpenseExtractor::KIND_PAYMENT => $before + $amount - DraftGaps::unrecordedDebt($d),
            ExpenseExtractor::KIND_SALE => ! empty($d['paid']) ? $before + $used : $before + $amount,
            ExpenseExtractor::KIND_COLLECTION => $before - $amount,
            ExpenseExtractor::KIND_DEBT_NOTE => ($d['debt_side'] ?? null) === 'payable' ? $before - $amount : $before + $amount,
            ExpenseExtractor::KIND_PURCHASE => ! empty($d['paid']) ? $before - $used : $before - $amount,
        };

        $lines = [];
        // Açıklama başlık satırında ("— 200 m² fayans"); yalnız kişi adı / "iş" / "ödeme" gibi boş sözse yazılmaz.
        $desc = trim((string) ($d['description'] ?? ''));
        $inline = $desc !== '' && in_array($kind, [ExpenseExtractor::KIND_PAYMENT, ExpenseExtractor::KIND_PURCHASE, ExpenseExtractor::KIND_SALE,
            ExpenseExtractor::KIND_COLLECTION], true) && ($kind !== ExpenseExtractor::KIND_SALE || empty($d['items']));
        $headDesc = $inline && ! self::saidInMeaning($desc, $name . ' iş işi işçilik ödeme ödemesi alış alışı satış tahsilat avans avansı verilen')
            ? ' — ' . $desc : '';
        if ($kind === ExpenseExtractor::KIND_PAYMENT) {
            $type = OnBehalfChoice::isOnBehalf($d) ? ' · onun adına (hesabına yazılır)' : (! empty($d['advance']) ? match (true) {
                ($d['payment_purpose'] ?? null) === 'loan' => ' · borç verdin (geri alacaksın)',
                $staff => ' · maaş avansı (maaşından düşülür)',
                default => ' · önceden ödeme (iş/mal sonra)',
            } : '');
            // Açıklama türle aynı anlamdaysa ("Önceden ödeme" + " · önceden ödeme (iş/mal sonra)") bir kez yazılır (25.10).
            if ($type !== '' && $headDesc !== '' && self::saidInMeaning($desc, $type . ' peşin önceden ödeme ödemesi verilen')) {
                $headDesc = '';
            }
            $lines[] = '💸 *Sen* → ' . $label . ': ' . Money::format($amount) . ' ₺ '
                . (! empty($d['debt_repayment']) ? '*borcunu ödedin*' : 'ödedin') . $headDesc . $type;
            if (($missing = DraftGaps::unrecordedDebt($d)) > 0) {
                $lines[] = 'ℹ️ Bu borç kayıtlı değildi' . ($missing < $amount ? ' (' . Money::format($amount - $missing) . ' ₺ kayıtlıydı)' : '')
                    . ' — ekstreye eski borç ' . Money::format($missing) . ' ₺ + ödeme olarak yazarım.';
            }
            if ($this->needsContractChoice($d)) {
                $lines[] = $name . ' ile birden fazla sözleşmen var. Hangisine ödedin?';
                foreach ($this->activeContracts($party) as $i => $c) {
                    $lines[] = '   ' . ($i + 1) . ') ' . $c->title . ' — kalan ' . Money::format($c->remainingPaymentAmount());
                }

                return implode("\n", $lines);
            }
            if ($contract = $this->paymentContract($d)) {
                $remaining = $contract->remainingPaymentAmount();
                $lines[] = '📄 Sözleşme: ' . $contract->title . ' (kalan ' . Money::format($remaining)
                    . ' → ' . Money::format(max(0, $remaining - $amount)) . ')';
                $lines[] = '• Şekli: ' . ContractPayment::PAYMENT_TYPES[$this->contractPaymentType($d)]
                    . (empty($d['payment_type']) ? '  (nakitse *nakit* yaz)' : '');
                if ($amount > $remaining + 0.01) {
                    $lines[] = '⚠️ Ödeme sözleşmenin kalanından fazla.';
                }
            }
            if ($this->needsPaymentChoice($d)) {
                $lines[] = 'Ona açık borcun görünmüyor. *Ne için verdin?*';
                $lines[] = '(ör. "sıva yaptırdım", "iş yaptıracağım, önceden verdim", "borç verdim, geri alacağım")';
                if (! empty($d['party_check'])) { // erken dönüşte isim sorusu kaybolmasın
                    $lines[] = '❓ "' . $d['party_said'] . '" yazdın, *' . $name . '* ile eşleştirdim. *Aynı kişi mi?* Değilse *yeni* yaz.';
                }

                return implode("\n", $lines);
            }
            // Niyet (önceden ödeme / borç / maaş avansı) başlık satırının sonunda — yanlışsa kullanıcı düzeltsin.
        } elseif ($kind === ExpenseExtractor::KIND_SALE) {
            // Günlük dil + tek satır (kullanıcı 20.10: "avans demesine gerek yok"; "yeni para yaz" satırı gereksiz —
            // ayrıca para aldıysa kendisi yazar, AdvanceOffset::DECLINE anlar).
            $rest = $amount - $used;
            $lines[] = '🧾 *Satış* → ' . $label . ': ' . Money::format($amount) . ' ₺' . $headDesc
                . match (true) {
                    $used >= $amount - 0.009 => ' · önceden aldığın paradan düşüldü',
                    $used > 0 => ' · ' . Money::format($used) . ' ₺ önceden aldığın paradan, kalan ' . Money::format($rest) . ' ₺ '
                        . (! empty($d['paid']) ? 'alındı' : 'sana borç'),
                    ! empty($d['paid']) => ' (parası alındı)',
                    default => ' (sana borçlandı)',
                };
            foreach ($d['items'] ?? [] as $item) {
                $lines[] = '   • ' . ($item['description'] ?: '—') . ': ' . Money::format((float) $item['amount']) . ' ₺';
            }
        } elseif ($kind === ExpenseExtractor::KIND_PURCHASE && DraftGaps::needsPaidAnswer($d)) {
            return '🛒 *Alış* ← ' . $label . ': ' . Money::format($amount) . ' ₺'
                . (! empty($d['description']) ? "\n• Açıklama: " . $d['description'] : '')
                . self::dateLine($d, "\n")
                . "\n❓ *Ödedin mi?* *ödedim* (peşin) ya da *veresiye* (sonra ödeyeceğim) yaz."
                . (! empty($d['party_check']) ? "\n❓ \"" . $d['party_said'] . '" yazdın, *' . $name . '* ile eşleştirdim. *Aynı kişi mi?* Değilse *yeni* yaz.' : '');
        } elseif ($kind === ExpenseExtractor::KIND_PURCHASE) {
            $rest = $amount - $used;
            $lines[] = '🛒 *Alış* ← ' . $label . ': ' . Money::format($amount) . ' ₺' . $headDesc
                . match (true) {
                    $used >= $amount - 0.009 => ' · önceki ödemeden düşüldü',
                    $used > 0 => ' · ' . Money::format($used) . ' ₺ önceki ödemeden, kalan ' . Money::format($rest) . ' ₺ '
                        . (! empty($d['paid']) ? 'ödendi' : 'ona borç'),
                    ! empty($d['paid']) => ' (ödendi)',
                    default => ' (ona borçlandın)',
                };
            // Hizmet (nakliye, işçilik, tamir) mal değil — "Ne aldın?" sorulmaz (Yeni Yapı 19.10 22:37 "Nakliyeciye 20 bin ödedim").
            if (TradeDraft::enabled() && empty($d['items']) && empty($d['is_service']) && ! TradeDraft::mentionedProduct((string) ($d['description'] ?? ''))) {
                $lines[] = self::WHAT_BOUGHT; // ne alındı? (engellemez) — stoktakiler stoğa girer
            }
            // Sözleşmeli cariden alış: işin bedeli zaten sözleşmede → çift maliyet riski.
            if ($party && $this->activeContracts($party)->isNotEmpty()) {
                $lines[] = '⚠️ ' . $party->name . ' ile sözleşmen var. Bu, sözleşmedeki işin parasıysa *iptal* yaz ve '
                    . 'ödeme olarak gönder (ör. "… ödedim"), yoksa iki kez sayılır. Sözleşme dışı ek işse devam et.';
            }
        } elseif ($kind === ExpenseExtractor::KIND_DEBT_NOTE && $this->needsDebtSide($d)) {
            return '📒 ' . $label . ': ' . Money::format($amount) . " ₺ — *kim kime borçlu?*\n"
                . '• ' . $name . ' mi sana borçlu, yoksa sen mi ona borçlusun?';
        } elseif ($kind === ExpenseExtractor::KIND_DEBT_NOTE) {
            $lines[] = ($d['debt_side'] ?? null) === 'payable'
                ? '📒 *Borç kaydı*: ' . $label . ' → sen ona ' . Money::format($amount) . ' ₺ borçlusun'
                : '📒 *Alacak kaydı*: ' . $label . ' → sana ' . Money::format($amount) . ' ₺ borçlu';
        } elseif ($kind === ExpenseExtractor::KIND_COLLECTION && ($d['payment_purpose'] ?? null) === 'advance') {
            // Müşteri avansı: para geldi, mal/iş borcu bizde — ekstrede müşteri alacaklı görünür.
            $lines[] = '💰 *Peşin para* ← ' . $label . ': ' . Money::format($amount) . ' ₺ aldın' . $headDesc . ' · mal/iş sonra verilecek';
        } else {
            $lines[] = '💰 ' . $label . ' → *sana*: ' . Money::format($amount) . ' ₺ ödedi' . $headDesc;
        }

        if (! empty($d['description']) && ($kind !== ExpenseExtractor::KIND_SALE || empty($d['items']))
            && ! ($kind === ExpenseExtractor::KIND_DEBT_NOTE && $this->isTrivialDebtText($d['description']))
            && ! $inline) {
            $lines[] = '• Açıklama: ' . $d['description'];
        }
        if (($date = self::dateLine($d)) !== '') {
            $lines[] = $date;
        }
        if (! empty($d['due_date']) && in_array($kind, [ExpenseExtractor::KIND_SALE, ExpenseExtractor::KIND_DEBT_NOTE, ExpenseExtractor::KIND_PURCHASE], true)) {
            $lines[] = '• Ödeme tarihi: ' . \Illuminate\Support\Carbon::parse($d['due_date'])->locale('tr')->translatedFormat('j F Y');
        }
        if (! empty($d['payment_type']) && $d['payment_type'] !== 'other' && ! $this->paymentContract($d)) {
            $lines[] = '• Şekli: ' . (self::PAYMENT_TYPE_LABELS[$d['payment_type']] ?? $d['payment_type']);
        }
        if (! ProjectChoice::applies($d) && ($project = ! empty($d['project_id']) ? Project::find($d['project_id']) : null)) {
            $lines[] = '• ' . \App\Support\Labels::project() . ': ' . $project->name; // ödeme/tahsilatta yalnız bilgi
        }
        if (! empty($d['paid_from_habit'])) {
            $lines[] = ! empty($d['paid'])
                ? 'ℹ️ Önceki alışlar gibi *peşin* yazdım; ödemediysen *veresiye* yaz.'
                : 'ℹ️ Önceki alışlar gibi *veresiye* yazdım; ödediysen *ödedim* yaz.';
        }
        if (($fee = (float) ($d['bank_fee'] ?? 0)) > 0) {
            $lines[] = \App\Support\Features::expenses()
                ? '🏦 Banka masrafı ' . Money::format($fee) . ' ₺ → gider olarak yazarım (Banka masrafı)'
                : 'ℹ️ Dekontta ' . Money::format($fee) . ' ₺ banka masrafı var, gider takibi açık olmadığı için kaydetmedim.';
        }
        if ($agreementLine = PaymentAgreementChoice::cardLine($d)) {
            $lines[] = $agreementLine;
        }
        $lines[] = '• Bakiye: ' . $this->balancePhrase($before) . ' → ' . $this->balancePhrase($after);
        if (! empty($d['document_name'])) {
            $lines[] = '• Dekonttaki ad: ' . $d['document_name'] . ' (başkasıysa *o değil* yaz)';
        }
        if (! empty($d['party_check'])) {
            $lines[] = '❓ "' . $d['party_said'] . '" yazdın, *' . $name . '* ile eşleştirdim. *Aynı kişi mi?* Değilse *yeni* yaz.';
        }

        return implode("\n", $lines);
    }

    /** Tarih satırı yalnız bugün değilse ("• Tarih: 18 Ekim"); bugünse boş — her kartta bugünün tarihi gereksiz uzunluk. */
    private static function dateLine(array $d, string $prefix = ''): string
    {
        $date = $d['date'] ?? null;
        if ($date === null || $date === now('Europe/Istanbul')->toDateString()) {
            return '';
        }
        $c = \Illuminate\Support\Carbon::parse($date)->locale('tr');

        return $prefix . '• Tarih: ' . $c->translatedFormat($c->year === now('Europe/Istanbul')->year ? 'j F' : 'j F Y');
    }

    /** Açıklamanın anlamlı kelimelerinin hepsi verilen metinde geçiyorsa (yeni bilgi yok) true — tekrar yazılmaz. */
    private static function saidInMeaning(string $description, string $meaning): bool
    {
        if (trim($meaning) === '') {
            return false;
        }
        $norm = fn (string $t) => mb_strtolower(strtr($t, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
        $meaning = $norm($meaning);
        $words = array_filter(preg_split('/[\s\p{P}]+/u', $norm($description), -1, PREG_SPLIT_NO_EMPTY) ?: [], fn ($w) => mb_strlen($w) >= 3);
        foreach ($words as $w) {
            // Türkçe ek: "fayans" ↔ "fayansı" — kelimenin ilk 5 harfi yeter.
            if (! str_contains($meaning, mb_substr($w, 0, 5))) {
                return false;
            }
        }

        return $words !== [];
    }

    private const PAYMENT_TYPE_LABELS = [
        'cash' => 'Nakit',
        'bank_transfer' => 'Havale',
        'eft' => 'EFT',
        'other' => 'Diğer',
    ];

    /** "Ahmet'e ne kadar borcum var?" → kayıt açmadan cevap. */
    private function balanceAnswer(array $d): string
    {
        $party = $this->queriedParty($d);
        if (! $party) {
            $name = $d['party_name'] ?? null;

            // Yalnız ad yazıldı ("Özkan varlı cari") ama böyle cari yok → ne istediğini sor (Yıldız 20.10, kullanıcı kuralı).
            return $name
                ? '"' . $name . '" adında birini bulamadım. Ne yapmamı istersin? Kayıt yazacaksan tutarı ve ne için olduğunu yaz.'
                : 'Kimin bakiyesini soruyorsun?';
        }

        $cari = $this->balanceLine($party->name, TurnTrace::statement('WhatsappWebhookController::balanceAnswer', $party)['balance']);
        $contracts = \App\Support\Features::contracts() ? ContractStatus::lines($party) : [];

        if ($contracts === []) {
            return '📊 ' . $cari;
        }

        // Sözleşmeli cari: cari ekstresi sözleşme ödeme/teslimatını içermez — ikisini ayrı göster.
        return '📊 *' . $party->name . "*\n"
            . implode("\n", $contracts)
            . "\n\n💼 Hesap (sözleşme dışı): " . lcfirst(Str::after($cari, $party->name . ': '));
    }

    /**
     * "Ali'nin ekstresini at" → kısa özet + PDF eki. PDF linki imzalı ve 10 dk geçerli
     * (Twilio indirebilsin, başkası tahmin edemesin / sonra açamasın).
     *
     * @return array{0:string,1:string}|string  [metin, medya URL] ya da sadece metin
     */
    private function statementAnswer(array $d): array|string
    {
        $party = $this->queriedParty($d);
        if (! $party) {
            $name = $d['party_name'] ?? null;

            return $name
                ? '"' . $name . '" adında birini bulamadım.'
                : 'Kimin hesap dökümünü istiyorsun?';
        }

        $filters = array_filter([
            'date_from' => $d['date_from'] ?? null,
            'date_to' => $d['date_to'] ?? null,
            'project_id' => $d['project_id'] ?? null,
        ]);
        $statement = TurnTrace::statement('WhatsappWebhookController::statementAnswer', $party, $filters);

        $lines = ['📄 ' . $party->name . ' — Hesap Dökümü'];
        if (! empty($filters['date_from']) || ! empty($filters['date_to'])) {
            $lines[] = 'Dönem: ' . ($filters['date_from'] ?? '…') . ' – ' . ($filters['date_to'] ?? '…');
        }
        if (! empty($filters['project_id'])) {
            $lines[] = 'Proje: ' . (Project::find($filters['project_id'])?->name ?? '—');
            $lines[] = 'Bu projedeki fark: ' . Money::format(abs($statement['balance'])) . ' ₺';
        } else {
            $lines[] = $this->balanceLine($party->name, $statement['balance']);
        }

        $url = URL::temporarySignedRoute('whatsapp.statement.pdf', now()->addMinutes(10), [
            'party' => $party->id,
            'file' => 'Ekstre-' . (Str::slug($party->name) ?: $party->id) . '.pdf',
            'detailed' => 1, // WhatsApp ekstresi kalemli (27.10) — ürünsüz belgede fark yok
        ] + $filters + array_filter(['firm' => Tenancy::current()?->id])); // tek panel: Twilio oturumsuz indirir, firma imzalı linkte

        return [implode("\n", $lines), $url];
    }

    /**
     * "Toplam alacağım ne kadar?" → tüm carilerin ekstre bakiyesi. Alacak ve borç AYRI toplanır,
     * netleştirilmez (Ali'den alacak ile Kuşak Beton'a borç farklı hesaplar).
     */
    private function totalsAnswer(array $d): string
    {
        $filters = array_filter(['project_id' => $d['project_id'] ?? null]);
        $side = $d['totals_side'] ?? 'both';
        $project = ! empty($filters['project_id']) ? Project::find($filters['project_id']) : null;

        $sections = [];
        if ($side !== 'payable') {
            $sections[] = $this->totalsSection('Toplam alacağın', PartyBalances::receivables($filters));
        }
        if ($side !== 'receivable') {
            $sections[] = $this->totalsSection('Toplam borcun', PartyBalances::payables($filters), $this->unpaidExpensesWithoutParty($filters));
        }

        $head = '📊' . ($project ? ' ' . $project->name . ' projesi — ' : ' ');

        return $head . implode("\n\n", $sections)
            . ($project ? "\n\n(Sadece bu projeye etiketli hareketler.)" : '');
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Expense>|null  $unpaid  carisiz ödenmemiş giderler (yalnız borç tarafı)
     */
    private function totalsSection(string $title, \Illuminate\Support\Collection $rows, ?\Illuminate\Support\Collection $unpaid = null): string
    {
        $unpaid ??= collect();
        if ($rows->isEmpty() && $unpaid->isEmpty()) {
            return $title . ': 0 ₺';
        }

        $total = $rows->sum('balance') + (float) $unpaid->sum('amount');
        $lines = [$title . ': ' . Money::format($total) . ' ₺' . ($unpaid->isEmpty() ? ' (' . $rows->count() . ' kişi)' : '')];
        foreach ($rows->take(5) as $row) {
            $lines[] = '• ' . $row['party']->name . ': ' . Money::format($row['balance']);
        }
        if ($rows->count() > 5) {
            $lines[] = '… ve ' . ($rows->count() - 5) . ' kişi daha';
        }
        if ($unpaid->isNotEmpty()) {
            // Carisiz giderler cari ekstresine girmez; ödenmemişse yine de borçtur (Arda: kira "borç" diye
            // girildi, "toplam borcun 0" deniyordu). Ayrı satır — cari bakiyeleriyle çift sayılmaz.
            $names = $unpaid->take(3)->map(fn (Expense $e) => $e->description ?: 'gider')->implode(', ');
            $lines[] = '• Ödenmemiş giderler (kişisiz): ' . Money::format((float) $unpaid->sum('amount'))
                . ' — ' . $names . ($unpaid->count() > 3 ? ' …' : '');
        }

        return implode("\n", $lines);
    }

    /** @return \Illuminate\Support\Collection<int, Expense> */
    private function unpaidExpensesWithoutParty(array $filters): \Illuminate\Support\Collection
    {
        if (! \App\Support\Features::expenses()) {
            return collect();
        }

        return Expense::query()
            ->whereIn('payment_status', ['unpaid', 'partial'])
            ->when($filters['project_id'] ?? null, fn ($q, $id) => $q->where('project_id', $id))
            ->orderByDesc('amount')
            ->get();
    }

    /** "Hangi carim var?" — bakiyesi olanlar önce, en fazla 15; hiç cari yoksa nasıl açılacağını söyle. */
    private function partyListAnswer(): string
    {
        $count = Party::count();
        if ($count === 0) {
            return "Henüz kayıtlı kişi yok. Bir işlemle birlikte adını yazınca kendiliğinden açılır. Örnek:\n"
                . "• \"Ali'den 40 bin alacağım var\"\n• \"Ali 10 bin ödedi\"";
        }

        $rows = PartyBalances::all();
        $lines = ['📒 *Kişilerin* (' . $count . ')'];
        foreach ($rows->take(15) as $row) {
            $lines[] = '• ' . $this->balanceLine($row['party']->name, $row['balance']);
        }
        if ($rows->count() > 15) {
            $lines[] = '… ve bakiyesi olan ' . ($rows->count() - 15) . ' kişi daha';
        }
        // Hesabı kapalı olanlar da adıyla (Arda: "1 carinin hesabı kapalı" yazısında kim olduğu görünmüyordu).
        $closedNames = Party::whereNotIn('id', $rows->pluck('party.id'))->orderBy('name')->pluck('name');
        if ($closedNames->isNotEmpty()) {
            $room = max(5, 15 - min(15, $rows->count()));
            $lines[] = '• Hesabı kapalı: ' . $closedNames->take($room)->implode(', ')
                . ($closedNames->count() > $room ? ' … (+' . ($closedNames->count() - $room) . ')' : '');
        }
        $lines[] = "\nAyrıntı için: \"Ali'nin ekstresini at\"";

        return implode("\n", $lines);
    }

    private function balanceLine(string $name, float $balance): string
    {
        return PartyBalances::line($name, $balance);
    }

    private function balancePhrase(float $balance): string
    {
        if (abs($balance) < 0.01) {
            return '0';
        }

        return $balance < 0
            ? 'borcun ' . Money::format(abs($balance))
            : 'alacağın ' . Money::format($balance);
    }

    /** Boş mesaja cevap — yalnız bu kurulumda açık işlemleri örnekler (mimar'a "gider" denmesin). */
    /**
     * Rehber ("nasıl" / boş mesaj / ilk mesaj) — yalnız bu kurulumda açık işlemleri örnekler
     * (mimar'a "gider" denmesin). Kaydet / sor diye ikiye ayrılır.
     */
    /**
     * İlk mesajın karşılaması: kısa, firmanın işine göre 3 kayıt + 1 soru + 1 hatırlatma örneği.
     * Uzun liste "nasıl" ile (guideText).
     */
    private function welcomeText(): string
    {
        $record = [
            ExpenseExtractor::KIND_TRADE_SALE => '• "Bugün 10 bin nakit 15 bin kart" (günlük ciro)',
            ExpenseExtractor::KIND_TRADE_PURCHASE => '• "Ak Un\'dan 20 çuval un aldım" (alış, stoğa girer)',
            ExpenseExtractor::KIND_PURCHASE => '• "Ahmet\'ten 10 bin malzeme aldım" (alış)',
            ExpenseExtractor::KIND_SALE => '• "Ahmet Bey\'e 20 bine iş yaptım" (satış)',
            ExpenseExtractor::KIND_EXPENSE => '• "5 bin mazot aldım" (gider)',
            ExpenseExtractor::KIND_COLLECTION => '• "Ahmet Bey 50 bin ödedi" (gelen para)',
            ExpenseExtractor::KIND_DEBT_NOTE => '• "Ali\'den 40 bin alacağım var" (alacak)',
        ];
        // Müteahhit çoğunlukla alır: satış örneği alış/giderin arkasına.
        if (config('app.profile') === 'muteahhit') {
            $sale = $record[ExpenseExtractor::KIND_SALE];
            unset($record[ExpenseExtractor::KIND_SALE]);
            $record[ExpenseExtractor::KIND_SALE] = $sale;
        }
        $kinds = ExpenseExtractor::aiKinds();
        $lines = array_slice(array_values(array_intersect_key($record, array_flip($kinds))), 0, 3);
        $lines[] = in_array(ExpenseExtractor::KIND_STOCK_QUERY, $kinds, true)
            ? '• "Un ne kadar kaldı?" (soru)'
            : '• "Ahmet\'in borcu ne?" (soru)';
        $lines[] = '• "Cuma Ali\'den parayı almayı hatırlat"';

        return implode("\n", [
            '👋 Hoş geldin! Ben *Hesap Asistanım*. Bana normal konuşur gibi yaz, kaydı ben tutarım; kaydetmeden önce sana sorarım.',
            '',
            ...$lines,
            '',
            'Daha fazla örnek için *nasıl* yaz.',
        ]);
    }

    private function guideText(): string
    {
        $record = [
            ExpenseExtractor::KIND_EXPENSE => "• Harcama: \"5 bin yakıt aldım\", \"Kira 20 bin ödendi\"",
            ExpenseExtractor::KIND_SALE => "• Satış: \"Ahmet Bey'e 80 bine iş yaptım\"",
            ExpenseExtractor::KIND_COLLECTION => "• Gelen para: \"Ahmet Bey 50 bin ödedi\"",
            ExpenseExtractor::KIND_PAYMENT => "• Verdiğin para: \"Ahmet ustaya 10 bin ödedim\"",
            ExpenseExtractor::KIND_PURCHASE => "• Alış: \"Ahmet'ten 10 bin mal aldım\" (peşinse \"nakit ödedim\" ekle)",
            ExpenseExtractor::KIND_TRADE_SALE => "• Satış: \"30 ekmek sattım\", \"Lokantaya 50 ekmek veresiye\", akşam ciro: \"bugün 10 bin nakit 15 bin kart\"",
            ExpenseExtractor::KIND_TRADE_PURCHASE => "• Mal alışı: \"Ak Un'dan 20 çuval un aldım\", \"unlar geldi 35 çuval\" (peşinse \"nakit ödedim\" ekle)",
            ExpenseExtractor::KIND_PRODUCT_ADD => "• Ürün ekle: \"un, maya, tuz kullanıyorum\"",
            ExpenseExtractor::KIND_STOCK_COUNT => "• Sayım: \"un 9 çuval kaldı\"",
            ExpenseExtractor::KIND_STOCK_SETTING => "• Uyarı / fiyat: \"unu günde 3 kullanıyorum, 6 kala haber ver\", \"unu çuvalı 850'den alıyorum\"",
            ExpenseExtractor::KIND_DEBT_NOTE => "• Alacak / borç: \"Ali'den 40 bin alacağım var\""
                . (\App\Support\Features::supplierSide() ? ", \"Mehmet'e 15 bin borcum var\"" : ''),
        ];
        $ask = [
            ExpenseExtractor::KIND_BALANCE_QUERY => "• \"Ahmet'in borcu ne?\"",
            ExpenseExtractor::KIND_TOTALS_QUERY => "• \"Toplam alacağım ne kadar?\"",
            ExpenseExtractor::KIND_EXPENSE_SUMMARY => "• \"Bu ay ne kadar harcadım?\"",
            ExpenseExtractor::KIND_PARTY_LIST => "• \"Kimlerle hesabım var?\"",
            ExpenseExtractor::KIND_STATEMENT => "• \"Ahmet'in ekstresini at\" (PDF)",
            ExpenseExtractor::KIND_STOCK_QUERY => "• \"Un ne kadar kaldı?\", \"stokta ne var?\"",
            ExpenseExtractor::KIND_MONTH_RESULT => "• \"Bu ay ne kazandım?\"",
        ];
        $kinds = ExpenseExtractor::aiKinds();
        $pick = fn (array $examples) => array_values(array_intersect_key($examples, array_flip($kinds)));

        $lines = ['Bana normal konuşur gibi yazman yeterli. Örnekler:'];
        $lines[] = '';
        $lines[] = '*Kaydetmek için:*';
        array_push($lines, ...$pick($record));
        // Yerler açık firmada proje / şube / yer (kullanıcı 06.11): kayıtta adı geçerse oraya yazılır; adı yazılabilen firmada yenisi açılır.
        if (\App\Support\Features::places()) {
            $label = \App\Support\Labels::project();
            $example = match (true) {
                \App\Support\Features::placeCost() => '"Tarlaya 15 römork gübre, 20 bin"',
                $label === 'Şube' => '"Merkez şube kirası 20 bin"',
                default => '"Çamlık şantiyesine 20 bin demir"',
            };
            $lines[] = ($label === 'Şube' ? '🏪' : '🏗') . " {$label}: kayıtta adını geç — {$example}; söylemezsen sorarım."
                . (ProjectChoice::offersNewName() ? (\App\Support\Features::placeCost() ? ' Yeni yerse' : ' Yeni projeyse') . ' adını yaz, açarım.' : '');
        }
        $lines[] = '';
        $lines[] = '*Sormak için:*';
        array_push($lines, ...$pick($ask));
        if (\App\Support\Features::checks()) {
            $lines[] = '• "çekler" (vadesi yaklaşan çeklerin)';
        }
        $lines[] = '';
        $lines[] = '*Hatırlatmak için:*';
        $lines[] = '• "20 Ekim\'de düğün çekimim var, 2 gün önce hatırlat"';
        $lines[] = '• "Her ayın 10\'unda kredi kartı ödemem var"';
        $lines[] = '• "hatırlatmalarım" (liste), "iptal 2" (sil) — hatırlatmalar firmanın panel takviminde de görünür';
        $lines[] = '• "Yarın ne var?", "Bu hafta neler var?", "20 Ekim boş mu?"';
        $lines[] = '';
        if (in_array(ExpenseExtractor::KIND_EXPENSE, $kinds, true)) {
            $lines[] = '📷 Fiş / dekont fotoğrafı da atabilirsin.';
        }
        $lines[] = 'Bu listeyi tekrar görmek için *nasıl* yaz.';

        return implode("\n", $lines);
    }

    /** Sadece tutar yazıldıysa ("20000", "20.000", "20.000 tl", "1.250,50 ₺") → sayı; değilse null. */
    private function typedAmount(string $body): ?float
    {
        $text = trim(preg_replace('/\s*(tl|₺|lira)$/iu', '', trim($body)) ?? '');
        if (! preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$|^\d+(,\d{1,2})?$/', $text)) {
            return null;
        }
        $amount = Money::parse($text);

        return $amount > 0 ? $amount : null;
    }

    /** Yeni eklenen numaranın ilk mesajı mı? (karşılama rehberi — bkz. WhatsappMessage::shouldWelcome) */
    private function isFirstContact(string $phone): bool
    {
        return WhatsappMessage::shouldWelcome(Phone::normalize($phone));
    }

    /** Konuşma kaydı — yazılamazsa asıl akışı asla durdurmaz. */
    private function logMessage(string $phone, string $direction, ?string $body, bool $hasMedia = false): ?WhatsappMessage
    {
        try {
            return WhatsappMessage::create([
                'phone' => Phone::normalize($phone),
                'direction' => $direction,
                'body' => $body === null ? null : mb_substr($body, 0, 4000),
                'has_media' => $hasMedia,
            ]);
        } catch (\Throwable $e) {
            Log::warning('WhatsApp konuşma kaydı yazılamadı', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Gider ödendi mi? Mesaj açıkça söylediyse o; söylemediyse: carili → ödenmedi (veresiye, borç
     * cari ekstresinde, "ödedim" ile kapanır), carisiz → ödendi (kime borçlu olunduğu belli değil,
     * WhatsApp'tan kapatılamaz). Kullanıcı kararı.
     */
    private function isPaid(array $d): bool
    {
        if (($d['paid'] ?? null) !== null) {
            return (bool) $d['paid'];
        }

        return ! ($this->existingParty($d) || ! empty($d['party_name']));
    }

    private function kind(array $d): string
    {
        return $d['kind'] ?? ExpenseExtractor::KIND_EXPENSE;
    }

    private function existingParty(array $d): ?Party
    {
        return DraftGaps::party($d);
    }

    /**
     * Soru cevabı (bakiye / ekstre) için cari: AI kimliği vermeyip yalnız adı yazdıysa ("Yakup taş durum" → party_name "YAKUP TAŞ")
     * adı birebir tutan TEK cari. Yalnız okuma — kayıtta kullanılmaz.
     */
    private function queriedParty(array $d): ?Party
    {
        return $this->existingParty($d) ?? DraftGaps::exactParty($d['party_name'] ?? null);
    }

    private function resolveParty(array $d): Party
    {
        return $this->existingParty($d) ?? Party::firstOrCreate(['name' => $d['party_name']]);
    }

    private function missingParty(array $d): bool
    {
        return DraftGaps::missingParty($d);
    }

    /**
     * Carinin aktif ALIM sözleşmeleri (satış sözleşmeleri global scope ile hariç), sabit sıra.
     *
     * @return \Illuminate\Support\Collection<int, Contract>
     */
    private function activeContracts(?Party $party): \Illuminate\Support\Collection
    {
        return DraftGaps::activeContracts($party);
    }

    /** Ödemenin yazılacağı sözleşme: seçildiyse o, tek aktif sözleşme varsa o, yoksa null. */
    private function paymentContract(array $d): ?Contract
    {
        if ($this->kind($d) !== ExpenseExtractor::KIND_PAYMENT) {
            return null;
        }
        $contracts = $this->activeContracts($this->existingParty($d));
        if (! empty($d['contract_id'])) {
            return $contracts->firstWhere('id', $d['contract_id']);
        }

        return $contracts->count() === 1 ? $contracts->first() : null;
    }

    private function needsContractChoice(array $d): bool
    {
        return DraftGaps::needsContractChoice($d);
    }

    /**
     * Ödeme ama cariye açık borcumuz yok (yeni cari dahil) → bu para yeni bir masraf mı,
     * avans mı? Sormadan yazarsak ya maliyet kaçar ya da çift sayılır.
     */
    private function needsPaymentChoice(array $d): bool
    {
        return DraftGaps::needsPaymentChoice($d);
    }

    /**
     * WhatsApp'ta "yazıyor…" + mavi tik (Twilio Typing Indicator, Public Beta). 25 sn ya da cevap
     * gidene kadar görünür. Fotoğraf okuma 10-15 sn sürebiliyor; müteahhit "gitmedi mi" diye
     * tekrar atmasın. Başarısızsa sessizce geçilir — asıl akışı asla durdurmaz.
     */
    private function sendTypingIndicator(string $messageSid): void
    {
        $sid = (string) config('services.twilio.sid');
        $token = (string) config('services.twilio.token');
        if ($messageSid === '' || $sid === '' || $token === '') {
            return;
        }

        try {
            $response = Http::withBasicAuth($sid, $token)
                ->asJson()
                ->timeout(2)
                ->post('https://messaging.twilio.com/v3/Indicators/Typing.json', [
                    'messageId' => $messageSid,
                    'channel' => 'WHATSAPP', // büyük harf şart: 'whatsapp' → 400 (doküman metni yanıltıcı)
                ]);

            if ($response->failed()) {
                Log::warning('WhatsApp yazıyor göstergesi gönderilemedi', ['status' => $response->status(), 'body' => $response->body()]);
            }
        } catch (\Throwable $e) {
            Log::warning('WhatsApp yazıyor göstergesi hatası', ['msg' => $e->getMessage()]);
        }
    }

    /**
     * Twilio medyasını indirip base64'e çevirir (medya erişimi basic auth ister).
     *
     * @return array{media_type:string,data:string}|null
     */
    private function downloadMedia(Request $request): ?array
    {
        $url = (string) $request->input('MediaUrl0', '');
        $type = (string) $request->input('MediaContentType0', 'image/jpeg');
        if ($url === '' || (! Str::startsWith($type, 'image/') && $type !== 'application/pdf')) {
            return null;
        }

        $sid = config('services.twilio.sid');
        $token = config('services.twilio.token');

        $resp = Http::withBasicAuth((string) $sid, (string) $token)->timeout(30)->get($url);
        if ($resp->failed()) {
            Log::warning('Twilio medya indirilemedi', ['status' => $resp->status()]);

            return null;
        }

        return [
            'media_type' => $type,
            'data' => base64_encode($resp->body()),
        ];
    }

    /**
     * Menüde gösterilecek/eşleştirilecek projeler — sabit sıra (id) ki "2" hep aynı projeyi seçsin.
     */
    private function activeProjects(): \Illuminate\Support\Collection
    {
        return Project::whereNotIn('status', ['cancelled'])
            ->orderBy('id')
            ->take(30)
            ->get(['id', 'name'])
            ->values();
    }

    private function isConfirm(string $body): bool
    {
        return in_array($this->word($body), ChatAssistant::ASSENT_WORDS, true);
    }

    private function isCancel(string $body): bool
    {
        return in_array($this->word($body), ['iptal', 'hayır', 'hayir', 'vazgeç', 'vazgec', 'h'], true);
    }

    /**
     * Tek kelimelik cevabı karşılaştırmaya hazırla. Türkçe büyük harf: mb_strtolower('İ') "i̇"
     * (i + birleşik nokta) üretir → "İptal" eşleşmiyordu. Önce İ→i, I→ı; uçtaki noktalama/boşluk atılır.
     */
    private function word(string $body): string
    {
        $lower = mb_strtolower(strtr($body, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');

        return preg_replace('/^[\s\p{P}]+|[\s\p{P}]+$/u', '', $lower) ?? $lower;
    }

    /**
     * @param  string|array{0:string,1:string}  $message  metin ya da [metin, medya URL] (PDF eki)
     */
    private function isAllowedPhone(Request $request, string $from): bool
    {
        // Hub'dan imzalı geldiyse telefon hub'da zaten kontrol edildi (telefon → firma tablosu).
        if ($request->attributes->get('via_hub')) {
            return true;
        }

        $mine = Phone::normalize($from);
        if ($mine === '') {
            return false;
        }

        foreach (config('services.twilio.allowed_phones', []) as $allowed) {
            if (Phone::normalize($allowed) === $mine) {
                return true;
            }
        }

        return false;
    }

    private function twiml(string|array $message)
    {
        return $this->twimlMany([$message]);
    }

    /**
     * Birden fazla WhatsApp mesajı (ör. cevap + ilk mesaj rehberi). Her biri ayrı balon.
     *
     * @param  list<string|array{0:string,1:string}>  $messages
     */
    private function twimlMany(array $messages)
    {
        $this->replies = $messages;
        $esc = fn (string $v) => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $xml = '';
        foreach ($messages as $message) {
            [$text, $media] = is_array($message) ? $message : [$message, null];
            $xml .= '<Message>' . ($media === null
                ? $esc($text)
                : '<Body>' . $esc($text) . '</Body><Media>' . $esc($media) . '</Media>') . '</Message>';
        }

        return response(
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?><Response>{$xml}</Response>",
            200,
            ['Content-Type' => 'text/xml']
        );
    }

    /** İşlem geçmişindeki kişi: hub'daki numara adı + numara ("Emre (0532 059 11 24)"); ad yoksa yalnız numara. */
    /** Ücret mesajı (kind billing) bu numaraya son kaç saatte gittiyse gelen cevabın kopyası yöneticiye gider. */
    public const BILLING_REPLY_HOURS = 72;

    /**
     * Ücret mesajına gelen cevap asistan numarasına düşer; kopyası yöneticiye (WHATSAPP_ADMIN_PHONES) iletilir (kullanıcı 23.11).
     * Ajan yine cevap verir (çekirdek talimattaki ücret kuralı). Hata cevabı engellemez.
     */
    private function forwardBillingReply(string $phone, string $body, int $numMedia): void
    {
        try {
            $mine = Phone::normalize($phone);
            $billed = WhatsappMessage::where('phone', $mine)->where('direction', 'out')->where('kind', 'billing')
                ->where('created_at', '>=', now()->subHours(self::BILLING_REPLY_HOURS))->exists();
            if (! $billed) {
                return;
            }
            $text = '💬 ' . (Tenancy::current()?->name ?? 'Firma') . ' — ' . self::activityActor($phone) . " ücret mesajına cevap yazdı:\n«"
                . mb_strimwidth(trim($body), 0, 700, '…') . '»' . ($numMedia > 0 ? "\n(📎 fotoğraf/belge de gönderdi)" : '');
            foreach ((array) config('services.whatsapp.admin_phones', []) as $admin) {
                if (Phone::normalize((string) $admin) !== $mine) {
                    app(WhatsappSender::class)->sendText((string) $admin, $text);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Ücret cevabı yöneticiye iletilemedi', ['msg' => $e->getMessage()]);
        }
    }

    private static function activityActor(string $phone): string
    {
        $number = Phone::display($phone);
        try {
            $name = \App\Models\HubPhone::where('phone', Phone::normalize($phone))->value('name');
        } catch (\Throwable) {
            $name = null; // merkez tablo yoksa (tek kurulum) yalnız numara
        }

        return $name ? "{$name} ({$number})" : $number;
    }
}

/** Düzeltmenin doğru hâli kaydedilemedi — silme dahil her şey geri alınır. */
final class UndoAborted extends \RuntimeException {}
