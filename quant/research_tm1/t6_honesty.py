"""T6: uji kejujuran time machine (rencana §7 T6 + amandemen TM1-A4). Read-only."""
from __future__ import annotations

import json
import sys
from pathlib import Path

import numpy as np
import pandas as pd

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import data as D  # noqa: E402
import engine as E  # noqa: E402
import timemachine as T  # noqa: E402

OUT = HERE.parents[1] / "output" / "research_tm1"
PLANS = {"+5/-5 5h": (0.05, 0.05, 5), "+10/-7 10h": (0.07, 0.10, 10), "+20/-10 20h": (0.10, 0.20, 20)}  # (stop, target, hari)
WINDOWS = T.WINDOWS
N_STOCKS, STEP, HISTORY = 20, 10, 250
MAE_MAX, BIN_MAX, BIN_MIN_N = 0.05, 0.10, 30


def traded(g: pd.DataFrame) -> pd.DataFrame:
    return g[g["volume"] > 0].sort_values("date").reset_index(drop=True)


def pick_stocks(frames: dict, calendar: list[str], n: int = N_STOCKS, seed: int = T.SEED) -> tuple[list[str], int]:
    first = calendar[HISTORY]
    pool = []
    for t in sorted(frames):
        g = traded(frames[t])
        g = g[g["date"] <= first]
        if len(g) >= HISTORY + 1 and (g["close"] * g["volume"]).mean() >= 30e9:
            pool.append(t)
    rng = np.random.default_rng(seed)
    return sorted(rng.choice(pool, min(n, len(pool)), replace=False).tolist()), len(pool)


def eval_dates(calendar: list[str]) -> dict[str, list[str]]:
    p1_end, p2_start = E.PERIODS["P1"][1], E.PERIODS["P2"][0]
    return {"P1": [d for d in calendar[HISTORY::STEP] if d <= p1_end],
            "P2": [d for d in calendar if d >= p2_start][::STEP]}


def outcome(g: pd.DataFrame, i: int, stop: float, target: float, days: int, period_end: str) -> dict | None:
    """Hasil nyata rencana yang dibeli di close baris i; None bila belum lengkap di dalam periode."""
    if i + days >= len(g) or g["date"].iat[i + days] > period_end:
        return None
    ohlc = g[["open", "high", "low", "close"]].to_numpy(float)
    res = T.run_plan((ohlc[i + 1:i + 1 + days] / ohlc[i:i + days, 3:4])[None], stop, target)
    net = float(res["net"][0])
    return {"hit_target": int(res["kind"][0] == "target"), "hit_stop": int(res["kind"][0] == "stop"),
            "untung": int(net > 0), "net": net}


def build_points(frames: dict, stocks: list[str], dates: dict, n_paths: int = T.N_PATHS) -> pd.DataFrame:
    rows = []
    for ticker in stocks:
        g = traded(frames[ticker])
        pos = {d: i for i, d in enumerate(g["date"])}
        for period, days_list in dates.items():
            end = E.PERIODS[period][1]
            for date in days_list:
                i = pos.get(date)
                if i is None or i < HISTORY:
                    continue
                for plan, (stop, target, days) in PLANS.items():
                    real = outcome(g, i, stop, target, days, end)
                    if real is None:
                        continue
                    for w in WINDOWS:
                        r = T.simulate(g, stop, target, days, w, asof=date, n_paths=n_paths)
                        s, n = r["simulasi"], r["nyata"]
                        rows.append({"ticker": ticker, "date": date, "period": period, "plan": plan, "window": w,
                                     "p_target": s["p_target"], "p_stop": s["p_stop"], "p_untung": s["p_untung"],
                                     "pred_net": s["rata_net"], "nyata_p_target": n.get("p_target", np.nan),
                                     "jendela_kurang": r["data_kurang"]} | real)
        print(ticker, "selesai", len(rows), flush=True)
    return pd.DataFrame(rows)


