#!/usr/bin/env python3
"""SC3: ambil riwayat harga penutupan harian komoditas berjangka dari Yahoo Finance.

Hanya membaca dari jaringan dan menulis file JSON; TIDAK menyentuh database.

Simbol yang diambil:
- GC=F : Emas (COMEX Gold Futures, USD/oz)
- BZ=F : Minyak Mentah Brent (ICE Brent Crude Futures, USD/bbl)
- CL=F : Minyak Mentah WTI (NYMEX WTI Crude Futures, USD/bbl)
- HG=F : Tembaga (COMEX Copper Futures, USD/lb)

Catatan jujur:
Batubara (NCF=F / MTF=F), Nikel LME harian, dan CPO (FCPO) tidak tersedia utuh gratis di Yahoo Finance,
sehingga tidak diambil dan tidak dikarang.
"""
from __future__ import annotations

import argparse
import json
import math
import sys
from datetime import datetime
from typing import Any

SYMBOLS = {
    "GC=F": {"name": "Emas (COMEX Gold Futures)", "unit": "USD/oz"},
    "BZ=F": {"name": "Minyak Mentah Brent (ICE)", "unit": "USD/bbl"},
    "CL=F": {"name": "Minyak Mentah WTI (NYMEX)", "unit": "USD/bbl"},
    "HG=F": {"name": "Tembaga (COMEX Copper)", "unit": "USD/lb"},
}

UNAVAILABLE_NOTES = [
    {"commodity": "Batubara (Newcastle / API2)", "reason": "Simbol NCF=F dan MTF=F di Yahoo Finance tidak aktif/kosong (404 / no price data)."},
    {"commodity": "Nikel Murni (LME Nickel)", "reason": "Kontrak harian LME Nickel tidak tersedia gratis di Yahoo Finance."},
    {"commodity": "CPO (Bursa Malaysia FCPO)", "reason": "Kontrak berjangka FCPO Bursa Malaysia tidak tersedia utuh di Yahoo Finance."},
]


def parse_args() -> argparse.Namespace:
    p = argparse.ArgumentParser()
    p.add_argument("--start", default="2026-05-15")
    p.add_argument("--out", required=True)
    return p.parse_args()


def clean_num(v: Any) -> float | None:
    try:
        f = float(v)
    except (TypeError, ValueError):
        return None
    return None if (math.isnan(f) or math.isinf(f) or f <= 0) else round(f, 4)


def main() -> int:
    args = parse_args()
    try:
        import yfinance as yf
    except ImportError:
        print("yfinance tidak terpasang", file=sys.stderr)
        return 2

    series: dict[str, dict[str, Any]] = {}
    errors: dict[str, str] = {}

    for sym, meta in SYMBOLS.items():
        try:
            df = yf.download(sym, start=args.start, interval="1d", auto_adjust=False, progress=False)
            if df is None or df.empty:
                errors[sym] = "empty_dataframe"
                continue
            if hasattr(df.columns, "nlevels") and df.columns.nlevels > 1:
                df.columns = [c[0] if isinstance(c, tuple) else c for c in df.columns]
            prices: dict[str, float] = {}
            for idx, row in df.iterrows():
                c = clean_num(row.get("Close"))
                if c is not None:
                    prices[idx.strftime("%Y-%m-%d")] = c
            if not prices:
                errors[sym] = "no_valid_closes"
                continue
            dates = sorted(prices.keys())
            series[sym] = {
                "symbol": sym,
                "name": meta["name"],
                "unit": meta["unit"],
                "source": f"Yahoo Finance ({sym})",
                "min_date": dates[0],
                "max_date": dates[-1],
                "bars_count": len(dates),
                "closes": prices,
            }
        except Exception as exc:
            errors[sym] = str(exc)[:200]

    payload = {
        "fetched_at": datetime.now().strftime("%Y-%m-%d %H:%M:%S"),
        "start_requested": args.start,
        "series": series,
        "unavailable": UNAVAILABLE_NOTES,
        "errors": errors,
    }
    with open(args.out, "w", encoding="utf-8") as fh:
        json.dump(payload, fh, indent=2, ensure_ascii=False)

    print(f"komoditas_berhasil={len(series)} gagal={len(errors)}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
