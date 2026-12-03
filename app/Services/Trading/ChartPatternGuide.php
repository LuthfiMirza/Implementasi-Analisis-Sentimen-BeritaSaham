<?php

namespace App\Services\Trading;

/**
 * Penjelasan awam untuk panel "Pola" dan "Bentuk" di chart, beserta hasil uji yang dibekukan.
 *
 * Angka berasal dari `patterns:evaluate --interval=15m` (2 Sep–3 Des 2026, 91 saham, beli di candle berikutnya
 * setelah label muncul, dijual di penutupan hari itu, biaya 0,4% sudah dipotong; lihat plan.md Fase PA1/PA2 dan
 * output/research/pa1/result_15m.json). Sengaja disalin ke sini supaya uji ulang tidak diam-diam mengganti
 * angka di layar. Angka hanya berlaku untuk grafik 15 menit.
 */
class ChartPatternGuide
{
    public const TEST_TIMEFRAME = '15m';

    public const TEST_PERIOD = '2 Sep–3 Des 2026';

    /**
     * kode => [arti, kata buku, hasil uji [kali muncul, naik dari 100, rata-rata bersih %, beli acak bersih %] atau null]
     */
    private const ENTRIES = [
        'bull_engulfing' => ['Setelah turun, satu candle hijau besar menutupi seluruh badan candle merah sebelumnya.', 'menguat', [689, 43, -0.30, -0.28]],
        'bear_engulfing' => ['Setelah naik, satu candle merah besar menutupi seluruh badan candle hijau sebelumnya.', 'melemah', [476, 41, -0.48, -0.34]],
        'hammer' => ['Setelah turun, harga sempat jatuh dalam lalu ditarik naik lagi (ekor bawah panjang).', 'menguat', [925, 36, -0.81, -0.55]],
        'shooting_star' => ['Setelah naik, harga sempat melonjak lalu didorong turun lagi (ekor atas panjang).', 'melemah', [857, 42, -0.43, -0.43]],
        'doji' => ['Harga buka dan tutup hampir sama: pembeli dan penjual belum ada yang menang.', 'belum jelas', [1201, 41, -0.42, -0.31]],
        'break_up' => ['Candle ditutup di atas harga yang beberapa kali menahan kenaikan.', 'menguat', [2414, 36, -0.43, -0.52]],
        'break_down' => ['Candle ditutup di bawah harga yang beberapa kali menahan penurunan.', 'melemah', [3496, 33, -0.57, -0.56]],
        'double_top' => ['Harga dua kali mentok di ketinggian yang hampir sama.', 'melemah', [572, 35, -0.90, -0.74]],
        'double_bottom' => ['Harga dua kali tertahan di kerendahan yang hampir sama.', 'menguat', [538, 40, -0.28, -0.37]],
        'triangle_up' => ['Gerak harga makin sempit lalu keluar ke atas.', 'menguat', [897, 34, -0.46, -0.43]],
        'triangle_down' => ['Gerak harga makin sempit lalu keluar ke bawah.', 'melemah', [806, 39, -0.28, -0.40]],
        'triangle' => ['Gerak harga makin sempit dan belum memilih arah.', 'ikut arah tembusnya', null],
        'bull_flag' => ['Harga lari kencang ke atas, lalu istirahat turun pelan.', 'lanjut naik', [265, 44, -0.17, -0.25]],
        'bear_flag' => ['Harga jatuh kencang, lalu istirahat naik pelan.', 'lanjut turun', [327, 37, 0.49, 0.44]],
    ];

    /** @return array{timeframe: string, period: string, entries: array<string, array<string, mixed>>} */
    public static function all(): array
    {
        return [
            'timeframe' => self::TEST_TIMEFRAME,
            'period' => self::TEST_PERIOD,
            'entries' => array_map(fn (array $e) => [
                'meaning' => $e[0],
                'book' => $e[1],
                'test' => $e[2] === null ? null : ['n' => $e[2][0], 'up' => $e[2][1], 'net' => $e[2][2], 'random' => $e[2][3]],
            ], self::ENTRIES),
        ];
    }
}
