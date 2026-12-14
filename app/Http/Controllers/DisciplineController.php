<?php

namespace App\Http\Controllers;

use App\Services\Trading\DisciplineService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DisciplineController extends Controller
{
    public function index(Request $request, DisciplineService $discipline): View
    {
        return view('disiplin.index', ['r' => $discipline->report($request->user())]);
    }
}
