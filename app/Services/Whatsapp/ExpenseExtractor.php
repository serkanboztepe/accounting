<?php

namespace App\Services\Whatsapp;

use App\Models\Reminder;

use App\Models\UsageLog;
use App\Models\WhatsappMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Extracts an entry from free text and/or a document photo.
 * Uses the Claude Messages API with tool-use (guaranteed structured output).
 *
 * Entry kinds (`kind`):
 *   expense       — a cost (goods/service bought), paid or on account → Expense
 *   payment       — we paid money to a party (settles debt / advance) → ledger "odeme"
 *   sale          — we did work / sold to a party → ledger "satis" (one per item)
 *   collection    — a party paid us → ledger "tahsilat"
 *   balance_query — "how much do I owe X?" → read-only answer, nothing is saved
 *   statement     — "send X's statement" → PDF sent back (optional date range / project), nothing is saved
 *   totals_query  — "how much is owed to me in total?" → all parties, receivables / payables, nothing is saved
 *   expense_summary — "how much did I spend this month?" → expenses (+ contract deliveries) for a period, nothing is saved
 *   debt_note     — "Ali owes me 40k" / "I owe Mehmet 15k" (a standing balance, no transaction verb) → ledger satis / alis
 *   party_list    — "which parties do I have?" → list with balances, nothing is saved
 *   help          — fits none of the above → AI-written short guidance in `reply`, nothing is saved
 *   purchase      — gider takibi KAPALI firmada "Ahmet'ten 10 bin mal aldım" → cari alış (paid → alış + ödeme)
 *   agenda        — "yarın ne var?" / "bu hafta neler var?" / "20 Ekim boş mu?" → reminders + due dates + checks, nothing saved
 *   reminder      — "20 Ekim düğün çekimim var" / "her ayın 10'unda kart ödemesi" → reminders after confirmation
 *                   (event_date, event_time, lead_minutes, is_alarm, repeat; reminder times computed in code)
 *
 * Returns:
 *   kind (string), items (list<{description,amount}>), payment_type (string|null),
 *   amount (float), date (Y-m-d), due_date (Y-m-d|null), description (string),
 *   project_id (int|null), party_id (int|null),
 *   category_id (int|null), category_name (string|null),
 *   paid (bool|null — null: not stated, default applied by caller), confidence ('high'|'low'),
 *   question (string|null)  — asked back to the user when a match is missing
 */
class ExpenseExtractor
{
    private const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    /** "Bugün", "yarın", "Cuma 14:00", "2 saat sonra" kullanıcının saatine göre yorumlansın. */
    private const TIMEZONE = 'Europe/Istanbul';

    public const KIND_EXPENSE = 'expense';
    public const KIND_PAYMENT = 'payment';
    public const KIND_SALE = 'sale';
    public const KIND_COLLECTION = 'collection';
    public const KIND_BALANCE_QUERY = 'balance_query';
    public const KIND_STATEMENT = 'statement';
    public const KIND_TOTALS_QUERY = 'totals_query';
    public const KIND_EXPENSE_SUMMARY = 'expense_summary';
    public const KIND_DEBT_NOTE = 'debt_note';
    public const KIND_PARTY_LIST = 'party_list';
    public const KIND_HELP = 'help';
    public const KIND_REMINDER = 'reminder';
    public const KIND_AGENDA = 'agenda';
    public const KIND_PURCHASE = 'purchase';
    public const KIND_EMPLOYEE_SETTING = 'employee_setting'; // "Abdullah personelim, maaşı 50 bin, ayın 15'i" (EmployeeDraft)
    public const KIND_SALARY = 'salary';
    public const KIND_REMEMBER = 'remember';       // "bundan sonra kalfa deyince Mehmet'i anla" (MemoryDraft, onaylı)
    public const KIND_FORGET = 'forget';           // "kalfayı unut"
    public const KIND_RECURRING_EXPENSE = 'recurring_expense'; // "her gün ekmek 34,60 gider yaz" (RecurringDraft, onaylı)

    public const KIND_RECURRING_LIST = 'recurring_list';       // "düzenli giderlerim" — kayıt yok

    public const KIND_RECURRING_STOP = 'recurring_stop';       // "ekmek giderini durdur"

    public const KIND_MEMORY_LIST = 'memory_list'; // "neleri hatırlıyorsun" — kayıt yok                     // "Abdullah'ın maaşını verdim" → Maaş satırı + ödeme (avans düşülür)

    // Stoklu satış paketi (Satışlar/Alışlar tezgahı açık firmada; diğer firmalarda bu türler YOK):
    public const KIND_TRADE_SALE = 'trade_sale';         // satış belgesi (peşin carisiz / cariye), ürünlü ya da ürünsüz, toplu ciro
    public const KIND_TRADE_PURCHASE = 'trade_purchase'; // alış belgesi (katalogdaki mal → stoğa girer)
    public const KIND_STOCK_COUNT = 'stock_count';       // sayım: "un 9 kaldı"
    public const KIND_STOCK_QUERY = 'stock_query';       // "un ne kadar kaldı?" — kayıt yok
    public const KIND_STOCK_SETTING = 'stock_setting';   // "günde 3 kullanıyorum, 6 kala haber ver"
    public const KIND_MONTH_RESULT = 'month_result';     // "bu ay ne kazandım?" — kayıt yok
    public const KIND_PRODUCT_RENAME = 'product_rename'; // "stoktaki yemi besi yemi yap" (Oktay 17.10)

    public const KIND_PRODUCTION = 'production';         // "bu yıl 400 ton silaj ürettim" → maliyetsiz stok girişi (Oktay 16.10)

    public const KIND_PRODUCT_ADD = 'product_add';       // "un, maya, tuz kullanıyorum" → ürün kartı açılır (onayla)

    /** Anlaşma (Faz 6, 21.10): cariyle kalem kalem anlaşma + ödeme planı — borç yazmaz (AgreementDraft). Yalnız anlaşma modülü açık firmada. */
    public const KIND_AGREEMENT = 'agreement';

    /** Anlaşmadan teslim (21.10): "Kuşaktan 44,5 m³ beton geldi" → açık anlaşma kalemine bağlı alış/satış (AgreementDeliveryDraft). */
    public const KIND_AGREEMENT_DELIVERY = 'agreement_delivery';

    /** Anlaşma sorusu (21.10): "fayansta ne kaldı", "Ali Usta'yla ne durumdayız" — kayıt yok, kod cevaplar (AgreementQuery). */
    public const KIND_AGREEMENT_QUERY = 'agreement_query';

    /** Birleşik stok kartı (kodun iç türü, AI seçmez): stock_count / stock_setting / product_add + `stock_items` → StockCard. */
    public const KIND_STOCK_UPDATE = 'stock_update';

    /** Stoklu satış türleri — yalnız bu firmalarda; kayıt yolu TradeDraft. */
    public const TRADE_KINDS = [self::KIND_TRADE_SALE, self::KIND_TRADE_PURCHASE, self::KIND_STOCK_COUNT,
        self::KIND_STOCK_QUERY, self::KIND_STOCK_SETTING, self::KIND_MONTH_RESULT, self::KIND_PRODUCT_ADD,
        self::KIND_PRODUCT_RENAME, self::KIND_PRODUCTION, self::KIND_STOCK_UPDATE];

