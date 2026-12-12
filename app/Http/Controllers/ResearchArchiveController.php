<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class ResearchArchiveController extends Controller
{
    public function index(): View
    {
        return view('arsip-riset.index', ['findings' => config('research_findings')]);
    }
}
