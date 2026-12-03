#!/usr/bin/env python3
"""Paper forward test "B-S8": Pola B dengan stop 8% (close), tahan maksimal 20 hari.

Protokol terkunci: docs/research/FORWARD_PATTERN_B_STOP_PROTOCOL.md. PAPER saja.

Sinyal diambil dari run_patterns.build_trades (sama persis dengan uji Pola B), hanya hari sinyal >= 4 Des 2026.
Tiap trade B-S8 membawa hasil pembandingnya (Pola B tanpa stop, `base_*`). Hasil dihitung ulang tiap run;
baris baru ditambahkan ke storage/app/forward_patterns_stop/log.jsonl (append-only).
"""
from __future__ import annotations

import argparse
import json
import sys
from datetime import datetime, timezone
from pathlib import Path

import pandas as pd

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(Path(__file__).resolve().parent))
from run_forward import ensure_data_final, load_ihsg_fresh, load_prices_fresh  # noqa: E402
from run_patterns import FEE, HOLD, build_trades  # noqa: E402

START_SIGNAL = "2026-12-04"
STOP = 0.08
LOG = ROOT / "storage" / "app" / "forward_patterns_stop" / "log.jsonl"
LATEST = ROOT / "output" / "forward_patterns_stop" / "latest.json"


def apply_stop(base: dict, g: pd.DataFrame) -> dict:
    """g: harga satu saham (date, close) urut tanggal, sudah dipotong di tanggal data."""
    tr = {k: base[k] for k in ["ticker", "signal_date", "signal_close", "rsi", "ret_pct", "vol_x", "ihsg_trend_on",
                               "entry_date", "entry_price"]}
    tr = {"pattern": "B-S8", **tr, "status": "signal", "exit_date": None, "exit_price": None, "exit_reason": None,
          "net_pct": None, "base_status": base["status"], "base_net_pct": base["net_pct"]}
    if base["entry_date"] is None:
        return tr
    g = g.reset_index(drop=True)
    e = int(g.index[g["date"] == pd.Timestamp(base["entry_date"])][0])
    entry = float(g.at[e, "close"])
    level = entry * (1 - STOP)
    tr["status"] = "open"
    for d in range(e + 1, len(g)):
        close = float(g.at[d, "close"])
        reason = "stop" if close <= level else ("time" if d - e >= HOLD else None)
        if reason:
            tr.update(status="closed", exit_date=str(g.at[d, "date"].date()), exit_price=close, exit_reason=reason,
                      net_pct=round((close / entry - 1 - FEE) * 100, 3))
            return tr
    tr["mark_price"] = float(g["close"].iat[-1])
    tr["mark_pct"] = round((tr["mark_price"] / entry - 1) * 100, 3)
    tr["days_held"] = len(g) - 1 - e
    return tr


def build_stop_trades(px: pd.DataFrame, trend: pd.Series, last_date: pd.Timestamp) -> list[dict]:
    base = [t for t in build_trades(px, trend, last_date)
            if t["pattern"] == "B" and t["signal_date"] >= START_SIGNAL]
    px = px[px["date"] <= last_date]
    frames = {t: g.sort_values("date") for t, g in px.groupby("ticker")}
    return [apply_stop(t, frames[t["ticker"]]) for t in base]


def summarize(trades: list[dict]) -> dict:
    """Hanya pasangan yang sudah selesai di kedua cara jual (stop selesai lebih cepat dan condong rugi)."""
    pairs = [t for t in trades if t["status"] == "closed" and t["base_status"] == "closed"]
    out = {"pairs": len(pairs), "target_pairs": 40, "avg_stop_pct": None, "avg_no_stop_pct": None}
    if pairs:
        out["avg_stop_pct"] = round(sum(t["net_pct"] for t in pairs) / len(pairs), 3)
        out["avg_no_stop_pct"] = round(sum(t["base_net_pct"] for t in pairs) / len(pairs), 3)
    return out


def append_log(trades: list[dict], data_date: str, stamp: str, log: Path) -> int:
    """Satu baris per trade per perubahan status (status sendiri atau status pembanding)."""
    logged = set()
    if log.exists():
        for line in log.read_text().splitlines():
            try:
                r = json.loads(line)
                logged.add((r["ticker"], r["signal_date"], r["status"], r["base_status"]))
            except (ValueError, KeyError):
                pass
    new = [json.dumps({**t, "data_date": data_date, "logged_at": stamp}) for t in trades
           if (t["ticker"], t["signal_date"], t["status"], t["base_status"]) not in logged]
    if new:
        log.parent.mkdir(parents=True, exist_ok=True)
        with log.open("a") as f:
            f.write("\n".join(new) + "\n")
    return len(new)


def main(dry_run: bool = False, allow_stale: bool = False) -> dict:
    px = load_prices_fresh()
    ihsg = load_ihsg_fresh()
    ensure_data_final(px, ihsg, allow_stale)
    last = min(px["date"].max(), ihsg["date"].max())
    now_wib = pd.Timestamp.now(tz="Asia/Jakarta")
    if last.normalize() == now_wib.normalize().tz_localize(None) and now_wib.hour * 60 + now_wib.minute < 16 * 60 + 30:
        last = px.loc[px["date"] < last, "date"].max()  # harga hari ini belum final
    ih = ihsg.set_index("date")["close"]
    trend = ih.rolling(50).mean() > ih.rolling(200).mean()
    trades = build_stop_trades(px, trend, last)

    stamp = datetime.now(timezone.utc).isoformat()
    out = {"generated_at": stamp, "data_date": str(last.date()), "start_signal": START_SIGNAL,
           "summary": summarize(trades), "trades": trades}
    added = 0
    if not dry_run:
        LATEST.parent.mkdir(parents=True, exist_ok=True)
        LATEST.write_text(json.dumps(out, indent=2, default=str))
        added = append_log(trades, out["data_date"], stamp, LOG)
    out["log_lines_added"] = added
    return out


if __name__ == "__main__":
    ap = argparse.ArgumentParser()
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--allow-stale", action="store_true", help="lewati pengecekan bar final (hanya untuk run manual)")
    a = ap.parse_args()
    r = main(a.dry_run, a.allow_stale)
    s = r["summary"]
    print(f"[POLA B-S8] data s/d {r['data_date']} | {len(r['trades'])} trade sejak {START_SIGNAL} | "
          f"pasangan selesai {s['pairs']}/{s['target_pairs']}"
          + (f" | stop {s['avg_stop_pct']:+.2f}% vs tanpa stop {s['avg_no_stop_pct']:+.2f}%" if s["pairs"] else ""))
    print("baris log B-S8 ditambah:", r["log_lines_added"])
