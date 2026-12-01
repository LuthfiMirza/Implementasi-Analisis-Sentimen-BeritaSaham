"""
EKSPLORATIF — "jebol ke bawah, lalu balik naik dengan banyak pembeli; keluar saat ramai jual".
Aturan DIKUNCI sebelum uji universe (1 Des 2026). Aturan ini dirancang SETELAH melihat kasus
BUMI Okt–Nov 2026, jadi hasil BUMI = ilustrasi, bukan bukti. Bukti = universe 130 saham 2021–2026.

ENTRY (sinyal di close hari t, beli di close t+1):
  1. Breakdown: dalam 15 hari terakhir ada close = terendah 60 hari.
  2. Turun >= 20% dari close tertinggi 60 hari.
  3. Hari t: close > SMA20 untuk PERTAMA kali sejak breakdown, candle hijau (close > open),
     dan volume >= 1,5x rata-rata volume 20 hari sebelumnya ("banyak yang beli").
EXIT (sinyal di close hari t, jual di close t+1) — yang pertama terjadi:
  a. "Ramai keluar": volume >= 1,5x rata-rata 20 hari, candle merah, close < close kemarin.
  b. Tren rusak: close < SMA20.
  c. Stop bencana: close <= entry x 0,85.
Biaya 0,8% roundtrip. Likuiditas: rata-rata nilai transaksi 20 hari >= Rp10 miliar.
Pembanding: entry acak (hari likuid apa saja) dengan aturan exit yang SAMA, 200x, seed 20261201.
"""
import sys, numpy as np, pandas as pd
sys.path.insert(0, "/Applications/XAMPP/xamppfiles/htdocs/Implementasi AnalisisSentimenBerita/laravel-app/quant/research_r1")
from load_data import load_prices

FEE = 0.8
px = load_prices(adjusted=True)
px["date"] = pd.to_datetime(px["date"])
px = px.sort_values(["ticker", "date"])


def prep(g):
    g = g.copy().reset_index(drop=True)
    g["sma20"] = g.close.rolling(20).mean()
    g["vavg"] = g.volume.shift(1).rolling(20).mean()
    g["val20"] = (g.close * g.volume).shift(1).rolling(20).mean()
    g["lo60"] = g.close.rolling(60).min()
    g["hi60"] = g.close.rolling(60).max()
    g["is_lo60"] = g.close <= g.lo60
    g["bd_recent"] = g.is_lo60.rolling(15).max().astype(bool)
    g["dd"] = g.close / g.hi60 - 1
    g["above"] = g.close > g.sma20
    g["vr"] = g.volume / g.vavg
    g["dist"] = (g.vr >= 1.5) & (g.close < g.open) & (g.close < g.close.shift(1))
    return g


def entries(g):
    out, armed = [], False
    for i in range(61, len(g) - 1):
        if g.is_lo60[i]:
            armed = True
        if not g.bd_recent[i]:
            armed = False
        if armed and g.above[i] and not g.above[i - 1] and g.close[i] > g.open[i] \
                and g.vr[i] >= 1.5 and g.dd[i] <= -0.20 and g.val20[i] >= 10e9:
            out.append(i)
            armed = False
    return out


def run_exit(g, i_sig):
    ie = i_sig + 1
    entry = g.close[ie]
    for j in range(ie + 1, len(g) - 1):
        why = "ramai_jual" if g.dist[j] else "<SMA20" if g.close[j] < g.sma20[j] else \
              "stop-15%" if g.close[j] <= entry * 0.85 else None
        if why:
            return dict(entry_date=g.date[ie], entry=entry, exit_date=g.date[j + 1],
                        exit=g.close[j + 1], days=j + 1 - ie, why=why,
                        net=(g.close[j + 1] / entry - 1) * 100 - FEE)
    return None  # masih terbuka di akhir data


rng = np.random.default_rng(20261201)
trades, rand = [], []
for t, g in px.groupby("ticker"):
    g = prep(g)
    for i in entries(g):
        r = run_exit(g, i)
        if r:
            trades.append(dict(t=t, sig=g.date[i], **r))
    liquid = np.where((g.val20 >= 10e9) & g.sma20.notna())[0]
    liquid = liquid[liquid < len(g) - 30]
    if len(liquid):
        for i in rng.choice(liquid, size=min(200, len(liquid)), replace=False):
            r = run_exit(g, int(i))
            if r:
                rand.append(r["net"])

T = pd.DataFrame(trades)
print("=== KASUS BUMI (ilustrasi, aturan dirancang dari kasus ini) ===")
print(T[T.t == "BUMI"][["sig", "entry_date", "entry", "exit_date", "exit", "days", "why", "net"]].round(2).to_string(index=False))

print("\n=== UNIVERSE 130 SAHAM, 2021-09 s/d 2026-11 ===")
n = T.net
win, loss = n[n > 0].sum(), -n[n <= 0].sum()
R = pd.Series(rand)
print(f"Sinyal: {len(T)} trade, {T.t.nunique()} saham | net rata2 {n.mean():+.2f}% | median {n.median():+.2f}% | "
      f"win {(n>0).mean()*100:.1f}% | PF {win/loss:.2f} | hold median {T.days.median():.0f} hari")
print(f"Entry acak (exit sama): n={len(R)} net rata2 {R.mean():+.2f}% | win {(R>0).mean()*100:.1f}%")
# bootstrap CI selisih
bs = [rng.choice(n.values, len(n)).mean() - rng.choice(R.values, len(R)).mean() for _ in range(2000)]
print(f"Selisih sinyal - acak: {n.mean()-R.mean():+.2f} pp, CI95 [{np.percentile(bs,2.5):+.2f}, {np.percentile(bs,97.5):+.2f}]")
print(f"Tanpa 5 trade terbaik: net rata2 {n.sort_values().iloc[:-5].mean():+.2f}%")
T["year"] = T.entry_date.dt.year
print("\nPer tahun:"); print(T.groupby("year").net.agg(["count", "mean", lambda s: (s > 0).mean() * 100]).round(2))
print("\nAlasan exit:"); print(T.groupby("why").net.agg(["count", "mean"]).round(2))
print("\nBUMI & DEWA saja:"); print(T[T.t.isin(["BUMI", "DEWA"])].groupby("t").net.agg(["count", "mean", "sum"]).round(2))
T.to_csv("output/research_il/breakdown_reclaim_trades.csv", index=False)
