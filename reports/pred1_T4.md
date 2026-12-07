# Laporan PRED1 — T4 (Data Beku untuk Riset T5, T6, T7)

Tanggal: 7 Des 2026

## 1. File yang Diubah / Dibuat

**Diubah:**
- `quant/rebuild_yfinance_ohlcv.py` — menambahkan flag opt-in `--allow-gaps` (default `False`, tidak mengubah perilaku lama) agar saham yang pernah suspensi pada histori `period=max` tidak ditolak atau dipotong historinya, sementara isu gap tetap dicatat di `issues` dan data korup (`missing_price_values`, `weekend_rows_present`, `duplicate_dates_present`, dll.) tetap ditolak.
- `quant/test_rebuild_yfinance_ohlcv.py` — menambahkan tes unit `--allow-gaps`.

**Baru:**
- `quant/research_pred1/.gitignore` (`cache/`, `__pycache__/`, `*.pyc`)
- `quant/research_pred1/__init__.py`
- `quant/research_pred1/data.py` — pengunduh data beku berbasis `idx_daily_summaries` (read-only `SELECT DISTINCT`), pemanggil `rebuild_yfinance_ohlcv.py` `period=max`, perhitungan SHA-256 deterministik, audit lonjakan harian >35%, helper `label_jump_contaminated_mask()`, dan loader read-only terverifikasi manifest.
- `quant/research_pred1/test_data.py` — tes unit normalisasi ticker, batas lonjakan `> 35%` (termasuk ±35% float tolerance & drop −50%), mask kontaminasi label tanpa mengubah harga, SHA-256 & deteksi perubahan berkas, serta proteksi timpa manifest.
- `output/research_pred1/dataset_manifest.json` — ringkasan audit dataset beku (tanpa data mentah OHLCV).
- `quant/research_pred1/cache/` (di-gitignore) — `IHSG.csv`, `stocks/*.csv` (918 emiten), dan `manifest.json` lengkap dengan hash per berkas.

## 2. Ringkasan Dataset Beku

- **Tanggal beku (inklusif):** `2026-12-07` (`--before 2026-12-08`, `period=max`)
- **Aggregate `dataset_sha256`:** `098ceafbf75d2e7b6849b9b5f3ced74be0b1a5b18043c6127503c2f32b80a2ae` (`919` berkas ter-hash)
- **IHSG (`^JKSE`):** berhasil (`8.928` baris, `1990-04-06` s/d `2026-12-07`, SHA-256 `ace3bbbf8eeb449b59bc5dce69b5a8cf3629012864538955099f4707614f8b95`)
- **Universe `idx_daily_summaries`:** `965` kode diminta → **`918` berhasil**, **`47` gagal** (semua `empty_history`, mis. emiten delisting/suspensi panjang `SRIL`, `WSKT`, `RIMO`, `ARMY`, `BTEL`, `GOTOM`, dsb.).
- **10 saham resmi:** seluruh 10 lengkap (`missing_official10: []`).
- **Rentang tanggal saham:** `2000-03-30` s/d `2026-12-07` (`2.945.030` total baris saham diaudit).
- **Audit lonjakan harian > 35%:**
  - `adj_close`: **`1.169`** kejadian lintas `230` emiten (contoh ekstrem: `KOPI` +10.915.284% pada 2007-04-20, `ATIC` +22.822% pada 2018-05-03, `MAPI` +906% pada 2018-05-07, `ELTY` +900% pada 2018-05-02).
  - `close` mentah: `1.154` kejadian lintas `223` emiten.
  - **Perlakuan (terkunci §6):** baris yang jendela label ke depannya `(t, t+horizon]` memuat lonjakan harian `> 35%` **dikeluarkan dari label** lewat `label_jump_contaminated_mask()`, **tidak diperbaiki dengan tangan**.

## 3. Keterbatasan Wajib (§6)

1. **Bias bertahan hidup (survivorship bias):** daftar saham diambil dari `idx_daily_summaries` tahun 2026, sehingga hanya mencakup emiten yang masih tercatat pada 2026; hasil historis cenderung tampak terlalu bagus.
2. **Kesalahan aksi korporasi Yahoo Finance:** harga harian dari Yahoo dapat memuat lonjakan palsu akibat aksi korporasi; lonjakan harian `> 35%` dilaporkan (`1.169` kejadian pada `adj_close`) dan dikeluarkan dari label, tidak diperbaiki dengan tangan.

## 4. Temuan Reviewer yang Diperbaiki

1. `main()` kini tidak menimpa `output/research_pred1/dataset_manifest.json` saat `--cache-dir` diarahkan ke direktori lain.
2. `audit_daily_jumps()` dan `load_all_tickers()` kini hanya membaca saham yang tercantum di `manifest["files_sha256"]` (bukan glob liar).
3. `_inspect_existing_csv()` pada mode resume kini menolak berkas dengan tanggal melebihi `freeze_date`.
4. Fallback CLI `mysql` memindahkan password ke env `MYSQL_PWD` (bukan argumen CLI), dan `test_data.py` ditambah uji drop `-50%`.

## 5. Perintah yang Dijalankan dan Keluarannya

1. `cd laravel-app && python3 quant/research_pred1/data.py --freeze-date 2026-12-07 --workers 4 --force`
   - Exit code: `0` (durasi 1m37s) — `918/965` berhasil, `47` `empty_history`, `IHSG` `8.928` baris, `dataset_sha256 = 098ceafbf75d2e7b6849b9b5f3ced74be0b1a5b18043c6127503c2f32b80a2ae`.
2. `cd laravel-app && python3 -m unittest quant/test_rebuild_yfinance_ohlcv.py quant/research_pred1/test_data.py -v`
   - Exit code: `0` — `Ran 12 tests ... OK`
3. `cd laravel-app && python3 quant/research_pred1/data.py --verify`
   - Exit code: `0` — `{"verified": true, "dataset_sha256": "098ceafbf75d2e7b6849b9b5f3ced74be0b1a5b18043c6127503c2f32b80a2ae", "files_checked": 919, "mismatches": []}`
4. `cd laravel-app && git status --short --untracked-files=all quant/research_pred1/ && git check-ignore -v quant/research_pred1/cache/`
   - Exit code: `0` — `cache/` sepenuhnya di-gitignore.

## 6. Evaluasi "Selesai bila"

| Syarat | Status | Bukti |
|---|---|---|
| Semua kode di `idx_daily_summaries` (±965) diambil `period=max` via `rebuild_yfinance_ohlcv.py` ke `quant/research_pred1/cache/` (di-gitignore) | LULUS | `965` kode diminta, `918` berhasil + `IHSG`, `cache/` terverifikasi gitignored |
| Dibekukan pada satu tanggal; SHA-256, berhasil/gagal, rentang tanggal dicatat | LULUS | `output/research_pred1/dataset_manifest.json` + `data.py --verify` (`919` file cocok) |
| Lonjakan harian >35% dilaporkan & dikeluarkan dari label (tidak diperbaiki tangan) | LULUS | `1.169` kejadian `adj_close` lintas 230 emiten; `label_jump_contaminated_mask()` teruji |
| Keterbatasan survivorship & aksi korporasi Yahoo ditulis | LULUS | §3 laporan & field `limitations` pada manifest |

## 7. Yang Belum Diuji

- Tidak ada; `data/stocks/*.csv`, `data/IHSG.csv`, dan database `sentimena_dashboard` tidak diubah sama sekali.
