<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Trade extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'stock_id', 'ticker', 'direction', 'signal_quality',
        'entry_price', 'entry_zone_low', 'entry_zone_high',
        'stop_loss', 'target_1', 'target_2', 'rr_ratio',
        'lot_size', 'quantity', 'position_value',
        'dss_score', 'dss_status', 'dss_prediction',
        'dss_confidence', 'sentiment_avg', 'indicators_snapshot',
        'status', 'entry_date', 'trade_date', 'exit_date', 'closed_at', 'exit_price',
        'honest_exit_price', 'honest_exit_at', 'honest_result',
        'honest_pnl_percent', 'honest_pnl_percent_net', 'honest_fee_pct',
        'honest_method', 'honest_note', 'honest_computed_at',
        'holding_days', 'result', 'pnl_per_share',
        'pnl_total', 'pnl', 'pnl_percent', 'actual_rr', 'notes', 'strategy_label', 'is_real',
    ];

    protected $casts = [
        'entry_date' => 'date',
        'trade_date' => 'date',
        'exit_date' => 'date',
        'closed_at' => 'datetime',
        'honest_exit_at' => 'datetime',
        'honest_computed_at' => 'datetime',
        'indicators_snapshot' => 'array',
        'entry_price' => 'float',
        'stop_loss' => 'float',
        'target_1' => 'float',
        'target_2' => 'float',
        'exit_price' => 'float',
        'honest_exit_price' => 'float',
        'honest_pnl_percent' => 'float',
        'honest_pnl_percent_net' => 'float',
        'honest_fee_pct' => 'float',
        'pnl_total' => 'float',
        'pnl' => 'float',
        'pnl_percent' => 'float',
        'rr_ratio' => 'float',
        'actual_rr' => 'float',
        'dss_score' => 'float',
        'dss_confidence' => 'float',
        'is_real' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::updated(function (Trade $trade) {
            if ($trade->wasChanged('status') && $trade->status === 'closed') {
                $trade->removeFromOpenPositionsJson();
            }
        });

        static::deleted(function (Trade $trade) {
            $trade->removeFromOpenPositionsJson();
        });
    }

    public function removeFromOpenPositionsJson(): void
    {
        $path = base_path('quant/drawdown_bounce_tracker/open_positions.json');
        if (! is_file($path)) {
            return;
        }

        try {
            $positions = json_decode((string) file_get_contents($path), true);
            if (! is_array($positions)) {
                return;
            }

            $ticker = strtoupper($this->ticker);
            $entryDate = $this->entry_date?->toDateString();
            $strategy = strtolower((string) ($this->strategy_label ?: ''));

            $filtered = array_values(array_filter($positions, function ($p) use ($ticker, $entryDate, $strategy) {
                $pTicker = strtoupper($p['ticker'] ?? '');
                $pDate = $p['entry_date'] ?? '';
                $pStrategy = strtolower((string) ($p['strategy'] ?? 'gabungan'));
                if ($pTicker !== $ticker) {
                    return true;
                }
                if ($entryDate !== null && $pDate !== '' && $pDate !== $entryDate) {
                    return true;
                }
                if ($strategy !== '' && $pStrategy !== '' && $pStrategy !== $strategy) {
                    return true;
                }

                return false;
            }));

            if (count($filtered) !== count($positions)) {
                file_put_contents($path, json_encode($filtered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }
        } catch (\Throwable $e) {
            // Silently ignore if file write fails
        }
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function close(float $exitPrice, string $result, ?Carbon $exitDate = null): void
    {
        $exitDate ??= Carbon::now();

        $pnlPerShare = $exitPrice - $this->entry_price;
        $pnlTotal = $pnlPerShare * ($this->lot_size ?? 1);
        $pnlPct = $this->entry_price > 0
            ? round(($pnlPerShare / $this->entry_price) * 100, 2)
            : 0;
        $risk = $this->entry_price - $this->stop_loss;
        $actualRR = $risk > 0 ? round($pnlPerShare / $risk, 2) : 0;
        $holdingDays = $this->entry_date ? $this->entry_date->diffInDays($exitDate) : null;

        $this->update([
            'exit_price' => $exitPrice,
            'exit_date' => $exitDate->toDateString(),
            'closed_at' => $exitDate,
            'result' => $result,
            'status' => 'closed',
            'pnl_per_share' => round($pnlPerShare, 2),
            'pnl_total' => round($pnlTotal, 2),
            'pnl_percent' => $pnlPct,
            'actual_rr' => $actualRR,
            'holding_days' => $holdingDays,
        ]);
    }

    public function resultColor(): string
    {
        return match ($this->result) {
            'hit_target_1', 'hit_target_2' => 'green',
            'stop_loss' => 'red',
            'trailing_stop', 'trailing_stop_1pct', 'trailing_stop_1_5pct' => 'orange',
            'time_target' => 'sky',
            'manual_close' => 'yellow',
            default => 'blue',
        };
    }
}
