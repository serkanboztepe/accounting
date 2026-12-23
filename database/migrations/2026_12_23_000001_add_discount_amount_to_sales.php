<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Satışta toplama indirim (kullanıcı 23.12, Boztepe Ticaret: "500 ₺ indirim yaptım"). Ürün satırları aynen kalır; satış toplamı
 * (ve müşterinin borcu) = kalemler + ürünsüz tutar − indirim. Yeni tablo yok, kolon; eski satışlarda boş → hiçbir rakam değişmez.
 * MySQL'de DDL geri alınmaz → hasColumn ile tekrar çalışabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sales', 'discount_amount')) {
            Schema::table('sales', fn (Blueprint $table) => $table->decimal('discount_amount', 15, 2)->nullable()->after('manual_amount'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sales', 'discount_amount')) {
            Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('discount_amount'));
        }
    }
};
