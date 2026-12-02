# Perbandingan 6 aturan jual pada semua trade `trades` (2026-12-02) — DESKRIPTIF

Skrip: `python3 quant/research_exit_variants.py <out.json>`. Bukan uji lolos/gagal dan tidak mengubah aturan terkunci
(`LOCKED_RULE` = trailing 5% → 2,5% setelah +10%; tanggal kunci 2026-12-01).

## Aturan (tafsir)
`TP3 tanpa stop` jual di +3% (tahan maks 40 bar) · `TP3 + stop 5%` · `T5->2` / `T5->2,5` (terkunci) / `T5->3` = trailing 5% yang
merapat ke 2 / 2,5 / 3% setelah puncak ≥ +10% · `T3 langsung` = trailing 3% sejak masuk, tanpa merapat.
Bar harian konservatif (stop dicek dulu; gap buka di bawah stop = keluar di open), biaya 0,8%, maks 40 bar.
Masuk di harga catatan trade (= close hari sinyal) skala-disesuaikan aksi korporasi. Posisi belum selesai dinilai di close terakhir.
Baseline: entri ACAK semua saham likuid 2021-01 s/d 2025-11 (7.707 event, satu per saham per 5 bar).

## Hasil — semua simulasi unik (621 sinyal; `is_real=0`; satu sinyal = satu baris)

| Aturan | rata-rata net | menang | PF | CI 95% (klaster minggu) | 5% terburuk | terburuk |
|---|---|---|---|---|---|---|
| T3 langsung | −0,06% | 34,6% | 0,98 | −1,32 … +1,29 | −6,3 | −15,8 |
| T5→2 | +0,10% | 36,6% | 1,03 | −1,30 … +1,52 | −6,7 | −15,8 |
| **T5→2,5 (terkunci)** | **+0,05%** | 36,6% | 1,01 | −1,33 … +1,45 | −6,7 | −15,8 |
| T5→3 | +0,13% | 36,6% | 1,04 | −1,32 … +1,63 | −6,7 | −15,8 |
| TP3 + stop 5% | **−1,10%** | 57,8% | 0,59 | −1,90 … −0,33 | −6,5 | −15,8 |
| TP3 tanpa stop | +0,59% | 92,8% | 1,31 | −0,38 … +1,34 | **−15,7** | **−54,7** |

Baseline acak 2021–2025 (tanpa keunggulan entri): T3 −0,61 · T5→2 −0,56 · T5→2,5 −0,55 · T5→3 −0,54 · TP3+stop −0,78 · TP3 tanpa stop −0,38
(semua CI di bawah nol).

Per strategi (rata-rata net, T5→2,5): gabungan (n 507) −0,39 · momentum (23) +1,33 · legacy_stock_only (35) +0,83 ·
legacy_ab_ac (28) +4,10 · ai_tp30 (13) +9,61 · bottom_rebound (17) 0,00 · bottom_to_top (11) −2,35.
Strategi kecil (n ≤ 35) tidak bisa dibedakan dari kebetulan; ai_tp30 dan legacy adalah kelompok yang dulu dipilih setelah melihat hasil.

## Tafsir jujur
- **2% vs 2,5% vs 3% tidak bisa dibedakan** (selisih ≤ 0,08 poin; lebar CI ±1,4). Tidak ada alasan mengganti aturan terkunci.
- Aturan jual **tidak menciptakan keunggulan**: pada entri acak semuanya rugi 0,4–0,8% (biaya + whipsaw). Trailing hanya membentuk ulang distribusi.
- **TP3 tanpa stop** terlihat paling "enak" (menang 93%) tetapi itu ilusi frekuensi: ekor kirinya −15,7% (5% terburuk) dan −54,7% (terburuk);
  CI-nya memuat nol dan di entri acak rugi. **TP3 + stop 5%** terburuk (rugi bermakna): stop sering kena sebelum +3%.
- **T3 langsung** (trailing 3% sejak awal) dan trailing berjenjang hasilnya setara; saham ATR ~7–8%/hari membuat stop tipis terkena noise.
- Keterbatasan: bar harian. Mesin 5 menit di chart menaikkan stop di dalam hari, sehingga lebih sering keluar lebih cepat daripada simulasi ini.

## Jebakan data yang ditemukan saat membuat ini
1. `entry_price` di `trades` adalah harga MENTAH, sedangkan `load_prices_fresh()` memakai bar yang disesuaikan aksi korporasi
   (ENRG 2026-09-30 dan 2026-08-14, INET, PACK, COCO, SINI, VKTR, BNBR). Tanpa menyamakan skala, 25% trade punya celah palsu dan hasil trailing
   tampak −3% (padahal ±0%). Skrip ini menskalakan entry dengan rasio (disesuaikan ÷ mentah) di hari masuk.
2. Membuang posisi yang belum selesai membuat "TP3 tanpa stop" tampak +1,26% (CI di atas nol); dinilai di harga terakhir menjadi +0,59% (CI memuat nol).
3. Sekitar 8% harga keluar trade gabungan (dan 23–33% di legacy/ai_tp30) berada di luar rentang harga hari itu menurut data pasar sekarang
   (mis. #340 BUMI keluar 339,08 pada 28 Jan 2026 saat harga beku di 294, ARB). Harga keluar lama itu tidak bisa dieksekusi.
