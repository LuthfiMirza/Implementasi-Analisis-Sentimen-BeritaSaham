<?php

namespace App\Models;

use App\Services\Trading\ChartTrailingStopService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class ChartAnnotation extends Model
{
    public const KINDS = ['buy', 'sell', 'note', 'position'];

    protected $fillable = ['user_id', 'stock_code', 'kind', 'timeframe', 'bar_date', 'bar_time', 'price', 'note', 'meta'];

    protected $casts = [
        'bar_date' => 'date:Y-m-d',
        'bar_time' => 'datetime:Y-m-d H:i:s',
        'price' => 'float',
        'meta' => 'array',
    ];

    /** Uji maju: Beli setelah tanggal kunci, dipasang maks 3 hari setelah candle-nya (sama dengan aturan di chart). */
    public function isForward(): bool
    {
        if ($this->kind !== 'buy' || ! $this->bar_date || ! $this->created_at) {
            return false;
        }
        $d = $this->bar_date->format('Y-m-d');
        if ($d <= ChartTrailingStopService::LOCK_DATE) {
            return false;
        }

        return $this->created_at->timezone('Asia/Jakarta')->format('Y-m-d') < Carbon::parse($d)->addDays(4)->format('Y-m-d');
    }
}