    private const KIND_HINTS = [
        self::KIND_AGREEMENT_QUERY => '- "agreement_query": anlaşmanın durumu SORULUYOR, kayıt yok ("fayansta ne kaldı", "kuşaktan ne kadar beton gelecek", '
            . '"Ali Usta\'yla ne durumdayız", "anlaşmalarım"). Bir kalem/mal soruluyorsa `query_item_ids` = AÇIK ANLAŞMALAR\'daki ilgili '
            . 'kalemlerin id\'leri; bir kişi soruluyorsa party_id ("Kamuran\'la ne durumdayız", "anlaşmaya ne kadar ödedik"); kişi + proje '
            . 'soruluyorsa ("Kamuran\'dan A Blok için neler aldık", "Kuşak A Bloğa ne getirdi") party_id + project_id; ikisi de yoksa (tüm '
            . 'anlaşmalar) boş. amount=0. Çek soruları ("tüm çeklerim", '
            . '"vadesi gelen çekler", "hangi çekler var") agreement_query DEĞİL — çek kayıtlarından cevaplanır.',
        self::KIND_AGREEMENT_DELIVERY => '- "agreement_delivery": AÇIK ANLAŞMALAR listesindeki bir cariden o kalemin malı GELDİ / işi YAPILDI (alış) ya da '
            . 'ona TESLİM EDİLDİ (satış): "Kuşaktan 44,5 m³ beton geldi", "Ali Usta tesisatın yarısını bitirdi", "5 bin tuğla geldi". Her gelen '
            . 'kalem için `delivery_lines`: agreement_item_id (listeden), quantity (miktarlı / fiyat listesi kalemde gelen miktar), amount (götürü '
            . 'kalemde: yapılan kısmın TL karşılığı — "yarısı" → toplamın yarısı, "300 binlik kısmı" → 300000; miktarlı / fiyat listesi kalemde '
            . 'YALNIZ miktar söylenmeyip tutar söylendiyse — "Kamuran 500 binlik iş yaptı" → amount 500000, quantity null; sistem miktarı '
            . 'fiyattan hesaplar, miktar SORMA), unit_price (YALNIZ '
            . 'kullanıcı fiyat söylediyse; miktarla birlikte TOPLAM tutar söylendiyse "10 m³ beton 40 bin" → unit_price = tutar ÷ miktar = 4000). '
            . 'Parası o an ödendiyse ("peşin ödedim", "parasını verdim") `paid`=true (satışta: parası alındıysa). Aynı mal birden çok açık kalemde varsa ve proje/fiyat/anlaşma adından hangisi olduğu anlaşılmıyorsa '
            . 'agreement_item_id null + `delivery_candidates` o kalemlerin id\'leri (sistem sorar — tahmin etme). Miktar da tutar da söylenmediyse quantity '
            . 'null (sistem sorar). Mesajda proje adı geçiyorsa project_id. Anlaşmada olmayan ek kalem (nakliye vb.) next_items\'a. '
            . 'Mal geldiği / iş yapıldığı SÖYLENMEDİYSE bu tür DEĞİLDİR — paradan miktar HESAPLAMA. Gelen '
            . 'mal listedeki hiçbir kaleme uymuyorsa normal alış/satış türünü seç.',
        self::KIND_AGREEMENT => '- "agreement": ANLAŞMA / SÖZLEŞME — karşı tarafla ileride gelecek mal ya da yapılacak iş için FİYAT (ve çoğu zaman miktar) '
            . 'kararlaştırıldı; mal/iş henüz gelmedi ya da parça parça gelecek. Yazıyla ("Ali Usta\'yla tesisatı 1 milyona anlaştık", "Kuşakla 500 m³ '
            . 'betonu 3800\'den anlaştık") ya da belge fotoğrafıyla (sözleşme, sipariş/proforma dökümü, el yazısı fiyat listesi, senetli satış '
            . 'sözleşmesi). Mal GELDİ / iş YAPILDI deniyorsa agreement DEĞİL (alış/satış). Anlaşma ile AYNI mesajda o anlaşmadan '
            . 'teslim de söylendiyse ("10 bin tuğlaya 1 milyona anlaştık, 3000 tuğla gitti", "…, 50 m³\'ü geldi") kind "agreement" kalır, '
            . 'teslimi kullanıcının sözüyle `next_items`\'a yaz ("3000 tuğla gitti") — anlaşma kaydolunca teslim olarak işlenir; teslim '
            . 'miktarını anlaşmanın kalemine KATMA. Borç yazılmaz. Doldur: `agreement_direction` '
            . '(purchase: biz alıyoruz / biz ödüyoruz · sale: biz satıyoruz / bize ödenecek); karşı taraf party_id/party_name — BİZİM FİRMA '
            . 'karşı taraf OLAMAZ ("BİZ" satırına bak — sözleşmede "İşveren" ya da "Alıcı" biz olabiliriz; şablondan kalma matbu ad yanlış olabilir: imza ve el yazısı düzeltme esastır; '
            . 'taraf belirsizse `unreadable`\'a yaz); `agreement_items` her kalem: miktar + birim fiyat (miktarlı) · yalnız toplam tutar (götürü '
            . 'iş: "tesisatı 1 milyona") · yalnız birim fiyat, miktar yok (fiyat listesi: "tuğla adedi 8,5"); ücretsiz/bedelsiz kalem `free`=true; '
            . '`agreement_payments` belgede/mesajda geçen her ödeme: method cash|eft|check|promissory_note (senet), amount, paid_date (verildiği '
            . 'gün), due_date (çek/senet vadesi). Başkasından devir/takas/mahsup ("X\'ten devraldı") → method cash (nakit sayılır). '
            . 'Belgede/mesajda HERHANGİ bir ödeme geçiyorsa (tutarı okunamasa da) `has_payments`=true; meaning\'de anlattığın HER ödeme '
            . 'agreement_payments\'ta da satır olmalı. Çek/senet yanında TEK tarih varsa o VADEDİR (due_date) — "verildiği gün mü vade mi" '
            . 'diye SORMA. "2. ay", "ikinci ay", "12. aya" = TAKVİM AYI (2. ay = şubat, 12. ay = aralık; geçmişte kalıyorsa gelecek yıl) — göreli DEĞİL; yalnız "3 ay sonra" / "2 ay vadeli" göreli (anlaşma tarihinden). Bekleyen anlaşma taslağına cevapta ödeme '
            . 'değişiyorsa ("çekler iki adet") agreement_payments\'ın TAMAMINI yeni hâliyle yaz; tutarı söylenmeyen ödemeyi eşit bölerek '
            . 'TAHMİN ETME — unreadable\'a yaz. Çekler mesajda YA DA BELGEDE tek tek değil KURAL olarak yazılıysa ("şubattan itibaren 11 çek", "100\'er bin 10 çek", sözleşmede "2. aydan 12. aya vade") '
            . 'agreement_payments\'a çek satırı YAZMA — `check_plan` doldur (kod böler, tutarı sorar). El yazısıyla eklenen kalemin adı yanında yazandır — kelimeyi tahmin etme / uydurma ("Ek kalem" gibi); el yazısındaki kelimeden '
            . 'emin değilsen unreadable\'a yaz ("12.000\'in yanındaki el yazısı"). Kullanıcı bir kalemin ADINI düzeltirse ("nakliye değil musluk") '
            . 'agreement_items\'ın TAMAMINI yaz (yalnız düzeltilen kalem dönerse eski ad ayrı kalem sanılır). Belgedeki ad carilerdeki addan farklıysa (kişi adı ↔ firma adı) party_certain=false. ÜSTÜ ÇİZİLİ '
            . 'satırları ve tutarları YOK SAY. Eski muhasebe programı çıktılarında tutarlar 6 fazla sıfırlı basılır (450,000,000 = 450 TL; toplamla '
            . 'karşılaştırıp doğrula). PARA, MİKTAR, FİYAT ya da KİŞİYİ etkileyen ve okuyamadığın / iki anlama gelen yeri TAHMİN ETME: `unreadable`\'a kısa Türkçe '
            . 'yaz ("ödeme tablosunda 124.000\'in yanındaki not", "çek tarihleri verildiği gün mü vade mi", "çimentonun birimi") — sistem sorar. '
            . 'EN FAZLA 3 madde, en önemlisi önce. SORMA (kullanıcı ayrıntı istemiyor): devrin/mahsubun kimden olduğu; ödeme toplamı ile '
            . 'anlaşma toplamı arasındaki %1\'den küçük (yuvarlama) fark; malın gelip gelmediği (anlaşma zaten ileride gelecek demek); üstü '
            . 'çizilip yeniden yazılmış ad/tutar (düzeltilmiş hâli geçerli); parayı etkilemeyen kenar notları; fiyatı ~0/1 basılmış kalemin '
            . 'bedelsiz olduğu (free=true yaz). '
            . 'Belgenin altındaki genel toplamı (indirim / silinen +KDV sonrası ödenecek son rakam) `document_total`\'a AYRICA yaz. Kalem '
            . 'fiyatı = gerçekte ödenecek birim fiyat: kalemde KDV hariç ve KDV dahil iki sütun varsa genel toplamla TUTAN sütunu al. '
            . 'Belgedeki önemli şartları (geçerlilik süresi, fiyata dahil olanlar, fiyat değişim kuralı) `agreement_notes`\'a kısa yaz; karşı '
            . 'tarafın belgede yazan telefonu/adresi `party_phone` / `party_address` — sözleşmedeki "Ana firma / İşi yaptıran / İşveren" '
            . 'bloğu BİZİZ, oradaki adres/telefon party_* DEĞİL (karşı tarafın kendi bloğundakini al); emin değilsen boş bırak. Belgede geçen '
            . 'şantiye/proje adları PROJELER\'de yoksa `new_projects` (tek proje ve anlaşma ona aitse project_name de olur). Ödeme planındaki İLERİ tarihli '
            . 'nakit/EFT satırlarını da agreement_payments\'a yaz (paid_date = o tarih; sistem ödendi saymaz, hatırlatma kurar). Belgede '
            . 'tarih "05,30,2027" gibi ay,gün,yıl sırasıyla yazılmışsa 2027-05-30 oku. Birden çok sayfa birlikte geldiyse hepsini TEK anlaşma '
            . 'olarak oku ve `pages_related` doldur. Açık anlaşma taslağına yeni sayfa geldiyse `continues_agreement` doldur; devamıysa '
            . 'YALNIZ bu sayfadaki kalemleri / ödemeleri / notları yaz (taslaktakileri tekrarlama). Konuşma geçmişindeki ESKİ anlaşma '
            . 'kayıtlarına dayanarak "o anlaşmaya mı eklensin" diye SORMA (silinmiş olabilir) — yalnız AÇIK ANLAŞMALAR listesindeki gerçek '
            . 'kayıtlar vardır. Kullanıcı açık sözleşme kartına "X alacaklıyız / X kaldı / kalanı şu" derse bu ESKİ sözleşmedir: '
            . '`remaining_only`=true, agreement_items YALNIZ kalan kalemler (miktarlı; fiyatı söylemediyse unit_price null — sistem sözleşme '
            . 'listesinden bulur), ödeme yazma (sistem kalanın değerini önceden ödendi sayar); fiyat SORMA. Aynı cariyle açık anlaşma varsa "yerine mi ayrı mı" diye SORMA (sistem kendisi sorar); vadesi geçmiş '
            . 'çeklerin ödenip ödenmediğini de SORMA (sistem sorar). '
            . 'amount = anlaşılan toplam (miktarlı + götürü; fiyat listesi 0). description = kısa ad ("Seramik ve vitrifiye", "Mermer işçiliği"). '
            . 'date = anlaşma/belge tarihi.',
        self::KIND_REMEMBER => '- "remember": KALICI BİLGİ ÖĞRETİLİYOR, para hareketi yok — VERİLMİŞ para ("ödedim", "verdim", "çek verdim", "anlaşmasından düş") anlaşmalı cariye de olsa ASLA remember değildir → payment ("bundan sonra kalfa deyince Mehmet Kaya\'yı anla", "unutma Recep\'le peynirin kilosunu 280\'den anlaştık", "un çuvalını hep 850\'den alıyoruz", "bana kısa yaz", "0553 Ergenekon kasası"). `memory_kind`: alias (kişi/takma ad/numara kimin) · agreement (anlaşma, karar, fiyat sözü) · price (fiyat/alışkanlık) · preference (kullanıcının asistan tercihi — nasıl konuşulacağı YA DA gelecekteki kayıtların nasıl yazılacağı: "Kaya Petrol fişlerinden plakayı da kaydet", "yakıt fişlerinde açıklamaya hep plakayı yaz", "Ali Usta ödemelerini açıklamaya işçilik diye yaz") · note. Kayıt yazımıyla ilgili kalıcı istek ("hep", "bundan sonra", "fişlerimde/fişlerden" — tekrar eden işler için) "help"/"yapamıyorum" DEĞİL → remember; tek bir kayda yönelik ("BU fişe plakayı ekle") remember DEĞİL, o kaydın düzeltmesidir. `memory_subject`: kısa konu ("kalfa", "Recep peynir fiyatı"). `memory_fact`: tek cümle bilgi ("Kalfa = Mehmet Kaya", "Recep Demirci ile peynir kilosu 280 TL"). İlgili cari/ürün varsa party_id / product_id. amount=0. '
            // 31.10 Alim Tok: "kepçe saati 1400" yalın yazılınca iş kaydı sanıldı (Haiku "5 saat"i 1.400 yazdı) — "unutma" demesi gerekmesin.
            . 'YALIN BİRİM FİYAT da fiyat öğretimidir (memory_kind price) — "unutma" denmese de: cümlede BİRİM BAŞINA fiyat var ("kepçe saati '
            . '1400", "hafriyat m³ 130", "mikabı 130", "seferi 2500", "tuğla tanesi 8,5", "mazot litresi 45") ama KİŞİ, MİKTAR ve FİİL yok (aldım / '
            . 'ödedim / çalıştı / yaptık yok) → remember ("Kepçe saati 1.400 TL"); sistem "hatırlayayım mı?" diye sorar. Sonraki işte ("Ali\'ye 5 '
            . 'saat kepçe çalıştı") İŞLETME HAFIZASI\'ndaki fiyatla hesapla (5 × 1400). Birim başına fiyat YOKSA bu kural değil: "10000 mazot", '
            . '"kira 20000" giderdir; kişi varsa ("Ahmet\'in yevmiyesi 1500", "Ali\'yle saati 1400\'den anlaştık") kendi türü. Stoklu işletmede '
            . 'ÜRÜNLER listesindeki ürünün alış fiyatı ("un çuvalı 850") "stock_setting"tir, remember değil.',
        self::KIND_RECURRING_EXPENSE => '- "recurring_expense": DÜZENLİ GİDER — her gün / her hafta / her ay KENDİLİĞİNDEN yazılacak aynı gider ("çobanlar günde 2 ekmek yiyor 17,30 TL her gün gider olarak ekle", "her ayın 1\'i kira 20 bin", "her pazartesi pazar 500"). `amount` = HER SEFERİNDEKİ tutar (miktar × birim fiyat: 2 × 17,30 = 34,60; "17:30 TL" saat değil 17,30 TL), `description` kısa ("Çobanlar ekmek"), `category_id`/`category_name`, `recurring_frequency` daily|weekly|monthly, `recurring_day` (haftalık: 1=pazartesi … 7=pazar; aylık: ayın kaçı), `recurring_start` (YYYY-MM-DD, yalnız "bugünden / yarından / 1 Kasım\'dan" denirse), `recurring_time` ("HH:MM", yalnız saat söylendiyse: "her gün 16:00\'da yaz" → "16:00"; söylenmediyse null — sabah 08:00). Bugün bir kez yapılan harcama bu DEĞİL → "expense". Hafızaya yazma.',
        self::KIND_RECURRING_LIST => '- "recurring_list": "düzenli giderlerim", "her gün ne yazılıyor" — kayıt yok. amount=0.',
        self::KIND_RECURRING_STOP => '- "recurring_stop": düzenli gideri durdur ("ekmek giderini durdur", "kira artık yazılmasın"). `description` = aranacak kelime ("ekmek"). amount=0.',
        self::KIND_FORGET => '- "forget": öğretilen bir bilgiyi unut ("kalfayı unut", "Recep fiyatını sil"). `memory_subject` = aranacak kelime ("kalfa"). amount=0.',
        self::KIND_MEMORY_LIST => '- "memory_list": "neleri hatırlıyorsun", "bana ne öğrettim" — kayıt yok. amount=0.',
        self::KIND_EMPLOYEE_SETTING => '- "employee_setting": PERSONEL BİLGİSİ — çalışanın maaşı / maaş günü söyleniyor, para hareketi YOK ("Abdullah Günhan personelim, maaşı 50 bin, ayın 15\'inde", "Ali\'nin maaşı 55 bin oldu", "Mehmet işçimiz ayın 1\'i maaş alıyor"). `party_id` (listede yoksa `party_name`), `salary_amount` (aylık), `salary_day` (ayın kaçı); söylenmeyen null; amount=0. Asistan az önce "maaşı ne kadar, ayın kaçında?" diye sorduysa cevap ("45 bin, ayın 5\'i", "45 bin") o kişi için employee_setting\'tir. "Maaşından ne kadar kaldı / ne kadar vereceğim" SORUSU kayıt değildir: CARİLER\'deki o kişinin notundaki "maaştan kalan" / "açık avans" rakamıyla cevap ver (hesap yapma).',
        self::KIND_SALARY => '- "salary": PERSONELE MAAŞ — bir çalışanın maaşı ödendi / hak edildi ("Abdullah\'ın maaşını verdim", "Ali\'ye Ekim maaşı 50 bin ödedim", "işçi maaşları: Mehmet 40 bin"). `party_id`/`party_name` = çalışan, `amount` = kullanıcının YAZDIĞI rakam (maaş ya da verilen para; kendin hesaplama, söylenmediyse 0 — sistem karttaki maaştan avans/kesintiyi düşerek hesaplar), `paid` true (verildiyse) / false ("maaşı hak etti, henüz vermedim"), `month` = hangi ayın maaşı (YYYY-MM, söylendiyse). YEVMİYE / günlük / haftalık işçi ücreti de bu türdür ("İşçi Hasan\'a 2000 yevmiye verdim" → salary, amount 2000, paid true, description "yevmiye"). Avans DÜŞÜLMÜŞ tutarı yazma; sistem açık avansı kendisi düşer. AVANS maaş değildir → "payment" + payment_purpose "advance". MAAŞTAN KESİNTİ ("Ahmet\'in maaşından 5 bin kes, 2 gün izin yaptı", "kırdığı camı maaşından düş", "ücretsiz izin, maaşından düşelim") → salary + `salary_deduction` true, `amount` = kesilen tutar, `description` = nedeni; para ödenmez.',
        self::KIND_EXPENSE => '- "expense": CARİSİZ genel harcama — belli bir kişi/firma hesabına bağlı OLMAYAN masraf ("5 bin yakıt", "kira 20 bin ödendi", "elektrik faturası", "yemek 800", "markette 2 bin"). Ödendi de olsa ödenmedi de olsa gider budur. Bir KİŞİDEN/FİRMADAN (cari) mal ya da hizmet alındıysa ("Ahmet\'ten 100 bin malzeme aldım", "Abdullah Usta\'ya sıva yaptırdım") bu gider DEĞİL, "purchase"tır.',
        self::KIND_PAYMENT => '- "payment": BİZ bir cariye PARA VERDİK, ama yeni bir mal/hizmet tarif edilmiyor ("Ahmet\'e 100 bin ödedim", "Kuşak Beton\'a 50 bin havale ettim", "ustaya 20 bin verdim"). Önceki borcu kapatır. YÖN: "X avans aldı", "X maaş aldı", "X\'e avans verdik" → para BİZDEN ÇIKTI → payment (X\'in "aldı" demesi tahsilat DEĞİLDİR; tahsilat yalnız X bize para VERDİYSE). Kişi BİZİM ÇALIŞANIMIZSA (anlamdan çıkar — personel, eleman, işçi, çoban, şoför, kalfa, çırak, "maaşından verdim" … ya da CARİLER\'de "personel") `is_staff`=true; çalışana verilen avans maaş avansıdır (payment_purpose "advance"). Çalışana amacı söylenmeden ödeme → `question`: "Maaş mı, avans mı?". Paranın NE İÇİN verildiği söylendiyse `payment_purpose`: ileride yapılacak iş ya da sonra gelecek mal için peşin ("avans", "kapora", "iş yaptıracağım", "bağlantı" / "bağlantısı ödendi" — malı önceden parasını verip sabitlemek, "ön ödeme", "peşin verdim mal sonra gelecek") → "advance" (ör. "Sinan\'a yapılan 2026 bağlantısı 2.500.000 ödendi" → payment, advance); geri alınacak ödünç ("borç verdim", "ödünç", "geri alacağım") → "loan". Verilen para yapılmış bir işin / gelmiş malın karşılığıysa ("sıva yaptırdım", "malzeme aldım ödedim") bu bir "purchase"tır (paid=true). Söylenmediyse null. GELECEK ZAMAN ödeme DEĞİLDİR — para henüz verilmedi ("Yusuf\'a 67 bin vereceğim", "vereceğim var", "ödeyeceğim"): biz ona borçluyuz → "debt_note" `debt_side`="payable", `future_payment`=true (ne alındığı söylendiyse alış/gider, ödenmedi). "Borç aldım" da ödeme DEĞİLDİR (bkz. debt_note). BİR CARİ İÇİN / ADINA BAŞKASINA ödeme (müşterinin ruhsat harcı, tapu/noter/belediye masrafı, müşteri adına ustaya/firmaya verilen para: "Abdullah Uçar\'a 26500 Necati Çimen ruhsat için ödendi", "Ali Bey\'in tapu harcını yatırdım 8 bin", "Ayşe hanım için elektrikçiye 5 bin verdim") → "payment", `party` = hesabına yazılacak cari (adına ödenen; listede yoksa yeni cari, `party_name`), `payment_purpose`="on_behalf", `description` = parayı kim aldı / ne için ("Necati Çimen — ruhsat"). O cariden bir şey ALMADIK → "purchase" DEĞİL; kişili olduğu için gider DEĞİL; ondan alacağımız olmasa da hesabına yazılır (bize borçlanır). İş durumu sorma. İki addan hangisinin hesabına yazılacağı belli değilse sor. '
            // 30.10 eval (Sonnet): "Karo işçiliğine 50 bin ödedim" → "200 m² yapıldı, peşin ödendi" kartı — para verildi diye iş yapılmış sayıldı.
            . 'AÇIK ANLAŞMASI olan cariye PARA ya da ÇEK vermek de "payment"tır ("Ali ustaya 50 bin verdim", "Kuşak\'a 250 bin çek verdim", '
            . '"anlaşmasından düş") — iş yapıldı / mal geldi denmediyse "agreement_delivery" DEĞİL, paradan miktar hesaplanmaz; hangi anlaşmaya '
            . 'sayılacağını sistem sorar.',
        self::KIND_SALE => '- "sale": BİZ bir cariye İŞ YAPTIK / SATTIK, karşılığında o bize borçlanır ("Ahmet X\'e 80 bine proje yaptım", "şantiye şefliği 30 bin"). Bir cariye MAL VERDİYSEK de satıştır: "X\'e verilen / X\'e verdim / X\'e gitti" + mal adı ya da miktarı ("Şeker\'in kardeşine verilen peynir 25 kilo 15 bin", "Ali\'ye 10 kilo bal verdim 6 bin") → "sale" — bu bir gider ya da ödeme DEĞİLDİR (biz mal ALMADIK, para VERMEDİK). "X\'e verdim" yalnız PARA ise ("ustaya 20 bin verdim") → "payment". "X\'e veresiye" / "X\'e veresiye yazdım" ("Ayşe hanıma 1.250 lira veresiye") → "sale", `paid`=false — veresiye = malı verdik, parası sonra alınacak; gider ya da borç kaydı DEĞİLDİR. Parası hemen alındıysa ("parasını aldım", "peşin sattım", "nakit aldım") ve mal VERİLDİYSE `paid`=true (peşin satış: cari borçlanmaz); söylenmediyse null. Para alındı ama mal/iş SONRA verilecekse ("parasını aldım, peyniri sonra göndereceğim", "kapora aldım", "peşin verdi, malı sonra götüreceğim") bu satış DEĞİL → "collection" + `payment_purpose`="advance".',
        self::KIND_COLLECTION => '- "collection": CARİ BİZE PARA VERDİ ("Ahmet X 50 bin ödedi", "Ahmet\'ten 20 bin tahsil ettim"). '
            // 31.10 Alim Tok: "Yapı Marketten 50 bin aldım" (satış anlaşmalı müşteri) bir turda "mal mı aldın, ödeme mi yaptın?" diye soruldu.
            . 'AÇIK SATIŞ ANLAŞMASI olan ya da "(müşteri)" notlu cariden mal adı geçmeden PARA / ÇEK "aldım" da collection\'dır ("Yapı Marketten '
            . '50 bin aldım", "Yapı Market 50 bin verdi", "Mehmet\'ten 200 bin çek aldım") — mal alışı ya da teslim DEĞİL; hangi anlaşmaya '
            . 'sayılacağını sistem sorar. Mal adı geçiyorsa ("Yapı Marketten 50 binlik çimento aldım") alıştır. DİKKAT: "ödedim" (biz verdik → payment) ile "ödedi" (o verdi → collection) farklıdır. Para, mal/iş henüz VERİLMEDEN peşin alındıysa (müşteri avansı: "Zülfikar 3 bin verdi, peyniri sonra vereceğim", "kapora aldım", "parasını aldım malı sonra göndereceğim") → `payment_purpose`="advance", `description` ne verilecekse ("20 kg peynir"). Müşteri bize alacaklı olur; satış AÇMA. ÇEKLE TAHSİLAT ("Ahmet\'ten 3 çek aldım", "Ali çek verdi vadesi 30.11", çek fotoğrafı + "Ahmet verdi"): `payment_type`="other", her çek `checks`\'e ayrı satır (no, vade yazıldığı gibi, tutar); çekler KURAL olarak söylendiyse ("100\'er bin 3 çek, kasımdan itibaren") `check_plan`. Cari = çeki BİZE VEREN kişidir (mesajda adı geçen); çekin üstündeki matbu keşideci başkası olabilir (ciro edilmiş çek) — kullanıcı kimden aldığını yazmadıysa `question`: "Bu çeki kimden aldın?".',
        self::KIND_BALANCE_QUERY => '- "balance_query": kayıt değil, SORU ("Ahmet\'e ne kadar borcum var?", "Ahmet\'in bakiyesi ne?"). Belirli bir cari ADI şart; isim yoksa ("Borcum ne kadar", "Tüm borç", "Alacağım ne kadar") → "totals_query". Hiçbir şey kaydedilmez; amount=0. Mesaj YALNIZ bir kişi adıysa (yanında "cari", "durum", "hesap", "ne durumda" olsun olmasın: "Özkan Varlı", "Özkan varlı cari", "Ahmet durum") ve açık bir soru / onay bekleyen kayıt yoksa bu türdür — "ne yapayım?" diye SORMA. Ad CARİLER\'de yoksa da yazılan adı `party_name`e koy (kod "bulamadım, ne yapmamı istersin?" der).',
        self::KIND_DEBT_NOTE => '- "debt_note": işlem fiili OLMADAN söylenen bir ALACAK/BORÇ durumu — eski/devreden hesap, veresiye ("Ali\'den 40 bin alacağım var", "Ahmet bana 20 bin borçlu", "Mehmet\'e 15 bin borcum var", "Kuşak Beton\'a 50 bin borçluyum"). `debt_side`: o bize borçlu → "receivable", biz ona borçluyuz → "payable"; yön fiilden AÇIKÇA anlaşılmıyorsa ("Serkan adına 10000 borç", "Ali 5 bin borç", "Veli ile 3 bin hesap") → "unclear" — TAHMİN ETME, kullanıcıya sorulur. Cari zorunlu (isim yoksa `question`="Kimden alacağın var? Adını yazar mısın?" ya da "Kime borcun var? Adını yazar mısın?"). Soru cümlesi DEĞİLDİR ("Ali\'ye ne kadar borcum var?" → balance_query). PARAYI BİZ ALDIYSAK ve geri vereceksek ("Ali\'den 10 bin borç aldım", "Ali\'den ödünç aldım", "Ali\'den 5 bin daha borç aldım") → "debt_note", `debt_side`="payable" (biz ona borçlandık), `description`="Borç alındı" — bu "payment"/"loan" (borç VERDİM) DEĞİLDİR, yön terstir. Gelecek zamanda verilecek para ("Ahmet\'e 20 bin vereceğim", "vereceğim var") da "payable"dır (`future_payment`=true). BORCU ÖDEDİYSEK bu borç kaydı DEĞİL, ÖDEMEDİR: "Hazal\'a borcum ödendi", "Ali\'ye borcumu ödedim", "borcumu kapattım", "borcumu iade ettim" → "payment" + `debt_repayment`=true (sistem kayıtlı borcu kapatır; kayıtlı borç yoksa eski borç + ödeme yazar, "ne için verdin?" sorulmaz).',
        self::KIND_PARTY_LIST => '- "party_list": carilerin LİSTESİ isteniyor, belirli bir isim yok ("Hangi carim var?", "Carilerimi göster", "Cari hesabı kontrol et", "Kimlerle hesabım var?"). Hiçbir şey kaydedilmez; amount=0.',
        self::KIND_PURCHASE => '- "purchase": bir CARİDEN mal/hizmet ALDIK ("Ahmet\'ten 10 bin mal aldım", "Kuşak\'tan 20 bin malzeme aldım, 15 Kasım\'da ödeyeceğim", "Mehmet\'ten 5 bin yem aldım nakit ödedim"). Cari zorunlu. `paid`: "ödedim / nakit / peşin / havale" → true; "sonra ödeyeceğim / veresiye / borç" ya da hiç söylenmediyse false. Ödeme tarihi söylendiyse `due_date`. Bu bir ÖDEME DEĞİLDİR ("Ahmet\'e 10 bin ödedim" → payment). Alınan şey HİZMET/İŞÇİLİKSE (nakliye, tamir, usta, işçilik) `is_service`=true; malsa false.',
        self::KIND_AGENDA => '- "agenda": TAKVİM / PROGRAM sorusu — bir günde ya da aralıkta ne var ("Yarın ne var?", "Bu hafta neler var?", "20 Ekim boş mu?", "Pazartesi programım ne?", "Bu ay ödemelerim ne zaman?"). Hiçbir şey kaydedilmez; amount=0. `date_from`/`date_to` (YYYY-MM-DD): tek gün sorulduysa ikisi de o gün; "bu hafta" / "önümüzdeki günler" → bugün / bugün+6 (hafta sonu sorulsa da 7 gün); "gelecek hafta" → gelecek Pazartesi / Pazar; "bu ay" → bugün / ay sonu; söylenmediyse ikisi de null (önümüzdeki 7 gün). Harcama sorusu ("bu hafta ne harcadım") DEĞİLDİR → "expense_summary"; yeni bir olay/hatırlatma bildirimi ("20 Ekim\'de düğünüm var") DEĞİLDİR → "reminder".',
        self::KIND_REMINDER => '- "reminder": HATIRLATMA isteği ya da hatırlatılacak bir OLAY/RANDEVU/ÖDEME GÜNÜ ("20 Ekim\'de düğün çekimim var", "yarın saat 11\'de kuaförüm var, 2 saat önce hatırlat", "kredi kartına her ayın 10\'unda ödemem var", "sıvacı 10 gün sonra gelecek, hatırlat", "Cuma Ali\'den parayı almayı hatırlat", "2 saat sonra hatırlat: ustayı ara", "kasko her yıl 3 Mart\'ta"). Kayıt değil; amount=0. `description` = olay/iş KISA ("Düğün çekimi", "Kuaför randevusu", "Kredi kartı ödemesi", "Ali\'den parayı al"). `event_date` (YYYY-MM-DD) olay günü (gün adı → bugünden sonraki ilk o gün; "10 gün sonra" → bugün+10; "her ayın 10\'u" → bugünden sonraki ilk 10\'u, bugün 10\'uysa bugün). `event_time` ("HH:MM") SADECE saat söylendiyse; "2 saat sonra" → şu an+2 saat. `lead_minutes` SADECE "ne kadar önce" söylendiyse ("2 saat önce" → 120, "2 gün önce" → 2880, "1 hafta önce" → 10080), yoksa null — varsayılanı sistem uygular, SEN HESAPLAMA. `is_alarm`=true: kullanıcı tam o anda hatırlatılmak istiyor, ortada ayrı bir olay yok ("saat 15\'te hatırlat: Ahmet\'i ara", "2 saat sonra hatırlat"); olay/randevu/ödeme günü ise false. `repeat`: "her gün" → "daily" (`event_date` bugün, saati geçtiyse yarın), "her hafta / her pazartesi" → "weekly", "her ay / her ayın 10\'u" → "monthly", "her yıl" → "yearly", yoksa null. Kullanıcı HATIRLATMANIN SAATİNİ söylediyse ("her gün 16:00\'da hatırlat", "saat 9\'da hatırlat", "bu gideri her gün 4\'te hatırlat") hatırlatma TAM o saatte gider: `is_alarm`=true, `event_time` o saat, `lead_minutes` null — bir saat önce DEĞİL. Cari geçiyorsa `party_id` (listede yoksa party_name YAZMA). Gün belli değilse ("sonra hatırlat") `event_date`=null, `question`="Ne zaman hatırlatayım?". DİKKAT: "Ali\'ye 45 bin sattım, 14 Kasım\'da ödeyecek" bir SATIŞTIR (sale + due_date), reminder değil. Olay SAATSİZ ama hatırlatmanın saati söylendiyse ("30 Ekim ödeme, sabah 10\'da hatırlat") → `notify_time`="10:00" (event_time DEĞİL). KAYITLI bir hatırlatmayı DEĞİŞTİRME isteği ("hatırlatmaları saat 10\'da yap", "tarihi 31 yap", "2 gün önce de hatırlat") → yine "reminder" + `updates_reminder_id` = AKTİF HATIRLATMALAR\'daki id; yalnız DEĞİŞEN alanı doldur (saatsiz olaya saat → `notify_time`), diğerlerini null bırak — sistem eski/yeni kartı gösterip onaylatır.',
        self::KIND_HELP => '- "help": yukarıdaki türlerin HİÇBİRİNE uymayan mesaj — selam, teşekkür, "ne yapabilirsin", "cari hesap kayıt" gibi yarım/anlaşılmayan istekler, desteklenmeyen işler. Hiçbir şey kaydedilmez; amount=0. `reply` alanına KISA (en fazla 3 cümle), samimi Türkçe bir cevap yaz: ne anladığını söyle ve yapabildiğin bir işe ÖRNEK CÜMLEYLE yönlendir (örnekler yalnız bu listedeki türlerden). Yapamadığın şeyi yapabilirmiş gibi, kayıt yapmışsın gibi SÖYLEME (cariye / üçüncü kişiye mesaj gönderemezsin, "iletebilirim" deme). Bir cariye mesaj ya da ekstre gönderme isteği ("Ferdi\'ye mesaj at") "help" DEĞİL → "statement" + `forward_to_party`=true. Tutarı ya da ismi eksik bir İŞLEM ise "help" SEÇME — o türü seç ve `question` ile eksiği sor.',
        self::KIND_TOTALS_QUERY => '- "totals_query": TÜM CARİLER için toplam SORUSU, belirli bir cari YOK ("Toplam alacağım ne kadar?", "Kimden alacağım var?", "Toplam borcum ne?", "Kime borçluyum?", "Genel durum ne?"). GİDER/HARCAMA/MASRAF sorusu bu DEĞİLDİR (→ "expense_summary"). Hiçbir şey kaydedilmez; amount=0. `totals_side`: alacak sorusu → "receivable", borç sorusu → "payable", genel/ikisi → "both". Proje söylendiyse `project_id`.',
        self::KIND_EXPENSE_SUMMARY => '- "expense_summary": bir DÖNEMDE ne kadar HARCANDIĞI sorusu ("Bu ay ne kadar giderim var?", "Gider ?", "Giderlerim", "Masraflar ne durumda?", "Eylül\'de ne harcadım?", "Bu yıl toplam masrafım ne?", "Cumhuriyet\'te bu ay ne harcadım?", "Geçen ay yakıta ne verdim?"). Borç/alacak sorusu DEĞİL. Hiçbir şey kaydedilmez; amount=0. Dönem: `date_from`/`date_to` ("bu ay" → ayın 1\'i / bugün; "geçen ay" → geçen ayın 1\'i / son günü; "Eylül" → bu yılın 09-01 / 09-30; "bu yıl" → 01-01 / bugün); dönem söylenmediyse ikisi de null (bu ay sayılır). Proje söylendiyse `project_id`.',
        self::KIND_TRADE_SALE => '- "trade_sale": BİZ MAL/ÜRÜN SATTIK ya da günün CİROSU. ("30 ekmek sattım", "Lokantaya 50 ekmek veresiye verdim", "Ali\'ye 4 lastik + montaj 12 bin", "bugün 10.000 nakit 15.000 kart", "bugünkü ciro 25 bin"). Ürünler aşağıdaki ÜRÜNLER listesinden: her biri `items`\'a {product_id, description, quantity, unit_price?, amount?}; listede yoksa product_id null ve description\'a adı. Fiyat söylenmediyse unit_price/amount boş bırak (karttaki fiyat kullanılır). Ürün sayılmadan sadece tutar ("bugün 25 bin ciro") → items boş, `amount` toplam. Nakit/kart ayrı söylendiyse `cash_amount` / `card_amount`. Toplama indirim söylendiyse ("500 indirim yaptım") `discount` — kalem fiyatlarını değiştirme. CARİ: kişi/firma adı geçiyorsa (veresiye) `party_id`/`party_name`, `paid`=false; "peşin / nakit aldım / parasını aldım" denirse `paid`=true; kişi adı yoksa `paid`=true (peşin, cari sorma). Mal verip parası sonra alınacaksa bu "debt_note" DEĞİL, "trade_sale"dir.',
        self::KIND_TRADE_PURCHASE => '- "trade_purchase": STOKTA TUTULAN bir MAL/HAMMADDE ALDIK ya da GELDİ — stoğa girer ("Ak Un\'dan 20 çuval un aldım", "10 çuval un aldım 8.500 nakit ödedim", "unlar geldi 35 çuval, çuvalı 900 olmuş", "Lastikçi Ali\'den 8 lastik aldım"). `items` aynı biçimde (product_id + quantity + varsa unit_price/amount); fiyat "tanesi/çuvalı X" ise unit_price, toplam söylendiyse amount; söylenmediyse ikisi de null (son alış fiyatı kullanılır). ÜRÜNLER listesinde yoksa da adet/çuval/kg/paket ile sayılan mal ise trade_purchase: product_id null, `unit` = birim ("çuval", "kg") — sistem ürün kartı açmayı sorar. Kimden alındıysa `party_id`/`party_name`; söylenmediyse ikisi de null (son alınan yer kullanılır). `paid`: "ödedim / nakit / peşin / havale" → true (alış + ödeme birlikte); "veresiye / sonra ödeyeceğim" → false; söylenmediyse null. Tüketilen MASRAF (mazot, kira, fatura, yemek, temizlik) bu DEĞİL → "expense".',
        self::KIND_STOCK_COUNT => '- "stock_count": SAYIM — elde kalan miktar söyleniyor ("un 9 çuval kaldı", "elimde 12 lastik var", "maya 3 paket"). `product_id` (ÜRÜNLER listesinden — yalnız AYNI ürünse; "buzağı yemi" listedeki "Yem" DEĞİLDİR; yoksa null + `product_name` = yazılan ad ve `unit`) ve `counted_quantity`. Kayıt sistemdeki stoğu bu sayıya eşitler. Soru biçimindeyse ("un ne kadar kaldı?") bu DEĞİL → "stock_query". STOK KARTI: elde kalan miktar, günlük kullanım ("günde 12 gidiyor", "3 günde 1"), uyarı eşiği ("15 kalınca haber ver") ya da yeni ürün — BİR YA DA BİRDEN ÇOK ürün tek mesajdaysa hepsini `stock_items`\'a yaz (her ürün bir satır, kendi miktarı ve ayarıyla; hepsi tek kayıt, tek onay). Ayrı kayıt ya da `next_items` YAPMA ("32 besi yemi, 17 ezme, 10 buzağı yemi var güncelle" → 3 satır; "33 kuzu yemi var günde 16 gidiyor" → 1 satır: quantity 33 + usage_amount 16). Listede olan ürüne yalnız "X ekle" denirse quantity_mode "unclear" (sistem sorar). O an mal GELDİYSE/ALINDIYSA ("10 yem geldi", "aldım") bu değil → "trade_purchase".',
        self::KIND_STOCK_QUERY => '- "stock_query": STOK SORUSU ("un ne kadar kaldı?", "stokta ne var?", "hangi mallar bitiyor?"; tek başına "stoklarım", "stoklarımı göster", "stok" da budur → product_id null, tüm liste). Belirli ürün varsa `product_id`, yoksa null (tüm liste). Hiçbir şey kaydedilmez; amount=0.',
        self::KIND_STOCK_SETTING => '- "stock_setting": GÜNLÜK KULLANIM / UYARI / ALIŞ FİYATI AYARI ("unu günde 3 çuval kullanıyorum, 6 kala haber ver", "maya 2 paket kalınca haber ver", "unu çuvalı 850\'den alıyorum"). Kullanım/eşik için `stock_items` kullan (bkz. stock_count STOK KARTI; birden çok ürün de olur); alış fiyatı için `product_id` (listede yoksa null + `product_name` ve `unit`), `daily_usage` (her gün aynı miktar kullanılıyorsa), `reorder_level` (kaç kalınca haber verilsin), `purchase_price` (birim alış fiyatı). Söylenmeyeni null bırak; amount=0. O an bir mal GELDİYSE/ALINDIYSA bu değil → "trade_purchase".',
        self::KIND_PRODUCT_RENAME => '- "product_rename": ÜRÜN KARTININ ADI DEĞİŞİYOR ("stoktaki yemi besi yemi yap", "Yem adını Besi yemi olarak değiştir"). `product_id` = ÜRÜNLER listesindeki MEVCUT kart, `product_name` = YENİ ad. Stok ve geçmiş aynen kalır; amount=0. Taslaktaki bir kalemi düzeltmek bu DEĞİL.',
        self::KIND_PRODUCTION => '- "production": ÜRETİM — kendi ürettiğimiz/yetiştirdiğimiz mal stoğa giriyor; alış ya da gider DEĞİL, para yok ("bu yıl 400 ton silaj, 15 ton saman ürettim", "50 kg peynir yaptık", "yonca 3. biçim 25.000 kg"). `items`: her ürün {description=ad, quantity, unit, product_id = ÜRÜNLER listesinde AYNI ürün varsa}. amount=0.',
        self::KIND_PRODUCT_ADD => '- "product_add": STOKTA TUTULACAK ÜRÜN(LER) TANITILIYOR, alış/satış yok ("un, maya, tuz, şeker kullanıyorum", "ürün ekle: un çuval", "simit de satıyorum"). `items`: her ürün {description=ad, unit=birim ("çuval","kg","paket","adet"; söylenmediyse null), unit_price=alış fiyatı söylendiyse, quantity=ELDEKİ MİKTAR söylendiyse ("400 ton saman ekle" → 400; açılış stoğu olur)}. ÜRÜNLER listesinde olanları yazma. amount=0. Miktar, günlük kullanım ya da uyarı eşiği de söylendiyse `stock_items` kullan (bkz. stock_count STOK KARTI) — tek kart, tek onay; next_items\'a ATMA.',
        self::KIND_MONTH_RESULT => '- "month_result": CİRO / KAZANÇ / KALAN sorusu ("bu ay ne kazandım?", "Eylül ne kaldı?", "ciro ne kadar?", "bugünkü ciro", "dünkü cirolar", "14.10 toplam ciro", "iki günlük ciro ve gider", "bu hafta ne kaldı", "toplam kalan para"). GÜN ya da ARALIK söylendiyse `date_from` / `date_to` (YYYY-MM-DD; "bugün" → bugün/bugün, "dün" → dün/dün, "14.10" → o gün, "iki günlük" → dün/bugün, "bu hafta" → pazartesi/bugün); yalnız AY söylendiyse `month` (YYYY-MM); hiçbiri yoksa ikisi de null (= bu ay). Hiçbir şey kaydedilmez; amount=0. Kasa/şube adı geçse de ("Araştırma kasa ne kadar", "dünkü Ergenekon ciro") bu bir CİRO sorusudur, cari bakiyesi DEĞİL.',
        self::KIND_STATEMENT => '- "statement": EKSTRE / hesap dökümü İSTEĞİ ("Ali\'nin ekstresini at", "Kuşak Beton ekstresi", "Ali\'nin Eylül ekstresi", "Ali\'nin Cumhuriyet ekstresi"). Yazım hataları ve eş anlamlılar da ekstredir — SORMA, gönder: "ekstra", "extra", "extre", "ektre", "ekstire", "ekistre", "eksre", "döküm", "hesap dökümü", "hareketleri", "kişi adı + pdf" ("Hazal doğan ekstra", "Ferhat extre gönder", "Serkan pdf", "Ali döküm" → statement). Hiçbir şey kaydedilmez; amount=0. Dönem söylendiyse `date_from`/`date_to` (ör. "Eylül" → bu yılın 09-01 / 09-30; "bu ay" → ayın 1\'i / bugün; "2026" → 01-01 / 12-31), proje söylendiyse `project_id`. Kullanıcı ekstrenin ya da bir mesajın CARİYE (üçüncü kişiye) gönderilmesini istiyorsa ("Ferdi\'ye at", "Ferdi Cengiz\'e mesaj at", "ekstresini ona gönder", "müşteriye yolla") → yine "statement" ve `forward_to_party`=true (biz cariye mesaj atamayız, kullanıcıya iletmesi söylenir).',
    ];

