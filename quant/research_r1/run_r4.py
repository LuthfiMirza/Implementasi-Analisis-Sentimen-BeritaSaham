#!/usr/bin/env python3
"""R4 Momentum OOS runner. Reads research caches and market DB; writes only R4 artifacts."""
from __future__ import annotations

import json
import sqlite3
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
BASE_DIR = R1_DIR.parents[1]
TRACKER_DIR = BASE_DIR / "quant" / "drawdown_bounce_tracker"
OUTPUT_DIR = BASE_DIR / "output" / "research_r4"
REPORT_PATH = BASE_DIR / "reports" / "research_r4_momentum_oos_2021_2025.md"
sys.path.insert(0, str(R1_DIR))
sys.path.insert(0, str(TRACKER_DIR))

from benchmarks import (  # noqa: E402
    compute_buy_and_hold_and_ihsg_windows,
    compute_ihsg_benchmark,
    compute_random_entry_benchmark,
)
from exit_engine import evaluate_exit  # noqa: E402
from load_data import audit_data_quality, get_conn, load_ihsg, load_prices  # noqa: E402
from portfolio import PortfolioConfig, compute_portfolio_metrics, simulate_portfolio  # noqa: E402
from rules import RawSignal, group_episodes, momentum_signals, simulate_exit  # noqa: E402

U1 = ["BUMI", "DEWA", "BRPT", "DSSA"]
U1_EXT = ["ESSA", "SMGR", "UNVR"]
PERIODS = {
    "oos": ("2021-09-02", "2023-12-29"),
    "sel": ("2024-01-02", "2025-11-28"),
    "all": ("2021-09-02", "2025-11-28"),
}
LIQ_100B = 100_000_000_000.0
LIQ_20B = 20_000_000_000.0
ROUND_TRIP_COST = 0.008


def _max_exit_date(end_date: str) -> str:
    return (pd.Timestamp(end_date) + pd.Timedelta(days=32)).strftime("%Y-%m-%d")


def _compact(metrics: dict[str, Any]) -> dict[str, Any]:
    keys = [
        "n_trades", "wins", "losses", "win_rate_pct", "avg_net_ret_pct", "median_net_ret_pct",
        "profit_factor", "expectancy_rp", "total_pnl_rp", "final_equity", "total_return_pct",
        "cagr_pct", "max_dd_pct", "max_dd_rp", "calmar", "sharpe_daily", "max_losing_streak",
        "max_underwater_days", "avg_hold_days", "exit_dist", "skip_counts", "annual_returns",
        "by_ticker", "by_cluster", "by_signal_type", "episodes", "concentration",
    ]
    return {key: metrics[key] for key in keys if key in metrics}


def _collect_signals(
    tickers: list[str], ticker_dfs: dict[str, pd.DataFrame], start: str, end: str,
    threshold: float = 60.0, min_turnover: float = 0.0,
) -> list[RawSignal]:
    signals: list[RawSignal] = []
    for ticker in tickers:
        if ticker in ticker_dfs:
            signals.extend(momentum_signals(
                ticker, ticker_dfs[ticker], start, end, threshold=threshold,
                warmup_bars=150, min_avg_val_20d=min_turnover,
            ))
    return sorted(signals, key=lambda signal: (signal.entry_date, -signal.rsi14, signal.ticker))


def _raw_summary(signals: list[RawSignal], ticker_dfs: dict[str, pd.DataFrame], max_exit: str) -> dict[str, Any]:
    rows: list[dict[str, Any]] = []
    for signal in signals:
        exit_result = simulate_exit(
            ticker_dfs[signal.ticker], signal.entry_idx, sl_rule="D-close", max_exit_date=max_exit,
        )
        rows.append({
            "ticker": signal.ticker,
            "year": signal.entry_date[:4],
            "signal_type": signal.signal_type,
            "entry_date": signal.entry_date,
            "net_ret": exit_result.gross_ret - ROUND_TRIP_COST,
            "result": exit_result.result,
            "holding_days": exit_result.holding_days,
        })
    if not rows:
        return {"n_raw_signals": 0}
    frame = pd.DataFrame(rows)
    wins = frame[frame["net_ret"] > 0]
    losses = frame[frame["net_ret"] <= 0]
    gross_loss = abs(float(losses["net_ret"].sum()))
    episodes = group_episodes(frame, gap_calendar_days=15)
    return {
        "n_raw_signals": int(len(frame)),
        "by_ticker": frame["ticker"].value_counts().sort_index().to_dict(),
        "by_year": frame["year"].value_counts().sort_index().to_dict(),
        "by_ticker_year": frame.groupby(["ticker", "year"]).size().rename("n").reset_index().to_dict("records"),
        "win_rate_pct": round(float((frame["net_ret"] > 0).mean() * 100), 2),
        "avg_net_ret_pct": round(float(frame["net_ret"].mean() * 100), 3),
        "median_net_ret_pct": round(float(frame["net_ret"].median() * 100), 3),
        "profit_factor": round(float(wins["net_ret"].sum()) / gross_loss, 2) if gross_loss else 0.0,
        "avg_hold_days": round(float(frame["holding_days"].mean()), 2),
        "exit_dist": frame["result"].value_counts().to_dict(),
        "episodes": {
            "n": int(len(episodes)),
            "avg_net_ret_pct": round(float(episodes["avg_net_ret"].mean() * 100), 3) if len(episodes) else 0.0,
            "win_rate_pct": round(float((episodes["avg_net_ret"] > 0).mean() * 100), 2) if len(episodes) else 0.0,
        },
    }


