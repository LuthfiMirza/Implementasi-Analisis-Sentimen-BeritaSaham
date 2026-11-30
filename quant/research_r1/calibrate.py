#!/usr/bin/env python3
"""R1-B Calibration against honest 15-minute `exit_engine.evaluate_exit` ground truth (Amandemen A1-A2).

Strictly follows docs/research/R1_PLAN_gabungan_oos_2021_2025.md (Amandemen R1-B) &
docs/research/R3_PLAN_ui_enrg_r1b.md §3.1-§3.2:
- Ground truth (A1): ALL detector signals in `tracker.sqlite3` (`entry_date` 2026-08-26..2026-11-27),
  excluding the 8 ENRG HMETD price-scale artifact signals from Tahap 2 (`trigger_date` 2026-09-28..2026-10-07).
- Exit engine: calls `quant/drawdown_bounce_tracker/exit_engine.py::evaluate_exit` directly (no duplication).
- Mandatory sanity check (A1): cross-checks ground truth against `trades.honest_pnl_percent`
  (`honest_method='exit_engine_v1_15m'`); aborts if any identical-entry trade differs > 0.01 pp.
- Primary set: max 3 concurrent open positions per ticker (live paper rule); also reports all signals.
- Daily SL selection (A2): evaluates `D-low`, `D-close`, `D-mid` against A1 ground truth.
  Locked pass gate: corr >= 0.60 AND |mean_sim - mean_gt| <= 0.50 pp AND sign_match >= 70.0%.
  Highest correlation among passing rules becomes E-main. If NONE passes -> STOP (exit 2).
"""
from __future__ import annotations

import json
import sqlite3
import sys
from pathlib import Path
from typing import Any

import numpy as np
import pandas as pd

R1_DIR = Path(__file__).resolve().parent
BASE_DIR = R1_DIR.parents[1]
TRACKER_DIR = BASE_DIR / "quant" / "drawdown_bounce_tracker"
sys.path.insert(0, str(R1_DIR))
sys.path.insert(0, str(TRACKER_DIR))

from exit_engine import evaluate_exit  # noqa: E402
from load_data import OUTPUT_DIR, get_conn, load_price_adjustments, load_prices  # noqa: E402
from rules import apply_max_concurrent_cap, simulate_exit  # noqa: E402

CAL_ENTRY_START = "2026-08-26"
CAL_ENTRY_END = "2026-11-27"

# Tahap 2 confirmed ENRG HMETD scale-artifact trigger range (8 signals in tracker.sqlite3)
ENRG_ARTIFACT_TRIGGER_START = "2026-09-28"
ENRG_ARTIFACT_TRIGGER_END = "2026-10-07"

SL_RULES = ("D-low", "D-close", "D-mid")
MIN_CORR = 0.60
MAX_ABS_MEAN_DIFF_PP = 0.50
MIN_SIGN_MATCH_PCT = 70.0


def load_sqlite_signals() -> tuple[pd.DataFrame, pd.DataFrame]:
    """Load detector signals from tracker.sqlite3 and split out Tahap-2 ENRG scale artifacts."""
    sqlite_path = TRACKER_DIR / "tracker.sqlite3"
    if not sqlite_path.is_file():
        raise FileNotFoundError(f"tracker.sqlite3 not found at {sqlite_path}")
    conn = sqlite3.connect(sqlite_path)
    try:
        df = pd.read_sql_query(
            """
            SELECT id, ticker, trigger_date, entry_date, entry_price, signal_type
            FROM signals
            WHERE entry_date >= ? AND entry_date <= ?
            ORDER BY entry_date ASC, ticker ASC, id ASC
            """,
            conn,
            params=(CAL_ENTRY_START, CAL_ENTRY_END),
        )
    finally:
        conn.close()

    df["ticker"] = df["ticker"].astype(str).str.upper().str.strip()
    df["trigger_date"] = df["trigger_date"].astype(str).str.slice(0, 10)
    df["entry_date"] = df["entry_date"].astype(str).str.slice(0, 10)
    df["entry_price"] = df["entry_price"].astype(float)

    artifact_mask = (
        (df["ticker"] == "ENRG")
        & (df["trigger_date"] >= ENRG_ARTIFACT_TRIGGER_START)
        & (df["trigger_date"] <= ENRG_ARTIFACT_TRIGGER_END)
    )
    excluded = df[artifact_mask].copy().reset_index(drop=True)
    clean = df[~artifact_mask].copy().reset_index(drop=True)
    return clean, excluded


