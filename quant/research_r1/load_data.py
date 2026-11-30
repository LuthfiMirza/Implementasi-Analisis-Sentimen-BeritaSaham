#!/usr/bin/env python3
"""R1 Data loader, cache exporter, and data quality / stock-split auditor (§3).

Exports read-only snapshots from MySQL (`stock_prices` WHERE source='yahoo_history_incremental',
and `trades` forward calibration rows) plus IHSG (`data/stocks/IHSG.csv` + yfinance `^JKSE`
for Aug-Nov 2026) into `quant/research_r1/cache/`.
Never modifies MySQL or any live file.
"""
from __future__ import annotations

import json
from pathlib import Path
from typing import Any

import numpy as np
import pandas as pd
import pymysql
import yfinance as yf

BASE_DIR = Path(__file__).resolve().parents[2]
R1_DIR = Path(__file__).resolve().parent
CACHE_DIR = R1_DIR / "cache"
OUTPUT_DIR = BASE_DIR / "output" / "research_r1"

SOCKET_PATH = "/Applications/XAMPP/xamppfiles/var/mysql/mysql.sock"
DB_NAME = "sentimena_dashboard"
IHSG_STATIC_CSV = BASE_DIR / "data" / "stocks" / "IHSG.csv"

PRICE_ADJUSTMENTS_JSON = R1_DIR / "price_adjustments.json"


def load_price_adjustments(path: Path | None = None) -> list[dict[str, Any]]:
    p = path or PRICE_ADJUSTMENTS_JSON
    if not p.is_file():
        return []
    data = json.loads(p.read_text(encoding="utf-8"))
    return data if isinstance(data, list) else []


def get_conn() -> pymysql.connections.Connection:
    return pymysql.connect(
        host="127.0.0.1",
        port=3306,
        user="root",
        password="",
        database=DB_NAME,
        charset="utf8mb4",
        cursorclass=pymysql.cursors.DictCursor,
    )


def export_prices_from_db(force: bool = False) -> pd.DataFrame:
    CACHE_DIR.mkdir(parents=True, exist_ok=True)
    raw_path = CACHE_DIR / "prices_daily_raw.csv"
    if raw_path.is_file() and not force:
        df = pd.read_csv(raw_path)
        df["date"] = pd.to_datetime(df["date"]).dt.strftime("%Y-%m-%d")
        return df

    conn = get_conn()
    try:
        with conn.cursor() as cur:
            # §3.1: source IS NULL was audited and found to contain weekend/holiday leftover bars
            # (Sat/Sun, 17 Aug, 1 Jun) with 0 overlap against yahoo_history_incremental.
            # Per §3.1, we use strictly `source = 'yahoo_history_incremental'`.
            cur.execute(
                """
                SELECT s.code AS ticker,
                       DATE_FORMAT(sp.price_date, '%Y-%m-%d') AS date,
                       sp.open, sp.high, sp.low, sp.close, sp.volume
                FROM stock_prices sp
                JOIN stocks s ON s.id = sp.stock_id
                WHERE sp.source = 'yahoo_history_incremental'
                ORDER BY s.code ASC, sp.price_date ASC
                """
            )
            rows = cur.fetchall()
    finally:
        conn.close()

    df = pd.DataFrame(rows)
    for col in ["open", "high", "low", "close", "volume"]:
        df[col] = pd.to_numeric(df[col], errors="coerce")
    df = df.drop_duplicates(subset=["ticker", "date"], keep="last").sort_values(["ticker", "date"]).reset_index(drop=True)
    df.to_csv(raw_path, index=False)
    return df


