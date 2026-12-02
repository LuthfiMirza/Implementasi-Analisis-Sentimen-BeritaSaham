# Protokol Uji Sinyal Net Buy Asing (FNB1)

> **Ditulis & dikunci**: 3 Desember 2026, SEBELUM melihat hasil return apa pun yang dikaitkan dengan arus asing.
> Yang sudah dilihat hanya cakupan data (jumlah hari, saham, nilai kosong) — lihat bagian Data.
> Perubahan hanya lewat amandemen bertanggal di bawah file ini; hasil uji tidak boleh mengubah aturan.
> **Sifat**: riset/paper. Tidak ada uang riil, order, atau Telegram.

## Hipotesis

Rudiawarni, Sulistiawan & Sergi (*Economic Modelling* 2024, data IDX 2016–2021) melaporkan pembelian bersih
investor asing diikuti excess return lebih tinggi. Kita uji versi yang bisa diperdagangkan: **saham dengan net buy
asing terbesar (relatif terhadap nilai transaksinya) dalam 5 hari terakhir memberi return 10 hari berikutnya
lebih tinggi daripada saham lain di universe yang sama.**

Lihat `docs/research/LITERATURE_REVIEW_IDX_STRATEGIES.md` untuk alasan memilih kandidat ini.

## Data

- Tabel `idx_daily_summaries` (scrape ringkasan harian IDX, Fase DN). Cakupan per 3 Des 2026: 2026-05-29 s/d
  2026-12-02, **130 hari bursa**, 965 kode saham, 123.994 baris, tidak ada `foreign_buy/sell` kosong.
- Kolom yang dipakai: `trade_date`, `stock_code`, `previous`, `close`, `value` (Rp), `foreign_net_value` (Rp,
  = net lembar × close), `remarks`.
- Return harian = `close / previous − 1`. Kolom `previous` IDX sudah disesuaikan aksi korporasi, jadi split/rights
  tidak menghasilkan lonjakan palsu. Return periode = perkalian (1 + return harian).
- Ringkasan IDX rilis ±18:05 WIB, jadi sinyal hari t baru bisa diketahui malam hari t → entry paling cepat close t+1.

## Aturan (satu konfigurasi utama, dikunci)

- **Universe hari t**: saham dengan data pada t dan ≥ 20 hari bursa sebelumnya, rata-rata `value` 20 hari
  (t−19..t) **≥ Rp10 miliar**, `close` pada t **≥ Rp100**, dan `value` pada t > 0.
- **Skor FNB5** = Σ `foreign_net_value` (t−4..t) ÷ Σ `value` (t−4..t). Saham dengan Σ value = 0 dikeluarkan.
- **Portofolio "asing beli"** = desil teratas FNB5 di universe hari t (dibulatkan ke atas, minimal 1 saham).
  **"Asing jual"** = desil terbawah (hanya pembanding).
- **Entry** close t+1. **Exit** close t+11 (**tahan 10 hari bursa**). Tanpa stop, tanpa target.
- Hari tanpa data (suspensi) dianggap return 0; saham yang hilang dari data dihitung sampai close terakhirnya.
  Trade tidak dibuang (menghindari bias sensor).
- **Biaya** 0,8% bolak-balik, dikurangkan dari tiap trade.
- **Hari sinyal yang dipakai**: semua t yang punya t+11 di data (± hari ke-20 s/d ke-119). Sinyal tumpang tindih
  (tiap hari membentuk kohort baru) — karena itu uji statistik memakai kohort, lihat bawah.
- Jalan sebelum biaya untuk perbandingan relatif; keputusan memakai angka setelah biaya.

## Pembanding

- **Universe EW**: rata-rata return 10 hari semua saham universe dengan tanggal entry/exit yang sama (sesudah biaya).
- **Beli acak**: per hari sinyal, ambil acak sejumlah saham yang sama dari universe hari itu; 1.000 ulangan,
  seed `20261203`. Distribusi rata-rata net acak → persentil hasil "asing beli".

## Kriteria lolos (semua harus terpenuhi, horizon 10 hari)

- **F1** rata-rata net per trade "asing beli" > 0.
- **F2** rata-rata "asing beli" > Universe EW (excess > 0).
- **F3** rata-rata "asing beli" di atas **persentil ke-95** distribusi beli acak.
- **F4** excess vs Universe EW positif di **minimal 2 dari 3** sub-periode (hari sinyal dibagi tiga sama rata
  berurutan waktu).
- **F5** "asing beli" > "asing jual" (arah sesuai hipotesis).
- **F6** rata-rata tetap > Universe EW setelah membuang 3 trade terbaik.

Statistik tambahan (dilaporkan, bukan kriteria): t-stat excess per kohort NON-tumpang tindih (hari sinyal tiap
10 hari bursa, ± 10 kohort), win rate, persentil hasil.

## Sensitivitas (HANYA dilaporkan, tidak mengubah keputusan)

