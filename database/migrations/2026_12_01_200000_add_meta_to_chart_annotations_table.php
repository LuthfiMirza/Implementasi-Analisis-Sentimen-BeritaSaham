<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Alat "Posisi Pembelian": simpan TP, SL, batas waktu, dan trailing % di kolom meta (JSON).
        Schema::table('chart_annotations', function (Blueprint $table) {
            $table->json('meta')->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('chart_annotations', function (Blueprint $table) {
            $table->dropColumn('meta');
        });
    }
};
