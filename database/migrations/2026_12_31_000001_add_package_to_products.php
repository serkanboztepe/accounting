<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Ambalaj bilgisi (Yen Yapı 31.12): "1 Palet = 64 Torba" — yalnız bilgi, stok kartın biriminde tutulur. */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('package_unit_id')->nullable()->after('unit_id')->constrained('units')->nullOnDelete();
            $table->decimal('package_quantity', 15, 2)->nullable()->after('package_unit_id');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('package_unit_id');
            $table->dropColumn('package_quantity');
        });
    }
};
