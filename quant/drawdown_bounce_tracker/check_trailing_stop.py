#!/usr/bin/env python3
"""Intraday manual-trailing-stop + day-9/day-10 exit ALERTS (never execution) for open BUMI/DEWA
positions.

User explicitly wants alert-only: "kasi sinyal aja di telegram... nanti saya pasang sendiri
manual trailing stop 4-5% di stockbitnya manual". This script never places or modifies any
order -- it watches each position in open_positions.json and sends Telegram alerts:

  0. PUNCAK BARU -- price sets a new high since entry that's >=5% above the last-notified peak
     (Fase AU). Positive counterpart to the trailing stop below: tells the user the "safe level"
     just moved up, without them having to ask.
  1. TRAILING STOP -- price pulls back >= 2% from the CURRENT peak. Re-triggerable per peak
     (Fase AU) -- previously fired ONCE EVER per position; now resets whenever a new higher peak
     is set, so it can catch a fresh reversal even after an earlier pullback already alerted from
     a lower peak. Mirrors how a real trailing stop trails upward with price.
  1.5 H-1 TARGET WAKTU -- hari bursa ke-9, peringatan awal sebelum target hari ke-10 (Fase AL) --
     supaya ada waktu bersiap, bukan mendadak di hari-H.
  2. TARGET WAKTU  -- when the position reaches 10 trading days, the exit rule that won every
     backtest in Fase AB/AD/AE (fixed 10-day hold beat every overbought-indicator variant).

Alerts 0 and 1 can each fire multiple times over a position's life (once per new peak). Alerts
1.5 and 2 still fire at most once (flags stored back into open_positions.json).

Uses 15-MINUTE bars, not daily closes. Live-verified on the 21-23 Jul 2026 spike: checking every
15 minutes with a 2% threshold would have alerted at 23 Jul 13:30 (peak 196, price 192, +35.8% on
a 30 Jun entry) -- the SAME clock time as the user's real StockBit trailing stop (13:30 @ 189),
just a few points higher because this only sees 15-min bar closes, not continuous tick data like
a real broker order. That's a ~45-minute improvement over the previous hourly/4% version, which
lagged the real stop by ~1.5h (14:00 @ 184).

Tradeoff, stated plainly: 2% is tighter than BUMI/DEWA's daily ATR (~5.8-6.0%), so this WILL fire
on ordinary intraday noise sometimes, not just genuine reversals -- the user chose this explicitly
after seeing the lag-vs-false-alarm tradeoff on real numbers.

Positions live in a local JSON file (not the Laravel Trade Journal / MySQL) so this keeps working
when MySQL is off, matching detect_signal.py's resilience. Manage it from Telegram with /open and
/close (see telegram_commands.py).
"""
from __future__ import annotations

import argparse
import json
import sys
from datetime import date
from pathlib import Path

import pandas as pd
import yfinance as yf

sys.path.insert(0, str(Path(__file__).parent))
from detect_signal import send_telegram_alert  # noqa: E402
from exit_engine import (  # noqa: E402
    PULLBACK_THRESHOLD,
    TARGET_HOLD_DAYS,
    TS_ACTIVATION_BUFFER,
    WARN_HOLD_DAYS,
    evaluate_exit,
    get_pullback_threshold,
)

NEW_HIGH_THRESHOLD = 0.05  # 5% -- Fase AU: new peak counts as a "milestone" worth a PUNCAK BARU
# alert once it's this much above the last-notified peak (or entry price, before the first one).
POSITIONS_PATH = Path(__file__).parent / "open_positions.json"


def load_positions() -> list[dict]:
    if not POSITIONS_PATH.is_file():
        return []
    return json.loads(POSITIONS_PATH.read_text(encoding="utf-8"))


def save_positions(positions: list[dict]) -> None:
    POSITIONS_PATH.write_text(json.dumps(positions, indent=2), encoding="utf-8")


