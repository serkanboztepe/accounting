<?php

namespace App\Services\Agent\Ops;

use App\Http\Controllers\WhatsappWebhookController;
use App\Models\Party;
use App\Models\PartyLedgerEntry;
use App\Models\Reminder;
use App\Models\WhatsappMessage;
use App\Models\WhatsappPendingExpense;
use App\Services\Agent\AgentTurn;
use App\Services\Whatsapp\ChatAssistant;
use App\Services\Whatsapp\DraftGaps;
use App\Services\Whatsapp\ExpenseExtractor;
use App\Support\Money;
use App\Support\PartyStatement;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Ajanın önerisi (plan v5 §1–2): ajan HİÇBİR ŞEY yazmaz, yalnız önerir.
 *
 *   propose  → işlemler sırayla DENEME kaydından geçer (geri alınır): eksik/çelişki varsa ajana bulgu döner; yoksa kodun yazdığı
 *              kart + gerçek etki (bakiye önce → sonra) döner ve öneri saklanır (status = agent_open; eski yol görmez).
 *   confirm  → çift anahtar: (1) müşterinin HAM mesajında onay var, (2) mesajda kartta olmayan rakam yok, (3) kart gerçekten
 *              gönderildi, (4) o arada kayıtlar değişmedi. Tutmazsa kayıt yok, sebep ajana döner. Tutarsa işlemler TEK işlemde,
 *              mevcut kayıt yoluyla yazılır (hepsi ya da hiçbiri).
 *
 * İşlem türleri: record (gider, ödeme, tahsilat, satış, alış, eski borç/alacak) · delete · edit (sil + yerine yaz) · target_balance
 * ("622.000 kaldı": kayıtla karşılaştırılır, fark varsa önce sebebi sorulur).
 */
final class AgentProposal
{
    public const OP_TYPES = ['record', 'delete', 'edit', 'target_balance', 'check_cleared', 'check_endorse', 'return', 'place_add'];

    /** Gösterilmiş kartın aynısı yeniden önerilirse diriltilebileceği süre (yarım kayıt hatırlatma penceresiyle aynı). */
    private const REVIVE_HOURS = 23;

    /**
     * @param  list<array<string, mixed>>  $ops
     * @return array{ok: bool, issues?: list<string>, noop?: string, proposal_id?: int, card?: string, effects?: array, warnings?: list<string>}
     */
    /** Gösterilmiş açık kartın sırayı (ve sabah listesini) tuttuğu en uzun süre (kullanıcı 03.12: 7 gün sorulur, sonra düşer). */
    public const PENDING_DAYS = 7;

    /** Sırada bekleyen kaydın en uzun bekleme süresi (öne geçince kendi 7 günü başlar). */
    public const QUEUE_DAYS = 30;

    public static function propose(string $phone, array $ops, string $sourceText = '', bool $store = true, ?string $openCard = null): array
    {
        $ops = array_values(array_filter($ops, 'is_array'));
        if ($ops === []) {
            return ['ok' => false, 'issues' => ['ops boş — en az bir işlem ver.']];
        }
        if (count($ops) > (int) config('agent.ops_per_proposal')) {
            return ['ok' => false, 'issues' => ['Bir öneride en çok ' . config('agent.ops_per_proposal') . ' işlem olur; böl.']];
        }

        $run = DryRun::run(fn () => self::apply($phone, $ops, $sourceText));
        if ($run['issues'] !== []) {
            return ['ok' => false, 'issues' => $run['issues']];
        }
        if ($run['lines'] === []) {
            return ['ok' => false, 'noop' => implode(' ', $run['notes']) ?: 'Yazılacak bir şey yok.'];
        }

        $large = collect($run['amounts'])->filter(fn ($a) => $a >= (float) config('agent.large_amount'))
            ->filter(fn ($a) => self::readFromDocument($phone, (float) $a, $sourceText))->max();
        $card = AgentCard::build($run['lines'], $run['balances'], $run['deletes'], $large !== null ? (float) $large : null, $run['warnings'], $run['raw_lines']);

        $effects = [
            'yazılacak_satırlar' => $run['created_lines'],
            'bakiyeler' => array_map(fn ($b) => ['kişi' => $b['name'], 'önce' => AgentCard::phrase($b['before']), 'sonra' => AgentCard::phrase($b['after'])], $run['balances']),
            'notlar' => $run['notes'],
        ];
        // Numaralı seçimle doğrudan kayıt (ChoiceCommit) bu bilgilere bakar: kart dışında neyin yazılacağı.
        $meta = ['amounts' => $run['amounts'], 'party_ids' => $run['party_ids'], 'new_party' => $run['new_party'],
            'family_card' => $run['raw_lines'] !== [], 'large' => $large !== null, 'deletes' => $run['deletes']];
        if (! $store) {
            // Gölge: öneri denenir ve kartı çıkar ama saklanmaz — onaylanacak bir şey oluşmaz.
            return ['ok' => true, 'proposal_id' => null, 'card' => $card, 'effects' => $effects, 'warnings' => $run['warnings'], 'meta' => $meta];
        }

        // Aynı kart az önce müşteriye gösterildi ama 60 dk penceresi kapandı (Ali 11.11: 66. dakikada "Evet" → kart yeniden gitti,
        // ikinci "Evet" gerekti): yeni kart açılmaz, gösterilmiş olan yeniden etkinleşir — onay bu turda geçer.
        $shown = WhatsappPendingExpense::agentOpen($phone)->where('updated_at', '>=', now()->subHours(self::REVIVE_HOURS))->latest('id')->first();
        if ($shown && ! empty($shown->extracted['card_sent']) && $shown->summary === $card
            && self::fingerprint((array) $shown->extracted['ops'], (array) ($shown->extracted['party_ids'] ?? []), (array) ($shown->extracted['refs'] ?? []))
                === ($shown->extracted['fingerprint'] ?? null)) {
            $shown->touch();

            return ['ok' => true, 'proposal_id' => $shown->id, 'already_shown' => true, 'card' => $card, 'effects' => $effects,
                'warnings' => $run['warnings'], 'meta' => $meta];
        }

        // Kart sırası (03.12, Tok): müşteriye gösterilmiş ve çözülmemiş kart varken yeni öneri ya onun düzeltmesi/ekidir (yerine geçer)
        // ya da ilgisiz yeni kayıttır (sıraya girer — eskisi sessizce kaybolmasın). Hangisi olduğunu ajan söyler; söylemezse karar
        // tahmin edilmez: sıraya giren düzeltme, müşteri "evet" deyince eski yanlış kartın yazılmasına yol açardı.
        $status = WhatsappPendingExpense::AGENT_OPEN;
        if ($shownOpen = self::shownOpen($phone)) {
            if (! in_array($openCard, ['replace', 'separate'], true)) {
                return ['ok' => false, 'issues' => ['Müşteriye gösterilmiş, cevap bekleyen kart var: «' . mb_strimwidth(preg_replace('/\s+/u', ' ', (string) $shownOpen->summary), 0, 220, '…')
                    . '». Bu öneri onun düzeltmesi/eki mi (open_card="replace": kartın yerine geçer) yoksa ilgisiz YENİ bir kayıt mı '
                    . '(open_card="separate": sıraya girer, açık kart çözülünce gösterilir)? open_card ile yeniden öner.']];
            }
            if ($openCard === 'separate') {
                $status = WhatsappPendingExpense::AGENT_QUEUED;
            }
        }
        if ($status === WhatsappPendingExpense::AGENT_OPEN) {
            WhatsappPendingExpense::agentOpen($phone)->update(['status' => WhatsappPendingExpense::AGENT_SUPERSEDED]);
        }
        $proposal = WhatsappPendingExpense::create([
            'phone' => $phone,
            'status' => $status,
            'summary' => $card,
            'extracted' => [
                'agent' => true,
                'ops' => $ops,
                'source_text' => mb_substr($sourceText, 0, 1000),
                'card_sent' => false,
                'fingerprint' => self::fingerprint($ops, $run['party_ids'], $run['refs']),
                'party_ids' => $run['party_ids'],
                'refs' => $run['refs'],
                'numbers' => $run['numbers'],
                'large_amount' => $large !== null ? (float) $large : null,
                'deletes' => $run['deletes'],
            ],
        ]);

        return [
            'ok' => true,
            'proposal_id' => $proposal->id,
            'card' => $card,
            'effects' => $effects,
            'warnings' => $run['warnings'],
            'meta' => $meta,
        ] + ($status === WhatsappPendingExpense::AGENT_QUEUED ? ['queued' => true, 'open_id' => $shownOpen->id, 'open_card' => (string) $shownOpen->summary] : []);
    }