def export_ihsg(force: bool = False) -> pd.DataFrame:
    CACHE_DIR.mkdir(parents=True, exist_ok=True)
    out_path = CACHE_DIR / "ihsg_daily.csv"
    if out_path.is_file() and not force:
        df = pd.read_csv(out_path)
        df["date"] = pd.to_datetime(df["date"]).dt.strftime("%Y-%m-%d")
        return df

    static = pd.read_csv(IHSG_STATIC_CSV)
    static = static.rename(columns={"Date": "date", "Open": "open", "High": "high", "Low": "low", "Close": "close", "Volume": "volume"})
    static["date"] = pd.to_datetime(static["date"]).dt.strftime("%Y-%m-%d")
    static = static[static["date"] >= "2021-01-01"][["date", "open", "high", "low", "close", "volume"]].copy()

    # Append Aug-Nov 2026 via yfinance (^JKSE) for calibration & full continuity (§3.2)
    yf_df = yf.download("^JKSE", start="2026-08-01", end="2026-12-05", progress=False, auto_adjust=False)
    if not yf_df.empty:
        yf_df.columns = [c[0] if isinstance(c, tuple) else c for c in yf_df.columns]
        yf_df = yf_df.reset_index().rename(columns={"Date": "date", "Open": "open", "High": "high", "Low": "low", "Close": "close", "Volume": "volume"})
        yf_df["date"] = pd.to_datetime(yf_df["date"]).dt.strftime("%Y-%m-%d")
        yf_df = yf_df[["date", "open", "high", "low", "close", "volume"]]
        combined = pd.concat([static, yf_df], ignore_index=True)
    else:
        combined = static

    for col in ["open", "high", "low", "close", "volume"]:
        combined[col] = pd.to_numeric(combined[col], errors="coerce")
    combined = combined.dropna(subset=["close"]).drop_duplicates(subset=["date"], keep="last").sort_values("date").reset_index(drop=True)
    combined.to_csv(out_path, index=False)
    return combined


def export_calibration_trades(force: bool = False) -> pd.DataFrame:
    CACHE_DIR.mkdir(parents=True, exist_ok=True)
    out_path = CACHE_DIR / "cal_trades.csv"
    if out_path.is_file() and not force:
        return pd.read_csv(out_path)

    conn = get_conn()
    try:
        with conn.cursor() as cur:
            cur.execute(
                """
                SELECT id, ticker,
                       DATE_FORMAT(entry_date, '%Y-%m-%d') AS entry_date,
                       entry_price,
                       DATE_FORMAT(exit_date, '%Y-%m-%d') AS exit_date,
                       exit_price, result, pnl_percent, holding_days, notes
                FROM trades
                WHERE strategy_label = 'gabungan'
                  AND status = 'closed'
                  AND (notes IS NULL OR notes NOT LIKE 'SIMULASI%')
                ORDER BY entry_date ASC, id ASC
                """
            )
            rows = cur.fetchall()
    finally:
        conn.close()

    df = pd.DataFrame(rows)
    df.to_csv(out_path, index=False)
    return df


def apply_price_adjustments(
    df: pd.DataFrame,
    adjustments: list[dict[str, Any]] | None = None,
    write_cache: bool = True,
) -> pd.DataFrame:
    """Apply corporate-action / scale adjustments from price_adjustments.json ONLY to the cache copy."""
    rules = adjustments if adjustments is not None else load_price_adjustments()
    out = df.copy()
    out["volume"] = out["volume"].astype(float)
    for col in ["open", "high", "low", "close"]:
        out[col] = out[col].astype(float)

    for rule in rules:
        tk = str(rule["ticker"]).upper().strip()
        direction = str(rule.get("direction", "divide_before")).lower().strip()
        factor = float(rule.get("factor", 1.0))

        if direction == "drop_before":
            before_date = str(rule["before_date"])
            out = out[~((out["ticker"] == tk) & (out["date"] < before_date))].copy()
        elif direction == "multiply_range":
            start_d = str(rule["start_date"])
            end_d = str(rule["end_date"])
            mask = (out["ticker"] == tk) & (out["date"] >= start_d) & (out["date"] <= end_d)
            for col in ["open", "high", "low", "close"]:
                out.loc[mask, col] = out.loc[mask, col] * factor
            out.loc[mask, "volume"] = out.loc[mask, "volume"] / factor
        else:  # default: divide_before
            before_date = str(rule["before_date"])
            mask = (out["ticker"] == tk) & (out["date"] < before_date)
            for col in ["open", "high", "low", "close"]:
                out.loc[mask, col] = out.loc[mask, col] / factor
            out.loc[mask, "volume"] = out.loc[mask, "volume"] * factor

    out = out.sort_values(["ticker", "date"]).reset_index(drop=True)
    if write_cache:
        CACHE_DIR.mkdir(parents=True, exist_ok=True)
        out.to_csv(CACHE_DIR / "prices_daily.csv", index=False)
    return out


