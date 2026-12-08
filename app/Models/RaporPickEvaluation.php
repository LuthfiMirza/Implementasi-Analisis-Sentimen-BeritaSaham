<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RaporPickEvaluation extends Model
{
    public const STATUS_COMPLETED = 'selesai';

    public const STATUS_PENDING = 'menunggu';

    public const STATUS_UNFILLED = 'tidak_terisi';

    public const STATUS_MISSING_DATA = 'data_hilang';

    protected $table = 'rapor_pick_evaluations';

    protected $fillable = [
        'pick_id',
        'horizon_days',
        'status',
        'entry_date',
        'entry_open',
        'exit_date',
        'exit_close',
        'gross_return_pct',
        'net_return_pct',
        'random_net_return_pct',
        'random_pool_size',
        'ihsg_return_pct',
        'notes',
        'evaluated_at',
    ];

    protected $casts = [
        'horizon_days' => 'integer',
        'entry_date' => 'date',
        'entry_open' => 'float',
        'exit_date' => 'date',
        'exit_close' => 'float',
        'gross_return_pct' => 'float',
        'net_return_pct' => 'float',
        'random_net_return_pct' => 'float',
        'random_pool_size' => 'integer',
        'ihsg_return_pct' => 'float',
        'evaluated_at' => 'datetime',
    ];

    public function pick(): BelongsTo
    {
        return $this->belongsTo(RaporPickLog::class, 'pick_id');
    }
}
