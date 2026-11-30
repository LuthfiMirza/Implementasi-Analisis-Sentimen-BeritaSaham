<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trades', function (Blueprint $table) {
            $table->decimal('honest_exit_price', 12, 2)->nullable()->after('exit_price');
            $table->dateTime('honest_exit_at')->nullable()->after('honest_exit_price');
            $table->string('honest_result', 30)->nullable()->after('honest_exit_at');
            $table->decimal('honest_pnl_percent', 8, 3)->nullable()->after('honest_result');
            $table->decimal('honest_pnl_percent_net', 8, 3)->nullable()->after('honest_pnl_percent');
            $table->decimal('honest_fee_pct', 5, 3)->nullable()->after('honest_pnl_percent_net');
            $table->string('honest_method', 60)->nullable()->after('honest_fee_pct');
            $table->string('honest_note', 255)->nullable()->after('honest_method');
            $table->dateTime('honest_computed_at')->nullable()->after('honest_note');

            $table->index('honest_method', 'trades_honest_method_idx');
        });
    }

    public function down(): void
    {
        Schema::table('trades', function (Blueprint $table) {
            $table->dropIndex('trades_honest_method_idx');
            $table->dropColumn([
                'honest_exit_price',
                'honest_exit_at',
                'honest_result',
                'honest_pnl_percent',
                'honest_pnl_percent_net',
                'honest_fee_pct',
                'honest_method',
                'honest_note',
                'honest_computed_at',
            ]);
        });
    }
};
