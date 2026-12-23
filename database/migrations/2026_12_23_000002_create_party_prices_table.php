<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Özel fiyat (23.12 Boztepe Ticaret): "Özalkan'a arpa 16,00" — kişi + ürün + fiyat. Anlaşma değil: miktarı, teslimatı, kapanışı yok.
 * O kişiye satışta ürün seçilince fiyat buradan gelir (panel + WhatsApp). Kişi başına ürün bir kez.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('party_prices')) {
            return;
        }
        Schema::create('party_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('unit_price', 15, 2);
            $table->timestamps();
            $table->unique(['party_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('party_prices');
    }
};
