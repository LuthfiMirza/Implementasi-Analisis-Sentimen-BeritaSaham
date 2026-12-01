<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tanda manual user di chart (beli/jual/catatan) per saham, untuk mempelajari pola yang user
        // lihat sendiri. Bukan trade: tidak menyentuh tabel trades.
        Schema::create('chart_annotations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('stock_code', 12);
            $table->string('kind', 10); // buy | sell | note
            $table->string('timeframe', 4); // 5m | 15m | 1h | 1d | 1w (saat ditandai)
            $table->date('bar_date');
            $table->dateTime('bar_time')->nullable(); // jam bar WIB untuk timeframe intraday
            $table->decimal('price', 14, 2);
            $table->string('note', 255)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'stock_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chart_annotations');
    }
};
