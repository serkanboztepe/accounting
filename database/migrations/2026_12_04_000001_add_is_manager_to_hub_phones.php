<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Numara başına "Yönetici" işareti (kullanıcı kararı 04.12, Akkuş durdurma): ödeme ve hesap mesajları yalnız yöneticiye — şube /
 * çalışan numarası durdurulan hesapta ödemeden söz etmeyen nötr metin alır. İleride numara başına yetkinin de temeli.
 * Var olan numaralar yönetici başlar (davranış değişmez); kapatmak hub'dan. Merkezde anlamlı; tablo yoksa atlar. Tekrar çalışabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('hub_phones') && ! Schema::hasColumn('hub_phones', 'is_manager')) {
            Schema::table('hub_phones', fn (Blueprint $t) => $t->boolean('is_manager')->default(true)->after('is_active'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('hub_phones', 'is_manager')) {
            Schema::table('hub_phones', fn (Blueprint $t) => $t->dropColumn('is_manager'));
        }
    }
};
