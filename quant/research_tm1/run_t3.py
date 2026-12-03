"""T3: uji 12 strategi (aturan §5-§6 + amandemen TM1-A1). Read-only; keluaran di output/research_tm1/."""
from __future__ import annotations

import json
import sys
from pathlib import Path

import numpy as np
import pandas as pd

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
sys.path.insert(0, str(ROOT / "quant" / "research_r5"))
sys.path.insert(0, str(HERE))

import basket_momentum as BM  # noqa: E402
import data as D  # noqa: E402
import engine as E  # noqa: E402
import signals as S  # noqa: E402
import trend_market as TM  # noqa: E402
import trend_stocks as TS  # noqa: E402

OUT = ROOT / "output" / "research_tm1"
BINDING = {"S1": "vonis lama R1-B berlaku: TIDAK LAYAK", "S2": "vonis lama R4 berlaku: TIDAK LAYAK",
           "S5": "ditentukan uji maju", "S6": "ditentukan uji maju",
           "S7": "vonis lama R6 berlaku: unggul, tapi turun terlalu dalam -> TIDAK LAYAK"}


def basic(tr: pd.DataFrame, shift: float = 0.0) -> dict:
    if not len(tr):
        return {"n": 0}
    net = tr.net.to_numpy() + shift
    out = {"n": len(tr), "avg": float(net.mean()), "win": float((net > 0).mean()), "pf": E.profit_factor(net)}
    for p in E.PERIODS:
        s = (tr.period == p).to_numpy()
        out[f"n_{p}"] = int(s.sum())
        out[f"avg_{p}"] = float(net[s].mean()) if s.any() else None
    return out


def evaluate(key, frames, universe, market_on):
    cfg = S.STRATEGIES[key]
    tr, unfinished = E.strategy_trades(key, frames, universe)
    rand = E.random_benchmark(tr, frames, cfg["exit"], universe == "luas") if len(tr) else None
    m = E.metrics(tr, rand)
    m["belum_selesai"] = unfinished
    if len(tr):
        tr["acak"] = rand
        tr["ihsg_on"] = [bool(market_on.asof(pd.Timestamp(d))) for d in tr.signal_date]
        m["exit"] = tr.result.value_counts().to_dict()
    return tr, m


def info_variants(key, frames, tr):
    v = {"biaya_0.4": basic(tr, E.FEE - 0.004), "biaya_1.2": basic(tr, E.FEE - 0.012),
         "ihsg_on": basic(tr[tr.ihsg_on]), "ihsg_off": basic(tr[~tr.ihsg_on])}
    if key in ("S8", "S9", "S10", "S11", "S12"):
        for name, spec in [("H5", ("hold", 5)), ("H20", ("hold", 20)), ("exit_S1", S.GAB)]:
            v[name] = basic(E.strategy_trades(key, frames, exit_spec=spec)[0])
    if key == "S4":
        v["beli_close_t"] = basic(E.strategy_trades(key, frames, entry_lag=0)[0])
    if key in ("S5", "S6"):
        v["satu_posisi"] = basic(E.strategy_trades(key, frames, one_position=True)[0])
    return v


def basket(px_frames, ihsg):
    built = {}
    for t, g in sorted(px_frames.items()):
        g = g.assign(date=pd.to_datetime(g.date))[["date", "open", "high", "low", "close", "volume"]].dropna(subset=["close"])
        if len(g) >= 60:
            built[t] = TS.indicators(g[g["close"] > 0])
    mkt = TM.add_market_indicators(ihsg)
    market_on = mkt.set_index("date")["ma50_gt_ma200"].fillna(False).astype(bool)
    close, elig, liq, mom = BM.panels(built)
    res = {}
    for name, (s, e) in {"P1": E.PERIODS["P1"], "P2": E.PERIODS["P2"], "gabungan": (E.PERIODS["P1"][0], D.FREEZE)}.items():
        eq, contrib = BM.simulate(close, elig, liq, mom, market_on, s, e, 30e9)
        m = BM.stats(eq)
        rc = np.array([BM.stats(BM.simulate(close, elig, liq, mom, market_on, s, e, 30e9,
                                            rng=np.random.default_rng(E.SEED + i))[0])["cagr"] for i in range(E.N_RANDOM)])
        bh, _ = BM.ihsg_curves(s, e, mkt)
        top3 = sum(v for v in sorted(contrib.values(), reverse=True)[:3] if v > 0)
        res[name] = m | {"ihsg": BM.stats(bh), "acak_cagr_median": float(np.median(rc)), "acak_cagr_p75": float(np.percentile(rc, 75)),
                         "persentil_vs_acak": float((rc < m["cagr"]).mean() * 100),
                         "untung_tanpa_top3_rp": float(eq.iloc[-1] - BM.CAPITAL - top3)}
        if name == "gabungan":
            eq.to_csv(OUT / "equity_S7.csv", header=["equity"])
    return res


