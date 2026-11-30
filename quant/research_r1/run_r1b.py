#!/usr/bin/env python3
"""R1-B Main OOS Runner (2021-09-02..2025-11-28): U1, U2, U1+U2, Benchmarks, Sensitivity, H1-H6 Verdict & Charts.

Reads the locked selected `sl_rule` from `output/research_r1/calibration_r1b_summary.json` (must have passed!).
NEVER modifies live code, DB, or locked H1-H6 thresholds.
"""
from __future__ import annotations

import json
import sys
from pathlib import Path
from typing import Any

import matplotlib
matplotlib.use("Agg")
import matplotlib.dates as mdates
import matplotlib.pyplot as plt
import numpy as np
import pandas as pd

R1_DIR = Path(__file__).resolve().parent
sys.path.insert(0, str(R1_DIR))

from benchmarks import (  # noqa: E402
    compute_buy_and_hold_and_ihsg_windows,
    compute_ihsg_benchmark,
    compute_random_entry_benchmark,
)
from load_data import OUTPUT_DIR, load_ihsg, load_prices  # noqa: E402
from portfolio import PortfolioConfig, simulate_portfolio  # noqa: E402
from rules import (  # noqa: E402
    COMBINED_RULE_TICKERS,
    U1_TICKERS,
    RawSignal,
    detect_signals_for_ticker,
    group_episodes,
    simulate_exit,
)

OOS_START = "2021-09-02"
OOS_END = "2025-11-28"
OOS_MAX_EXIT = "2025-12-30"

LIQ_100B = 100_000_000_000.0
LIQ_20B = 20_000_000_000.0


def _collect_universe_signals(
    tickers: list[str],
    ticker_dfs: dict[str, pd.DataFrame],
    is_u1: bool,
    min_avg_val_20d: float = 0.0,
) -> list[RawSignal]:
    all_sigs: list[RawSignal] = []
    for tk in tickers:
        if tk not in ticker_dfs:
            continue
        use_dd = (tk in COMBINED_RULE_TICKERS) if is_u1 else True
        sigs = detect_signals_for_ticker(
            ticker=tk,
            ticker_df=ticker_dfs[tk],
            use_drawdown_leg=use_dd,
            trigger_start=OOS_START,
            trigger_end=OOS_END,
            min_avg_val_20d=min_avg_val_20d,
        )
        all_sigs.extend(sigs)
    all_sigs.sort(key=lambda s: (s.entry_date, 0 if s.signal_type == "ganda" else 1, s.ret_2d, s.ticker))
    return all_sigs


def _summarize_raw_signals(
    signals: list[RawSignal],
    ticker_dfs: dict[str, pd.DataFrame],
    sl_rule: str,
    round_trip_cost: float = 0.008,
) -> dict[str, Any]:
    if not signals:
        return {"n_raw_signals": 0}

    rows = []
    for s in signals:
        ex = simulate_exit(
            ticker_dfs[s.ticker],
            s.entry_idx,
            mode="E-main",
            sl_rule=sl_rule,
            target_hold_days=10,
            max_exit_date=OOS_MAX_EXIT,
        )
        net_ret = ex.gross_ret - round_trip_cost
        rows.append(
            {
                "ticker": s.ticker,
                "year": s.entry_date[:4],
                "entry_date": s.entry_date,
                "signal_type": s.signal_type,
                "result": ex.result,
                "holding_days": ex.holding_days,
                "gross_ret": ex.gross_ret,
                "net_ret": net_ret,
            }
        )
    df = pd.DataFrame(rows)
    wins = df[df["net_ret"] > 0]
    losses = df[df["net_ret"] <= 0]
    gp = float(wins["net_ret"].sum())
    gl = float(abs(losses["net_ret"].sum()))
    pf = gp / gl if gl > 0 else (99.99 if gp > 0 else 0.0)
    ep_df = group_episodes(df, gap_calendar_days=15)

    return {
        "n_raw_signals": len(df),
        "n_unique_tickers": int(df["ticker"].nunique()),
        "by_signal_type": df["signal_type"].value_counts().to_dict(),
        "by_year": df["year"].value_counts().sort_index().to_dict(),
        "top15_tickers": df["ticker"].value_counts().head(15).to_dict(),
        "win_rate_pct": round(float((df["net_ret"] > 0).mean() * 100.0), 1),
        "avg_net_ret_pct": round(float(df["net_ret"].mean() * 100.0), 3),
        "median_net_ret_pct": round(float(df["net_ret"].median() * 100.0), 3),
        "pf": round(pf, 2),
        "avg_hold_days": round(float(df["holding_days"].mean()), 2),
        "exit_dist": df["result"].value_counts().to_dict(),
        "episodes": {
            "n_episodes": len(ep_df),
            "episode_wr_pct": round(float((ep_df["avg_net_ret"] > 0).mean() * 100.0), 1) if len(ep_df) else 0.0,
            "episode_avg_net_pct": round(float(ep_df["avg_net_ret"].mean() * 100.0), 3) if len(ep_df) else 0.0,
        },
    }


