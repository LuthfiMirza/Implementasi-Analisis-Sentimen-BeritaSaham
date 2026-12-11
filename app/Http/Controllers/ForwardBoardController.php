<?php

namespace App\Http\Controllers;

use App\Services\Trading\ForwardBoardService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ForwardBoardController extends Controller
{
    public function index(Request $request, ForwardBoardService $board): View
    {
        return view('uji-maju.index', ['rows' => $board->rows($request->user())]);
    }
}