def apply_split_adjustments(df: pd.DataFrame) -> pd.DataFrame:
    return apply_price_adjustments(df, write_cache=True)


def audit_data_quality(df: pd.DataFrame) -> dict[str, Any]:
    """Perform §3.4 & A3 checks across all tickers (including |ret| >= 15% audit)."""
    per_ticker = []
    split_candidates = []
    jumps_ge15 = []

    for tk, grp in df.groupby("ticker", sort=True):
        g = grp.sort_values("date").reset_index(drop=True)
        dt = pd.to_datetime(g["date"])
        day_gaps = dt.diff().dt.days
        gaps_gt5 = int((day_gaps > 5).sum())
        gaps_gt12 = int((day_gaps > 12).sum())

        bad_hl = int((g["high"] < g["low"]).sum())
        close_outside = int(((g["close"] < g["low"]) | (g["close"] > g["high"])).sum())
        vol_zero = int((g["volume"].fillna(0) <= 0).sum())
        price_le0 = int(((g["open"] <= 0) | (g["high"] <= 0) | (g["low"] <= 0) | (g["close"] <= 0)).sum())

        ret = g["close"].pct_change()
        jump_idx_35 = g.index[ret.abs() > 0.35].tolist()
        jump_idx_15 = g.index[ret.abs() >= 0.15].tolist()
        for idx in jump_idx_35:
            prev_c = float(g.loc[idx - 1, "close"])
            curr_c = float(g.loc[idx, "close"])
            curr_o = float(g.loc[idx, "open"])
            ratio = prev_c / curr_c if curr_c > 0 else np.nan
            split_candidates.append(
                {
                    "ticker": tk,
                    "prev_date": g.loc[idx - 1, "date"],
                    "date": g.loc[idx, "date"],
                    "prev_close": prev_c,
                    "open": curr_o,
                    "close": curr_c,
                    "ret_pct": round(float(ret.loc[idx]) * 100.0, 2),
                    "prev_over_curr": round(ratio, 4),
                    "prev_vol": float(g.loc[idx - 1, "volume"]),
                    "vol": float(g.loc[idx, "volume"]),
                }
            )
        for idx in jump_idx_15:
            jumps_ge15.append(
                {
                    "ticker": tk,
                    "date": g.loc[idx, "date"],
                    "ret_pct": round(float(ret.loc[idx]) * 100.0, 2),
                }
            )

        per_ticker.append(
            {
                "ticker": tk,
                "n_days": len(g),
                "min_date": g["date"].iloc[0],
                "max_date": g["date"].iloc[-1],
                "gaps_gt5d": gaps_gt5,
                "gaps_gt12d": gaps_gt12,
                "high_lt_low": bad_hl,
                "close_outside_hl": close_outside,
                "vol_zero": vol_zero,
                "price_le0": price_le0,
                "jumps_gt35pct": len(jump_idx_35),
                "jumps_ge15pct": len(jump_idx_15),
            }
        )

    return {
        "n_tickers": len(per_ticker),
        "n_rows": len(df),
        "min_date": str(df["date"].min()),
        "max_date": str(df["date"].max()),
        "total_high_lt_low": sum(r["high_lt_low"] for r in per_ticker),
        "total_close_outside_hl": sum(r["close_outside_hl"] for r in per_ticker),
        "total_vol_zero": sum(r["vol_zero"] for r in per_ticker),
        "total_price_le0": sum(r["price_le0"] for r in per_ticker),
        "n_split_candidates": len(split_candidates),
        "n_jumps_ge15pct": len(jumps_ge15),
        "split_candidates": split_candidates,
        "per_ticker": per_ticker,
    }


