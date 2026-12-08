<?php

namespace App\Http\Controllers;

use App\Services\Stocks\StockScreenerService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ScreenerController extends Controller
{
    public function index(Request $request, StockScreenerService $screener): View
    {
        $perPage = (int) $request->input('per_page', 50);
        $result = $screener->screen($request->query(), $perPage);

        return view('screener.index', [
            ...$result,
            'presets' => StockScreenerService::presets(),
        ]);
    }
}
