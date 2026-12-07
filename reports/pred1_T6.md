# Laporan PRED1 — T6 (P2: Peringatan Gejolak 5 Hari — Aturan Terkunci)

Tanggal: 7 Des 2026

## 1. File yang Diubah / Dibuat

**Baru:**
- `quant/research_pred1/p2_volatility.py` — studi P2 berbasis data beku T4 dengan aturan terkunci §7 (universe per tanggal `t` data `≤ t`: median nilai transaksi 20 hari `≥ Rp10 M`, `close ≥ Rp100`, `≥ 252` bar; target `|close_adj(t+5)/close_adj(t) - 1| ≥ 5%`; kandidat A peringkat `atr14_pct` 20%/40%/40% vs kandidat B Random Forest setelan produksi V6A walk-forward `purge=5` hari bursa + verifikasi `label_exit_date < test_start`).
- `quant/research_pred1/test_p2_volatility.py` — tes unit pembagian 20%/40%/40%, invariansi point-in-time multi-saham (termasuk bahwa lonjakan >35% setelah `t` tidak mengubah rank/tier pada `t`), jarak purge 5 hari bursa, aturan pilih B vs A, gerbang lulus 4/4 tahun, dan gerbang ±5 poin tampilan frekuensi.
- `output/research_pred1/p2_volatility_summary.json` — hasil lengkap studi P2.

**Tidak diubah (karena P2 GAGAL gerbang terkunci):**
- `/rencana-trade` (`RencanaTradeController.php`, `app/Services/RencanaTrade/*`, `resources/views/rencana-trade/index.blade.php`) — tidak diubah sama sekali.

## 2. Hasil Uji P2 (Data Beku T4 `2026-12-07`, `dataset_sha256 = 098ceafbf75d2e7b6849b9b5f3ced74be0b1a5b18043c6127503c2f32b80a2ae`)

- **Cakupan panel 2019–2026:** `183.644` baris universe layak (`464` emiten), `183.224` baris berlabel valid, **`15`** baris label pada panel 2019–2026 dikeluarkan karena lonjakan harian `> 35%` (tidak diperbaiki tangan).

### 2.1 Pemilihan Kandidat A (aturan ATR14%) vs Kandidat B (model RF V6A walk-forward, purge 5)

Syarat memilih B: `freq(tinggi, B) − freq(tinggi, A) ≥ +3,0 pp` pada `≥ 3` dari 4 tahun (2023–2026).

| Tahun | Tinggi A | Tinggi B | Selisih (B − A) | B unggul ≥ 3 pp? |
|---|---:|---:|---:|---|
| 2023 | 48,01% | 48,77% | +0,77 pp | Tidak |
| 2024 | 47,18% | 48,27% | +1,09 pp | Tidak |
| 2025 | 58,07% | 60,68% | +2,61 pp | Tidak |
| 2026 | 70,69% | 70,74% | +0,05 pp | Tidak |

**Keputusan pemilihan:** B menang `≥ 3 pp` pada **0 dari 4 tahun** → **Kandidat A (aturan polos ATR14%, tanpa model ML) terpilih.**

### 2.2 Uji Gerbang Terkunci pada Kandidat A (Syarat: setiap tahun 2023–2026 `tinggi ≥ 1,5 × semua` DAN `rendah ≤ 0,75 × semua`)

- Perkiraan awal 2019–2022 (Kandidat A, `87.035` baris, `993` hari): `semua = 35,39%`, `tinggi = 54,45%` (`1,54×`), `sedang = 37,95%`, `rendah = 22,95%` (`0,65×`).

| Tahun | Hari | Rata-rata Saham/Hari | Semua (`≥5%`) | Tinggi (rasio) | Sedang | Rendah (rasio) | Syarat `≥1,5×` | Syarat `≤0,75×` | Selisih Tinggi vs 2019–2022 | Status Tahun |
|---|---:|---:|---:|---:|---:|---:|---|---|---:|---|
| 2023 | 239 | 90,8 | 26,66% | 48,01% (**1,80×**) | 27,08% | 15,18% (**0,57×**) | LULUS | LULUS | −6,44 pp (>5 pp) | **LULUS** |
| 2024 | 237 | 93,2 | 29,00% | 47,18% (**1,63×**) | 30,53% | 18,08% (**0,62×**) | LULUS | LULUS | −7,27 pp (>5 pp) | **LULUS** |
| 2025 | 236 | 112,1 | 39,36% | 58,07% (**1,48×**) | 45,31% | 23,75% (**0,60×**) | **GAGAL** | LULUS | +3,62 pp | **GAGAL** |
| 2026 | 219 | 118,4 | 50,30% | 70,69% (**1,41×**) | 56,04% | 34,04% (**0,68×**) | **GAGAL** | LULUS | +16,24 pp (>5 pp) | **GAGAL** |