    /** Ajan bağlamı: cevap bekleyen sorular (soru + doğduğu müşteri mesajı). @return list<string> */
    public static function pendingQuestionLines(string $phone): array
    {
        return array_map(fn ($q) => '  [soru ' . $q['id'] . '] ' . \Illuminate\Support\Carbon::createFromTimestamp($q['at'], 'Europe/Istanbul')->format('d.m H:i') . ' — sorun: «' . mb_strimwidth(preg_replace('/\s+/u', ' ', $q['question']), 0, 200, '…')
            . '» · müşterinin mesajı: «' . mb_strimwidth($q['source'], 0, 120, '…') . '»', PendingQuestions::open($phone));
    }

    /** Müşteriye gösterilmiş, çözülmemiş açık kart (sıranın başı; 7 günden eskisi sayılmaz). */
    public static function shownOpen(string $phone): ?WhatsappPendingExpense
    {
        return WhatsappPendingExpense::agentOpen($phone)->where('created_at', '>=', now()->subDays(self::PENDING_DAYS))
            ->where('extracted', 'like', '%"card_sent":true%')->latest('id')->first();
    }

    /** Bu numaranın sırada bekleyen önerileri (eskiden yeniye). @return \Illuminate\Support\Collection<int, WhatsappPendingExpense> */
    public static function queued(string $phone)
    {
        // Sıradakinin 7 günü öne geçtiği an başlar (yeniden önerilip yeni kart olur) — beklerken eskimesi onu düşürmesin; üst sınır 30 gün.
        return WhatsappPendingExpense::where('phone', $phone)->where('status', WhatsappPendingExpense::AGENT_QUEUED)
            ->where('created_at', '>=', now()->subDays(self::QUEUE_DAYS))->orderBy('id')->get();
    }

    /**
     * Açık kart çözüldü (evet / iptal / süresi doldu): sıradaki kayıt GÜNCEL veriyle yeniden denenir (bakiyeler değişmiş olabilir) ve
     * yeni açık kart olur. Yeniden denemede bulgu çıkarsa o kayıt kapanır, sebebi döner (ajan müşteriye sorar).
     *
     * @return array{proposal_id: int, card: string}|array{issues: list<string>, text: string}|null
     */
    public static function promote(string $phone): ?array
    {
        $next = self::queued($phone)->first();
        if (! $next || self::shownOpen($phone)) {
            return null;
        }
        $next->update(['status' => WhatsappPendingExpense::AGENT_SUPERSEDED]);
        $r = self::propose($phone, (array) ($next->extracted['ops'] ?? []), (string) ($next->extracted['source_text'] ?? ''));
        if (! $r['ok']) {
            return ['issues' => $r['issues'] ?? [$r['noop'] ?? ''], 'text' => (string) $next->summary];
        }

        return ['proposal_id' => (int) $r['proposal_id'], 'card' => (string) $r['card']];
    }

    /**
     * Tutar yazarak onay yalnız fotoğraf/belgeden okunan büyük tutarda: müşterinin kendi yazdığı rakamı ona tekrar yazdırmak anlamsız
     * (kullanıcı 11.11), okuma hatası ise yalnız belgede olur. Üzerinde çalışılan belge yoksa ya da müşteri bu rakamı yazmışsa "evet" yeter.
     */
    private static function readFromDocument(string $phone, float $amount, string $sourceText): bool
    {
        if ((array) Cache::get(AgentTurn::mediaKey($phone), []) === []) {
            return false; // üzerinde çalışılan belge yok (işi bitince önbellekten düşer)
        }

        return ! WhatsappMessage::where('phone', Phone::normalize($phone))->where('direction', 'in')
            ->where('created_at', '>=', now()->subMinutes(30))->pluck('body')->push($sourceText)
            ->contains(fn ($text) => Numbers::contains((string) $text, $amount));
    }

    /** Açık öneri (son `proposal_minutes` içinde). */
    public static function open(string $phone): ?WhatsappPendingExpense
    {
        return WhatsappPendingExpense::agentOpen($phone)
            ->where('updated_at', '>=', now()->subMinutes((int) config('agent.proposal_minutes')))
            ->latest('id')->first();
    }

    /** Kart müşteriye gerçekten gitti (AgentTurn teslimden sonra çağırır) — gitmeyen kart onaylanamaz. */
    public static function markSent(int $proposalId): void
    {
        $p = WhatsappPendingExpense::whereKey($proposalId)->where('status', WhatsappPendingExpense::AGENT_OPEN)->first();
        if ($p) {
            $p->update(['extracted' => ['card_sent' => true] + $p->extracted]);
        }
    }