def _evaluate_hypotheses(
    u1_main: dict[str, Any],
    u2_main: dict[str, Any],
    ihsg_bench: dict[str, Any],
    u1_bh: dict[str, Any],
    u1_rand: dict[str, Any],
) -> dict[str, Any]:
    """Evaluate locked H1-H6 thresholds (§2 / A4) and assign final Verdict."""
    h1_pass = bool(u1_main["profit_factor"] >= 1.5 and u1_main["total_return_pct"] > 0.0)

    ann = u1_main["annual_returns"]
    full_years = ["2022", "2023", "2024", "2025"]
    yr_rets = {y: float(ann[y]["return_pct"]) if y in ann else 0.0 for y in full_years}
    min_yr_ret = min(yr_rets.values())
    pos_yr_count = sum(1 for v in yr_rets.values() if v > 0.0)
    h2_pass = bool(min_yr_ret >= -10.0 and pos_yr_count >= 3)

    h3_pass = bool(u1_rand["diff_pp"] >= 0.50 and u1_rand["bootstrap_ci95_low_pp"] > 0.0)

    h4_beat_ihsg = bool(u1_main["total_return_pct"] > ihsg_bench["total_return_pct"])
    h4_beat_bh = bool(u1_main["avg_net_ret_pct"] > u1_bh["bh_same_window_avg_net_pct"])
    h4_pass = bool(h4_beat_ihsg and h4_beat_bh)

    h5_pass = bool(u2_main["profit_factor"] >= 1.3 and u2_main["total_return_pct"] > 0.0)
    h6_pass = bool(abs(u1_main["max_dd_pct"]) <= 25.0)

    low_sample = u1_main["n_trades"] < 40

    if not (h1_pass and h2_pass and h6_pass):
        verdict = "TIDAK LAYAK"
    elif h3_pass and h4_pass and h5_pass and not low_sample:
        verdict = "KUAT"
    else:
        verdict = "LAYAK DENGAN CATATAN"

    return {
        "verdict": verdict,
        "low_sample_warning": low_sample,
        "H1": {
            "pass": h1_pass,
            "pf": u1_main["profit_factor"],
            "total_return_pct": u1_main["total_return_pct"],
            "rule": "PF >= 1.5 AND total_return > 0%",
        },
        "H2": {
            "pass": h2_pass,
            "year_returns": yr_rets,
            "min_year_return_pct": round(min_yr_ret, 2),
            "positive_years_of_4": pos_yr_count,
            "rule": "No calendar year (2022-2025) < -10% AND >= 3/4 positive",
        },
        "H3": {
            "pass": h3_pass,
            "gabungan_avg_net_pct": u1_rand["gabungan_avg_net_pct"],
            "random_avg_net_pct": u1_rand["random_avg_net_pct"],
            "diff_pp": u1_rand["diff_pp"],
            "ci95_low_pp": u1_rand["bootstrap_ci95_low_pp"],
            "ci95_high_pp": u1_rand["bootstrap_ci95_high_pp"],
            "rule": "diff >= +0.50 pp AND bootstrap CI95 low > 0",
        },
        "H4": {
            "pass": h4_pass,
            "u1_return_pct": u1_main["total_return_pct"],
            "ihsg_return_pct": ihsg_bench["total_return_pct"],
            "beat_ihsg": h4_beat_ihsg,
            "u1_avg_net_pct": u1_main["avg_net_ret_pct"],
            "bh_same_window_avg_net_pct": u1_bh["bh_same_window_avg_net_pct"],
            "beat_bh": h4_beat_bh,
            "rule": "Return > IHSG AND avg/trade > Buy-and-Hold same window",
        },
        "H5": {
            "pass": h5_pass,
            "u2_pf": u2_main["profit_factor"],
            "u2_total_return_pct": u2_main["total_return_pct"],
            "u2_n_trades": u2_main["n_trades"],
            "rule": "U2 (Rp100B) PF >= 1.3 AND total_return > 0%",
        },
        "H6": {
            "pass": h6_pass,
            "max_dd_pct": u1_main["max_dd_pct"],
            "max_dd_rp": u1_main["max_dd_rp"],
            "max_losing_streak": u1_main["max_losing_streak"],
            "rule": "Max Drawdown <= 25%",
        },
    }


