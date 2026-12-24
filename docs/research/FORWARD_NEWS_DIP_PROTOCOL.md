# Protokol Paper Forward Test — Turun Tajam + Berita Positif ("RB3")

> **Ditulis & dikunci**: 15 Desember 2026, sebelum hari pertama yang dihitung (16 Des 2026).
> **Disetujui user**: 15 Des 2026 ("Ya, pasang").
> **Sifat**: PAPER (tanpa uang, tanpa order, tanpa Telegram, tidak masuk /trades). Perubahan hanya lewat
> amandemen bertanggal di bawah file ini.

## Asal aturan (dan kenapa belum boleh dipercaya)

Riset CS4 (15 Des 2026), data harian saham likuid yang punya berita, split waktu 60/40: kandidat "turun tajam +
berita positif" muncul di paruh uji dengan 63 kejadian, net +0,43% per trade setelah biaya, kena +5% lebih dulu 54%,
selisih vs pasar +1,35% (t=2,38). Tetapi: (1) ditemukan **setelah** memeriksa 6 kombinasi di data uji (koreksi
Bonferroni butuh t ≥ 2,64: tidak lolos); (2) berita yang tersimpan hampir tidak ada sebelum Okt 2024, jadi tidak ada
seleksi di data awal. Ini **hipotesis**, bukan temuan. Uji ini adalah buktinya.

## Aturan (dikunci)

Tiap hari bursa D (mulai **16 Des 2026**; 15 Des dan sebelumnya sudah terlihat, tidak dihitung):

- **Data**: `stock_prices` harian (`interval_type='1d'`, bukan `source='seed'`, volume > 0); `news_articles` dengan
  `sentiment_label='positive'` yang terkait saham (`stock_id`). Hari dianggap lengkap bila ≥50 saham punya bar harian.
- **Universe**: saham yang punya minimal 1 berita bertaut, ≥61 bar harian, dan median nilai transaksi harian
  (close × volume) 60 bar sebelum D ≥ Rp 2 miliar.
- **Sinyal di penutupan D**: `z5 ≤ −1,5`, yaitu return 5 bar (`close D / close D−5 − 1`) dibagi (std 60 return harian
  sebelum D × √5); **dan** ≥1 berita berlabel positif terbit pada tanggal D atau D−1 (tanggal kalender).
- **Entry**: harga **open hari bursa D+1**. **Exit**: bar pertama di antara D+1…D+10 yang menyentuh stop −3,5% (low ≤
  entry×0,965) atau target +5% (high ≥ entry×1,05); bila satu bar menyentuh keduanya, stop dianggap kena lebih dulu
  (konservatif); bila tidak ada, close hari ke-10 (D+10). Harga stop/target dianggap terisi tepat di levelnya.
- **Jeda**: satu saham tidak dihitung lagi bila sinyal sebelumnya <14 hari kalender. Tanpa batas jumlah per hari.
- **Biaya** 0,8% bolak-balik.
- **Pembanding**: rata-rata net semua saham universe yang dibeli di open D+1 dengan aturan exit yang sama.

## Pencatatan

- `research:forward-news-dip` (17:00 WIB hari bursa, setelah RB2 16:50; harga harian final tersimpan 15:10).
  Baris dicatat ke `storage/app/forward_news_dip/log.jsonl` (append-only) **setelah posisi selesai** (target/stop/hari
  ke-10); posisi yang masih menunggu ada di `output/forward_news_dip/latest.json`. **Log = sumber evaluasi.**
  Idempotent per (tanggal sinyal, ticker); menambal hari terlewat.
- Uji coba mundur hanya lewat `--dry-run --from=TANGGAL`; hasilnya tidak ditulis. Uji coba 22 Okt 2024–7 Des 2026
  menghasilkan 65 trade, net +0,41%, 54% kena target: cocok dengan riset (63 trade, +0,43%).

## Evaluasi (dikunci)

Setelah **30 trade selesai** atau **30 Jun 2027**, mana lebih dulu (bila <15 trade: "data belum cukup").
Satuan = trade. Trade yang sinyalnya di hari bursa yang sama dirata-ratakan dulu per tanggal untuk uji p.

- **P1** rata-rata net per trade > 0 dan p < 0,05 (t-test atas rata-rata per tanggal sinyal).
- **P2** net per trade > 0 di kedua paruh periode (dibagi dua menurut tanggal).
- **P3** median net per trade > 0.
- **P4** selisih vs pembanding > 0.

Lolos hanya bila P1–P4 terpenuhi. Angka tidak ditampilkan di papan sebelum syarat evaluasi terpenuhi.
Catatan: sinyal jarang (sekitar 1 trade tiap 10 hari bursa di riset), jadi 30 trade mungkin baru tercapai mendekati
batas Jun 2027.

## Amandemen

(belum ada)

## Amandemen 25 Des 2026 — tautan berita salah

Kode saham yang juga kata biasa (PADA, EMAS, KOTA, CUAN, dll.) dulu cocok dengan huruf kecil, sehingga sekitar 22%
berita tersimpan tertaut ke saham yang salah. Pencocokan diperbaiki untuk berita **baru**; baris lama belum diubah.
Aturan RB3 tidak diubah. Sinyal pada kode-kode itu sebelum tanggal ini harus dibaca dengan curiga.

