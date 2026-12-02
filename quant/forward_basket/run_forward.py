#!/usr/bin/env python3
"""Paper forward test keranjang momentum (FWD-R6 & FWD-R6A).

Protokol terkunci: docs/research/FORWARD_BASKET_PROTOCOL.md. PAPER saja: tidak menulis ke tabel
`trades`, tidak mengirim order, tidak mengirim Telegram.

Setiap run:
1. Ambil harga segar dari MySQL (`stock_prices`, yahoo_history_incremental) + `price_adjustments.json`,
   dan IHSG (data/stocks/IHSG.csv + yfinance ^JKSE). Cache ditulis di folder sendiri, tidak menyentuh
   cache riset R1/R5.
2. Simulasikan dari keputusan pertama (30 Nov 2026) sampai data terakhir dengan
   `basket_risk.simulate` (mereproduksi R6 persis).
3. Tulis output/forward_basket/latest.json dan tambahkan baris ke storage/app/forward_basket/log.jsonl
   (append-only: tanggal yang sudah tercatat tidak ditimpa).
"""
from __future__ import annotations

import argparse
import json
import sys
from datetime import datetime, timezone
from pathlib import Path

import pandas as pd

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "quant" / "research_r5"))
sys.path.insert(0, str(ROOT / "quant" / "research_r1"))
import basket_risk as BR  # noqa: E402
import load_data as L  # noqa: E402
from trend_market import add_market_indicators  # noqa: E402
from trend_stocks import indicators  # noqa: E402

START = "2026-11-30"          # keputusan pertama (close), eksekusi 1 Des 2026
LIQ_MIN = 30e9
PORTFOLIOS = {"FWD-R6": set(), "FWD-R6A": {"A"}}
CACHE = ROOT / "quant" / "forward_basket" / "cache"
LOG = ROOT / "storage" / "app" / "forward_basket" / "log.jsonl"
LATEST = ROOT / "output" / "forward_basket" / "latest.json"


def load_prices_fresh() -> pd.DataFrame:
    conn = L.get_conn()
    try:
        with conn.cursor() as cur:
            cur.execute("""SELECT s.code ticker, DATE_FORMAT(sp.price_date,'%Y-%m-%d') date, sp.open, sp.high, sp.low,
                                  sp.close, sp.volume
                           FROM stock_prices sp JOIN stocks s ON s.id = sp.stock_id
                           WHERE sp.source = 'yahoo_history_incremental'""")
            df = pd.DataFrame(cur.fetchall())
    finally:
        conn.close()
    for c in ["open", "high", "low", "close", "volume"]:
        df[c] = pd.to_numeric(df[c], errors="coerce")
    df = df.drop_duplicates(["ticker", "date"], keep="last").sort_values(["ticker", "date"])
    df = L.apply_price_adjustments(df, write_cache=False)  # JANGAN menulis cache riset R1
    df["date"] = pd.to_datetime(df["date"])
    return df


def load_ihsg_fresh() -> pd.DataFrame:
    import yfinance as yf

    static = pd.read_csv(ROOT / "data" / "stocks" / "IHSG.csv").rename(
        columns={"Date": "date", "Open": "open", "High": "high", "Low": "low", "Close": "close", "Volume": "volume"})
    static = static[["date", "open", "high", "low", "close", "volume"]]
    end = (pd.Timestamp.today() + pd.Timedelta(days=2)).strftime("%Y-%m-%d")
    y = yf.download("^JKSE", start="2026-06-01", end=end, progress=False, auto_adjust=False)
    frames = [static]
    if not y.empty:
        y.columns = [c[0] if isinstance(c, tuple) else c for c in y.columns]
        y = y.reset_index().rename(columns={"Date": "date", "Open": "open", "High": "high", "Low": "low",
                                            "Close": "close", "Volume": "volume"})
        frames.append(y[["date", "open", "high", "low", "close", "volume"]])
    elif (CACHE / "ihsg.csv").exists():
        frames.append(pd.read_csv(CACHE / "ihsg.csv"))
    df = pd.concat(frames, ignore_index=True)
    df["date"] = pd.to_datetime(df["date"])
    for c in ["open", "high", "low", "close", "volume"]:
        df[c] = pd.to_numeric(df[c], errors="coerce")
    df = df.dropna(subset=["close"]).drop_duplicates("date", keep="last").sort_values("date").reset_index(drop=True)
    CACHE.mkdir(parents=True, exist_ok=True)
    df.to_csv(CACHE / "ihsg.csv", index=False)
    return df


