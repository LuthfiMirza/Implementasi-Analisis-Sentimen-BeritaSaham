<?php

namespace App\Support;

/**
 * SC8: glosarium istilah dalam bahasa awam. Dipakai tooltip <x-ui.term> dan halaman /glosarium.
 */
final class Glossary
{
    /** @var array<string, array{term: string, text: string}> */
    public const TERMS = [
        'ara' => ['term' => 'ARA (batas atas harian)', 'text' => 'Kenaikan terbesar yang diizinkan bursa dalam satu hari: 35% untuk harga Rp11–200, 25% di atas Rp200 sampai Rp5.000, 20% di atas Rp5.000. Harga dibulatkan ke bawah ke fraksi harga.'],
        'arb' => ['term' => 'ARB (batas bawah harian)', 'text' => 'Penurunan terbesar yang diizinkan dalam satu hari. Menurut pemberitaan, sejak 19 Okt 2026 sementara 7% untuk saham di atas Rp10. Cek pengumuman BEI untuk angka terbaru.'],
        'fraksi' => ['term' => 'Fraksi harga', 'text' => 'Kelipatan langkah harga: Rp1 di bawah Rp200, Rp2 sampai Rp500, Rp5 sampai Rp2.000, Rp10 sampai Rp5.000, Rp25 di atasnya.'],
        'papan' => ['term' => 'Papan perdagangan', 'text' => 'Kelompok saham di bursa. Papan Akselerasi dan Pemantauan Khusus punya aturan dan batas harga sendiri, jadi tidak ikut radar dan skor di sini.'],
        'per' => ['term' => 'PER', 'text' => 'Harga saham dibagi laba per saham setahun. Makin kecil, makin murah dibanding labanya. Kosong bila perusahaan rugi atau datanya diragukan.'],
        'pbv' => ['term' => 'PBV', 'text' => 'Harga saham dibagi nilai buku (modal) per saham. Di bawah 1 berarti harga di bawah nilai bukunya.'],
        'roe' => ['term' => 'ROE', 'text' => 'Laba bersih dibagi modal sendiri, dalam persen. Seberapa pandai perusahaan menghasilkan laba dari uang pemegang saham.'],
        'roa' => ['term' => 'ROA', 'text' => 'Laba bersih dibagi total aset, dalam persen.'],
        'der' => ['term' => 'DER', 'text' => 'Total utang dibagi modal sendiri. Makin besar, makin banyak usaha dibiayai utang.'],
        'npm' => ['term' => 'NPM', 'text' => 'Laba bersih dibagi pendapatan, dalam persen: berapa rupiah laba dari setiap Rp100 penjualan.'],
        'dividend_yield' => ['term' => 'Dividend yield', 'text' => 'Dividen setahun dibagi harga saham, dalam persen.'],
        'market_cap' => ['term' => 'Market cap', 'text' => 'Nilai pasar perusahaan: harga saham dikali jumlah saham beredar.'],
        'likuiditas' => ['term' => 'Likuiditas', 'text' => 'Seberapa ramai saham diperdagangkan. Di sini memakai rata-rata nilai transaksi harian 20 hari bursa terakhir.'],
        'volume' => ['term' => 'Volume', 'text' => 'Jumlah lembar saham yang berpindah tangan dalam sehari.'],
        'net_asing' => ['term' => 'Net asing', 'text' => 'Beli investor asing dikurangi jualnya, dalam lembar. Nilai rupiahnya perkiraan (lembar × harga tutup) dan bisa memuat transaksi negosiasi.'],
        'momentum' => ['term' => 'Momentum', 'text' => 'Kenaikan harga sekitar enam bulan terakhir (126 hari bursa). Saham yang sudah naik kadang terus naik, kadang berbalik.'],
        'sma' => ['term' => 'SMA50 / SMA200', 'text' => 'Rata-rata harga penutupan 50 dan 200 hari terakhir. SMA50 di atas SMA200 biasa dibaca sebagai tren naik.'],
        'sentimen' => ['term' => 'Sentimen berita', 'text' => 'Label positif, netral, atau negatif yang diberikan model IndoBERT pada berita. Model bisa salah membaca konteks.'],
        'biaya' => ['term' => 'Biaya 0,8%', 'text' => 'Perkiraan biaya broker dan pajak untuk sekali beli dan sekali jual. Semua hasil di sini sudah dipotong biaya ini.'],
        'tingkat_dasar' => ['term' => 'Tingkat dasar', 'text' => 'Seberapa sering suatu kejadian terjadi pada semua saham. Pembanding supaya angka sebuah kelompok tidak terlihat istimewa padahal biasa saja.'],
        'beli_acak' => ['term' => 'Beli acak', 'text' => 'Pembanding: hasil bila saham dipilih secara acak dengan aturan beli dan jual yang sama.'],
        'interval' => ['term' => 'Rentang keyakinan', 'text' => 'Rentang tempat angka sebenarnya kemungkinan besar berada. Bila rentangnya mencakup nol, hasilnya belum bisa dibedakan dari kebetulan.'],
        'uji_maju' => ['term' => 'Uji maju', 'text' => 'Sinyal dicatat sebelum pasar buka, lalu hasil nyatanya ditunggu. Tidak bisa diatur ulang setelah hasil diketahui, jadi lebih jujur daripada uji data lama.'],
        'drawdown' => ['term' => 'Drawdown', 'text' => 'Penurunan terdalam nilai modal dari titik tertingginya sebelum pulih.'],
        'trailing_stop' => ['term' => 'Trailing stop', 'text' => 'Batas jual yang ikut naik ketika harga naik, tetapi tidak ikut turun.'],
        'bsjp' => ['term' => 'BSJP', 'text' => 'Beli Sore Jual Pagi: beli menjelang penutupan, jual saat pembukaan esok hari.'],
        'eod' => ['term' => 'Akhir hari (EOD)', 'text' => 'Data yang baru lengkap setelah bursa tutup, misalnya harga penutupan dan arus asing harian.'],
    ];

    public static function text(string $key): ?string
    {
        return self::TERMS[$key]['text'] ?? null;
    }
}
