<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ═══════════════════════════════════════════
// JADWAL BEI — Semi-Realtime Hybrid System
// Senin–Jumat (hari bursa Indonesia)
// ═══════════════════════════════════════════

// PRE-MARKET: 08.45 WIB
// Ambil snapshot indikator harian sebelum pasar buka
Schedule::command('stocks:fetch-history --days=1')
    ->weekdays()
    ->dailyAt('08:45')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// PRE-MARKET: 08.50 WIB
// Refresh berita pre-market -- limit dinaikkan dari 20 ke 40 (Fase R7a) karena rss_local sudah
// terbukti sumber full_text paling andal (cakupan 99%, dominan CNBC Indonesia + Antara News),
// dan RssLocalFetcher sudah tetap fetch semua feed penuh per run -- limit cuma memangkas berapa
// banyak dari hasil yang sudah diambil itu yang disimpan per saham, jadi menaikkannya tidak
// menambah beban request ke publisher.
Schedule::command('news:fetch --limit=40 --provider=rss_local')
    ->weekdays()
    ->dailyAt('08:50')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// BERITA RSS TIAP JAM (16 Des 2026): dulu tiap saham mengunduh ulang semua feed (~130 x 15 request, banyak time-out,
// hanya 4-12 saham selesai per run). Sekarang tiap feed diunduh sekali per run (memo di RssLocalFetcher): 132 saham
// selesai ~25 detik, jadi aman dijalankan tiap jam, termasuk akhir pekan (berita tetap terbit).
// Idempotent: artikel yang sama dideduplikasi.
// --extra=120: ikut memantau 120 saham likuid di luar daftar aktif (pemetaan ketat, lihat StockKeywordMapper::strictHits).
Schedule::command('news:fetch --limit=40 --provider=rss_local --extra=120')
    ->hourlyAt(20)
    ->between('07:00', '22:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// PRE-MARKET BSJP EXIT REMINDER: 08.52 WIB
// Pengingat pasang order jual pembukaan 09:00 WIB untuk saham BSJP kemarin sore
Schedule::command('trade:scan-bsjp --stage=reminder --send')
    ->weekdays()
    ->dailyAt('08:52')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// BSJP OPEN EVALUATION: 09.05 WIB
// Evaluasi posisi BSJP aktif terhadap harga pembukaan pasar (09:00 WIB)
Schedule::command('trade:evaluate-bsjp')
    ->weekdays()
    ->dailyAt('09:05')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

Schedule::command('news:fetch-ojk --limit=50')
    ->everyTwoHours()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// SESI 1: 09.00–11.30 WIB
// Sync harga live setiap 5 menit saat sesi 1
Schedule::command('stocks:sync-live --all-active')
    ->weekdays()
    ->between('09:00', '11:30')
    ->everyFiveMinutes()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// SESI 1 NEWS: 10.00 WIB
Schedule::command('news:fetch --limit=30')
    ->weekdays()
    ->dailyAt('10:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// MENJELANG BREAK: 11.15 WIB
Schedule::command('news:fetch --limit=20')
    ->weekdays()
    ->dailyAt('11:15')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// AWAL SESI 2: 13.30 WIB
Schedule::command('news:fetch --limit=20 --provider=gnews')
    ->weekdays()
    ->dailyAt('13:30')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// SESI 2: 13.30–15.00 WIB
// Sync harga live setiap 5 menit saat sesi 2
Schedule::command('stocks:sync-live --all-active')
    ->weekdays()
    ->between('13:30', '15:00')
    ->everyFiveMinutes()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// SESI 2 NEWS: 14.30 WIB
Schedule::command('news:fetch --limit=20')
    ->weekdays()
    ->dailyAt('14:30')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// SINKRONISASI LIVE INTRADAY BSJP: 14.55 WIB (Sebelum Early Warning 15:00 WIB)
Schedule::command('trade:sync-bsjp-live')
    ->weekdays()
    ->dailyAt('14:55')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// RADAR BSJP TAHAP 1 (EARLY WARNING): 15.00 WIB
// Deteksi dini lonjakan volume & bullish candle di bursa untuk persiapan BSJP
Schedule::command('trade:scan-bsjp --stage=early --send')
    ->weekdays()
    ->dailyAt('15:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// SINKRONISASI LIVE INTRADAY BSJP: 15.30 WIB (Sebelum Final Confirmation 15:35 WIB)
Schedule::command('trade:sync-bsjp-live')
    ->weekdays()
    ->dailyAt('15:30')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// RADAR BSJP TAHAP 2 (FINAL CONFIRMATION): 15.35 WIB
// Konfirmasi akhir sebelum pre-closing 15:50 WIB untuk eksekusi beli BSJP
Schedule::command('trade:scan-bsjp --stage=confirm --send')
    ->weekdays()
    ->dailyAt('15:35')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// BROADCAST TERPADU SENTIMENA SORE: 15.36 WIB
// Merangkum Juara 1 BSJP, Tiket Emas SELF_RADAR_V1, Juara 2 Gabungan, Juara 3 Momentum, & Trailing Stop
Schedule::command('trade:broadcast-sentimena-sore --send')
    ->weekdays()
    ->dailyAt('15:36')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// END-OF-DAY: 15.10 WIB
// Simpan snapshot harian final + hitung ulang indikator
Schedule::command('stocks:fetch-history --days=1')
    ->weekdays()
    ->dailyAt('15:10')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// END-OF-DAY: 15.15 WIB
// Fase X (eksploratif, BUKAN fitur produksi): kumpulkan snapshot top-5 net foreign buy/sell
// hari ini dari infovesta.com. Sumber ini live-only (tanpa riwayat, ?date= diabaikan) dan cuma
// top-5 saham -- tujuannya cuma membangun riwayat sendiri secara bertahap, bukan input model.
// Lihat quant/foreign_flow_tracker/README.md.
Schedule::command('research:collect-foreign-flow')
    ->weekdays()
    ->dailyAt('15:15')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// SESI 1: 12.05 WIB
// Fase BA: peringatan AWAL (bukan sinyal resmi) kalau saham yang dipantau sudah menembus ambang
// -5%/2hari di closing sesi 1. Murni informasional -- tidak mengubah aturan trigger/entry resmi
// (itu tetap di research:detect-drawdown-bounce-signal, closing 15.18, entry T+1). Backtest Fase
// AZ menolak usulan mengubah aturan entry jadi 2x/hari (win rate turun 75% -> 68% tanpa nambah
// return) -- job ini cuma heads-up dini, bukan perubahan strategi. Dijadwalkan 12.05 (bukan pas
// 12.00) supaya sesi 1 benar-benar sudah tutup dulu.
Schedule::command('research:check-session1-warning')
    ->weekdays()
    ->dailyAt('12:05')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// SESI 1: 12.10 WIB
// Arsipkan bar intraday 15m penutupan Sesi 1 ke database lokal intraday_prices
Schedule::command('stocks:archive-intraday --days=5')
    ->weekdays()
    ->dailyAt('12:10')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// END-OF-DAY: 15.18 WIB
// Fase AC (prospektif, BUKAN fitur produksi): deteksi otomatis aturan "IHSG+saham crash bareng"
// (Fase AB) untuk BUMI/DEWA, lalu isi outcome sinyal yang horizon-nya sudah lewat. Dijalankan
// setelah harga EOD final (15.10) supaya data hari itu sudah settle. Lihat
// quant/drawdown_bounce_tracker/PROTOCOL.md -- protokol dikunci SEBELUM sinyal live pertama.
Schedule::command('research:detect-drawdown-bounce-signal')
    ->weekdays()
    ->dailyAt('15:18')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

Schedule::command('research:evaluate-drawdown-bounce-signal')
    ->weekdays()
    ->dailyAt('15:19')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// POST-MARKET: 16.15 WIB
// Arsipkan bar intraday 15m lengkap hari ini (dan tangkap gap 5 hari ke belakang) ke tabel intraday_prices
Schedule::command('stocks:archive-intraday --days=5')
    ->weekdays()
    ->dailyAt('16:15')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// POST-MARKET: 16.25 WIB
// Arsipkan bar 5 menit (riset pola low/high intraday, 2026-12-01). Yahoo hanya menyimpan 5m
// selama 60 hari, jadi histori panjang cuma bisa didapat dengan mengumpulkannya sendiri tiap hari.
// Jendela 5 hari menambal hari yang terlewat kalau sistem sempat mati. Data riset, bukan fitur
// produksi: konsumen produksi (TradeChart, SignalRadar, RestateHonestPnl) dikunci ke interval 15m.
Schedule::command('stocks:archive-intraday --days=5 --interval=5m')
    ->weekdays()
    ->dailyAt('16:25')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// POST-MARKET: perbaikan cakupan bar intraday (15 Des 2026). Cakupan 15m turun dari 126 ke 72 saham karena
// 20 permintaan Yahoo sekaligus kena throttle tanpa percobaan ulang. Run utama (16:15/16:25) sekarang paralel 5
// + ulang otomatis; --repair hanya mengambil saham yang barnya masih bolong di jendela 5 hari. Bar 1 menit
// (Yahoo hanya menyimpan 7 hari) mulai dikumpulkan sendiri: data riset, bukan fitur produksi.
Schedule::command('stocks:archive-intraday --days=5 --repair')
    ->weekdays()->dailyAt('17:10')->timezone('Asia/Jakarta')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));
Schedule::command('stocks:archive-intraday --days=5 --interval=5m --repair')
    ->weekdays()->dailyAt('17:20')->timezone('Asia/Jakarta')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));
