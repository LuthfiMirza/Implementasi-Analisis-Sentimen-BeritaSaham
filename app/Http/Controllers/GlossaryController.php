<?php

namespace App\Http\Controllers;

use App\Support\DataSource;
use App\Support\Glossary;
use Illuminate\View\View;

class GlossaryController extends Controller
{
    public function index(): View
    {
        $terms = Glossary::TERMS;
        uasort($terms, fn ($a, $b) => strcasecmp($a['term'], $b['term']));

        return view('glosarium.index', ['terms' => $terms, 'sources' => DataSource::TYPES]);
    }
}