NOT_FINAL_EXIT = 3          # kode keluar: bar harian hari ini belum final (command PHP akan mencoba lagi)
FINAL_AFTER_MIN = 16 * 60 + 30   # 16:30 WIB: setelah ini bar hari ini WAJIB sudah ada & final
MIN_COVERAGE = 0.8          # minimal 80% saham yang punya bar di hari sebelumnya harus sudah punya bar hari ini


def expected_data_date(now: pd.Timestamp | None = None) -> pd.Timestamp | None:
    """Tanggal bar yang WAJIB sudah final saat ini: hari ini bila hari kerja & sudah lewat 16:30 WIB, selain itu None."""
    now = now if now is not None else pd.Timestamp.now(tz="Asia/Jakarta")
    if now.weekday() < 5 and now.hour * 60 + now.minute >= FINAL_AFTER_MIN:
        return now.normalize().tz_localize(None)
    return None


def check_data_final(px: pd.DataFrame, ihsg: pd.DataFrame, now: pd.Timestamp | None = None) -> str | None:
    """Pesan masalah bila data hari ini belum final, None bila aman. Hanya diterapkan setelah 16:30 WIB hari kerja.

    Pengaman: mencegah run setelah 16:30 yang diam-diam memakai data hari sebelumnya bila bar final Yahoo belum ada (belum terbukti terjadi; penyebab 2 Des ternyata Mac tidur).
    Memeriksa harga saham (termasuk cakupan, bukan satu saham saja) DAN IHSG, karena tanggal simulasi = min(keduanya).
    """
    exp = expected_data_date(now)
    if exp is None:
        return None
    problems = []
    if ihsg["date"].max() < exp:
        problems.append(f"IHSG terakhir {ihsg['date'].max().date()}")
    last_px = px["date"].max()
    if last_px < exp:
        problems.append(f"harga saham terakhir {last_px.date()}")
    else:
        prev = px.loc[px["date"] < exp, "date"].max()
        n_prev = px.loc[px["date"] == prev, "ticker"].nunique()
        n_today = px.loc[px["date"] == exp, "ticker"].nunique()
        if n_prev and n_today < MIN_COVERAGE * n_prev:
            problems.append(f"cakupan saham baru {n_today}/{n_prev} (minimal {MIN_COVERAGE:.0%})")
    if not problems:
        return None
    return f"Data {exp.date()} belum final: " + "; ".join(problems)


def ensure_data_final(px: pd.DataFrame, ihsg: pd.DataFrame, allow_stale: bool = False) -> None:
    msg = None if allow_stale else check_data_final(px, ihsg)
    if msg:
        print(msg, file=sys.stderr)
        raise SystemExit(NOT_FINAL_EXIT)


def describe_pending(pending, holding: bool) -> dict | None:
    if pending is None:
        return {"aksi": "tidak ada perubahan"}
    kind, payload = pending
    if kind == "rebal":
        w, level, _ = payload
        if not w:
            return {"aksi": "jual semua, pindah ke kas" if holding else "tetap kas (filter tren IHSG mati)", "eksposur": 0.0}
        return {"aksi": "rebalance", "eksposur": level,
                "saham_target": {t: round(v * level, 4) for t, v in sorted(w.items())}}
    if kind == "scale":
        return {"aksi": "ubah eksposur", "faktor": payload[0], "eksposur": payload[1]}
    return {"aksi": "jual", "saham": payload}


def already_logged() -> set:
    if not LOG.exists():
        return set()
    out = set()
    for line in LOG.read_text().splitlines():
        try:
            r = json.loads(line)
            out.add((r["portfolio"], r["data_date"]))
        except Exception:
            pass
    return out