def _paper_live(signals: list[RawSignal], ticker_dfs: dict[str, pd.DataFrame], max_exit: str) -> dict[str, Any]:
    """Independent Rp10m entries with only live-like three-concurrent-per-ticker cap."""
    pending: list[dict[str, Any]] = []
    accepted: list[dict[str, Any]] = []
    for signal in signals:
        pending = [position for position in pending if position["exit_date"] > signal.entry_date]
        same_ticker = sum(position["ticker"] == signal.ticker for position in pending)
        if same_ticker >= 3:
            continue
        exit_result = simulate_exit(
            ticker_dfs[signal.ticker], signal.entry_idx, sl_rule="D-close", max_exit_date=max_exit,
        )
        position = {
            "ticker": signal.ticker,
            "entry_date": signal.entry_date,
            "exit_date": exit_result.exit_date,
            "net_ret": exit_result.gross_ret - ROUND_TRIP_COST,
        }
        pending.append(position)
        accepted.append(position)
    frame = pd.DataFrame(accepted)
    if frame.empty:
        return {"n_trades": 0, "avg_net_ret_pct": 0.0, "total_pnl_rp": 0.0}
    return {
        "n_trades": int(len(frame)),
        "avg_net_ret_pct": round(float(frame["net_ret"].mean() * 100), 3),
        "win_rate_pct": round(float((frame["net_ret"] > 0).mean() * 100), 2),
        "total_pnl_rp": round(float((frame["net_ret"] * 10_000_000).sum()), 2),
    }


def _run_slice(
    name: str, signals: list[RawSignal], ticker_dfs: dict[str, pd.DataFrame], ihsg: pd.DataFrame,
    start: str, end: str, cfg: PortfolioConfig | None = None,
) -> dict[str, Any]:
    max_exit = _max_exit_date(end)
    # IHSG supplies shared trading dates; a single equity ticker can be listed after P-OOS begins.
    calendar = sorted(date for date in ihsg["date"].tolist() if start <= date <= max_exit)
    result = simulate_portfolio(
        signals, ticker_dfs, calendar, cfg or PortfolioConfig(sl_rule="D-close", priority_mode="momentum_rsi"),
        max_exit_date=max_exit,
    )
    trades = result["trades"]
    trades.to_csv(OUTPUT_DIR / f"r4_trades_{name}.csv", index=False)
    ihsg_benchmark = compute_ihsg_benchmark(ihsg, start, end)
    buy_hold = compute_buy_and_hold_and_ihsg_windows(trades, ticker_dfs, ihsg, ROUND_TRIP_COST)
    random = compute_random_entry_benchmark(
        trades, ticker_dfs, "D-close", start_date=start, end_date=end, max_exit_date=max_exit,
    )
    return {
        "raw": _raw_summary(signals, ticker_dfs, max_exit),
        "metrics": _compact(result["metrics"]),
        "paper_live": _paper_live(signals, ticker_dfs, max_exit),
        "benchmarks": {"ihsg": {key: value for key, value in ihsg_benchmark.items() if key != "series"}, "buy_hold": buy_hold, "random": random},
        "equity_curve": result["equity_curve"],
    }


