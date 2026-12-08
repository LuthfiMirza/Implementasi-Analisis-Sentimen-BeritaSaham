<?php

namespace App\Http\Controllers;

use App\Console\Commands\RadarSc4AraCommand;
use App\Services\Radar\AraRadarService;
use Illuminate\View\View;

class AraRadarController extends Controller
{
    /** Daftar radar dihitung dari data terbaru; angka masa lalu dibaca dari hasil radar:sc4-ara. */
    public function index(AraRadarService $service): View
    {
        $file = RadarSc4AraCommand::resultPath();
        $study = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return view('radar-ara.index', [
            'radar' => $service->radarFor(),
            'study' => is_array($study) && ! empty($study['categories']) ? $study : null,
            'categories' => AraRadarService::CATEGORIES,
        ]);
    }
}
