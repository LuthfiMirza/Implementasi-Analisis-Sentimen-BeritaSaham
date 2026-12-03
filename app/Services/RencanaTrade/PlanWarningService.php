<?php

namespace App\Services\RencanaTrade;

use Carbon\Carbon;

/** Peringatan satu rencana (TM2 §5). */
class PlanWarningService
{
    public const MIN_LIQUIDITY = 30_000_000_000;

    /** @return array<int, string> */
    public function warnings(array $data, array $size, int $variationsToday, Carbon $now): array
    {
        $w = [];
        $pct = fn (float $x) => number_format($x * 100, 1, ',', '.').'%';

        if ($size['lots'] < 1) {
            $w[] = 'Rugi maksimum atau modal terlalu kecil untuk 1 lot. Rencana ini tidak bisa dijalankan.';
        }
        if ($data['likuiditas_20h'] < self::MIN_LIQUIDITY) {
            $w[] = 'Likuiditas rendah: rata-rata transaksi 20 hari Rp'.number_format($data['likuiditas_20h'] / 1e9, 1, ',', '.')
                .' miliar (batas riset Rp30 miliar). Bisa sulit keluar di harga stop.';
        }
        if (($data['ihsg']['on'] ?? null) === false) {
            $w[] = 'Tren IHSG sedang lemah (rata-rata 50 hari di bawah 200 hari, data '.$data['ihsg']['date'].').';
        }
        if ($data['hari_data'] < 250) {
            $w[] = 'Data saham ini hanya '.$data['hari_data'].' hari: riwayat di bawah kurang lengkap.';
        }
        if (Carbon::parse($data['data_date'])->diffInDays($now->copy()->startOfDay()) > 5) {
            $w[] = 'Data harga terakhir '.$data['data_date'].' sudah usang.';
        }
        if ($data['data_date'] === $now->toDateString()) {
            $w[] = 'Harga hari ini bisa belum final (diambil sebelum sesi tutup).';
        }
        if (abs($size['entry'] / $data['close'] - 1) > 0.05) {
            $w[] = 'Harga beli berbeda lebih dari 5% dari harga penutupan terakhir ('.number_format($data['close'], 0, ',', '.').').';
        }
        if (fmod($size['entry'], (new PlanSizingService)->tick($size['entry'])) != 0.0) {
            $w[] = 'Harga beli tidak sesuai fraksi harga IDX.';
        }
        if ($data['hari_tanpa_transaksi_20h'] > 0) {
            $w[] = $data['hari_tanpa_transaksi_20h'].' hari tanpa transaksi dalam 20 hari terakhir (kemungkinan suspensi).';
        }
        if (-$data['gap_buka_terburuk_250h'] > $size['stop_pct']) {
            $w[] = 'Saham ini pernah buka turun '.$pct(-$data['gap_buka_terburuk_250h'])
                .' dalam setahun terakhir, lebih dalam dari jarak stop. Rugi nyata bisa lebih besar dari rencana.';
        }
        if ($size['capital_share'] > 0.25) {
            $w[] = 'Satu posisi memakai '.$pct($size['capital_share']).' modal (di atas 25%).';
        }
        if ($variationsToday >= 5) {
            $w[] = 'Sudah '.$variationsToday.' variasi rencana dicoba hari ini. Memilih yang angkanya paling bagus biasanya hanya kebetulan.';
        }

        return $w;
    }
}
