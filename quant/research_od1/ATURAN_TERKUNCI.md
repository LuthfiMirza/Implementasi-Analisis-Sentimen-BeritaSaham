# OD1 — "Dibanting saat buka, naik, jual sore" — aturan dikunci SEBELUM dijalankan

Dikunci: 11 Des 2026, ±09.10 WIB. Asal: user melihat BUMI turun 2–3% saat buka lalu naik.

## Varian (hanya 6, tidak ditambah setelah lihat hasil)
Acuan = harga buka hari itu. d = 2% dan 3%.
- **A (antre beli)**: antre di buka × (1−d), dibulatkan ke fraksi harga bawah. Terisi bila low hari itu < harga
  antre (harus tembus, bukan cuma menyentuh). Jual di penutupan.
- **B (tunggu berbalik)**: antara 09.00–10.00 harga pernah turun ≥ d dari buka; lalu beli di close bar pertama
  (paling lambat bar sebelum 11.00) yang sudah naik ≥ 1% dari titik terendah berjalan. Jual di close bar
  terakhir sebelum 15.50.
- **C**: B + jual bila harga jebol titik terendah sebelum beli (low < dasar itu), di harga dasar − 1 fraksi.

## Data
- Harian DB (`yahoo_history_incremental`, volume > 0) 2021–2026: hanya A.
- 5 menit (DB `intraday_prices`, sejak 9 Sep 2026): A, B, C.
- 1 menit (Yahoo, ±30 hari terakhir): B, C.
- Fokus BUMI; pembanding sampel besar: saham dengan rata-rata nilai transaksi 20 hari sebelumnya ≥ Rp30 M.

## Biaya
0,8% bolak-balik (standar proyek). Ditampilkan juga hasil kotor dan biaya 0,4% sebagai info.

## Pembanding acak
A: beli di harga buka setiap hari, jual di penutupan. B/C: beli di jam yang sama setiap hari (saham sama,
tanpa syarat), jual di waktu yang sama.

## Dianggap berguna hanya jika (semua)
1. rata-rata net (0,8%) > 0 untuk BUMI **dan** untuk kelompok saham likuid;
2. positif di kedua paruh waktu;
3. lebih baik dari pembanding acak;
4. nilai t dengan pengelompokan per tanggal > 2 pada kelompok saham likuid;
5. BUMI minimal 30 kejadian.