def load_15m_bars(tickers: list[str]) -> tuple[dict[str, pd.DataFrame], str]:
    """Fetch 15m OHLC bars from MySQL `intraday_prices` in a single indexed query."""
    codes = sorted({t.upper().strip() for t in tickers})
    variants = []
    for c in codes:
        variants.append(c)
        variants.append(f"{c}.JK")

    placeholders = ",".join(["%s"] * len(variants))
    conn = get_conn()
    try:
        with conn.cursor() as cur:
            cur.execute(
                f"""
                SELECT stock_code,
                       DATE_FORMAT(bar_time, '%%Y-%%m-%%d %%H:%%i:%%s') AS bar_time,
                       open, high, low, close
                FROM intraday_prices
                WHERE `interval` = '15m'
                  AND stock_code IN ({placeholders})
                  AND bar_time >= '2026-08-26 00:00:00'
                ORDER BY stock_code ASC, bar_time ASC
                """,
                variants,
            )
            rows = cur.fetchall()
    finally:
        conn.close()

    if not rows:
        raise RuntimeError("No 15m bars found in intraday_prices")

    raw_df = pd.DataFrame(rows)
    raw_df["ticker"] = raw_df["stock_code"].astype(str).str.upper().str.replace(".JK", "", regex=False).str.strip()
    raw_df = raw_df.drop_duplicates(subset=["ticker", "bar_time"], keep="last").sort_values(["ticker", "bar_time"])
    max_date = str(raw_df["bar_time"].max())[:10]

    bars_by_ticker: dict[str, pd.DataFrame] = {}
    for tk, grp in raw_df.groupby("ticker"):
        idx = pd.DatetimeIndex(pd.to_datetime(grp["bar_time"])).tz_localize("Asia/Jakarta")
        df_tk = pd.DataFrame(
            {
                "Open": grp["open"].astype(float).to_numpy(),
                "High": grp["high"].astype(float).to_numpy(),
                "Low": grp["low"].astype(float).to_numpy(),
                "Close": grp["close"].astype(float).to_numpy(),
            },
            index=idx,
        ).sort_index()
        bars_by_ticker[str(tk)] = df_tk

    return bars_by_ticker, max_date


def eval_single_15m(
    bars_df: pd.DataFrame,
    entry_date: str,
    entry_price: float,
    max_hold_days: int = 10,
) -> dict[str, Any]:
    """Run live `exit_engine.evaluate_exit` and handle end-of-window fallback identically to restate_honest_pnl.py."""
    entry_day = pd.Timestamp(entry_date, tz="Asia/Jakarta").normalize()
    after_entry = bars_df[bars_df.index.normalize() > entry_day]
    if after_entry.empty:
        raise ValueError(f"No 15m bars strictly after {entry_date}")

    trig = evaluate_exit(
        bars=bars_df,
        entry_date=entry_date,
        entry_price=entry_price,
        strategy="GABUNGAN",
        max_hold_days=max_hold_days,
    )
    if trig is None:
        last_ts = after_entry.index[-1]
        exit_price = float(after_entry["Close"].iloc[-1])
        result = "end_of_window"
        exit_at = last_ts.strftime("%Y-%m-%d %H:%M:%S")
        exit_date = exit_at[:10]
        holding_days = int(after_entry.index.normalize().nunique())
    else:
        exit_price = float(trig["exit_price"])
        result = str(trig["result"])
        exit_at = trig["exit_at"].strftime("%Y-%m-%d %H:%M:%S")
        exit_date = exit_at[:10]
        holding_days = int(trig["holding_days"])

    gross_pct = ((exit_price / entry_price) - 1.0) * 100.0
    return {
        "gt_exit_price": exit_price,
        "gt_exit_at": exit_at,
        "gt_exit_date": exit_date,
        "gt_result": result,
        "gt_holding_days": holding_days,
        "gt_gross_pct": gross_pct,
    }