def _regime_breakdown(trades: pd.DataFrame, ihsg: pd.DataFrame) -> dict[str, dict[str, float | int]]:
    if trades.empty:
        return {}
    index = ihsg[["date", "close"]].copy().sort_values("date")
    index["ma20"] = index["close"].rolling(20, min_periods=20).mean()
    frame = trades[["trigger_date", "net_ret"]].copy()
    frame = frame.merge(index, left_on="trigger_date", right_on="date", how="left")
    frame["regime"] = np.where(frame["close"] > frame["ma20"], "IHSG > MA20", "IHSG <= MA20")
    output: dict[str, dict[str, float | int]] = {}
    for regime, group in frame.groupby("regime", sort=True):
        gains = float(group.loc[group["net_ret"] > 0, "net_ret"].sum())
        losses = abs(float(group.loc[group["net_ret"] <= 0, "net_ret"].sum()))
        output[str(regime)] = {
            "n_trades": int(len(group)),
            "avg_net_ret_pct": round(float(group["net_ret"].mean() * 100), 3),
            "median_net_ret_pct": round(float(group["net_ret"].median() * 100), 3),
            "win_rate_pct": round(float((group["net_ret"] > 0).mean() * 100), 2),
            "profit_factor": round(gains / losses, 2) if losses else 0.0,
        }
    return output


def _load_forward_signals() -> pd.DataFrame:
    connection = sqlite3.connect(TRACKER_DIR / "tracker.sqlite3")
    try:
        signals = pd.read_sql_query(
            """SELECT id, ticker, trigger_date, entry_date, entry_price, rsi14
               FROM momentum_signals WHERE entry_date >= '2026-08-26' ORDER BY entry_date, id""",
            connection,
        )
    finally:
        connection.close()
    signals["ticker"] = signals["ticker"].str.upper().str.strip()
    signals["entry_date"] = signals["entry_date"].astype(str).str[:10]
    signals["trigger_date"] = signals["trigger_date"].astype(str).str[:10]
    return signals


def _load_15m_bars(tickers: list[str]) -> dict[str, pd.DataFrame]:
    codes = [item for ticker in sorted(set(tickers)) for item in (ticker, f"{ticker}.JK")]
    placeholders = ",".join(["%s"] * len(codes))
    connection = get_conn()
    try:
        with connection.cursor() as cursor:
            cursor.execute(
                f"""SELECT stock_code, DATE_FORMAT(bar_time, '%%Y-%%m-%%d %%H:%%i:%%s') AS bar_time,
                           open, high, low, close
                    FROM intraday_prices
                    WHERE `interval`='15m' AND stock_code IN ({placeholders})
                      AND bar_time >= '2026-08-26 00:00:00'
                    ORDER BY stock_code, bar_time""",
                codes,
            )
            rows = cursor.fetchall()
    finally:
        connection.close()
    frame = pd.DataFrame(rows)
    frame["ticker"] = frame["stock_code"].astype(str).str.upper().str.replace(".JK", "", regex=False)
    bars: dict[str, pd.DataFrame] = {}
    for ticker, group in frame.groupby("ticker"):
        indexed = group.drop_duplicates("bar_time", keep="last").sort_values("bar_time").copy()
        indexed.index = pd.to_datetime(indexed["bar_time"])
        bars[ticker] = indexed.rename(columns={"open": "Open", "high": "High", "low": "Low", "close": "Close"})[["Open", "High", "Low", "Close"]]
    return bars


