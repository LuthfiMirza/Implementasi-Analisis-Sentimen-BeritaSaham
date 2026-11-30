#!/usr/bin/env python3
"""§6.1 Calibration of R1 daily simulator against live forward GABUNGAN trades (Aug-Nov 2026)
plus read-only forensic audit against `tracker.sqlite3` and `intraday_prices` (15m bars).

Must PASS before running 2021-2025 OOS:
- Signal match >= 85% both ways (with live activation stagger accounted for)
- Entry price median |diff| <= 1.0%
- Exit pnl_percent correlation >= 0.70 AND win/loss sign agreement >= 80%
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
sys.path.insert(0, str(R1_DIR))

from load_data import BASE_DIR, OUTPUT_DIR, get_conn, load_cal_trades, load_prices  # noqa: E402
from rules import (  # noqa: E402
    COMBINED_RULE_TICKERS,
    GABUNGAN_START_DATE_BY_TICKER,
    U1_TICKERS,
    detect_signals_for_ticker,
    simulate_exit,
)


def _run_forensic_15m_and_sqlite(
    sim_stagger_map: dict[tuple[str, str], Any],
    ticker_dfs: dict[str, pd.DataFrame],
    only_in_sim_stagger: list[tuple[str, str]],
) -> dict[str, Any]:
    """Read-only forensic check explaining why DB trades diverge from daily & 15m truth."""
    sqlite_path = BASE_DIR / "quant" / "drawdown_bounce_tracker" / "tracker.sqlite3"
    sqlite_diag: dict[str, Any] = {}
    if sqlite_path.is_file():
        sconn = sqlite3.connect(sqlite_path)
        sq = pd.read_sql_query(
            "SELECT ticker, entry_date FROM signals WHERE entry_date >= '2026-08-12' AND entry_date <= '2026-11-27'",
            sconn,
        )
        sconn.close()
        sq_keys = set(zip(sq["ticker"], sq["entry_date"]))
        sim_keys = set(sim_stagger_map.keys())
        matched_sq = sim_keys & sq_keys
        missing_in_sqlite = [k for k in only_in_sim_stagger if k in sq_keys]
        sqlite_diag = {
            "sqlite_signal_count": len(sq_keys),
            "sim_stagger_in_sqlite": len(matched_sq),
            "sim_stagger_in_sqlite_pct": round(len(matched_sq) / len(sim_keys) * 100.0, 2) if sim_keys else 0.0,
            "of_missing_db_present_in_sqlite": len(missing_in_sqlite),
            "of_missing_db_absent_in_sqlite": len(only_in_sim_stagger) - len(missing_in_sqlite),
        }

    conn = get_conn()
    in_list = ",".join([f"'{t}'" for t in U1_TICKERS])
    try:
        with conn.cursor() as cur:
            cur.execute(
                """
                SELECT id, ticker,
                       DATE_FORMAT(entry_date, '%Y-%m-%d') AS entry_date,
                       DATE_FORMAT(exit_date, '%Y-%m-%d') AS exit_date,
                       DATE_FORMAT(created_at, '%Y-%m-%d') AS created_date,
                       entry_price, exit_price, result, pnl_percent
                FROM trades
                WHERE strategy_label = 'gabungan'
                  AND status = 'closed'
                  AND (notes IS NULL OR notes NOT LIKE 'SIMULASI%')
                  AND entry_date >= '2026-08-12' AND entry_date <= '2026-11-27'
                ORDER BY entry_date ASC, id ASC
                """
            )
            db_df = pd.DataFrame(cur.fetchall())

            cur.execute(
                f"""
                SELECT stock_code AS ticker,
                       DATE_FORMAT(bar_time, '%Y-%m-%d %H:%i:%s') AS bar_time,
                       open, high, low, close
                FROM intraday_prices
                WHERE stock_code IN ({in_list}) AND bar_time >= '2026-08-26 00:00:00'
                ORDER BY stock_code, bar_time
                """
            )
            m15_df = pd.DataFrame(cur.fetchall())
    finally:
        conn.close()

    db_df["entry_price"] = db_df["entry_price"].astype(float)
    db_df["pnl_percent"] = db_df["pnl_percent"].astype(float)
    db_df["days_late_created"] = (
        pd.to_datetime(db_df["created_date"]) - pd.to_datetime(db_df["entry_date"])
    ).dt.days

    m15_by_tk: dict[str, pd.DataFrame] = {}
    for tk, grp in m15_df.groupby("ticker"):
        g = grp.copy()
        g["d"] = g["bar_time"].str.slice(0, 10)
        for col in ["open", "high", "low", "close"]:
            g[col] = g[col].astype(float)
        m15_by_tk[tk] = g.reset_index(drop=True)

    def sim_15m_chrono(tk: str, ed: str, ep: float, sl_on_close: bool, nominal_fill: bool) -> tuple[float, str] | None:
        g = m15_by_tk.get(tk)
        if g is None:
            return None
        after = g[g["d"] > ed]
        if after.empty:
            return None
        stop = ep * 0.965
        peak = ep
        for _, row in after.iterrows():
            op, hi, lo, cl = row["open"], row["high"], row["low"], row["close"]
            if (cl <= stop) if sl_on_close else (lo <= stop):
                px = stop if nominal_fill else (cl if sl_on_close else (op if op < stop else stop))
                return (px / ep - 1.0) * 100.0, "stop_loss"
            if hi > peak:
                peak = hi
            if peak >= ep * 1.02:
                ts_lvl = peak * 0.98
                if (cl <= ts_lvl) if sl_on_close else (lo <= ts_lvl):
                    px = ts_lvl if nominal_fill else (cl if sl_on_close else (op if op < ts_lvl else ts_lvl))
                    return (px / ep - 1.0) * 100.0, "trailing_stop"
        return (float(after.iloc[-1]["close"]) / ep - 1.0) * 100.0, "end_of_data"

    rows = []
    for _, r in db_df.iterrows():
        key = (r["ticker"], r["entry_date"])
        if key not in sim_stagger_map or r["entry_date"] < "2026-08-26":
            continue
        r_nom = sim_15m_chrono(r["ticker"], r["entry_date"], r["entry_price"], sl_on_close=True, nominal_fill=True)
        r_act = sim_15m_chrono(r["ticker"], r["entry_date"], r["entry_price"], sl_on_close=True, nominal_fill=False)
        r_low = sim_15m_chrono(r["ticker"], r["entry_date"], r["entry_price"], sl_on_close=False, nominal_fill=False)
        ex_d = simulate_exit(ticker_dfs[r["ticker"]], sim_stagger_map[key].entry_idx, mode="E-main", max_exit_date="2026-11-30")
        if r_act is None or r_nom is None or r_low is None:
            continue
        rows.append(
            {
                "id": int(r["id"]),
                "ticker": r["ticker"],
                "entry_date": r["entry_date"],
                "days_late_created": int(r["days_late_created"]),
                "db_pnl": float(r["pnl_percent"]),
                "db_result": r["result"],
                "m15_nominal_pnl": round(r_nom[0], 2),
                "m15_actual_close_pnl": round(r_act[0], 2),
                "m15_actual_close_res": r_act[1],
                "m15_low_pnl": round(r_low[0], 2),
                "m15_low_res": r_low[1],
                "daily_pnl": round(ex_d.gross_ret * 100.0, 2),
                "daily_res": ex_d.result,
            }
        )
    cdf = pd.DataFrame(rows)
    ontime = cdf[cdf["days_late_created"] <= 0]
    late = cdf[cdf["days_late_created"] >= 1]

    sl_db = db_df[db_df["result"] == "stop_loss"]
    return {
        "sqlite": sqlite_diag,
        "late_creation": {
            "total_db": len(db_df),
            "on_time_0d": int((db_df["days_late_created"] <= 0).sum()),
            "late_1d_plus": int((db_df["days_late_created"] >= 1).sum()),
            "late_2d_plus": int((db_df["days_late_created"] >= 2).sum()),
            "avg_pnl_on_time_pct": round(float(db_df[db_df["days_late_created"] <= 0]["pnl_percent"].mean()), 2),
            "avg_pnl_late_1d_plus_pct": round(float(db_df[db_df["days_late_created"] >= 1]["pnl_percent"].mean()), 2),
        },
        "db_sl_slippage_check": {
            "n_sl": len(sl_db),
            "exact_minus_3_50_count": int((sl_db["pnl_percent"] == -3.5).sum()),
            "min_sl_pnl_pct": round(float(sl_db["pnl_percent"].min()), 2) if len(sl_db) else None,
            "median_sl_pnl_pct": round(float(sl_db["pnl_percent"].median()), 2) if len(sl_db) else None,
        },
        "chrono_15m_comparison": {
            "n_trades_with_15m": len(cdf),
            "db_avg_pnl_pct": round(float(cdf["db_pnl"].mean()), 2),
            "m15_nominal_avg_pnl_pct": round(float(cdf["m15_nominal_pnl"].mean()), 2),
            "m15_actual_close_avg_pnl_pct": round(float(cdf["m15_actual_close_pnl"].mean()), 2),
            "m15_actual_close_wr_pct": round(float((cdf["m15_actual_close_pnl"] > 0).mean() * 100.0), 1),
            "m15_actual_close_sl_count": int((cdf["m15_actual_close_res"] == "stop_loss").sum()),
            "m15_low_avg_pnl_pct": round(float(cdf["m15_low_pnl"].mean()), 2),
            "m15_low_sl_count": int((cdf["m15_low_res"] == "stop_loss").sum()),
            "daily_emain_avg_pnl_pct": round(float(cdf["daily_pnl"].mean()), 2),
            "daily_emain_sl_count": int((cdf["daily_res"] == "stop_loss").sum()),
            "corr_db_vs_m15_actual_all": round(float(cdf["db_pnl"].corr(cdf["m15_actual_close_pnl"])), 4),
            "corr_db_vs_m15_actual_ontime": round(float(ontime["db_pnl"].corr(ontime["m15_actual_close_pnl"])), 4),
            "corr_db_vs_m15_actual_late": round(float(late["db_pnl"].corr(late["m15_actual_close_pnl"])), 4),
            "ontime_n": len(ontime),
            "ontime_db_avg": round(float(ontime["db_pnl"].mean()), 2),
            "ontime_m15_nominal_avg": round(float(ontime["m15_nominal_pnl"].mean()), 2),
            "ontime_m15_actual_avg": round(float(ontime["m15_actual_close_pnl"].mean()), 2),
            "late_n": len(late),
            "late_db_avg": round(float(late["db_pnl"].mean()), 2),
            "late_m15_actual_avg": round(float(late["m15_actual_close_pnl"].mean()), 2),
            "corr_daily_vs_m15_actual": round(float(cdf["daily_pnl"].corr(cdf["m15_actual_close_pnl"])), 4),
            "sign_daily_vs_m15_actual_pct": round(float(((cdf["daily_pnl"] > 0) == (cdf["m15_actual_close_pnl"] > 0)).mean() * 100.0), 1),
        },
    }


def run_calibration() -> dict[str, Any]:
    prices = load_prices(adjusted=True)
    cal_db = load_cal_trades()
    cal_db["entry_date"] = pd.to_datetime(cal_db["entry_date"]).dt.strftime("%Y-%m-%d")
    cal_db["exit_date"] = pd.to_datetime(cal_db["exit_date"]).dt.strftime("%Y-%m-%d")
    cal_db["entry_price"] = cal_db["entry_price"].astype(float)
    cal_db["pnl_percent"] = cal_db["pnl_percent"].astype(float)

    cal_db = cal_db[(cal_db["entry_date"] >= "2026-08-12") & (cal_db["entry_date"] <= "2026-11-27")].copy()
    n_db_raw = len(cal_db)
    db_unique_keys = set(zip(cal_db["ticker"], cal_db["entry_date"]))

    ticker_dfs = {
        tk: grp.sort_values("date").reset_index(drop=True)
        for tk, grp in prices[prices["ticker"].isin(U1_TICKERS)].groupby("ticker")
    }

    sim_all = []
    sim_live_stagger = []
    for tk in U1_TICKERS:
        if tk not in ticker_dfs:
            continue
        use_dd = tk in COMBINED_RULE_TICKERS
        sigs = detect_signals_for_ticker(
            tk,
            ticker_dfs[tk],
            use_drawdown_leg=use_dd,
            trigger_start="2026-08-10",
            trigger_end="2026-11-26",
            min_avg_val_20d=0.0,
        )
        start_cut = GABUNGAN_START_DATE_BY_TICKER.get(tk, "2026-08-11")
        for s in sigs:
            if "2026-08-12" <= s.entry_date <= "2026-11-27":
                sim_all.append(s)
                if s.trigger_date >= start_cut:
                    sim_live_stagger.append(s)

    sim_all_map = {(s.ticker, s.entry_date): s for s in sim_all}
    sim_stagger_map = {(s.ticker, s.entry_date): s for s in sim_live_stagger}

    matched_keys_all = db_unique_keys & set(sim_all_map.keys())
    matched_keys_stagger = db_unique_keys & set(sim_stagger_map.keys())

    db_in_sim_all = len(matched_keys_all) / len(db_unique_keys) * 100.0 if db_unique_keys else 0.0
    sim_in_db_all = len(matched_keys_all) / len(sim_all_map) * 100.0 if sim_all_map else 0.0
    db_in_sim_stagger = len(matched_keys_stagger) / len(db_unique_keys) * 100.0 if db_unique_keys else 0.0
    sim_in_db_stagger = len(matched_keys_stagger) / len(sim_stagger_map) * 100.0 if sim_stagger_map else 0.0

    only_in_db = sorted(db_unique_keys - set(sim_all_map.keys()))
    only_in_sim_stagger = sorted(set(sim_stagger_map.keys()) - db_unique_keys)
    pre_activation_only = sorted(set(sim_all_map.keys()) - set(sim_stagger_map.keys()))

    mode_results: dict[str, Any] = {}
    top_diffs_by_mode: dict[str, pd.DataFrame] = {}

    for mode in ["E-main", "E-notime", "E-optimistic"]:
        rows = []
        for _, r in cal_db.iterrows():
            key = (r["ticker"], r["entry_date"])
            if key not in sim_all_map:
                continue
            s = sim_all_map[key]
            ex = simulate_exit(
                ticker_dfs[s.ticker],
                s.entry_idx,
                mode=mode,
                max_exit_date="2026-11-30",
            )
            entry_diff_pct = abs(s.entry_price - r["entry_price"]) / r["entry_price"] * 100.0 if r["entry_price"] > 0 else np.nan
            sim_pnl_pct = ex.gross_ret * 100.0
            db_pnl_pct = float(r["pnl_percent"])
            rows.append(
                {
                    "id": int(r["id"]),
                    "ticker": r["ticker"],
                    "entry_date": r["entry_date"],
                    "db_entry": float(r["entry_price"]),
                    "sim_entry": s.entry_price,
                    "entry_diff_pct": round(entry_diff_pct, 3),
                    "db_exit_date": r["exit_date"],
                    "sim_exit_date": ex.exit_date,
                    "db_result": r["result"],
                    "sim_result": ex.result,
                    "db_hold": int(r["holding_days"]) if pd.notna(r["holding_days"]) else None,
                    "sim_hold": ex.holding_days,
                    "db_pnl_pct": round(db_pnl_pct, 2),
                    "sim_pnl_pct": round(sim_pnl_pct, 2),
                    "pnl_diff_pp": round(sim_pnl_pct - db_pnl_pct, 2),
                    "abs_pnl_diff_pp": round(abs(sim_pnl_pct - db_pnl_pct), 2),
                    "same_sign": int((db_pnl_pct > 0) == (sim_pnl_pct > 0)),
                }
            )
        mdf = pd.DataFrame(rows)
        corr = float(mdf["db_pnl_pct"].corr(mdf["sim_pnl_pct"])) if len(mdf) >= 2 else 0.0
        sign_match_pct = float(mdf["same_sign"].mean() * 100.0) if len(mdf) else 0.0
        med_entry_diff = float(mdf["entry_diff_pct"].median()) if len(mdf) else 999.0
        mae_pnl = float(mdf["abs_pnl_diff_pp"].mean()) if len(mdf) else 999.0
        med_abs_pnl_diff = float(mdf["abs_pnl_diff_pp"].median()) if len(mdf) else 999.0
        rmse_pnl = float(np.sqrt(((mdf["sim_pnl_pct"] - mdf["db_pnl_pct"]) ** 2).mean())) if len(mdf) else 999.0

        mode_results[mode] = {
            "n_matched_rows": len(mdf),
            "median_entry_diff_pct": round(med_entry_diff, 4),
            "pnl_corr": round(corr, 4),
            "sign_match_pct": round(sign_match_pct, 2),
            "mae_pnl_pp": round(mae_pnl, 2),
            "median_abs_pnl_diff_pp": round(med_abs_pnl_diff, 2),
            "rmse_pnl_pp": round(rmse_pnl, 2),
            "db_avg_pnl_pct": round(float(mdf["db_pnl_pct"].mean()), 2),
            "sim_avg_pnl_pct": round(float(mdf["sim_pnl_pct"].mean()), 2),
            "db_wr_pct": round(float((mdf["db_pnl_pct"] > 0).mean() * 100.0), 1),
            "sim_wr_pct": round(float((mdf["sim_pnl_pct"] > 0).mean() * 100.0), 1),
            "db_avg_hold": round(float(mdf["db_hold"].dropna().mean()), 2),
            "sim_avg_hold": round(float(mdf["sim_hold"].mean()), 2),
            "sim_exit_dist": mdf["sim_result"].value_counts().to_dict(),
        }
        top_diffs_by_mode[mode] = mdf.sort_values("abs_pnl_diff_pp", ascending=False).head(20)

    em = mode_results["E-main"]
    en = mode_results["E-notime"]
    score_main = em["pnl_corr"] - 0.01 * em["mae_pnl_pp"] + 0.005 * em["sign_match_pct"]
    score_notime = en["pnl_corr"] - 0.01 * en["mae_pnl_pp"] + 0.005 * en["sign_match_pct"]
    locked_mode = "E-notime" if score_notime > score_main + 1e-6 else "E-main"

    best = mode_results[locked_mode]
    passed = bool(
        db_in_sim_stagger >= 85.0
        and sim_in_db_stagger >= 85.0
        and best["median_entry_diff_pct"] <= 1.0
        and best["pnl_corr"] >= 0.70
        and best["sign_match_pct"] >= 80.0
    )

    forensic = _run_forensic_15m_and_sqlite(sim_stagger_map, ticker_dfs, only_in_sim_stagger)

    summary = {
        "passed": passed,
        "locked_exit_mode": locked_mode,
        "db_rows": n_db_raw,
        "db_unique_keys": len(db_unique_keys),
        "sim_all_keys": len(sim_all_map),
        "sim_stagger_keys": len(sim_stagger_map),
        "pre_activation_filtered_count": len(pre_activation_only),
        "match_raw": {
            "matched": len(matched_keys_all),
            "db_in_sim_pct": round(db_in_sim_all, 2),
            "sim_in_db_pct": round(sim_in_db_all, 2),
        },
        "match_live_stagger": {
            "matched": len(matched_keys_stagger),
            "db_in_sim_pct": round(db_in_sim_stagger, 2),
            "sim_in_db_pct": round(sim_in_db_stagger, 2),
        },
        "only_in_db": [f"{tk}@{dt}" for tk, dt in only_in_db],
        "only_in_sim_stagger": [f"{tk}@{dt}" for tk, dt in only_in_sim_stagger],
        "modes": mode_results,
        "forensic": forensic,
    }

    OUTPUT_DIR.mkdir(parents=True, exist_ok=True)
    (OUTPUT_DIR / "calibration_summary.json").write_text(json.dumps(summary, indent=2), encoding="utf-8")
    top_diffs_by_mode[locked_mode].to_csv(OUTPUT_DIR / "calibration_top20_diffs.csv", index=False)

    print("=== §6.1 CALIBRATION SUMMARY ===")
    print(f"PASSED: {passed} | LOCKED MODE: {locked_mode}")
    print(f"DB rows={n_db_raw} (unique={len(db_unique_keys)}) | Sim all={len(sim_all_map)} | Sim live-stagger={len(sim_stagger_map)}")
    print(f"Match (live-stagger vs DB):     DB-in-Sim={db_in_sim_stagger:.1f}% | Sim-in-DB={sim_in_db_stagger:.1f}%")
    if forensic["sqlite"]:
        print(f"Match (live-stagger vs SQLite): Sim-in-SQLite={forensic['sqlite']['sim_stagger_in_sqlite_pct']:.1f}% ({forensic['sqlite']['sim_stagger_in_sqlite']}/{len(sim_stagger_map)})")
    for m, stats in mode_results.items():
        print(
            f"  [{m:<12}] n={stats['n_matched_rows']} | medEntryDiff={stats['median_entry_diff_pct']:.3f}% | "
            f"corr={stats['pnl_corr']:.4f} | signMatch={stats['sign_match_pct']:.1f}% | "
            f"MAE={stats['mae_pnl_pp']:.2f}pp | DB avg={stats['db_avg_pnl_pct']:+.2f}% vs Sim avg={stats['sim_avg_pnl_pct']:+.2f}%"
        )
    c15 = forensic["chrono_15m_comparison"]
    print(
        f"Forensic 15m (n={c15['n_trades_with_15m']}): DB={c15['db_avg_pnl_pct']:+.2f}% | "
        f"15m-Nominal={c15['m15_nominal_avg_pnl_pct']:+.2f}% | "
        f"15m-ActualClose={c15['m15_actual_close_avg_pnl_pct']:+.2f}% | "
        f"15m-Low={c15['m15_low_avg_pnl_pct']:+.2f}% | Daily={c15['daily_emain_avg_pnl_pct']:+.2f}%"
    )
    print(
        f"  Corr(DB, 15m-ActualClose): all={c15['corr_db_vs_m15_actual_all']:.4f} | "
        f"on-time(n={c15['ontime_n']})={c15['corr_db_vs_m15_actual_ontime']:.4f} | "
        f"late(n={c15['late_n']})={c15['corr_db_vs_m15_actual_late']:.4f}"
    )

    return summary


if __name__ == "__main__":
    res = run_calibration()
    if not res["passed"]:
        sys.exit(2)