**VONIS TERKUNCI P2: GAGAL (`2/4` tahun lolos syarat `≥ 1,5×`; `4/4` tahun lolos syarat `≤ 0,75×`).**
- Catatan deskriptif (bukan alasan melonggarkan gerbang): pemisahan antara tingkat `tinggi` dan `rendah` tetap konsisten `> 2×` tiap tahun (`48% vs 15%`, `47% vs 18%`, `58% vs 24%`, `71% vs 34%`), namun ketika volatilitas pasar melonjak pada 2025–2026 (`freq_all = 39,4%` dan `50,3%`), batas rasio `1,5×` menuntut `75,5%` pada 2026 yang tidak tercapai baik oleh A (`70,7%`) maupun B (`70,7%`).
- **Kepatuhan §2 butir 7 & §7:** tidak ada penyetelan ulang ambang, dan fitur peringatan gejolak **tidak dipasang** di `/rencana-trade`.

### 2.3 Keterbatasan Wajib (§6)

1. **Bias bertahan hidup:** universe berasal dari emiten yang masih tercatat pada 2026 (`idx_daily_summaries`).
2. **Aksi korporasi Yahoo Finance:** `15` baris label pada panel 2019–2026 (dari `1.169` lonjakan `> 35%` seluruh histori) dikeluarkan dari label, tidak diperbaiki tangan.

## 3. Temuan Reviewer yang Diperbaiki

1. **WARNING `jump_excluded_rows`:** sebelumnya menghitung lonjakan sebelum 2019 (`102`); diperbaiki agar hanya menghitung baris di dalam panel 2019–2026 (`15`) dan studi dijalankan ulang.
2. **WARNING uji invariansi multi-saham:** `test_p2_volatility.py` diperluas menjadi 3 saham layak (`LIQ1`, `LIQ2`, `LIQ3`) untuk membuktikan lonjakan >35% pasca `t` pada satu saham tidak mengubah `tier_a` maupun `return_5d_cross_section_rank` lintas saham pada `t`.
3. **NOTE purge per saham:** ditambahkan syarat `label_exit_date < test_start` pada `train_mask` kandidat B.

## 4. Perintah yang Dijalankan dan Keluarannya

1. `cd laravel-app && python3 -m unittest quant/research_pred1/test_p2_volatility.py -v`
   - Exit code: `0` — `Ran 4 tests ... OK`
2. `cd laravel-app && python3 quant/research_pred1/p2_volatility.py`
   - Exit code: `0` — `output/research_pred1/p2_volatility_summary.json` (`selected_candidate: "A"`, `passed: false`, `show_frequency_numbers: false`, `jump_excluded_rows: 15`, seluruh 7 fold walk-forward `purge_gap_trading_days = 5`).
3. `cd laravel-app && git diff app/Http/Controllers/RencanaTradeController.php app/Services/RencanaTrade/ resources/views/rencana-trade/`
   - Exit code: `0` — kosong.

## 5. Evaluasi "Selesai bila"

| Syarat | Status | Bukti |
|---|---|---|
| Uji kandidat A vs B dengan seluruh aturan terkunci §7 pada data beku T4 | LULUS | `output/research_pred1/p2_volatility_summary.json` + `test_p2_volatility.py` (4/4 lulus) |
| Hasil gagal dilaporkan apa adanya tanpa ubah aturan, tanpa pasang di `/rencana-trade` | LULUS | `passed: false`, diff `/rencana-trade` kosong |

## 6. Yang Belum Diuji

- Integrasi UI `/rencana-trade` sengaja tidak dibuat karena P2 gagal gerbang terkunci §7.
