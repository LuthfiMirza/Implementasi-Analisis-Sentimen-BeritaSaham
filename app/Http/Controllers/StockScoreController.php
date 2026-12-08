<?php

namespace App\Http\Controllers;

use App\Services\Stocks\StockScoreService;
use Illuminate\View\View;

class StockScoreController extends Controller
{
    public function index(StockScoreService $service): View
    {
        $ranking = $service->rank();

        return view('skor-saham.index', [
            'ranking' => $ranking,
            'smartPick' => $ranking['ihsg']['on'] === true ? array_slice($ranking['items'], 0, StockScoreService::TOP) : [],
            'weights' => StockScoreService::WEIGHTS,
        ]);
    }
}
