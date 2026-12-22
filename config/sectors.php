<?php

/**
 * İşletme türü (sektör) — asistanın karşısındakinin işini bilmesi için (plan once-anla-sonra-kaydet.md, Faz D).
 * Paketten (modül seti, hub_firms.settings.profile) AYRI: Taner'in paketi alacak-verecek, işi inşaat.
 * Hub → firma → Modüller penceresinde seçilir; yeni sektör buraya eklenir (anahtar İngilizce, ad Türkçe).
 * `knowledge`: asistanın bağlamına giren kısa iş bilgisi — kayıt türünü doğru anlaması için, kural değil.
 */
return [
    'construction' => [
        'label' => 'İnşaat / müteahhit',
        'knowledge' => 'Daire/konut inşaatı yapar. Ustalar (sıva, boya, elektrik, kaba inşaat) iş bitince ya da hakedişle ödenir; '
            . 'işten önce verilen para avanstır. "Bağlantı" = fiyatı sabitlenmiş, peşin ödenen mal alımı (beton, demir); mal geldikçe düşer. '
            . 'Asansör, kapı, pencere, dolap gibi işler önce satın alınır, sonra gelir/takılır — ödeme teslim demek değildir. '
            . 'Ödemeler sık sık vadeli çekle yapılır; çek teslimi kanıtlamaz. Hatır çeki = birinin kendi çekini bize vermesi, karşılığı ona borçtur. '
            . 'Daire karşılığı iş/mal (takas) olabilir. Kepçe, kamyon, vinç, beton pompası gibi iş makineleri çoğunlukla DIŞARIDAN tutulur: '
            . '"Hasan bugün 7 saat kepçe çalıştı, saati 2000" = Hasan\'ın kepçesi bizim şantiyede çalıştı → alış (Hasan\'a borçlanırız).',
    ],
    'architecture' => [
        'label' => 'Mimarlık / mühendislik',
        'knowledge' => 'Müşteriye proje çizimi, ruhsat, EKB, kat irtifakı gibi hizmetler satar (satış); işten önce kapora alır, teslimde kalanını. '
            . 'Giderleri yakıt, ofis, harç ve dışarıya yaptırılan işlerdir.',
    ],
    'bakery' => [
        'label' => 'Fırın / pastane',
        'knowledge' => 'Şubeler her akşam kasa girer: nakit + pos = o günün peşin satışı. Un, yağ, susam gibi hammadde tedarikçiden alınır '
            . '(çoğu veresiye, sonra ödenir). Personele maaş ve avans verilir.',
    ],
    'excavation' => [
        'label' => 'Hafriyat / iş makinesi',
        'knowledge' => 'Kepçe, ekskavatör ve kamyonla MÜŞTERİNİN şantiyesinde hafriyat (kazı, toprak çıkarma/taşıma, döküm) ve saatlik '
            . 'kepçe işi yapar; çoğu zaman yapı malzemesi de (tuğla, çimento, kiremit, kum) toptan satar. İşin yönü: "Ali\'den 1300 mikap '
            . 'hafriyat aldım, mikabı 130" / "Ali\'nin şantiyesinden 50 sefer toprak çıkardık" = Ali\'nin toprağını BİZ kaldırdık, Ali\'ye İŞ '
            . 'YAPTIK → satış (hizmet), Ali bize borçlanır; "Ali\'ye 4 saat kepçe çalıştı" da satış. Hafriyat, kepçe saati, sefer, nakliye '
            . 'HİZMETTİR, stoğa girmez. Gerçek alış: tedarikçiden/fabrikadan malzeme (tuğla, çimento, kum, mıcır), mazot, yedek parça; '
            . 'operatör ve şoföre maaş/yevmiye. "Mikap", "mükap", "mikab" = metreküp (m³).',
    ],
    'hardware' => [
        'label' => 'Nalbur / yapı market',
        'knowledge' => 'Ürünlü alış-satış yapar; müşteriye veresiye satar ve tahsilat yapar; toptancıdan mal alır.',
    ],
    'trade' => [
        'label' => 'Toptan / perakende ticaret',
        'knowledge' => 'Mal alıp satar: toptancıdan, fabrikadan ya da üreticiden alır (çoğu veresiye, sonra öder); hem toptan (bayiye, büyük '
            . 'müşteriye) hem perakende satar, müşteriye veresiye verir ve tahsilat yapar. "Ahmet\'e 20 çuval verdim" = satış (Ahmet borçlanır); '
            . '"fabrikadan 10 ton geldi" = alış. Malla ödeme (takas) olabilir: "parasını ürünle ödedi, hesabından düş". Nakliye, şoför, dükkân '
            . 'kirası gider. Ne sattığı işletme notunda yazar.',
    ],
    'tyre_shop' => [
        'label' => 'Lastikçi / oto servis',
        'knowledge' => 'Lastik satar, montaj-balans hizmeti verir; veresiye müşterisi olur; toptancıdan lastik alır.',
    ],
    'farm' => [
        'label' => 'Çiftçi / tarım / hayvancılık',
        'knowledge' => 'Tarla (ekim, gübre, ilaç, mazot, hasat) ya da hayvan (yem, saman, süt, peynir) işiyle uğraşır; ürünle takas yaygındır '
            . '("peynir verdim, hesaptan düşülecek"); tüccara/kooperatife ürün satar, parası sonra gelebilir; çoban/işçiye yevmiye ya da maaş öder.',
    ],
    'village_produce' => [
        'label' => 'Köy ürünleri satışı',
        'knowledge' => 'Bal, ceviz, peynir, tereyağı gibi köy ürünlerini toplayıp satar; üreticiden alır (çoğu zaman sonra öder), müşteriye '
            . 'kargo ya da elden satar, bir kısmı veresiye; ürün henüz teslim edilmediyse alınan para kaporadır.',
    ],
    'photography' => [
        'label' => 'Fotoğrafçı / medya',
        'knowledge' => 'Düğün, nişan, etkinlik çekimi ve video işi yapar; çekimden önce kapora alır, kalanını teslimde; çekim tarihleri '
            . 'önemlidir (hatırlatma); ekipman, baskı/albüm ve yardımcı ödemeleri gideridir.',
    ],
    'other' => [
        'label' => 'Diğer',
        'knowledge' => null,
    ],
];
