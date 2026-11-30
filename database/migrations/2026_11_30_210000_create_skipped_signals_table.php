<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skipped_signals', function (Blueprint $table) {
            $table->id();
            $table->string('ticker', 16);
            $table->string('strategy_label', 32);
            $table->date('trigger_date')->nullable();
            $table->date('entry_date');
            $table->decimal('entry_price', 12, 2);
            $table->string('signal_type', 32)->nullable();
            $table->string('reason', 32); // blacklist|max_concurrent|grade_c|stock_missing|other
            $table->text('detail')->nullable();
            $table->timestamps();

            $table->unique(['ticker', 'strategy_label', 'entry_date', 'reason'], 'skipped_signals_unique');
            $table->index(['strategy_label', 'entry_date'], 'skipped_signals_strategy_entry_idx');
            $table->index('reason', 'skipped_signals_reason_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('skipped_signals');
    }
};
