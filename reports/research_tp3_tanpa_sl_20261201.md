# Riset "Target 3% Rutin, Kalau Turun Gapapa" — Ada Celahnya?

> **Tanggal**: 1 Desember 2026
> **Kode**: `quant/research_sltp/run_tp_nosl.py` (memakai data & aturan masuk `run_sltp.py`)
> **Output**: `output/research_sltp/tp_nosl/` (`summary.csv`, `per_ticker_acak_tp3_h20.csv`, `trades.csv.gz`)
> **Pertanyaan user**: "Gimana target 3% rutin? Ada celahnya? Kok orang bisa profit lumayan? Fokus
> ke saham tertentu? Atau hanya DEWA & BUMI?"

---

## 1. Jawaban singkat

1. **Target 3% tanpa stop loss memang SERING tercapai: 74–94% trade.** Itu sebabnya terasa
   "rutin" dan "konsisten".
2. **Tapi rata-ratanya tetap rugi**, kecuali di 2024–2025 saat pasar naik. Sesekali ada trade yang
   tidak pernah balik, dan satu kerugian itu menghapus untung belasan trade (rugi terburuk −50%
   sampai −85% per trade).
3. **Fokus ke saham tertentu tidak menolong.** Saham yang terbaik di 2021–2023 tidak terbaik di
   2024–2025 maupun 2025–2026 (korelasi peringkat −0,12 dan −0,05, artinya acak).
4. **BUMI & DEWA saja juga tidak.** Riset lama proyek (Juli 2026) sudah menutup semua jalur
   TP/SL BUMI/DEWA, dan uji ini mengonfirmasi: BUMI 2025–2026 rata-rata −9,11% per trade di
   versi masuk acak.
5. **Sumber untung yang benar-benar terlihat di data adalah pasar yang sedang naik (2024–2025) dan
   memegang saham selama tren naik**, bukan target kecil yang rutin.

---

## 2. Hasil utama — target 3%, tanpa stop loss, biaya 0,8%

"Kena target" = harga pernah menyentuh +3% sebelum batas waktu. Kalau tidak kena, dijual di close
hari terakhir.

| Aturan masuk | Batas pegang | Periode | Kena target | Rata-rata net | Rugi terburuk | 5% trade terburuk |
|---|---:|---|---:|---:|---:|---:|
| GABUNGAN | 20 hari | 2021–2023 | 79% | **−0,86%** | −54% | −18,6% |
| GABUNGAN | 20 hari | 2024–2025 | 87% | **+0,39%** | −53% | −12,8% |
| GABUNGAN | 20 hari | 2025–2026 | 80% | **−2,66%** | −65% | −30,3% |
| GABUNGAN | 60 hari | 2021–2023 | 88% | −0,15% | −60% | −19,3% |
| GABUNGAN | 60 hari | 2024–2025 | 94% | **+1,15%** | −48% | −7,4% |
| GABUNGAN | 60 hari | 2025–2026 | 88% | −2,12% | −75% | −38,1% |
| Masuk ACAK | 20 hari | 2021–2023 / 2024–2025 / 2025–2026 | 74% / 81% / 78% | −1,50% / −0,18% / −2,44% | sampai −78% | |
| MOMENTUM | 20 hari | 2021–2023 / 2024–2025 / 2025–2026 | 72% / 81% / 80% | −0,71% / −0,10% / −1,42% | sampai −70% | |

Pola yang sama di semua aturan masuk: **positif hanya di 2024–2025**, rugi di dua periode lainnya.

### 2.1 Kenapa "sering menang" tapi tetap rugi — contoh nyata BUMI 2025–2026

Masuk di hari acak, target +3%, tanpa SL, maksimal 20 hari:

| Tanggal masuk | Hasil net | Catatan |
|---|---:|---|
| 16 Des 2025 | +2,2% | kena target 1 hari |
| **9 Jan 2026** | **−48,9%** | tidak pernah balik, sempat −57% |
| 30 Jan | +2,2% | kena target, tapi sempat −23% dulu |
| **19 Feb** | **−29,5%** | |
| 9 Mar, 6 Apr, 21 Apr | +3,7%, +2,2%, +2,2% | |
| **7 Mei** | **−40,4%** | |
| 12 Jun, 7 Jul, 31 Jul, 20 Agu | +4,3%, +2,2%, +2,2%, +2,2% | |
| **9 Sep, 25 Sep** | **−19,7%, −23,9%** | |
| 16 Okt | +2,2% | sempat −12,7% dulu |

10 dari 15 trade "menang" (+2–4% masing-masing, total sekitar +25%). Tapi 5 yang kalah totalnya
sekitar **−162%**. Itulah yang terjadi pada strategi "kalau turun gapapa": **untungnya kecil dan
sering, ruginya jarang tapi sangat besar.** Di trading ini dikenal sebagai "memungut koin di depan
mesin gilas".

Selain itu, modal **tertahan** (rata-rata 6–9 hari per trade untuk batas 20 hari, 9–18 hari untuk batas 60 hari, ada yang berbulan-bulan), dan saat
tertahan harga sering turun dulu 10–30%. Secara mental itu jauh lebih berat daripada kelihatannya.

---

## 3. Fokus ke saham tertentu? (pilih di 2021–2023, cek di periode berikutnya)

Masuk acak, target 3%, tanpa SL, maksimal 20 hari. 10 saham terbaik di 2021–2023:

