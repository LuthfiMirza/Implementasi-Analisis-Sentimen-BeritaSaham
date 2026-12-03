"""Siapkan masukan uji PA6: harga harian dari DB (disesuaikan seperti riset R1) dan IHSG harian.

Hanya membaca. Hasil ditulis ke output/research/pa6/input/ (tidak ikut git).
"""
import sys
from pathlib import Path

import pandas as pd

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "quant" / "research_r1"))
import load_data as L  # noqa: E402

END = "2026-12-02"
OUT = ROOT / "output" / "research" / "pa6" / "input"


def main() -> None:
    conn = L.get_conn()
    try:
        with conn.cursor() as cur:
            cur.execute(
                """SELECT s.code ticker, DATE_FORMAT(sp.price_date,'%%Y-%%m-%%d') date, sp.open, sp.high, sp.low,
                          sp.close, sp.volume
                   FROM stock_prices sp JOIN stocks s ON s.id = sp.stock_id
                   WHERE sp.source = 'yahoo_history_incremental' AND sp.price_date <= %s""",
                (END + " 23:59:59",),
            )
            prices = pd.DataFrame(cur.fetchall())
    finally:
        conn.close()
    for col in ["open", "high", "low", "close", "volume"]:
        prices[col] = pd.to_numeric(prices[col], errors="coerce")
    prices = prices.drop_duplicates(["ticker", "date"], keep="last").sort_values(["ticker", "date"])
    prices = L.apply_price_adjustments(prices, write_cache=False)

    ihsg = pd.read_csv(ROOT / "quant" / "forward_basket" / "cache" / "ihsg.csv")
    ihsg["date"] = pd.to_datetime(ihsg["date"]).dt.strftime("%Y-%m-%d")
    ihsg = ihsg[(ihsg["date"] >= "2021-08-01") & (ihsg["date"] <= END)].dropna(subset=["close"])

    OUT.mkdir(parents=True, exist_ok=True)
    prices[["ticker", "date", "open", "high", "low", "close", "volume"]].to_csv(OUT / "prices.csv", index=False)
    ihsg[["date", "close"]].to_csv(OUT / "ihsg.csv", index=False)
    print(f"harga: {len(prices)} baris, {prices.ticker.nunique()} saham, {prices.date.min()} s/d {prices.date.max()}")
    print(f"IHSG: {len(ihsg)} hari, {ihsg.date.min()} s/d {ihsg.date.max()}")


if __name__ == "__main__":
    main()