def calibration(pred: np.ndarray, actual: np.ndarray) -> dict:
    pred, actual = np.asarray(pred, float), np.asarray(actual, float)
    b = np.clip(np.floor(pred * 10 + 1e-9).astype(int), 0, 9)
    bins = []
    for k in range(10):
        s = b == k
        if s.any():
            bins.append({"kelompok": f"{k * 10}-{k * 10 + 10}%", "n": int(s.sum()), "prediksi": float(pred[s].mean()),
                         "nyata": float(actual[s].mean()), "selisih": float(abs(pred[s].mean() - actual[s].mean()))})
    big = [x["selisih"] for x in bins if x["n"] >= BIN_MIN_N]
    return {"n": int(len(pred)), "selisih_rata": float(sum(x["n"] * x["selisih"] for x in bins) / len(pred)),
            "selisih_kelompok_terburuk": float(max(big)) if big else None,
            "rata_prediksi": float(pred.mean()), "rata_nyata": float(actual.mean()), "kelompok": bins}


def passes(c: dict) -> bool:
    return bool(c["selisih_rata"] <= MAE_MAX and c["selisih_kelompok_terburuk"] is not None
                and c["selisih_kelompok_terburuk"] <= BIN_MAX)


def analyse(pts: pd.DataFrame) -> dict:
    out: dict = {"utama": {}, "per_rencana": {}, "p_stop": {}, "p_untung": {}, "kejadian_nyata": {}, "tiga_jendela_positif": {}}
    for w in WINDOWS:
        for p in E.PERIODS:
            s = pts[(pts.window == w) & (pts.period == p)]
            key = f"{w}_{p}"
            out["utama"][key] = calibration(s.p_target, s.hit_target) | {"jendela_kurang": float(s.jendela_kurang.mean())}
            out["utama"][key]["lulus_syarat"] = passes(out["utama"][key])
            out["p_stop"][key] = calibration(s.p_stop, s.hit_stop)
            out["p_untung"][key] = calibration(s.p_untung, s.untung)
            v = s.dropna(subset=["nyata_p_target"])
            out["kejadian_nyata"][key] = calibration(v.nyata_p_target, v.hit_target) | {
                "brier": float(((v.nyata_p_target - v.hit_target) ** 2).mean()),
                "brier_simulasi_titik_sama": float(((v.p_target - v.hit_target) ** 2).mean())}
            for plan in PLANS:
                q = s[s.plan == plan]
                base = pts[(pts.window == w) & (pts.period == "P1") & (pts.plan == plan)].hit_target.mean()
                brier = float(((q.p_target - q.hit_target) ** 2).mean())
                ref = float(((base - q.hit_target) ** 2).mean())
                c = calibration(q.p_target, q.hit_target)
                out["per_rencana"][f"{key}_{plan}"] = {k: c[k] for k in
                    ["n", "selisih_rata", "selisih_kelompok_terburuk", "rata_prediksi", "rata_nyata"]} | {
                    "brier": brier, "brier_satu_angka": ref, "skill": float(1 - brier / ref),
                    "korelasi": float(np.corrcoef(q.p_target, q.hit_target)[0, 1])}
    chosen = min(WINDOWS, key=lambda w: (out["utama"][f"{w}_P1"]["selisih_rata"], w))
    out["jendela_terpilih_P1"] = chosen
    out["LULUS_GERBANG"] = out["utama"][f"{chosen}_P2"]["lulus_syarat"]
    wide = pts.pivot_table(index=["ticker", "date", "plan", "period"], columns="window", values="pred_net")
    real = pts[pts.window == chosen].set_index(["ticker", "date", "plan", "period"])["net"]
    flag = (wide > 0).all(axis=1)
    j = pd.DataFrame({"positif": flag, "net": real.reindex(wide.index)}).reset_index()
    for p in E.PERIODS:
        for plan in ["semua", *PLANS]:
            s = j[(j.period == p) & ((j.plan == plan) | (plan == "semua"))]
            a, b = s[s.positif].net, s[~s.positif].net
            out["tiga_jendela_positif"][f"{p}_{plan}"] = {
                "n_positif": int(len(a)), "net_nyata_positif": float(a.mean()) if len(a) else None,
                "n_lain": int(len(b)), "net_nyata_lain": float(b.mean()) if len(b) else None}
    return out