Schedule::command('stocks:archive-intraday --days=7 --interval=1m')
    ->weekdays()->dailyAt('16:35')->timezone('Asia/Jakarta')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));
Schedule::command('stocks:archive-intraday --days=7 --interval=1m --repair')
    ->weekdays()->dailyAt('17:30')->timezone('Asia/Jakarta')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));
Schedule::command('stocks:archive-intraday --days=5 --repair')
    ->weekdays()->dailyAt('20:00')->timezone('Asia/Jakarta')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));
Schedule::command('stocks:archive-intraday --days=5 --interval=5m --repair')
    ->weekdays()->dailyAt('20:10')->timezone('Asia/Jakarta')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// POST-MARKET: 18.30 WIB (digeser dari 17.15 pada 2 Des 2026. Koreksi 3 Des: job 17.15 pada 2 Des TIDAK berjalan karena Mac
// tidur 14.31-18.23, bukan karena data Yahoo belum final; pergeseran ini hanya jadwal, aturan protokol tidak berubah.)
// Paper forward test keranjang momentum R6 & R6+A (protokol terkunci docs/research/FORWARD_BASKET_PROTOCOL.md,
// mulai 1 Des 2026, evaluasi 12 bulan). PAPER: tidak menyentuh trades/order/Telegram. Command menyegarkan
// harga harian final dulu (snapshot 15:10 masih harga tengah sesi), lalu menambah baris ke
// storage/app/forward_basket/log.jsonl (append-only).
Schedule::command('research:forward-basket')
    ->weekdays()
    ->dailyAt('18:30')
    ->timezone('Asia/Jakarta')
    ->runInBackground()     // command bisa menunggu bar final sampai ~30 menit (retry), jangan blokir scheduler
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// POST-MARKET: 16.45 WIB (15 Des 2026)
// Paper forward test RB1: beli 10 saham paling turun di bar 15 menit pertama (docs/research/FORWARD_REVERSAL_BAR1_PROTOCOL.md,
// mulai 16 Des 2026). Setelah arsip 15 menit 16.15; menambal hari yang terlewat. PAPER: tanpa trades/order/Telegram.
Schedule::command('research:forward-reversal')
    ->weekdays()
    ->dailyAt('16:45')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// POST-MARKET: 16.50 WIB (15 Des 2026)
