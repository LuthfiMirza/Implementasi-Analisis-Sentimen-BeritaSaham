# Riset R6 — Keranjang 10 Saham Terkuat + Filter Tren IHSG

> **Tanggal**: 1 Desember 2026
> **Aturan terkunci**: `docs/research/R6_PLAN_keranjang_momentum_filter_tren.md` (commit `cb98f8c`,
> sebelum simulasi dijalankan)
> **Kode**: `quant/research_r5/basket_momentum.py` · **Output**: `output/research_r5/r6_summary.json`,
> `r6_equity_*.csv`

---

## 1. Jawaban singkat

**Vonis sesuai aturan terkunci: TIDAK LAYAK**, karena turun terdalamnya terlalu besar (−44% dan −54%).

Tapi ini **hasil terbaik dari seluruh riset proyek**, dan berbeda dari semua strategi sebelumnya:
- **Mengalahkan IHSG di ketiga periode**, termasuk 2 periode uji.
- **Mengalahkan pilihan saham acak** dengan aturan yang sama: persentil 100, 100, dan 94 dari 200
  simulasi acak. Artinya memilih saham terkuat 6 bulan **memang menambah nilai**. Ini pertama kalinya
  ada aturan pemilihan yang terbukti lebih baik dari acak di data ini.
- **Masalahnya risiko**, bukan keunggulan: akun bisa turun hampir setengah sebelum pulih.

---

## 2. Aturan (ringkas)

Setiap hari bursa terakhir tiap bulan, pilih **10 saham likuid** dengan kenaikan 6 bulan tertinggi
yang harganya di atas MA200, bobot sama. Beli/jual di close hari berikutnya. Hanya pegang saham kalau
**IHSG MA50 > MA200**. Kalau filter mati, jual semua dan pegang kas. Biaya 0,8% bolak-balik. Modal
Rp18 jt.

---

## 3. Hasil

| | **2004–2012** | **2013–2020 (uji)** | **2021–2026 (uji)** |
|---|---:|---:|---:|
| **Keranjang 10 (utama)** Rp18 jt → | **Rp284 jt** | **Rp33,9 jt** | **Rp39,4 jt** |
| CAGR | 36,5% | 8,3% | 16,8% |
| Turun terdalam | −33,7% | **−44,4%** | **−53,8%** |
| IHSG beli-diamkan Rp18 jt → | Rp110 jt (23,2%/th, DD −61%) | Rp24,8 jt (4,2%/th, DD −41%) | Rp16,0 jt (−2,4%/th, DD −46%) |
| IHSG + filter tren | Rp111 jt (DD −23%) | Rp22,7 jt (DD −22%) | Rp17,6 jt (DD −24%) |
| 10 saham acak (median dari 200) | 24,9%/th | −0,8%/th | 8,7%/th |
| Persentil keranjang vs acak | 100 | 100 | 94 |

### Gate (P2 2013–2020 / P3 2021–2026)

| Gate | 2013–2020 | 2021–2026 |
|---|:---:|:---:|
| G1 CAGR > IHSG | ✅ 8,3% vs 4,2% | ✅ 16,8% vs −2,4% |
| G2 Calmar > IHSG | ✅ | ✅ |
| G3 Turun terdalam ≥ −35% | ❌ −44% | ❌ −54% |
| G4 ≥ persentil 75 acak | ✅ | ✅ |
| G5 Tetap untung tanpa 3 saham penyumbang terbesar | ❌ −Rp2,0 jt (BRPT +Rp10,1 jt) | ✅ +Rp3,4 jt |
| **Vonis** | | **TIDAK LAYAK** (G3 gagal, aturan: G3 wajib) |

### Kapan turunnya terjadi

- **2013–2020:** puncak Mei 2013 Rp22,5 jt → dasar Jun 2015 **Rp12,5 jt (−44%)**, padahal IHSG
  di periode yang sama cuma turun 5%. Saham-saham "terkuat" saat itu jatuh lebih dalam dari pasar
  (pola *momentum crash*). Pulih penuh baru di 2017.
