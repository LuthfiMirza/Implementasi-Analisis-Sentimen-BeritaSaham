# Protokol Uji Maju: Tanda Beli Manual + Trailing Stop Terkunci

> **Dikunci**: 1 Desember 2026 · **Kode**: `App\Services\Trading\ChartTrailingStopService::LOCKED_RULE`
> Ditampilkan di chart trade (`/trades/{id}`), tabel "Tanda saya", kolom "Aturan terkunci".

## Aturan jual (tidak boleh diubah)

- Trailing **5%** dari puncak tertinggi sejak titik beli.
- Setelah puncak mencapai **+10%** dari harga beli, jarak dirapatkan jadi **2,5%**. Stop tidak pernah turun.
- Pemicu: harga **menyentuh** level stop (low bar). Buka gap di bawah stop = jual di harga buka.
- Level stop dibulatkan ke bawah sesuai fraksi harga BEI. Data 5 menit; kalau tidak ada, 15 menit, lalu harian.
- Hasil belum termasuk biaya (beli+jual sekitar 0,4–0,8%).

## Kenapa aturan ini

Dipilih 1 Des 2026 setelah melihat 5 tanda Beli BUMI (4–11 Nov 2026), satu gelombang naik yang sama.
Angka di tanda-tanda itu (5%→2,5% @+10%: rata-rata +9,3%) **bukan bukti** karena aturan dipilih sesudah
melihat hasilnya. Varian yang terlihat lebih bagus di data itu (mis. 5%→2% @+15%: +13,4%) sengaja
TIDAK dipilih supaya tidak mencocok-cocokkan.

## Apa yang dihitung sebagai uji maju

- Hanya tanda **Beli** dengan tanggal candle **≥ 2 Des 2026** dan **dipasang paling lambat 3 hari** setelah
  tanggal candle itu (dipasang saat kejadian, bukan sambil melihat chart yang sudah jadi).
- Tanda lama / tanda yang dipasang belakangan tetap boleh dipakai untuk belajar pola, tapi tidak dihitung.
- Tiap tanda Beli diberi **pola** (kolom Catatan, mis. "jenuh jual", "hijau kuat", "pantul MA20") supaya
  hasil bisa dibandingkan per pola.

## Kapan dinilai

Setelah **20–30 tanda uji maju**. Yang dilihat: rata-rata per trade setelah biaya, % untung, rugi terbesar,
dan apakah hasilnya datang dari banyak trade atau cuma 1–2 trade besar. Sebelum itu, angka berapa pun
dianggap belum berarti.

## Pemantauan di /trades (ditambahkan 2 Des 2026; aturan di atas TIDAK berubah)

Tanda Beli uji maju dicerminkan ke tabel `trades` sebagai **PAPER**: `strategy_label = tanda_manual_maju`, `is_real = false`,
catatan memuat `[tanda#ID]`. Badge di /trades: "TANDA MANUAL MAJU (PAPER)". Sumber kebenaran evaluasi tetap tanda itu sendiri dan jurnal /pola.

- **Kapan dicerminkan:** saat tanda dipasang / digeser / dihapus di chart, dan sapuan terjadwal `trades:sync-forward-marks`
  (hari bursa 16:40 setelah arsip 5 menit, cadangan 18:45).
- **Syarat tanda sama persis** dengan uji maju di atas (`ChartAnnotation::isForward()`). Trade dibuat setelah ada data intraday hari itu;
  aturan "terisi" sama dengan jurnal (bar pertama yang memuat harga tanda, atau bar terakhir hari itu bila tak tersentuh).
- **Ditutup otomatis** oleh trailing terkunci pada harga & jam keluar simulasi (`result = trailing_stop`). Trade yang sudah closed tidak pernah diubah.
  Trade open ikut bergeser bila tandanya digeser, dan dihapus bila tandanya dihapus.
- P&L di /trades belum termasuk biaya (sama dengan jurnal). Ukuran paper tetap 100 lembar. Tidak menyentuh trade riil, order, atau Telegram.
- Tidak masuk kartu ringkasan resmi (itu hanya `gabungan`); terlihat di cakupan "semua".
