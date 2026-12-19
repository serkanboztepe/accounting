<?php

/*
 * Resmi tatiller — çek ödeme günü (CheckReminders::payDate): vade hafta sonuna ya da tatile düşerse sonraki ilk iş günü.
 *
 * Sabit günler (1 Ocak, 23 Nisan, 1 Mayıs, 19 Mayıs, 15 Temmuz, 30 Ağustos, 29 Ekim) her yıl kendiliğinden sayılır — buraya yazılmaz.
 * Dini bayramlar ay takvimine göre kayar: yıl yıl, Diyanet takviminden, kullanıcı onayıyla eklenir (her Ekim bir sonraki yıl).
 * Arife yarım gündür (bankalar öğlene kadar açık) — tatil sayılmaz, o gün ödenir (kullanıcı kararı 19.12.2026).
 */
return [
    'fixed' => ['01-01', '04-23', '05-01', '05-19', '07-15', '08-30', '10-29'],

    'religious' => [
        // 2027 — kullanıcı onayı 19.12.2026 (Diyanet takvimi: Ramazan 9–11 Mart, Kurban 16–19 Mayıs)
        2027 => ['2027-03-09', '2027-03-10', '2027-03-11', '2027-05-16', '2027-05-17', '2027-05-18', '2027-05-19'],
    ],
];