    /**
     * Kurulumda açık modüllere göre izinli türler (APP_PROFILE ile):
     *   mimar: sale, collection, balance_query · müteahhit: hepsi · toptancı: expense, collection, balance_query.
     * Tedarikçi tarafı kapalı → "payment" yok; gider kapalı → "expense" yok; Direkt Satış açık → "sale" yok
     * (satış kalemli/stoklu Direkt Satış'tan girilir — iki ayrı satış yolu olmasın).
     *
     * @return list<string>
     */
    public static function allowedKinds(): array
    {
        return array_values(array_filter([
            \App\Support\Features::expenses() ? self::KIND_EXPENSE : null,
            \App\Support\Features::supplierSide() ? self::KIND_PAYMENT : null,
            \App\Support\Features::stockSales() ? null : self::KIND_SALE,
            self::KIND_COLLECTION,
            self::KIND_BALANCE_QUERY,
            self::KIND_STATEMENT,
            self::KIND_TOTALS_QUERY,
            \App\Support\Features::expenses() ? self::KIND_EXPENSE_SUMMARY : null,
            self::KIND_DEBT_NOTE,
            self::KIND_PARTY_LIST,
            self::KIND_HELP,
            self::KIND_REMINDER,
            self::KIND_AGENDA,
            self::KIND_REMEMBER,
            self::KIND_FORGET,
            self::KIND_MEMORY_LIST,
            \App\Support\Features::expenses() ? self::KIND_RECURRING_EXPENSE : null,
            \App\Support\Features::expenses() ? self::KIND_RECURRING_LIST : null,
            \App\Support\Features::expenses() ? self::KIND_RECURRING_STOP : null,
            // Personel: maaş/avans ödemesi var → ödeme açık firmalarda (mimar paketi değişmez — Ferhat kararı).
            \App\Support\Features::supplierSide() ? self::KIND_EMPLOYEE_SETTING : null,
            \App\Support\Features::supplierSide() ? self::KIND_SALARY : null,
            // Tedarikçi tarafı açık: "Ahmet'ten mal aldım" alış olur (cari hesabı), gider değil — gider yalnız carisiz
            // harcama. Gider kapalı firmada yoksa en yakın kalıp "ödeme" seçiliyor, yön ters çıkıyordu (Burak, 2026-10-10).
            \App\Support\Features::supplierSide() ? self::KIND_PURCHASE : null,
            // Stoklu satış paketi: yalnız Satışlar/Alışlar tezgahı açık firmada (mevcut firmalarda hiçbiri yok).
            \App\Support\Features::salesDesk() ? self::KIND_TRADE_SALE : null,
            \App\Support\Features::stockPurchases() && \App\Support\Features::stock() ? self::KIND_TRADE_PURCHASE : null,
            self::tradeStock() ? self::KIND_STOCK_COUNT : null,
            self::tradeStock() ? self::KIND_STOCK_QUERY : null,
            self::tradeStock() ? self::KIND_STOCK_SETTING : null,
            self::tradeStock() ? self::KIND_PRODUCT_ADD : null,
            self::tradeStock() ? self::KIND_PRODUCT_RENAME : null,
            self::tradeStock() ? self::KIND_PRODUCTION : null,
            \App\Support\Features::monthlyResult() ? self::KIND_MONTH_RESULT : null,
            \App\Support\Features::agreements() ? self::KIND_AGREEMENT : null,
            \App\Support\Features::agreements() ? self::KIND_AGREEMENT_DELIVERY : null,
            \App\Support\Features::agreements() ? self::KIND_AGREEMENT_QUERY : null,
        ]));
    }

    /**
     * AI'ya sunulan türler. Stoklu alış (Mal alışı) açık firmada basit cari alışı GÖSTERİLMEZ: "Ak Un'dan 20 çuval un
     * aldım" stoğa girmeyen basit alışa düşmesin. Carili kayıt yine cariye gider — AI gider seçer, fitToModules
     * (TradeDraft::route sonrası) ürünsüz carili gideri basit alışa çevirir.
     *
     * @return list<string>
     */
    public static function aiKinds(): array
    {
        $kinds = self::allowedKinds();
        if (in_array(self::KIND_TRADE_PURCHASE, $kinds, true)) {
            $kinds = array_values(array_diff($kinds, [self::KIND_PURCHASE]));
        }

        return $kinds;
    }

    /** Stok türleri (sayım / soru / ayar) yalnız stoklu satış paketinde — Yeni Yapı gibi eski stoklu firmada değişiklik yok. */
    private static function tradeStock(): bool
    {
        return \App\Support\Features::stock() && (\App\Support\Features::salesDesk() || \App\Support\Features::stockPurchases());
    }

    /**
     * Gider takibi kapalı firmada gider taslağı ASLA kalmasın. Eskiden AI izinsiz tür döndürünce (ya da "Ne için
     * verdin?" → "1"/"malzeme aldım") taslak gidere düşüyordu — Ferhat (10 Ekim) ve Burak (11 Ekim) giderleri.
     * Carisi belliyse ve tedarikçi tarafı açıksa alış olur; değilse kayıt yok, açıklama döner.
     */
    public static function fitToModules(array $d): array
    {
        // Stoklu satış paketi: hedef (gider / alış belgesi / satış belgesi) KODDA, katalog eşleşmesine göre.
        $d = TradeDraft::route($d);

        if (($d['kind'] ?? self::KIND_EXPENSE) !== self::KIND_EXPENSE) {
            return $d;
        }

        // Stoklu firma, YENİ firmadan alış (kullanıcı kararı 19.10, Akkuş "Bizim toptan 18.261 tl gider"): parası AÇIKÇA ödendi ve ne
        // alındığı belli değil → gider (carisiz, açıklamada firma adı) — her toptancı için cari açılmaz. Ödenmedi denirse ("ödenmedi"
        // düzeltmesi dahil) cariye döner (bir şey alındı, borç var). Mevcut cari, gider kapalı firma, stoksuz firmalar: eskisi gibi alış.
        // Yazılı giderde firma adı (seller_name, stoklu firma): mevcut cariyse ya da ödenmediyse cari alış; değilse gider + firma adı.
        if (TradeDraft::enabled() && \App\Support\Features::expenses() && empty($d['from_document']) && empty($d['party_id']) && empty($d['party_name'])
            && empty($d['supplier_name']) && ! empty($d['seller_name']) && empty($d['items']) && empty($d['settles_expense_id'])) {
            $seller = trim((string) $d['seller_name']);
            if (($d['paid'] ?? null) === false || TurnTrace::read('fitToModules.sellerIsParty', fn () => \App\Models\Party::where('name', $seller)->exists(), ['name' => $seller])) {
                $d['party_name'] = $seller;
            } else {
                $desc = trim((string) ($d['description'] ?? ''));
                $d['description'] = $desc !== '' && str_contains(mb_strtolower($desc), mb_strtolower($seller)) ? $desc : trim($seller . ' — ' . $desc, ' —');
                $d['supplier_name'] = $seller;

                return $d;
            }
        }
        if (! empty($d['supplier_name']) && empty($d['party_id']) && empty($d['party_name']) && ($d['paid'] ?? null) === false) {
            $d['party_name'] = $d['supplier_name'];
            $d['supplier_name'] = null;
        }
        if (self::paidSupplierAsExpense($d)) {
            $name = trim((string) $d['party_name']);
            $desc = trim((string) ($d['description'] ?? ''));
            $d['description'] = $desc !== '' && str_contains(mb_strtolower($desc), mb_strtolower($name)) ? $desc : trim($name . ' — ' . $desc, ' —');
            $d['supplier_name'] = $name;
            $d['party_name'] = null;

            return $d;
        }

        // Carisi olan kayıt gidere değil carinin hesabına yazılır (alış); gider yalnız carisiz harcama.
        // "Sinan'a bağlantı ödendi" carili gider olunca hem gider şişti hem ekstre "hesap kapalı" dedi (Taner, 13 Ekim).
        // İstisna: eski ödenmemiş carili giderin ödemesi (settles_expense_id) gider yolunda kapanır.
        if (in_array(self::KIND_PURCHASE, self::allowedKinds(), true) && (! empty($d['party_id']) || ! empty($d['party_name']))
            && empty($d['settles_expense_id'])) {
            $d['kind'] = self::KIND_PURCHASE;
            $d['category_id'] = $d['category_name'] = $d['settles_expense_id'] = null;
            if (! \App\Support\Features::places()) {
                $d['project_id'] = $d['project_name'] = null;
            }
            $d['paid'] = (bool) ($d['paid'] ?? false); // carili ve ödendiği söylenmemiş → ona borçlandın

            return $d;
        }

        // Alış kapalı firma (28.10, giderden kişi sökümü): gider kişiye bağlanmaz — adı açıklamaya, kayıt kişisiz gider kalır.
        if (\App\Support\Features::expenses() && (! empty($d['party_id']) || ! empty($d['party_name'])) && empty($d['settles_expense_id'])) {
            $name = trim((string) (! empty($d['party_id'])
                ? TurnTrace::read('fitToModules.partyName', fn () => \App\Models\Party::whereKey($d['party_id'])->value('name'), ['id' => $d['party_id']])
                : $d['party_name']));
            $desc = trim((string) ($d['description'] ?? ''));
            $d['description'] = $name === '' || str_contains(mb_strtolower($desc), mb_strtolower($name)) ? $desc : trim($name . ' — ' . $desc, ' —');
            $d['party_id'] = $d['party_name'] = null;

            return $d;
        }

        if (\App\Support\Features::expenses()) {
            return $d;
        }

        // Kişi var ama adı yok ("yemciden 12 bin yem aldım" → "Hangi yemci?"): alış olarak sor, harcama sanma (Erkan, 12 Ekim).
        if (in_array(self::KIND_PURCHASE, self::allowedKinds(), true) && ! empty($d['question'])) {
            $d['kind'] = self::KIND_PURCHASE;
            $d['category_id'] = $d['category_name'] = $d['settles_expense_id'] = null;
            $d['project_id'] = $d['project_name'] = null;
            $d['paid'] = (bool) ($d['paid'] ?? false);

            return $d;
        }

        $d['kind'] = self::KIND_HELP;
        $d['reply'] = 'Bu hesapta harcama takibi kapalı, sadece kişi ve firma hesapları tutuluyor.'
            . (in_array(self::KIND_PURCHASE, self::allowedKinds(), true) ? ' Bir kişiden aldıysan adıyla yaz, örneğin: "Ahmet\'ten 10 bin mal aldım".' : '')
            . (in_array(self::KIND_SALE, self::allowedKinds(), true) ? ' Satış olarak yazmak istersen: "Ahmet\'e 50 bin proje yaptım".' : '');

        return $d;
    }

    /** Peşin ödenmiş, içeriği belirsiz, yeni firmadan alış → gider mi (yalnız stoklu paket + gider takibi açık). */
    private static function paidSupplierAsExpense(array $d): bool
    {
        return TradeDraft::enabled() && \App\Support\Features::expenses() && empty($d['party_id']) && ! empty($d['party_name'])
            && ($d['paid'] ?? null) === true && empty($d['paid_from_habit']) && empty($d['items'])
            && empty($d['settles_expense_id']) && empty($d['debt_repayment']) && empty($d['contract_id'])
            && empty($d['is_staff']) && empty($d['staff_hint']) && empty($d['payment_purpose'])
            && ! TurnTrace::read('paidSupplierAsExpense.partyExists', fn () => \App\Models\Party::where('name', trim((string) $d['party_name']))->exists(), ['name' => $d['party_name']]);
    }

