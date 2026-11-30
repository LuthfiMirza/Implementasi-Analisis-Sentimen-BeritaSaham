<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SkippedSignal extends Model
{
    public const REASON_BLACKLIST = 'blacklist';

    public const REASON_MAX_CONCURRENT = 'max_concurrent';

    public const REASON_GRADE_C = 'grade_c';

    public const REASON_STOCK_MISSING = 'stock_missing';

    public const REASON_OTHER = 'other';

    protected $fillable = [
        'ticker',
        'strategy_label',
        'trigger_date',
        'entry_date',
        'entry_price',
        'signal_type',
        'reason',
        'detail',
    ];

    protected $casts = [
        'trigger_date' => 'date',
        'entry_date' => 'date',
        'entry_price' => 'float',
    ];
}
