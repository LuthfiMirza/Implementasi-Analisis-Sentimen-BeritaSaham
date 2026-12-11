<?php

namespace App\Http\Controllers;

use App\Models\Stock;
use App\Services\Stocks\StockTerminalService;
use App\Services\Trading\TradeChartService;
use Illuminate\Http\Request;

class StockController extends Controller
{
    public function show(string $code, Request $request, StockTerminalService $terminal, TradeChartService $charts)
    {
        $stock = Stock::where('code', strtoupper($code))->firstOrFail();

        return view('stocks.show', [
            ...$terminal->build($stock, $request->user()),
            'stock' => $stock,
            'initialChart' => $charts->buildStockPayload($stock, '1d'),
        ]);
    }

    public function search(Request $request)
    {
        $term = $request->query('q', '');

        $results = Stock::query()
            ->where(function ($query) use ($term) {
                $query->where('code', 'like', '%'.$term.'%')
                    ->orWhere('company_name', 'like', '%'.$term.'%');
            })
            ->limit(10)
            ->get(['id', 'code', 'company_name', 'sector', 'tradingview_symbol']);

        return response()->json($results);
    }
}