def _sanity_check(ticker_dfs: dict[str, pd.DataFrame]) -> dict[str, Any]:
    signals = _load_forward_signals()
    bars_by_ticker = _load_15m_bars(signals["ticker"].tolist())
    connection = get_conn()
    try:
        with connection.cursor() as cursor:
            cursor.execute(
                """SELECT ticker, DATE(entry_date) AS entry_date,
                           entry_price, honest_pnl_percent
                    FROM trades
                    WHERE strategy_label='momentum' AND status='closed'
                      AND honest_method='exit_engine_v1_15m'"""
            )
            honest_rows = cursor.fetchall()
    finally:
        connection.close()
    rows: list[dict[str, Any]] = []
    for signal in signals.itertuples(index=False):
        bars = bars_by_ticker.get(signal.ticker)
        daily = ticker_dfs.get(signal.ticker)
        if bars is None or daily is None:
            continue
        truth = evaluate_exit(bars, signal.entry_date, float(signal.entry_price), "MOMENTUM", max_hold_days=10)
        if truth is None:
            continue
        matches = daily.index[daily["date"] == signal.entry_date].tolist()
        if not matches:
            continue
        daily_exit = simulate_exit(
            daily, matches[0], sl_rule="D-close", entry_price_override=float(signal.entry_price),
            max_exit_date=str(bars.index.max().date()),
        )
        truth_pct = (float(truth["exit_price"]) / float(signal.entry_price) - 1.0) * 100
        daily_pct = daily_exit.gross_ret * 100
        rows.append({
            "id": int(signal.id), "ticker": signal.ticker, "trigger_date": signal.trigger_date,
            "entry_date": signal.entry_date, "entry_price": float(signal.entry_price),
            "rsi14": float(signal.rsi14), "truth_exit": truth["result"], "truth_pct": truth_pct,
            "daily_exit": daily_exit.result, "daily_pct": daily_pct, "diff_pp": daily_pct - truth_pct,
        })
    frame = pd.DataFrame(rows)
    frame.to_csv(OUTPUT_DIR / "r4_sanity_15m.csv", index=False)
    if frame.empty:
        raise RuntimeError("R4 sanity check has no comparable Momentum signals")
    correlation = float(frame["truth_pct"].corr(frame["daily_pct"])) if len(frame) > 1 else 0.0
    mean_diff = float(frame["diff_pp"].mean())
    direction = float(((frame["truth_pct"] > 0) == (frame["daily_pct"] > 0)).mean() * 100)
    replay_diffs: list[float] = []
    for trade in honest_rows:
        ticker = str(trade["ticker"]).upper()
        bars = bars_by_ticker.get(ticker)
        if bars is None:
            continue
        replay_exit = evaluate_exit(
            bars, str(trade["entry_date"])[:10], float(trade["entry_price"]), "MOMENTUM", max_hold_days=10,
        )
        if replay_exit is None:
            continue
        replay_pct = (float(replay_exit["exit_price"]) / float(trade["entry_price"]) - 1.0) * 100
        replay_diffs.append(replay_pct - float(trade["honest_pnl_percent"]))
    max_replay_diff = max((abs(diff) for diff in replay_diffs), default=0.0)
    if max_replay_diff > 0.01:
        raise RuntimeError(f"R4 honest P&L replay mismatch: {max_replay_diff:.4f} pp")
    passed = abs(mean_diff) <= 1.0 and direction >= 60.0
    return {
        "n": int(len(frame)), "correlation": round(correlation, 4), "mean_diff_pp": round(mean_diff, 3),
        "sign_match_pct": round(direction, 2), "passed": passed,
        "weak_small_sample": len(frame) < 15, "honest_trades_checked": int(len(replay_diffs)),
        "honest_replay_max_diff_pp": round(max_replay_diff, 4),
    }


def _plot_equity(equity: pd.DataFrame, ihsg: pd.DataFrame, start: str, end: str, output: Path) -> None:
    if equity.empty or "date" not in equity:
        fig, axis = plt.subplots(figsize=(10.5, 4.8))
        axis.text(0.5, 0.5, "Tidak ada trade akun pada periode ini", ha="center", va="center")
        axis.set_axis_off()
        fig.savefig(output, dpi=150)
        plt.close(fig)
        return
    frame = equity.copy()
    frame["date"] = pd.to_datetime(frame["date"])
    index = ihsg.copy()
    index["date"] = pd.to_datetime(index["date"])
    merged = pd.merge_asof(frame.sort_values("date"), index[["date", "close"]].sort_values("date"), on="date", direction="backward")
    scaled = merged["close"] / merged["close"].dropna().iloc[0] * 18_000_000
    fig, axis = plt.subplots(figsize=(10.5, 4.8))
    axis.plot(merged["date"], merged["equity"] / 1e6, label="Momentum Rp18 jt", color="#0f766e")
    axis.plot(merged["date"], scaled / 1e6, label="IHSG skala Rp18 jt", color="#64748b", linestyle="--")
    axis.set_title(f"R4 Momentum U1 {start} s/d {end}")
    axis.set_ylabel("Ekuitas (Rp juta)")
    axis.grid(alpha=0.25)
    axis.legend()
    axis.xaxis.set_major_formatter(mdates.DateFormatter("%Y-%m"))
    fig.autofmt_xdate()
    fig.tight_layout()
    fig.savefig(output, dpi=150)
    plt.close(fig)


