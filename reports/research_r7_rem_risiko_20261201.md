# Riset R7 — Rem Risiko untuk Keranjang Momentum R6

> **Tanggal**: 1 Desember 2026
> **Aturan terkunci**: `docs/research/R7_PLAN_rem_risiko_keranjang.md` (commit `0d00daa`, sebelum dijalankan)
> **Kode**: `quant/research_r5/basket_risk.py` · **Output**: `output/research_r5/r7_summary.json`

---

## 1. Jawaban singkat

**Vonis: TIDAK LAYAK.** Tidak ada rem risiko yang bisa menurunkan kerugian terdalam ke batas −35%
**sambil tetap mengalahkan IHSG** di kedua periode uji.

- Varian yang terpilih menurut aturan (dari 2004–2012) adalah **C, bobot sesuai volatilitas**.
  Varian ini justru **memotong untung** dan tetap turun −43% sampai −50%.
- Varian **A (rem cepat: kurangi ke 50% saat IHSG di bawah MA50)** adalah yang paling seimbang,
  tapi kalah tipis di pemilihan (Calmar 1,01 vs 1,03), jadi tidak boleh dipilih.
- Semua rem bekerja sesuai harapannya (turun terdalam berkurang), tapi **harganya adalah untung yang
  ikut berkurang**. Tidak ada "makan siang gratis".

---

## 2. Hasil (Rp18 jt, biaya 0,8%)

| Varian | 2004–2012 | 2013–2020 (uji) | 2021–2026 (uji) |
|---|---|---|---|
| **BASE (= R6)** | Rp284 jt · 36,5%/th · DD −33,7% | Rp33,9 jt · 8,3% · DD −44,4% | Rp39,4 jt · 16,8% · DD −53,8% |
| **A rem cepat (MA50 → 50%)** | Rp146 jt · 26,6% · DD −26,4% | Rp32,7 jt · 7,8% · **DD −34,6%** | Rp34,0 jt · 13,4% · DD −43,3% |
| **C bobot volatilitas** ← terpilih | Rp196 jt · 30,9% · DD −30,0% | Rp24,7 jt · 4,1% · DD −43,3% | Rp26,6 jt · 8,1% · DD −49,6% |
| D stop per saham (SMA50) | Rp69 jt · 16,4% · DD −34,4% | Rp27,5 jt · 5,5% · DD −30,8% | Rp29,6 jt · 10,4% · DD −44,1% |
| ALL (A+C+D) | Rp53 jt · 12,9% · DD −28,7% | Rp21,4 jt · 2,2% · **DD −23,8%** | Rp25,1 jt · 6,8% · **DD −33,2%** |
| IHSG beli-diamkan | Rp110 jt · 23,2% · DD −60,7% | Rp24,8 jt · 4,2% · DD −41,1% | Rp16,0 jt · −2,4% · DD −46,3% |

### Gate untuk varian terpilih (C)

| Gate | 2013–2020 | 2021–2026 |
|---|:---:|:---:|
| G1 CAGR > IHSG | ❌ 4,1% vs 4,2% | ✅ |
| G2 Calmar > IHSG | ❌ | ✅ |
| G3 Turun terdalam ≥ −35% | ❌ −43% | ❌ −50% |
| G4 ≥ persentil 75 keranjang acak | ✅ (persentil 100) | ✅ (persentil 78) |
| G6 Turun terdalam lebih kecil dari BASE | ✅ | ✅ |
| **Vonis** | | **TIDAK LAYAK** |

(G5 "tanpa 3 penyumbang terbesar" tidak dihitung di skrip R7. Vonis tidak berubah, karena G3 sudah gagal di kedua periode.)

---

## 3. Bacaan jujurnya

1. **Rem cepat (A) paling masuk akal secara intuisi.** Di 2013–2020, untungnya hampir sama dengan BASE
   (7,8% vs 8,3%/th) dengan turun terdalam −35% (vs −44%). Di 2021–2026, turun terdalam −43%
   (vs −54%), untungnya sedikit berkurang. Tapi menurut aturan terkunci A tidak terpilih. Memilihnya
   sekarang setelah melihat hasil uji berarti **mencari-cari** (*data snooping*).
2. **ALL (semua rem)** satu-satunya yang mendekati batas risiko (−24% / −33%), tapi untungnya hanya
   2,2% dan 6,8% per tahun, **kalah dari IHSG di 2013–2020**.
3. **Bobot volatilitas (C)** tidak membantu di pasar Indonesia. Saham dengan volatilitas rendah dapat
   porsi besar, padahal kenaikan besar justru datang dari saham yang bergerak liar.
4. **Kesimpulan besarnya**: keunggulan momentum (R6) itu nyata, tapi datang bersama risiko jatuh
   besar. Mengurangi risiko itu dengan aturan sederhana selalu ikut mengurangi untungnya ke level
   yang mirip IHSG.

---

## 4. Perbaikan implementasi (transparansi)

Run pertama R7 punya bug: setiap akhir bulan semua saham dipaksa kembali ke bobot sama (pemenang
dipangkas). Itu melanggar aturan R6 yang dikunci ("saham yang tetap terpilih dibiarkan"), sehingga
BASE tidak mereproduksi R6 (Rp228,7 jt vs Rp284 jt). Bug ini terdeteksi oleh kewajiban reproduksi BASE
di aturan terkunci. Simulator diperbaiki, BASE kini identik dengan R6 (Rp284,0 / Rp33,9 / Rp39,4 jt),
dan **semua varian dijalankan ulang**. Varian terpilih (C) **sama** di kedua run, dan vonisnya juga sama.

---

## 5. Apa artinya buat kamu

- **Belum ada strategi di proyek ini yang layak untuk uang riil**, setelah 10+ riset dengan aturan
  terkunci.
- Satu-satunya keunggulan yang terbukti: **memilih saham terkuat 6 bulan, pegang sebulan, hanya saat
  IHSG tren naik** (R6). Strategi ini mengalahkan IHSG dan pilihan acak, **tapi bisa turun ~45–55%**.
- Kalau suatu saat ingin mencobanya dengan uang sungguhan, pilihan jujurnya:
  1. **Paper forward test dulu** (aturan R6 persis, atau R6 + rem A sebagai hipotesis baru yang dikunci
     sekarang), minimal 6–12 bulan.
  2. Kalau dipakai, gunakan porsi modal yang **siap turun setengah** tanpa panik, misalnya bukan
     seluruh Rp18 jt.
- Pilihan paling sederhana dan terbukti untuk mengurangi kerugian besar tetap **filter MA50>MA200 IHSG**
  (R5). Fungsinya rem, bukan pencetak untung.

Ini bukan saran investasi personal. Semua hasil adalah simulasi historis.