| Saham | 2021–2023 | 2024–2025 |
|---|---:|---:|
| BBNI | +1,02% | −1,76% |
| BIPI | +0,56% | −1,87% |
| MAPI | +0,53% | −0,43% |
| BUMI | +0,38% | −0,42% |
| PTBA | +0,37% | −1,42% |
| UNTR | +0,32% | +0,04% |
| CPIN | −0,02% | +1,13% |
| ADRO | −0,08% | −0,17% |
| BRMS | −0,15% | +0,93% |
| ISAT | −0,68% | +0,99% |

- Rata-rata 10 saham "terbaik" ini: 2021–2023 **+0,22%** → 2024–2025 **−0,21%** → 2025–2026 **−2,34%**.
- Korelasi peringkat saham antar periode: **−0,12** (A vs B) dan **−0,05** (A vs C). Saham yang
  bagus di satu periode **tidak** cenderung bagus di periode berikutnya.

### BUMI & DEWA (target 3%, tanpa SL, maks 20 hari)

| Saham | Aturan masuk | 2021–2023 | 2024–2025 | 2025–2026 |
|---|---|---:|---:|---:|
| BUMI | Acak | +0,38% | −0,42% | **−9,11%** |
| BUMI | GABUNGAN | +0,83% | +0,52% | −0,58% |
| DEWA | Acak | −3,42% | +0,79% | −2,00% |
| DEWA | GABUNGAN | −1,94% | +0,20% | −2,47% |
| DEWA | Momentum | +2,20% (n=5) | +1,56% (n=15) | +2,20% (n=6) |

DEWA + Momentum kelihatan bagus di ketiga periode, tapi **hanya 26 trade total**, dan baru
ketemu setelah memilah-milah puluhan kombinasi. Itu terlalu sedikit dan terlalu dicari-cari
untuk dipercaya. Paling jauh: catat sebagai hipotesis untuk diuji di data forward baru.

Riset lama proyek (lihat `output/trading_research/reports/BUMI_DEWA_candidate_oos_walkforward_validation.md`)
sudah menutup jalur TP/SL BUMI/DEWA. Kandidat terakhir DEWA lolos uji untung absolut, tapi **kalah
telak dari sekadar memegang saham** (+3,2% vs +8,1% per trade): TP/SL justru memotong kenaikan besar.

---

## 4. "Kok orang bisa profit lumayan?"

Penjelasan yang konsisten dengan data proyek ini:

1. **Pasar sedang naik.** Di 2024–2025 hampir semua cara masuk untung, termasuk masuk di hari
   acak. IHSG naik +40% dari Sep 2021 ke Nov 2025. Banyak "profit" sebenarnya ikut arus pasar, bukan
   karena strateginya.
2. **Yang terlihat hanya yang menang.** Orang lebih sering memamerkan untung, jarang memamerkan
   −40%. Kita juga tidak mendengar cerita orang yang berhenti trading karena rugi.
3. **Strategi "sering menang kecil" memang terlihat hebat dalam waktu pendek.** Contoh BUMI di atas:
   kalau seseorang cuma bercerita Des 2025 dan Mar–Agu 2026, dia "selalu profit". Satu bulan buruk
   baru terlihat belakangan.
4. **Yang benar-benar punya keunggulan biasanya punya sesuatu yang tidak ada di data harga harian**,
   misalnya:
   - biaya transaksi jauh lebih kecil,
   - informasi lebih cepat atau aliran order (broker summary, order book),
   - horizon panjang berbasis fundamental,
   - disiplin membiarkan saham untung terus naik sambil memotong yang rugi. Ini kebalikan dari
     target tetap 3%.

   Data di proyek ini (harga harian + 15 menit) tidak cukup untuk meniru keunggulan seperti itu.

---

## 5. Celah yang benar-benar terlihat di data

Satu-satunya yang konsisten di semua riset proyek (R1-B, R4, grid SL/TP, riset ini, riset BUMI/DEWA
Juli 2026):

> **Untung datang dari memegang saham saat pasarnya sedang tren naik, bukan dari aturan masuk
> atau target/stop loss yang ketat.** Target kecil dan stop loss sempit justru memotong untung itu.

Kalau mau diteliti lebih lanjut dengan jujur, arahnya bukan "cari target 3% yang rutin", tapi:
1. **Kapan pasar sedang tren naik?** Aturan kondisi pasar, ditetapkan dulu dan diuji di data baru.
2. **Bagaimana memegang selama tren itu** tanpa target kecil, keluar hanya kalau tren rusak.
3. Selalu dibandingkan dengan **beli-diamkan** dan **IHSG**. Kalau tidak mengalahkan keduanya,
   tidak ada gunanya repot-repot trading.

Ini bukan saran investasi personal. Semua hasil di atas adalah data historis dan tidak menjamin
hasil ke depan.

---

## 6. Metodologi singkat

- **Universe & aturan masuk:** sama dengan `research_sltp_grid_20261201.md` (saham likuid
  ≥Rp30 miliar/hari *point-in-time*, GABUNGAN / Momentum / acak, cooldown 10 hari, entry close t+1).
- **Exit:** begitu `high ≥ entry × 1,03` → keluar di harga target (atau di open kalau sudah dibuka di
  atas target); kalau tidak kena sampai hari ke-H (5/20/60/250) → close hari ke-H. Tanpa stop loss.
  Biaya 0,8%.
- **Periode:** A 2021-09..2023-12, B 2024-01..2025-11, C 2025-12..2026-11 (batas waktu panjang tidak
  tersedia penuh di periode C).
- **Reproduksi:** `python3 quant/research_sltp/run_tp_nosl.py`