// Paper forward test RB2: gap turun >=3%, beli 09.15, jual penutupan hari bursa berikutnya
// (docs/research/FORWARD_GAP_REVERSAL_PROTOCOL.md, mulai 16 Des 2026). PAPER: tanpa trades/order/Telegram.
Schedule::command('research:forward-gap-reversal')
    ->weekdays()
    ->dailyAt('16:50')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// POST-MARKET: 17.00 WIB (15 Des 2026)
// Paper forward test RB3: turun tajam + berita positif, beli open besok, TP +5% / SL -3,5% / maks 10 hari
// (docs/research/FORWARD_NEWS_DIP_PROTOCOL.md, mulai 16 Des 2026). PAPER: tanpa trades/order/Telegram.
Schedule::command('research:forward-news-dip')
    ->weekdays()
    ->dailyAt('17:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// POST-MARKET: 16.40 & 18.45 WIB
// Tanda Beli uji maju (chart_annotations, protokol docs/research/MANUAL_MARKS_TS_PROTOCOL.md) dicerminkan ke /trades
// sebagai PAPER (is_real=false, label tanda_manual_maju). Trade dibuat setelah harga tanda terbukti terisi di data
// intraday dan ditutup oleh trailing stop terkunci. 16.40 = setelah arsip 5 menit (16.25); 18.45 = sapuan cadangan.
foreach (['16:40', '18:45'] as $syncAt) {
    Schedule::command('trades:sync-forward-marks')
        ->weekdays()
        ->dailyAt($syncAt)
        ->timezone('Asia/Jakarta')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/scheduler.log'));
}

// PENGEJAR JOB PASCA-PASAR: tiap menit 15.30-23.59 WIB hari bursa (3 Des 2026)
// Mac tidur 14:31-18:23 pada 2 Des dan dailyAt tidak mengejar menit yang terlewat. Command ini mengecek DATA hari ini
// (harga harian, bar intraday 15m/5m penutupan, log forward basket) dan menjalankan ulang job yang hasilnya belum ada
// setelah jatuh tempo (maks 3x/hari, jeda 30 menit). Alert Telegram/BSJP sengaja tidak dikejar (basi bila telat).
// Tiap menit (bukan tiap 10 menit) supaya jendela DarkWake singkat (~45 dtk) tetap bisa menangkapnya; cek-nya murah.
Schedule::command('scheduler:catch-up')
    ->weekdays()
    ->everyMinute()
    ->between('15:30', '23:59')
    ->timezone('Asia/Jakarta')
    ->runInBackground()
    ->withoutOverlapping(120)
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// JAM BURSA: tiap 15 menit, 09.00-16.00 WIB
// Alert-only (BUKAN eksekusi order) untuk posisi BUMI/DEWA yang sedang open, terdaftar di
// quant/drawdown_bounce_tracker/open_positions.json (dikelola via /open dan /close di Telegram).
// Tiga alert: (1) trailing stop saat harga mundur >=2% dari puncak sejak entry, (2) H-1 di hari
// bursa ke-9 (Fase AL) -- peringatan awal sebelum target, (3) target waktu 10 hari bursa -- exit
// yang menang di semua backtest Fase AB/AD/AE.
//
// Diperketat dari 4%/30-menit ke 2%/15-menit (dikonfirmasi user langsung setelah dikasih lihat
// perbandingan angka nyata): dicek ulang ke data 15 menit 21-23 Jul 2026, ambang 2% di granularitas
// 15 menit mengirim alert 23 Jul 13.30 (puncak 196, harga 192, +35,8%) -- persis jam yang sama
// dengan trailing stop StockBit user sendiri (13.30 @ 189), cuma beberapa poin lebih tinggi karena
// ini cuma melihat penutupan bar 15 menit, bukan data tick kontinu seperti order broker asli. Itu
// perbaikan ~45 menit dari versi hourly/4% sebelumnya (14.00 @ 184). Trade-off yang disadari: 2%
// lebih ketat dari ATR harian BUMI/DEWA (~5,8-6,0%), jadi INI AKAN kadang bunyi karena noise
// intraday biasa, bukan cuma pembalikan sungguhan -- user memilih ini secara sadar setelah melihat
// trade-off lag-vs-alarm-palsu di angka nyata (bukan cuma "makin cepat makin bagus").
Schedule::command('research:check-trailing-stop-alert')
    ->weekdays()
    ->everyFifteenMinutes()
    ->between('09:00', '16:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// Tanda Beli uji maju punya aturan jual sendiri (trailing 5% lalu 2,5% setelah +10%, terkunci 1 Des 2026), jadi
// dikecualikan dari alert 2%/3,5% di atas. Sampai 16:30 karena harga Yahoo tertunda sekitar 10 menit. Pola uji
// maju (tahan 20 hari) sengaja tidak punya alert jual.
Schedule::command('trades:alert-forward-marks')
    ->weekdays()
    ->everyFifteenMinutes()
    ->between('09:00', '16:30')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// Posisi RIIL yang terbuka: pesan Telegram saat harga menyentuh stop atau target yang dicatat di trade. Sekali per
// tingkat harga, tidak menutup trade. Pagi berikutnya ikut memeriksa sentuhan yang terlewat saat laptop tidur.
Schedule::command('trades:alert-real-positions')
    ->weekdays()
    ->everyFiveMinutes()
    ->between('09:00', '16:30')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// Polling perintah Telegram (/open, /close, /status) supaya user bisa kelola posisi yang dipantau
// trailing-stop langsung dari HP kapan saja -- dicek tiap 1 menit, 08.00-20.00
// WIB (jam wajar orang aktif trading/ngecek HP), bukan cuma jam bursa (posisi bisa ditutup di luar
// jam bursa juga).
//
// Diperketat dari 5 menit ke 1 menit: user kirim /status jam 11:02, siklus 5-menit paling dekat
// (11:00:06) sudah lewat duluan, jadi baru dijawab siklus berikutnya 11:05:03 -- delay 3 menit,
// dikonfirmasi langsung dari storage/logs/cron.log. Cron sistem sendiri sudah jalan tiap menit
// (crontab: '* * * * * php artisan schedule:run'), jadi 1 menit teknis memungkinkan tanpa
// infrastruktur tambahan -- cuma nambah request getUpdates kosong ke Telegram tiap menit, murah.
Schedule::command('research:check-telegram-commands')
    ->everyMinute()
    ->between('08:00', '20:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// SELF_RADAR_V1 experimental fallback -- alert-only, bukan sinyal resmi. Dipakai buat pantau
// kandidat overnight continuation dekat close; hasilnya harus dicatat terpisah dari strategi resmi.
Schedule::command('research:send-self-radar-alert --send')
    ->weekdays()
    ->dailyAt('15:35')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// END-OF-DAY ML REANALYSIS: 15.20 WIB
// Catatan: 'news:rescore-sentiment' (full-corpus, tanpa filter) sengaja TIDAK
// dijadwalkan lagi -- dulu jalan 2x/hari (12:00 & 15:15) tapi redundan dan makin
// mahal seiring korpus bertambah (rescore ML utk SEMUA artikel, bukan cuma yang
// perlu). 'news:analyze' (hourly, di bawah) dan 'sentiment:reanalyze' di bawah ini
// sudah cukup karena keduanya hanya memroses baris yang field sentimennya NULL.
// Kalau butuh paksa rescore total (mis. lexicon rule-based berubah), jalankan
// manual: php artisan news:rescore-sentiment atau sentiment:reanalyze --force.
Schedule::command('sentiment:reanalyze --include-global')
    ->weekdays()
    ->dailyAt('15:20')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// WEEKEND: Fetch berita seminggu sekali Sabtu pagi
Schedule::command('news:fetch --limit=50')
    ->weekly()
    ->saturdays()
    ->at('09:00')
    ->timezone('Asia/Jakarta')
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// MAINTENANCE: Analisis ulang berita tersimpan setiap jam
// Dipusatkan di file ini agar tidak dobel dengan definisi scheduler lain.
Schedule::command('news:analyze')
    ->hourly()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// Fase DI: jadwal 'stocks:update-snapshots' DICABUT PERMANEN -- command itu menulis harga
// RANDOM (bukan data pasar asli, lihat docblock command-nya sendiri: "demo") dengan
// updateOrCreate() ke key (stock_id, price_date, interval_type) YANG SAMA dipakai data Yahoo
// asli, jadi tiap jalan otomatis diam-diam MENIMPA harga historis nyata dengan angka acak.
// Ketahuan lewat audit akurasi /analytics: Support BUMI (window 20 hari) kebaca Rp84 -- radikal
// beda dari harga wajar Rp150-190 -- root cause: baris 2026-08-01 (dan 294 baris lain, 20 saham,
// 27 Apr - 23 Agu 2026) ketiban source='command' random. Sudah dibersihkan (lihat plan.md Fase
// DI): 295 baris korup dibackfill ulang dari Yahoo asli / dihapus kalau tanggal libur bursa.
// JANGAN dihidupkan lagi -- kalau butuh snapshot demo, pakai source-tag yang TIDAK bentrok
// dengan key data historis asli.

// Tiga pekerjaan mingguan di bawah DICEK TIAP JAM; --if-stale membuatnya jalan sekali per pekan (mulai Minggu
// 01:00 WIB) dan menyusul bila laptop mati/tidur. Slot tunggal mingguan dulu membuat data latih macet 30 Agu - 3 Des 2026.
// WEEKLY PRICE HISTORY REFRESH: data/stocks/*.csv (sumber fitur teknikal training V6A/V6B/BUMI/DEWA)
// ternyata tidak pernah dijadwalkan sama sekali -- ditemukan mentok ~2026-04-22 saat verifikasi
// Fase N (retrain otomatis sudah aman tapi belum benar-benar menyerap harga terbaru). Dijadwalkan
// 1 jam SEBELUM retrain-volatile di bawah supaya kedua jalur retrain (volatile Minggu 02:00,Berjalan lebih dulu
// daripada kedua latih ulang (mereka menunggu data pekan ini segar).
Schedule::command('prediction:refresh-price-history --if-stale')
    ->hourlyAt(0)
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/refresh-price-history.log'));

// HARGA UNTUK PREDIKSI (bukan data latih): disegarkan sekali per hari bursa tutup. Dicek tiap jam supaya tetap
// terambil walau laptop mati/tidur pada 16:30; `--if-stale` membuat pengambilan hanya terjadi sekali.
Schedule::command('prediction:refresh-serving-prices --if-stale')
    ->hourly()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/refresh-serving-prices.log'));

// PENCATAT TEBAKAN HARIAN (PRED1 P0): cek tiap jam dengan --if-stale; hanya jalan setelah
// salinan harga hari itu tersedia (refresh.json) dan belum tercatat untuk penutupan terakhir.
Schedule::command('prediction:log-daily --if-stale')
    ->hourlyAt(15)
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/prediction-log-daily.log'));

// WEEKLY ML RETRAIN: model khusus saham volatil BUMI/DEWA.
// Aman/idempotent: command skip otomatis jika belum ada data baru sejak training terakhir.
Schedule::command('prediction:retrain-volatile --if-stale')
    ->hourlyAt(20)
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/retrain-volatile.log'));

// AUTO-RECOVERY: setiap 30 menit, cek apakah scheduler.log stale (proxy scheduler/DB sempat mati)
// dan otomatis backfill berita untuk rentang yang terlewat -- supaya outage MySQL/scheduler tidak
// perlu ditambal manual tiap kali ketahuan (sudah 2x terjadi: 2026-07-10..13, 2026-07-18..19).
Schedule::command('news:auto-recover-gap')
    ->everyThirtyMinutes()
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// FUNDAMENTALS SYNC: mingguan (fundamental tidak berubah harian) -- menggantikan
// FundamentalStockSeeder yang cuma snapshot sekali (2025-12-31, ditemukan basi saat audit
// 2026-07-20 -- harga BBCA saja sudah bergerak -11% sejak itu, PBV/PER yang tampil salah).
Schedule::command('stocks:sync-fundamentals')
    ->weekly()
    ->mondays()
    ->at('06:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// WEEKLY ML RETRAIN: model produksi V6A/V6B (10 saham resmi). Sebelumnya beku sejak 2026-06-21/22
// tanpa jadwal retrain sama sekali (ditemukan saat audit 2026-07-20) -- berbeda dari BUMI/DEWA yang
// sudah punya prediction:retrain-volatile. Dicek tiap jam pada menit ke-40. Aman/idempotent: command skip otomatis jika belum ada data baru.
Schedule::command('prediction:retrain-production --if-stale')
    ->hourlyAt(40)
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/retrain-production.log'));

// MARKET ALERTS -- ingest ringkasan saham EOD IDX (seluruh ~960 emiten) untuk halaman
// /market-alerts (volume tak wajar, gap harga, arus asing). IDX rilis ~18:05 WIB; jalan 18:35
// weekday memberi jeda aman. Sumbernya scraper curl_cffi (quant/idx_market/fetch_stock_summary.py)
// yang menembus Cloudflare -- kalau suatu saat diblok, backfill manual: idx:fetch-daily-summary --file=.
// DESKRIPTIF saja, tidak masuk pipeline prediksi/DSS.
Schedule::command('idx:fetch-daily-summary')
    ->weekdays()
    ->dailyAt('18:35')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// AUTO-RECOVER: kalau Mac tidur pas 18:35 dan fetch malam kelewat, run pagi ini menambal
// hari bursa yang hilang (5 hari bursa terakhir sebelum hari ini). Idempotent -- kalau semua
// sudah lengkap, tidak ada request ke IDX. Setara news:auto-recover-gap untuk berita.
Schedule::command('idx:fetch-daily-summary --recover')
    ->weekdays()
    ->dailyAt('08:30')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// HARGA HARIAN SEMUA SAHAM (15 Des 2026): stock_prices hanya disegarkan Yahoo untuk ~130 saham aktif, sisanya (~780)
// berhenti 7 Des. Isi dari idx_daily_summaries setelah fetch IDX (18:35 / recover 08:30). Hanya menambah tanggal
// baru, tidak menimpa; kode dengan selisih close >2% (kemungkinan split) dan karantina SC0 dilewati.
Schedule::command('prices:sync-idx-summary --write')
    ->weekdays()
    ->dailyAt('18:50')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));
Schedule::command('prices:sync-idx-summary --write')
    ->weekdays()
    ->dailyAt('08:40')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// KSEI OWNERSHIP -- komposisi kepemilikan asing/lokal bulanan. KSEI rilis awal bulan untuk data
// bulan sebelumnya; coba tiap hari tanggal 1-10 jam 09:00 (command idempotent, skip kalau sudah ada).
Schedule::command('ksei:fetch-ownership')
    ->monthlyOn(5, '09:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// LAMAN /evaluasi: menghitung DSS semua saham aktif makan sekitar semenit, terlalu lama untuk sekali buka laman.
// Dihitung di belakang tiap 30 menit; laman hanya membaca hasil terakhir dan menampilkan jam hitungnya.
Schedule::command('evaluasi:refresh')
    ->everyThirtyMinutes()
    ->between('06:00', '22:00')
    ->timezone('Asia/Jakarta')
    ->runInBackground()
    ->withoutOverlapping(30)
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// RAPOR AKURASI (SC2, 2026-12-08): catat pick ke log append-only /rapor. 19.00 setelah forward-basket 18.30;
// 08.45 sapuan cadangan sebelum batas 09.00 (Mac sering tidur sore). Idempoten, sumber hanya dibaca.
foreach (['08:45', '19:00'] as $raporAt) {
    Schedule::command('rapor:collect --write')
        ->weekdays()
        ->dailyAt($raporAt)
        ->timezone('Asia/Jakarta')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/scheduler.log'));
}

// Hasil 1/3/5/10 hari; data IDX harian masuk manual, jadi yang telat terisi di run berikutnya.
Schedule::command('rapor:evaluate --write')
    ->weekdays()
    ->dailyAt('19:15')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// EFEK BERITA (SC3, 2026-12-08): hitung ulang /berita-efek seminggu sekali. Hanya membaca DB,
// hasil ke storage/app/sc3/. Aturan studi: docs/research/SC3_PROTOCOL.md.
Schedule::command('news:sc3-effect')
    ->saturdays()
    ->at('09:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// RADAR ARA (SC4, 2026-12-08): hitung ulang angka masa lalu di /radar-ara seminggu sekali. Hanya membaca DB,
// hasil ke storage/app/sc4/. Daftar radar harian dihitung saat halaman dibuka. Aturan: docs/research/SC4_PROTOCOL.md.
Schedule::command('radar:sc4-ara')
    ->saturdays()
    ->at('09:15')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// JEJAK DANA BESAR (SC5, 2026-12-08): hitung ulang angka masa lalu di /jejak-dana seminggu sekali. Hanya membaca
// DB, hasil ke storage/app/sc5/. Daftar harian dihitung saat halaman dibuka. Aturan: docs/research/SC5_PROTOCOL.md.
Schedule::command('radar:sc5-jejak')
    ->saturdays()
    ->at('09:30')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// FUNDAMENTAL SC1 (2026-12-08, untuk /screener dan /skor-saham): mingguan, SETELAH stocks:sync-fundamentals
// 06:00 agar angka SC1 (yang dicek konsistensinya) yang berlaku. Batal menulis bila >20% kode gagal diambil.
Schedule::command('stocks:sc1-fundamentals --write')
    ->mondays()
    ->at('07:00')
    ->timezone('Asia/Jakarta')
    ->runInBackground()
    ->withoutOverlapping(120)
    ->appendOutputTo(storage_path('logs/scheduler.log'));

// CADANGAN DATA: database + storage/app, sekali sehari. Dicek tiap jam supaya menyusul bila laptop mati.
// Tujuan dan cara memulihkan: docs/CADANGAN_DATA.md.
Schedule::command('backup:data --if-stale')
    ->hourlyAt(10)
    ->runInBackground()
    ->withoutOverlapping(60)
    ->appendOutputTo(storage_path('logs/scheduler.log'));
