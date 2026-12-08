<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SC1: kolom fundamental tambahan, sumber, tanggal laporan keuangan, mata uang laporan, dan penanda anomali.
 * Hanya menambah kolom nullable; tidak mengubah atau menghapus kolom lama.
 */
return new class extends Migration
{
    public function up(): void
    {
        $toAdd = [
            // Terpisah dari `sector` lama yang dipakai penilaian relevansi berita.
            'screener_sector' => fn (Blueprint $table) => $table->string('screener_sector', 60)->nullable()->after('sector'),
            'roa' => fn (Blueprint $table) => $table->float('roa')->nullable()->after('roe'),
            'npm' => fn (Blueprint $table) => $table->float('npm')->nullable()->after('der'),
            'fundamentals_source' => fn (Blueprint $table) => $table->string('fundamentals_source', 40)->nullable()->after('fundamentals_updated_at'),
            'financial_report_date' => fn (Blueprint $table) => $table->date('financial_report_date')->nullable()->after('fundamentals_source'),
            'financial_currency' => fn (Blueprint $table) => $table->string('financial_currency', 8)->nullable()->after('financial_report_date'),
            'fundamentals_fx_rate' => fn (Blueprint $table) => $table->float('fundamentals_fx_rate')->nullable()->after('financial_currency'),
            'fundamentals_flags' => fn (Blueprint $table) => $table->text('fundamentals_flags')->nullable()->after('fundamentals_fx_rate'),
        ];

        foreach ($toAdd as $column => $adder) {
            if (! Schema::hasColumn('stocks', $column)) {
                Schema::table('stocks', function (Blueprint $table) use ($adder) {
                    $adder($table);
                });
            }
        }
    }

    public function down(): void
    {
        // Sengaja kosong: aturan SC1 hanya menambah (tidak ada penghapusan kolom).
    }
};
