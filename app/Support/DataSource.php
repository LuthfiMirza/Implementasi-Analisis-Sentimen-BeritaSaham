<?php

namespace App\Support;

/**
 * SC7: label jenis data yang tampil di halaman. Tidak ada data real-time di produk ini.
 */
final class DataSource
{
    /** @var array<string, array{label: string, note: string, icon: string}> */
    public const TYPES = [
        'idx_eod' => [
            'label' => 'Akhir hari (IDX)',
            'note' => 'Ringkasan harian resmi IDX, dimasukkan manual setelah bursa tutup. Hari yang belum dimasukkan belum tampil.',
            'icon' => 'calendar-days',
        ],
        'yahoo_delayed' => [
            'label' => 'Intraday tertunda ±15 menit',
            'note' => 'Harga Yahoo Finance selama jam bursa, diperbarui tiap 5 menit dan tertunda sekitar 10–15 menit dari bursa. Bukan real-time.',
            'icon' => 'clock',
        ],
        'yahoo_daily' => [
            'label' => 'Harian (Yahoo)',
            'note' => 'Harga harian dari Yahoo Finance, disesuaikan pemecahan saham. Bisa sedikit berbeda dari angka resmi IDX.',
            'icon' => 'chart-bar',
        ],
        'fundamental_weekly' => [
            'label' => 'Fundamental mingguan',
            'note' => 'Rasio keuangan dari Yahoo Finance, diperbarui tiap Senin. Angka yang tidak konsisten disembunyikan.',
            'icon' => 'document-text',
        ],
        'news' => [
            'label' => 'Berita + label model',
            'note' => 'Berita dikumpulkan beberapa kali sehari; positif/netral/negatif ditentukan model IndoBERT dan bisa salah.',
            'icon' => 'newspaper',
        ],
        'research' => [
            'label' => 'Hasil riset',
            'note' => 'Angka dari uji data masa lalu, dihitung ulang berkala. Masa lalu tidak menjamin hasil ke depan.',
            'icon' => 'beaker',
        ],
        'manual' => [
            'label' => 'Catatan manual',
            'note' => 'Diisi sendiri oleh pengguna.',
            'icon' => 'pencil-square',
        ],
    ];
}
