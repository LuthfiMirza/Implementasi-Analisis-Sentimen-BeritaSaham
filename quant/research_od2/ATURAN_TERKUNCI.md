# OD2 — Time machine harga termurah/termahal harian — aturan dikunci SEBELUM dijalankan

Dikunci: 11 Des 2026. Asal: user ingin tahu kenapa harga bisa paling murah/paling mahal dalam sehari, apa
indikatornya, dan apakah rentang ≥5% bisa dimanfaatkan.

## Bagian 1 — deskripsi (bukan aturan dagang)
- Harian BUMI 2021–2026: rentang (high−low)/low, kenaikan maksimal dari buka (high/open−1), turun maksimal dari
  buka (low/open−1), berapa hari rentang ≥5%.
- 5 menit (9 Sep–10 Des 2026), BUMI dan saham likuid (nilai transaksi 20 hari sebelumnya ≥ Rp30 M):
  jam terjadinya low dan high harian; nilai indikator di bar low, bar high, dan semua bar lain.
- Indikator (hanya data sampai bar itu): RSI14 5m, jarak dari VWAP hari itu, jarak dari harga buka,
  volume relatif (volume bar / rata-rata 20 bar sebelumnya), posisi dalam rentang hari sejauh ini
  ((close−low_sejauh_ini)/(high_sejauh_ini−low_sejauh_ini)), turun dari tertinggi sejauh ini.
- Catatan wajib: bar low harian baru diketahui setelah hari selesai (hindsight).

## Bagian 2 — time machine (aturan dagang, diuji jujur)
- Pembagian waktu: paruh A = hari bursa sebelum 23 Okt 2026, paruh B = 23 Okt 2026 dan sesudahnya.
- Ruang aturan (dicoba semua di A): beli di close bar 5m antara 09.15–14.30 saat
  RSI ≤ {20, 25, 30, 35} DAN jarak dari VWAP ≤ {−1%, −2%, −3%} DAN volume relatif ≥ {0, 1.5, 3};
  satu beli per saham per hari. Jual: {penutupan hari, target +3%, target +5%} (target dicek di high bar
  berikutnya; bila tidak kena, jual di close bar terakhir sebelum 15.50). = 108 aturan.
- Biaya 0,8% bolak-balik.
- Pilih 1 aturan terbaik di A (rata-rata net, minimal 20 trade pada kelompok likuid). Uji aturan itu SAJA di B.
- Pembanding acak: beli di jam yang sama di saham dan hari yang sama, tanpa syarat, jual dengan cara sama.

## Lolos hanya jika (di paruh B, kelompok likuid)
net > 0, lebih baik dari acak, t per tanggal > 2, minimal 30 trade; dan BUMI tidak negatif.

## Amandemen A1 (11 Des 2026, setelah run pertama)
Pembanding acak versi awal ("jam sama, saham sama, hari sama") identik dengan trade-nya sendiri, jadi tidak berguna.
Diganti: rata-rata beli di jam sama pada saham sama di SEMUA hari pada paruh yang sama, jual dengan cara sama.
Ruang aturan, pemilihan di A, dan syarat lolos tidak berubah. Hasil run pertama: aturan terpilih di B net −0,63% (tidak lolos).
