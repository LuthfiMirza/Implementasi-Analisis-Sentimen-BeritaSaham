<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trades', function (Blueprint $table) {
            // Fase DP: tabel trades mencampur 3 jenis baris -- simulasi backtest, sinyal forward
            // (paper, modal tetap Rp10 jt/trade) dan transaksi riil di broker. Sebelumnya trade
            // riil cuma bisa dikenali dari isi notes; kolom eksplisit ini jadi sumber kebenaran
            // untuk saldo/pertumbuhan modal riil.
            $table->boolean('is_real')->default(false)->after('strategy_label')
                ->comment('true = benar-benar dieksekusi di broker; false = backtest/paper');
            $table->index(['user_id', 'is_real']);
        });

        // Backfill: trade riil yang sudah ada (audit 30 Nov 2026) -- entry manual via form,
        // BSJP pre-closing match, dan sinyal yang notes-nya ditandai "TRANSAKSI RIIL TERKONFIRMASI".
        DB::table('trades')
            ->where(function ($q) {
                $q->whereIn('strategy_label', ['manual_discretionary', 'bsjp'])
                    ->orWhere('notes', 'like', '%TRANSAKSI RIIL TERKONFIRMASI%');
            })
            ->where(function ($q) {
                $q->whereNull('notes')->orWhere('notes', 'not like', 'SIMULASI%');
            })
            ->update(['is_real' => true]);
    }

    public function down(): void
    {
        Schema::table('trades', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'is_real']);
            $table->dropColumn('is_real');
        });
    }
};
