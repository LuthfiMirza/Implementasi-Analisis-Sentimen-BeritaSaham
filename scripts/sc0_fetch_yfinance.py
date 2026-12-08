#!/usr/bin/env python3
"""SC0: ambil riwayat harga harian IDX dari yfinance (kode.JK) sebagai sumber cadangan.

Hanya membaca dari jaringan dan menulis file JSONL; TIDAK menyentuh database.

Pakai:
    python3 scripts/sc0_fetch_yfinance.py --codes-file codes.txt --out out.jsonl --years 2

Keluaran:
    out.jsonl         satu baris per bar: {"code","date","open","high","low","close","volume"}
    out.jsonl.failed  JSON {"KODE": "alasan"} untuk kode yang tidak menghasilkan bar
Close yang dipakai adalah close mentah (auto_adjust=False) agar bisa dibandingkan dengan IDX.
"""
import argparse
import json
import math
import sys
from datetime import date, timedelta


def parse_args():
    p = argparse.ArgumentParser()
    p.add_argument("--codes-file", required=True)
    p.add_argument("--out", required=True)
    p.add_argument("--years", type=float, default=2.0)
    p.add_argument("--chunk", type=int, default=40)
    return p.parse_args()


def num(v):
    try:
        f = float(v)
    except (TypeError, ValueError):
        return None
    return None if math.isnan(f) or math.isinf(f) else f


def main():
    args = parse_args()
    try:
        import yfinance as yf
    except ImportError:
        print("yfinance tidak terpasang", file=sys.stderr)
        return 2

    with open(args.codes_file) as fh:
        codes = [c.strip().upper() for c in fh if c.strip()]

    start = (date.today() - timedelta(days=int(args.years * 366) + 7)).isoformat()
    failed = {}
    written = 0

    with open(args.out, "w") as out:
        for i in range(0, len(codes), args.chunk):
            batch = codes[i:i + args.chunk]
            tickers = [c + ".JK" for c in batch]
            try:
                df = yf.download(
                    tickers, start=start, interval="1d", auto_adjust=False,
                    group_by="ticker", threads=True, progress=False,
                )
            except Exception as exc:  # jaringan/rate limit: tandai seluruh batch gagal
                for c in batch:
                    failed[c] = f"download error: {exc}"[:200]
                continue

            for c in batch:
                t = c + ".JK"
                try:
                    sub = df[t] if len(batch) > 1 else df
                    sub = sub.dropna(subset=["Close"])
                except Exception as exc:
                    failed[c] = f"tidak ada data: {exc}"[:200]
                    continue
                n = 0
                for idx, row in sub.iterrows():
                    close = num(row.get("Close"))
                    if close is None or close <= 0:
                        continue
                    vol = num(row.get("Volume"))
                    out.write(json.dumps({
                        "code": c,
                        "date": idx.strftime("%Y-%m-%d"),
                        "open": num(row.get("Open")),
                        "high": num(row.get("High")),
                        "low": num(row.get("Low")),
                        "close": close,
                        "volume": int(vol) if vol is not None else None,
                    }) + "\n")
                    n += 1
                written += n
                if n == 0:
                    failed[c] = "kosong"
            out.flush()

    with open(args.out + ".failed", "w") as fh:
        json.dump(failed, fh)
    print(f"bar={written} gagal={len(failed)}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
