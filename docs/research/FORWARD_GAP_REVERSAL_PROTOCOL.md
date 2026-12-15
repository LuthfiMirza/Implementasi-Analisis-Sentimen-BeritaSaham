# Protokol Paper Forward Test — Gap Turun ≥3% ("RB2")

> **Ditulis & dikunci**: 15 Desember 2026, sebelum hari pertama yang dihitung (16 Des 2026).
> **Disetujui user**: 15 Des 2026 ("Ya, pasang RB2").
> **Sifat**: PAPER (tanpa uang, tanpa order, tanpa Telegram, tidak masuk /trades). Perubahan hanya lewat
> amandemen bertanggal di bawah file ini.

## Asal aturan (dan kenapa belum boleh dipercaya)

Riset RG131 (15 Des 2026), data harian 124 saham likuid, Sep 2021–Des 2026, biaya 0,8%: saham yang gap turun ≥3%
dibeli di harga buka dan dijual di penutupan hari berikutnya memberi net +1,14%/hari (rata-rata per tanggal, t=3,3),
positif 2021–2025 tetapi **−0,3% di 2026**; di data 15 menit 2026 (50 hari, beli 09:15) **−2,7% per hari**.
Ambang −3% dipilih **setelah** top-10 gap terendah gagal pada data yang sama: itu bukan bukti. Uji ini adalah buktinya.

## Aturan (dikunci)

Tiap hari bursa D (mulai **16 Des 2026**; 15 Des dan sebelumnya sudah terlihat, tidak dihitung):

- **Data**: bar 15 menit valid `intraday_prices` (menit kelipatan 15, detik 0, 09:00–16:00). Hari dianggap lengkap bila
  ≥50 saham punya ≥20 bar.
- **Universe**: saham dengan ≥20 bar dan bar 09:00 di hari D, penutupan hari bursa sebelumnya, ≥5 hari sebelumnya, dan
  median nilai transaksi harian (Σ close×volume bar) 10 hari sebelumnya ≥ Rp 2 miliar.
- **Gap**: `open bar 09:00 / close bar terakhir hari sebelumnya − 1`. Kandidat: gap ≤ −3% dan > −35%.
- **Pilih**: sampai 10 kandidat dengan gap paling rendah (seri: kode alfabet). Tanpa kandidat = tanpa trade hari itu.
- **Entry**: open bar 09:15 hari D. **Exit**: close bar terakhir hari bursa **berikutnya** (D+1). Tanpa stop/target.
- **Biaya** 0,8% bolak-balik.
- **Pembanding**: rata-rata return universe untuk jendela yang sama (open 09:15 D → close D+1).

## Pencatatan

- `research:forward-gap-reversal` (16:50 WIB hari bursa, setelah RB1 16:45). Baris dicatat ke
  `storage/app/forward_gap_reversal/log.jsonl` (append-only) **setelah hari D+1 lengkap**; posisi yang menunggu
  D+1 ada di `output/forward_gap_reversal/latest.json`. **Log = sumber evaluasi.** Idempotent per tanggal, menambal hari terlewat.

## Evaluasi (dikunci)

Setelah **30 hari bursa ber-trade** atau **30 Jun 2027**, mana lebih dulu (bila <15: "data belum cukup").
Satuan = rata-rata kandidat per hari ber-trade. Hari bertumpuk (tahan 1 hari), jadi t memakai koreksi lag 1.

- **P1** rata-rata net per hari > 0 dan p < 0,05.
- **P2** net per hari > 0 di kedua paruh periode.
- **P3** median net per trade > 0.
- **P4** selisih vs pembanding > 0.

Lolos hanya bila P1–P4 terpenuhi. Angka tidak ditampilkan di papan sebelum syarat evaluasi terpenuhi.

## Amandemen

(belum ada)