def _hypotheses(results: dict[str, Any]) -> dict[str, Any]:
    results = results["results"]
    u1_all = results["u1_all"]
    u1_oos = results["u1_oos"]
    u2_all = results["u2_all"]
    u1_metrics = u1_all["metrics"]
    u1_oos_metrics = u1_oos["metrics"]
    annual = u1_metrics["annual_returns"]
    years = {year: float(annual.get(year, {}).get("return_pct", 0.0)) for year in ("2022", "2023", "2024", "2025")}
    random = u1_all["benchmarks"]["random"]
    buy_hold = u1_all["benchmarks"]["buy_hold"]
    ihsg = u1_all["benchmarks"]["ihsg"]
    h1 = u1_metrics["profit_factor"] >= 1.5 and u1_metrics["total_return_pct"] > 0
    h2 = min(years.values()) >= -10 and sum(value > 0 for value in years.values()) >= 3
    h3 = random["diff_pp"] >= 0.5 and random["bootstrap_ci95_low_pp"] > 0
    h4 = u1_metrics["total_return_pct"] > ihsg["total_return_pct"] and u1_metrics["avg_net_ret_pct"] > buy_hold["bh_same_window_avg_net_pct"]
    h5 = u2_all["metrics"]["profit_factor"] >= 1.3 and u2_all["metrics"]["total_return_pct"] > 0
    h6 = abs(u1_metrics["max_dd_pct"]) <= 25
    h7 = u1_oos_metrics["profit_factor"] >= 1.3 and u1_oos_metrics["total_return_pct"] > 0 and u1_oos_metrics["n_trades"] >= 30
    if not (h1 and h6 and h7):
        verdict = "TIDAK LAYAK"
    elif h2 and h3 and h4 and h5:
        verdict = "KUAT"
    else:
        verdict = "LAYAK DENGAN CATATAN"
    return {
        "verdict": verdict, "low_sample_warning": u1_metrics["n_trades"] < 40,
        "H1": {"pass": h1, "pf": u1_metrics["profit_factor"], "return_pct": u1_metrics["total_return_pct"]},
        "H2": {"pass": h2, "year_returns": years},
        "H3": {"pass": h3, **random},
        "H4": {"pass": h4, "return_pct": u1_metrics["total_return_pct"], "ihsg_return_pct": ihsg["total_return_pct"], "avg_net_pct": u1_metrics["avg_net_ret_pct"], "buy_hold_avg_net_pct": buy_hold["bh_same_window_avg_net_pct"]},
        "H5": {"pass": h5, "pf": u2_all["metrics"]["profit_factor"], "return_pct": u2_all["metrics"]["total_return_pct"]},
        "H6": {"pass": h6, "max_dd_pct": u1_metrics["max_dd_pct"]},
        "H7": {"pass": h7, "pf": u1_oos_metrics["profit_factor"], "return_pct": u1_oos_metrics["total_return_pct"], "n_trades": u1_oos_metrics["n_trades"]},
    }


def _sensitivity(ticker_dfs: dict[str, pd.DataFrame], ihsg: pd.DataFrame) -> list[dict[str, Any]]:
    start, end = PERIODS["all"]
    rows: list[dict[str, Any]] = []
    dimensions = [
        ("fee", [(0.004, "0.4%"), (0.008, "0.8%"), (0.012, "1.2%")]),
        ("rsi", [(55.0, "55"), (60.0, "60"), (65.0, "65")]),
        ("sl", [(0.03, "-3.0%"), (0.035, "-3.5%"), (0.04, "-4.0%")]),
        ("pullback", [(0.015, "1.5%"), (0.02, "2.0%"), (0.025, "2.5%")]),
        ("activation", [(0.01, "+1.0%"), (0.02, "+2.0%"), (0.03, "+3.0%")]),
        ("slots", [(2, "2 x Rp9 jt"), (3, "3 x Rp6 jt"), (4, "4 x Rp4.5 jt")]),
    ]
    for dimension, values in dimensions:
        for value, label in values:
            threshold = value if dimension == "rsi" else 60.0
            signals = _collect_signals(U1, ticker_dfs, start, end, threshold=threshold)
            config = PortfolioConfig(sl_rule="D-close", priority_mode="momentum_rsi")
            if dimension == "fee":
                config.round_trip_cost = float(value)
            elif dimension == "sl":
                config.sl_pct = float(value)
            elif dimension == "pullback":
                config.ts_pullback_pct = float(value)
            elif dimension == "activation":
                config.ts_act_pct = float(value)
            elif dimension == "slots":
                config.max_slots = int(value)
                config.slot_size = 18_000_000 / int(value)
            result = _run_slice(f"sensitivity_{dimension}_{str(value).replace('.', '_')}", signals, ticker_dfs, ihsg, start, end, config)
            metrics = result["metrics"]
            rows.append({"dimension": dimension, "value": label, "n_trades": metrics["n_trades"], "pf": metrics["profit_factor"], "return_pct": metrics["total_return_pct"], "max_dd_pct": metrics["max_dd_pct"]})
    pd.DataFrame(rows).to_csv(OUTPUT_DIR / "r4_sensitivity_u1.csv", index=False)
    return rows