def _plot_equity_vs_ihsg(
    eq_df: pd.DataFrame,
    ihsg_series: pd.DataFrame,
    title: str,
    out_path: Path,
    initial_capital: float = 18_000_000.0,
) -> None:
    df = eq_df.copy()
    df["dt"] = pd.to_datetime(df["date"])
    ih = ihsg_series.copy()
    ih["dt"] = pd.to_datetime(ih["date"])
    merged = pd.merge_asof(df.sort_values("dt"), ih.sort_values("dt"), on="dt", direction="backward")
    first_ih = float(merged["close"].dropna().iloc[0])
    merged["ihsg_eq"] = (merged["close"] / first_ih) * initial_capital

    peak = np.maximum.accumulate(merged["equity"].to_numpy(dtype=float))
    dd_pct = (merged["equity"].to_numpy(dtype=float) / peak - 1.0) * 100.0

    fig, (ax1, ax2) = plt.subplots(2, 1, figsize=(11, 6.4), sharex=True, gridspec_kw={"height_ratios": [3, 1]})
    ax1.plot(merged["dt"], merged["equity"] / 1e6, label="GABUNGAN (Rp18 jt, net 0.8%)", color="#0f766e", linewidth=1.8)
    ax1.plot(merged["dt"], merged["ihsg_eq"] / 1e6, label="IHSG (skala Rp18 jt)", color="#64748b", linewidth=1.3, linestyle="--")
    ax1.axhline(initial_capital / 1e6, color="#cbd5e1", linewidth=0.9, linestyle=":")
    ax1.set_ylabel("Ekuitas (Rp Juta)")
    ax1.set_title(title, fontsize=11, fontweight="bold")
    ax1.grid(True, alpha=0.25)
    ax1.legend(loc="upper left", frameon=True)

    ax2.fill_between(merged["dt"], dd_pct, 0, color="#e11d48", alpha=0.30)
    ax2.plot(merged["dt"], dd_pct, color="#be123c", linewidth=1.0)
    ax2.axhline(-25.0, color="#991b1b", linestyle="--", linewidth=0.9, label="Batas H6 (-25%)")
    ax2.set_ylabel("Drawdown (%)")
    ax2.grid(True, alpha=0.25)
    ax2.legend(loc="lower left", fontsize=8)
    ax2.xaxis.set_major_formatter(mdates.DateFormatter("%Y-%m"))
    fig.autofmt_xdate()
    plt.tight_layout()
    fig.savefig(out_path, dpi=150)
    plt.close(fig)


