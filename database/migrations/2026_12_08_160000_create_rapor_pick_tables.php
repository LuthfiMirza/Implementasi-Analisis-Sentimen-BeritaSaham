<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SC2: Rapor Akurasi (/rapor).
 * - rapor_pick_logs: catatan pick append-only berantai hash SHA-256 (model menolak update & delete).
 * - rapor_pick_evaluations: tabel terpisah untuk hasil evaluasi 1/3/5/10 hari bursa.
 * Hanya menambah tabel baru; tidak mengubah atau menghapus tabel/kolom yang sudah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rapor_pick_logs')) {
            Schema::create('rapor_pick_logs', function (Blueprint $table) {
                $table->id();
                $table->string('source', 48);
                $table->string('ticker', 16);
                $table->date('signal_date');
                $table->dateTime('recorded_at');
                $table->string('rule_version', 120);
                $table->decimal('reference_price', 18, 4)->nullable();
                $table->string('verification_status', 24); // forward | tidak_terverifikasi
                $table->string('verification_reason', 255)->nullable();
                $table->date('intended_entry_date')->nullable();
                $table->string('source_record_key', 160);
                $table->string('prev_hash', 64);
                $table->string('row_hash', 64)->unique();
                $table->timestamp('created_at')->nullable();

                $table->unique(['source', 'ticker', 'signal_date', 'rule_version'], 'rapor_pick_unique_pick');
                $table->unique('source_record_key', 'rapor_pick_unique_src_key');
                $table->index(['source', 'verification_status', 'signal_date'], 'rapor_pick_src_ver_date_idx');
            });
        }

        if (! Schema::hasTable('rapor_pick_evaluations')) {
            Schema::create('rapor_pick_evaluations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('pick_id')->constrained('rapor_pick_logs')->restrictOnDelete();
                $table->unsignedSmallInteger('horizon_days'); // 1, 3, 5, 10
                $table->string('status', 32); // selesai | menunggu | tidak_terisi | data_hilang
                $table->date('entry_date')->nullable();
                $table->decimal('entry_open', 18, 4)->nullable();
                $table->date('exit_date')->nullable();
                $table->decimal('exit_close', 18, 4)->nullable();
                $table->decimal('gross_return_pct', 12, 4)->nullable();
                $table->decimal('net_return_pct', 12, 4)->nullable();
                $table->decimal('random_net_return_pct', 12, 4)->nullable();
                $table->unsignedSmallInteger('random_pool_size')->nullable();
                $table->decimal('ihsg_return_pct', 12, 4)->nullable();
                $table->string('notes', 255)->nullable();
                $table->dateTime('evaluated_at');
                $table->timestamps();

                $table->unique(['pick_id', 'horizon_days'], 'rapor_eval_unique_pick_horizon');
                $table->index(['horizon_days', 'status'], 'rapor_eval_horizon_status_idx');
            });
        }
    }

    public function down(): void
    {
        // Sengaja kosong: aturan SC2 hanya menambah (tidak ada penghapusan tabel/kolom).
    }
};