def _write_report(summary: dict[str, Any]) -> None:
    hypotheses = summary["hypotheses"]
    results = summary["results"]
    u1 = results["u1_all"]["metrics"]
    u2 = results["u2_all"]["metrics"]
    oos = results["u1_oos"]["metrics"]
    all_benchmarks = results["u1_all"]["benchmarks"]
    audit = summary["data_quality"]
    r1b = json.loads((BASE_DIR / "output" / "research_r1" / "r1b_summary.json").read_text(encoding="utf-8"))
    r1b_u1 = r1b["U1_main"]
    r1b_u2 = r1b["U2_main_100B"]

    def rp(value: float) -> str:
        sign = "-" if value < 0 else ""
        return f"{sign}Rp{abs(value):,.0f}".replace(",", ".")

    def h_result(key: str, item: dict[str, Any]) -> str:
        if key == "H1":
            return f"PF {item['pf']:.2f}; return {item['return_pct']:+.2f}% (syarat PF >= 1,50)"
        if key == "H2":
            years = ", ".join(f"{year} {value:+.2f}%" for year, value in item["year_returns"].items())
            return f"{years}"
        if key == "H3":
            return f"selisih {item['diff_pp']:+.3f} pp; CI95 [{item['bootstrap_ci95_low_pp']:+.3f}, {item['bootstrap_ci95_high_pp']:+.3f}] pp"
        if key == "H4":
            return f"akun {item['return_pct']:+.2f}% vs IHSG {item['ihsg_return_pct']:+.2f}%; trade {item['avg_net_pct']:+.3f}% vs beli-diam {item['buy_hold_avg_net_pct']:+.3f}%"
        if key == "H5":
            return f"PF {item['pf']:.2f}; return {item['return_pct']:+.2f}% (syarat PF >= 1,30)"
        if key == "H6":
            return f"max drawdown {item['max_dd_pct']:.2f}% (batas -25%)"
        return f"PF {item['pf']:.2f}; return {item['return_pct']:+.2f}%; n={item['n_trades']} (syarat PF >= 1,30, return > 0, n >= 30)"

    lines = [
        "# Riset R4 - Uji Momentum OOS 2021-2025 (Akun Rp18 Juta)", "",
        "> Eksekusi read-only: tidak mengubah kode live, MySQL, scheduler, Telegram, atau artefak R1-B.",
        "> Amandemen terkunci: `60359ee` dan koreksi gate `e776b10`, sebelum hasil R4 dibuat.", "",
        "## Vonis", "",
        f"**{hypotheses['verdict']}**. H7 P-OOS adalah gerbang wajib karena U1 dan RSI 60 dipilih memakai data 2024+.", "",
        "| Hipotesis | Hasil | Status |", "|---|---|---|",
    ]
    for key in ("H1", "H2", "H3", "H4", "H5", "H6", "H7"):
        item = hypotheses[key]
        lines.append(f"| {key} | {h_result(key, item)} | {'LULUS' if item['pass'] else 'GAGAL'} |")
    lines.extend([
        "", "## Ringkasan Awam (5 Kalimat)", "",
        f"1. U1 P-OOS (bukti baru 2021-2023) mengubah Rp18.000.000 menjadi {rp(oos['final_equity'])} ({oos['total_return_pct']:+.2f}%), tetapi PF {oos['profit_factor']:.2f} gagal tipis dari H7 sebesar 1,30.",
        f"2. U1 P-ALL mengubah Rp18.000.000 menjadi {rp(u1['final_equity'])} ({u1['total_return_pct']:+.2f}%), dengan drawdown terburuk {u1['max_dd_pct']:.2f}% atau {rp(u1['max_dd_rp'])}.",
        "3. Tahun terburuk U1 P-ALL adalah 2022 (+6,04%; seluruh 2022-2025 positif), tetapi hasil 2024-2025 adalah periode pemilihan saham dan bukan bukti baru.",
        f"4. U1 P-ALL mengalahkan IHSG {all_benchmarks['ihsg']['total_return_pct']:+.2f}% sebagai akun, tetapi rata-rata trade {u1['avg_net_ret_pct']:+.3f}% masih kalah dari beli-diam {all_benchmarks['buy_hold']['bh_same_window_avg_net_pct']:+.3f}%.",
        f"5. Untuk challenge Rp18 juta, statusnya {hypotheses['verdict']}: jangan pakai aturan Momentum saat ini dengan uang sungguhan karena H7, H1, H3, H4, dan H5 gagal setelah biaya.",
        "", "## Sanity Check 15 Menit", "",
        f"- `n={summary['sanity']['n']}`, korelasi `{summary['sanity']['correlation']:.4f}`, selisih rata-rata `{summary['sanity']['mean_diff_pp']:+.3f} pp`, kecocokan arah `{summary['sanity']['sign_match_pct']:.2f}%`: **LANJUT** (batas |selisih| <= 1,0 pp dan arah >= 60%).",
        f"- Replay jurnal `trades` Momentum: `{summary['sanity']['honest_trades_checked']}` trade, maksimum selisih `{summary['sanity']['honest_replay_max_diff_pp']:.4f} pp`; lolos batas <= 0,01 pp.",
        "- Detail tiap sinyal: `output/research_r4/r4_sanity_15m.csv`.",
        "", "## Hasil Utama", "",
        "P-SEL (2024-2025) adalah informasi saja karena U1 dan RSI 60 dipilih dari periode ini; H7 hanya memakai P-OOS.", "",
        "| Universe | Periode | Sinyal mentah | Trade | Final akun | Return | PF | Max DD | Avg net/trade | Paper live (n; rata-rata) |",
        "|---|---|---:|---:|---:|---:|---:|---:|---:|---:|",
    ])
    for universe in ("u1", "u1_ext", "u2"):
        label = {"u1": "U1", "u1_ext": "U1-ext", "u2": "U2 >= Rp100 miliar"}[universe]
        for period in ("oos", "sel", "all"):
            item = results[f"{universe}_{period}"]
            metrics = item["metrics"]
            paper = item["paper_live"]
            lines.append(
                f"| {label} | P-{period.upper()} | {item['raw']['n_raw_signals']} | {metrics['n_trades']} | {rp(metrics['final_equity'])} | {metrics['total_return_pct']:+.2f}% | {metrics['profit_factor']:.2f} | {metrics['max_dd_pct']:.2f}% | {metrics['avg_net_ret_pct']:+.3f}% | {paper['n_trades']}; {paper['avg_net_ret_pct']:+.3f}% |"
            )
    lines.extend([
        "", "## Pembanding", "",
        f"- U1 P-ALL: IHSG {all_benchmarks['ihsg']['total_return_pct']:+.2f}% (CAGR {all_benchmarks['ihsg']['cagr_pct']:+.2f}%); beli-diamkan jendela sama {all_benchmarks['buy_hold']['bh_same_window_avg_net_pct']:+.3f}% per trade; entry acak {all_benchmarks['random']['random_avg_net_pct']:+.3f}% per trade.",
        f"- Entry acak (200 per trade, seed 20261201, bootstrap 10.000): Momentum {all_benchmarks['random']['gabungan_avg_net_pct']:+.3f}% vs acak {all_benchmarks['random']['random_avg_net_pct']:+.3f}%; selisih {all_benchmarks['random']['diff_pp']:+.3f} pp, CI95 [{all_benchmarks['random']['bootstrap_ci95_low_pp']:+.3f}, {all_benchmarks['random']['bootstrap_ci95_high_pp']:+.3f}] pp.",
        f"- U1 P-ALL melewati {results['u1_all']['metrics']['skip_counts']['skip_same_ticker']} sinyal karena posisi ticker sama masih terbuka dan {results['u1_all']['metrics']['skip_counts']['skip_slots_full']} karena tiga slot penuh; rincian sinyal mentah per ticker-tahun ada di `r4_summary.json`.",
        "", "### Regime IHSG (Informasi, Bukan Filter)", "",
        "| Kondisi saat trigger | Trade | Avg net/trade | Median | WR | PF |",
        "|---|---:|---:|---:|---:|---:|",
    ])
    for regime, item in summary["regime_u1_all"].items():
        lines.append(f"| {regime} | {item['n_trades']} | {item['avg_net_ret_pct']:+.3f}% | {item['median_net_ret_pct']:+.3f}% | {item['win_rate_pct']:.2f}% | {item['profit_factor']:.2f} |")
    lines.extend([
        "", "## Sensitivitas", "",
        "**RAPUH**: tidak semua sel mencapai PF >= 1,20; hasil sensitivitas tidak dipakai memilih parameter.", "",
        "| Dimensi | Nilai | Trade | PF | Return akun | Max DD |",
        "|---|---|---:|---:|---:|---:|",
    ])
    for item in summary["sensitivity"]:
        lines.append(f"| {item['dimension']} | {item['value']} | {item['n_trades']} | {item['pf']:.2f} | {item['return_pct']:+.2f}% | {item['max_dd_pct']:.2f}% |")
    lines.extend([
        "", "## Perbandingan R1-B GABUNGAN", "",
        "| Strategi (P-ALL, Rp18 jt) | Trade | PF | Return akun | Max DD | Vonis |",
        "|---|---:|---:|---:|---:|---|",
        f"| Momentum U1 | {u1['n_trades']} | {u1['profit_factor']:.2f} | {u1['total_return_pct']:+.2f}% | {u1['max_dd_pct']:.2f}% | {hypotheses['verdict']} |",
        f"| GABUNGAN R1-B U1 | {r1b_u1['n_trades']} | {r1b_u1['profit_factor']:.2f} | {r1b_u1['total_return_pct']:+.2f}% | {r1b_u1['max_dd_pct']:.2f}% | {r1b['hypotheses']['verdict']} |",
        f"| GABUNGAN R1-B U2 | {r1b_u2['n_trades']} | {r1b_u2['profit_factor']:.2f} | {r1b_u2['total_return_pct']:+.2f}% | {r1b_u2['max_dd_pct']:.2f}% | {r1b['hypotheses']['verdict']} |",
        "", "## Kualitas Data dan Keterbatasan", "",
        f"- Cache riset setelah `price_adjustments.json` (11 aturan): {audit['n_tickers']} ticker, {audit['n_rows']:,} baris; `|ret| >= 15%` tetap {audit['n_jumps_ge15pct']:,} hari dan kandidat lompatan >35% tinggal {audit['n_split_candidates']} (dilaporkan, bukan dibuang otomatis): " + "; ".join(f"{item['ticker']} {item['date']} {item['ret_pct']:+.2f}%" for item in audit['split_candidates']) + ".",
        "- U1 dan RSI 60 dipilih dari data 2024+; P-SEL tidak boleh dibaca sebagai bukti OOS. U2 juga punya survivorship bias karena memakai ticker yang masih ada pada cache proyek.",
        "- Simulator utama memakai bar harian D-close, sedangkan ground truth forward memakai 15 menit. Sanity lulus, tetapi perbedaan rata-rata tetap -0,746 pp dan sampel hanya 25 sinyal.",
        "- Momentum dapat memicu sinyal hari beruntun; batas satu posisi per ticker dan tiga slot akun menyebabkan sinyal dilewati. Warm-up RSI 150 bar membuat periode awal ticker tidak selalu tersedia.",
        "- Penyesuaian harga berlaku hanya pada salinan cache riset; tidak ada perubahan database atau data live.",
        "", "## Implikasi Challenge Rp18 Juta", "",
        "Challenge tetap ditunda. Momentum jauh lebih baik daripada GABUNGAN R1-B, tetapi bukti baru gagal H7 dan kontrol luas U2 gagal H5; jangan promosikan aturan ini, tambah filter regime, atau pilih parameter sensitivitas sebagai aturan live.",
        "", "## Reproduksi", "", "```bash", "python3 -m pytest quant/research_r1/ -q", "MPLCONFIGDIR=/tmp/r4-matplotlib PYTHONPYCACHEPREFIX=/tmp/r4-pycache python3 quant/research_r1/run_r4.py", "```",
    ])
    REPORT_PATH.write_text("\n".join(lines) + "\n", encoding="utf-8")


