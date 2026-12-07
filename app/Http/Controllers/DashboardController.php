<?php

namespace App\Http\Controllers;

use App\Models\Stock;
use App\Services\MarketData\MarketStatusService;
use App\Services\Scheduling\RecorderStatusService;
use App\Services\Stocks\StockDashboardService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    public function __construct(protected StockDashboardService $dashboardService, protected MarketStatusService $marketStatus) {}

    public function index(Request $request)
    {
        $code = $request->query('code', config('dashboard.default_stock', 'BBCA'));
        $interval = $request->query('interval', '1d');
        $data = $this->dashboardService->getDashboardData($code, $request->user(), $interval);
        $stocks = Stock::where('is_active', true)->orderBy('code')->get();

        return view('dashboard.index', [
            ...$data,
            'stocks' => $stocks,
            'interval' => $interval,
            'marketStatus' => $this->marketStatus->status(),
            // Disimpan 5 menit agar Dashboard tetap ringan; panel tidak boleh menjatuhkan halaman.
            'recorderStatus' => rescue(fn () => Cache::remember('dashboard:recorder_status', 300, fn () => app(RecorderStatusService::class)->report())),
        ]);
    }
}
