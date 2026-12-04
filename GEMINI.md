# Sentimena / KeySignal — Aturan untuk Agen (Antigravity/Gemini)

> Diperbarui 4 Des 2026. Sumber utama: `CLAUDE.md`. Bila berbeda, `CLAUDE.md` yang berlaku.

## 1. Status proyek
Skripsi sudah selesai. Proyek dikembangkan untuk trading dunia nyata (uang asli).
**Belum ada strategi per-trade yang terbukti untung** setelah biaya 0,8%.

## 2. Klaim lama DICABUT
Versi lama file ini memuat win rate 96,3%, profit factor tinggi, "100% menang", grade A+/A/B/C dengan ukuran
posisi, trailing stop "optimal" per saham, dan matriks strategi per emiten. **Jangan dikutip atau dipakai
sebagai aturan.** Angka catatan trade lama menggelembung (bug keluar yang mengintip masa depan, banyak
variasi dicoba pada data yang sama, hanya 6 trade riil). Versi lama: riwayat git file ini (jangan dijadikan acuan).

Hasil uji yang jujur:
- 11 strategi per-trade 2021–2026: tidak ada yang lolos (`reports/research_tm1_time_machine_20261203.md`).
- Keranjang momentum R6 unggul, tetapi penurunan terdalam −53,8%.
- Simulasi peluang "time machine" gagal uji kejujuran.
- Model prediksi arah lemah (sekitar 40% untuk tiga kelas); prediksi BUMI/DEWA jangan dipakai.

## 3. Aturan analisis dan produk
- Jangan menampilkan sinyal sebagai saran beli/jual, dan jangan menampilkan angka peluang menang.
- Strategi baru: aturan dikunci sebelum diuji, biaya 0,8%, pembanding acak, walk-forward / out-of-sample,
  lalu uji maju tanpa uang. "Terbaik dari banyak percobaan" bukan bukti.
- Temuan gagal tetap dicatat di `plan.md`.
- Tidak ada order otomatis ke broker. Keputusan beli/jual di tangan user.
- Disiplin risiko yang boleh diingatkan (pengendali risiko, bukan bukti untung): tentukan titik keluar dan
  rugi maksimum sebelum beli; jangan menambah lot pada posisi rugi.

## 4. Yang tidak boleh diubah tanpa persetujuan tertulis
- Uji maju yang sedang berjalan (Pola A/B, B-S8, keranjang FWD-R6/R6A, tanda manual) dan protokolnya di
  `docs/research/`; log `storage/app/forward_*/log.jsonl`.
- `routes/console.php`, skema/isi database, skrip di `quant/`, file `.env`, LaunchAgent.

## 5. Cara kerja coding
- Tulis rencana dulu, tunggu persetujuan, kerjakan satu fase per tugas.
- Rencana UI: `docs/UI1_PLAN_tampilan_terminal_trading.md` (F0 dan F1 selesai).
- Jangan `git add -A`; jangan commit atau push kecuali diminta. Jangan timpa perubahan yang belum di-commit.
- Jangan jalankan migrate/seed atau perintah yang menulis ke database `sentimena_dashboard`.
- Setelah ubah Blade/CSS: `npm run build`. Sebelum selesai: `php artisan test` dan `vendor/bin/pint`.
- Ikon pakai `<x-heroicon-o-*>`, tanpa emoji.
- Menyalakan web lokal: `bash start.sh` di `laravel-app` (jangan `start_sentimena.sh`: scheduler jadi dobel).
