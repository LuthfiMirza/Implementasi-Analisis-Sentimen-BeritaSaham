#!/usr/bin/env python3
"""JSON stdin/stdout bridge for `php artisan trades:restate-honest-pnl` (Fase R2-B).

Invokes the exact `exit_engine.evaluate_exit` function used by live monitoring so exit
logic is NEVER duplicated in PHP.

Input JSON (stdin):
{
  "fee_pct": 0.8,
  "max_hold_days": 10,
  "bars_by_ticker": {
    "BRPT": [["2026-10-19 09:00:00", 1130.0, 1130.0, 1130.0, 1130.0], ...]
  },
  "trades": [
    {
      "id": 759,
      "ticker": "BRPT",
      "strategy": "gabungan",
      "entry_date": "2026-10-19",
      "entry_price": 1195.0,
      "old_result": "trailing_stop",
      "old_pnl_percent": 23.83
    }
  ]
}

Output JSON (stdout):
{
  "results": [
    {
      "id": 759,
      "honest_exit_price": 1185.0,
      "honest_exit_at": "2026-10-20 09:00:00",
      "honest_result": "trailing_stop",
      "honest_pnl_percent": -0.837,
      "honest_pnl_percent_net": -1.637,
      "honest_fee_pct": 0.8,
      "honest_method": "exit_engine_v1_15m",
      "honest_note": "lama TS +23.8%, jujur TS -0.8% (net -1.6%)"
    }
  ]
}
"""
from __future__ import annotations

import json
import sys
from pathlib import Path
from typing import Any

import pandas as pd

sys.path.insert(0, str(Path(__file__).parent))
from exit_engine import evaluate_exit  # noqa: E402

SHORT_RESULT = {
    "stop_loss": "SL",
    "trailing_stop": "TS",
    "trailing_stop_1pct": "TS1%",
    "trailing_stop_1_5pct": "TS1.5%",
    "time_target": "Time10d",
    "hit_target_1": "TP1",
    "hit_target_2": "TP2",
    "manual_close": "Manual",
    "end_of_window": "EOW",
}


def _short_res(name: str | None) -> str:
    if not name:
        return "?"
    return SHORT_RESULT.get(str(name).lower(), str(name))


def _build_df(rows: list[list[Any]]) -> pd.DataFrame:
    if not rows:
        return pd.DataFrame(columns=["Open", "High", "Low", "Close"])
    idx = pd.DatetimeIndex([pd.Timestamp(r[0], tz="Asia/Jakarta") for r in rows])
    df = pd.DataFrame(
        {
            "Open": [float(r[1]) for r in rows],
            "High": [float(r[2]) for r in rows],
            "Low": [float(r[3]) for r in rows],
            "Close": [float(r[4]) for r in rows],
        },
        index=idx,
    )
    return df.sort_index()


