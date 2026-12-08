# SC5 — Jejak Dana Besar (proksi): aturan (dikunci 8 Des 2026, sebelum hasil SC5 dilihat)

Fitur **informasi**, bukan sinyal. Tidak ada data broker, jadi ini bukan "bandarmology".

FNB1 (`FOREIGN_NET_BUY_PROTOCOL.md`) sudah menguji net buy asing 5 hari pada data yang sama dan
**gagal**. Studi di sini hanya gambaran "apa yang terjadi sesudahnya" untuk tampilan harian; bukan uji
ulang FNB1, dan hasil positif sekalipun tidak boleh dipakai sebagai sinyal tanpa uji maju terpisah.

## Data dan semesta

Sama dengan SC4: `idx_daily_summaries` (bukan `yahoo_live_sync`), papan 1/2/5, `previous` > 10,
`volume` > 0, nilai transaksi ≥ Rp1 miliar.

- Net asing (Rp) = net lembar × close (**perkiraan**, bukan nilai transaksi asing sebenarnya;
  bisa memuat transaksi negosiasi).
- Porsi asing = net lembar ÷ volume.
- Rata-rata per transaksi = nilai ÷ frekuensi.

## Kategori (boleh tumpang tindih)

1. `asing_beli` — porsi asing ≥ +10% **dan** net asing ≥ +Rp1 miliar.
2. `asing_jual` — porsi asing ≤ −10% **dan** net asing ≤ −Rp1 miliar.
3. `beli_beruntun` — net lembar asing > 0 selama ≥ 5 hari bursa berturut-turut sampai D
   (dihitung mundur paling jauh 20 hari).
4. `transaksi_besar` — rata-rata per transaksi D ≥ 3 × rata-ratanya pada 20 hari bursa sebelumnya
   (20 baris harus ada, minimal 15 di antaranya ada transaksi).

## Ukuran dan keputusan

Sama dengan SC4: beli di `open` D+1, jual `close` D+1 dan D+5, return berantai, biaya 0,8%, pembanding
rata-rata semesta pada tanggal yang sama, bootstrap per tanggal (2.000, seed 20261208), Bonferroni 4
kategori, dibagi dua periode. "Berguna" hanya bila batas bawah selisih > 0, rata-rata bersih > 0, dan
positif di kedua separuh, minimal 30 kejadian.

Halaman menampilkan frekuensi/rata-rata masa lalu, tanpa angka peluang dan tanpa saran beli.
Tidak dicatat ke rapor karena bukan pick.
