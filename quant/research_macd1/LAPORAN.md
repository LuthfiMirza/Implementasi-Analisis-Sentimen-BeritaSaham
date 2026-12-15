# MACD1 — Uji SUPER MACD IDX (Swing, harian) — HASIL (15 Des 2026): TIDAK LAYAK

Aturan: `ATURAN_TERKUNCI.md` (dikunci sebelum skrip ditulis). Skrip: `run.py`. Keluaran lengkap: `hasil.txt`, `hasil.json`.
Uji tanpa-intip (sinyal hari t sama bila data sesudah t dibuang) lulus.

## Aturan utama (tanda BUY indikator, keluar di tanda EXIT, biaya 0,8%)
| Periode | Trade | Rata-rata net | Median | Menang | PF | Tanpa 3 terbaik | Selang 95% |
|---|---|---|---|---|---|---|---|
| P1 2004–2012 | 284 | +0,10% | −1,97% | 33% | 1,03 | −0,32% | −1,30% .. +1,56% |
| P2 2013–2020 | 360 | −0,18% | −2,36% | 30% | 0,94 | −0,97% | −1,39% .. +1,22% |
| P3 2021–2026 | 220 | +0,23% | −2,61% | 35% | 1,04 | −0,87% | −2,73% .. +3,27% |

Rata-rata tahan sekitar 11 hari bursa. Lima trade terbaik menyumbang 37% (P2) dan 33% (P3) dari seluruh untung.

## Gate (P2 dan P3)
G1 untung > 0: P2 gagal, P3 lulus. G2 PF ≥ 1,3: gagal keduanya. G3 ≥ persentil 75 masuk acak: gagal keduanya (sinyal
mengalahkan hanya 38% dan 34% simulasi acak). G4 tetap untung tanpa 3 trade terbaik: gagal keduanya. G5 jumlah trade: lulus.
**Vonis: TIDAK LAYAK.**

## Temuan
- Tidak bisa dibedakan dari masuk acak. Sinyal kalah dari rata-rata masuk acak di P1 (+0,10% vs +1,95%) dan P3 (+0,23% vs
  +1,06%), dan setara di P2 (−0,18% vs +0,05%). Menumpuk filter tidak menambah nilai.
- Median trade rugi 2–2,6%; hanya sepertiga menang. Untung rata-rata yang tipis datang dari segelintir trade.
- Sensitif ke biaya: dengan 0,4% bolak-balik rata-rata +0,2..+0,6%, dengan 1,2% negatif di semua periode.
- Varian (tidak dipakai memilih): stop −15%, tahan tetap 20 hari memberi hasil serupa, bergantung periode, selang lebar.

## Catatan yang harus ikut dibaca
- **V-RAW (hanya persilangan MACD, tanpa filter) tampak positif di P1 (+1,32%) dan P3 (+3,07%, PF 1,65), tetapi negatif di P2
  (−0,13%).** Ini TIDAK boleh dibaca sebagai temuan: varian itu tanpa filter likuiditas (saham sepi yang biaya 0,8% tidak
  realistis dan harganya bisa melonjak), dan kontrol acak kami sendiri juga positif di P1 (+1,95%) dan P3 (+1,06%). Itu tanda
  **bias penyintas**: universe uji adalah saham yang masih terdaftar dan punya riwayat panjang, jadi masuk acak pun cenderung
  untung. Apa pun yang tampak untung di universe ini harus dibandingkan dengan kontrol acak, dan V-RAW tidak punya kontrol
  yang dikunci. Kalau mau dikejar, perlu protokol baru yang dikunci dulu, bukan dibaca dari tabel ini.
- Hanya mode Swing harian. Mode Day Trade (bar 60 menit) tidak teruji karena tidak ada data intraday panjang.
- Replikasi kode Pine oleh kami, bukan eksekusi di TradingView.
- Vonis tidak berarti MACD "salah" secara umum; hanya aturan indikator ini, apa adanya, tidak terbukti untung setelah biaya.