def run_a1_sanity_check(
    bars_by_ticker: dict[str, pd.DataFrame],
    gt_by_key: dict[tuple[str, str], dict[str, Any]],
) -> dict[str, Any]:
    """Verify A1 sanity check against `trades.honest_pnl_percent` (tolerance <= 0.01 pp)."""
    conn = get_conn()
    try:
        with conn.cursor() as cur:
            cur.execute(
                """
                SELECT id, ticker,
                       DATE_FORMAT(entry_date, '%%Y-%%m-%%d') AS entry_date,
                       entry_price, honest_exit_price, honest_result, honest_pnl_percent
                FROM trades
                WHERE strategy_label = 'gabungan'
                  AND is_real = 0
                  AND (notes IS NULL OR notes NOT LIKE 'SIMULASI%%')
                  AND honest_method = 'exit_engine_v1_15m'
                  AND entry_date >= %s AND entry_date <= %s
                ORDER BY entry_date ASC, id ASC
                """,
                (CAL_ENTRY_START, CAL_ENTRY_END),
            )
            db_rows = cur.fetchall()
    finally:
        conn.close()

    direct_mismatches = []
    direct_max_diff = 0.0

    sig_exact_count = 0
    sig_exact_max_diff = 0.0
    sig_exact_mismatches = []
    sig_entry_price_diffs = []
    excluded_enrg_db = []

    for r in db_rows:
        tid = int(r["id"])
        tk = str(r["ticker"]).upper().strip()
        ed = str(r["entry_date"])[:10]
        db_ep = float(r["entry_price"])
        db_honest = float(r["honest_pnl_percent"])

        # 1) Direct replay with trades.entry_price must match trades.honest_pnl_percent within <= 0.01 pp
        direct = eval_single_15m(bars_by_ticker[tk], ed, db_ep, max_hold_days=10)
        d_diff = abs(round(direct["gt_gross_pct"], 3) - db_honest)
        direct_max_diff = max(direct_max_diff, d_diff)
        if d_diff > 0.01:
            direct_mismatches.append(
                {
                    "id": tid,
                    "ticker": tk,
                    "entry_date": ed,
                    "db_honest": db_honest,
                    "replayed": round(direct["gt_gross_pct"], 3),
                    "diff_pp": round(d_diff, 4),
                }
            )

        # 2) Cross-check against sqlite signal ground truth
        gt = gt_by_key.get((tk, ed))
        if gt is None:
            excluded_enrg_db.append({"id": tid, "ticker": tk, "entry_date": ed, "db_honest": db_honest})
            continue

        if abs(gt["entry_price"] - db_ep) <= 0.01:
            sig_exact_count += 1
            s_diff = abs(round(gt["gt_gross_pct"], 3) - db_honest)
            sig_exact_max_diff = max(sig_exact_max_diff, s_diff)
            if s_diff > 0.01:
                sig_exact_mismatches.append(
                    {
                        "id": tid,
                        "ticker": tk,
                        "entry_date": ed,
                        "db_honest": db_honest,
                        "gt_gross_pct": round(gt["gt_gross_pct"], 3),
                        "diff_pp": round(s_diff, 4),
                    }
                )
        else:
            sig_entry_price_diffs.append(
                {
                    "id": tid,
                    "ticker": tk,
                    "entry_date": ed,
                    "db_entry_price": db_ep,
                    "sqlite_entry_price": gt["entry_price"],
                    "db_honest_pct": db_honest,
                    "sqlite_gt_pct": round(gt["gt_gross_pct"], 3),
                }
            )

    passed = (len(direct_mismatches) == 0) and (len(sig_exact_mismatches) == 0)
    return {
        "passed": passed,
        "db_honest_trades_checked": len(db_rows),
        "direct_replay_max_diff_pp": round(direct_max_diff, 4),
        "direct_mismatches": direct_mismatches,
        "sqlite_exact_entry_matched": sig_exact_count,
        "sqlite_exact_entry_max_diff_pp": round(sig_exact_max_diff, 4),
        "sqlite_exact_mismatches": sig_exact_mismatches,
        "sqlite_vs_db_entry_price_diffs": sig_entry_price_diffs,
        "db_trades_excluded_as_artifact": excluded_enrg_db,
    }