def chart(summary: dict) -> None:
    import matplotlib

    matplotlib.use("Agg")
    import matplotlib.pyplot as plt

    fig, axes = plt.subplots(1, 2, figsize=(11, 5), sharey=True)
    for ax, p in zip(axes, E.PERIODS):
        ax.plot([0, 100], [0, 100], color="#888", ls="--", lw=1, label="jujur sempurna")
        ax.fill_between([0, 100], [-10, 90], [10, 110], color="#888", alpha=0.12, label="toleransi ±10")
        for w, color in zip(WINDOWS, ["#c0392b", "#4a7dbd", "#2e7d32"]):
            bins = [b for b in summary["utama"][f"{w}_{p}"]["kelompok"] if b["n"] >= BIN_MIN_N]
            ax.plot([b["prediksi"] * 100 for b in bins], [b["nyata"] * 100 for b in bins], "o-", color=color,
                    label=f"{w} hari (selisih {summary['utama'][f'{w}_{p}']['selisih_rata'] * 100:.1f})")
        ax.set_xlim(0, 75), ax.set_ylim(0, 75)
        ax.set_title(f"{p}: kata mesin vs kenyataan (kena target)")
        ax.set_xlabel("peluang menurut mesin (%)")
        ax.legend(fontsize=8)
    axes[0].set_ylabel("yang benar-benar terjadi (%)")
    fig.tight_layout()
    fig.savefig(OUT / "t6_calibration.png", dpi=130)
    plt.close(fig)


def main():
    frames = D.ticker_frames()
    calendar = sorted(D.load_prices()["date"].unique().tolist())
    stocks, pool = pick_stocks(frames, calendar)
    dates = eval_dates(calendar)
    print("kumpulan", pool, "dipilih", stocks, "\nP1", dates["P1"][0], dates["P1"][-1], len(dates["P1"]),
          "P2", dates["P2"][0], dates["P2"][-1], len(dates["P2"]), flush=True)
    pts = build_points(frames, stocks, dates)
    summary = {"snapshot_sha256": D.sha256(), "saham": stocks, "kumpulan": pool, "rencana": PLANS} | analyse(pts)
    OUT.mkdir(parents=True, exist_ok=True)
    pts.round(5).to_csv(OUT / "t6_points.csv", index=False)
    (OUT / "t6_summary.json").write_text(json.dumps(summary, indent=2))
    chart(summary)
    report(summary)


def report(s: dict) -> None:
    f = lambda x: "-" if x is None else f"{x * 100:5.1f}"
    print("\n== UTAMA P(target), 3 rencana digabung")
    for k, c in s["utama"].items():
        print(f"{k:8s} n={c['n']:5d} selisih rata {f(c['selisih_rata'])} terburuk {f(c['selisih_kelompok_terburuk'])} "
              f"pred {f(c['rata_prediksi'])} nyata {f(c['rata_nyata'])} kurang {f(c['jendela_kurang'])} lulus={c['lulus_syarat']}")
    print("JENDELA TERPILIH (P1):", s["jendela_terpilih_P1"], "| GERBANG P2:", "LULUS" if s["LULUS_GERBANG"] else "GAGAL")
    w = s["jendela_terpilih_P1"]
    for p in E.PERIODS:
        print(f"-- kelompok {w} {p}")
        for b in s["utama"][f"{w}_{p}"]["kelompok"]:
            print(f"   {b['kelompok']:8s} n={b['n']:5d} pred {f(b['prediksi'])} nyata {f(b['nyata'])} selisih {f(b['selisih'])}")
    print("\n== per rencana")
    for k, c in s["per_rencana"].items():
        print(f"{k:22s} n={c['n']:5d} selisih {f(c['selisih_rata'])} terburuk {f(c['selisih_kelompok_terburuk'])} pred {f(c['rata_prediksi'])} "
              f"nyata {f(c['rata_nyata'])} skill {c['skill'] * 100:+5.1f}% korelasi {c['korelasi']:+.3f}")
    for name in ["p_stop", "p_untung", "kejadian_nyata"]:
        print("\n==", name)
        for k, c in s[name].items():
            extra = f" brier {c['brier']:.4f} vs simulasi {c['brier_simulasi_titik_sama']:.4f}" if "brier" in c else ""
            print(f"{k:8s} selisih {f(c['selisih_rata'])} terburuk {f(c['selisih_kelompok_terburuk'])} pred {f(c['rata_prediksi'])} nyata {f(c['rata_nyata'])}{extra}")
    print("\n== rata net prediksi > 0 di ketiga jendela -> hasil nyata (net %)")
    for k, c in s["tiga_jendela_positif"].items():
        g = lambda x: "-" if x is None else f"{x * 100:+.2f}"
        print(f"{k:18s} positif n={c['n_positif']:5d} nyata {g(c['net_nyata_positif'])} | lain n={c['n_lain']:5d} nyata {g(c['net_nyata_lain'])}")


if __name__ == "__main__":
    main()
