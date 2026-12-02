# DD1 — Pantulan setelah jatuh dalam dari high 20 hari (protokol terkunci)

Dikunci: **2026-12-02**, SEBELUM skrip dijalankan. Skrip: `quant/research_dd1_deep_drawdown_bounce.py`.
Jalankan **sekali**; hasil apa pun dicatat, termasuk gagal. Tidak ada parameter yang disetel setelah melihat hasil.

## Asal ide (bedah 641 trade di tabel `trades`, 2 Des 2026)
Dari 641 trade tertutup, hanya 6 yang `is_real=1`; 635 adalah simulasi/backtest/paper. Angka lama `pnl_percent`
(+3,57% rata-rata, menang 65%) menggelembung oleh cara keluar. Dengan ukuran seragam (masuk open hari berikutnya,
keluar close hari ke-3, net biaya 0,8%) rata-ratanya **+0,60%**, menang 49,8% (619 sinyal unik). Temuan lain:
- 10 trade terbaik = 96% dari total untung; tanpa 10 itu rata-rata ≈ +0,03%.
- Di antara 23 fitur teknikal/tekanan/waktu, hanya `dd20` (kedalaman turun dari high 20 hari) yang lolos koreksi
  banyak-uji (BH q = 0,012) dan konsisten di dua paruh waktu. Zona dd20 ≤ −30%: n = 228, rata-rata +2,57%, menang 55,7%.
  Tidak monoton: zona −25…−10% justru negatif.
- Proksi tekanan jual-beli (rasio volume, volume naik-vs-turun, posisi close, aliran asing), hari dalam seminggu, dan
  rezim IHSG tidak membedakan pemenang dari pecundang.
Semua ini ditemukan di data yang SAMA (Des 2025–Des 2026, kelompok saham yang itu-itu saja, satu kejadian crash 16 Okt),
jadi hanya hipotesis. Uji ini memakai periode dan saham lain.

## Hipotesis (H1)
Membeli di open hari berikutnya setelah close dengan dd20 ≤ −30% dan menjual di close hari ke-3 menghasilkan net positif,
dan lebih baik daripada saham dengan volatilitas setara tetapi penurunan lebih dangkal.

## Data & semesta
- Harga harian `stock_prices` (`yahoo_history_incremental`) lewat `run_forward.load_prices_fresh()`, memakai
  `price_adjustments.json`. Tanpa baris `seed`.
- **Periode uji utama (di luar sampel waktu):** tanggal sinyal 2021-01-04 s/d 2025-11-28 (sebelum trade pertama di tabel).
- **Dikeluarkan dari uji utama (asal ide):** BUMI, DEWA, ENRG, RAJA, BRPT.
- Likuid: median nilai transaksi (close×volume) 60 hari sebelum t ≥ Rp20 miliar; close t−1 ≥ 50.
- Buang event bila dalam 21 hari sampai t ada |return harian| > 40% (batas ARB IDX 35%, jadi itu aksi korporasi/data rusak).

## Definisi
- `dd20(t)` = close(t) / max(high, 20 hari bursa t−19..t) − 1.
- `atr14(t)` = rata-rata (high−low)/close 14 hari t−13..t, dalam %.
- **Sinyal uji:** dd20(t) ≤ −30%. Satu event per saham per 5 hari bursa (yang pertama).
- **Masuk:** open hari t+1. **Keluar:** close hari t+3. **Hasil:** `(close[t+3]/open[t+1] − 1)×100 − 0,8` (biaya round-trip).
  Event tanpa data sampai t+3 dibuang.

## Kontrol
- **Kontrol B (utama, volatilitas setara):** dd20(t) di (−20%, −10%], atr14(t) ≥ median atr14 event uji, likuid,
  satu event per saham per 5 hari, hasil dihitung sama persis.
- Kontrol A (info): semua hari likuid di semesta yang sama.

## Kriteria lolos (semua harus terpenuhi, atas uji utama)
1. Rata-rata net > 0 dan batas bawah CI 95% (bootstrap klaster per minggu tanggal sinyal, 5.000 kali, seed 12345) > 0.
2. Rata-rata uji − rata-rata kontrol B ≥ 1,0 poin persen.
3. Rata-rata net > 0 di ≥ 3 tahun kalender yang masing-masing ≥ 20 trade.
4. Tetap > 0 setelah membuang tanggal sinyal dengan event terbanyak.
5. Tetap > 0 setelah membuang 2% hasil terbaik (pagar anti-outlier; untung lama terkonsentrasi di segelintir trade).
6. n event ≥ 100.

