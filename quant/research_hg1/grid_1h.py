"""HG1: grid backtest 1 jam. Aturan: ATURAN_TERKUNCI.md (dikunci sebelum dijalankan)."""
import glob, json, os, itertools
import numpy as np, pandas as pd

HERE = os.path.dirname(os.path.abspath(__file__))
FEE = 0.008
SPLIT = pd.Timestamp("2025-06-01").date()
DIRS = ["long", "short"]
TRIGS = ["E0", "E1", "E2", "E3", "E4"]
TPS = [0.01, 0.02, 0.03, 0.05]
SLS = [0.01, 0.02, 0.03]
HOLDS = {"EOD": 0, "1D": 1, "3D": 3}
rng = np.random.default_rng(20261208)


def load(path):
    d = pd.read_csv(path, index_col=0, parse_dates=True)
    d.index = d.index.tz_convert("Asia/Jakarta")
    d = d[["Open", "High", "Low", "Close", "Volume"]].astype(float)
    d = d[(d.Open > 0) & (d.High >= d.Low)]
    d["date"] = d.index.date
    days = sorted(set(d.date))
    di = {x: i for i, x in enumerate(days)}
    d["dayidx"] = d.date.map(di)
    return d.reset_index(drop=True)


def triggers(d):
    c, h, l, v = d.Close.values, d.High.values, d.Low.values, d.Volume.values
    prev_h, prev_l = np.r_[np.nan, h[:-1]], np.r_[np.nan, l[:-1]]
    dclose = d.groupby("dayidx").Close.last()
    prev_day_close = d.dayidx.map(lambda k: dclose.get(k - 1, np.nan)).values
    vavg = pd.Series(v).shift(1).rolling(20).mean().values
    return {
        "E0": np.ones(len(d), bool),
        "E1": c > prev_h,
        "E2": c <= 0.98 * prev_day_close,
        "E3": v > 2 * vavg,
        "E4": c < prev_l,
    }


def exits(d, direction, tp, sl, hold):
    """Untuk setiap bar sinyal i: masuk open i+1. Kembalikan (net, exit_idx, valid)."""
    n = len(d)
    o, h, l, c = d.Open.values, d.High.values, d.Low.values, d.Close.values
    day = d.dayidx.values
    last_of_day = np.r_[day[1:] != day[:-1], True]
    # bar terakhir boleh dipegang: bar terakhir dari hari (dayidx masuk + hold)
    last_idx_of_day = pd.Series(np.arange(n)).groupby(day).max()
    e = np.arange(n) + 1  # bar masuk
    valid = e < n
    e = np.minimum(e, n - 1)
    valid &= ~last_of_day[e]  # bukan closing auction
    tgt_day = day[e] + HOLDS[hold]
    valid &= tgt_day <= day[-1]
    end = last_idx_of_day.reindex(np.minimum(tgt_day, day[-1])).values
    P = o[e]
    up, dn = (P * (1 + tp), P * (1 - sl)) if direction == "long" else (P * (1 - tp), P * (1 + sl))
    done = ~valid.copy()
    ret = np.full(n, np.nan)
    xi = np.full(n, -1)
    bad = np.zeros(n, bool)
    maxk = int((end - e).max()) + 1
    for k in range(maxk):
        j = np.minimum(e + k, n - 1)
        act = ~done & (e + k <= end)
        if not act.any():
            break
        oo, hh, ll, cc = o[j], h[j], l[j], c[j]
        if k > 0:
            bad |= act & (np.abs(oo / c[j - 1] - 1) > 0.40)
        if direction == "long":
            hit_sl = act & (ll <= dn)
            hit_tp = act & ~hit_sl & (hh >= up)
            px_sl = np.where(oo <= dn, oo, dn)
            px_tp = np.where(oo >= up, oo, up)
        else:
            hit_sl = act & (hh >= dn)
            hit_tp = act & ~hit_sl & (ll <= up)
            px_sl = np.where(oo >= dn, oo, dn)
            px_tp = np.where(oo <= up, oo, up)
        timeout = act & ~hit_sl & ~hit_tp & (e + k == end)
        for m, px in ((hit_sl, px_sl), (hit_tp, px_tp), (timeout, cc)):
            g = px / P - 1 if direction == "long" else 1 - px / P
            ret = np.where(m, g - FEE, ret)
            xi = np.where(m, j, xi)
            done |= m
    valid &= done & ~bad & ~np.isnan(ret)
    return ret, xi, valid