def restate_batch(payload: dict[str, Any]) -> dict[str, Any]:
    fee_pct = float(payload.get("fee_pct", 0.8))
    max_hold_days = payload.get("max_hold_days", 10)
    if max_hold_days is not None:
        max_hold_days = int(max_hold_days)

    bars_raw = payload.get("bars_by_ticker", {})
    dfs: dict[str, pd.DataFrame] = {}
    min_dates: dict[str, pd.Timestamp] = {}
    for tk, rows in bars_raw.items():
        df = _build_df(rows)
        dfs[tk.upper()] = df
        if not df.empty:
            min_dates[tk.upper()] = df.index.normalize().min()

    results: list[dict[str, Any]] = []
    for item in payload.get("trades", []):
        tid = item["id"]
        ticker = str(item["ticker"]).upper().strip()
        strategy = str(item.get("strategy") or "gabungan").upper().strip()
        entry_date_str = str(item["entry_date"])[:10]
        entry_price = float(item["entry_price"])
        old_result = item.get("old_result")
        old_pnl = item.get("old_pnl_percent")
        old_pnl_val = float(old_pnl) if old_pnl is not None else None

        df = dfs.get(ticker)
        entry_day = pd.Timestamp(entry_date_str, tz="Asia/Jakarta").normalize()

        # Require actual 15m bar coverage starting on or before entry_date AND bars strictly after entry_date.
        if (
            df is None
            or df.empty
            or ticker not in min_dates
            or min_dates[ticker] > entry_day
        ):
            results.append({
                "id": tid,
                "honest_exit_price": None,
                "honest_exit_at": None,
                "honest_result": None,
                "honest_pnl_percent": None,
                "honest_pnl_percent_net": None,
                "honest_fee_pct": None,
                "honest_method": "no_15m_data",
                "honest_note": "Bar 15m tidak tersedia sejak tanggal entry",
            })
            continue

        after_entry = df[df.index.normalize() > entry_day]
        if after_entry.empty:
            results.append({
                "id": tid,
                "honest_exit_price": None,
                "honest_exit_at": None,
                "honest_result": None,
                "honest_pnl_percent": None,
                "honest_pnl_percent_net": None,
                "honest_fee_pct": None,
                "honest_method": "no_15m_data",
                "honest_note": "Belum ada bar 15m sesudah tanggal entry",
            })
            continue

        # Corporate-action / split scale guard: if entry-day 15m close differs > 15% from recorded
        # entry_price (e.g. Yahoo adjusted entry_price vs unadjusted intraday_prices around ex-date),
        # never fabricate phantom return from mismatched price scales.
        entry_day_bars = df[df.index.normalize() == entry_day]
        if not entry_day_bars.empty and entry_price > 0:
            entry_bar_close = float(entry_day_bars["Close"].iloc[-1])
            scale_diff = abs(entry_bar_close / entry_price - 1.0)
            if scale_diff > 0.15:
                results.append({
                    "id": tid,
                    "honest_exit_price": None,
                    "honest_exit_at": None,
                    "honest_result": None,
                    "honest_pnl_percent": None,
                    "honest_pnl_percent_net": None,
                    "honest_fee_pct": None,
                    "honest_method": "price_scale_mismatch",
                    "honest_note": (
                        f"Skala harga entry (Rp{entry_price:.2f}) vs bar 15m hari entry "
                        f"(Rp{entry_bar_close:.2f}) beda {scale_diff * 100:.1f}% (aksi korporasi)"
                    ),
                })
                continue

        trig = evaluate_exit(
            bars=df,
            entry_date=entry_date_str,
            entry_price=entry_price,
            strategy=strategy,
            max_hold_days=max_hold_days,
        )

        if trig is None:
            # No SL/TS/time_target within remaining bars (e.g., recent entry before max_hold_days elapsed).
            last_ts = after_entry.index[-1]
            exit_price = float(after_entry["Close"].iloc[-1])
            honest_result = "end_of_window"
            exit_at_str = last_ts.strftime("%Y-%m-%d %H:%M:%S")
        else:
            exit_price = float(trig["exit_price"])
            honest_result = str(trig["result"])
            exit_at_str = trig["exit_at"].strftime("%Y-%m-%d %H:%M:%S")

        gross_pct = round(((exit_price / entry_price) - 1.0) * 100.0, 3) if entry_price > 0 else 0.0
        net_pct = round(gross_pct - fee_pct, 3)

        note: str | None = None
        if old_pnl_val is not None:
            old_win = old_pnl_val > 0
            honest_win_gross = gross_pct > 0
            honest_win_net = net_pct > 0
            if (old_win != honest_win_gross) or (old_win != honest_win_net):
                note = (
                    f"lama {_short_res(old_result)} {old_pnl_val:+.1f}%, "
                    f"jujur {_short_res(honest_result)} {gross_pct:+.1f}% (net {net_pct:+.1f}%)"
                )
            elif abs(gross_pct - old_pnl_val) >= 1.5:
                note = (
                    f"selisih {gross_pct - old_pnl_val:+.1f}pp: "
                    f"lama {_short_res(old_result)} {old_pnl_val:+.1f}%, "
                    f"jujur {_short_res(honest_result)} {gross_pct:+.1f}%"
                )

        if note is not None and len(note) > 255:
            note = note[:252] + "..."

        results.append({
            "id": tid,
            "honest_exit_price": round(exit_price, 2),
            "honest_exit_at": exit_at_str,
            "honest_result": honest_result,
            "honest_pnl_percent": gross_pct,
            "honest_pnl_percent_net": net_pct,
            "honest_fee_pct": round(fee_pct, 3),
            "honest_method": "exit_engine_v1_15m",
            "honest_note": note,
        })

    return {"results": results}


def main() -> None:
    raw = sys.stdin.read()
    if not raw.strip():
        print(json.dumps({"results": []}))
        return
    payload = json.loads(raw)
    out = restate_batch(payload)
    print(json.dumps(out))


if __name__ == "__main__":
    main()
