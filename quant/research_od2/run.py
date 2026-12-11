"""OD2 (aturan: ATURAN_TERKUNCI.md). Pakai data OD1 (quant/research_od1/data)."""
import itertools
from pathlib import Path
import numpy as np
import pandas as pd

HERE = Path(__file__).resolve().parent
D = HERE.parent / "research_od1" / "data"
FEE, SPLIT = 0.008, "2026-10-23"
pd.set_option("display.width", 220)
out = []


def p(*a):
    s = " ".join(str(x) for x in a)
    print(s)
    out.append(s)


# ---------- Bagian 1a: harian BUMI ----------
d = pd.read_csv(D / "daily.csv")
d["val"] = d.close * d.volume
d["liq"] = d.groupby("ticker").val.transform(lambda s: s.shift(1).rolling(20).mean())
LIQ = set(zip(d[d.liq >= 30e9].ticker, d[d.liq >= 30e9].date))
b = d[d.ticker == "BUMI"].copy()
b["rng"] = b.high / b.low - 1
b["up"] = b.high / b.open - 1
b["dn"] = b.low / b.open - 1
b["oc"] = b.close / b.open - 1
p("== 1a. BUMI harian", b.date.min(), "-", b.date.max(), "n =", len(b))
for col, name in [("rng", "rentang high-low"), ("up", "naik maks dari buka"), ("dn", "turun maks dari buka"), ("oc", "buka->tutup")]:
    s = b[col] * 100
    p(f"  {name:22s} median {s.median():+.1f}%  rata {s.mean():+.1f}%  p25 {s.quantile(.25):+.1f}%  p75 {s.quantile(.75):+.1f}%")
p(f"  hari rentang >=5%: {(b.rng >= .05).mean()*100:.0f}% | naik >=5% dari buka: {(b.up >= .05).mean()*100:.0f}% | "
  f"tutup >=5% di atas buka: {(b.oc >= .05).mean()*100:.0f}% | tutup di bawah buka: {(b.oc < 0).mean()*100:.0f}%")
for y, g in b.groupby(b.date.str[:4]):
    p(f"  {y}: n {len(g)} rentang median {g.rng.median()*100:.1f}%  hari >=5% {(g.rng >= .05).mean()*100:.0f}%")


# ---------- Bagian 1b: 5 menit, indikator ----------
def tick(px):
    return 1 if px < 200 else 2 if px < 500 else 5 if px < 2000 else 10 if px < 5000 else 25


m = pd.read_csv(D / "m5.csv", parse_dates=["bar_time"])
m = m[(m.bar_time.dt.second == 0) & (m.bar_time.dt.minute % 5 == 0) & (m.open > 0)]
m["hm"] = m.bar_time.dt.hour * 100 + m.bar_time.dt.minute
m = m[(m.hm >= 900) & (m.hm < 1550)].copy()
m["day"] = m.bar_time.dt.strftime("%Y-%m-%d")
m = m.sort_values(["ticker", "bar_time"]).reset_index(drop=True)
m = m[[(t, dd) in LIQ or t == "BUMI" for t, dd in zip(m.ticker, m.day)]]

# RSI kontinu per saham (Wilder), indikator lain per hari
def rsi(c):
    dlt = c.diff()
    g = dlt.clip(lower=0).ewm(alpha=1 / 14, adjust=False).mean()
    l = (-dlt.clip(upper=0)).ewm(alpha=1 / 14, adjust=False).mean()
    return 100 - 100 / (1 + g / l)


m["rsi"] = m.groupby("ticker").close.transform(rsi)
m["volx"] = m.groupby("ticker").volume.transform(lambda v: v / v.shift(1).rolling(20).mean())
grp = m.groupby(["ticker", "day"])
tp = (m.high + m.low + m.close) / 3
m["vwap"] = (tp * m.volume).groupby([m.ticker, m.day]).cumsum() / m.volume.groupby([m.ticker, m.day]).cumsum().replace(0, np.nan)
m["vwap_d"] = m.close / m.vwap - 1
m["open_d"] = m.close / grp.open.transform("first") - 1
m["lo_sf"] = grp.low.cummin()
m["hi_sf"] = grp.high.cummax()
m["pos"] = (m.close - m.lo_sf) / (m.hi_sf - m.lo_sf).replace(0, np.nan)
m["off_hi"] = m.close / m.hi_sf - 1
m["day_lo"] = grp.low.transform("min")
m["day_hi"] = grp.high.transform("max")
m["day_close"] = grp.close.transform("last")
full = grp.hm.transform("first").eq(900) & grp.hm.transform("count").ge(60)
m = m[full].copy()
m["is_low"] = m.low.eq(m.day_lo) & ~m.duplicated(["ticker", "day", "is_low_tmp"] if False else None) if False else m.low.eq(m.day_lo)
m["is_high"] = m.high.eq(m.day_hi)
first_low = m[m.is_low].groupby(["ticker", "day"]).head(1).index
first_high = m[m.is_high].groupby(["ticker", "day"]).head(1).index
m["L"] = m.index.isin(first_low)
m["H"] = m.index.isin(first_high)

