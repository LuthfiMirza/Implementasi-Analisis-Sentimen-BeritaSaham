# Protokol Paper Forward Test — Reversal Bar Pertama ("RB1")

> **Ditulis & dikunci**: 15 Desember 2026, sebelum hari pertama yang dihitung (16 Des 2026).
> **Disetujui user**: 15 Des 2026 ("Ya, masukkan").
> **Sifat**: PAPER (tanpa uang, tanpa order, tanpa Telegram, tidak masuk /trades). Perubahan hanya lewat
> amandemen bertanggal di bawah file ini.

## Asal aturan (dan kenapa belum boleh dipercaya)

Riset RK131 (15 Des 2026): 130 saham, 59 hari (26 Agu–15 Des 2026, pasar turun), data 15 menit, biaya 0,8%.
Enam skor peringkat jam 09:15 diuji; satu-satunya efek nyata adalah beli yang paling turun di bar pertama:
+0,74% di atas rata-rata pasar (t=4,2, kalahkan pemilihan acak), tetapi untung kotor hanya +0,39%/hari
sehingga **net −0,41%/hari, negatif di kedua paruh**. Dipilih dari 6 skor pada data yang sama: itu bukan bukti.

## Aturan (dikunci)

Tiap hari bursa D (mulai **16 Des 2026**; 15 Des dan sebelumnya sudah terlihat saat aturan ditulis, tidak dihitung):

- **Data**: bar 15 menit `intraday_prices` yang valid (menit kelipatan 15, detik 0, jam 09:00–16:00).
  Saham masuk universe bila hari D punya ≥20 bar dan bar 09:00, ada penutupan hari bursa sebelumnya,
  dan punya ≥7 hari bar 09:00 dalam 10 hari sebelumnya (rata-rata volume bar pertama > 0).
- **Skor**: `bar1_ret = close bar 09:00 / close hari sebelumnya − 1` (close hari sebelumnya = close bar
  terakhir hari itu).
- **Pilih**: 10 saham dengan `bar1_ret` paling rendah (paling turun). Seri: kode saham alfabet.
- **Entry**: open bar 09:15. **Exit**: close bar terakhir hari D. Tanpa stop, tanpa target.
- **Biaya**: 0,8% bolak-balik. Tidak ada filter lain.
- **Pembanding**: rata-rata return kotor (open 09:15 → close) **semua saham di universe** hari yang sama.

## Pencatatan

- Otomatis lewat `research:forward-reversal` (16:45 WIB hari bursa, setelah arsip 15 menit 16:15).
  Command menambal hari yang terlewat sejak 16 Des 2026 selama datanya ada. Idempotent per tanggal.
- Log append-only `storage/app/forward_reversal/log.jsonl` (satu baris per saham terpilih per hari) +
  ringkasan `output/forward_reversal/latest.json`. **Log = sumber evaluasi.**

## Evaluasi (dikunci)

Setelah **60 hari bursa tercatat** atau **30 Jun 2027**, mana lebih dulu (bila <30 hari: "data belum cukup").
Satuan = rata-rata 10 saham per hari; uji t per hari.

- **P1** rata-rata net per hari > 0 dan p < 0,05.
- **P2** selisih terhadap rata-rata semua saham hari itu > 0 dan p < 0,05.
- **P3** net per hari > 0 di kedua paruh periode.

Lolos hanya bila P1–P3 semuanya terpenuhi. P2 saja (tanpa P1) berarti ada efek relatif tetapi tidak bisa
diambil dengan biaya ini. Angka rata-rata tidak ditampilkan di papan sebelum syarat evaluasi terpenuhi.

## Amandemen

(belum ada)
