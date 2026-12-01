<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChartAnnotation extends Model
{
    public const KINDS = ['buy', 'sell', 'note'];

    protected $fillable = ['user_id', 'stock_code', 'kind', 'timeframe', 'bar_date', 'bar_time', 'price', 'note'];

    protected $casts = [
        'bar_date' => 'date:Y-m-d',
        'bar_time' => 'datetime:Y-m-d H:i:s',
        'price' => 'float',
    ];
}