def main():
    OUT.mkdir(parents=True, exist_ok=True)
    raw = D.ticker_frames()
    frames = {t: S.indicators(g) for t, g in raw.items()}
    ihsg = D.load_ihsg()
    market_on = TM.add_market_indicators(ihsg).set_index("date")["ma50_gt_ma200"].fillna(False).astype(bool)
    summary = {"snapshot_sha256": D.sha256(), "ihsg_sha256": D.sha256(D.IHSG_SNAPSHOT), "seed": E.SEED,
               "periode": E.PERIODS, "strategi": {}}
    table = []
    for key, cfg in S.STRATEGIES.items():
        tr, m = evaluate(key, frames, "luas", market_on)
        g = E.gates(m)
        item = {"nama": cfg["name"], "luas": m, "syarat": g, "mengikat": BINDING.get(key, g["vonis"]),
                "info": info_variants(key, frames, tr)}
        tr.round(6).to_csv(OUT / f"trades_{key}.csv", index=False)
        if "asal" in cfg:
            atr, am = evaluate(key, frames, "asal", market_on)
            item["asal"] = am
            item["info"]["asal_dengan_likuiditas"] = basic(E.strategy_trades(key, frames, "asal", need_liquid=True)[0])
            atr.round(6).to_csv(OUT / f"trades_{key}_asal.csv", index=False)
        summary["strategi"][key] = item
        table.append({"kode": key, "nama": cfg["name"], **{k: m.get(k) for k in
                      ["n", "n_P1", "n_P2", "avg", "avg_P1", "avg_P2", "median", "win", "pf", "hold", "acak", "selisih",
                       "selisih_P1", "selisih_P2", "ci99_low", "ci99_high", "avg_tanpa_top5", "avg_per_tanggal", "belum_selesai"]},
                      **g, "keputusan_mengikat": item["mengikat"]})
        print(key, "selesai", flush=True)
    summary["strategi"]["S7"] = {"nama": "KERANJANG_R6", "portofolio": basket(raw, ihsg), "mengikat": BINDING["S7"],
                                 "catatan": "portofolio bulanan; syarat L1-L6 per trade tidak berlaku"}
    table.append({"kode": "S7", "nama": "KERANJANG_R6", "vonis": "portofolio (L1-L6 tidak berlaku)",
                  "keputusan_mengikat": BINDING["S7"]})
    table.sort(key=lambda r: int(r["kode"][1:]))
    pd.DataFrame(table).round(6).to_csv(OUT / "table_main.csv", index=False)
    (OUT / "summary.json").write_text(json.dumps(summary, indent=2, default=float))

    pct = lambda x: f"{x * 100:+.2f}"
    print("\nU-LUAS (net %/trade)")
    for r in table:
        if r["kode"] == "S7":
            continue
        print(f"{r['kode']:4s}{r['nama']:17s} n={r['n']:5d} P1 {pct(r['avg_P1'])} P2 {pct(r['avg_P2'])} all {pct(r['avg'])} PF {r['pf']:.2f} "
              f"win {r['win']*100:.0f} acak {pct(r['acak'])} selisih {pct(r['selisih'])} [{pct(r['ci99_low'])},{pct(r['ci99_high'])}] "
              f"(P1 {pct(r['selisih_P1'])} P2 {pct(r['selisih_P2'])}) top5 {pct(r['avg_tanpa_top5'])} tgl {pct(r['avg_per_tanggal'])} "
              + "".join("v" if r[f"L{i}"] else "x" for i in range(1, 7)) + f" {r['vonis']} blm={r['belum_selesai']}")
    for key, it in summary["strategi"].items():
        if key == "S7":
            continue
        if "asal" in it:
            a = it["asal"]
            print(f"ASAL {key} n={a['n']} P1 {a['n_P1']}:{pct(a['avg_P1'])} P2 {a['n_P2']}:{pct(a['avg_P2'])} all {pct(a['avg'])} PF {a['pf']:.2f} selisih {pct(a['selisih'])} ci99low {pct(a['ci99_low'])}")
        for n, v in it["info"].items():
            if v["n"]:
                p = lambda x: "-" if x is None else pct(x)
                print(f"  info {key} {n:22s} n={v['n']:5d} all {pct(v['avg'])} P1 {p(v['avg_P1'])} P2 {p(v['avg_P2'])} PF {v['pf']:.2f}")
    for p, v in summary["strategi"]["S7"]["portofolio"].items():
        print(f"S7 {p}: Rp18jt->{v['final']/1e6:.1f}jt CAGR {v['cagr']*100:.1f} DD {v['max_dd']*100:.1f} IHSG CAGR {v['ihsg']['cagr']*100:.1f} DD {v['ihsg']['max_dd']*100:.1f} acak med {v['acak_cagr_median']*100:.1f} p75 {v['acak_cagr_p75']*100:.1f} persentil {v['persentil_vs_acak']:.0f} tanpa_top3 {v['untung_tanpa_top3_rp']/1e6:.1f}jt")


if __name__ == "__main__":
    main()