def take_nonoverlap(sig, ret, xi, valid):
    out, busy = [], -1
    for i in np.flatnonzero(sig & valid):
        if i + 1 <= busy:
            continue
        out.append(i)
        busy = xi[i]
    return np.array(out, int)


def stats(net, dates):
    if len(net) == 0:
        return dict(n=0, mean=np.nan, pf=np.nan, t_date=np.nan, win=np.nan)
    s = pd.Series(net).groupby(np.asarray(dates)).mean()
    t = s.mean() / (s.std(ddof=1) / np.sqrt(len(s))) if len(s) > 2 and s.std() > 0 else np.nan
    gp, gl = net[net > 0].sum(), -net[net < 0].sum()
    return dict(n=len(net), mean=float(net.mean()), pf=float(gp / gl) if gl > 0 else np.inf,
                t_date=float(t), win=float((net > 0).mean()))


def main():
    rows = []  # per kombinasi, per periode
    pools = {}  # untuk sampel acak: (dir,tp,sl,hold,period) -> array net semua bar valid
    trades = {}
    for path in sorted(glob.glob(os.path.join(HERE, "data", "*.csv"))):
        tk = os.path.basename(path)[:-4]
        d = load(path)
        trig = triggers(d)
        per = np.where(d.date.values < SPLIT, "A", "B")
        for dr, tp, sl, hd in itertools.product(DIRS, TPS, SLS, HOLDS):
            ret, xi, valid = exits(d, dr, tp, sl, hd)
            for p in "AB":
                m = valid & (per == p)
                pools.setdefault((dr, tp, sl, hd, p), []).append(ret[m])
            for tg in TRIGS:
                idx = take_nonoverlap(trig[tg], ret, xi, valid)
                key = (dr, tg, tp, sl, hd)
                lst = trades.setdefault(key, [])
                for i in idx:
                    lst.append((per[i], ret[i], d.date.values[i], tk))
        print("selesai", tk, flush=True)

    for key, lst in trades.items():
        df = pd.DataFrame(lst, columns=["p", "net", "date", "tk"])
        for p in "AB":
            sub = df[df.p == p]
            st = stats(sub.net.values, sub.date.values)
            rows.append(dict(zip(["dir", "trig", "tp", "sl", "hold"], key), period=p, **st))
    res = pd.DataFrame(rows)
    res.to_csv(os.path.join(HERE, "grid_results.csv"), index=False)

    A = res[(res.period == "A") & (res.n >= 200)].sort_values("t_date", ascending=False)
    top = A.head(10)
    B = res[res.period == "B"].set_index(["dir", "trig", "tp", "sl", "hold"])
    verdict = []
    for _, r in top.iterrows():
        k = (r.dir, r.trig, r.tp, r.sl, r.hold)
        b = B.loc[k]
        pool = np.concatenate(pools[(r.dir, r.tp, r.sl, r.hold, "B")])
        nB = int(b.n)
        rnd = np.array([rng.choice(pool, nB, replace=False).mean() for _ in range(1000)]) if nB else np.array([np.nan])
        p95 = float(np.nanpercentile(rnd, 95))
        ok = bool(b["mean"] > 0 and b.pf >= 1.1 and b.t_date >= 2.0 and b["mean"] > p95)
        verdict.append(dict(dir=r.dir, trig=r.trig, tp=r.tp, sl=r.sl, hold=r.hold,
                            A_n=int(r.n), A_mean=r["mean"], A_pf=r.pf, A_t=r.t_date,
                            B_n=nB, B_mean=b["mean"], B_pf=b.pf, B_t=b.t_date, B_win=b.win,
                            B_rand_mean=float(np.nanmean(rnd)), B_rand_p95=p95, LOLOS=ok))
    v = pd.DataFrame(verdict)
    v.to_csv(os.path.join(HERE, "top10_verdict.csv"), index=False)

    summ = {}
    for p in "AB":
        s = res[(res.period == p) & (res.n >= 50)]
        summ[p] = dict(kombinasi=len(s), positif=int((s["mean"] > 0).sum()),
                       t_ge_2=int(((s["mean"] > 0) & (s.t_date >= 2)).sum()))
    json.dump(summ, open(os.path.join(HERE, "summary.json"), "w"), indent=1)
    pd.set_option("display.width", 250)
    print(json.dumps(summ, indent=1))
    print(v.round(4).to_string())


if __name__ == "__main__":
    main()
