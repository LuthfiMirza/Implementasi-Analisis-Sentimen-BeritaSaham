"""T4: profil risiko tiap strategi dari trade T3. Read-only."""
from __future__ import annotations

import json
import sys
from pathlib import Path

import numpy as np
import pandas as pd

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import risk as K  # noqa: E402
import signals as S  # noqa: E402

OUT = HERE.parents[1] / "output" / "research_tm1"


def monthly_returns() -> np.ndarray:
    eq = pd.read_csv(OUT / "equity_S7.csv", parse_dates=["date"]).set_index("date")["equity"]
    m = eq.groupby(eq.index.to_period("M")).last()
    r = m / m.shift(1).fillna(K.CAPITAL) - 1
    first = int(np.argmax(np.abs(r.to_numpy()) > 1e-12))  # buang pemanasan sebelum investasi pertama
    return r.to_numpy()[first:]


def chart(rows: list[dict]) -> None:
    import matplotlib

    matplotlib.use("Agg")
    import matplotlib.pyplot as plt

    rows = [r for r in rows if r["universe"] == "luas"]
    names = [f"{r['kode']} {r['nama']}" for r in rows]
    y = np.arange(len(rows))
    fig, (a, b) = plt.subplots(1, 2, figsize=(13, 5.5), sharey=True)
    a.barh(y, [r["B_akhir_median"] / 1e6 for r in rows], color="#4a7dbd")
    a.errorbar([r["B_akhir_median"] / 1e6 for r in rows], y,
               xerr=[[(r["B_akhir_median"] - r["B_akhir_p5"]) / 1e6 for r in rows],
                     [(r["B_akhir_p95"] - r["B_akhir_median"]) / 1e6 for r in rows]], fmt="none", ecolor="#222", capsize=3)
    a.axvline(18, color="#c0392b", ls="--", lw=1)
    a.set_title("Modal akhir setelah 100 trade (Rp juta, median, P5-P95)")
    a.set_yticks(y, names)
    a.invert_yaxis()
    b.barh(y - 0.2, [-r["B_dd_median"] * 100 for r in rows], 0.4, label="median", color="#8fa9c9")
    b.barh(y + 0.2, [-r["B_dd_p95"] * 100 for r in rows], 0.4, label="5% jalur terburuk", color="#c0392b")
    b.set_title("Turun terdalam dalam 100 trade (%)")
    b.legend()
    fig.tight_layout()
    fig.savefig(OUT / "t4_risk.png", dpi=130)
    plt.close(fig)


def main():
    result, rows = {}, []
    for key, cfg in S.STRATEGIES.items():
        for universe, suffix in [("luas", ""), ("asal", "_asal")]:
            path = OUT / f"trades_{key}{suffix}.csv"
            if universe == "asal" and "asal" not in cfg:
                continue
            tr = pd.read_csv(path)
            p = K.trade_profile(tr.net.to_numpy(float), tr.entry.to_numpy(float))
            result[f"{key}{suffix}"] = {"nama": cfg["name"], "universe": universe} | p
            rows.append({"kode": key, "nama": cfg["name"], "universe": universe, "n_trade": p["n_trade"],
                         **{f"{v[0]}_{k}": x for v in ["A_semua_trade", "B_100_trade"] for k, x in p[v].items()}})
            print(key, universe, flush=True)
    s7 = K.monthly_profile(monthly_returns())
    result["S7"] = {"nama": "KERANJANG_R6", "universe": "portofolio"} | s7
    rows.append({"kode": "S7", "nama": "KERANJANG_R6", "universe": "portofolio (B = 12 bulan)", "n_trade": s7["n_bulan"],
                 **{f"{v[0]}_{k}": x for v in ["A_semua_bulan", "B_12_bulan"] for k, x in s7[v].items()}})
    rows.sort(key=lambda r: (int(r["kode"][1:]), r["universe"] != "luas"))
    pd.DataFrame(rows).round(5).to_csv(OUT / "t4_risk.csv", index=False)
    (OUT / "t4_risk.json").write_text(json.dumps(result, indent=2))
    chart(rows)
    for r in rows:
        print(f"{r['kode']:4s}{r['universe'][:5]:6s}n={r['n_trade']:5d} | B akhir {r['B_akhir_median']/1e6:5.1f} "
              f"[{r['B_akhir_p5']/1e6:5.1f},{r['B_akhir_p95']/1e6:5.1f}] rugi {r['B_peluang_rugi']*100:3.0f}% DD {r['B_dd_median']*100:5.1f}/{r['B_dd_p95']*100:5.1f} "
              f"beruntun {r['B_beruntun_median']:.0f}/{r['B_beruntun_p95']:.0f} <50% {r['B_peluang_pernah_di_bawah_50']*100:4.1f}% || "
              f"A akhir {r['A_akhir_median']/1e6:6.2f} DD {r['A_dd_median']*100:5.1f}/{r['A_dd_p95']*100:5.1f} beruntun {r['A_beruntun_median']:.0f}/{r['A_beruntun_p95']:.0f} "
              f"<50% {r['A_peluang_pernah_di_bawah_50']*100:5.1f}%")
    r = monthly_returns()
    print("S7 bulan", len(r), "rata", round(r.mean() * 100, 2), "terburuk", round(r.min() * 100, 1), "bulan 0%:", int((np.abs(r) < 1e-12).sum()))


if __name__ == "__main__":
    main()
