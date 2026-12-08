<?php

namespace App\Http\Controllers;

use App\Console\Commands\FootprintSc5Command;
use App\Services\Radar\BigMoneyFootprintService;
use Illuminate\View\View;

class FootprintController extends Controller
{
    private const ROWS = 15;

    /** Daftar dihitung dari data terbaru; angka masa lalu dibaca dari hasil radar:sc5-jejak. */
    public function index(BigMoneyFootprintService $service): View
    {
        $file = FootprintSc5Command::resultPath();
        $study = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $day = $service->radarFor();

        // Per kategori: urutan menurut besaran yang menjadi alasan masuk daftar.
        $sortBy = [
            'asing_beli' => fn ($i) => $i['net_value'],
            'asing_jual' => fn ($i) => -$i['net_value'],
            'beli_beruntun' => fn ($i) => $i['streak'] * 1e15 + $i['net_value'],
            'transaksi_besar' => fn ($i) => $i['per_trade_multiple'],
        ];
        $sections = [];
        foreach (BigMoneyFootprintService::CATEGORIES as $key => $label) {
            $items = collect($day['items'])->filter(fn ($i) => in_array($key, $i['categories'], true));
            $sections[$key] = [
                'label' => $label,
                'total' => $items->count(),
                'items' => $items->sortByDesc($sortBy[$key])->take(self::ROWS)->values()->all(),
            ];
        }

        return view('jejak-dana.index', [
            'date' => $day['date'],
            'sections' => $sections,
            'study' => is_array($study) && ! empty($study['categories']) ? $study : null,
        ]);
    }
}