- **2021–2026:** naik dari Rp27 jt (akhir 2024) ke **Rp70 jt (21 Jan 2026)**, lalu jatuh ke
  **Rp32,4 jt (31 Mar 2026), −54% dalam dua bulan**, saat IHSG turun 22%. Filter MA50>MA200 terlalu
  lambat untuk menyelamatkan saham-saham yang naiknya paling cepat.

Akhir tahun 2021–2026 (Rp jt): 18,0 → 23,1 → 24,1 → 27,1 → 53,1 → 39,4.

---

## 4. Varian (info, tidak dipakai memilih)

| Varian | 2013–2020 CAGR / DD | 2021–2026 CAGR / DD |
|---|---|---|
| 8 saham | 13,0% / −37,8% | 19,2% / −57,2% |
| 15 saham | 4,8% / −37,9% | 10,8% / −51,1% |
| **Tanpa filter tren** | 4,8% / **−52,4%** | 2,6% / **−75,0%** |
| Biaya 0,4% bolak-balik | 9,4% / −43,0% | 17,8% / −53,6% |
| Biaya 1,2% bolak-balik | 7,3% / −45,7% | 15,8% / −53,9% |

- **Filter tren sangat penting.** Tanpa filter, 2021–2026 cuma 2,6%/th dengan turun terdalam −75%.
- Biaya tidak terlalu berpengaruh, karena transaksinya bulanan.
- Lebih sedikit saham = untung lebih besar **dan** risiko lebih besar. Tidak ada varian yang lolos
  G3 di kedua periode.

---

## 5. Bacaan jujurnya

1. **Untuk pertama kalinya ada keunggulan nyata**: memilih saham terkuat 6 bulan, dipegang sebulan,
   konsisten lebih baik dari saham acak dan dari IHSG di 3 periode (2004–2026, dua kumpulan saham).
   Ini sejalan dengan efek *momentum* yang dikenal luas di pasar saham dunia.
2. **Harga dari keunggulan itu adalah risiko besar**: dua kali akun turun 44–54%. Kalau kamu tidak
   sanggup melihat Rp18 jt jadi Rp9–10 jt sebelum pulih, strategi ini tidak cocok, berapa pun CAGR-nya.
3. Periode 2004–2012 (CAGR 36,5%) **terlalu bagus untuk dipercaya penuh**. 58 saham di sana adalah
   saham yang masih ada sampai 2026 (*survivorship*). Angka yang lebih realistis adalah dari
   periode uji: **8–17% per tahun, dengan risiko turun ~45–55%**.
4. Hasil 2021–2026 sangat dipengaruhi lonjakan 2025 (+96% dalam setahun) yang lalu jatuh di awal 2026.

---

## 6. Saran

- **Jangan dipakai dengan uang riil dalam bentuk sekarang** (vonis terkunci: TIDAK LAYAK).
- Ini **arah riset terbaik** yang pernah ditemukan proyek. Langkah lanjutan yang masuk akal, dengan
  aturan dikunci di depan dan diuji di periode yang sama:
  1. **Rem risiko yang lebih cepat**: mis. kurangi ke 50% saham saat IHSG di bawah MA50 (lebih cepat
     dari MA200), atau batasi maksimal 2 saham per sektor/grup.
  2. **Ukuran posisi sesuai volatilitas**: saham yang lebih liar dapat porsi lebih kecil.
  3. **Paper forward test mulai Des 2026** dengan aturan persis seperti ini, untuk melihat perilakunya
     secara langsung.
- Kalau suatu saat dipakai, porsi modal harus sesuai toleransi rugi: dengan riwayat −54%, Rp18 jt
  bisa sempat menjadi ~Rp8 jt.

Ini bukan saran investasi personal. Semua hasil adalah simulasi historis, tanpa pembulatan lot,
dengan eksekusi di harga penutupan.