def fetch_15m_since(ticker: str, entry_date: str) -> pd.DataFrame | None:
    """15-minute bars from entry_date onward. yfinance/Yahoo caps 15m history at 60 days -- far
    more than the ~10-20 trading day holding periods this system's exit rules use, so it's never
    a binding constraint for a real open position."""
    df = yf.download(f"{ticker}.JK", period="60d", interval="15m", progress=False, auto_adjust=False)
    if df.empty:
        return None
    df.columns = [c[0] if isinstance(c, tuple) else c for c in df.columns]
    df.index = df.index.tz_convert("Asia/Jakarta")
    df = df[df.index.normalize() >= pd.Timestamp(entry_date, tz="Asia/Jakarta")]
    return df if not df.empty else None


def compute_snapshot(
    ticker: str,
    entry_date: str,
    entry_price: float,
    strategy: str = "GABUNGAN",
) -> dict | None:
    """Read-only: puncak, harga terkini, mundur dari puncak, hari bursa ke berapa -- TIDAK PERNAH
    mengirim alert atau mengubah open_positions.json. Dipakai oleh check_position() di bawah
    (yang bisa kirim alert) dan oleh telegram_commands.py::format_status() (murni tampilan on-
    demand pas user ketik /status, terlepas dari apakah alert otomatis sudah pernah terkirim).

    Fase R2-A: delegasikan evaluasi exit kronologis sepenuhnya ke `exit_engine.evaluate_exit`
    (berhenti di trigger PERTAMA secara kronologis, SL diperiksa sebelum TS dalam bar yang sama,
    harga keluar = harga bar riil termasuk gap-down). Menghapus bug lookahead `best_trig` dan
    pengisian harga nominal."""
    df = fetch_15m_since(ticker, entry_date)
    if df is None:
        return None

    entry_day = pd.Timestamp(entry_date, tz="Asia/Jakarta").normalize()
    after_entry_day = df[df.index.normalize() > entry_day]
    trading_days = int(df.index.normalize().nunique())

    trig = evaluate_exit(
        bars=df,
        entry_date=entry_date,
        entry_price=entry_price,
        strategy=strategy,
        max_hold_days=None,
    )
    if trig is not None:
        return {
            "peak": trig["peak"],
            "peak_ts": trig["peak_ts"],
            "current": trig["exit_price"],
            "current_ts": trig["exit_at"],
            "pullback": trig["pullback_pct"],
            "unrealized_pct": trig["unrealized_pct"],
            "trading_days": trig["trading_days"],
            "exit_trigger": trig,
        }

    if not after_entry_day.empty and float(after_entry_day["High"].max()) > entry_price:
        peak = float(after_entry_day["High"].max())
        peak_ts = after_entry_day["High"].idxmax()
    else:
        peak = entry_price
        entry_day_bars = df[df.index.normalize() == entry_day]
        peak_ts = entry_day_bars.index[-1] if not entry_day_bars.empty else df.index[0]

    current = float(df["Close"].iloc[-1])
    current_ts = df.index[-1]
    pullback = (peak - current) / peak if peak > 0 else 0.0
    unrealized_pct = (current - entry_price) / entry_price

    return {
        "peak": peak,
        "peak_ts": peak_ts,
        "current": current,
        "current_ts": current_ts,
        "pullback": pullback,
        "unrealized_pct": unrealized_pct,
        "trading_days": trading_days,
        "exit_trigger": None,
    }


def _send_alert(message: str, dry_run: bool) -> None:
    if dry_run:
        return
    send_telegram_alert(message)


def own_exit_rule(strategy: str) -> str | None:
    """Strategi yang punya aturan jual sendiri: aturan trailing 2% / SL 3,5% di file ini TIDAK
    berlaku, jadi tidak ada alert dan tidak ada SYNC_ALERT_CLOSE dari sini."""
    name = (strategy or "").strip().upper()
    if name.startswith("POLA_"):
        return "uji maju pola (paper): tahan 20 hari bursa, tanpa stop loss/target"
    if name == "TANDA_MANUAL_MAJU":
        return "tanda manual uji maju: trailing 5%, jadi 2,5% setelah +10% (alert terpisah)"
    return None


