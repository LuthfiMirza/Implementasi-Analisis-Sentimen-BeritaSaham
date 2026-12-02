# Protokol Paper Forward Test — Pola "Jenuh Jual" (A) & "Hijau Kuat" (B)

> **Ditulis & dikunci**: 1 Desember 2026, sebelum sinyal forward pertama tercatat.
> **Sifat**: PAPER (tanpa uang riil, tanpa order, tanpa Telegram). Perubahan hanya lewat amandemen
> bertanggal di bawah file ini.

## Asal pola

User menandai 7 tanggal beli di BUMI (4, 6, 12, 23, 25, 27, 30 Nov 2026). Dua pola diambil dari tanda
itu, lalu diuji di saham likuid 2021–2026 (beli close besok, tahan 20 hari, biaya 0,8%):

| Pola | 2021–2023 | 2024–2025 | 2025–2026 | vs beli acak |
|---|---:|---:|---:|---|
| A jenuh jual | +1,2% | +7,1% | −3,5% | lebih baik ~2,5–5 pp di ketiga periode |
| B hijau kuat | +1,5% | +6,1% | −6,8% | lebih baik ~2–3 pp di ketiga periode |

Keunggulan relatif konsisten, tapi hasil absolut mengikuti arah pasar. Pola diambil dari tanggal yang
dipilih setelah kejadian, jadi hasil historis bisa terlalu optimis. Forward test ini adalah buktinya.

## Aturan (dikunci, persis seperti yang diuji)

- **Universe**: 130 saham `stock_prices` (`yahoo_history_incremental` + `price_adjustments.json`), hanya
  hari dengan rata-rata nilai transaksi 20 hari **sebelumnya** ≥ Rp30 miliar.
- **Indikator** (harga harian, close mentah): RSI14 Wilder, MA20, volume relatif = volume / rata-rata
  volume 20 hari sebelumnya.
- **Pola A — jenuh jual**: RSI14 ≤ 31 **dan** close ≤ 0,86 × MA20.
- **Pola B — hijau kuat**: return harian ≥ +5% **dan** volume relatif ≥ 1,1 **dan** close ≥ MA20.
- **Jeda**: sinyal pola yang sama di saham yang sama baru dihitung lagi setelah ≥ 5 hari bursa.
- **Entry**: close hari bursa **setelah** hari sinyal. **Exit**: close hari bursa ke-20 setelah entry.
  Tanpa stop loss, tanpa target.
- **Biaya**: 0,8% bolak-balik. Ukuran paper Rp10 juta per trade (untuk tampilan /trades).
- **Sinyal pertama yang dihitung**: hari sinyal ≥ 1 Des 2026.
- **Status filter tren IHSG** (MA50 > MA200) dicatat di tiap sinyal sebagai info, **tidak** dipakai
  untuk menyaring. Analisis "dengan vs tanpa filter" dilakukan saat evaluasi.

## Pencatatan

- Otomatis lewat `research:forward-basket` (18:30 WIB hari bursa; digeser dari 17:15 pada 2026-12-02; job 17:15 hari itu tidak berjalan karena Mac tidur, aturan tidak berubah), skrip
  `quant/forward_basket/run_patterns.py`.
- Log append-only `storage/app/forward_patterns/log.jsonl` (satu baris per trade per perubahan status)
  + ringkasan `output/forward_patterns/latest.json`. **Log = sumber evaluasi.**
- Dicerminkan ke /trades dengan `strategy_label` `pola_jenuh_jual` / `pola_hijau_kuat`, `is_real = 0`.

## Evaluasi (dikunci)

Setelah **minimal 40 trade tertutup per pola** (atau 12 bulan, mana lebih dulu), per pola:
- **P1** rata-rata net per trade > 0.
- **P2** rata-rata net per trade > rata-rata beli-acak pada saham & tanggal yang sama (dihitung ulang
  saat evaluasi, seed 20261201).
- **P3** tidak bergantung 3 trade terbaik (rata-rata tetap > 0 tanpa 3 trade terbaik).

Lolos ketiganya → kandidat dipakai **bersama filter tren IHSG**, dengan protokol uang riil baru.
Gagal satu pun → tidak dipakai. Hasil tetap dicatat di `plan.md`.
