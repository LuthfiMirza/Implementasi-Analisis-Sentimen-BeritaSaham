"""OD1 backtest (aturan: ATURAN_TERKUNCI.md)."""
from pathlib import Path
import numpy as np
import pandas as pd

D = Path(__file__).resolve().parent / "data"
DROPS = (0.02, 0.03)
FEE, FEE_LOW = 0.008, 0.004


def tick(p):
    return 1 if p < 200 else 2 if p < 500 else 5 if p < 2000 else 10 if p < 5000 else 25


def floor_tick(p):
    return np.floor(p / tick(p) + 1e-9) * tick(p)


daily = pd.read_csv(D / "daily.csv")
daily["val"] = daily.close * daily.volume
daily["liq"] = daily.groupby("ticker").val.transform(lambda s: s.shift(1).rolling(20).mean())
LIQ = set(zip(daily[daily.liq >= 30e9].ticker, daily[daily.liq >= 30e9].date))


def liquid_asof(t, day, cache={}):
    if t not in cache:
        g = daily[daily.ticker == t]
        cache[t] = pd.Series(g.liq.to_numpy(), index=g.date.to_numpy())
    s = cache[t]
    s = s[s.index <= day]
    return len(s) > 0 and s.iloc[-1] >= 30e9


def run_a(days):
    """days: iterable (ticker, date, open, low, close)."""
    rows = []
    for t, day, o, low, c in days:
        for d in DROPS:
            lim = floor_tick(o * (1 - d))
            if low < lim:
                rows.append((f"A{int(d*100)}", t, day, lim, c, c / lim - 1, c / o - 1))
            rows_all.append((t, day, c / o - 1)) if d == DROPS[0] else None
    return rows


def intraday(path, step):
    df = pd.read_csv(D / path, parse_dates=["bar_time"])
    df = df[(df.bar_time.dt.second == 0) & (df.bar_time.dt.minute % step == 0) & (df.open > 0)]
    hm = df.bar_time.dt.hour * 100 + df.bar_time.dt.minute
    df = df[(hm >= 900) & (hm < 1550)].assign(hm=hm, day=df.bar_time.dt.strftime("%Y-%m-%d"))
    trades, at_time, days = [], {}, []
    for (t, day), g in df.sort_values("bar_time").groupby(["ticker", "day"], sort=False):
        if g.hm.iloc[0] > 905 or len(g) < 30:
            continue
        o_, h_, l_, c_, hm_ = (g[k].to_numpy() for k in ["open", "high", "low", "close", "hm"])
        o, exit_px = o_[0], c_[-1]
        days.append((t, day, o, l_.min(), exit_px))
        for k, m in enumerate(hm_):
            at_time.setdefault((t, int(m)), []).append(exit_px / c_[k] - 1)
        for d in DROPS:
            low, dipped = 1e18, False
            for i in range(len(g)):
                if hm_[i] >= 1100:
                    break
                low = min(low, l_[i])
                if hm_[i] < 1000 and low <= o * (1 - d):
                    dipped = True
                if dipped and c_[i] >= low * 1.01 and i + 1 < len(g):
                    entry = c_[i]
                    trades.append((f"B{int(d*100)}", t, day, int(hm_[i]), entry, exit_px, exit_px / entry - 1))
                    px = exit_px
                    for j in range(i + 1, len(g)):
                        if l_[j] < low:
                            px = min(low - tick(low), o_[j])
                            break
                    trades.append((f"C{int(d*100)}", t, day, int(hm_[i]), entry, px, px / entry - 1))
                    break
    tr = pd.DataFrame(trades, columns=["var", "ticker", "date", "hm", "entry", "exit", "gross"])
    tr["bench"] = [np.mean(at_time[(r.ticker, r.hm)]) for r in tr.itertuples()]
    return tr, days