def load_prices(adjusted: bool = True) -> pd.DataFrame:
    path = CACHE_DIR / ("prices_daily.csv" if adjusted else "prices_daily_raw.csv")
    if not path.is_file():
        raw = export_prices_from_db(force=False)
        return apply_split_adjustments(raw) if adjusted else raw
    df = pd.read_csv(path)
    df["date"] = pd.to_datetime(df["date"]).dt.strftime("%Y-%m-%d")
    return df


def load_ihsg() -> pd.DataFrame:
    path = CACHE_DIR / "ihsg_daily.csv"
    if not path.is_file():
        return export_ihsg(force=False)
    df = pd.read_csv(path)
    df["date"] = pd.to_datetime(df["date"]).dt.strftime("%Y-%m-%d")
    return df


def load_cal_trades() -> pd.DataFrame:
    path = CACHE_DIR / "cal_trades.csv"
    if not path.is_file():
        return export_calibration_trades(force=False)
    return pd.read_csv(path)


if __name__ == "__main__":
    OUTPUT_DIR.mkdir(parents=True, exist_ok=True)
    raw = export_prices_from_db(force=True)
    ihsg = export_ihsg(force=True)
    cal = export_calibration_trades(force=True)
    audit_raw = audit_data_quality(raw)

    print(f"Exported prices_daily_raw: {audit_raw['n_rows']} rows, {audit_raw['n_tickers']} tickers ({audit_raw['min_date']}..{audit_raw['max_date']})")
    print(f"Exported ihsg_daily: {len(ihsg)} rows ({ihsg['date'].min()}..{ihsg['date'].max()})")
    print(f"Exported cal_trades: {len(cal)} rows ({cal['entry_date'].min()}..{cal['entry_date'].max()})")
    print(
        f"Raw QA: high<low={audit_raw['total_high_lt_low']}, close_outside_hl={audit_raw['total_close_outside_hl']}, "
        f"vol_zero={audit_raw['total_vol_zero']}, price<=0={audit_raw['total_price_le0']}, "
        f"jumps>35%={audit_raw['n_split_candidates']}, jumps>=15%={audit_raw['n_jumps_ge15pct']}"
    )

    if audit_raw["split_candidates"]:
        print("\n=== JUMP > 35% CANDIDATES (INSPECT FOR SPLITS) ===")
        for sc in audit_raw["split_candidates"]:
            print(
                f"  {sc['ticker']:<5} {sc['prev_date']} -> {sc['date']} | "
                f"{sc['prev_close']:>8.1f} -> open={sc['open']:>8.1f} close={sc['close']:>8.1f} "
                f"({sc['ret_pct']:+7.2f}%, prev/curr={sc['prev_over_curr']:.3f})"
            )

    adj = apply_split_adjustments(raw)
    audit_adj = audit_data_quality(adj)
    print(
        f"\nAdjusted QA ({len(load_price_adjustments())} rules from price_adjustments.json): "
        f"rows={audit_adj['n_rows']}, jumps>35%={audit_adj['n_split_candidates']}, "
        f"jumps>=15%={audit_adj['n_jumps_ge15pct']}"
    )
    (OUTPUT_DIR / "data_quality_audit.json").write_text(json.dumps(audit_adj, indent=2), encoding="utf-8")
    pd.DataFrame(audit_adj["per_ticker"]).to_csv(OUTPUT_DIR / "data_quality_per_ticker.csv", index=False)