def _adjust_entry_price_for_daily_scale(
    ticker: str,
    entry_date: str,
    raw_entry_price: float,
    adjustments: list[dict[str, Any]],
) -> float:
    """Apply the exact same `price_adjustments.json` scale rules to a signal's raw entry_price
    so daily-bar exit simulation starts from the identical entry price on the adjusted daily scale."""
    px = float(raw_entry_price)
    tk_u = ticker.upper().strip()
    for rule in adjustments:
        if str(rule.get("ticker", "")).upper().strip() != tk_u:
            continue
        direction = str(rule.get("direction", "divide_before")).lower().strip()
        factor = float(rule.get("factor", 1.0))
        if direction == "multiply_range":
            if str(rule["start_date"]) <= entry_date <= str(rule["end_date"]):
                px *= factor
        elif direction == "divide_before":
            if entry_date < str(rule["before_date"]):
                px /= factor
    return px


def evaluate_sl_variants(
    records: list[dict[str, Any]],
    ticker_dfs: dict[str, pd.DataFrame],
    date_idx_maps: dict[str, dict[str, int]],
    max_exit_date: str,
    adjustments: list[dict[str, Any]],
    use_signal_entry_price: bool = True,
) -> tuple[dict[str, Any], dict[str, pd.DataFrame]]:
    """Run D-low, D-close, D-mid daily simulator on `records` and score against A1 ground truth."""
    variant_stats: dict[str, Any] = {}
    variant_dfs: dict[str, pd.DataFrame] = {}

    for sl_rule in SL_RULES:
        rows = []
        missing_daily = 0
        for rec in records:
            tk = rec["ticker"]
            ed = rec["entry_date"]
            idx = date_idx_maps.get(tk, {}).get(ed)
            if idx is None:
                missing_daily += 1
                continue

            ep_override = (
                _adjust_entry_price_for_daily_scale(tk, ed, float(rec["entry_price"]), adjustments)
                if use_signal_entry_price
                else None
            )
            ex = simulate_exit(
                ticker_dfs[tk],
                idx,
                mode="E-main",
                sl_rule=sl_rule,
                target_hold_days=10,
                max_exit_date=max_exit_date,
                entry_price_override=ep_override,
            )
            sim_pct = ex.gross_ret * 100.0
            gt_pct = float(rec["gt_gross_pct"])
            diff_pp = sim_pct - gt_pct
            rows.append(
                {
                    "ticker": tk,
                    "trigger_date": rec["trigger_date"],
                    "entry_date": ed,
                    "signal_type": rec["signal_type"],
                    "gt_entry_price": round(float(rec["entry_price"]), 2),
                    "sim_entry_price": round(
                        float(ep_override if ep_override is not None else ticker_dfs[tk].loc[idx, "close"]), 2
                    ),
                    "daily_close_entry": round(float(ticker_dfs[tk].loc[idx, "close"]), 2),
                    "gt_exit_date": rec["gt_exit_date"],
                    "sim_exit_date": ex.exit_date,
                    "gt_result": rec["gt_result"],
                    "sim_result": ex.result,
                    "gt_hold": int(rec["gt_holding_days"]),
                    "sim_hold": int(ex.holding_days),
                    "gt_gross_pct": round(gt_pct, 3),
                    "sim_gross_pct": round(sim_pct, 3),
                    "diff_pp": round(diff_pp, 3),
                    "abs_diff_pp": round(abs(diff_pp), 3),
                    "same_sign": int((gt_pct > 0) == (sim_pct > 0)),
                }
            )

        df = pd.DataFrame(rows)
        corr = float(df["gt_gross_pct"].corr(df["sim_gross_pct"])) if len(df) >= 2 else 0.0
        mean_gt = float(df["gt_gross_pct"].mean()) if len(df) else 0.0
        mean_sim = float(df["sim_gross_pct"].mean()) if len(df) else 0.0
        mean_diff_pp = mean_sim - mean_gt
        sign_match_pct = float(df["same_sign"].mean() * 100.0) if len(df) else 0.0
        mae_pp = float(df["abs_diff_pp"].mean()) if len(df) else 999.0
        med_abs_pp = float(df["abs_diff_pp"].median()) if len(df) else 999.0
        rmse_pp = float(np.sqrt(((df["sim_gross_pct"] - df["gt_gross_pct"]) ** 2).mean())) if len(df) else 999.0

        passes_a2 = bool(
            (corr >= MIN_CORR)
            and (abs(mean_diff_pp) <= MAX_ABS_MEAN_DIFF_PP)
            and (sign_match_pct >= MIN_SIGN_MATCH_PCT)
        )

        variant_stats[sl_rule] = {
            "n_signals": len(df),
            "missing_daily": missing_daily,
            "corr": round(corr, 4),
            "mean_gt_pct": round(mean_gt, 3),
            "mean_sim_pct": round(mean_sim, 3),
            "mean_diff_pp": round(mean_diff_pp, 3),
            "abs_mean_diff_pp": round(abs(mean_diff_pp), 3),
            "sign_match_pct": round(sign_match_pct, 2),
            "mae_pp": round(mae_pp, 3),
            "median_abs_diff_pp": round(med_abs_pp, 3),
            "rmse_pp": round(rmse_pp, 3),
            "gt_wr_pct": round(float((df["gt_gross_pct"] > 0).mean() * 100.0), 2) if len(df) else 0.0,
            "sim_wr_pct": round(float((df["sim_gross_pct"] > 0).mean() * 100.0), 2) if len(df) else 0.0,
            "gt_avg_hold": round(float(df["gt_hold"].mean()), 2) if len(df) else 0.0,
            "sim_avg_hold": round(float(df["sim_hold"].mean()), 2) if len(df) else 0.0,
            "gt_exit_dist": df["gt_result"].value_counts().to_dict() if len(df) else {},
            "sim_exit_dist": df["sim_result"].value_counts().to_dict() if len(df) else {},
            "passes_a2": passes_a2,
        }
        variant_dfs[sl_rule] = df

    return variant_stats, variant_dfs