    /**
     * @return array{ok: bool, reason?: string, text?: string, created?: list<array{0:string,1:int}>}
     */
    public static function confirm(string $phone, int $proposalId, string $rawMessage): array
    {
        $proposal = self::open($phone);
        if (! $proposal || $proposal->id !== $proposalId) {
            return self::no('Bu numarada bu id ile onay bekleyen öneri yok (süresi dolmuş ya da yenisi yapılmış olabilir). Gerekirse yeniden öner.');
        }
        $x = $proposal->extracted;
        if (empty($x['card_sent'])) {
            return self::no('Kart henüz müşteriye gösterilmedi — önce kartı gönder, onayı sonraki mesajda al.');
        }

        // Anahtar 1: müşterinin kendi mesajında onay.
        $deletes = (int) ($x['deletes'] ?? 0);
        $large = $x['large_amount'] ?? null;
        $lower = mb_strtolower(strtr($rawMessage, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
        if ($deletes >= (int) config('agent.delete_word_from')) {
            if (! preg_match('/(^|[^\p{L}])sil([^\p{L}]|$)/u', $lower)) {
                return self::no($deletes . ' kayıt silinecek: müşteri "sil" yazmadan silinmez. Kartı hatırlat.');
            }
        } elseif ($large !== null) {
            if (! Numbers::contains($rawMessage, (float) $large)) {
                return self::no('Tutar büyük (' . Money::format((float) $large) . ' ₺): müşteri tutarı yazmadan kaydedilmez ("evet" yetmez). Kartı hatırlat.');
            }
        } elseif (! ChatAssistant::hasAssent($rawMessage)) {
            return self::no('Müşterinin mesajında onay yok ("evet", "tamam", "kaydet"…). Kayıt yapılmadı; ne demek istediğini yorumla ya da sor.');
        }
        // "sil" silme onayında iptal sözü değildir; öteki durumlarda iptal sözü onayı bozar ("evet değil iptal").
        if ($deletes < (int) config('agent.delete_word_from') && ChatAssistant::hasCancel($rawMessage)) {
            return self::no('Müşterinin mesajında onayla birlikte vazgeçme/itiraz sözü de var — onay sayılmaz. Ne demek istediğini yorumla ya da sor.');
        }

        // Anahtar 2: mesajda kartta olmayan rakam yok.
        if (($new = Numbers::unknown($rawMessage, (array) ($x['numbers'] ?? []))) !== null) {
            return self::no('Müşteri kartta olmayan bir rakam yazdı (' . Money::format($new) . '). Kayıt yapılmadı — kartı düzeltmek istiyor olabilir; '
                . 'ne dediğini yorumla, gerekirse yeni öneri yap.');
        }

        // Anahtar 3: o arada kayıtlar değişmedi.
        if (self::fingerprint((array) $x['ops'], (array) ($x['party_ids'] ?? []), (array) ($x['refs'] ?? [])) !== ($x['fingerprint'] ?? null)) {
            $proposal->update(['status' => WhatsappPendingExpense::AGENT_SUPERSEDED]);

            return self::no('Kart gösterildikten sonra bu kişilerin kayıtları değişti — kart bayat. Güncel durumu oku ve yeniden öner.');
        }
        if ($deletes > 0 && self::deletedToday() + $deletes > (int) config('agent.delete_per_day')) {
            return self::no('Günlük silme sınırı (' . config('agent.delete_per_day') . ') doldu — kalanı panelden silinir.');
        }

        return self::commit($phone, $proposal);
    }

    /**
     * Numaralı seçim onaydır (ChoiceCommit): müşteri soruda tutarı/kişiyi görüp seçeneği seçti — kart gösterilmeden bu turda yazılır.
     * Uygunluğu ChoiceCommit karar verir; burada yalnız aynı yazma yolu (kilit, tek işlem, hatırlatma kapatma).
     *
     * @return array{ok: bool, reason?: string, text?: string, created?: list<array{0:string,1:int}>}
     */
    public static function commitChosen(string $phone, int $proposalId): array
    {
        // Sorusuz kurulan hatırlatma açık kart varken sıraya girmiş olabilir (açık kartı kapatmaz) — id ile, bu numaranın satırı.
        $proposal = WhatsappPendingExpense::where('phone', $phone)->whereKey($proposalId)
            ->whereIn('status', [WhatsappPendingExpense::AGENT_OPEN, WhatsappPendingExpense::AGENT_QUEUED])->first();
        if (! $proposal || ($proposal->status === WhatsappPendingExpense::AGENT_OPEN && self::open($phone)?->id !== $proposalId)) {
            return self::no('Öneri bulunamadı.');
        }
        $r = self::commit($phone, $proposal);
        if (! $r['ok']) {
            return $r;
        }
        // Müşteri kartı görmedi: onay metni neyin yazıldığını söyler (kart satırları; "önce → sonra" bakiye satırı yerine güncel bakiye).
        $head = '✅ Kaydedildi.';
        $text = $r['text'];
        if (str_starts_with($text, $head)) {
            $lines = array_filter(array_map('trim', explode("\n", (string) $proposal->summary)),
                fn ($l) => $l !== '' && ! str_starts_with($l, '📒') && ! str_starts_with($l, 'Kaydedeyim mi'));
            $what = implode("\n", array_map(fn ($l) => preg_replace('/^(📝|•)\s*/u', '', $l), $lines));
            $balances = trim(substr($text, strlen($head)));
            $text = '✅ Kaydedildi: ' . $what . ($balances !== '' ? "\n" . $balances : '');
        }

        return ['text' => $text . (empty($r['places_only']) ? "\nYanlışsa *geri al* yaz." : '')] + $r;
    }

    /** Ortak yazma: kilitli okuma, işlemler tek işlemde, hatırlatma kapatma, onay metni. */
    private static function commit(string $phone, WhatsappPendingExpense $proposal): array
    {
        $x = $proposal->extracted;
        try {
            $run = DB::transaction(function () use ($phone, $proposal, $x) {
                // Çift onay emniyeti: öneri satırı kilitli okunur.
                $locked = WhatsappPendingExpense::whereKey($proposal->id)->lockForUpdate()->first();
                if (! $locked || ! in_array($locked->status, [WhatsappPendingExpense::AGENT_OPEN, WhatsappPendingExpense::AGENT_QUEUED], true)) {
                    throw new RuntimeException('Bu öneri zaten işlendi.');
                }
                $run = self::apply($phone, (array) $x['ops'], (string) ($x['source_text'] ?? ''));
                if ($run['issues'] !== []) {
                    throw new RuntimeException(implode(' ', $run['issues']));
                }
                $locked->update(['status' => WhatsappPendingExpense::AGENT_CONFIRMED,
                    'extracted' => ['created_records' => $run['created'], 'deleted_count' => $run['deletes']] + $x]);

                return $run;
            });
        } catch (RuntimeException $e) {
            return self::no('Kaydedilemedi, hiçbir şey yazılmadı: ' . $e->getMessage());
        }

        // Hatırlatmaya cevap olarak yazılan iş ("aldım" → tahsilat) o kişinin hatırlatmasını kapatır (eski yolla aynı). Kayıt yazıldı; bu adım onu bozamaz.
        foreach (array_unique($run['committed_party_ids']) as $id) {
            try {
                Reminder::awaitingReply(Phone::normalize($phone), (int) $id)?->acknowledge();
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $lines = array_map(fn ($b) => '📒 ' . $b['name'] . ': ' . AgentCard::phrase($b['after']), $run['balances']);
        // Eski taslak ailesiyle yazılan işlemlerin onay metni o aileden gelir (personel kaydı, hatırlatma saati, günün cirosu…).
        $head = $run['deletes'] > 0 && $run['created'] === [] ? '🗑️ Silindi.' : '✅ Kaydedildi.';
        $text = match (true) {
            $run['texts'] === [] => trim($head . "\n" . implode("\n", $lines)),
            count($run['texts']) === count($run['lines']) => implode("\n\n", $run['texts']),
            default => implode("\n\n", $run['texts']) . "\n✅ Karttaki diğer kayıtlar da yazıldı." . ($lines ? "\n" . implode("\n", $lines) : ''),
        };

        // Yalnız yer açıldıysa "geri al" sözü verilmez: geri alma yalnız para kayıtlarını siler (kişi/yer kalır).
        $placesOnly = $run['places'] > 0 && $run['created'] === [] && $run['deletes'] === 0;

        return ['ok' => true, 'created' => $run['created'], 'party_ids' => $run['party_ids'], 'text' => $text, 'places_only' => $placesOnly];
    }

    /** @return array{ok: bool, reason?: string, question?: string} */
    public static function cancel(string $phone, int $proposalId, string $rawMessage): array
    {
        $proposal = WhatsappPendingExpense::agentOpen($phone)->whereKey($proposalId)->first();
        if (! $proposal) {
            return self::no('Açık öneri yok.');
        }
        if (! ChatAssistant::hasCancel($rawMessage)) {
            return self::no('Müşterinin mesajında vazgeçme sözü yok ("iptal", "vazgeç", "hayır"…) — öneri duruyor. Ne demek istediğini yorumla ya da sor.');
        }
        // Silme kartında "iptal" iki anlama gelir: "kaydı iptal et" (sil) ya da "silmekten vazgeçtim". Tahmin edilmez.
        $lower = mb_strtolower(strtr($rawMessage, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
        if ((int) ($proposal->extracted['deletes'] ?? 0) > 0 && str_contains($lower, 'iptal') && ! preg_match('/vazge[çc]|hay[ıi]r|silme/u', $lower)) {
            // Soruyu kod yazar: numaralı seçenekle sorulursa "1" onay sayılmaz, müşteriye bir tur daha sorulur (11.11 denemesi).
            return self::no('Silme kartında "iptal" belirsiz; kart duruyor.') + ['question' => 'Kaydı silmemi istiyorsan *evet*, silmekten vazgeçtiysen *vazgeç* yaz.'];
        }
        $proposal->update(['status' => WhatsappPendingExpense::AGENT_CANCELLED]);

        return ['ok' => true];
    }

    // ── İşlemleri uygula (deneme kaydında ve gerçek kayıtta AYNI yol) ─────────────────────────────

    /**
     * @return array{issues: list<string>, warnings: list<string>, notes: list<string>, lines: list<string>, created: list<array{0:string,1:int}>,
     *   created_lines: list<string>, balances: list<array{party_id:int,name:string,before:float,after:float}>, party_ids: list<int>,
     *   refs: list<string>, numbers: list<float>, amounts: list<float>, deletes: int}
     */
    private static function apply(string $phone, array $ops, string $sourceText): array
    {
        $s = ['issues' => [], 'warnings' => [], 'notes' => [], 'lines' => [], 'created' => [], 'created_lines' => [], 'before' => [],
            'party_ids' => [], 'committed_party_ids' => [], 'refs' => [], 'amounts' => [], 'old_amounts' => [], 'deletes' => 0, 'raw_lines' => [], 'texts' => [], 'new_party' => false,
            'places' => 0];

        foreach ($ops as $i => $op) {
            $type = (string) ($op['type'] ?? '');
            $prefix = count($ops) > 1 ? ($i + 1) . '. işlem: ' : '';
            $issues = match ($type) {
                'record' => self::applyRecord($s, $phone, (array) ($op['entry'] ?? $op), $sourceText),
                'delete' => self::applyDelete($s, (array) ($op['refs'] ?? [])),
                'edit' => self::applyEdit($s, $phone, $op, $sourceText),
                'target_balance' => self::applyTarget($s, $phone, $op, $sourceText),
                'check_cleared' => self::applyCheckCleared($s, $phone, (array) ($op['check_ids'] ?? []), $sourceText),
                'check_endorse' => self::applyCheckEndorse($s, $op),
                'return' => self::applyReturn($s, $phone, $op, $sourceText),
                'place_add' => self::applyPlaceAdd($s, (array) ($op['places'] ?? [])),
                default => ['type şunlardan biri olmalı: ' . implode(', ', self::OP_TYPES) . '.'],
            };
            if ($issues !== []) {
                $s['issues'] = array_map(fn ($x) => $prefix . $x, $issues);
                break; // sonraki işlemler öncekinin sonucuna bağlı
            }
        }
        if ($s['deletes'] > (int) config('agent.delete_per_card')) {
            $s['issues'][] = 'Bir kartta en çok ' . config('agent.delete_per_card') . ' kayıt silinir (' . $s['deletes'] . ' istendi) — böl ya da panele yönlendir.';
        }

        $balances = [];
        foreach (array_unique($s['party_ids']) as $id) {
            if ($party = Party::find($id)) {
                $balances[] = ['party_id' => $id, 'name' => (string) $party->name, 'before' => (float) ($s['before'][$id] ?? 0.0),
                    'after' => round((float) PartyStatement::build($party)['balance'], 2)];
            }
        }
        $numbers = [...$s['amounts'], ...$s['old_amounts']];
        foreach ($balances as $b) {
            array_push($numbers, abs($b['before']), abs($b['after']), abs($b['after'] - $b['before']));
        }

        return [
            'issues' => $s['issues'], 'warnings' => array_values(array_unique($s['warnings'])), 'notes' => $s['notes'], 'lines' => $s['lines'],
            'created' => $s['created'], 'created_lines' => $s['created_lines'], 'balances' => $balances,
            'party_ids' => array_values(array_unique(array_map('intval', $s['party_ids']))), 'refs' => array_values(array_unique($s['refs'])),
            'numbers' => array_values(array_unique(array_map(fn ($n) => round((float) $n, 2), $numbers))),
            'amounts' => $s['amounts'], 'deletes' => $s['deletes'], 'raw_lines' => array_keys($s['raw_lines']), 'texts' => $s['texts'],
            'committed_party_ids' => $s['committed_party_ids'], 'new_party' => $s['new_party'], 'places' => $s['places'],
        ];
    }

    private static function touch(array &$s, ?int $partyId): void
    {
        if ($partyId && ! array_key_exists($partyId, $s['before'])) {
            $party = Party::find($partyId);
            $s['before'][$partyId] = $party ? round((float) PartyStatement::build($party)['balance'], 2) : 0.0;
        }
        if ($partyId) {
            $s['party_ids'][] = $partyId;
        }
    }

    /** @return list<string> bulgular (boşsa yazıldı) */
    private static function applyRecord(array &$s, string $phone, array $entry, string $sourceText, ?string $linePrefix = null): array
    {
        // Ajan ödendi bilgisini müşteriden almadığını işaretledi: kart çıkmaz, sorulur (Kent 22.11 beton: "evet 4.800.000" hepsi ödendi sayıldı).
        if (! empty($entry['paid_assumed'])) {
            return ['Ödendi bilgisi müşteriden gelmedi (paid_assumed). Kart çıkarmadan sor: ödendi mi, ödendiyse ne kadarı? '
                . 'Cevaba göre paid_assumed olmadan yeniden öner.'];
        }
        // Genel emniyet (kullanıcı 19.12): türü / kategoriyi / kişiyi / ödendiyi / tutarı müşteriden ya da belgeden almadıysa kart çıkmaz, sorulur
        // (Muhasebe 18.12: dekontta "SGK" yazıyordu, önceki "yapı denetim gideri" sorusu kategori yapıldı).
        $labels = ['kind' => 'kaydın türü', 'category' => 'ne gideri olduğu (kategori)', 'party' => 'kişi', 'paid' => 'ödendi bilgisi', 'amount' => 'tutar'];
        $assumed = array_values(array_intersect(array_keys($labels), array_map('strval', (array) ($entry['assumed'] ?? []))));
        if ($assumed !== []) {
            return ['Şunlar müşteriden ya da belgeden gelmedi (assumed): ' . implode(', ', array_map(fn ($k) => $labels[$k], $assumed))
                . '. Kart çıkarmadan sor (belge başka bir şey söylüyorsa çelişkiyi numaralı seçenekle sor). Cevaba göre assumed olmadan yeniden öner.'];
        }
        // Ajan karşı tarafı müşteriden almadığını işaretledi: kart çıkmaz, sorulur (Tok 17.12: "Özkan Varlı'nın işinde 315.000 kazanç" → alıcı Özkan yazıldı).
        if (! empty($entry['party_assumed'])) {
            return ['Karşı taraf müşteriden gelmedi (party_assumed). Kart çıkarmadan sor: kime sattı / kimden aldı, kimin hesabına yazılsın? '
                . 'Cevaba göre party_assumed olmadan yeniden öner.'];
        }
        $r =in_array($entry['kind'] ?? null, OperationAdapter::EXTENDED_KINDS, true)
            ? OperationAdapter::extended($entry, $phone, $sourceText) : OperationAdapter::record($entry, $phone, $sourceText);
        if ($r['issues'] !== []) {
            return $r['issues'];
        }
        $d = $r['draft'];
        self::touch($s, ! empty($d['party_id']) ? (int) $d['party_id'] : null);

        $child = WhatsappPendingExpense::create(['phone' => $phone, 'extracted' => $d, 'summary' => DraftGaps::label($d), 'status' => 'awaiting_confirmation']);
        $done = app(WhatsappWebhookController::class)->agentCommit($child, $sourceText);
        if ($done['status'] !== 'confirmed') {
            $child->delete();

            return [trim(str_replace(['*', '❓', '✋'], '', $done['text']))];
        }
        if ($done['party_id'] && ! array_key_exists($done['party_id'], $s['before'])) {
            $s['before'][$done['party_id']] = 0.0; // bu işlemle açılan yeni kişi
            $s['new_party'] = true;
        }
        if ($done['party_id']) {
            $s['party_ids'][] = (int) $done['party_id'];
            $s['committed_party_ids'][] = (int) $done['party_id'];
        }
        $s['created'] = [...$s['created'], ...$done['created']];
        foreach ($done['created'] as [$type, $id]) {
            if ($model = RecordRefs::find($type . ':' . $id)) {
                $s['created_lines'][] = RecordRefs::line($model);
            }
        }
        // Eski taslak ailesinin kendi kartı (ürün kalemleri, maaş hesabı, hatırlatma saatleri) aynen; onay metni de onun.
        if (isset($r['card'])) {
            $s['raw_lines'][count($s['lines'])] = true;
            $s['texts'][] = trim($done['text']);
        }
        $s['lines'][] = ($linePrefix ?? '') . ($r['card'] ?? AgentCard::recordLine($d));
        $s['amounts'][] = (float) ($d['amount'] ?? 0);
        foreach (\App\Services\Agent\Ops\Numbers::in((string) ($r['card'] ?? '')) as $n) {
            $s['old_amounts'][] = $n; // karttaki her rakam müşterinin tekrar edebileceği rakamdır (yeni rakam sayılmasın)
        }
        $s['warnings'] = [...$s['warnings'], ...$r['warnings']];

        return [];
    }

    /** @return list<string> */
    private static function applyDelete(array &$s, array $refs): array
    {
        $refs = array_values(array_unique(array_filter(array_map(fn ($r) => is_string($r) ? trim($r) : null, $refs))));
        if ($refs === []) {
            return ['refs boş — silinecek kayıtların ref\'lerini ver (records / party_overview sonucundan).'];
        }
        $issues = array_values(array_filter(array_map(fn (string $ref) => RecordRefs::blocker($ref), $refs)));
        if ($issues !== []) {
            return $issues;
        }
        foreach ($refs as $ref) {
            $model = RecordRefs::find($ref);
            self::touch($s, RecordRefs::partyId($model));
            $s['refs'][] = $ref;
            $s['lines'][] = '🗑️ Sil: ' . RecordRefs::line($model);
            $s['old_amounts'][] = (float) ($model->amount ?? $model->total_amount ?? 0);
            $model->delete();
            $s['deletes']++;
        }

        return [];
    }

    /** Düzeltme = eski kayıt silinir + doğrusu yazılır, tek işlemde. @return list<string> */
    private static function applyEdit(array &$s, string $phone, array $op, string $sourceText): array
    {
        $ref = is_string($op['ref'] ?? null) ? trim($op['ref']) : '';
        if (($blocker = RecordRefs::blocker($ref)) !== null) {
            return [$blocker];
        }
        if (! is_array($op['entry'] ?? null)) {
            return ['edit için entry (kaydın doğru hâli, tüm alanlarıyla) gerekli.'];
        }
        $model = RecordRefs::find($ref);
        $old = RecordRefs::line($model);
        self::touch($s, RecordRefs::partyId($model));
        $s['refs'][] = $ref;
        $s['old_amounts'][] = (float) ($model->amount ?? $model->total_amount ?? 0);
        $model->delete();

        // Aynı tutar/kişi/gün "çift kayıt" sayılmasın: eskisi az önce silindi.
        return self::applyRecord($s, $phone, ['allow_duplicate' => true] + $op['entry'], $sourceText, '✏️ Düzelt: ' . $old . ' → ');
    }

    /**
     * "Gürbüz'e 622.000 kaldı": kayıtla karşılaştırılır. Aynıysa yazılmaz; fark varsa ÖNCE sebebi sorulur (kullanıcı kararı 09.11) —
     * sebebe göre doğru tür kayıt (ödeme/tahsilat ya da eski borç düzeltmesi) önerilir, doğrudan "düzeltme" satırı yazılmaz.
     *
     * @return list<string>
     */
    private static function applyTarget(array &$s, string $phone, array $op, string $sourceText): array
    {
        $party = Party::find((int) ($op['party_id'] ?? 0));
        if (! $party) {
            return ['target_balance için kayıtlı kişi (party_id) gerekli. Kişi yeniyse eski borcu debt_note ile yaz.'];
        }
        $side = $op['side'] ?? null;
        $amount = round((float) ($op['amount'] ?? 0), 2);
        if (! in_array($side, ['we_owe', 'they_owe', 'closed'], true) || ($side !== 'closed' && $amount <= 0)) {
            return ['side: "we_owe" (biz ona borçluyuz) / "they_owe" (o bize borçlu) / "closed" (hesap kapalı) ve amount gerekli.'];
        }
        $target = match ($side) {
            'we_owe' => -$amount, 'they_owe' => $amount, default => 0.0,
        };
        $current = round((float) PartyStatement::build($party)['balance'], 2);
        $diff = round($target - $current, 2); // + : o bize daha borçlu / biz daha az borçluyuz
        if (abs($diff) < 0.01) {
            $s['notes'][] = $party->name . ' için kayıtlı durum zaten böyle: ' . AgentCard::phrase($current) . '. Yazılacak bir şey yok.';

            return [];
        }
        $hasHistory = PartyLedgerEntry::where('party_id', $party->id)->exists() || abs($current) >= 0.01;
        if (! $hasHistory) {
            // Hiç kaydı yok: söylenen rakam eski borcun/alacağın kendisi.
            return self::applyRecord($s, $phone, ['kind' => ExpenseExtractor::KIND_DEBT_NOTE, 'party_id' => $party->id, 'amount' => abs($target),
                'debt_side' => $target < 0 ? 'payable' : 'receivable', 'description' => 'eski borç', 'date' => $op['date'] ?? null], $sourceText);
        }
        $reason = $op['reason'] ?? null;
        if (! in_array($reason, ['payment', 'old_debt'], true)) {
            return [$party->name . ' için kayıtlı durum: ' . AgentCard::phrase($current) . '; söylenen: ' . AgentCard::phrase($target) . '; fark '
                . Money::format(abs($diff)) . ' ₺. Sebebini bilmeden yazma — konuşmadan belli değilse müşteriye sor (ask): '
                . '1) yazmadığım bir ödeme/tahsilat var · 2) eski borç aslında farklıydı · 3) emin değilim, dokunma. '
                . 'Cevaba göre reason="payment" ya da reason="old_debt" ile yeniden öner; 3 ise yazma.'];
        }
        if ($reason === 'payment') {
            // Fark kadar para hareketi: + ise biz ödedik (borcumuz azaldı), − ise biz aldık.
            return self::applyRecord($s, $phone, ['kind' => $diff > 0 ? ExpenseExtractor::KIND_PAYMENT : ExpenseExtractor::KIND_COLLECTION,
                'party_id' => $party->id, 'amount' => abs($diff), 'date' => $op['date'] ?? null, 'payment_type' => $op['payment_type'] ?? null,
                'purpose' => $op['purpose'] ?? null, 'description' => trim((string) ($op['description'] ?? ''))], $sourceText);
        }
        // Eski borç farklıydı: tek "Borç/Alacak kaydı" satırı varsa o düzeltilir; yoksa fark kadar eski borç/alacak yazılır.
        $payable = $diff < 0; // biz daha çok borçluyuz
        $carried = PartyLedgerEntry::where('party_id', $party->id)->where(fn ($q) => $q->where('description', 'like', 'Borç kaydı%')
            ->orWhere('description', 'like', 'Alacak kaydı%'))->get();
        if ($carried->count() === 1) {
            $row = $carried->first();
            $rowPayable = $row->type === PartyLedgerEntry::TYPE_PURCHASE;
            $new = round((float) $row->amount + ($rowPayable ? -$diff : $diff), 2);
            if ($new > 0.009) {
                return self::applyEdit($s, $phone, ['ref' => 'ledger:' . $row->id, 'entry' => ['kind' => ExpenseExtractor::KIND_DEBT_NOTE,
                    'party_id' => $party->id, 'amount' => $new, 'debt_side' => $rowPayable ? 'payable' : 'receivable',
                    'date' => $row->entry_date?->toDateString(), 'description' => 'eski borç', 'project_id' => $row->project_id]], $sourceText);
            }
        }

        return self::applyRecord($s, $phone, ['kind' => ExpenseExtractor::KIND_DEBT_NOTE, 'party_id' => $party->id, 'amount' => abs($diff),
            'debt_side' => $payable ? 'payable' : 'receivable', 'description' => 'eski borç düzeltmesi', 'date' => $op['date'] ?? null], $sourceText);
    }

    /**
     * Vadesi gelen çek ödendi / tahsil edildi: yeni para kaydı YAZILMAZ (para çek verildiği / alındığı gün işlendi), çek işaretlenir.
     *
     * @return list<string>
     */
    private static function applyCheckCleared(array &$s, string $phone, array $ids, string $sourceText): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return ['check_ids boş — bekleyen çekleri party_overview (açık_çekler) ya da report kind=open_checks ile bul.'];
        }
        $checks = \App\Models\Check::with('party')->whereKey($ids)->get();
        $closed = $checks->reject(fn ($c) => in_array($c->status, ['issued', 'portfolio'], true));
        if ($checks->count() !== count($ids) || $closed->isNotEmpty()) {
            return ['Bu çeklerden bazıları yok ya da zaten işaretlenmiş (' . implode(', ', array_diff($ids, $checks->pluck('id')->all()) + $closed->pluck('id')->all()) . '). Bekleyen çekleri yeniden oku.'];
        }
        foreach ($checks as $check) {
            self::touch($s, $check->party_id ? (int) $check->party_id : null);
            $given = $check->status === 'issued';
            $s['lines'][] = '🧾 ' . \App\Support\CheckSettleMatch::line($check) . ' → *' . \App\Support\CheckSettleMatch::doneWord($given
                ? \App\Support\CheckSettleMatch::GIVEN : \App\Support\CheckSettleMatch::RECEIVED) . '* olarak işaretlenecek';
            $s['old_amounts'][] = (float) $check->amount;
        }
        $s['notes'][] = 'Çek işaretlenince bakiye değişmez — para çek verildiğinde / alındığında işlenmişti.';
        $d = ['kind' => 'check_cleared', 'check_ids' => $ids, 'chosen' => true, 'amount' => (float) $checks->sum('amount'),
            'description' => 'Çek işaretleme', 'confidence' => 'high', 'question' => null, 'source' => 'agent'];
        $child = WhatsappPendingExpense::create(['phone' => $phone, 'extracted' => $d, 'summary' => 'Çek işaretleme', 'status' => 'awaiting_confirmation']);
        $done = app(WhatsappWebhookController::class)->agentCommit($child, $sourceText);
        if ($done['status'] !== 'confirmed') {
            $child->delete();

            return [trim(str_replace(['*', '❓'], '', $done['text']))];
        }
        $s['texts'][] = trim($done['text']);
        $s['raw_lines'][count($s['lines']) - 1] = true;

        return [];
    }

    /**
     * Çek ciro (kullanıcı 19.12, Ferhat 14.11 "bu çekleri Muhammet Nalbant'a verdim"): elimizdeki alınmış çek(ler) başkasına verildi.
     * Yeni çek AÇILMAZ; alan kişiye her çek için ödeme yazılır, çek "ciro edildi" olur (CheckEndorsement — panelle aynı yol).
     *
     * @return list<string>
     */
    private static function applyCheckEndorse(array &$s, array $op): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($op['check_ids'] ?? [])))));
        if ($ids === []) {
            return ['check_ids boş — elindeki çekleri report kind=open_checks (yön "biz aldık") ya da çeki verenin party_overview → açık_çekler ile bul. '
                . 'Hangi çek olduğu belli değilse müşteriye numaralı sor (no · vade · tutar).'];
        }
        $partyId = (int) ($op['party_id'] ?? 0);
        $party = $partyId ? Party::find($partyId) : null;
        if (! $party) {
            return ['party_id: çeki kime verdiğini (kayıtlı kişi) ver. Kişi kayıtlı değilse önce sor ya da record ile yeni kişi açan bir işlemle birlikte öner.'];
        }
        $checks = \App\Models\Check::with('party')->whereKey($ids)->orderBy('due_date')->get();
        $notInHand = $checks->reject(fn ($c) => \App\Support\CheckEndorsement::canEndorse($c));
        if ($checks->count() !== count($ids) || $notInHand->isNotEmpty()) {
            return ['Bu çeklerden bazıları elde değil (yok, tahsil edilmiş, ciro edilmiş ya da bizim verdiğimiz çek): '
                . implode(', ', [...array_diff($ids, $checks->pluck('id')->all()), ...$notInHand->pluck('id')->all()])
                . '. Yalnız alınmış, elde duran çekler ciro edilir; kendi yazdığı çekse bu bir ödemedir (record payment + checks).'];
        }
        $date = is_string($op['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $op['date']) ? $op['date'] : null;
        self::touch($s, (int) $party->id);
        try {
            $entries = \App\Support\CheckEndorsement::endorse($checks, $party, $date);
        } catch (\InvalidArgumentException $e) {
            return [$e->getMessage()];
        }
        $lines = $checks->map(fn ($c) => '• ' . trim(($c->party?->name ? $c->party->name . ' çeki ' : 'Çek ') . ($c->check_number ? $c->check_number . ' ' : ''))
            . ' · vade ' . $c->due_date?->format('d.m.Y') . ' · ' . Money::format((float) $c->amount) . ' ₺');
        $head = '🔁 Çek ciro — ' . $party->name . ' *' . Money::format((float) $checks->sum('amount')) . ' ₺*'
            . ($checks->count() > 1 ? ' (' . $checks->count() . ' çek)' : '')
            . ($date && $date !== now('Europe/Istanbul')->toDateString() ? ' · ' . \Illuminate\Support\Carbon::parse($date)->format('d.m.Y') : '');
        $s['raw_lines'][count($s['lines'])] = true;
        $s['lines'][] = $head . "\n" . $lines->implode("\n");
        foreach ($entries as $entry) {
            $s['created'][] = ['ledger', (int) $entry->id];
            $s['created_lines'][] = RecordRefs::line($entry);
        }
        $s['committed_party_ids'][] = (int) $party->id;
        $s['amounts'][] = (float) $checks->sum('amount');
        foreach ($checks as $c) {
            $s['old_amounts'][] = (float) $c->amount;
        }
        if ($checks->contains(fn ($c) => (int) $c->party_id === (int) $party->id)) {
            $s['warnings'][] = 'Çeki bize veren kişiye geri veriliyor (' . $party->name . ') — müşteri bunu söylediyse sorun yok, söylemediyse sor.';
        }

        return [];
    }

    /**
     * Boş yer aç (22.12 Oktay: ÇKS belgesindeki 9 parsel için "bunları tarlalarıma ekle" → "yer ilk kayıtla açılır" deniyordu). Yer artık
     * ilk gideri beklemez; kartla onaylanır. Aynı adda (büyük/küçük harf fark etmez) kayıtlı yer atlanır; not, yerin notlarına yazılır.
     *
     * @return list<string>
     */
    private static function applyPlaceAdd(array &$s, array $places): array
    {
        if (! \App\Support\Features::places()) {
            return ['Bu işletmede ' . \App\Support\Labels::projects() . ' kapalı — yer açılamaz. Müşteriye söyle.'];
        }
        $existing = \App\Models\Project::pluck('name')->mapWithKeys(fn ($n) => [mb_strtolower(trim((string) $n)) => (string) $n])->all();
        $new = [];
        $skipped = [];
        foreach ($places as $place) {
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) (is_array($place) ? ($place['name'] ?? '') : $place)));
            $note = is_array($place) ? trim((string) preg_replace('/\s+/u', ' ', (string) ($place['note'] ?? ''))) : '';
            if ($name === '') {
                continue;
            }
            $name = mb_substr($name, 0, 120);
            $key = mb_strtolower($name);
            if (isset($existing[$key]) || isset($new[$key])) {
                $skipped[] = $existing[$key] ?? $name;

                continue;
            }
            $new[$key] = ['name' => $name, 'note' => mb_substr($note, 0, 500)];
        }
        if ($new === []) {
            return [$skipped !== [] ? 'Bu yerler zaten kayıtlı: ' . implode(', ', array_unique($skipped)) . ' — açılacak yeni yer yok; müşteriye söyle.'
                : 'places boş — açılacak yerlerin adını ver ([{name, note}]).'];
        }
        if (count($new) > 30) {
            return ['Bir kartta en çok 30 yer açılır (' . count($new) . ' istendi) — böl.'];
        }
        foreach ($new as $p) {
            \App\Models\Project::create(['name' => $p['name'], 'status' => 'active', 'notes' => $p['note'] !== '' ? $p['note'] : null]);
        }
        $label = mb_strtolower(\App\Support\Labels::project());
        $list = collect($new)->map(fn ($p) => '• ' . $p['name'] . ($p['note'] !== '' ? ' — ' . $p['note'] : ''))->implode("\n");
        $s['raw_lines'][count($s['lines'])] = true;
        $s['lines'][] = '📍 *Yeni ' . $label . (count($new) > 1 ? ' (' . count($new) . ')' : '') . "*\n" . $list;
        $s['texts'][] = '✅ ' . (count($new) > 1 ? count($new) . ' ' . $label . ' açtım' : mb_strtoupper(mb_substr($label, 0, 1)) . mb_substr($label, 1) . ' açtım') . ': '
            . collect($new)->pluck('name')->implode(', ') . '.';
        if ($skipped !== []) {
            $s['notes'][] = 'Zaten kayıtlı olduğu için atlandı: ' . implode(', ', array_unique($skipped)) . '.';
        }
        $s['places'] += count($new);

        return [];
    }

    /**
     * İade: satılan mal geri geldi / alınan mal geri verildi. Asıl kayıt durur, yanına iade yazılır — kaydı bulma, miktar/tutar hesabı
     * ve stok/bakiye etkisi eski yolun ReturnDraft'ından.
     *
     * @return list<string>
     */
    private static function applyReturn(array &$s, string $phone, array $op, string $sourceText): array
    {
        $r = array_filter([
            'party' => is_string($op['party'] ?? null) ? trim($op['party']) : null,
            'text' => is_string($op['text'] ?? null) ? trim($op['text']) : null,
            'date' => is_string($op['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $op['date']) ? $op['date'] : null,
            'side' => in_array($op['side'] ?? null, ['sale', 'purchase'], true) ? $op['side'] : null,
            'quantity' => isset($op['quantity']) && (float) $op['quantity'] > 0 ? (float) $op['quantity'] : null,
            'amount' => isset($op['amount']) && (float) $op['amount'] > 0 ? (float) $op['amount'] : null,
            'money_back' => ! empty($op['money_back']) ? true : null,
        ], fn ($v) => $v !== null && $v !== '');
        $before = (int) WhatsappPendingExpense::max('id');
        $text = \App\Services\Whatsapp\ReturnDraft::propose(null, $phone, $r);
        $child = WhatsappPendingExpense::where('id', '>', $before)->where('phone', $phone)->where('status', 'awaiting_confirmation')->latest('id')->first();
        if (! $child || ($child->extracted['kind'] ?? null) !== \App\Services\Whatsapp\ReturnDraft::KIND) {
            return [trim(str_replace(['*', '❓'], '', $text))]; // kayıt bulunamadı / hangisi diye soruyor
        }
        $partyId = ! empty($child->extracted['party_id']) ? (int) $child->extracted['party_id'] : null;
        self::touch($s, $partyId);
        $summary = (string) $child->summary;
        $done = app(WhatsappWebhookController::class)->agentCommit($child, $sourceText);
        if ($done['status'] !== 'confirmed') {
            $child->delete();

            return [trim(str_replace(['*', '❓'], '', $done['text']))];
        }
        $s['created'] = [...$s['created'], ...$done['created']];
        $s['raw_lines'][count($s['lines'])] = true;
        $s['lines'][] = $summary;
        $s['texts'][] = trim($done['text']);
        foreach (Numbers::in($summary) as $n) {
            $s['old_amounts'][] = $n;
        }

        return [];
    }

    // ── Yardımcılar ───────────────────────────────────────────────────────────────────────────

    /** Önerinin dayandığı durumun izi: işlemler + ilgili kişilerin son satırı ve bakiyesi + silinecek/düzeltilecek kayıtların hâli. */
    public static function fingerprint(array $ops, array $partyIds, array $refs): string
    {
        $parties = [];
        foreach (array_unique(array_map('intval', $partyIds)) as $id) {
            $party = Party::find($id);
            $parties[$id] = $party ? [PartyLedgerEntry::where('party_id', $id)->max('id'), PartyLedgerEntry::where('party_id', $id)->count(),
                round((float) PartyStatement::build($party)['balance'], 2)] : null; // yeni kişi önerideyken yok
        }
        ksort($parties);
        sort($refs);

        return sha1((string) json_encode([$ops, $parties, array_map(fn ($r) => RecordRefs::stamp((string) $r), $refs)]));
    }

    private static function deletedToday(): int
    {
        return (int) WhatsappPendingExpense::where('status', WhatsappPendingExpense::AGENT_CONFIRMED)
            ->where('updated_at', '>=', now('Europe/Istanbul')->startOfDay()->setTimezone(config('app.timezone')))
            ->get(['extracted'])->sum(fn ($p) => (int) ($p->extracted['deleted_count'] ?? 0));
    }

    private static function no(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}
