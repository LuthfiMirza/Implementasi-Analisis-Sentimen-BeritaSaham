# Laporan PRED1 — T8 (P3b: Satu Kali Uji Akhir Peringkat Relatif 2023–2026)

Tanggal: 7 Des 2026

> **VONIS TERKUNCI: TIDAK LULUS (`3/6` gerbang lulus; G1, G3, dan G6 gagal).**
> Dijalankan **tepat satu kali** setelah audit T1–T7 selesai, tanpa mengubah `quant/research_pred1/p3_ranking.py`, fitur, universe, atau setelan apa pun, dan tidak diulang.

## 1. Perintah yang Dijalankan & Artefak Keluaran

- **Perintah (dari `laravel-app/`):**
  `python3 quant/research_pred1/p3_ranking.py --mode final --run-final-test`
- **Exit code:** `0` (durasi 1m47s)
- **Berkas keluaran:** `output/research_pred1/p3_final_test_summary.json`
- **Dataset beku T4:** `freeze_date_inclusive = 2026-12-07`, `dataset_sha256 = 098ceafbf75d2e7b6849b9b5f3ced74be0b1a5b18043c6127503c2f32b80a2ae`
- **Perubahan kode pada `p3_ranking.py`:** **tidak ada** (identik dengan versi yang lolos audit T7).

## 2. Cakupan Uji Akhir & Fold Walk-Forward (`purge = 20` hari bursa)

- Panel layak penuh (`2001–2026`): `431.630` baris lintas `507` emiten (`428.332` berlabel, `446` baris label dikeluarkan karena lonjakan harian `> 35%`).
- Eksekusi uji akhir (`Jan 2023 – 7 Des 2026`): **`46` periode** 20 hari bursa (`460` posisi), turnover rata-rata **`60,22%`**/periode, `1` skip ARA, `0` skip missing entry, `0` delayed exit, **`0` posisi** yang mengalami lonjakan harian `> 35%` selama periode pegang.

| Tahun Uji | Latih s/d | Uji | Purge Gap (hari bursa) | Baris Latih | Baris Uji |
|---:|---|---|---:|---:|---:|
| 2023 | 2001-08-15 .. 2022-12-02 | 2023-01-02 .. 2023-12-29 | 20 | 300.432 | 29.436 |
| 2024 | 2001-08-15 .. 2023-11-29 | 2024-01-02 .. 2024-12-30 | 20 | 330.066 | 28.816 |
| 2025 | 2001-08-15 .. 2024-11-28 | 2025-01-02 .. 2025-12-30 | 20 | 358.551 | 33.333 |
| 2026 | 2001-08-15 .. 2025-11-28 | 2026-01-02 .. 2026-12-07 | 20 | 391.258 | 36.655 |

## 3. Perbandingan Kinerja Uji Akhir (`2023–2026`, setelah biaya `0,8%` turnover)

| Strategi / Pembanding | Return Total (2023–2026) | Rata-rata per Periode 20 Hari | Catatan |
|---|---:|---:|---|
| **Model P3 (`HistGradientBoostingRegressor`)** | **+75,87%** | **+1,64%** | Max DD harian **−37,77%** (akhir periode −27,49%), turnover 60,22% |
| (a) Universe sama bobot (gross) | −9,40% | +0,09% | Selisih rata-rata model vs (a): **+1,55%**/periode |
| (b) 1.000 portofolio acak 10 saham (net) | −39,93% (median) | — | Model berada di persentil **100,0** |
| (c) Momentum polos 120 hari (net) | −4,55% | +1,05% | Selisih rata-rata model vs (c): **+0,59%**/periode |
| (d) IHSG | −22,49% | — | — |

## 4. Evaluasi Gerbang Terkunci G1–G6 (§8 & §10 D2)

| Gerbang | Syarat Terkunci | Hasil Uji Akhir | Putusan |
|---|---|---|---|
| **G1** | Rata-rata kelebihan per periode vs (a) `> 0` DAN batas bawah CI95 bootstrap blok `> 0` | Rata-rata `+1,55%`, CI95 `[−0,35%, +3,52%]` (`ci95_low = −0,003523 ≤ 0`) | **GAGAL** |
| **G2** | Kelebihan vs (a) positif di `≥ 3` dari 4 tahun kalender | **4 / 4** tahun positif (`2023: +0,59%`, `2024: +0,16%`, `2025: +2,20%`, `2026: +3,59%`) | **LULUS** |
| **G3** | Mengalahkan momentum polos (c): selisih rata-rata `> 0` DAN positif di `≥ 3` dari 4 tahun | Rata-rata `+0,59%`, tetapi hanya **2 / 4** tahun positif (`2023: +1,08%`, `2024: −1,30%`, `2025: −5,63%`, `2026: +9,72%`) | **GAGAL** |
| **G4** | Persentil `≥ 95` terhadap 1.000 portofolio acak | Persentil **100,0** (return total & rata-rata per periode) | **LULUS** |
| **G5** | Kelebihan tetap `> 0` setelah membuang 5 posisi terbaik | Rata-rata excess per posisi tanpa 5 terbaik **`+0,60%`** (`460` posisi) | **LULUS** |
| **G6** | Drawdown harian terdalam `≤ 35%` (keputusan D2) | Max DD harian **`−37,77%`** (`> 35%`; akhir periode `−27,49%`) | **GAGAL** |

**VONIS AKHIR P3 (T8): TIDAK LULUS.**
Sesuai §8: tidak memenuhi seluruh syarat G1–G6 (gagal G1 karena CI95 memuat nol pada 46 periode, gagal G3 karena hanya unggul atas momentum polos di 2/4 tahun dan bergantung besar pada lonjakan 2026 `+9,72%`, serta gagal G6 karena drawdown harian `−37,77% > 35%`). **Tidak ada perubahan fitur/universe/setelan dan tidak ada uji ulang pada data yang sama; riset arah berbasis harga/volume ditutup.**

## 5. Keterbatasan Wajib (§6)

1. **Bias bertahan hidup (survivorship bias):** daftar saham diambil dari `idx_daily_summaries` tahun 2026 sehingga hanya mencakup emiten yang masih tercatat pada 2026; hasil absolut (`+75,87%`) cenderung terlalu optimistis.
2. **Kesalahan aksi korporasi Yahoo Finance:** `446` baris label pada panel 2001–2026 yang tercemar lonjakan harian `> 35%` dikeluarkan dari label (tidak diperbaiki tangan); `0` dari `460` posisi pegang pada uji akhir mengalami lonjakan harian `> 35%`.
3. **Daya uji terbatas (§8):** hanya `46` periode 20 hari pada `2023–2026`.