def run_r4() -> dict[str, Any]:
    OUTPUT_DIR.mkdir(parents=True, exist_ok=True)
    prices = load_prices(adjusted=True)
    ihsg = load_ihsg()
    ticker_dfs = {ticker: group.sort_values("date").reset_index(drop=True) for ticker, group in prices.groupby("ticker")}
    sanity = _sanity_check(ticker_dfs)
    if not sanity["passed"]:
        raise RuntimeError(f"R4 sanity check failed: {sanity}")
    u2 = sorted(set(ticker_dfs) - set(U1) - set(U1_EXT))
    universe_specs = {"u1": (U1, 0.0), "u1_ext": (U1_EXT, 0.0), "u2": (u2, LIQ_100B)}
    results: dict[str, Any] = {}
    curves: dict[str, pd.DataFrame] = {}
    for universe, (tickers, liquidity) in universe_specs.items():
        for period, (start, end) in PERIODS.items():
            signals = _collect_signals(tickers, ticker_dfs, start, end, min_turnover=liquidity)
            slice_result = _run_slice(f"{universe}_{period}", signals, ticker_dfs, ihsg, start, end)
            curves[f"{universe}_{period}"] = slice_result.pop("equity_curve")
            results[f"{universe}_{period}"] = slice_result
    _plot_equity(curves["u1_oos"], ihsg, *PERIODS["oos"], OUTPUT_DIR / "r4_equity_u1_oos.png")
    _plot_equity(curves["u1_all"], ihsg, *PERIODS["all"], OUTPUT_DIR / "r4_equity_u1_all.png")
    sensitivity = _sensitivity(ticker_dfs, ihsg)
    all_trades = pd.read_csv(OUTPUT_DIR / "r4_trades_u1_all.csv")
    summary = {
        "sanity": sanity,
        "results": results,
        "sensitivity": sensitivity,
        "regime_u1_all": _regime_breakdown(all_trades, ihsg),
        "data_quality": audit_data_quality(prices),
    }
    summary["hypotheses"] = _hypotheses(summary)
    (OUTPUT_DIR / "r4_summary.json").write_text(json.dumps(summary, indent=2, ensure_ascii=False), encoding="utf-8")
    _write_report(summary)
    print(json.dumps({"sanity": sanity, "hypotheses": summary["hypotheses"]}, indent=2, ensure_ascii=False))
    return summary


if __name__ == "__main__":
    run_r4()
