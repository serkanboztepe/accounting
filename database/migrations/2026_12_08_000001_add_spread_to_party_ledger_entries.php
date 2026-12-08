<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Toplu ödeme (kullanıcı 08.12): "Ödeme Yaptım / Aldım"da "Hepsi — en eski borçtan" seçilen ödeme tek satır kalır,
 * anlaşmalara en eski borçtan başlayarak GÖSTERİMDE dağıtılır (AgreementBalances::spread). Yeni tablo yok, kolon.
 * Eski kayıtlar false — davranışları değişmez. MySQL'de DDL geri alınmaz → hasColumn ile tekrar çalışabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('party_ledger_entries', 'spread')) {
            Schema::table('party_ledger_entries', fn (Blueprint $table) => $table->boolean('spread')->default(false)->after('agreement_id'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('party_ledger_entries', 'spread')) {
            Schema::table('party_ledger_entries', fn (Blueprint $table) => $table->dropColumn('spread'));
        }
    }
};