def run_calibration_r1b() -> dict[str, Any]:
    clean_sq, excluded_sq = load_sqlite_signals()
    tickers = sorted(clean_sq["ticker"].unique().tolist())
    bars_by_ticker, max_15m_date = load_15m_bars(tickers)

    # Compute A1 ground truth via exit_engine.evaluate_exit for all clean sqlite signals
    gt_records: list[dict[str, Any]] = []
    for r in clean_sq.itertuples(index=False):
        res = eval_single_15m(bars_by_ticker[r.ticker], r.entry_date, float(r.entry_price), max_hold_days=10)
        rec = {
            "signal_id": int(r.id),
            "ticker": r.ticker,
            "trigger_date": r.trigger_date,
            "entry_date": r.entry_date,
            "entry_price": float(r.entry_price),
            "signal_type": str(r.signal_type),
            "exit_date": res["gt_exit_date"],
            **res,
        }
        gt_records.append(rec)

    gt_by_key = {(r["ticker"], r["entry_date"]): r for r in gt_records}

    # Mandatory A1 sanity check against DB honest_pnl_percent
    sanity = run_a1_sanity_check(bars_by_ticker, gt_by_key)
    if not sanity["passed"]:
        raise RuntimeError(f"A1 SANITY CHECK FAILED: {json.dumps(sanity, indent=2)}")

    # Apply live paper rule: max 3 concurrent open positions per ticker
    gt_cap3, gt_skipped_cap3 = apply_max_concurrent_cap(gt_records, max_concurrent_per_ticker=3)

    # Load adjusted daily prices (with price_adjustments.json applied)
    adjustments = load_price_adjustments()
    prices = load_prices(adjusted=True)
    ticker_dfs: dict[str, pd.DataFrame] = {}
    date_idx_maps: dict[str, dict[str, int]] = {}
    for tk, grp in prices[prices["ticker"].isin(tickers)].groupby("ticker"):
        g = grp.sort_values("date").reset_index(drop=True)
        ticker_dfs[str(tk)] = g
        date_idx_maps[str(tk)] = {d: i for i, d in enumerate(g["date"].tolist())}

    stats_cap3, dfs_cap3 = evaluate_sl_variants(
        gt_cap3, ticker_dfs, date_idx_maps, max_exit_date=max_15m_date,
        adjustments=adjustments, use_signal_entry_price=True,
    )
    stats_all, dfs_all = evaluate_sl_variants(
        gt_records, ticker_dfs, date_idx_maps, max_exit_date=max_15m_date,
        adjustments=adjustments, use_signal_entry_price=True,
    )
    # Transparency check: also record daily Close[entry_idx] without signal entry_price alignment
    stats_cap3_daily_close, _ = evaluate_sl_variants(
        gt_cap3, ticker_dfs, date_idx_maps, max_exit_date=max_15m_date,
        adjustments=adjustments, use_signal_entry_price=False,
    )

    # Locked A2 selection on primary set (cap3)
    passing_rules = [r for r in SL_RULES if stats_cap3[r]["passes_a2"]]
    if passing_rules:
        selected_sl_rule = max(passing_rules, key=lambda r: stats_cap3[r]["corr"])
        passed = True
    else:
        selected_sl_rule = None
        passed = False

    best_for_diffs = selected_sl_rule or max(SL_RULES, key=lambda r: stats_cap3[r]["corr"])
    top20_df = dfs_cap3[best_for_diffs].sort_values("abs_diff_pp", ascending=False).head(20)

    def _gt_summary(recs: list[dict[str, Any]]) -> dict[str, Any]:
        s = pd.Series([r["gt_gross_pct"] for r in recs], dtype=float)
        res_counts = pd.Series([r["gt_result"] for r in recs]).value_counts().to_dict()
        return {
            "n": len(recs),
            "mean_gross_pct": round(float(s.mean()), 3) if len(s) else 0.0,
            "median_gross_pct": round(float(s.median()), 3) if len(s) else 0.0,
            "wr_gross_pct": round(float((s > 0).mean() * 100.0), 2) if len(s) else 0.0,
            "exit_dist": res_counts,
            "n_time_target": int(res_counts.get("time_target", 0)),
            "n_end_of_window": int(res_counts.get("end_of_window", 0)),
        }

    summary = {
        "amendment": "R1-B (A1-A4, locked 2026-11-30)",
        "passed": passed,
        "selected_sl_rule": selected_sl_rule,
        "best_corr_rule": best_for_diffs,
        "criteria": {
            "min_corr": MIN_CORR,
            "max_abs_mean_diff_pp": MAX_ABS_MEAN_DIFF_PP,
            "min_sign_match_pct": MIN_SIGN_MATCH_PCT,
        },
        "window": {
            "entry_start": CAL_ENTRY_START,
            "entry_end": CAL_ENTRY_END,
            "max_15m_date": max_15m_date,
        },
        "signal_counts": {
            "sqlite_raw_in_window": len(clean_sq) + len(excluded_sq),
            "excluded_scale_artifact_count": len(excluded_sq),
            "excluded_scale_artifacts": excluded_sq[["id", "ticker", "trigger_date", "entry_date", "entry_price", "signal_type"]].to_dict(orient="records"),
            "clean_all_signals": len(gt_records),
            "cap3_accepted_signals": len(gt_cap3),
            "cap3_skipped_signals": len(gt_skipped_cap3),
        },
        "sanity_check_a1": sanity,
        "ground_truth_cap3": _gt_summary(gt_cap3),
        "ground_truth_all": _gt_summary(gt_records),
        "variants_cap3": stats_cap3,
        "variants_all": stats_all,
        "variants_cap3_daily_close_entry_sensitivity": stats_cap3_daily_close,
    }

    OUTPUT_DIR.mkdir(parents=True, exist_ok=True)
    (OUTPUT_DIR / "calibration_r1b_summary.json").write_text(json.dumps(summary, indent=2), encoding="utf-8")
    top20_df.to_csv(OUTPUT_DIR / "calibration_r1b_top20_diffs.csv", index=False)

    print("=== R1-B CALIBRATION SUMMARY (A1 / A2) ===")
    print(f"PASSED: {passed} | SELECTED E-main SL RULE: {selected_sl_rule}")
    print(
        f"Signals: raw={summary['signal_counts']['sqlite_raw_in_window']} | "
        f"excluded_ENRG_artifact={summary['signal_counts']['excluded_scale_artifact_count']} | "
        f"clean_all={len(gt_records)} | cap3_accepted={len(gt_cap3)} (skipped={len(gt_skipped_cap3)})"
    )
    print(
        f"Sanity A1 vs trades.honest_pnl_percent: PASSED={sanity['passed']} | "
        f"direct_replay(n={sanity['db_honest_trades_checked']}, max_diff={sanity['direct_replay_max_diff_pp']:.4f}pp) | "
        f"sqlite_exact(n={sanity['sqlite_exact_entry_matched']}, max_diff={sanity['sqlite_exact_entry_max_diff_pp']:.4f}pp) | "
        f"entry_price_diffs={len(sanity['sqlite_vs_db_entry_price_diffs'])}"
    )
    print(
        f"GT cap3 (n={len(gt_cap3)}): mean={summary['ground_truth_cap3']['mean_gross_pct']:+.3f}% | "
        f"WR={summary['ground_truth_cap3']['wr_gross_pct']:.1f}% | "
        f"exits={summary['ground_truth_cap3']['exit_dist']}"
    )
    print("\n--- PRIMARY SET: cap3 (max 3 open/ticker) ---")
    for r in SL_RULES:
        st = stats_cap3[r]
        tag = "PASS" if st["passes_a2"] else "FAIL"
        print(
            f"  [{r:<7}] {tag} | corr={st['corr']:.4f} (>=0.60) | "
            f"mean_diff={st['mean_diff_pp']:+.3f}pp (|.|<=0.50) | "
            f"sign={st['sign_match_pct']:.2f}% (>=70%) | "
            f"sim_mean={st['mean_sim_pct']:+.3f}% vs gt={st['mean_gt_pct']:+.3f}% | "
            f"MAE={st['mae_pp']:.2f}pp | exits={st['sim_exit_dist']}"
        )
    print("\n--- SECONDARY SET: all signals (uncapped) ---")
    for r in SL_RULES:
        st = stats_all[r]
        tag = "PASS" if st["passes_a2"] else "FAIL"
        print(
            f"  [{r:<7}] {tag} | corr={st['corr']:.4f} | "
            f"mean_diff={st['mean_diff_pp']:+.3f}pp | "
            f"sign={st['sign_match_pct']:.2f}% | "
            f"sim_mean={st['mean_sim_pct']:+.3f}% vs gt={st['mean_gt_pct']:+.3f}% | "
            f"MAE={st['mae_pp']:.2f}pp"
        )

    return summary


if __name__ == "__main__":
    res = run_calibration_r1b()
    if not res["passed"]:
        sys.exit(2)
