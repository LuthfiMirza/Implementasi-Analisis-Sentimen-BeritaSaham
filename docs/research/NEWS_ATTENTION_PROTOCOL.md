# Protokol riset berita NA1 (dikunci 25 Des 2026, sebelum hasil dilihat)

Pertanyaan: apakah pola berita di hari D memberi imbal hasil lebih baik daripada saham lain sesudahnya?

- Berita: `news_articles` tertaut saham; baris salah-tautan (kode kata biasa tanpa huruf besar/nama emiten) DIBUANG.
  Berita terbit setelah 16:00 WIB atau di hari libur dihitung ke hari bursa berikutnya.
- Harga: `stock_prices` 1d bukan seed. Universe per hari: median nilai transaksi 60 hari >= Rp 2 miliar.
- H1 lonjakan perhatian: >=3 artikel dan >=3x rata-rata harian 30 hari bursa sebelumnya.
- H2 mayoritas positif: >=2 artikel positif dan positif > negatif.
- H3 mayoritas negatif: >=2 artikel negatif dan negatif > positif.
- Masuk open D+1, keluar close D+5. Biaya 0,8%. Selisih = gross saham dikurangi rata-rata gross universe hari sama.
- Jeda 5 hari bursa per saham. t dihitung atas rata-rata per tanggal masuk. Split waktu 60/40.
- LULUS hanya bila paruh uji: net > 0, selisih > 0, t selisih >= 2,4 (Bonferroni 3 hipotesis), dan paruh latih searah.