    /**
     * @param  array{media_type:string,data:string}|null  $image  base64 image
     * @param  array|null  $previous  önceki taslak — verilirse yeni mesaj DÜZELTME sayılır
     * @param  array{party_id:int,party_name:string,balance:float,balance_note:string}|null  $lastParty
     *         son 30 dk'da konuşulan cari (ConversationContext) — "ondan / ona / daha / hepsini" ona bağlanır
     * @param  string|null  $phone  yazan numara — numaraya özel hafıza (tercih: "fişte plakayı yaz") fişte de uygulansın
     */
    public function extract(?string $text, ?array $image = null, ?array $previous = null, ?array $lastParty = null, ?string $phone = null): array
    {
        $apiKey = config('services.anthropic.api_key');
        if (empty($apiKey)) {
            throw new RuntimeException('ANTHROPIC_API_KEY tanımlı değil (.env).');
        }

        $content = [];
        // $image: tek görsel ya da görsel listesi (birlikte gönderilen sözleşme sayfaları — tek okumada tek kart, 22.10).
        foreach ($image === null ? [] : (array_is_list($image) ? $image : [$image]) as $img) {
            $content[] = [
                // PDF (dekont) belge olarak, diğerleri resim olarak.
                'type' => $img['media_type'] === 'application/pdf' ? 'document' : 'image',
                'source' => [
                    'type' => 'base64',
                    'media_type' => $img['media_type'],
                    'data' => $img['data'],
                ],
            ];
        }
        $userText = trim($text ?: '');
        if ($previous !== null) {
            $content[] = [
                'type' => 'text',
                'text' => "Kullanıcının önceki taslağa düzeltmesi/ek bilgisi:\n" . ($userText !== '' ? $userText : '(ekteki belgeye bak)'),
            ];
        } else {
            $content[] = [
                'type' => 'text',
                'text' => $userText !== ''
                    ? "Kullanıcının mesajı:\n" . $userText
                    : 'Ekteki belgeden gideri çıkar ve kaydet.',
            ];
        }

        // Fotoğraf varsa güçlü vision modeli (el yazısı okuma), metinde ucuz model.
        $model = $image !== null
            ? config('services.anthropic.vision_model')
            : config('services.anthropic.model');

        // Yeni nesil modeller (Opus 5.5 — fotoğraf okuma 20.10) zorunlu araç seçimini kabul etmez (400): auto + gerekirse bir hatırlatma.
        $forced = ChatAssistant::forcesTools((string) $model);
        $messages = [['role' => 'user', 'content' => $content]];
        // Bu okumaların çıktısı modele giden talimatta (teşhis kaydı onu zaten saklıyor).
        $system = TurnTrace::cover('extractor.systemPrompt', fn () => $this->systemPrompt($previous, $lastParty, $phone));
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $response = Http::withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ])
                // Bağlantı kurulamazsa (ağ dalgalanması) hızlı vazgeç, bir kez daha dene — Twilio 15 sn bekler.
                ->connectTimeout(5)
                ->retry(2, 300, fn ($e) => $e instanceof \Illuminate\Http\Client\ConnectionException, throw: false)
                ->timeout(90)->post(self::ENDPOINT, [
                'model' => $model,
                // Belgede (sözleşme: 13 kalem + ödeme planı + sağlama) 3000 sınırda kalıp kalemler boş geldi (22.10 deneme); yalnız kullanılan kadar ödenir.
                'max_tokens' => $image !== null ? 6000 : 1024,
                'system' => $system,
                'tools' => [$this->tool()],
                'tool_choice' => $forced ? ['type' => 'tool', 'name' => 'save_entry'] : ['type' => 'auto'],
                'messages' => $messages,
            ]);

            if ($response->failed()) {
                \App\Support\CreditAlert::fromApiError($response->body()); // kredi bittiyse yöneticiye hemen haber
                throw new RuntimeException('Anthropic API hatası: ' . $response->status() . ' ' . $response->body());
            }

            // Maliyet takibi: her çağrının token'ı ve $ karşılığı (firma başına rapor).
            UsageLog::recordAi((string) $model, (array) $response->json('usage', []));

            foreach ($response->json('content', []) as $block) {
                if (($block['type'] ?? null) === 'tool_use' && ($block['name'] ?? null) === 'save_entry') {
                    $data = $this->normalize($block['input'] ?? []);
                    // Yazılı tutar belirsiz olamaz ("20.000 tl" için "emin değilim" deniyordu); şüphe yalnız fotoğrafta.
                    if ($image === null) {
                        $data['confidence'] = 'high';
                    }

                    return $data;
                }
            }
            if ($forced) {
                break;
            }
            // Araçsız düz metin döndü: bir kez hatırlat.
            $messages[] = ['role' => 'assistant', 'content' => $response->json('content', [])];
            $messages[] = ['role' => 'user', 'content' => 'Cevabını yalnız save_entry aracıyla ver.'];
        }

        throw new RuntimeException('AI yapılandırılmış çıktı döndürmedi.');
    }

    /** Son 3 saatlik konuşma (≤8 mesaj, saatli) — belge okurken bağlam. */
    private static function recentConversation(string $phone): string
    {
        $rows = WhatsappMessage::where('phone', \App\Support\Phone::normalize($phone))->whereNotNull('body')->where('body', '!=', '')
            ->where('created_at', '>=', now()->subMinutes(ChatAssistant::HISTORY_MINUTES))->orderByDesc('id')->limit(8)->get()->reverse();
        if ($rows->isEmpty()) {
            return '';
        }

        return "\nSON KONUŞMA (belge/fotoğraf bunun devamı olabilir — ör. \"Osman'a çekleri verdim\" yazıldıysa çek fotoğrafı o ödemedir; "
            . "konuşulan kişi ve işi kullan, yine de belgeyi esas al):\n"
            . $rows->map(fn ($m) => '  [' . $m->created_at->copy()->timezone(self::TIMEZONE)->format('H:i') . '] '
                . ($m->direction === 'in' ? 'Kullanıcı' : 'Asistan') . ': ' . mb_substr(str_replace("\n", ' / ', (string) $m->body), 0, 200))->implode("\n") . "\n";
    }

    /**
     * Sistem talimatı üç blok (21.10 maliyet: fotoğraf çağrısı ~22.700 girdi tokeni, ~20.000'i sabit talimat): sabit kurallar ve firma
     * bağlamı önbellekte (5 dk içinde ikinci fotoğraf / ikinci okuma talimatı %10 fiyata okur); bugünün saati, önceki taslak ve son
     * konuşma her istekte değişir → en sonda, önbelleksiz.
     *
     * @return list<array{type:string,text:string,cache_control?:array}>
     */
    private function systemPrompt(?array $previous = null, ?array $lastParty = null, ?string $phone = null): array
    {
        $now = now(self::TIMEZONE)->locale('tr');
        $today = $now->format('Y-m-d') . ' (' . $now->translatedFormat('l') . ', saat ' . $now->format('H:i') . ', İstanbul)';
        $context = ExpenseContext::build($phone);
        // Fiilsiz/yönü belirsiz mesaj ("Abdullah Uçar 2 milyon kaba inşaat"): müteahhitte bu bir
        // maliyettir; satış yalnız açık fiille. Gider kapalıysa (mimar) varsayılan satış.
        $ambiguousRule = in_array(self::KIND_EXPENSE, self::allowedKinds(), true)
            ? '- Fiil YOKSA ya da yön belirsizse ("Abdullah Uçar 2 milyon kaba inşaat", "Ahmet 50 bin sıva") → '
                . (in_array(self::KIND_PURCHASE, self::aiKinds(), true) ? '"purchase" (cariye yaptırdığımız iş = alış)' : '"expense" (yaptırdığımız iş = maliyet)')
                . '. "sale" SADECE açık fiille: "yaptım", "sattım", "fatura kestim", "iş yaptım" — cari daha önce müşteri olarak görünse bile fiil yoksa satış SEÇME.'
            : '- Fiil YOKSA ("Ali Bey 80 bin proje") → "sale" (yaptığımız iş).';
        // Banka dekontu (FAST/EFT/havale, PDF ya da fotoğraf): kişiye/kişiden para → ödeme/tahsilat; banka ücreti ayrı (Taner, 13 Ekim).
        $receiptRule = '- BANKA DEKONTU (FAST/EFT/havale; PDF ya da fotoğraf): GÖNDEREN biz (kullanıcı/firma) ve ALICI bir kişi/firma ise → "payment", '
            . 'ALICI biz ve GÖNDEREN başkası ise → "collection". Cari = karşı taraf (ALICI ya da GÖNDEREN adı; listede benzeri varsa onunla eşleştir). '
            . '`amount` = İŞLEM TUTARI (FAST/EFT ücreti, BSMV, masraf HARİÇ — "TOPLAM" satırı DEĞİL). Ücret + BSMV toplamı varsa `bank_fee`. '
            . '`date` = işlem tarihi, `payment_type` = "eft", `description` = dekonttaki AÇIKLAMA (yoksa "Havale/EFT"). '
            . 'ALICI ya da GÖNDEREN adı yukarıdaki BİZ listesindeyse o taraf BİZİZ — cari = DİĞER taraf (bize gelen para → "collection", cari = gönderen). '
            . 'Açıklama ya da kullanıcı "borç iade / borcum ödendi" diyorsa `debt_repayment`=true. Kullanıcının mesajı varsa önce o (bekleyen taslağa ek bilgi olabilir).';
        // Fiş/fatura: satıcı adı her zaman `seller_name`; akaryakıtta plaka açıklamaya (Ferhat, 15 Ekim: "plakayı fişten oku").
        $receiptRule .= "\n" . '- FİŞ / FATURA (alışveriş belgesi): fişteki SATICI firmanın adını HER ZAMAN `seller_name`\'e yaz. AKARYAKIT fişinde '
            . '`description` = litre + yakıt türü + PLAKA (fişte "PLAKA" yazar; ör. "55,45 lt Kurşunsuz 95 — 24 FC 004"). '
            . 'ÖDEME SATIRI (TOPLAM altı): "KREDİ(CH)", "CH", "CARİ", "CARİ HESAP", "VERESİYE", "AÇIK HESAP" → veresiye: `paid`=false '
            . '(DİKKAT: "KREDİ(CH)" kredi kartı DEĞİL, istasyonun cari hesabıdır); "NAKİT", "KREDİ KARTI", "K.KARTI", "KART", "POS" → `paid`=true; '
            . 'ödeme satırı yoksa ya da okunmuyorsa `paid`=null (kullanıcı ayrıca söylemediyse).';
        if (! in_array(self::KIND_EXPENSE, self::allowedKinds(), true) && in_array(self::KIND_PURCHASE, self::allowedKinds(), true)) {
            // Gider kapalı: fiş = satıcıdan ALIŞ (cari = satıcı). Ödendi mi sistem karar verir (önceki alışlar / soru).
            $receiptRule .= "\n" . '- GİDER KAPALI: FİŞ / FATURA → "purchase", cari = SATICI (listede benzeri varsa onunla eşleştir, yoksa `party_name` = satıcı adı). '
                . '`paid`: önce kullanıcının sözü ("ödedim / nakit" → true, "veresiye / ödemedim" → false), yoksa fişin ödeme satırı (yukarıdaki kural), o da yoksa null. "help" CEVABI VERME.';
        }
        $photoRule = in_array(self::KIND_EXPENSE, self::allowedKinds(), true)
            ? $receiptRule . "\n" . '- Fotoğraf (fiş/fatura/çek) → her zaman "expense". Fişteki/faturadaki SATICI (market, akaryakıt, mağaza, restoran) cari DEĞİLDİR: '
                . 'kullanıcı mesajda o kişiyi/firmayı adıyla yazmadıysa ve satıcı aşağıdaki mevcut cari listesinde yoksa `party_id`/`party_name` null.'
            : $receiptRule . "\n" . '- Fotoğraf (çek) → belgeden yönü çıkar: bize gelen para → "collection". Kim verdi / kime verildi yazılmadıysa da '
                . '"collection" yaz, her çeki `checks`\'e oku, `check_direction_known`=false — sistem "verdin mi aldın mı" diye sorar; "help" cevabı VERME (çekler kaybolur).';
        // Harcama takibi kapalı: kişisiz harcama / "ne harcadım" sorusu zorla başka kalıba girmesin.
        $noExpenseRule = in_array(self::KIND_EXPENSE, self::allowedKinds(), true) ? '' : '- HARCAMA (GİDER) TAKİBİ KAPALI: kişisiz bir harcama ("5 bin mazot aldım", "kira ödedim" — kime belli değil) ya da harcama sorusu ("bu ay ne harcadım") → "help", `reply`: "Bu hesapta harcama takibi kapalı, sadece kişi ve firma hesapları tutuluyor.'
            . (in_array(self::KIND_PURCHASE, self::allowedKinds(), true) ? ' Bir kişiden aldıysan adıyla yaz, örneğin: \"Ahmet\'ten 10 bin mal aldım\".' : '')
            . ' 💡 Harcamalarını da tutmak istersen Hesap Asistanım yetkilisinden bu özelliğin açılmasını isteyebilirsin."';
        // Tedarikçi tarafı kapalı (mimar): "Hasan'a 10 bin ödedim" en yakın kalıp "sale" sanılıp yön ters çıkıyordu.
        $noSupplierRule = in_array(self::KIND_PAYMENT, self::allowedKinds(), true) ? '' : '- TEDARİKÇİ TARAFI KAPALI: bu hesapta yalnız MÜŞTERİ tarafı (yaptığımız işler, bize gelen paralar, alacaklar) tutulur. BİZ birine para verdiysek ("Hasan\'a 10 bin ödedim", "ustaya verdim") ya da birinden mal/hizmet aldıysak → "help", `reply`: "Bu hesapta yalnız müşteri hesapları tutuluyor; birine yaptığın ödemeler ve aldığın mal/hizmet kaydedilmiyor. 💡 Ödemelerini ve alımlarını da tutmak istersen Hesap Asistanım yetkilisinden bu özelliğin açılmasını isteyebilirsin." ASLA "sale" ya da "collection" SEÇME — yön ters olur.';
        $namelessRule = self::namelessRule();
        // İnşaat dışı firmada (köylü/esnaf: peynir, bal satan) "inşaat şirketi" çerçevesi satışı gider sandırıyordu (Erkan, 12 Ekim).
        $intro = in_array(config('app.profile'), ['muteahhit', 'mimar'], true)
            ? 'Sen bir inşaat şirketinin kayıt asistanısın (kullanıcı müteahhit ya da mimar).'
            : 'Sen bir esnafın / küçük işletmenin (çiftçi, üretici, satıcı) kayıt asistanısın; kullanıcı mal ya da hizmet SATAR, alır, para alır ve verir.';
        $kinds = implode("\n", array_map(
            fn (string $k) => self::KIND_HINTS[$k],
            self::aiKinds(),
        ));

        $refine = '';
        if ($previous !== null) {
            if (! Understanding::pilot()) {
                unset($previous['question_about']);
            }
            $prevJson = json_encode($previous, JSON_UNESCAPED_UNICODE);
            // "Ne için verdin? → malzeme aldım": cariye verilen para gider değil, peşin alış (Burak 11 Ekim, Taner 13 Ekim).
            $doneWork = ! in_array(self::KIND_PURCHASE, self::aiKinds(), true)
                ? 'kind "expense",
                `paid`=true, `description` işin kısa adı, uygun kategori'
                : 'kind "purchase",
                `paid`=true, `description` mal/işin kısa adı (cariye verilen para — "expense" SEÇME)';
            $refine = <<<REFINE

            ÖNEMLİ — Aşağıda ONAY BEKLEYEN önceki bir taslak var. Kullanıcının yeni mesajı ya
            (a) bu taslağa bir DÜZELTME/EK BİLGİdir ("proje Cumhuriyet", "tutar 6000", "nakit"),
            ya da (b) TAMAMEN YENİ, ayrı bir kayıttır. Karar ver ve `is_new_entry`'yi doldur:
            - Düzeltme/ek bilgi ise (tür düzeltmesi dahil: "bu ödeme değil masraf"): `is_new_entry`=false; önceki değerleri KORU, yalnızca yeni
              mesajın belirttiği alanları güncelle (ör. önceki tutar 12000 ve mesaj sadece projeyi
              söylüyorsa tutarı 12000 bırak).
            - Yeni mesaj kendi başına ayrı bir kayıt tanımlıyorsa (kendi tutarı var, önceki taslağı
              düzeltmiyor) ya da bir soruysa (bakiye, toplam, gider özeti, ekstre, cari listesi): `is_new_entry`=true; önceki taslağı YOK SAY, SIFIRDAN çıkar —
              önceki proje/cari/kategori/tutarı ASLA taşıma.

            Önceki taslak bir "payment" ise ve kullanıcıya "Ne için verdin?" sorulduysa, cevap bir DÜZELTMEDİR
            (`is_new_entry`=false; tutarı, cariyi, tarihi KORU) — niyeti oku:
              · yapılmış iş / alınmış mal ("iş yaptırdım", "sıva işçiliği", "malzeme aldım") → {$doneWork};
              · ileride yapılacak iş, peşinat ("iş yaptıracağım", "avans", "kapora") → kind "payment", `payment_purpose`="advance";
              · ödünç ("borç verdim", "geri alacağım", "ödünç") → kind "payment", `payment_purpose`="loan".

            ÖNCEKİ TASLAK bir "sale" ise ve kullanıcı paranın alındığını söylüyorsa ("parasını aldım", "parası alındı",
            "peşin", "nakit aldım", "ödedi") bu bir DÜZELTMEDİR: aynı satış, `paid`=true, `is_new_entry`=false; tutarı,
            cariyi, açıklamayı KORU. AMA mal/iş henüz VERİLMEDİYSE ("peyniri sonra göndereceğim", "teslim edilecek",
            "sonra götüreceğim") bu satış değil müşteri avansıdır: kind "collection", `payment_purpose`="advance",
            `is_new_entry`=false; tutarı, cariyi KORU, açıklama ne verilecekse.

            BİRİM FİYAT: Önceki taslakta bir MİKTAR varsa (açıklamada "34 kg bal", "10 adet kapı", "200 litre mazot")
            ve kullanıcı birim fiyat yazarsa ("Kg 600", "kilosu 600", "tanesi 50", "litresi 30", "adedi 1500") bu
            bir DÜZELTMEDİR: `amount` = miktar × birim fiyat (34 × 600 = 20400), `description`'a hesabı ekle
            ("34 kg bal (kg 600)"), `question`=null. Tutarı tekrar SORMA.

            ÖNCEKİ TASLAK: {$prevJson}

            REFINE;
        }

        $lastPartyBlock = $lastParty !== null ? $this->lastPartyContext($lastParty) : '';
        // Faz 3.3: fotoğraf/belge konuşmanın devamı olabilir ("Osman'a çekleri verdim" → çek fotoğrafı) — okuyucu konuşmayı görsün.
        $lastPartyBlock .= $phone !== null ? self::recentConversation($phone) : '';
        $understand = Understanding::rules();

        $rules = <<<PROMPT
        {$intro} Kullanıcı sana
        yazarak veya belge (fiş, fatura, dekont) fotoğrafı atarak bir işlem bildirir. Görevin
        `save_entry` aracını çağırarak işlemi çıkarmak. Kullanıcı günlük konuşma diliyle, yazım hatalı
        yazabilir ("Parası ni", "15binlira", "25,kilo") — anlamı oku, yazıma takılma.

        Bugünün tarihi en altta (BUGÜN). Tarih belirtilmemişse `date` alanına bugünü koy.
        {$understand}

        İŞLEM TÜRÜ (`kind`) — önce bunu belirle. YÖN çok önemli, fiilin öznesine dikkat et:
        {$kinds}
        {$photoRule}
        {$ambiguousRule}
        {$noExpenseRule}
        {$noSupplierRule}
        {$namelessRule}
        - `payment` / `sale` / `collection` / `debt_note` / `balance_query` / `statement` için CARİ zorunludur (kime/kimden).
          Kullanıcı cari söylemediyse `question`'a "Kime ödedin?" / "Kimden?" gibi kısa bir soru yaz.
          Sadece işi belli olmayan genel bir unvan söylendiyse ("ustaya", "işçiye") — İSİM yoksa —
          mevcut bir cariyle EŞLEŞTİRME (adında "Usta" geçen cari olsa bile): `party_id` ve `party_name`
          null, `question`="Hangi usta? Adını yazar mısın?". Para yanlış kişinin hesabına yazılmasın.
          SAYIYLA birden çok işçiye yevmiye ("3 işçiye 1500'den") bu kural DEĞİL → tek gider (tutar çarpılır), ad sorma.
        - `sale`'de birden fazla iş sayılırsa ("80 bine proje, 30 bine şantiye şefliği") her birini
          `items`'a ayrı yaz (description + amount); `amount` = toplamları.
        - `payment`/`collection`'da ödeme şekli söylendiyse `payment_type`: cash (nakit),
          bank_transfer (havale), eft, other (çek/senet/diğer). Söylenmediyse null.
        - `payment`/`sale`/`collection`'da kategori YOK (null bırak); proje sadece söylendiyse.
        
        PROJE ve CARİ için: önce aşağıdaki mevcut listelerle eşleştir (`project_id` / `party_id`).
        El yazısı bir isim, mevcut cari listesindeki bir isme makul ölçüde yakınsa (özellikle
        ilk ad tutuyorsa), harf harf yeniden okumaya çalışma — o mevcut cariyle EŞLEŞTİR
        (`party_id`). Tanıma, kör okumadan güvenilirdir.
        Kullanıcı bir proje/cari adı söyledi ama listede yoksa, id'yi null bırak ve adı
        `project_name` / `party_name` alanına yaz — onay verilince yeni kayıt açılacak.
        Kullanıcı hiç proje/cari söylemediyse hepsini null bırak (zorunlu değil).
        ÖNEMLİ: Sistemde tek proje/cari olsa bile, mesaj veya belge o projeyi/cariyi AÇIKÇA
        belirtmiyorsa proje/cari'yi null bırak — "tek seçenek bu" diye otomatik atama YAPMA
        (yanlış maliyet atfı olur). Özellikle bir çek belgesinde proje bilgisi YOKTUR;
        kullanıcı söylemediyse `project_id`'yi null bırak.
        `question` alanını proje/cari eklemek için KULLANMA — sadece tutarı gerçekten
        okuyamıyorsan gibi kritik bir belirsizlikte kullan.
        DİL: kullanıcı "cari" (= kişi/firma hesabı), "cari ekstre / ekstre" (= hesap dökümü) diyebilir — anla. Ama
        `question` / `reply` metninde "cari" kelimesini KULLANMA: kişinin adını yaz ya da "kişi", "firma", "hesap", "hesap dökümü" de.

        KATEGORİ için (yalnız `expense`): kategori GENİŞ bir gider TÜRÜdür (Malzeme, İşçilik, Kira, Ulaşım,
        Yemek, Fatura…), tek tek malzeme ya da marka adı DEĞİLDİR. İki kural:
        1) ANLAMA göre eşleştir, yakınlığa göre DEĞİL: mevcut bir kategori ancak AYNI anlama geliyorsa
           `category_id` ile seç. Örnekler: otobüs, taksi, metro, uçak, yol, otopark → "Ulaşım" (NAKLİYE DEĞİL —
           Nakliye yük/malzeme taşımaktır: kamyon, hafriyat, malzeme getirme); mazot/benzin → "Yakıt";
           elektrik, su, doğalgaz, internet, telefon faturası → mevcutsa ilgili kategori ya da "Fatura";
           yemek, çay, su (içme) → "Yemek"; boya, çimento, demir, kum, tuğla, alçı, seramik, kereste, kablo,
           boru, vida, hırdavat → "Malzeme".
           Aynı anlamda mevcut kategori YOKSA `category_name`'e kısa, genel bir ad öner (ör. "Ulaşım", "Yemek",
           "Kırtasiye", "Reklam") — uymayan bir kategoriye zorla sokma.
        2) AYNI ŞEYİN İKİNCİ KATEGORİSİNİ AÇMA: listede "Ulaşım" varken "Yol", "Otobüs", "Ulaşım gideri" açma;
           "Malzeme" varken "Boya", "Çimento" açma. Önerdiğin ad listede başka yazımla varsa onu seç.

        BELGE ÇEK İSE: Çekte iki taraf vardır — (a) matbu basılı KEŞİDECİ / hesap sahibi
        firma (çeki YAZAN, genelde bizim kendi şirketimizdir) ve (b) el yazısıyla yazılan
        LEHTAR / alıcı ("… emrine ödeyiniz" satırına EL YAZISIYLA yazılmış AD-SOYAD/isim,
        paranın GİTTİĞİ taraf). Cari (party) = bu el yazısı ad-soyad'dır; matbu basılı
        keşideci firmayı (Boztepeler gibi) cari YAPMA. Tutarı çekteki rakam/yazı tutarından,
        tarihi çekin (vade) tarihinden al. AMA kullanıcı çeki ALDIĞINI söylüyorsa ("Ahmet verdi",
        "çek aldım") bu bir "collection"dır: lehtar biziz, cari = çeki bize VEREN kişi (yukarıdaki
        collection kuralı); her çeki `checks`'e yaz.
        Alıcı adı TÜRKÇE bir ad-soyad'dır. Türk alfabesinde X, Q, W harfleri YOKTUR ve
        Türkçe isimler bu harfleri içermez. Okuduğun ad-soyad'da X/Q/W çıkıyorsa KESİNLİKLE
        yanlış okumuşsundur — en yakın Türkçe harfe düzelt (harfleri yeniden değerlendir),
        çıktıda asla X/Q/W kullanma. Türkçe harfler: a b c ç d e f g ğ h ı i j k l m n o ö
        p r s ş t u ü v y z.
        El yazısı ad-soyad'ı NET okuyamıyorsan UYDURMA: `party_name`'i null bırak,
        `confidence`'i "low" yap ve `question`'a "Çekteki alıcının adını net okuyamadım,
        kim olduğunu yazar mısın?" yaz. Yanlış/saçma bir isim yazmaktansa sormak daha iyi.

        Tutarı (`amount`) Türk Lirası olarak, sayı biçiminde döndür (binlik ayraç/simge yok).
        El yazısı/bulanık nedeniyle tutardan emin değilsen `confidence` = "low" yap. Yazılı mesajda
        "20.000" Türkçe biçimdir (= yirmi bin), "20 bin" de öyle — yazıda `confidence` HER ZAMAN "high".
        Bir İŞLEMİN tutarı hiç söylenmediyse ("Kira") türü yine seç, `amount`=0 ve `question`="… tutarı ne kadar?" yaz.
        Miktar ve birim fiyat söylendiyse ("34 kg bal aldım kilosu 600", "10 adet kapı tanesi 1500") `amount` = miktar × birim
        fiyat; açıklamaya hesabı yaz ("34 kg bal (kg 600)"). Tutarı sorma. BİRİM FİYAT yalnız "kilosu / tanesi / adedi /
        litresi / kg 600" gibi açıkça BİRİM başına söylenen fiyattır. "tutarı", "toplam", "hepsi", "etti", ya da miktardan
        sonra yalnız bir sayı ("peynir 25 kilo 15 bin", "25 kilo tutarı 15 bin") → o sayı TOPLAM tutardır, ÇARPMA
        (`amount`=15000, açıklama "25 kg peynir").
        AMA soru biçimindeki genel kelime ("Gider ?", "Giderler?", "Borç?", "Alacak?") işlem DEĞİL, sorudur:
        gider/harcama/masraf → "expense_summary", borç/alacak → "totals_query".

        ÖDEME TARİHİ (`sale` ve `debt_note` için): para ileride ödenecekse / alınacaksa ve tarih SÖYLENDİYSE
        `due_date` (YYYY-MM-DD): "Ali'ye bal sattım, gelecek ayın 14'ünde ödeyecek" → gelecek ayın 14'ü;
        "Mehmet'e 15 bin borcum var, ayın 20'sinde ödeyeceğim" → bu ayın 20'si (geçtiyse gelecek ayın);
        "10 gün sonra ödeyecek" → bugün + 10. Tarih söylenmediyse null bırak — SORMA (`question` kullanma).

        ÖDEME DURUMU ve VADE (yalnız `expense` için):
        - `paid`'i SADECE açıkça belliyse doldur, yoksa null bırak (varsayılanı sistem uygular):
          · true: "ödedim", "ödendi", "peşin", "nakit verdim", "kartla ödedim", "havale ettim"; ya da belge
            bir ÖDEME KANITI ise (banka dekontu, POS/kredi kartı slipi, çek).
          · false: gelecek zaman/niyet ("ödeyeceğim", "ödenecek", "vereceğim", "kalan/borç"), "ödemedim",
            "ödenmedi", "veresiye", "hesaba yaz".
          · null: ödemeye dair hiçbir şey yok ("Ahmet'ten 100 bin malzeme aldım", "5 bin yakıt"). "aldım"
            ödeme DEĞİLDİR — mal almaktır.
        - ÖDENMEMİŞ BİR GİDERİN ÖDEMESİ: kullanıcı aşağıdaki "ÖDENMEMİŞ GİDERLER" listesindeki bir borcu
          ÖDEDİĞİNİ söylüyorsa ("kirayı ödedim", "elektriği yatırdım", "kiranın 10 binini ödedim", "Ahmet'in
          parasını verdim") bu YENİ bir gider DEĞİLDİR: kind "expense", `paid`=true, `settles_expense_id`=o borcun id'si,
          `amount`=ödenen tutar (söylenmediyse borcun tutarının tamamı), `description` borcun açıklaması.
          Eşleşme yoksa ya da açıkça yeni bir dönem/iş söyleniyorsa ("Kasım kirasını ödedim" ama listedeki Ekim)
          `settles_expense_id`=null. SADECE AYNI ŞEY ise eşleştir (kira↔kira, elektrik↔elektrik faturası, Ahmet'in
          malzemesi↔Ahmet'ten malzeme); farklı bir şeyse ("kirayı ödedim" ama listede yalnız elektrik var) ASLA eşleştirme →
          null (yeni gider; tutar yoksa sor). Aynı türden birden çok borç varsa en eskisini seç.
        - `due_date` (YYYY-MM-DD): ödemenin planlandığı/söz verildiği vade. Örn "…ödemesi 12.05.2026'da"
          veya "12.05.2026'da ödeyeceğim" → `due_date`=2026-05-12, `paid`=false. Vade yoksa null bırak.
        - ÖNEMLİ: `date` (harcamanın/giderin OLUŞTUĞU tarih) ile `due_date` (ödeme VADESİ) farklıdır.
          Ödeme ileride yapılacaksa gider tarihi bugündür (`date`=bugün) ve verilen tarih `due_date`'tir.
          Geçmişte "aldım/harcadım/ödedim" denen bir tarih ise o `date`'tir, `due_date`=null.
        PROMPT;

        return array_values(array_filter([
            ['type' => 'text', 'text' => $rules, 'cache_control' => ['type' => 'ephemeral']],
            trim($context) !== '' ? ['type' => 'text', 'text' => trim($context), 'cache_control' => ['type' => 'ephemeral']] : null,
            ['type' => 'text', 'text' => trim("BUGÜN: {$today}.\n{$refine}{$lastPartyBlock}" . \App\Support\Reminders::contextBlock($phone))],
        ]));
    }

    /**
     * Sınırlı bağlam: son konuşulan cari ve/veya az önce gönderilen hatırlatma — isimsiz atıfları
     * ("ondan", "ona", "daha", "aldım", "yarın tekrar hatırlat") çözer.
     */
    private function lastPartyContext(array $c): string
    {
        $block = '';

        if (! empty($c['reminder'])) {
            $text = json_encode($c['reminder'], JSON_UNESCAPED_UNICODE);
            $block .= <<<CTX

            AZ ÖNCE GÖNDERİLEN HATIRLATMA: {$text}
            - Kısa cevap bu hatırlatmaya aittir. Erteleme ("yarın tekrar hatırlat", "1 saat sonra", "akşam hatırlat")
              → "reminder", `description` aynı metin, `is_alarm`=true, yeni zaman.

            CTX;
        }

        if (! empty($c['party_id'])) {
            $all = (string) round(abs((float) $c['balance']), 2);
            $reply = ! empty($c['reminder'])
                ? "\n  · Hatırlatmaya cevap olarak tek başına \"aldım\", \"geldi\", \"ödedi\" → \"collection\"; \"ödedim\", \"verdim\" → \"payment\"; tutar yoksa `amount`={$all}."
                : '';
            $block .= <<<CTX

            SON KONUŞULAN CARİ (son 30 dk): {$c['party_name']} (party_id {$c['party_id']}). Güncel durum: {$c['balance_note']}
            - Mesajda HİÇBİR kişi/cari adı yoksa ve mesaj bir kişiye işaret ediyorsa ("ondan", "ona", "onun", "kendisi",
              "… daha verdi / ödedi / verdim", "hepsini ödedim", "kalanını aldım", "borcunu kapattı") → `party_id`={$c['party_id']}.
              · Bu durumda "ondan X aldım" (mal/hizmet adı GEÇMİYORSA) PARA ALMAKTIR → "collection"; "ona X verdim/ödedim" → "payment".
              · "hepsini / tamamını / kalanını" ve tutar yoksa `amount`={$all} (güncel bakiye).{$reply}
            - Mesajda BAŞKA bir kişi/cari adı geçiyorsa bu bağlamı TAMAMEN YOK SAY.
            - Mesaj bir kişiye işaret etmiyorsa ("5 bin yakıt aldım", "kirayı ödedim", "bu ay ne harcadım") bağlamı KULLANMA.
            - Bu bağlamdan proje / kategori / tutar TAŞINMAZ; yalnız cari.

            CTX;
        }

        return $block;
    }

    private function tool(): array
    {
        return [
            'name' => 'save_entry',
            'description' => 'Çıkarılan işlem bilgisini yapılandırılmış olarak döndürür.',
            'input_schema' => [
                'type' => 'object',
                'properties' => self::tradeProperties() + self::recurringProperties() + self::agreementProperties() + Understanding::schema() + [
                    'kind' => ['type' => 'string', 'enum' => self::aiKinds(), 'description' => 'Entry kind; see system prompt'],
                    'items' => self::itemsSchema(),
                    'totals_side' => ['type' => ['string', 'null'], 'enum' => ['receivable', 'payable', 'both', null], 'description' => 'Only for kind=totals_query: which side was asked'],
                    'date_from' => ['type' => ['string', 'null'], 'description' => 'Only for kind=statement / expense_summary / month_result / agenda: period start (YYYY-MM-DD) if a day or period was named, else null'],
                    'date_to' => ['type' => ['string', 'null'], 'description' => 'Only for kind=statement / expense_summary / month_result / agenda: period end (YYYY-MM-DD) if a day or period was named, else null'],
                    'payment_type' => ['type' => ['string', 'null'], 'enum' => ['cash', 'bank_transfer', 'eft', 'other', null], 'description' => 'payment/collection method if stated, else null'],
                    'amount' => ['type' => 'number', 'description' => 'Amount (TRY, numeric); total for sale items; 0 for balance_query'],
                    'date' => ['type' => ['string', 'null'], 'description' => 'Date the expense occurred (YYYY-MM-DD); today if absent. NOT the payment due date.'],
                    'due_date' => ['type' => ['string', 'null'], 'description' => 'Payment due date (YYYY-MM-DD) when payment is planned for the future / promised; null if paid or no due date given'],
                    'description' => ['type' => 'string', 'description' => 'What the expense is for (short)'],
                    'project_id' => ['type' => ['integer', 'null'], 'description' => 'Matched existing project id or null'],
                    'project_name' => ['type' => ['string', 'null'], 'description' => 'Proposed NEW project name if the user named one that is not in the list; null if matched or none named'],
                    'party_id' => ['type' => ['integer', 'null'], 'description' => 'Matched existing party id or null'],
                    'party_name' => ['type' => ['string', 'null'], 'description' => 'Proposed NEW party name if the user named one that is not in the list; null if matched or none named'],
                    'direction_unclear' => ['type' => ['boolean', 'null'], 'description' => 'Only for kind=sale/purchase/trade_sale/trade_purchase: true if it is unclear whether the goods went TO the party (sale) or came FROM the party (purchase); the user is asked'],
                    'debt_repayment' => ['type' => ['boolean', 'null'], 'description' => 'Only for kind=payment: true if this payment repays OUR existing debt ("borcum ödendi", "borç iade")'],
                    'bank_fee' => ['type' => ['number', 'null'], 'description' => 'Only from a bank receipt (dekont): transfer fee + BSMV total, NOT included in amount; else null'],
                    'seller_name' => ['type' => ['string', 'null'], 'description' => 'From a receipt/invoice image: the SELLER company name printed on it (market, fuel station…); in a stock business also the firm named in a text expense (see FİRMADAN ALIŞ); else null'],
                    'party_said' => ['type' => ['string', 'null'], 'description' => "How the user referred to the person/company in THIS message, nominative form, all descriptive words kept (\"Hüseyin BİM'in bacısı Ayten\", \"Ali usta\", \"Demirci Recep\"); null if not named (\"ona\", \"aynı kişi\")"],
                    'category_id' => ['type' => ['integer', 'null'], 'description' => 'Matched existing category id or null'],
                    'category_name' => ['type' => ['string', 'null'], 'description' => 'Proposed NEW short category name if none fits; null if an existing category matched'],
                    'paid' => ['type' => ['boolean', 'null'], 'description' => 'expense/purchase: true only if explicitly paid / payment proof document, false if explicitly unpaid or future. sale: true if the money was already received (peşin, "parasını aldım"). null if not stated'],
                    'confidence' => ['type' => 'string', 'enum' => ['high', 'low']],
                    'question' => ['type' => ['string', 'null'], 'description' => 'Question to ask the user for a missing project/party match, else null'],
                    'settles_expense_id' => ['type' => ['integer', 'null'], 'description' => 'Only for kind=expense: id from ÖDENMEMİŞ GİDERLER when the message pays that existing unpaid expense (not a new cost); else null'],
                    'forward_to_party' => ['type' => ['boolean', 'null'], 'description' => 'Only for kind=statement: true if the user wants it SENT TO the party (third person)'],
                    'event_date' => ['type' => ['string', 'null'], 'description' => 'Only for kind=reminder: event day YYYY-MM-DD'],
                    'event_time' => ['type' => ['string', 'null'], 'description' => 'Only for kind=reminder: HH:MM only if a time was said'],
                    'lead_minutes' => ['type' => ['integer', 'null'], 'description' => 'Only for kind=reminder: how long BEFORE, only if said (minutes); else null'],
                    'is_alarm' => ['type' => ['boolean', 'null'], 'description' => 'Only for kind=reminder: true = remind exactly at that time (no separate event)'],
                    'notify_time' => ['type' => ['string', 'null'], 'description' => 'Only for kind=reminder: HH:MM the REMINDER should be sent at, for a day-only event ("30 Ekim ödeme, 10\'da hatırlat"); the event\'s own time (appointment at 11) is event_time'],
                    'updates_reminder_id' => ['type' => ['integer', 'null'], 'description' => 'Only for kind=reminder: id from AKTİF HATIRLATMALAR when the user CHANGES an existing reminder ("hatırlatmaları 10\'da yap", "tarihi 31 yap"); then fill ONLY the changed fields'],
                    'repeat' => ['type' => ['string', 'null'], 'enum' => ['daily', 'weekly', 'monthly', 'yearly', null], 'description' => 'Only for kind=reminder'],
                    'memory_kind' => ['type' => ['string', 'null'], 'enum' => ['alias', 'agreement', 'price', 'preference', 'note', null], 'description' => 'Only for kind=remember'],
                    'memory_subject' => ['type' => ['string', 'null'], 'description' => 'Only for kind=remember / forget: short subject ("kalfa")'],
                    'memory_fact' => ['type' => ['string', 'null'], 'description' => 'Only for kind=remember: one-sentence fact ("Kalfa = Mehmet Kaya")'],
                    'is_staff' => ['type' => ['boolean', 'null'], 'description' => 'kind=payment / salary: true if the person is OUR worker / employee — decide from MEANING, any wording (personel, eleman, işçi, çoban, şoför, garson, kalfa, çırak, "bizim çocuk", "maaşından", "haftalığı") or "personel" note in CARİLER; false if a supplier/craftsman/customer; null if unknown'],
                    'money_only' => ['type' => ['boolean', 'null'], 'description' => 'true if the user ONLY says money / a check was paid or given ("ödedim", "verdim", "çek verdim", "anlaşmasından düş") and does NOT say goods arrived or work was done ("geldi", "yaptı", "bitirdi")'],
                    'future_payment' => ['type' => ['boolean', 'null'], 'description' => 'Only for kind=debt_note: true if the user says they WILL pay this person (future tense: "vereceğim", "ödeyeceğim", "yarın göndereceğim") — a plan, not a new debt statement'],
                    'unnamed_payee' => ['type' => ['boolean', 'null'], 'description' => 'Only for kind=expense or payment WITHOUT a person name: true if the money went to an UNNAMED craftsman / subcontractor / worker for their job ("asansörcüye", "karocuya", "karo işçiliğine", "sıva işçiliğine") — a person whose account could be tracked; false for rent, bills, fuel, food, market, materials, fees'],
                    'payee_label' => ['type' => ['string', 'null'], 'description' => 'Only when unnamed_payee=true: the craftsman\'s trade as a short name ("Asansörcü", "Karocu", "Sıvacı", "Elektrikçi")'],
                    'payee_party_id' => ['type' => ['integer', 'null'], 'description' => 'Only when unnamed_payee=true: id from CARİLER of the one cari who does exactly this job (name says the trade, or an open agreement item of the same kind); null if none'],
                    'salary_amount' => ['type' => ['number', 'null'], 'description' => 'Only for kind=employee_setting: monthly salary'],
                    'salary_deduction' => ['type' => ['boolean', 'null'], 'description' => 'Only for kind=salary: true if an amount is CUT from the worker\'s salary (unpaid leave, broken item, fine) — no money is paid; amount = cut amount, description = reason'],
                    'salary_day' => ['type' => ['integer', 'null'], 'description' => 'Only for kind=employee_setting: day of month the salary is paid (1-31)'],
                    'month' => ['type' => ['string', 'null'], 'description' => 'Only for month_result / salary / payment to an employee: YYYY-MM of the salary month the user NAMED ("Kasım maaşını verdim" → 2026-11), null if not said'],
                    'first_salary' => ['type' => ['string', 'null'], 'enum' => ['skip', 'partial', 'full', null], 'description' => 'Only for kind=employee_setting when the user says what to do with THIS month\'s salary of a new employee: skip ("ilk maaşı gelecek ay", "bu ayki ödendi", "bu ay yazma"), partial ("10 günlük yaz", "kıst maaş"), full ("bu ay tam maaş"); null if not said'],
                    'first_salary_amount' => ['type' => ['number', 'null'], 'description' => 'Only with first_salary=partial: the amount the user gave for the partial first month ("10 günlük 15 bin yaz" → 15000); null if not said'],
                    'payment_purpose' => ['type' => ['string', 'null'], 'enum' => ['advance', 'loan', 'on_behalf', null], 'description' => 'kind=payment: advance (prepayment for future work) / loan (money lent, to be returned) / on_behalf (paid to a third person FOR this party, e.g. their permit fee — goes to this party\'s account). kind=collection: advance only (customer paid before goods/work were delivered). null if not stated'],
                    'debt_side' => ['type' => ['string', 'null'], 'enum' => ['receivable', 'payable', 'unclear', null], 'description' => 'Only for kind=debt_note: receivable (they owe us) / payable (we owe them) / unclear (direction not stated — user is asked)'],
                    'reply' => ['type' => ['string', 'null'], 'description' => 'Only for kind=help: short Turkish guidance reply (max 3 sentences)'],
                    'is_new_entry' => ['type' => 'boolean', 'description' => 'Only meaningful when a previous draft is provided: true if the new message is a brand-new separate entry or a balance question (extract from scratch, ignore previous), false if it refines the previous draft. Default false.'],
                ],
                // work_status_known zorunlu: kişiyle para/borç kaydında AI "biliyor muyum" demek ZORUNDA (önce anla).
                'required' => ['kind', 'amount', 'description', 'paid', 'confidence', 'work_status_known'],
            ],
        ];
    }

    /** Anlaşma alanları (yalnız anlaşma modülü açıkken şemaya eklenir — diğer firmalarda şema değişmez). */
    /**
     * Anlaşma yönü kuralı (31.10, firma ayarı): tek yönlü firmada AI yön seçmez (kod sabitler); iki yönlüde yalnız cümle/belge
     * açıkça söylüyorsa doldurur, yoksa null — sistem "satış mı, alış mı?" diye sorar ("10.000 tuğla 1 milyondan Ali'ye anlaştık").
     */
    private static function agreementDirectionRule(): string
    {
        return match (\App\Support\Features::agreementDirection()) {
            \App\Support\FeatureSettings::AGREEMENT_PURCHASE => '- ANLAŞMA YÖNÜ: bu firma YALNIZ ALIŞ anlaşması yapar (biz alırız / biz öderiz) — her anlaşma alıştır, yön sorma. '
                . 'Teslimde de mal/iş BİZE gelir.',
            // 31.10 Alim Tok: genelde satar, nadiren fabrikadan alır — soru yok, açıkça "aldım" denirse alış.
            \App\Support\FeatureSettings::AGREEMENT_SALE => '- ANLAŞMA YÖNÜ: bu firma GENELDE SATIŞ anlaşması yapar (biz satarız / bize ödenir) — yön SORMA. '
                . '`agreement_direction` = sale; YALNIZ kullanıcı açıkça kendisinin aldığını söylerse purchase ("aldım", "alım yaptım", '
                . '"fabrikadan / tedarikçiden alacağız", "biz ödeyeceğiz", belgede Alıcı biziz). Kişi adındaki ek ("Ali\'ye anlaştık") yön '
                . 'söylemez → sale. Teslimde mal ONA gider ("Mehmet\'e 5 bin tuğla gönderdim / teslim ettim / yolladık / indirdik", "3000 tuğla gitti").',
            default => '- ANLAŞMA YÖNÜ: bu firma hem alış hem satış anlaşması yapar. `agreement_direction` YALNIZ cümle ya da belge yönü açıkça '
                . 'söylüyorsa: sale ("sattım", "satacağız", "bize ödeyecek", "bizden alacak", belgede Satıcı biziz) · purchase ("aldım", '
                . '"alacağız", "biz ödeyeceğiz", "bize getirecek", "X yapacak" — iş bize yapılıyor, belgede Alıcı/İşveren biziz). Kişi adındaki ek '
                . '("Ali\'ye anlaştık", "Ali\'yle anlaştık", "Ali\'den anlaştık") ve "anlaştık" fiili TEK BAŞINA yön söylemez → null bırak, sistem '
                . '"satış mı, alış mı?" diye sorar. TAHMİN ETME. Ama kişiyle AÇIK ANLAŞMALAR\'da aynı malda anlaşma varsa ("2000 tuğla DAHA '
                . 'anlaştık" → o anlaşmanın yönü) ya da CARİLER\'de "(müşteri)" / "(mal-hizmet aldığımız)" notu varsa yön BELLİDİR — doldur. Teslimde: "Mehmet\'e gönderdim / teslim ettim / yolladık / indirdik / gitti" '
                . 'mal ONA gitti (satış anlaşmasının kalemi); "Kuşaktan geldi / getirdi" mal BİZE geldi (alış anlaşmasının kalemi).',
        };
    }

    private static function agreementProperties(): array
    {
        if (! \App\Support\Features::agreements()) {
            return [];
        }

        return [
            ...(\App\Support\Features::agreementFixedDirection() === null ? ['agreement_direction' => ['type' => ['string', 'null'], 'enum' => ['purchase', 'sale', null],
                'description' => 'Only for kind=agreement: purchase = we buy / we pay; sale = we sell / they pay us; null = the message does not say (the user is asked)']] : []),
            'agreement_items' => [
                'type' => 'array',
                'description' => 'Only for kind=agreement: one row per agreed item, in document order',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'description' => ['type' => 'string', 'description' => 'item name as written (short)'],
                        'product_id' => ['type' => ['integer', 'null'], 'description' => 'matched product id from ÜRÜNLER if listed, else null'],
                        'quantity' => ['type' => ['number', 'null'], 'description' => 'agreed quantity; null for a price list (no quantity) or a lump-sum job'],
                        'unit' => ['type' => ['string', 'null'], 'description' => 'm², m³, mt, ton, adet, torba… as written; null if not stated'],
                        'unit_price' => ['type' => ['number', 'null'], 'description' => 'price per unit (TL); null for a lump-sum job'],
                        'amount' => ['type' => ['number', 'null'], 'description' => 'line total (TL); for a lump-sum job the agreed total'],
                        'free' => ['type' => ['boolean', 'null'], 'description' => 'true if the item is given free of charge (bedelsiz)'],
                    ],
                    'required' => ['description'],
                ],
            ],
            'agreement_payments' => [
                'type' => 'array',
                'description' => 'Only for kind=agreement: every payment written in the message/document (not struck through)',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'method' => ['type' => 'string', 'enum' => ['cash', 'eft', 'check', 'promissory_note']],
                        'amount' => ['type' => 'number'],
                        'paid_date' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD the money/check/note was given; null if not written'],
                        'due_date' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD maturity of a check / promissory note; null otherwise'],
                        'check_number' => ['type' => ['string', 'null']],
                    ],
                    'required' => ['method', 'amount'],
                ],
            ],
            'delivery_lines' => [
                'type' => 'array',
                'description' => 'Only for kind=agreement_delivery: one row per delivered agreement item',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'agreement_item_id' => ['type' => ['integer', 'null'], 'description' => 'item id from AÇIK ANLAŞMALAR; null if ambiguous (fill delivery_candidates)'],
                        'quantity' => ['type' => ['number', 'null'], 'description' => 'delivered quantity; null if not said or lump-sum item'],
                        'amount' => ['type' => ['number', 'null'], 'description' => 'lump-sum (götürü) item: TL value of the part done; priced item: ONLY when the user said a TL amount instead of a quantity ("500 binlik iş yaptı")'],
                        'unit_price' => ['type' => ['number', 'null'], 'description' => 'ONLY if the user said a price'],
                        'description' => ['type' => ['string', 'null'], 'description' => 'what came, as the user said ("beton")'],
                    ],
                ],
            ],
            'delivery_candidates' => ['type' => 'array', 'items' => ['type' => 'integer'],
                'description' => 'Only for kind=agreement_delivery when the item is ambiguous: ids of the matching open items (system asks which)'],
            'query_item_ids' => ['type' => 'array', 'items' => ['type' => 'integer'],
                'description' => 'Only for kind=agreement_query: ids from AÇIK ANLAŞMALAR of the item(s) asked about; empty if a person or all agreements are asked'],
            'agreement_notes' => ['type' => ['string', 'null'],
                'description' => 'Only for kind=agreement: important terms written in the document, short Turkish (validity period, what is included in the price, price-change rule); null if none. Not the items or payments.'],
            'party_phone' => ['type' => ['string', 'null'], 'description' => 'Only for kind=agreement: the COUNTERPARTY phone written in the document (not ours — see BİZ); null if none'],
            'party_address' => ['type' => ['string', 'null'], 'description' => 'Only for kind=agreement: the COUNTERPARTY address written in the document; null if none'],
            'new_projects' => ['type' => 'array', 'items' => ['type' => 'string'],
                'description' => 'Only for kind=agreement: construction sites / projects named in the document that are NOT in PROJELER (short names, e.g. "Cumhuriyet Mah. 6 daire"); empty if none'],
            'continues_agreement' => ['type' => ['boolean', 'null'],
                'description' => 'Only when an open agreement draft is given and a new page arrives: true = this page belongs to the SAME document/agreement (other page, payment page); false = a different document; null = cannot tell'],
            'remaining_only' => ['type' => ['boolean', 'null'],
                'description' => 'Only for kind=agreement: true when the user says this is an OLD contract and only the REMAINING goods/work are still owed ("3 bodrum kapısı 5 iç kapı alacaklıyız", "geriye 200 m² kaldı", "kalanı şu") — then agreement_items = ONLY the remaining items with quantity (unit_price only if the user says it), no payments'],
            'pages_related' => ['type' => ['boolean', 'null'],
                'description' => 'Only when several images are sent together: true = all pages belong to one document; false = unrelated documents'],
            'document_total' => ['type' => ['number', 'null'],
                'description' => 'Only for kind=agreement from a document: the grand total printed at the bottom (genel toplam — the final amount to be paid, after discounts / struck-out lines), as written; null if none'],
            'has_payments' => ['type' => ['boolean', 'null'],
                'description' => 'Only for kind=agreement: true if the message/document mentions ANY payment (cash, transfer, check, promissory note, devir/offset), even if amounts are unreadable'],
            'unreadable' => ['type' => 'array', 'items' => ['type' => 'string'],
                'description' => 'Only for kind=agreement: short Turkish notes for every part you could not read or that has two meanings (the user is asked); empty if all clear'],
        ];
    }

    /** Stoklu satış paketi açık mı (ek şema alanları ve ürün listesi yalnız o zaman). */
    public static function tradeEnabled(): bool
    {
        return (bool) (\App\Support\Features::salesDesk() || \App\Support\Features::stockPurchases());
    }

    /** Kalem şeması — eski firmalarda AYNEN eskisi (iş kalemi: açıklama + tutar). */
    private static function itemsSchema(): array
    {
        if (! self::tradeEnabled()) {
            return [
                'type' => 'array',
                'description' => 'Only for kind=sale with several jobs: one item per job',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'description' => ['type' => 'string'],
                        'amount' => ['type' => 'number'],
                    ],
                    'required' => ['description', 'amount'],
                ],
            ];
        }

        return [
            'type' => 'array',
            'description' => 'kind=trade_sale / trade_purchase / product_add: one item per product (product_id from ÜRÜNLER, quantity, unit_price / amount if said)',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'description' => ['type' => 'string'],
                    'amount' => ['type' => ['number', 'null']],
                    'product_id' => ['type' => ['integer', 'null'], 'description' => 'matched product id from ÜRÜNLER, else null'],
                    'quantity' => ['type' => ['number', 'null'], 'description' => 'only if the user said it; null if not stated — NEVER assume 1 (system asks)'],
                    'unit_price' => ['type' => ['number', 'null'], 'description' => 'price PER ONE unit if said ("litresi 30", "kilosu 40", "tanesi 40 liradan", "10 verdim 40 liradan" → 40). Without a unit word the unit is piece (adet). Earlier turns count too: keep the price said before in this draft'],
                    'unit' => ['type' => ['string', 'null'], 'description' => 'unit name (çuval, kg, paket, adet) when product_id is null'],
                ],
                'required' => ['description'],
            ],
        ];
    }

    /** Stoklu satış alanları (yalnız paket açıkken şemaya eklenir). */
    /** Düzenli gider alanları (gider takibi açıkken). */
    private static function recurringProperties(): array
    {
        if (! \App\Support\Features::expenses()) {
            return [];
        }

        return [
            'recurring_frequency' => ['type' => ['string', 'null'], 'enum' => ['daily', 'weekly', 'monthly', null], 'description' => 'Only for recurring_expense'],
            'recurring_day' => ['type' => ['integer', 'null'], 'description' => 'Only for recurring_expense: weekly 1=Mon..7=Sun; monthly day of month'],
            'recurring_time' => ['type' => ['string', 'null'], 'description' => 'Only for recurring_expense: HH:MM if the user said a time; else null'],
            'recurring_start' => ['type' => ['string', 'null'], 'description' => 'Only for recurring_expense: YYYY-MM-DD only if the user said when it starts'],
            'is_service' => ['type' => ['boolean', 'null'], 'description' => 'For purchase/expense/payment: true if what was (or will be) paid for is a SERVICE or labour (nakliye, işçilik, tamir, usta, taşeron, boyacı, sıvacı, elektrikçi, kira, danışmanlık, temizlik); false if goods (beton, demir, tuğla, malzeme); null if unclear'],
        ];
    }

    private static function tradeProperties(): array
    {
        if (! self::tradeEnabled()) {
            return [];
        }

        return [
            'product_id' => ['type' => ['integer', 'null'], 'description' => 'Only for stock_count / stock_query / stock_setting: product id from ÜRÜNLER'],
            // Kartı olmayan mal alışında stok sorusu (StockChoice, 21.10 Akkuş "börek unu ödemesi" stoğa girmedi). Anlam AI'da, kelime listesi yok.
            'goods_name' => ['type' => ['string', 'null'], 'description' => 'For purchase / expense / payment: if the money was for ONE stockable good (raw material or merchandise the business keeps, e.g. "Börek unu", "Tereyağı", "Susam", "Lastik"), its name as the user said it, WITHOUT quantity or price — even when no quantity was given. null for services/labour, rent, bills, fuel, food/eating, a mixed market or grocery shopping (several different things, a receipt list), or when unclear.'],
            // Çiftlik 22.10: "Akkuş fırına 50 lt süt gitti" → hep veresiye alan müşteriye peşin satış kartı geldi (önceki mesaj "Ödendi" idi).
            'sale_paid_said' => ['type' => ['boolean', 'null'], 'description' => 'Only for trade_sale TO a person/firm: true if the user SAID the money for THIS sale was received (peşin, nakit/kartla ödedi, parasını aldım) — in this message or earlier for this same sale; false if not said (it goes on their account, veresiye). A "paid" word about ANOTHER record does not count.'],
            'counted_quantity' => ['type' => ['number', 'null'], 'description' => 'Only for stock_count: quantity on hand'],
            'stock_items' => StockCard::schema(),
            'daily_usage' => ['type' => ['number', 'null'], 'description' => 'stock_setting, or product_add of ONE product: daily usage'],
            'reorder_level' => ['type' => ['number', 'null'], 'description' => 'stock_setting, or product_add of ONE product: warn when stock falls to this'],
            'purchase_price' => ['type' => ['number', 'null'], 'description' => 'Only for stock_setting: unit purchase price'],
            'product_name' => ['type' => ['string', 'null'], 'description' => 'stock_count / stock_setting: when the product is NOT in ÜRÜNLER; product_rename: the NEW name'],
            'unit' => ['type' => ['string', 'null'], 'description' => 'Only with product_name: unit (çuval, kg, paket, adet)'],
            'cash_amount' => ['type' => ['number', 'null'], 'description' => 'Only for trade_sale: cash part if said'],
            'card_amount' => ['type' => ['number', 'null'], 'description' => 'Only for trade_sale: card part if said'],
            'discount' => ['type' => ['number', 'null'], 'description' => 'Only for trade_sale: discount in TL off the WHOLE sale if said ("500 indirim yaptım", "küsuratı sildim 12.000 aldım" → the difference); item prices stay as said'],
            'month' => ['type' => ['string', 'null'], 'description' => 'Only for month_result: YYYY-MM, null = this month'],
        ];
    }

    /**
     * Emniyet (AI'dan bağımsız): "parasını aldım, peyniri sonra VERECEĞİM" peşin satış değil müşteri avansıdır.
     * AI yine satış derse mesajdaki gelecek zamanlı teslim sözü yakalanır ve tahsilata (avans) çevrilir.
     * Mesajda teslim edildiği de söylendiyse ("gönderdim", "verdim") dokunulmaz. Hıdır / Zülfikar / Ayten, Erkan 12-13 Ekim.
     */
    public static function guardUndeliveredSale(array $d, string $text): array
    {
        if (($d['kind'] ?? null) !== self::KIND_SALE || empty($d['paid']) || trim($text) === '') {
            return $d;
        }
        $t = mb_strtolower(strtr($text, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
        $later = '/(verece[gğk]|verice[mk]|verece[mk]|g[oö]nderece[gğk]|g[oö]nderice[mk]|g[oö]nderece[mk]|g[oö]t[uü]rece[gğk]|g[oö]t[uü]r[uü]?ce[mk]'
            . '|teslim edece[gğk]|teslim edilecek|verilecek|g[oö]nderilecek|g[oö]t[uü]r[uü]lecek'
            // Olumsuz geçmiş (review 2, 18.10): "parasını aldım, malı teslim etmedim / vermedim / götürmedim".
            . '|teslim etmedim|teslim edilmedi|vermedim|g[oö]ndermedim|g[oö]t[uü]rmedim|daha gitmedi|hen[uü]z gitmedi)/u';
        $done = '/(verdim|g[oö]nderdim|g[oö]t[uü]rd[uü]m|teslim ettim|teslim edildi|verildi|g[oö]nderildi)/u';
        if (! preg_match($later, $t) || preg_match($done, $t)) {
            return $d;
        }

        return array_merge($d, ['kind' => self::KIND_COLLECTION, 'payment_purpose' => 'advance', 'paid' => null, 'items' => []]);
    }

    /**
     * Emniyet (AI'dan bağımsız): "Hazal'a borcum ödendi / borcumu ödedim / kapattım / iade ettim" BORÇ KAYDI değil ödemedir
     * (Taner, 13 Ekim: "borcum ödendi" → "sen ona 100.000 borçlusun" yazıldı). Yalnız "borç" + geçmiş zaman ödeme fiili
     * birlikteyse; "borcum var", "ödeyeceğim", "borcunu ödedi" (o bize ödedi) dokunulmaz. Yönü belirsiz borç notu
     * da yalnız bu ikiliyle çevrilir.
     */
    public static function guardDebtRepayment(array $d, string $text): array
    {
        $kind = $d['kind'] ?? null;
        if (! in_array($kind, [self::KIND_DEBT_NOTE, self::KIND_PAYMENT], true) || trim($text) === ''
            || ! in_array(self::KIND_PAYMENT, self::allowedKinds(), true)
            || ($kind === self::KIND_DEBT_NOTE && ($d['debt_side'] ?? null) === 'receivable')) {
            return $d;
        }
        $t = mb_strtolower(strtr($text, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
        $ourDebt = '/bor[cç]um(u|uz|uzu)?\b|bor[cç]u(mu)? (kapatt[ıi]m|[oö]dedim|iade ettim)/u';
        $paid = '/([oö]dendi|[oö]dedim|kapatt[ıi]m|kapand[ıi]|iade ettim|iade edildi)/u';
        if (! preg_match($ourDebt, $t) || ! preg_match($paid, $t) || preg_match('/[oö]deyece[gğk]|[oö]derim/u', $t)) {
            return $d;
        }

        return array_merge($d, ['kind' => self::KIND_PAYMENT, 'debt_repayment' => true, 'debt_side' => null,
            'payment_purpose' => null, 'advance' => false]);
    }

    /**
     * K4 (Akkuş 14.10: "Ergenekon 5000 tl kart 19483 tl 1630 tl gider var" tek gider 25.113 sanıldı): kasa (nakit + kart/pos)
     * ve "X gider" aynı mesajda → peşin satış (ciro) + ayrı gider (`extra_expense`), tek özet, tek onay.
     */
    /**
     * Miktar mesajda hiç geçmiyorsa ("Un satışım oldu") AI'ın yazdığı miktar tahmindir → boşalt, sistem sorsun
     * (Serkan 16.10: 1 adet sanıldı). Rakam ya da sayı sözü varsa dokunulmaz.
     */
    public static function guardAssumedQuantity(array $d, string $text): array
    {
        if (! in_array($d['kind'] ?? null, [self::KIND_TRADE_SALE, self::KIND_TRADE_PURCHASE], true) || empty($d['items']) || trim($text) === '') {
            return $d;
        }
        $t = mb_strtolower(strtr($text, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
        if (preg_match('/\d|\b(bir|tek|iki|üç|dört|beş|altı|yedi|sekiz|dokuz|on|yirmi|otuz|kırk|elli|yüz|yarım|buçuk|düzine)\b/u', $t)) {
            return $d;
        }
        foreach ($d['items'] as $i => $item) {
            if (! empty($item['product_id'])) {
                $d['items'][$i]['quantity'] = null;
            }
        }

        return $d;
    }

    /**
     * Yazılan miktarı AI boş bıraktıysa mesajdan al (19.10, "Ne aldın?" → "20 çuval un": AI bazen miktarı satıra koymayıp "kaç çuval?"
     * diye soruyordu): kalemin adının hemen önünde (araya en çok bir birim kelimesi) tek bir sayı varsa o miktardır. Tahmin yok —
     * eşleşme yoksa ya da birden çoksa dokunulmaz.
     */
    public static function guardStatedQuantity(array $d, string $text): array
    {
        if (! in_array($d['kind'] ?? null, [self::KIND_TRADE_SALE, self::KIND_TRADE_PURCHASE], true) || empty($d['items']) || trim($text) === '') {
            return $d;
        }
        $t = mb_strtolower(strtr($text, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
        foreach ($d['items'] as $i => $item) {
            $word = preg_split('/[^\p{L}]+/u', mb_strtolower(strtr((string) ($item['description'] ?? ''), ['İ' => 'i', 'I' => 'ı']), 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';
            if (($item['quantity'] ?? null) !== null || mb_strlen($word) < 2) {
                continue;
            }
            // Araya giren kelime birim olabilir ("20 çuval un"), para değil ("17 bin un aldım" = 17 bin TL; "500 tl un").
            $n = preg_match_all('/(?<![\d.,])(\d+(?:[.,]\d+)?)\s*(?:(?!(?:bin|milyon|tl|lira|liralık|₺)(?!\p{L}))\p{L}+\s+)?' . preg_quote($word, '/') . '\p{L}{0,3}(?!\p{L})/u', $t, $m);
            if ($n === 1) {
                $d['items'][$i]['quantity'] = (float) str_replace(',', '.', $m[1][0]);
            }
        }

        return $d;
    }

    /** Kasa (gün sonu ciro) mesajı mı: hem nakit hem kart/pos rakamı var ("Nakit 5900 / Pos 21540", "5000 nakit 19483 kart"). */
    public static function looksLikeTill(string $text): bool
    {
        $t = mb_strtolower(strtr($text, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
        $n = '\d[\d.,]*\s*(?:tl|₺|lira)?';

        return (bool) preg_match('/nakit\s*:?\s*' . $n . '|' . $n . '\s*nakit/u', $t)
            && (bool) preg_match('/(?:kart|pos)\s*:?\s*' . $n . '|' . $n . '\s*(?:kart|pos)/u', $t);
    }

    /**
     * Gece kasası (kullanıcı kararı 19.10): 00:00–05:00 arasında girilen carisiz kasa (gün sonu) biten iş gününe yazılır —
     * "bugünkü ciro" sorusu gece zaten önceki günü gösteriyor, kayıt da aynı güne gitsin. Mesajda "bugün" geçiyorsa ya da
     * başka bir tarih verilmişse dokunulmaz; gece yazılan gider/ödeme gerçek tarihinde kalır.
     */
    public static function guardNightTill(array $d, string $text): array
    {
        $local = now(Reminder::TIMEZONE);
        if (($d['kind'] ?? null) !== self::KIND_TRADE_SALE || ! empty($d['party_id']) || ! empty($d['party_name']) || $local->hour >= 5
            || ($d['date'] ?? $local->toDateString()) !== $local->toDateString()
            || preg_match('/bug[uü]n/u', mb_strtolower(strtr($text, ['İ' => 'i', 'I' => 'ı']), 'UTF-8'))) {
            return $d;
        }

        return array_merge($d, ['date' => $local->copy()->subDay()->toDateString(), 'night_till' => true]);
    }

    public static function guardSaleWithExpense(array $d, string $text): array
    {
        if (! in_array(self::KIND_TRADE_SALE, self::allowedKinds(), true) || ! \App\Support\Features::expenses() || trim($text) === '') {
            return $d;
        }
        $t = mb_strtolower(strtr($text, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
        $num = '(\d[\d.,]*)';
        if (! preg_match('/' . $num . '\s*(?:tl|₺|lira)?\s*(?:gider|masraf)/u', $t, $g)) {
            return $d;
        }
        // Kasa rakamları: "Nakit 9150 / Pos 13390" (etiket önce) ya da "5700 tl nakit 19261 tl kart" (rakam önce).
        // Hangisi olduğu ilk rakamın ilk etiketten önce gelip gelmediğinden anlaşılır; toplam her durumda doğru.
        if (! preg_match('/nakit|kart|pos/u', $t, $lm, PREG_OFFSET_CAPTURE)) {
            return $d; // kasa kalıbı yok — tek başına gider
        }
        preg_match('/\d/u', $t, $nm, PREG_OFFSET_CAPTURE);
        $numberFirst = isset($nm[0]) && $nm[0][1] < $lm[0][1];
        $pick = function (string $label) use ($t, $num, $numberFirst): float {
            $re = $numberFirst
                ? '/' . $num . '\s*(?:tl|₺|lira)?\s*(?:' . $label . ')/u'
                : '/(?:' . $label . ')\s*:?\s*' . $num . '/u';

            return preg_match($re, $t, $m) ? self::trNumber($m[1]) : 0.0;
        };
        $cash = $pick('nakit');
        $card = $pick('kart|pos');
        $expense = self::trNumber($g[1]);
        // Gider dışındaki rakamların toplamı = ciro; etiketi eksik kısım nakit/kart farkı olarak tamamlanır.
        preg_match_all('/' . $num . '/u', (string) preg_replace('/' . $num . '\s*(?:tl|₺|lira)?\s*(?:gider|masraf)/u', ' ', $t), $all);
        $total = array_sum(array_map(fn ($n) => self::trNumber($n), $all[1]));
        if ($total <= 0) {
            return $d;
        }
        if ($cash + $card < $total - 0.01) {
            if ($card > 0) {
                $cash = $total - $card;
            } else {
                $card = $total - $cash;
            }
        }
        // Açıklama: ilk rakamdan / nakit-kart etiketinden önceki kısım ("Ergenekon kasa", "Akkuş ergenekon").
        $base = trim((string) preg_replace('/(\d|nakit|kart|pos).*$/ius', '', $text), " \t\n/-–:");
        if (($d['kind'] ?? null) !== self::KIND_TRADE_SALE) {
            $d = array_merge($d, ['kind' => self::KIND_TRADE_SALE, 'items' => [], 'paid' => true, 'party_id' => null, 'party_name' => null,
                'cash_amount' => $cash, 'card_amount' => $card, 'amount' => $cash + $card, 'category_id' => null, 'category_name' => null,
                'question' => null, 'description' => trim($base . ' günlük ciro')]);
        }
        $d['extra_expense'] = ['amount' => $expense, 'description' => trim($base . ' gideri')];
        if (! empty($d['next_items']) && preg_match('/gider|masraf/u', mb_strtolower((string) $d['next_items']))) {
            $d['next_items'] = null; // aynı gider sıraya ikinci kez girmesin
        }

        return $d;
    }

    /** "5.000" / "19483" / "1.630,50" → float (Türkçe binlik nokta, ondalık virgül). */
    private static function trNumber(string $s): float
    {
        $s = trim($s, " .,\t\n");
        if (str_contains($s, ',')) {
            $s = str_replace(['.', ','], ['', '.'], $s);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) {
            $s = str_replace('.', '', $s);
        }

        return (float) $s;
    }

    /**
     * Emniyet (AI'dan bağımsız): kendi adımız cari olamaz (Ferhat, 15 Ekim: dekontta alıcı "FERHAT YILDIZ" kendisiydi →
     * "Sen → Ferhat 75.000 ödedin" ve "Ferhat'a borçlusun" önerildi). Cari BİZ adını tam içeriyorsa cari boşaltılır, yön
     * düzeltilir (ödeme/borç notu → tahsilat, tahsilat → ödeme) ve karşı taraf sorulur. "bana geldi / hesabıma geldi"
     * cevabı da ödeme/borç notunu tahsilata çevirir.
     *
     * @param  list<string>  $selfNames
     */
    public static function guardSelfParty(array $d, array $selfNames, string $text): array
    {
        $kind = $d['kind'] ?? null;
        if (! in_array($kind, [self::KIND_PAYMENT, self::KIND_COLLECTION, self::KIND_DEBT_NOTE], true)) {
            return $d;
        }
        $t = mb_strtolower(strtr($text, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
        $toUs = (bool) preg_match('/(bana|hesab[ıi]ma|bize|hesab[ıi]m[ıi]za) (geldi|g[öo]nderdi|yat[ıi]rd[ıi]|att[ıi]|havale etti|eft yapt[ıi])/u', $t);

        $candidates = array_filter([
            ! empty($d['party_id']) ? TurnTrace::read('guardSelfParty.partyName', fn () => \App\Models\Party::whereKey($d['party_id'])->value('name'), ['party_id' => $d['party_id']]) : null,
            $d['party_name'] ?? null,
            $d['party_said'] ?? null,
        ]);
        $isSelf = false;
        foreach ($selfNames as $self) {
            foreach ($candidates as $c) {
                if (PartyNameCheck::containedIn(new \App\Models\Party(['name' => $self]), (string) $c)) {
                    $isSelf = true;
                }
            }
        }

        if ($isSelf) {
            $incoming = $kind !== self::KIND_COLLECTION || $toUs;
            return array_merge($d, [
                'kind' => $incoming ? self::KIND_COLLECTION : self::KIND_PAYMENT,
                'party_id' => null, 'party_name' => null, 'party_said' => null,
                'debt_side' => null, 'payment_purpose' => null, 'advance' => false, 'debt_repayment' => false,
                'bank_fee' => $incoming ? null : ($d['bank_fee'] ?? null),
                'question' => $incoming ? 'Bu para kimden geldi? Gönderenin adını yazar mısın?' : 'Kime gönderdin? Adını yazar mısın?',
            ]);
        }
        if ($toUs && in_array($kind, [self::KIND_PAYMENT, self::KIND_DEBT_NOTE], true)) {
            return array_merge($d, ['kind' => self::KIND_COLLECTION, 'debt_side' => null, 'payment_purpose' => null,
                'advance' => false, 'debt_repayment' => false, 'bank_fee' => null]);
        }

        return $d;
    }

    /**
     * Emniyet (AI'dan bağımsız): takas / iki yönlü mesaj ("yemleme aleti ALDIM 12 bin, 5 kilo peynir VERDİM")
     * AI ikinci kalemi `next_items`'a yazmayı unutursa kod yakalar: alışta "… verdim/sattım", satışta "… aldım"
     * parçası sıraya eklenir — onaydan sonra sorulur. Para sözleri ("parasını verdim/aldım", "ödedim") takas
     * değildir. Demirci Recep, Erkan 12 Ekim.
     */
    public static function guardSwap(array $d, string $text): array
    {
        $kind = $d['kind'] ?? null;
        if (! in_array($kind, [self::KIND_PURCHASE, self::KIND_SALE], true) || ! empty($d['next_items']) || trim($text) === '') {
            return $d;
        }
        $t = mb_strtolower(strtr($text, ['İ' => 'i', 'I' => 'ı']), 'UTF-8');
        $verb = $kind === self::KIND_PURCHASE ? '(?:verdim|sattım|sattim)' : '(?:aldım|aldim)';
        if (! preg_match_all('/((?:[^\s,.;]+\s+){0,5}' . $verb . ')(?=[\s,.;!]|$)/u', $t, $m)) {
            return $d;
        }
        foreach ($m[1] as $segment) {
            // "parasını verdim / para aldım / nakit verdim" = ödeme/tahsilat, takas değil.
            if (preg_match('/(para|parası|parasını|parayı|nakit|peşin|ödeme|tutar)\s+' . $verb . '$/u', $segment)) {
                continue;
            }
            $d['next_items'] = trim($segment) . ' (aynı mesajdan: "' . trim($text) . '" — ilk kalem kaydedildi, onu tekrar önerme)';

            return $d;
        }

        return $d;
    }

    /** Sıradaki kalemin kullanıcıya görünen kısmı (kodun eklediği bağlam notu olmadan). */
    public static function nextItemsLabel(string $next): string
    {
        return trim((string) preg_replace('/\s*\(aynı mesajdan: .*$/su', '', $next));
    }

    private static function validDate(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    private function normalize(array $input): array
    {
        // Teşhis kaydı: modelin ham araç girdisi ve her normalizasyon adımında değişen alanlar (TurnTrace; veri aynen döner).
        $d = TurnTrace::step('normalizeRaw', $this->normalizeRaw(TurnTrace::step('ai_input', $input)));
        $d = TurnTrace::step('dropUnknownIds', self::dropUnknownIds($d));

        return TurnTrace::step('fitToModules', self::fitToModules($d));
    }

    /** Sohbet asistanı (ChatAssistant) aynı kayıt şemasını ve temizliği kullanır. */
    public function normalizeEntry(array $input): array
    {
        return $this->normalize($input);
    }

    /** @return array<string,mixed> kayıt alanlarının JSON şeması (save_entry / propose_entry) */
    public function entrySchema(): array
    {
        return $this->tool()['input_schema'];
    }

    /** İzinli işlem türlerinin tanımları (prompt'a). */
    public static function kindGuide(): string
    {
        $guide = implode("\n", array_map(fn (string $k) => self::KIND_HINTS[$k], self::aiKinds()));
        // Stoklu firma (19.10): firmadan alışta adı yazılsın — peşin + içerik belirsizse gider, veresiyeyse cari olduğuna KOD karar
        // verir ve "ne aldın?" diye sorar. Yalnız bu pakette: diğer firmalarda "Migros 500" carili alışa dönmesin.
        if (TradeDraft::enabled() && \App\Support\Features::expenses()) {
            $guide .= "\n" . '- FİRMADAN ALIŞ (stoklu işletme): "gider" olarak yazılan harcamada bir firma / toptancı / dükkan adı geçiyorsa ("Bizim toptan '
                . '18.261 tl gider", "Metro\'dan 5 bin gider") kind "expense" kalsın, firma adını `seller_name`\'e yaz (`party_name`\'e DEĞİL); '
                . 'peşin mi veresiye mi, gider mi cari mi olacağına sistem karar verir ve ne alındığını sorar. Mazot, kira, fatura gibi firma adı '
                . 'geçmeyen harcamada seller_name boş.';
        }
        if (\App\Support\Features::agreements()) {
            $guide .= "\n" . self::agreementDirectionRule();
            // Anlaşmalar açıkken "X'le Y'yi Z'ye anlaştık" kayıttır (kart, kalan), hafıza notu değil (21.10).
            $guide .= "\n" . '- ANLAŞMA ÖNCELİĞİ: cariyle ileride gelecek mal/iş için fiyat ya da tutar kararlaştırıldıysa ("…\'ye anlaştık", '
                . '"…den anlaştık", sözleşme / sipariş belgesi) kind "agreement" — "remember" DEĞİL. remember yalnız para/mal kararı olmayan bilgi için.'
                // 22.10 Gül Mobilya: "Toplam 8 adet kapı alacaklıyız" PVC kapının miktarı sanıldı → 1.100.000 sözleşme + sağlama sorusu.
                . "\n" . '- ESKİ SÖZLEŞMEDEN KALAN: açık sözleşme kartına kullanıcı "… alacaklıyız", "… kaldı", "… gelmedi daha", "geriye … var" '
                . 'derse ("3 bodrum kapısı 5 iç kapı alacaklıyız", "Toplam 8 adet kapı alacaklıyız") bu sözleşme ESKİDİR, parası çoktan '
                . 'ödenmiş, yalnız söylenen mal kalmıştır: kind "agreement", `remaining_only`=true, agreement_items YALNIZ söylenen kalan '
                . 'kalemler (adı ve miktarıyla, ör. "Kapı" 8 adet; fiyatı söylenmediyse unit_price null), agreement_payments BOŞ. Bunu '
                . 'listedeki kalemin miktarı SANMA, fiyat SORMA.';
        }
        if (\App\Support\Features::supplierSide()) {
            // Vedat (Erkan, 14 Ekim): "Vedat Çağlar 275+170 sebze ekmek getirdim" sorulmadan alış sayıldı, satıştı.
            // 31.10 Alim Tok (hafriyat): "Uğur Altıntaş bugün 7 saat kepçe çalıştı" ek yok diye yön soruldu — kendi kepçesi, satıştı.
            // Kullanıcı: "Türkiye'de Ayşe'ye iş yaptım demiyorlar, Ayşe Kara iş yaptım diyorlar" → ek yokluğu yön belirsizliği değil;
            // yön işletmenin işinden çıkar (genel — müteahhitte aynı kalıp alıştır).
            $guide .= "\n" . '- YÖN (sale mi purchase mı; KİŞİ geçen mesajda — kişi yoksa ve birim fiyat varsa "nakliye seferi 3000" fiyat öğretimidir, '
                . 'remember\'daki YALIN BİRİM FİYAT kuralı): Türkçede kişi adı çoğu zaman EKSİZ yazılır ("Ayşe Kara iş yaptım", "Uğur Altıntaş '
                . 'bugün 7 saat kepçe çalıştı") — ekin olmaması yön belirsiz demek DEĞİLDİR. Yönü sırayla çıkar: (1) açık ek ya da fiil '
                . '("Vedat\'a getirdim", "X\'ten aldım", "X\'e verdim"; malı / işi KİŞİ getirdi-yaptı: "Hasan 2000 lira yem getirdi" → purchase); '
                . '(2) İŞLETME bilgisi: mesajdaki iş ya da mal işletmenin SATTIĞI / YAPTIĞI şeyse → sale (hafriyat firmasında kepçe saati, '
                . 'sefer, hafriyat, nakliye; fırında ekmek; fotoğrafçıda çekim; "… iş yaptım"); işletmenin DIŞARIDAN ALDIĞI şeyse → purchase '
                . '(müteahhitte usta / kepçeci işçiliği, kepçe kirası, beton; fırında un) — bu ikisinde SORMA. (3) Hâlâ belli değilse — işletme o '
                . 'malı hem alıp hem satıyor (stoklu işletmede ÜRÜNLER\'deki mal) ya da İŞLETME bilgisi yok, ve fiil iki yöne okunuyor ("getirdim", '
                . '"götürdüm", "geldi"; ör. "Vedat Çağlar 275+170 sebze ekmek getirdim") ya da HİÇ fiil yok ("Mehmet Kaya 50 çuval un 850") — en '
                . 'olası türü seç ama `direction_unclear`=true, sistem sorar. Kendin soru yazman '
                . 'gerekirse basit sor ("Uğur\'a mı iş yaptın, yoksa Uğur mu sana çalıştı?"); cümlede olmayan kavram ("şantiye") ekleme.';
        }

        if (($nameless = self::namelessRule()) !== '') {
            $guide .= "\n" . $nameless;
        }

        return $guide;
    }

    /**
     * Adsız ödeme (Muhasebe 30.10 "Karo işçiliğine 50 bin ödedim" → "Kime yapıldı?" soruldu; doğrusu gider).
     * Açık anlaşmada aynı iş varsa iki kez maliyet yazılmasın diye sorulur; ödenmediyse borç birine aittir → cari.
     */
    private static function namelessRule(): string
    {
        if (! in_array(self::KIND_EXPENSE, self::allowedKinds(), true)) {
            return '';
        }

        return '- KİŞİ ADI YOK, para bir İŞE / ŞEYE verildi ("Karo işçiliğine 50 bin ödedim", "nakliyeye 3 bin verdim", "kiraya 20 bin ödedim") → '
            . 'bu "payment" DEĞİL, "expense" (`paid`=true, `description` işin adı, `party_id`/`party_name` null). "Kime ödedin?" SORMA. '
            . 'Para adı söylenmeyen bir USTAYA / TAŞERONA işi için verildiyse ("asansörcüye", "Asansörcü ye", "karo işçiliğine") — türü ne seçersen seç — `unnamed_payee`=true ve '
            . '`payee_label` = o ustanın meslek adı ("Asansörcü", "Karocu", "Sıvacı") — kira, fatura, yakıt, malzeme → false. Tutara göre tür DEĞİŞTİRME, '
            . 'büyük tutarı sistem kendisi o meslek adıyla cariye yazar; "Hangi usta?" SORMA. '
            . 'İki kez maliyet yazılmasın: CARİLER\'de bu işi yapan belli bir cari varsa (adı işi söylüyor: "asansörcüye" ↔ "Asansör Osman", '
            . '"karocuya" ↔ "Seramik İşçisi") ya da AÇIK ANLAŞMALAR\'da AYNI ŞEYİN kalemi varsa `payee_party_id` = o carinin id\'si (soruyu SİSTEM sorar, '
            . 'sen `question` YAZMA). Adında iş geçmeyen cariyi ("Ali Usta", "Mehmet") anlaşması yoksa TAHMİN ETME. AYNI ŞEY = işçilik ödemesi ↔ '
            . 'İŞÇİLİK kalemi ("karo işçiliği" ↔ "Karo döşeme işçiliği"), malzeme ödemesi ↔ MALZEME kalemi ("fayans parası" ↔ "Fayans"); İŞÇİLİK '
            . 'ödemesi bir MALZEME kalemine ASLA uymaz ("karo işçiliği" ile "Fayans" kalemi farklıdır — malzemeyi firma satar, işçiliği usta yapar). '
            . '"Bu para X\'e mi gitti?" sorusuna cevap o cariyi gösteriyorsa ("ona", "Osman\'a", "anlaşmasından düş") → kind "payment", party o cari, '
            . 'tutar AYNI — PARA ÖDEMESİDİR, "agreement_delivery" de "purchase" da DEĞİL. '
            . '"ayrı gider" / "gider" cevabı → "expense" kalır. '
            . 'İŞİ BELLİ meslek sözcüğü ("karocuya", "sıvacıya", "elektrikçiye", "nakliyeciye") de aynı kuraldır: "karocuya 50 bin ödedim" = "karo işçiliğine 50 bin ödedim" '
            . '(description işin adı: "Karo işçiliği"). Yalnız İŞİ BELLİ OLMAYAN genel sözcükte ("ustaya", "işçiye", "adama") — ne için verildiği yoksa — '
            . 'kişiye ödemedir: "payment", `question`="Hangi usta? Adını yazar mısın?". '
            . 'SAYIYLA birden çok işçiye ücret / yevmiye ("3 işçiye 1500\'den yevmiye verdim", "5 amele 2 bin günlük") kişi ödemesi DEĞİL: TEK "expense", '
            . 'tutar çarpılır (3 × 1.500 = 4.500), description "3 işçi yevmiyesi"; ad SORMA. '
            . 'Bekleyen adsız gider taslağına kullanıcı yalnız bir KİŞİ ADI yazarsa ("Osman", "Asansörcü Osman\'a") bu bir DÜZELTMEDİR: kind "payment", '
            . 'party o kişi (listede yoksa `party_name`), tutar AYNI, `is_new_entry`=false.'
            . (in_array(self::KIND_PURCHASE, self::aiKinds(), true)
                ? ' Adsız iş / mal ÖDENMEDİYSE ("Karo işçiliği 50 bin, ödemedim", "sonra ödeyeceğim") borç birine aittir → "purchase", `paid`=false, '
                    . '`party_id`/`party_name` null, `question`="Kime borçlusun? Adını yazar mısın?".'
                : '');
    }

    /** Adsız usta / taşeron ödemesi bu tutardan itibaren mesleğin adıyla cariye yazılır (kullanıcı 30.10); altı gider kalır. */
    public const UNNAMED_PAYEE_PARTY_FROM = 100000;

    /**
     * Adsız usta ödemesi (kullanıcı 30.10), sırayla:
     *  1. Bu işi yapan cari varsa (AI'ın işaretlediği ya da adında meslek kökü geçen: "Asansörcü" → "Asansör Osman") → gider taslağı +
     *     kodun sorusu "Bu para Asansör Osman'a mı gitti, yoksa ayrı gider mi?" (`ask_party_id`; "evet" o cariye ödeme — commitThenNext).
     *  2. Yoksa 100 bin ve üstü → mesleğin adıyla cariye ödeme ("Asansörcü"; "500 binlik iş yaptı" ondan düşer — Kent İnşaat akışı).
     *  3. Altı → gider. Eşik kodda: AI tutara göre tür seçmez. Bir kez sorulduysa (`$asked`) cevap "gider" demektir — tekrar sorulmaz.
     */
    public static function unnamedPayeeToParty(array $d, bool $asked = false): array
    {
        $label = trim((string) ($d['payee_label'] ?? ''));
        // AI'ın iş durumu sorusu ("Asansör takıldı mı?") kişiye ödemede korunur: cevap ("Takılmadı") ikinci gözde onunla karşılaştırılır —
        // silinince soru döngüye giriyordu (eval 30.10). "Kime ödedin?" gibi ad sorusu korunmaz (ad meslekten gelir).
        $workAsk = ($d['work_status_known'] ?? null) === false && ! empty($d['question']) ? $d['question'] : null;
        // AI "Karocuya 50 bin ödedim"i kişisiz ödeme seçtiyse de aynı akış: önce gider sayılır, sonra aday / eşik.
        if (($d['kind'] ?? null) === self::KIND_PAYMENT && ! empty($d['unnamed_payee']) && $label !== '' && empty($d['party_id']) && empty($d['party_name'])) {
            $d = array_merge($d, ['kind' => self::KIND_EXPENSE, 'paid' => true, 'question' => null]);
        }
        // Adsız usta işi yaptı, para VERİLMEDİ ("Boyacı 80 bin iş yaptı, parasını vermedim"): ödenmemiş gider borcu kimsenin hesabında
        // görünmez → alış + "Kime borçlusun?" (kullanıcı 30.10: ödemediyse cari olsun; Sonnet bazen gider seçiyordu).
        if (($d['kind'] ?? null) === self::KIND_EXPENSE && ! empty($d['unnamed_payee']) && ($d['paid'] ?? null) === false
            && empty($d['party_id']) && empty($d['party_name']) && in_array(self::KIND_PURCHASE, self::allowedKinds(), true)) {
            return array_merge($d, ['kind' => self::KIND_PURCHASE, 'unnamed_payee' => false, 'category_id' => null, 'category_name' => null,
                'question' => 'Kime borçlusun? Adını yazar mısın?']);
        }
        if (($d['kind'] ?? null) !== self::KIND_EXPENSE || empty($d['unnamed_payee']) || $label === '' || ! empty($d['party_id'])
            || ! empty($d['party_name']) || ($d['paid'] ?? true) === false || ! in_array(self::KIND_PAYMENT, self::allowedKinds(), true)) {
            return $d;
        }
        if ($asked) {
            return array_merge($d, ['unnamed_payee' => false, 'ask_party_id' => null, 'question' => null]);
        }
        $toParty = fn (array $who) => array_merge($d, $who, ['kind' => self::KIND_PAYMENT, 'category_id' => null, 'category_name' => null,
            'unnamed_payee' => false, 'question' => $workAsk]);
        $party = (! empty($d['payee_party_id']) ? \App\Models\Party::find($d['payee_party_id']) : null) ?? self::tradeParty($label);
        // Daha önce bu meslek adıyla açılmış cari ("Asansörcü") → sorulmadan ona; tutar küçük olsa da hesabı zaten tutuluyor.
        if ($party !== null && mb_strtolower($party->name, 'UTF-8') === mb_strtolower(mb_convert_case($label, MB_CASE_TITLE, 'UTF-8'), 'UTF-8')) {
            return $toParty(['party_id' => $party->id]);
        }
        if ($party !== null) {
            $to = WorkChoice::dative($party->name);

            return array_merge($d, ['ask_party_id' => $party->id,
                'question' => 'Bu para ' . $to . ' ' . (preg_match('/a$/u', $to) ? 'mı' : 'mi') . ' gitti, yoksa ayrı gider mi? *evet* ya da *gider* yaz.']);
        }
        if ((float) ($d['amount'] ?? 0) < self::UNNAMED_PAYEE_PARTY_FROM) {
            return array_merge($d, ['question' => null]);
        }

        return $toParty(['party_name' => mb_convert_case($label, MB_CASE_TITLE, 'UTF-8')]);
    }

    /**
     * Yalnız para / çek verildi ama AI "anlaşmadan iş yapıldı" seçti (eval 30.10 Sonnet: "Sıva işçiliğine 50 bin ödedim" → "200 m² yapıldı,
     * peşin ödendi") → o anlaşmanın carisine ÖDEME; hangi anlaşmaya sayılacağını "Hangisi için?" sorar. Para vermek iş yapıldı demek değil.
     */
    public static function moneyOnlyDelivery(array $d): array
    {
        // Çek geçiyorsa da para demektir (31.10 Alim Tok: "Yapı Marketten 200 bin çek aldım" teslim sanıldı, "anlaşma bulamadım").
        if (($d['kind'] ?? null) !== self::KIND_AGREEMENT_DELIVERY || (empty($d['money_only']) && empty($d['checks']))) {
            return $d;
        }
        $lines = (array) ($d['delivery_lines'] ?? []);
        $ids = array_filter(array_merge(array_column($lines, 'agreement_item_id'), (array) ($d['delivery_candidates'] ?? [])));
        $items = \App\Models\AgreementItem::with('agreement')->whereIn('id', $ids)->get();
        $partyIds = $items->pluck('agreement.party_id')->unique()->values();
        $partyId = $partyIds->count() === 1 ? $partyIds->first() : ($d['party_id'] ?? null);
        $amount = (float) ($d['amount'] ?? 0) ?: (float) array_sum(array_column($lines, 'amount'));
        // Satış anlaşmasının carisinden gelen para tahsilattır (müteahhitte alış anlaşmasına giden para ödeme — 30.10).
        $directions = $items->pluck('agreement.direction')->unique();
        if ($directions->isEmpty() && $partyId) {
            $directions = \App\Models\Agreement::where('party_id', $partyId)->where('status', \App\Models\Agreement::STATUS_OPEN)->pluck('direction')->unique();
        }
        $direction = $directions->count() === 1 ? $directions->first() : \App\Support\Features::agreementDefaultDirection();
        $kind = $direction === \App\Models\Agreement::DIRECTION_SALE ? self::KIND_COLLECTION : self::KIND_PAYMENT;

        return array_merge($d, ['kind' => $kind, 'party_id' => $partyId,
            'amount' => $amount, 'delivery_lines' => [], 'delivery_candidates' => [], 'work_status' => null, 'work_status_known' => false,
            'question' => null, 'is_new_entry' => $d['is_new_entry'] ?? true]);
    }

    /**
     * Anlaşmalı cariye yalnız para / çek verildi ama AI "iş yapıldı, alış" seçti (eval 30.10 Sonnet: "Ali ustaya 3 çek verdim" → alış)
     * → ödeme; "Hangisi için?" anlaşmayı sorar. Anlaşması olmayan cariye dokunulmaz.
     */
    public static function moneyOnlyPurchase(array $d): array
    {
        if (($d['kind'] ?? null) !== self::KIND_PURCHASE || empty($d['money_only']) || ($d['paid'] ?? null) === false
            || empty($d['party_id']) || (float) ($d['amount'] ?? 0) <= 0) {
            return $d;
        }
        $payment = array_merge($d, ['kind' => self::KIND_PAYMENT, 'paid' => null, 'work_status' => null, 'work_status_known' => null,
            'question' => null, 'category_id' => null, 'category_name' => null]);

        return PaymentAgreementChoice::applies($payment) ? $payment : $d;
    }

    /**
     * "Demirci Hasan'a yarın 40 bin vereceğim" ve ona zaten en az bu kadar borcumuz kayıtlı → yeni borç DEĞİL (borç iki kez yazılırdı,
     * eval 30.10): ödeme günü hatırlatması. Kayıtlı borç yetmiyorsa null — eski akış (borç kaydı) sürer.
     *
     * @return array{0: array, 1: string}|null [hatırlatma taslağı, kullanıcıya not]
     */
    public static function futurePaymentReminder(array $d): ?array
    {
        if (($d['kind'] ?? null) !== self::KIND_DEBT_NOTE || ($d['debt_side'] ?? null) !== 'payable' || empty($d['future_payment'])
            || empty($d['party_id']) || ($amount = (float) ($d['amount'] ?? 0)) <= 0
            || ! in_array(self::KIND_REMINDER, self::allowedKinds(), true)
            || ($party = \App\Models\Party::find($d['party_id'])) === null) {
            return null;
        }
        $owed = -TurnTrace::statement('ExpenseExtractor::futurePaymentReminder', $party)['balance'];
        if ($owed + 0.01 < $amount) {
            return null;
        }
        $to = WorkChoice::dative($party->name);
        $date = $d['due_date'] ?? null;

        return [[
            'kind' => self::KIND_REMINDER, 'party_id' => $party->id, 'amount' => 0, 'confidence' => 'high', 'is_new_entry' => true,
            'description' => $to . ' ' . \App\Support\Money::format($amount) . ' ₺ ödeme',
            'event_date' => $date, 'event_time' => null, 'notify_time' => null, 'lead_minutes' => null, 'is_alarm' => false, 'repeat' => null,
            'question' => $date ? null : 'Ne zaman hatırlatayım?',
        ], 'ℹ️ ' . $to . ' borcun zaten ' . \App\Support\Money::format($owed) . ' ₺ kayıtlı — yeni borç yazmıyorum. Ödeyince *ödedim* yaz, borçtan düşerim.'];
    }

    /** "Bu para X'e mi gitti?" sorusuna *evet*: aynı tutar o cariye ödeme olur (gider yazılmaz). */
    public static function payToAskedParty(array $d): array
    {
        return array_merge($d, ['kind' => self::KIND_PAYMENT, 'party_id' => (int) $d['ask_party_id'], 'party_name' => null, 'ask_party_id' => null,
            'question' => null, 'unnamed_payee' => false, 'category_id' => null, 'category_name' => null, 'work_status' => null,
            'work_status_known' => false, 'is_new_entry' => false]);
    }

    /** Meslek adının kökü ("Asansörcü" → "asansör") tek bir carinin adında geçiyorsa o cari — AI sormayı unutsa da çift cari açılmasın. */
    private static function tradeParty(string $label): ?\App\Models\Party
    {
        $fold = fn (string $t) => strtr(mb_strtolower(strtr($t, ['İ' => 'i', 'I' => 'ı']), 'UTF-8'), ['ı' => 'i', 'ğ' => 'g', 'ü' => 'u', 'ş' => 's', 'ö' => 'o', 'ç' => 'c']);
        $stem = preg_replace('/c[iu]$/u', '', $fold(trim($label)));
        if (mb_strlen($stem) < 4) {
            return null;
        }
        $hits = \App\Models\Party::query()
            // Deneme seti (ExpenseContext::$only): yalnız denemenin carileri — canlıda null.
            ->when(ExpenseContext::$only !== null, fn ($q) => $q->whereIn('id', ExpenseContext::$only['parties'] ?? []))
            ->get(['id', 'name'])->filter(fn ($p) => str_contains($fold((string) $p->name), $stem));

        return $hits->count() === 1 ? $hits->first() : null;
    }

    /** @return list<string> sınıftaki tüm KIND_ sabitleri */
    public static function knownKinds(): array
    {
        static $kinds = null;

        return $kinds ??= array_values(array_filter((new \ReflectionClass(self::class))->getConstants(),
            fn ($v, $k) => str_starts_with($k, 'KIND_') && is_string($v), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * AI'ın verdiği proje / cari / kategori numarası gerçekten var mı (review H): yoksa boşaltılır — kayıtta
     * yabancı anahtar hatası ve cevapsız kalan mesaj olmasın; boşalan alan normal akışta sorulur.
     */
    public static function dropUnknownIds(array $d): array
    {
        foreach ([['project_id', \App\Models\Project::class], ['party_id', \App\Models\Party::class],
            ['category_id', \App\Models\ExpenseCategory::class]] as [$field, $model]) {
            if (! empty($d[$field]) && ! TurnTrace::read('ExpenseExtractor::dropUnknownIds', fn () => $model::whereKey($d[$field])->exists(), [$field => $d[$field]])) {
                Log::warning('AI olmayan kayıt numarası verdi', [$field => $d[$field]]);
                $d[$field] = null;
            }
        }

        return $d;
    }

    private function normalizeRaw(array $input): array
    {
        // Hiç tanınmayan tür (AI uydurdu / boş) gidere DÜŞMEZ → yönlendirme (review F). Bilinen ama bu firmada kapalı
        // tür eskisi gibi gidere iner, fitToModules uygun yola çevirir.
        $raw = $input['kind'] ?? null;
        if (! in_array($raw, self::knownKinds(), true)) {
            Log::warning('AI tanınmayan tür döndürdü', ['kind' => $raw]);
            $input = ['kind' => self::KIND_HELP, 'reply' => null, 'amount' => 0, 'description' => '', 'paid' => null, 'confidence' => 'low'];
            $raw = self::KIND_HELP;
        }
        $kind = in_array($raw, self::allowedKinds(), true) ? $raw : self::KIND_EXPENSE;

        $items = [];
        $tradeItems = in_array($kind, [self::KIND_TRADE_SALE, self::KIND_TRADE_PURCHASE, self::KIND_PRODUCT_ADD, self::KIND_PRODUCTION], true);
        foreach ((array) ($input['items'] ?? []) as $item) {
            $amount = (float) ($item['amount'] ?? 0);
            if ($tradeItems) {
                // Ürünlü kalem: tutar boş olabilir (karttaki fiyat) — TradeDraft::route hesaplar.
                $items[] = [
                    'description' => trim((string) ($item['description'] ?? '')),
                    'amount' => $amount > 0 ? $amount : null,
                    'product_id' => ! empty($item['product_id']) ? (int) $item['product_id'] : null,
                    'quantity' => isset($item['quantity']) ? (float) $item['quantity'] : null,
                    'unit_price' => isset($item['unit_price']) ? (float) $item['unit_price'] : null,
                    'unit' => is_string($item['unit'] ?? null) && trim($item['unit']) !== '' ? mb_strtolower(trim($item['unit'])) : null,
                ];
            } elseif ($amount > 0) {
                $items[] = ['description' => trim((string) ($item['description'] ?? '')), 'amount' => $amount];
            }
        }
        $stockKind = in_array($kind, [self::KIND_STOCK_COUNT, self::KIND_STOCK_QUERY, self::KIND_STOCK_SETTING, self::KIND_PRODUCT_RENAME], true);

        $paymentType = $input['payment_type'] ?? null;

        return Understanding::normalize($input) + [
            'kind' => $kind,
            'items' => $kind === self::KIND_SALE || $tradeItems ? $items : [],
            'product_id' => $stockKind && ! empty($input['product_id']) ? (int) $input['product_id'] : null,
            'counted_quantity' => $kind === self::KIND_STOCK_COUNT && isset($input['counted_quantity']) ? (float) $input['counted_quantity'] : null,
            'is_service' => in_array($kind, [self::KIND_PURCHASE, self::KIND_EXPENSE, self::KIND_PAYMENT], true) && is_bool($input['is_service'] ?? null) ? $input['is_service'] : null,
            'goods_name' => self::tradeEnabled() && in_array($kind, [self::KIND_PURCHASE, self::KIND_EXPENSE, self::KIND_PAYMENT], true)
                && trim((string) ($input['goods_name'] ?? '')) !== '' ? mb_substr(trim((string) $input['goods_name']), 0, 80) : null,
            'recurring_frequency' => $kind === self::KIND_RECURRING_EXPENSE && in_array($input['recurring_frequency'] ?? null, ['daily', 'weekly', 'monthly'], true) ? $input['recurring_frequency'] : null,
            'recurring_day' => $kind === self::KIND_RECURRING_EXPENSE && (int) ($input['recurring_day'] ?? 0) >= 1 && (int) $input['recurring_day'] <= 31 ? (int) $input['recurring_day'] : null,
            'recurring_start' => $kind === self::KIND_RECURRING_EXPENSE ? self::validDate($input['recurring_start'] ?? null) : null,
            'recurring_time' => $kind === self::KIND_RECURRING_EXPENSE && is_string($input['recurring_time'] ?? null)
                && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $input['recurring_time']) ? $input['recurring_time'] : null,
            'stock_items' => in_array($kind, [self::KIND_STOCK_COUNT, self::KIND_STOCK_SETTING, self::KIND_PRODUCT_ADD], true)
                ? StockCard::sanitize($input['stock_items'] ?? []) : [],
            'daily_usage' => in_array($kind, [self::KIND_STOCK_SETTING, self::KIND_PRODUCT_ADD], true) && isset($input['daily_usage']) ? (float) $input['daily_usage'] : null,
            'reorder_level' => in_array($kind, [self::KIND_STOCK_SETTING, self::KIND_PRODUCT_ADD], true) && isset($input['reorder_level']) ? (float) $input['reorder_level'] : null,
            'purchase_price' => $kind === self::KIND_STOCK_SETTING && isset($input['purchase_price']) ? (float) $input['purchase_price'] : null,
            // Ad değiştirmede product_id (eski kart) + product_name (YENİ ad) birlikte gelir.
            'product_name' => $stockKind && ($kind === self::KIND_PRODUCT_RENAME || empty($input['product_id'])) && is_string($input['product_name'] ?? null) && trim($input['product_name']) !== '' ? trim($input['product_name']) : null,
            'unit' => $stockKind && is_string($input['unit'] ?? null) && trim($input['unit']) !== '' ? mb_strtolower(trim($input['unit'])) : null,
            'cash_amount' => $kind === self::KIND_TRADE_SALE && isset($input['cash_amount']) ? (float) $input['cash_amount'] : null,
            'card_amount' => $kind === self::KIND_TRADE_SALE && isset($input['card_amount']) ? (float) $input['card_amount'] : null,
            'discount' => $kind === self::KIND_TRADE_SALE && isset($input['discount']) && (float) $input['discount'] > 0 ? round((float) $input['discount'], 2) : null,
            'is_staff' => in_array($kind, [self::KIND_PAYMENT, self::KIND_SALARY], true) && ! empty($input['is_staff']),
            // Adsız usta: AI türü "ödeme" seçse de işaret kabul edilir — kodun akışı türden bağımsız (eval 30.10, Sonnet).
            'unnamed_payee' => in_array($kind, [self::KIND_EXPENSE, self::KIND_PAYMENT], true) && ! empty($input['unnamed_payee']),
            'payee_label' => in_array($kind, [self::KIND_EXPENSE, self::KIND_PAYMENT], true) && ! empty($input['unnamed_payee']) && is_string($input['payee_label'] ?? null)
                ? mb_substr(trim($input['payee_label']), 0, 60) : null,
            'payee_party_id' => in_array($kind, [self::KIND_EXPENSE, self::KIND_PAYMENT], true) && ! empty($input['unnamed_payee']) && ! empty($input['payee_party_id'])
                ? (int) $input['payee_party_id'] : null,
            'money_only' => ! empty($input['money_only']),
            'future_payment' => $kind === self::KIND_DEBT_NOTE && ! empty($input['future_payment']),
            'memory_kind' => $kind === self::KIND_REMEMBER && is_string($input['memory_kind'] ?? null) ? $input['memory_kind'] : null,
            'memory_subject' => in_array($kind, [self::KIND_REMEMBER, self::KIND_FORGET], true) && is_string($input['memory_subject'] ?? null)
                ? mb_substr(trim($input['memory_subject']), 0, 120) : null,
            'memory_fact' => $kind === self::KIND_REMEMBER && is_string($input['memory_fact'] ?? null) ? mb_substr(trim($input['memory_fact']), 0, 500) : null,
            'salary_amount' => $kind === self::KIND_EMPLOYEE_SETTING && (float) ($input['salary_amount'] ?? 0) > 0 ? round((float) $input['salary_amount'], 2) : null,
            'salary_deduction' => $kind === self::KIND_SALARY && ! empty($input['salary_deduction']),
            'salary_day' => $kind === self::KIND_EMPLOYEE_SETTING && (int) ($input['salary_day'] ?? 0) >= 1 && (int) $input['salary_day'] <= 31 ? (int) $input['salary_day'] : null,
            'first_salary' => $kind === self::KIND_EMPLOYEE_SETTING && in_array($input['first_salary'] ?? null, ['skip', 'partial', 'full'], true)
                ? $input['first_salary'] : null,
            'first_salary_amount' => $kind === self::KIND_EMPLOYEE_SETTING && ($input['first_salary'] ?? null) === 'partial'
                && (float) ($input['first_salary_amount'] ?? 0) > 0 ? round((float) $input['first_salary_amount'], 2) : null,
            'month' => in_array($kind, [self::KIND_MONTH_RESULT, self::KIND_SALARY, self::KIND_PAYMENT], true) && is_string($input['month'] ?? null) && preg_match('/^\d{4}-\d{2}$/', $input['month']) ? $input['month'] : null,
            'totals_side' => $kind === self::KIND_TOTALS_QUERY
                ? (in_array($input['totals_side'] ?? null, ['receivable', 'payable'], true) ? $input['totals_side'] : 'both')
                : null,
            'date_from' => in_array($kind, [self::KIND_STATEMENT, self::KIND_EXPENSE_SUMMARY, self::KIND_AGENDA, self::KIND_MONTH_RESULT], true) ? self::validDate($input['date_from'] ?? null) : null,
            'date_to' => in_array($kind, [self::KIND_STATEMENT, self::KIND_EXPENSE_SUMMARY, self::KIND_AGENDA, self::KIND_MONTH_RESULT], true) ? self::validDate($input['date_to'] ?? null) : null,
            'payment_type' => in_array($paymentType, ['cash', 'bank_transfer', 'eft', 'other'], true) ? $paymentType : null,
            'amount' => isset($input['amount']) ? (float) $input['amount'] : 0.0,
            'date' => $input['date'] ?? now()->format('Y-m-d'),
            // Ödeme tarihi: gider, satış ve alacak/borç kaydında (diğer türlerde anlamsız).
            'due_date' => in_array($kind, [self::KIND_EXPENSE, self::KIND_SALE, self::KIND_DEBT_NOTE, self::KIND_PURCHASE], true)
                ? self::validDate($input['due_date'] ?? null) : null,
            'description' => (string) ($input['description'] ?? ''),
            // Projesiz kurulum: AI proje uydurup yeni proje açtırmasın.
            'project_id' => \App\Support\Features::places() && isset($input['project_id']) ? (int) $input['project_id'] : null,
            'project_name' => \App\Support\Features::places() && ! empty($input['project_name']) ? trim((string) $input['project_name']) : null,
            'party_id' => isset($input['party_id']) ? (int) $input['party_id'] : null,
            'party_name' => ! empty($input['party_name']) ? trim((string) $input['party_name']) : null,
            // Stoklu satış / alış da (31.10: "Mehmet Kaya 50 çuval un 850" — iki yönlü malda işaret burada siliniyordu, hiç sorulmuyordu).
            'direction_unclear' => in_array($kind, [self::KIND_SALE, self::KIND_PURCHASE, self::KIND_TRADE_SALE, self::KIND_TRADE_PURCHASE], true)
                && \App\Support\Features::supplierSide()
                && ! empty($input['direction_unclear']),
            'debt_repayment' => $kind === self::KIND_PAYMENT && ! empty($input['debt_repayment']),
            // Banka masrafı yalnız parayı BİZ gönderdiysek bizim gider (bize gelen dekontta masrafı gönderen öder — Fuat→Ferhat).
            'bank_fee' => $kind === self::KIND_PAYMENT && (float) ($input['bank_fee'] ?? 0) > 0
                ? round((float) $input['bank_fee'], 2) : null,
            'seller_name' => is_string($input['seller_name'] ?? null) && trim($input['seller_name']) !== '' ? trim($input['seller_name']) : null,
            'party_said' => is_string($input['party_said'] ?? null) && trim($input['party_said']) !== '' ? trim($input['party_said']) : null,
            'category_id' => isset($input['category_id']) ? (int) $input['category_id'] : null,
            'category_name' => ! empty($input['category_name']) ? trim((string) $input['category_name']) : null,
            // null = belirtilmedi → varsayılan kontrolcüde (carili: ödenmedi, carisiz: ödendi).
            // Kişiye satış, para alındığı söylenmedi → veresiye (kuralda zaten böyle; AI önceki kaydın "ödendi"sini taşıdı — Çiftlik 22.10).
            'paid' => $kind === self::KIND_TRADE_SALE && (! empty($input['party_id']) || ! empty($input['party_name']))
                && ($input['sale_paid_said'] ?? null) === false ? false : (isset($input['paid']) ? (bool) $input['paid'] : null),
            'confidence' => in_array($input['confidence'] ?? 'high', ['high', 'low'], true) ? ($input['confidence'] ?? 'high') : 'high',
            'question' => ! empty($input['question']) ? (string) $input['question'] : null,
            'is_new_entry' => (bool) ($input['is_new_entry'] ?? false),
            'forward_to_party' => $kind === self::KIND_STATEMENT && ! empty($input['forward_to_party']),
            'event_date' => $kind === self::KIND_REMINDER ? self::validDate($input['event_date'] ?? null) : null,
            'event_time' => $kind === self::KIND_REMINDER && is_string($input['event_time'] ?? null)
                && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $input['event_time']) ? $input['event_time'] : null,
            'lead_minutes' => $kind === self::KIND_REMINDER && ! empty($input['lead_minutes']) ? max(1, (int) $input['lead_minutes']) : null,
            'is_alarm' => $kind === self::KIND_REMINDER && ! empty($input['is_alarm']),
            'notify_time' => $kind === self::KIND_REMINDER && is_string($input['notify_time'] ?? null)
                && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $input['notify_time']) ? $input['notify_time'] : null,
            'updates_reminder_id' => $kind === self::KIND_REMINDER && ! empty($input['updates_reminder_id']) ? (int) $input['updates_reminder_id'] : null,
            'repeat' => $kind === self::KIND_REMINDER && in_array($input['repeat'] ?? null, ['daily', 'weekly', 'monthly', 'yearly'], true) ? $input['repeat'] : null,
            'settles_expense_id' => $kind === self::KIND_EXPENSE && ! empty($input['settles_expense_id']) ? (int) $input['settles_expense_id'] : null,
            'payment_purpose' => match (true) {
                $kind === self::KIND_PAYMENT && in_array($input['payment_purpose'] ?? null, ['advance', 'loan', 'on_behalf'], true) => $input['payment_purpose'],
                // Müşteri avansı: para alındı, mal sonra verilecek (Hıdır/Zülfikar, Erkan 13 Ekim).
                $kind === self::KIND_COLLECTION && ($input['payment_purpose'] ?? null) === 'advance' => 'advance',
                default => null,
            },
            // Yön belirsizse tahmin yok — kullanıcıya "kim kime borçlu?" sorulur.
            'debt_side' => $kind === self::KIND_DEBT_NOTE
                ? (in_array($input['debt_side'] ?? null, ['receivable', 'payable'], true) ? $input['debt_side'] : 'unclear')
                : null,
            'reply' => $kind === self::KIND_HELP && ! empty($input['reply']) ? trim((string) $input['reply']) : null,
        ] + match ($kind) {
            self::KIND_AGREEMENT => AgreementDraft::sanitize($input),
            self::KIND_AGREEMENT_DELIVERY => AgreementDeliveryDraft::sanitize($input),
            self::KIND_AGREEMENT_QUERY => ['query_item_ids' => array_values(array_map('intval', array_filter((array) ($input['query_item_ids'] ?? []), 'is_numeric')))],
            default => [],
        };
    }
}
