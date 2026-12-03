<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Yapılacaklar + hatırlatma birleşik (kullanıcı kararı 03.12): yeni tablo yok, kolon.
 *  - reminders.tracked: "bitti" denene kadar takip edilir (WhatsApp'tan bundan sonra kurulanlar). Eski kayıtlar false kalır — davranışları değişmez.
 *  - reminders.pending_on: günü gelmiş ama "bitti" denmemiş olayın günü → sabah listesinde "Bekleyenler" (7 gün).
 *  - reminders.done_at: son "bitti" anı.
 * MySQL'de DDL geri alınmaz → her adım hasColumn ile tekrar çalışabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'tracked' => fn (Blueprint $t) => $t->boolean('tracked')->default(false)->after('status'),
            'pending_on' => fn (Blueprint $t) => $t->date('pending_on')->nullable()->after('tracked'),
            'done_at' => fn (Blueprint $t) => $t->timestamp('done_at')->nullable()->after('pending_on'),
        ] as $column => $add) {
            if (! Schema::hasColumn('reminders', $column)) {
                Schema::table('reminders', fn (Blueprint $table) => $add($table));
            }
        }
    }

    public function down(): void
    {
        Schema::table('reminders', fn (Blueprint $t) => $t->dropColumn(['tracked', 'pending_on', 'done_at']));
    }
};