Horizon 5 & 20 hari; jendela FNB 1 & 10 hari; kuintil sebagai ganti desil; batas likuiditas Rp30 miliar.
Bila konfigurasi utama gagal tapi salah satu varian ini "lolos", itu **bukan** temuan — hanya catatan
untuk hipotesis baru yang harus diuji di data lain/forward.

## Keputusan

- **Lolos F1–F6** → tetap **belum** bukti (data cuma ±6 bulan, satu rezim pasar). Lanjut **paper forward test**
  dengan aturan yang sama persis, dicatat harian (append-only) mulai hari bursa setelah hasil uji keluar,
  evaluasi ulang setelah **minimal 6 bulan** dengan kriteria F1–F6 di data forward saja.
- **Gagal satu pun** → sinyal ini tidak dipakai untuk trading. Hasil tetap dicatat di `plan.md` dan bagian
  HASIL di bawah. Tidak ada "tuning" lanjutan di data yang sama.

## Batasan yang diakui sejak awal

- 130 hari ≈ 100 hari sinyal ≈ 10 kohort independen → daya statistik rendah; lolos pun bisa kebetulan.
- `foreign_net_value` = net lembar × close (perkiraan), bukan nilai transaksi asing sebenarnya.
- Nett asing di IDX mencakup transaksi crossing/negosiasi bila masuk ringkasan; tidak bisa dipisahkan dari data ini.
- Periode Mei–Des 2026 bisa didominasi satu arah pasar; F4 hanya sebagian menanganinya.

## Implementasi (direncanakan)

Skrip `quant/research_fnb1_foreign_net_buy.py`: baca `idx_daily_summaries` dari MySQL, hitung semua di atas,
tulis `output/research/fnb1/result.json` + ringkasan. Hasil ditempel ke bagian HASIL di bawah tanpa mengubah
bagian lain.

## HASIL

Dijalankan 3 Des 2026 (`quant/research_fnb1_foreign_net_buy.py`, keluaran `output/research/fnb1/result.json`).
**GAGAL (F1 dan F5) → sinyal tidak dipakai.** Aturan tidak diubah.

99 hari sinyal (30 Jun – 17 Nov 2026), 1.358 trade, universe rata-rata 133 saham, 3 pilihan tak bisa dibeli di t+1.

| Ukuran (net, tahan 10 hari) | Nilai |
|---|---:|
| Asing beli (desil atas) rata-rata / median | −1,91% / −1,61% |
| Win rate | 41,8% |
| Universe EW | −3,24% |
| Excess vs universe | +1,33 pp |
| Asing jual (desil bawah) | **−1,10%** |
| Beli acak: rata-rata / persentil 95 | −3,24% / −2,73% |
| Tanpa 3 trade terbaik | −2,04% |
| Excess per sub-periode | −0,23 / +1,18 / +2,95 pp |
| t-stat excess, 10 kohort non-tumpang tindih | 0,72 (tidak signifikan) |

| Kriteria | Hasil |
|---|---|
| F1 net > 0 | ❌ |
| F2 > universe | ✅ |
| F3 > p95 acak | ✅ (lihat catatan) |
| F4 ≥ 2 dari 3 sub-periode | ✅ |
| F5 > asing jual | ❌ |
| F6 tanpa 3 terbaik tetap > universe | ✅ |

Sensitivitas (tidak ada yang lolos): excess hold 5 / 20 hari +0,67 / +3,10 pp; jendela 1 / 10 hari +1,43 / +1,20 pp;
kuintil +1,19 pp; likuiditas ≥ Rp30 M **+0,07 pp (persentil acak 58 — keunggulan hilang)**. Di semua varian kecuali
kuintil dan jendela 1 hari (setara), asing jual tetap lebih baik daripada asing beli.

Catatan tafsir:
- **Arah arus asing tidak membantu**: yang paling banyak dijual asing justru turun lebih sedikit daripada yang paling
  banyak dibeli. Kedua ekstrem mengalahkan universe, jadi "keunggulan" kemungkinan berasal dari jenis saham yang aktif
  ditransaksikan asing (cenderung besar/likuid) di pasar yang sedang turun, bukan dari arah belinya. Dugaan ini belum diuji.
- F3 terlalu optimis sebagai bukti: pilihan harian saling tumpang tindih dan sering saham yang sama, sedangkan acak
  diundi ulang tiap hari. t-stat per kohort (0,72) lebih jujur.
- Semua kelompok rugi: periode uji didominasi pasar turun.

**Perbaikan data (dilaporkan terbuka)**: run pertama menemukan 30 Nov hanya berisi 130 saham dari
`yahoo_live_sync`, dan 16/25/27 Nov punya 130 baris yang ditimpa `trade:sync-bsjp-live`. Keempat tanggal diambil
ulang dari IDX (`idx:fetch-daily-summary --date=... --force`), lalu uji dijalankan ulang dengan aturan sama.
Sebelum perbaikan: asing beli −1,93%, universe −3,25%, asing jual −1,11%; kriteria identik. Keputusan tidak berubah.