def check_position(position: dict, dry_run: bool = False) -> None:
    ticker = position["ticker"]
    entry_date = position["entry_date"]
    entry_price = float(position["entry_price"])
    strategy = position.get("strategy", "GABUNGAN")
    label = f"{ticker} [{strategy}]"

    rule = own_exit_rule(strategy)
    if rule is not None:
        print(f"{label}: entry {entry_price:.0f} ({entry_date}) | {rule} -- aturan 2%/3,5% dilewati.")
        return

    snap = compute_snapshot(ticker, entry_date, entry_price, strategy=strategy)
    if snap is None:
        print(f"{label}: tidak ada data 15 menit sejak {entry_date}, dilewati.")
        return

    peak, peak_ts = snap["peak"], snap["peak_ts"]
    current, current_ts = snap["current"], snap["current_ts"]
    pullback = snap["pullback"]
    unrealized_pct = snap["unrealized_pct"]
    trading_days = snap["trading_days"]
    exit_trigger = snap.get("exit_trigger")

    is_bottom_to_top = strategy.upper() == "BOTTOM_TO_TOP"
    gain_from_entry = (peak - entry_price) / entry_price if entry_price else 0.0
    pullback_thresh = get_pullback_threshold(strategy, entry_price, peak)
    exit_mode = (
        "Lock-2.5%/SL-3%"
        if (is_bottom_to_top and gain_from_entry >= 0.03)
        else ("TS-2%/SL-3%" if is_bottom_to_top else "TS-2%/SL-3.5%")
    )

    trigger_tag = f" | TRIGGER={exit_trigger['result']}@{exit_trigger['exit_price']:.2f}" if exit_trigger else ""
    print(
        f"{label}: entry {entry_price:.0f} ({entry_date}) | puncak {peak:.0f} "
        f"({peak_ts.strftime('%d %b %H:%M')}) | sekarang {current:.0f} "
        f"({current_ts.strftime('%d %b %H:%M')}) | mundur {pullback:.1%} | "
        f"hari bursa ke-{trading_days} | P&L {unrealized_pct:+.1%} | exit={exit_mode}{trigger_tag}"
    )

    # --- Milestone: Puncak Baru (+5% dari milestone sebelumnya) ---
    milestone_base = position.get("milestone_peak") or entry_price
    if peak >= milestone_base * (1 + NEW_HIGH_THRESHOLD):
        gain_from_last = (peak - milestone_base) / milestone_base
        new_stop_level = peak * (1 - pullback_thresh)
        _send_alert(
            f"\U0001F389 <b>PUNCAK BARU: {label}</b>\n\n"
            f"Harga bikin rekor tertinggi baru sejak entry: <b>Rp{peak:.0f}</b> "
            f"({peak_ts.strftime('%d %b %H:%M')}), naik <b>{gain_from_last:+.1%}</b> dari puncak "
            f"sebelumnya (Rp{milestone_base:.0f}).\n\n"
            f"<b>Entry</b>: {entry_date} @ Rp{entry_price:.0f}\n"
            f"<b>P&amp;L saat ini</b>: {unrealized_pct:+.1%}\n\n"
            f"Level trailing stop ikut naik ke sekitar <b>Rp{new_stop_level:.0f}</b> "
            f"({pullback_thresh:.1%} di bawah puncak baru ini). Alert saja -- keputusan tetap "
            f"di kamu.",
            dry_run=dry_run,
        )
        if not dry_run:
            position["milestone_peak"] = peak
        prefix = "[DRY-RUN] " if dry_run else ""
        print(f"  -> {prefix}ALERT PUNCAK BARU terkirim (Rp{peak:.0f}, {gain_from_last:+.1%} dari puncak sebelumnya).")

    # --- Exit Kronologis Pertama dari exit_engine.evaluate_exit ---
    if exit_trigger is not None:
        trig_result = exit_trigger["result"]
        real_exit_price = float(exit_trigger["exit_price"])
        exit_at = exit_trigger["exit_at"]
        trigger_level = float(exit_trigger["trigger_level"])

        if trig_result == "trailing_stop":
            alerted_at_peak = position.get("alerted_pullback_at_peak") or 0
            if peak > alerted_at_peak:
                if is_bottom_to_top:
                    title = "KUNCI PROFIT (MUNDUR 2.5% DARI PUNCAK)" if gain_from_entry >= 0.03 else "TRAILING STOP"
                    msg_header = f"💰 <b>{title}: {label}</b>"
                else:
                    msg_header = f"\U0001F534 <b>TRAILING STOP: {label}</b>"

                _send_alert(
                    f"{msg_header}\n\n"
                    f"Harga mundur <b>{pullback:.1%}</b> dari puncak sejak entry.\n\n"
                    f"<b>Entry</b>: {entry_date} @ Rp{entry_price:.0f}\n"
                    f"<b>Puncak</b>: {peak_ts.strftime('%d %b %H:%M')} @ Rp{peak:.0f}\n"
                    f"<b>Level TS</b>: Rp{trigger_level:.2f}\n"
                    f"<b>Harga keluar riil</b>: Rp{real_exit_price:.2f} ({exit_at.strftime('%d %b %H:%M')})\n"
                    f"<b>P&amp;L</b>: {unrealized_pct:+.1%} dari entry\n\n"
                    f"Posisi otomatis ditutup di Trade Journal pada harga keluar riil bar 15 menit.",
                    dry_run=dry_run,
                )
                if not dry_run:
                    position["alerted_pullback_pct"] = pullback
                    position["alerted_pullback_at_peak"] = peak
                prefix = "[DRY-RUN] " if dry_run else ""
                print(
                    f"  -> {prefix}ALERT TRAILING STOP terkirim ({pullback:.1%}, puncak Rp{peak:.0f}, "
                    f"level TS Rp{trigger_level:.2f}, harga keluar riil: Rp{real_exit_price:.2f})."
                )
                print(
                    f"SYNC_ALERT_CLOSE|{ticker}|{real_exit_price:.2f}|{exit_at.strftime('%Y-%m-%d %H:%M')}"
                    f"|trailing_stop|{strategy}|{entry_date}"
                )

        elif trig_result == "stop_loss":
            if is_bottom_to_top and not position.get("alerted_sl"):
                _send_alert(
                    f"\U0001F6A8 <b>CUT LOSS (STOP LOSS 3%): {label}</b>\n\n"
                    f"Harga menyentuh batas risiko stop loss 3.0%: <b>Rp{real_exit_price:.2f}</b> "
                    f"(Level SL: Rp{trigger_level:.2f}).\n\n"
                    f"<b>Entry</b>: {entry_date} @ Rp{entry_price:.0f}\n"
                    f"<b>Harga keluar riil</b>: Rp{real_exit_price:.2f} ({exit_at.strftime('%d %b %H:%M')})\n"
                    f"<b>Kerugian Saat Ini</b>: {unrealized_pct:+.1%}\n\n"
                    f"⚠️ Segera pastikan order Auto Cut Loss di broker tereksekusi untuk mencegah kerugian lebih dalam (anti-minus 5%)!",
                    dry_run=dry_run,
                )
                if not dry_run:
                    position["alerted_sl"] = True
                prefix = "[DRY-RUN] " if dry_run else ""
                print(
                    f"  -> {prefix}ALERT CUT LOSS 3% terkirim (harga keluar riil: Rp{real_exit_price:.2f} "
                    f"<= SL Rp{trigger_level:.2f})."
                )
                print(
                    f"SYNC_ALERT_CLOSE|{ticker}|{real_exit_price:.2f}|{exit_at.strftime('%Y-%m-%d %H:%M')}"
                    f"|stop_loss|{strategy}|{entry_date}"
                )
            elif strategy.upper() in ("GABUNGAN", "MOMENTUM", "BOTTOM_REBOUND") and not position.get("alerted_sl_initial"):
                _send_alert(
                    f"\U0001F6A8 <b>PERINGATAN CUT LOSS (STOP LOSS -3.5%): {label}</b>\n\n"
                    f"Harga menyentuh batas risiko stop loss -3.5%: <b>Rp{real_exit_price:.2f}</b> "
                    f"(Level SL: Rp{trigger_level:.2f}).\n\n"
                    f"<b>Entry</b>: {entry_date} @ Rp{entry_price:.0f}\n"
                    f"<b>Harga keluar riil</b>: Rp{real_exit_price:.2f} ({exit_at.strftime('%d %b %H:%M')})\n"
                    f"<b>Kerugian Saat Ini</b>: {unrealized_pct:+.1%}\n\n"
                    f"⚠️ Batas toleransi risiko teruji optimal (-3.5%) telah tercapai. "
                    f"Disiplin eksekusi Cut Loss di broker/StockBit untuk membatasi kerugian dan melindungi modal!",
                    dry_run=dry_run,
                )
                if not dry_run:
                    position["alerted_sl_initial"] = True
                prefix = "[DRY-RUN] " if dry_run else ""
                print(
                    f"  -> {prefix}ALERT CUT LOSS -3.5% terkirim (harga keluar riil: Rp{real_exit_price:.2f} "
                    f"<= SL Rp{trigger_level:.2f})."
                )
                print(
                    f"SYNC_ALERT_CLOSE|{ticker}|{real_exit_price:.2f}|{exit_at.strftime('%Y-%m-%d %H:%M')}"
                    f"|stop_loss|{strategy}|{entry_date}"
                )

    uses_time_target = strategy.upper() in ("GABUNGAN", "MOMENTUM")

    # --- Alert 1.5: H-1 warning (day 9), before the day-10 target below ---
    if uses_time_target and WARN_HOLD_DAYS <= trading_days < TARGET_HOLD_DAYS and position.get("alerted_day9") is None:
        _send_alert(
            f"\U0001F7E1 <b>H-1 TARGET WAKTU: {label}</b>\n\n"
            f"Posisi sudah <b>{trading_days} hari bursa</b> sejak entry -- besok (hari bursa "
            f"berikutnya) kena target waktu {TARGET_HOLD_DAYS} hari.\n\n"
            f"<b>Entry</b>: {entry_date} @ Rp{entry_price:.0f}\n"
            f"<b>Sekarang</b>: Rp{current:.0f} ({unrealized_pct:+.1%})\n\n"
            f"Peringatan awal supaya ada waktu bersiap, bukan mendadak di hari-H. Alert saja -- "
            f"keputusan tetap di kamu.",
            dry_run=dry_run,
        )
        if not dry_run:
            position["alerted_day9"] = trading_days
        prefix = "[DRY-RUN] " if dry_run else ""
        print(f"  -> {prefix}ALERT H-1 TARGET WAKTU terkirim (hari ke-{trading_days}).")

    # --- Alert 2: 10-trading-day target ---
    if uses_time_target and trading_days >= TARGET_HOLD_DAYS and position.get("alerted_day10") is None:
        _send_alert(
            f"\U0001F7E0 <b>TARGET WAKTU {TARGET_HOLD_DAYS} HARI: {label}</b>\n\n"
            f"Posisi sudah <b>{trading_days} hari bursa</b> sejak entry.\n\n"
            f"<b>Entry</b>: {entry_date} @ Rp{entry_price:.0f}\n"
            f"<b>Sekarang</b>: Rp{current:.0f} ({unrealized_pct:+.1%})\n\n"
            f"Aturan hasil backtest (Fase AB/AD/AE): keluar di {TARGET_HOLD_DAYS} hari bursa "
            f"mengalahkan semua varian exit indikator overbought yang diuji.\n\n"
            f"Alert saja -- keputusan tetap di kamu.",
            dry_run=dry_run,
        )
        if not dry_run:
            position["alerted_day10"] = trading_days
        prefix = "[DRY-RUN] " if dry_run else ""
        print(f"  -> {prefix}ALERT TARGET WAKTU terkirim (hari ke-{trading_days}).")


def main(argv: list[str] | None = None) -> None:
    parser = argparse.ArgumentParser(description="Monitor trailing-stop & hard stop-loss alerts.")
    parser.add_argument(
        "--dry-run",
        action="store_true",
        help="Evaluate open positions without sending Telegram alerts or modifying open_positions.json.",
    )
    args = parser.parse_args(argv)

    positions = load_positions()
    if not positions:
        print("Tidak ada posisi terpantau (open_positions.json kosong).")
        return

    for position in positions:
        check_position(position, dry_run=args.dry_run)

    if not args.dry_run:
        save_positions(positions)


if __name__ == "__main__":
    main()
