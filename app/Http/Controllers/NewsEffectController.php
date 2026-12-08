<?php

namespace App\Http\Controllers;

use App\Console\Commands\NewsSc3EffectCommand;
use Illuminate\View\View;

class NewsEffectController extends Controller
{
    /** Hanya membaca hasil terakhir news:sc3-effect; tidak menghitung saat halaman dibuka. */
    public function index(): View
    {
        $file = NewsSc3EffectCommand::resultPath();
        $result = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return view('berita-efek.index', ['result' => is_array($result) && ! empty($result['overall_groups']) ? $result : null]);
    }
}
