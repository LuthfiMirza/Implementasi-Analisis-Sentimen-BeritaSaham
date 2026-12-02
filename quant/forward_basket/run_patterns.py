#!/usr/bin/env python3
"""Paper forward test pola A (jenuh jual) & B (hijau kuat).

Protokol terkunci: docs/research/FORWARD_PATTERNS_PROTOCOL.md. PAPER saja.

Setiap run: hitung ulang secara deterministik semua sinyal sejak 1 Des 2026 dari harga terbaru,
bentuk trade (entry close besok, exit close hari ke-20 setelah entry), tulis
output/forward_patterns/latest.json, dan tambahkan baris log untuk setiap trade yang statusnya baru
(sinyal/terbuka/tertutup) ke storage/app/forward_patterns/log.jsonl (append-only).
"""
from __future__ import annotations

import argparse
import json
import sys
from datetime import datetime, timezone
from pathlib import Path

import numpy as np
import pandas as pd

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(Path(__file__).resolve().parent))
from run_forward import ensure_data_final, load_ihsg_fresh, load_prices_fresh  # noqa: E402

START_SIGNAL = pd.Timestamp("2026-12-01")
LIQ_MIN = 30e9
HOLD = 20
COOLDOWN = 5
FEE = 0.008
PAPER_RP = 10_000_000
LOG = ROOT / "storage" / "app" / "forward_patterns" / "log.jsonl"
LATEST = ROOT / "output" / "forward_patterns" / "latest.json"
PATTERNS = {"A": "pola_jenuh_jual", "B": "pola_hijau_kuat"}


def features(g: pd.DataFrame) -> pd.DataFrame:
    g = g.sort_values("date").reset_index(drop=True)
    c = g["close"]
    d = c.diff()
    gain = d.clip(lower=0).ewm(alpha=1 / 14, adjust=False).mean()
    loss = (-d.clip(upper=0)).ewm(alpha=1 / 14, adjust=False).mean()
    g["rsi"] = 100 - 100 / (1 + gain / loss)
    g["ma20"] = c.rolling(20).mean()
    g["ret"] = c.pct_change()
    g["volx"] = g["volume"] / g["volume"].shift(1).rolling(20).mean()
    g["liq"] = (c * g["volume"]).shift(1).rolling(20).mean()
    ok = (g["liq"] >= LIQ_MIN) & (g.index >= 60)
    g["A"] = ok & (g["rsi"] <= 31) & (c <= g["ma20"] * 0.86)
    g["B"] = ok & (g["ret"] >= 0.05) & (g["volx"] >= 1.1) & (c >= g["ma20"])
    return g


def build_trades(px: pd.DataFrame, trend: pd.Series, last_date: pd.Timestamp) -> list[dict]:
    trades = []
    for t, g in px.groupby("ticker"):
        if len(g) < 80:
            continue
        g = features(g[g["date"] <= last_date])
        for pat in PATTERNS:
            last_i = -99
            for i in np.where(g[pat].to_numpy())[0]:
                if g.at[i, "date"] < START_SIGNAL or i - last_i < COOLDOWN:
                    continue
                last_i = i
                tr = {
                    "pattern": pat, "strategy_label": PATTERNS[pat], "ticker": t,
                    "signal_date": str(g.at[i, "date"].date()),
                    "signal_close": float(g.at[i, "close"]),
                    "rsi": round(float(g.at[i, "rsi"]), 1), "ret_pct": round(float(g.at[i, "ret"]) * 100, 2),
                    "vol_x": round(float(g.at[i, "volx"]), 2) if pd.notna(g.at[i, "volx"]) else None,
                    "ihsg_trend_on": bool(trend.asof(g.at[i, "date"])) if len(trend) else None,
                    "status": "signal", "entry_date": None, "entry_price": None,
                    "exit_date": None, "exit_price": None, "net_pct": None,
                }
                if i + 1 < len(g):
                    tr.update(status="open", entry_date=str(g.at[i + 1, "date"].date()), entry_price=float(g.at[i + 1, "close"]))
                    tr["shares"] = int(PAPER_RP // tr["entry_price"] // 100 * 100) or 100
                    if i + 1 + HOLD < len(g):
                        xp = float(g.at[i + 1 + HOLD, "close"])
                        tr.update(status="closed", exit_date=str(g.at[i + 1 + HOLD, "date"].date()), exit_price=xp,
                                  net_pct=round((xp / tr["entry_price"] - 1 - FEE) * 100, 3))
                    else:
                        lp = float(g["close"].iat[-1])
                        tr["mark_price"] = lp
                        tr["mark_pct"] = round((lp / tr["entry_price"] - 1) * 100, 3)
                        tr["days_held"] = int(len(g) - 1 - (i + 1))
                trades.append(tr)
    return sorted(trades, key=lambda x: (x["signal_date"], x["pattern"], x["ticker"]))


def main(dry_run: bool = False, allow_stale: bool = False) -> dict:
    px = load_prices_fresh()
    ihsg = load_ihsg_fresh()
    ensure_data_final(px, ihsg, allow_stale)
    last = min(px["date"].max(), ihsg["date"].max())
    now_wib = pd.Timestamp.now(tz="Asia/Jakarta")
    if last.normalize() == now_wib.normalize().tz_localize(None) and now_wib.hour * 60 + now_wib.minute < 16 * 60 + 30:
        last = px.loc[px["date"] < last, "date"].max()  # harga hari ini belum final
    ih = ihsg.set_index("date")["close"]
    trend = (ih.rolling(50).mean() > ih.rolling(200).mean())
    trades = build_trades(px, trend, last)

    logged = set()
    if LOG.exists():
        for line in LOG.read_text().splitlines():
            try:
                r = json.loads(line)
                logged.add((r["pattern"], r["ticker"], r["signal_date"], r["status"]))
            except Exception:
                pass
    stamp = datetime.now(timezone.utc).isoformat()
    new = [json.dumps({**t, "data_date": str(last.date()), "logged_at": stamp}) for t in trades
           if (t["pattern"], t["ticker"], t["signal_date"], t["status"]) not in logged]
    out = {"generated_at": stamp, "data_date": str(last.date()), "ihsg_trend_on": bool(trend.asof(last)), "trades": trades}
    if not dry_run:
        LATEST.parent.mkdir(parents=True, exist_ok=True)
        LATEST.write_text(json.dumps(out, indent=2, default=str))
        if new:
            LOG.parent.mkdir(parents=True, exist_ok=True)
            with LOG.open("a") as f:
                f.write("\n".join(new) + "\n")
    out["log_lines_added"] = 0 if dry_run else len(new)
    return out


if __name__ == "__main__":
    ap = argparse.ArgumentParser()
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--allow-stale", action="store_true", help="lewati pengecekan bar final (hanya untuk run manual)")
    a = ap.parse_args()
    r = main(a.dry_run, a.allow_stale)
    print(f"[POLA] data s/d {r['data_date']} | filter tren IHSG {'ON' if r['ihsg_trend_on'] else 'OFF'} | {len(r['trades'])} trade")
    for t in r["trades"]:
        extra = (f"net {t['net_pct']:+.2f}%" if t["status"] == "closed"
                 else (f"berjalan {t.get('mark_pct', 0):+.2f}% hari ke-{t.get('days_held', 0)}" if t["status"] == "open" else "beli di close besok"))
        print(f"    {t['pattern']} {t['ticker']:5s} sinyal {t['signal_date']} (RSI {t['rsi']}, {t['ret_pct']:+.1f}%) -> {t['status']} {extra}")
    print("baris log pola ditambah:", r["log_lines_added"])
