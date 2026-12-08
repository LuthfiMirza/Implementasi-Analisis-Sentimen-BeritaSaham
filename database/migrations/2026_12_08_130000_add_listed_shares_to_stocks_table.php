<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SC0: simpan jumlah saham beredar (dari idx_daily_summaries.listed_shares) di master stocks.
 * Hanya menambah kolom nullable; tidak mengubah atau menghapus apa pun.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('stocks', 'listed_shares')) {
            return;
        }

        Schema::table('stocks', function (Blueprint $table) {
            $table->unsignedBigInteger('listed_shares')->nullable()->after('is_active');
        });
    }

    public function down(): void
    {
        // Sengaja kosong: SC0 hanya menambah (tidak ada operasi penghapusan kolom).
    }
};