for scope, g in [("BUMI", m[m.ticker == "BUMI"]), ("likuid", m)]:
    days = g.groupby(["ticker", "day"]).ngroups
    p(f"\n== 1b. {scope}: {days} saham-hari 5 menit ({g.day.min()} - {g.day.max()})")
    bucket = pd.cut(g.hm, [0, 905, 930, 1000, 1130, 1400, 1500, 1600],
                    labels=["09:00-05", "09:05-30", "09:30-10", "10-11:30", "11:30-14", "14-15", "15-15:50"], right=False)
    tl = bucket[g.L].value_counts(normalize=True).sort_index() * 100
    th = bucket[g.H].value_counts(normalize=True).sort_index() * 100
    p("  jam terjadinya   " + "  ".join(f"{k}" for k in tl.index))
    p("  LOW harian  %    " + "  ".join(f"{v:8.0f}" for v in tl.values))
    p("  HIGH harian %    " + "  ".join(f"{v:8.0f}" for v in th.values))
    lo_first = (g[g.L].set_index(["ticker", "day"]).bar_time < g[g.H].set_index(["ticker", "day"]).bar_time).mean()
    p(f"  low terjadi sebelum high: {lo_first*100:.0f}% hari")
    rng = (g.groupby(["ticker", "day"]).day_hi.first() / g.groupby(["ticker", "day"]).day_lo.first() - 1)
    lo2close = (g[g.L].day_close / g[g.L].low - 1)
    p(f"  rentang hari median {rng.median()*100:.1f}% (>=5%: {(rng>=.05).mean()*100:.0f}%) | dari LOW ke tutup median {lo2close.median()*100:.1f}% (hindsight)")
    cols = [("rsi", "RSI14 5m", 1), ("vwap_d", "jarak VWAP %", 100), ("open_d", "jarak dari buka %", 100),
            ("volx", "volume relatif x", 1), ("pos", "posisi rentang 0-1", 1), ("off_hi", "turun dari tertinggi %", 100)]
    late = g[g.hm >= 915]
    p(f"  {'indikator (median)':24s} {'di bar LOW':>11s} {'di bar HIGH':>11s} {'bar lain':>10s} {'LOW ≤ ini (p75)':>16s}")
    for c, n, k in cols:
        lo_v = late[late.L][c] * k
        p(f"  {n:24s} {lo_v.median():11.2f} {late[late.H][c].median()*k:11.2f} {late[~late.L & ~late.H][c].median()*k:10.2f} {lo_v.quantile(.75):16.2f}")
    # seberapa sering bar dengan ciri 'mirip low' memang low hari itu
    sim = late[(late.rsi <= 30) & (late.vwap_d <= -0.02)]
    p(f"  bar dengan RSI<=30 & VWAP<=-2%: {len(sim)} bar di {sim.groupby(['ticker','day']).ngroups} saham-hari; "
      f"yang benar-benar LOW hari itu {sim.L.mean()*100:.0f}%; harga tutup hari itu di atas close bar tsb {(sim.day_close > sim.close).mean()*100:.0f}%")


# ---------- Bagian 2: time machine ----------
m = m.reset_index(drop=True)
idx_by_day = {k: v.to_numpy() for k, v in m.groupby(["ticker", "day"]).groups.items()}
H, C, HM = m.high.to_numpy(), m.close.to_numpy(), m.hm.to_numpy()


def exit_px(rows, i, target):
    later = rows[rows > i]
    later = later[HM[later] < 1550]
    if not len(later):
        return None
    if target:
        lvl = C[i] * (1 + target)
        hit = later[H[later] >= lvl]
        if len(hit):
            return lvl
    return C[later[-1]]