def summarize(name, tr, scope):
    out = []
    mid = sorted(tr.date.unique())[len(tr.date.unique()) // 2] if len(tr) else ""
    for var, g in tr.groupby("var"):
        net = g.gross - FEE
        by_day = net.groupby(g.date).mean()
        t = by_day.mean() / (by_day.std(ddof=1) / np.sqrt(len(by_day))) if len(by_day) > 2 else np.nan
        out.append(dict(data=name, kelompok=scope, var=var, n=len(g), hari=len(by_day),
                        menang=(net > 0).mean() * 100, kotor=g.gross.mean() * 100,
                        net04=(g.gross.mean() - FEE_LOW) * 100, net08=net.mean() * 100,
                        paruh1=net[g.date < mid].mean() * 100, paruh2=net[g.date >= mid].mean() * 100,
                        acak08=(g.bench.mean() - FEE) * 100, t=t))
    return out


def table_a(name, days):
    rows, bench = [], {}
    for t, day, o, low, c in days:
        bench.setdefault(t, []).append(c / o - 1)
        for d in DROPS:
            lim = floor_tick(o * (1 - d))
            if low < lim:
                rows.append((f"A{int(d*100)}", t, day, lim, c, c / lim - 1))
    tr = pd.DataFrame(rows, columns=["var", "ticker", "date", "entry", "exit", "gross"])
    tr["bench"] = tr.ticker.map({k: np.mean(v) for k, v in bench.items()})
    return tr


results = []
d_days = [(r.ticker, r.date, r.open, r.low, r.close) for r in daily.itertuples()]
bumi = [x for x in d_days if x[0] == "BUMI"]
liq_days = [x for x in d_days if (x[0], x[1]) in LIQ]
results += summarize("harian 2021-26", table_a("d", bumi), "BUMI")
results += summarize("harian 2021-26", table_a("d", liq_days), "likuid")

detail = {}
for name, path, step in [("5 menit", "m5.csv", 5), ("1 menit", "m1.csv", 1)]:
    tr, days = intraday(path, step)
    liq = tr[[liquid_asof(r.ticker, r.date) for r in tr.itertuples()]]
    results += summarize(name, tr[tr.ticker == "BUMI"], "BUMI") + summarize(name, liq, "likuid")
    if name == "5 menit":
        a_b = table_a("5", [x for x in days if x[0] == "BUMI"])
        a_l = table_a("5", [x for x in days if liquid_asof(x[0], x[1])])
        results += summarize(name, a_b, "BUMI") + summarize(name, a_l, "likuid")
    detail[name] = (tr, days)

res = pd.DataFrame(results)
res.to_csv(Path(__file__).resolve().parent / "hasil.csv", index=False)
pd.set_option("display.width", 220)
print(res.round(2).to_string(index=False))

tr1, days1 = detail["1 menit"]
tr5, days5 = detail["5 menit"]
print("\n== BUMI: hari-hari dibanting >=2% dari harga buka pada jam pertama (5 menit)")
m5 = pd.read_csv(D / "m5.csv", parse_dates=["bar_time"])
m5 = m5[(m5.ticker == "BUMI") & (m5.bar_time.dt.minute % 5 == 0) & (m5.bar_time.dt.second == 0)]
rows = []
for day, g in m5.groupby(m5.bar_time.dt.date):
    hm = g.bar_time.dt.hour * 100 + g.bar_time.dt.minute
    g = g[(hm >= 900) & (hm < 1550)]
    hm = g.bar_time.dt.hour * 100 + g.bar_time.dt.minute
    o = g.open.iloc[0]
    first = g[hm < 1000]
    if len(first) and first.low.min() <= o * 0.98:
        low_t = first.low.idxmin()
        after = g.loc[low_t:]
        rows.append(dict(tgl=str(day), buka=o, dasar_jam1=first.low.min(), jam=g.bar_time[low_t].strftime("%H:%M"),
                         turun=(first.low.min() / o - 1) * 100, tertinggi_sesudah=after.high.max(),
                         tutup=g.close.iloc[-1], tutup_vs_buka=(g.close.iloc[-1] / o - 1) * 100,
                         jebol_lagi=bool((g.loc[first.index[-1]:].low.iloc[1:] < first.low.min()).any())))
k = pd.DataFrame(rows)
total = m5.bar_time.dt.date.nunique()
print(f"{len(k)} dari {total} hari | tutup di atas harga buka: {(k.tutup_vs_buka > 0).sum()} | "
      f"tutup >=2% di atas dasar: {(k.tutup >= k.dasar_jam1 * 1.02).sum()} | jebol dasar lagi setelah 10:00: {k.jebol_lagi.sum()}")
print(k.round(2).tail(15).to_string(index=False))
