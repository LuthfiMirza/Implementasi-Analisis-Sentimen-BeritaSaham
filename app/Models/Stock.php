<?php

namespace App\Models;

use Database\Factories\StockFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Stock extends Model
{
    /** @use HasFactory<StockFactory> */
    use HasFactory;

    protected $fillable = [
        'code',
        'company_name',
        'logo_url',
        'sector',
        'description',
        'exchange',
        'tradingview_symbol',
        'yahoo_symbol',
        'is_active',
        'listed_shares',
        'pbv',
        'per',
        'roe',
        'screener_sector',
        'roa',
        'der',
        'npm',
        'eps',
        'book_value_per_share',
        'dividend_yield',
        'fundamentals_updated_at',
        'fundamentals_source',
        'financial_report_date',
        'financial_currency',
        'fundamentals_fx_rate',
        'fundamentals_flags',
    ];

    protected $casts = [
        'listed_shares' => 'integer',
        'pbv' => 'float',
        'per' => 'float',
        'roe' => 'float',
        'roa' => 'float',
        'der' => 'float',
        'npm' => 'float',
        'eps' => 'float',
        'book_value_per_share' => 'float',
        'dividend_yield' => 'float',
        'fundamentals_updated_at' => 'date',
        'financial_report_date' => 'date',
        'fundamentals_fx_rate' => 'float',
    ];

    public function aliases()
    {
        return $this->hasMany(StockAlias::class);
    }

    public function prices()
    {
        return $this->hasMany(StockPrice::class);
    }

    public function latestPrice()
    {
        return $this->hasOne(StockPrice::class)->latestOfMany('price_date');
    }

    public function newsArticles()
    {
        return $this->hasMany(NewsArticle::class);
    }

    public function watchlists()
    {
        return $this->hasMany(UserWatchlist::class);
    }
}