def run_r1b() -> dict[str, Any]:
    cal_path = OUTPUT_DIR / "calibration_r1b_summary.json"
    if not cal_path.is_file():
        raise RuntimeError("Run quant/research_r1/calibrate.py first!")
    cal = json.loads(cal_path.read_text(encoding="utf-8"))
    if not cal.get("passed") or not cal.get("selected_sl_rule"):
        raise RuntimeError("R1-B Calibration did NOT pass — aborting 2021-2025 OOS per A2 hard stop!")

    sl_main = str(cal["selected_sl_rule"])
    print(f"=== RUNNING R1-B OOS (2021-09-02..2025-11-28) WITH LOCKED E-main SL RULE: {sl_main} ===")

    prices = load_prices(adjusted=True)
    ihsg_df = load_ihsg()

    ticker_dfs: dict[str, pd.DataFrame] = {
        str(tk): grp.sort_values("date").reset_index(drop=True)
        for tk, grp in prices.groupby("ticker")
    }
    all_tickers = sorted(ticker_dfs.keys())
    u2_tickers = [t for t in all_tickers if t not in set(U1_TICKERS)]

    # Build master trading calendar covering OOS_START..OOS_MAX_EXIT so positions entered late Nov 2025 close cleanly
    cal_dates = sorted(
        d for d in prices["date"].unique().tolist()
        if OOS_START <= d <= OOS_MAX_EXIT
    )

    ihsg_bench = compute_ihsg_benchmark(ihsg_df, OOS_START, OOS_END)

    # 1. Detect signals per universe
    sigs_u1 = _collect_universe_signals(U1_TICKERS, ticker_dfs, is_u1=True, min_avg_val_20d=0.0)
    sigs_u2_100b = _collect_universe_signals(u2_tickers, ticker_dfs, is_u1=False, min_avg_val_20d=LIQ_100B)
    sigs_u2_20b = _collect_universe_signals(u2_tickers, ticker_dfs, is_u1=False, min_avg_val_20d=LIQ_20B)
    sigs_u1_u2 = sorted(
        sigs_u1 + sigs_u2_100b,
        key=lambda s: (s.entry_date, 0 if s.signal_type == "ganda" else 1, s.ret_2d, s.ticker),
    )

    raw_u1 = _summarize_raw_signals(sigs_u1, ticker_dfs, sl_rule=sl_main)
    raw_u2_100b = _summarize_raw_signals(sigs_u2_100b, ticker_dfs, sl_rule=sl_main)
    raw_u2_20b = _summarize_raw_signals(sigs_u2_20b, ticker_dfs, sl_rule=sl_main)

    # 2. Portfolio simulations — Primary E-main + bounds & info variants
    def _run_port(sigs: list[RawSignal], **kwargs: Any) -> dict[str, Any]:
        cfg = PortfolioConfig(sl_rule=sl_main, **kwargs)
        return simulate_portfolio(sigs, ticker_dfs, cal_dates, cfg=cfg, max_exit_date=OOS_MAX_EXIT)

    u1_main_res = _run_port(sigs_u1)
    u1_dlow_res = simulate_portfolio(sigs_u1, ticker_dfs, cal_dates, PortfolioConfig(sl_rule="D-low"), max_exit_date=OOS_MAX_EXIT)
    u1_dmid_res = simulate_portfolio(sigs_u1, ticker_dfs, cal_dates, PortfolioConfig(sl_rule="D-mid"), max_exit_date=OOS_MAX_EXIT)
    u1_notime_res = _run_port(sigs_u1, exit_mode="E-notime")
    u1_opt_res = _run_port(sigs_u1, exit_mode="E-optimistic")
    u1_comp_res = _run_port(sigs_u1, compounding=True)
    u1_ccap_res = _run_port(sigs_u1, cluster_cap=1)

    u2_main_res = _run_port(sigs_u2_100b)
    u2_dlow_res = simulate_portfolio(sigs_u2_100b, ticker_dfs, cal_dates, PortfolioConfig(sl_rule="D-low"), max_exit_date=OOS_MAX_EXIT)
    u2_dmid_res = simulate_portfolio(sigs_u2_100b, ticker_dfs, cal_dates, PortfolioConfig(sl_rule="D-mid"), max_exit_date=OOS_MAX_EXIT)
    u2_20b_res = _run_port(sigs_u2_20b)
    u2_ccap_res = _run_port(sigs_u2_100b, cluster_cap=1)
    u1u2_main_res = _run_port(sigs_u1_u2)

    # 3. Benchmarks (§6.3)
    print("Running benchmarks (Buy-and-Hold, IHSG windows, 200x Random Entry + 10,000x Bootstrap)...")
    u1_bh = compute_buy_and_hold_and_ihsg_windows(u1_main_res["trades"], ticker_dfs, ihsg_df)
    u1_rand = compute_random_entry_benchmark(u1_main_res["trades"], ticker_dfs, sl_rule=sl_main)

    u2_bh = compute_buy_and_hold_and_ihsg_windows(u2_main_res["trades"], ticker_dfs, ihsg_df)
    u2_rand = compute_random_entry_benchmark(u2_main_res["trades"], ticker_dfs, sl_rule=sl_main)

    # 4. Sensitivity grid (§7 — U1, E-main, one dimension varied at a time)
    print("Running §7 sensitivity grid on U1 E-main...")
    sens_specs = [
        ("Biaya round-trip", "0.4%", dict(round_trip_cost=0.004)),
        ("Biaya round-trip", "0.8% (default)", dict(round_trip_cost=0.008)),
        ("Biaya round-trip", "1.2%", dict(round_trip_cost=0.012)),
        ("Stop loss", "-3.0%", dict(sl_pct=0.030)),
        ("Stop loss", "-3.5% (default)", dict(sl_pct=0.035)),
        ("Stop loss", "-4.0%", dict(sl_pct=0.040)),
        ("Pullback trailing", "1.5%", dict(ts_pullback_pct=0.015)),
        ("Pullback trailing", "2.0% (default)", dict(ts_pullback_pct=0.020)),
        ("Pullback trailing", "2.5%", dict(ts_pullback_pct=0.025)),
        ("Aktivasi trailing", "+1.0%", dict(ts_act_pct=0.010)),
        ("Aktivasi trailing", "+2.0% (default)", dict(ts_act_pct=0.020)),
        ("Aktivasi trailing", "+3.0%", dict(ts_act_pct=0.030)),
        ("Jumlah slot", "2 x Rp9 jt", dict(max_slots=2, slot_size=9_000_000.0)),
        ("Jumlah slot", "3 x Rp6 jt (default)", dict(max_slots=3, slot_size=6_000_000.0)),
        ("Jumlah slot", "4 x Rp4.5 jt", dict(max_slots=4, slot_size=4_500_000.0)),
        ("Cluster cap", "off (default)", dict(cluster_cap=None)),
        ("Cluster cap", "1", dict(cluster_cap=1)),
    ]
    sens_rows = []
    for dim, val_label, kw in sens_specs:
        r = _run_port(sigs_u1, **kw)["metrics"]
        sens_rows.append(
            {
                "dimension": dim,
                "value": val_label,
                "n_trades": r["n_trades"],
                "win_rate_pct": r["win_rate_pct"],
                "avg_net_ret_pct": r["avg_net_ret_pct"],
                "pf": r["profit_factor"],
                "total_return_pct": r["total_return_pct"],
                "final_equity": r["final_equity"],
                "max_dd_pct": r["max_dd_pct"],
                "pf_ge_1_2": bool(r["profit_factor"] >= 1.2),
            }
        )
    stability_label = "stabil" if all(row["pf_ge_1_2"] for row in sens_rows) else "rapuh"

    # 5. Evaluate locked H1-H6 & Verdict
    hypotheses = _evaluate_hypotheses(
        u1_main_res["metrics"],
        u2_main_res["metrics"],
        ihsg_bench,
        u1_bh,
        u1_rand,
    )

    # 6. Save charts & artifacts
    OUTPUT_DIR.mkdir(parents=True, exist_ok=True)
    _plot_equity_vs_ihsg(
        u1_main_res["equity_curve"],
        ihsg_bench["series"],
        f"R1-B U1 (11 Saham, {sl_main}, Net 0.8%) vs IHSG (2021-09-02 s/d 2025-11-28)",
        OUTPUT_DIR / "r1b_equity_u1.png",
    )
    _plot_equity_vs_ihsg(
        u2_main_res["equity_curve"],
        ihsg_bench["series"],
        f"R1-B U2 (119 Saham Liq>=100M, {sl_main}, Net 0.8%) vs IHSG (2021-09-02 s/d 2025-11-28)",
        OUTPUT_DIR / "r1b_equity_u2.png",
    )

    u1_main_res["trades"].to_csv(OUTPUT_DIR / "r1b_trades_u1.csv", index=False)
    u2_main_res["trades"].to_csv(OUTPUT_DIR / "r1b_trades_u2.csv", index=False)
    pd.DataFrame(sens_rows).to_csv(OUTPUT_DIR / "r1b_sensitivity_u1.csv", index=False)

    ihsg_clean = {k: v for k, v in ihsg_bench.items() if k != "series"}

    def _compact(m: dict[str, Any]) -> dict[str, Any]:
        return {
            k: m[k]
            for k in [
                "n_trades", "wins", "losses", "win_rate_pct", "avg_net_ret_pct",
                "median_net_ret_pct", "profit_factor", "expectancy_rp", "total_pnl_rp",
                "final_equity", "total_return_pct", "cagr_pct", "max_dd_pct", "max_dd_rp",
                "calmar", "sharpe_daily", "max_losing_streak", "max_underwater_days",
                "avg_hold_days", "exit_dist", "skip_counts",
            ]
        }

    summary = {
        "period": {"start": OOS_START, "end": OOS_END, "max_exit": OOS_MAX_EXIT},
        "locked_sl_rule": sl_main,
        "hypotheses": hypotheses,
        "ihsg": ihsg_clean,
        "raw_signals": {
            "U1": raw_u1,
            "U2_100B": raw_u2_100b,
            "U2_20B": raw_u2_20b,
        },
        "U1_main": u1_main_res["metrics"],
        "U1_variants": {
            "D-low": _compact(u1_dlow_res["metrics"]),
            "D-mid": _compact(u1_dmid_res["metrics"]),
            "E-notime": _compact(u1_notime_res["metrics"]),
            "E-optimistic": _compact(u1_opt_res["metrics"]),
            "compounding": _compact(u1_comp_res["metrics"]),
            "cluster_cap_1": _compact(u1_ccap_res["metrics"]),
        },
        "U2_main_100B": u2_main_res["metrics"],
        "U2_variants": {
            "D-low": _compact(u2_dlow_res["metrics"]),
            "D-mid": _compact(u2_dmid_res["metrics"]),
            "liq_20B": _compact(u2_20b_res["metrics"]),
            "cluster_cap_1": _compact(u2_ccap_res["metrics"]),
        },
        "U1_plus_U2_100B": _compact(u1u2_main_res["metrics"]),
        "benchmarks": {
            "U1_buy_hold_and_ihsg": u1_bh,
            "U1_random_entry": u1_rand,
            "U2_buy_hold_and_ihsg": u2_bh,
            "U2_random_entry": u2_rand,
        },
        "sensitivity_u1": {
            "stability": stability_label,
            "rows": sens_rows,
        },
    }

    (OUTPUT_DIR / "r1b_summary.json").write_text(json.dumps(summary, indent=2), encoding="utf-8")

    # Console summary
    print("\n================ R1-B OOS VERDICT ================")
    print(f"VONIS: {hypotheses['verdict']} (low_sample={hypotheses['low_sample_warning']})")
    for hid in ("H1", "H2", "H3", "H4", "H5", "H6"):
        h = hypotheses[hid]
        print(f"  {hid}: {'LULUS' if h['pass'] else 'GAGAL'} | {h}")
    m1 = u1_main_res["metrics"]
    m2 = u2_main_res["metrics"]
    print(
        f"\nU1 ({sl_main}): n={m1['n_trades']}, WR={m1['win_rate_pct']}%, PF={m1['profit_factor']}, "
        f"Final=Rp{m1['final_equity']:,.0f} ({m1['total_return_pct']:+.2f}%), MaxDD={m1['max_dd_pct']:.2f}% (Rp{m1['max_dd_rp']:,.0f})"
    )
    print(
        f"U2 100B ({sl_main}): n={m2['n_trades']}, WR={m2['win_rate_pct']}%, PF={m2['profit_factor']}, "
        f"Final=Rp{m2['final_equity']:,.0f} ({m2['total_return_pct']:+.2f}%), MaxDD={m2['max_dd_pct']:.2f}%"
    )
    print(f"IHSG ({OOS_START}..{OOS_END}): {ihsg_clean['total_return_pct']:+.2f}% (CAGR {ihsg_clean['cagr_pct']:+.2f}%, MaxDD {ihsg_clean['max_dd_pct']:.2f}%)")
    print(f"U1 Random Entry: GAB={u1_rand['gabungan_avg_net_pct']:+.3f}% vs RAND={u1_rand['random_avg_net_pct']:+.3f}% | diff={u1_rand['diff_pp']:+.3f}pp CI95=[{u1_rand['bootstrap_ci95_low_pp']:+.3f}, {u1_rand['bootstrap_ci95_high_pp']:+.3f}]")
    print(f"Sensitivity stability: {stability_label.upper()}")
    return summary


if __name__ == "__main__":
    run_r1b()
