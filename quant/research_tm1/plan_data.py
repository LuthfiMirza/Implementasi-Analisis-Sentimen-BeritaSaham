"""TM2: data untuk halaman Rencana Trade (docs/research/TM2_PLAN_halaman_rencana_trade.md). Read-only.

Masukan JSON lewat stdin, keluaran JSON ke stdout:
  {"action":"info","ticker":"BUMI","stop_pct":0.07,"target_pct":0.10,"days":10}
  {"action":"evaluate","plans":[{"id":..,"ticker":..,"data_date":..,"close_prev":..,"entry":..,"stop":..,"target":..,"days":..}]}
Tidak ada angka peluang simulasi (T6 gagal): hanya hitungan kejadian nyata.
"""
from __future__ import annotations

import json
import sys
from pathlib import Path

import numpy as np
import pandas as pd

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
sys.path.insert(0, str(HERE))
sys.path.insert(0, str(ROOT / "quant" / "research_r1"))
import load_data as L  # noqa: E402
import timemachine as T  # noqa: E402

COLS = ["open", "high", "low", "close", "volume"]


def load_ticker(ticker: str) -> pd.DataFrame:
    conn = L.get_conn()
    try:
        with conn.cursor() as cur:
            cur.execute("""SELECT s.code ticker, DATE_FORMAT(sp.price_date,'%%Y-%%m-%%d') date, sp.open, sp.high, sp.low,
                                  sp.close, sp.volume
                           FROM stock_prices sp JOIN stocks s ON s.id = sp.stock_id
                           WHERE s.code = %s AND sp.source = 'yahoo_history_incremental' ORDER BY sp.price_date""", (ticker,))
            df = pd.DataFrame(cur.fetchall(), columns=["ticker", "date", *COLS])
    finally:
        conn.close()
    if df.empty:
        return df
    for c in COLS:
        df[c] = pd.to_numeric(df[c], errors="coerce")
    df = df.dropna(subset=COLS).drop_duplicates("date", keep="last").sort_values("date")
    return L.apply_price_adjustments(df, write_cache=False).reset_index(drop=True)  # JANGAN tulis cache riset


def ihsg_trend() -> dict | None:
    static = pd.read_csv(ROOT / "data" / "stocks" / "IHSG.csv").rename(columns=str.lower)
    frames = [static[["date", "close"]]]
    cache = ROOT / "quant" / "forward_basket" / "cache" / "ihsg.csv"  # diisi job uji maju harian
    if cache.exists():
        frames.append(pd.read_csv(cache)[["date", "close"]])
    df = pd.concat(frames)
    df["date"] = pd.to_datetime(df["date"])
    df = df.dropna().drop_duplicates("date", keep="last").sort_values("date")
    if len(df) < 200:
        return None
    c = df["close"]
    return {"date": str(df["date"].iloc[-1].date()), "on": bool(c.tail(50).mean() > c.tail(200).mean())}


def history(g: pd.DataFrame, window: int, days: int, stop_pct: float, target_pct: float) -> dict:
    """Rencana yang sama dipasang di close setiap hari dalam jendela (g tanpa volume 0)."""
    ohlc = g[["open", "high", "low", "close"]].to_numpy(float)
    entries = range(max(0, len(ohlc) - 1 - window), len(ohlc) - days)
    if not len(entries):
        return {"jendela": window, "n": 0}
    paths = np.stack([ohlc[i + 1:i + 1 + days] / ohlc[i:i + days, 3:4] for i in entries])
    res = T.run_plan(paths, stop_pct, target_pct)
    net, kind = res["net"], res["kind"]
    stopped = net[kind == "stop"]
    return {"jendela": window, "n": int(len(net)), "target": int((kind == "target").sum()),
            "stop": int((kind == "stop").sum()), "waktu": int((kind == "waktu").sum()),
            "untung": int((net > 0).sum()), "rata_net": float(net.mean()),
            "rata_net_saat_stop": float(stopped.mean()) if len(stopped) else None,
            "p5_net": float(np.percentile(net, 5))}


def info(raw: pd.DataFrame, days: int, stop_pct: float, target_pct: float) -> dict:
    g = raw[raw["volume"] > 0].reset_index(drop=True)
    if len(g) < 2:
        return {"error": "data harga saham ini belum ada atau terlalu sedikit"}
    recent = g.tail(250)
    gap = (recent["open"] / g["close"].shift(1).loc[recent.index] - 1).min()
    return {"data_date": str(g["date"].iloc[-1]), "close": float(g["close"].iloc[-1]),
            "close_prev": float(g["close"].iloc[-2]), "hari_data": int(len(g) - 1),
            "likuiditas_20h": float((g["close"] * g["volume"]).tail(20).mean()),
            "hari_tanpa_transaksi_20h": int((raw.tail(20)["volume"] == 0).sum()),
            "gap_buka_terburuk_250h": float(gap),
            "riwayat": [history(g, w, days, stop_pct, target_pct) for w in T.WINDOWS]}


def evaluate_plan(raw: pd.DataFrame, plan: dict) -> dict:
    """Hasil rencana tercatat, dari hari transaksi sesudah data_date. Tidak mengubah log."""
    g = raw[raw["volume"] > 0].reset_index(drop=True)
    at = g.index[g["date"] == plan["data_date"]]
    if not len(at) or at[0] == 0:
        return {"status": "data tidak ada"}
    i = int(at[0])
    days = int(plan["days"])
    avail = min(days, len(g) - 1 - i)
    if avail <= 0:
        return {"status": "menunggu"}
    # Skala dari close hari SEBELUM data_date (sudah final): hanya berubah bila ada koreksi split.
    factor = g["close"].iat[i - 1] / float(plan["close_prev"])
    entry = float(plan["entry"]) * factor
    ohlc = g[["open", "high", "low", "close"]].to_numpy(float)[i + 1:i + 1 + avail]
    prev = np.r_[entry, ohlc[:-1, 3]]
    stop_pct = 1 - float(plan["stop"]) / float(plan["entry"])
    target_pct = float(plan["target"]) / float(plan["entry"]) - 1
    res = T.run_plan((ohlc / prev[:, None])[None], stop_pct, target_pct)
    kind, held = str(res["kind"][0]), int(res["held"][0])
    if kind == "waktu" and avail < days:
        return {"status": "berjalan", "hari": avail, "net": float(ohlc[-1, 3] / entry - 1 - T.FEE)}
    return {"status": kind, "hari": held, "net": float(res["net"][0]), "tanggal": str(g["date"].iat[i + held])}


def handle(req: dict, loader=load_ticker) -> dict:
    if req.get("action") == "info":
        out = info(loader(req["ticker"]), int(req["days"]), float(req["stop_pct"]), float(req["target_pct"]))
        if "error" not in out:
            out["ihsg"] = ihsg_trend()
        return out
    if req.get("action") == "evaluate":
        frames: dict = {}
        out = {}
        for p in req["plans"]:
            if p["ticker"] not in frames:
                frames[p["ticker"]] = loader(p["ticker"])
            out[p["id"]] = evaluate_plan(frames[p["ticker"]], p)
        return {"hasil": out}
    return {"error": "action tidak dikenal"}


if __name__ == "__main__":
    print(json.dumps(handle(json.load(sys.stdin))))