def main(dry_run: bool = False, allow_stale: bool = False) -> dict:
    px = load_prices_fresh()
    ihsg = load_ihsg_fresh()
    ensure_data_final(px, ihsg, allow_stale)
    frames = {t: indicators(g[["date", "open", "high", "low", "close", "volume"]].dropna(subset=["close"]))
              for t, g in px.groupby("ticker") if len(g) >= 60}
    P = BR.panels(frames)
    mkt = add_market_indicators(ihsg).set_index("date")
    last_common = min(P["close"].index.max(), mkt.index.max())
    # Guard: sebelum 16:30 WIB harga hari ini belum final (snapshot 15:10 = harga tengah sesi).
    now_wib = pd.Timestamp.now(tz="Asia/Jakarta")
    if last_common.normalize() == now_wib.normalize().tz_localize(None) and now_wib.hour * 60 + now_wib.minute < 16 * 60 + 30:
        last_common = P["close"].index[P["close"].index < last_common].max()
    if last_common < pd.Timestamp(START):
        raise SystemExit(f"Data belum mencapai {START}")
    ihsg_start = float(mkt.loc[:START, "close"].iloc[-1])
    ihsg_now = float(mkt.loc[:last_common, "close"].iloc[-1])
    rets = P["close"].pct_change(fill_method=None)

    logged = already_logged()
    result = {"generated_at": datetime.now(timezone.utc).isoformat(), "data_date": str(last_common.date()),
              "ihsg_close": ihsg_now, "ihsg_return_since_start": ihsg_now / ihsg_start - 1, "portfolios": {}}
    new_lines = []
    for name, flags in PORTFOLIOS.items():
        eq, st = BR.simulate(P, mkt, START, last_common.strftime("%Y-%m-%d"), LIQ_MIN, flags,
                             return_state=True, decide_last=True)
        equity = float(eq.iloc[-1])
        dd = float((eq / eq.cummax() - 1).min())
        hold = {t: {**v, "weight": v["value"] / equity} for t, v in sorted(st["hold"].items())}
        warnings = [f"{t}: return harian {rets.at[last_common, t]*100:+.1f}% (cek aksi korporasi)"
                    for t in hold if t in rets.columns and pd.notna(rets.at[last_common, t]) and abs(rets.at[last_common, t]) >= 0.35]
        rec = {"portfolio": name, "data_date": str(last_common.date()), "equity": equity,
               "return_since_start": equity / BR.CAPITAL - 1, "max_drawdown": dd, "cash": st["cash"],
               "trend_ihsg_ma50_gt_ma200": st["trend_on"], "ihsg_above_ma50": st["ihsg_above_ma50"],
               "exposure_applied": st["level_applied"], "holdings": hold,
               "plan_next_session": describe_pending(st["pending"], bool(hold)), "warnings": warnings}
        # events (riwayat beli/jual) hanya di latest.json, dipakai sinkronisasi /trades; log tetap ringkas
        result["portfolios"][name] = {**rec, "events": st["events"]}
        if (name, rec["data_date"]) not in logged:
            new_lines.append(json.dumps({**rec, "logged_at": result["generated_at"]}, default=str))
    if not dry_run:
        LATEST.parent.mkdir(parents=True, exist_ok=True)
        LATEST.write_text(json.dumps(result, indent=2, default=str))
        if new_lines:
            LOG.parent.mkdir(parents=True, exist_ok=True)
            with LOG.open("a") as f:
                f.write("\n".join(new_lines) + "\n")
    result["log_lines_added"] = 0 if dry_run else len(new_lines)
    return result


if __name__ == "__main__":
    ap = argparse.ArgumentParser()
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--allow-stale", action="store_true", help="lewati pengecekan bar final (hanya untuk run manual)")
    args = ap.parse_args()
    r = main(dry_run=args.dry_run, allow_stale=args.allow_stale)
    print(f"Data s/d {r['data_date']} | IHSG {r['ihsg_close']:.0f} ({r['ihsg_return_since_start']*100:+.2f}% sejak 30 Nov)")
    for name, p in r["portfolios"].items():
        print(f"[{name}] ekuitas Rp{p['equity']:,.0f} ({p['return_since_start']*100:+.2f}%) | filter tren {'ON' if p['trend_ihsg_ma50_gt_ma200'] else 'OFF'}"
              f" | IHSG>MA50 {'ya' if p['ihsg_above_ma50'] else 'tidak'} | eksposur {p['exposure_applied']:.0%} | {len(p['holdings'])} saham")
        for t, h in p["holdings"].items():
            print(f"    {t:5s} {h['weight']*100:5.1f}%  Rp{h['value']:,.0f}")
        print("    rencana sesi berikutnya:", json.dumps(p["plan_next_session"], ensure_ascii=False))
        for w in p["warnings"]:
            print("    PERINGATAN:", w)
    print("baris log ditambah:", r["log_lines_added"])
