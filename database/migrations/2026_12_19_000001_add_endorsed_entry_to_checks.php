<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Çek ciro (kullanıcı 19.12, Yıldız: Özkan Varlı'dan alınan iki çek Teknolift'e verildi ama listede "elinde" kaldı).
 * Ciro edilen çekin durumu "endorsed"; çeki alan kişiye yazılan ödeme satırı buraya bağlanır (kime, ne zaman bu satırdan okunur).
 * Yeni tablo yok, kolon. MySQL'de DDL geri alınmaz → hasColumn ile tekrar çalışabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('checks', 'endorsed_entry_id')) {
            Schema::table('checks', fn (Blueprint $table) => $table->foreignId('endorsed_entry_id')->nullable()->after('bounce_entry_id')
                ->constrained('party_ledger_entries')->nullOnDelete());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('checks', 'endorsed_entry_id')) {
            Schema::table('checks', fn (Blueprint $table) => $table->dropConstrainedForeignId('endorsed_entry_id'));
        }
    }
};