Jika satu saja gagal → H1 **tidak terbukti**; tidak boleh mengubah ambang/jeda/horizon untuk "mencari yang lolos".

## Hanya dilaporkan (bukan penentu lolos)
- Varian dengan filter tren IHSG (MA50 > MA200 pada t).
- Lima saham asal ide pada 2021–2025 (hanya OOS waktu).
- Periode referensi 2025-12-01 s/d data terakhir semua saham (sebagian besar data penemuan, jadi bukan bukti).
- Keluar dengan aturan jual terkunci chart (stop awal 5%, 2,5% setelah +10%, maks 40 hari, versi harian konservatif,
  masuk open t+1), net biaya 0,8%.

## HASIL (dijalankan sekali, 2026-12-02) — H1 TIDAK TERBUKTI

Uji utama: sinyal 2021-01-04 s/d 2025-11-28, semua saham likuid kecuali 5 saham asal ide.

| | n | rata-rata net | median | menang | CI 95% (klaster minggu) |
|---|---|---|---|---|---|
| Uji: dd20 ≤ −30% | 210 | **+1,18%** | −0,80% | 46,7% | −0,70 … +3,12 |
| Kontrol B: dd20 −20…−10%, volatilitas setara | 287 | −1,35% | −1,89% | 38,3% | −2,53 … −0,18 |
| Kontrol A: semua hari likuid | 35.157 | −0,80% | −1,08% | 36,6% | (tidak dihitung) |

Per tahun (uji): 2021 −5,41 (n 3) · 2022 −2,23 (n 55) · 2023 −0,42 (n 40) · **2024 +4,01 (n 38) · 2025 +3,39 (n 74)**.
Tanpa klaster terbesar (27 Okt 2025, 5 event): +1,16%. Tanpa 2% hasil terbaik: +0,40% (CI −1,31 … +2,18).

Kriteria: 1 **gagal** (CI memuat nol) · 2 lolos (selisih +2,53) · 3 **gagal** (hanya 2 tahun positif) · 4 lolos · 5 lolos · 6 lolos.
**LOLOS = tidak.**

Hanya dilaporkan (bukan penentu):
- Dengan filter tren IHSG: n 140, +1,15% (CI −0,72 … +3,03); tanpa filter: n 70, +1,24% (CI −2,73 … +5,44). Filter tidak menambah apa pun di sini.
- Lima saham asal ide, 2021–2025: n 28, +0,84% (CI −3,13 … +4,69), terlalu sedikit untuk disimpulkan.
- **Referensi 2025-12 s/d kini, SEMUA saham likuid: n 532, −0,20%** (CI −2,53 … +2,23). Pada periode yang sama dengan penemuan (+2,57% di trade), pola ini TIDAK ada di saham lain. Keuntungan di 641 trade datang dari saham tertentu (ENRG, RAJA, DEWA, BUMI), bukan dari pola yang berlaku umum.
- Keluar aturan jual terkunci chart (harian konservatif): n 210, +0,21%, median −3,11%, menang 37,1%.

### Tafsir jujur
- Ada efek **relatif**: saham yang jatuh dalam (≥30%) lebih baik 2,5 poin daripada saham sama-volatil yang jatuhnya dangkal. Tetapi efek absolutnya tidak terbukti positif, dan tanda-tandanya bergantung rezim (2021–2023 negatif, 2024–2025 positif).
- Kontrol B (−1,35%) dan Kontrol A (−0,80%) negatif: menahan saham volatil 2–3 hari tanpa alasan kalah oleh biaya 0,8%. Itu garis dasar yang harus dikalahkan, dan pola ini belum mengalahkannya dengan meyakinkan.
- Ini konsisten dengan PC1 (antrean beli di support setelah crash gagal) dan riset intraday sebelumnya.
- Bagian bedah 641 trade (profil pemenang/pecundang, 23 fitur, konsentrasi untung) adalah analisis eksploratori satu kali (bukan skrip terkunci di repo); hanya DD1 yang direproduksi lewat skrip.
