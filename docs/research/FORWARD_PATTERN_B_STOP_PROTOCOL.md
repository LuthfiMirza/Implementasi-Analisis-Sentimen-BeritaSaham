# Protokol Paper Forward Test — Pola B dengan Stop 8% ("B-S8")

> **Ditulis & dikunci**: 3 Desember 2026, sebelum sinyal pertama yang dihitung (4 Des 2026).
> **Disetujui user**: 3 Des 2026 ("Ya, pasang ujinya").
> **Sifat**: PAPER (tanpa uang, tanpa order, tanpa Telegram, tidak masuk /trades). Perubahan hanya lewat
> amandemen bertanggal di bawah file ini.

## Asal aturan (dan kenapa belum boleh dipercaya)

Dari eksplorasi cara jual (`quant/research_tm1/explore_exit_grid.py`, data beku TM1 s/d 2 Des 2026, sinyal
Pola B di saham likuid, biaya 0,8%):

| Cara jual (tahan 20 hari, tanpa trailing stop) | n | rata net | 2021–2023 | 2024–2026 | PF | menang |
|---|---:|---:|---:|---:|---:|---:|
| tanpa stop (= Pola B yang sudah diuji maju) | 1382 | +0,81% | +1,49% | +0,58% | 1,10 | 43% |
| stop 8% | 1394 | +1,64% | +2,01% | +1,52% | 1,26 | 37% |

**Stop 8% adalah yang terbaik dari 224 variasi** yang dicoba pada data yang sama; rata-rata seluruh variasi
Pola B hanya +0,01%. Angka di atas tidak boleh dianggap bukti. Forward test ini buktinya.

## Aturan (dikunci)

- **Sinyal**: persis Pola B di `FORWARD_PATTERNS_PROTOCOL.md` (universe, indikator, jeda 5 hari bursa).
  Daftar sinyalnya diambil dari fungsi yang sama dengan uji Pola B, jadi kedua uji bisa dibandingkan
  sinyal per sinyal.
- **Sinyal pertama yang dihitung**: hari sinyal ≥ 4 Des 2026 (sinyal 1–3 Des sudah terlihat saat aturan
  ditulis, jadi tidak dihitung).
- **Entry**: close hari bursa setelah hari sinyal.
- **Exit**, mana lebih dulu, dicek mulai hari bursa setelah entry:
  1. **Stop**: close ≤ 92% harga beli → jual di close hari itu (bisa lebih rendah dari −8% bila gap).
  2. **Waktu**: close hari bursa ke-20 setelah entry.
- Tanpa trailing stop, tanpa target. **Biaya** 0,8% bolak-balik.

## Pencatatan

- Otomatis lewat `research:forward-basket` (18:30 WIB hari bursa), skrip
  `quant/forward_basket/run_patterns_stop.py`.
- Log append-only `storage/app/forward_patterns_stop/log.jsonl` + ringkasan
  `output/forward_patterns_stop/latest.json`. **Log = sumber evaluasi.**

## Evaluasi (dikunci)

Dilakukan setelah **40 trade berpasangan tertutup** (sinyal yang sudah selesai di B-S8 **dan** di Pola B
tanpa stop) atau pada **3 Des 2027**, mana lebih dulu. Bila pada 3 Des 2027 kurang dari 20 pasangan:
"data belum cukup", uji diteruskan.

Hanya pasangan yang dibandingkan: trade yang kena stop selesai lebih cepat (dan rugi), jadi rata-rata
sementara dari semua trade tertutup B-S8 akan condong jelek.

- **P1** rata-rata net per trade B-S8 > 0.
- **P2** rata-rata net B-S8 > beli acak: saham sama, cara jual sama, 200 tanggal acak di masa uji,
  seed 20261201.
- **P3** rata-rata net tetap > 0 tanpa 3 trade terbaik.
- **P4** rata-rata net B-S8 > rata-rata net Pola B tanpa stop pada pasangan yang sama.

Vonis:
- P1–P3 gagal salah satu → B-S8 tidak dipakai.
- P1–P3 lolos, P4 gagal → stop 8% tidak terbukti menambah apa pun.
- P1–P4 lolos → **kandidat** untuk protokol uang riil baru (bukan langsung dipakai).

Hasil apa pun dicatat di `plan.md`. Aturan uji Pola A/B, FWD-R6/R6A, dan tanda manual tidak berubah.