cand = m[(m.hm >= 915) & (m.hm <= 1430)]
bench = {}
def bench_ret(t, dd, hm, target):
    """Amandemen A1: rata-rata beli di jam sama, saham sama, SEMUA hari pada paruh yang sama."""
    half = dd < SPLIT
    k = (t, hm, target, half)
    if k not in bench:
        vals = []
        for (tt, d2), rows in idx_by_day.items():
            if tt != t or (d2 < SPLIT) != half:
                continue
            i = rows[HM[rows] == hm]
            e = exit_px(rows, i[0], target) if len(i) else None
            if e is not None:
                vals.append(e / C[i[0]] - 1)
        bench[k] = np.mean(vals) if vals else None
    return bench[k]


res = []
for r, v, x, tgt in itertools.product([20, 25, 30, 35], [-.01, -.02, -.03], [0, 1.5, 3], [None, .03, .05]):
    sig = cand[(cand.rsi <= r) & (cand.vwap_d <= v) & (cand.volx.fillna(0) >= x)]
    sig = sig.groupby(["ticker", "day"]).head(1)
    rows_ = []
    for row in sig.itertuples():
        e = exit_px(idx_by_day[(row.ticker, row.day)], row.Index, tgt)
        if e is None:
            continue
        bn = bench_ret(row.ticker, row.day, row.hm, tgt)
        rows_.append((row.ticker, row.day, e / row.close - 1 - FEE, (bn if bn is not None else np.nan) - FEE))
    tr = pd.DataFrame(rows_, columns=["t", "day", "net", "acak"])
    for half, g in [("A", tr[tr.day < SPLIT]), ("B", tr[tr.day >= SPLIT])]:
        by = g.groupby("day").net.mean()
        res.append(dict(rsi=r, vwap=v, volx=x, jual=tgt or "tutup", half=half, n=len(g),
                        net=g.net.mean() * 100, acak=g.acak.mean() * 100, menang=(g.net > 0).mean() * 100,
                        t=by.mean() / (by.std(ddof=1) / np.sqrt(len(by))) if len(by) > 2 else np.nan,
                        bumi_n=(g.t == "BUMI").sum(), bumi=g[g.t == "BUMI"].net.mean() * 100))
R = pd.DataFrame(res)
R.to_csv(HERE / "grid.csv", index=False)
A = R[(R.half == "A") & (R.n >= 20)].sort_values("net", ascending=False)
p(f"\n== 2. Time machine: {len(R[R.half=='A'])} aturan dicoba di paruh A (< {SPLIT})")
p(f"  aturan net>0 di A: {(A.net > 0).sum()} dari {len(A)} | rata semua aturan A {A.net.mean():+.2f}%")
p("  5 terbaik di A:")
p(A.head(5)[["rsi", "vwap", "volx", "jual", "n", "net", "acak", "menang", "t"]].round(2).to_string(index=False))
best = A.iloc[0]
Bb = R[(R.half == "B") & (R.rsi == best.rsi) & (R.vwap == best.vwap) & (R.volx == best.volx) & (R.jual == best.jual)].iloc[0]
p(f"\n  ATURAN TERPILIH: RSI<={best.rsi:g}, VWAP<={best.vwap*100:g}%, volx>={best.volx:g}, jual {best.jual}")
p(f"  paruh A: n {best.n} net {best.net:+.2f}% acak {best.acak:+.2f}% t {best.t:.2f}")
p(f"  paruh B: n {Bb.n} net {Bb.net:+.2f}% acak {Bb.acak:+.2f}% menang {Bb.menang:.0f}% t {Bb.t:.2f} | BUMI n {Bb.bumi_n} net {Bb.bumi:+.2f}%")
ok = Bb.net > 0 and Bb.net > Bb.acak and Bb.t > 2 and Bb.n >= 30 and not (Bb.bumi < 0)
p(f"  VONIS: {'LOLOS' if ok else 'TIDAK LOLOS'}")
Bt = R[(R.half == "B") & (R.n >= 20)]
p(f"  info: di paruh B, aturan net>0: {(Bt.net > 0).sum()} dari {len(Bt)}; rata semua {Bt.net.mean():+.2f}%")
(HERE / "hasil.txt").write_text("\n".join(out) + "\n")
