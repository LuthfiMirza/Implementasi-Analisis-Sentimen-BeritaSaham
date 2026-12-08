#!/usr/bin/env python3
"""SC1: ambil data fundamental semua emiten IDX dari Yahoo Finance (kode.JK).

Hanya membaca dari jaringan dan menulis file JSONL; TIDAK menyentuh database.

Pakai:
    python3 scripts/sc1_fetch_fundamentals.py --codes-file codes.txt --out out.jsonl

Keluaran:
    out.jsonl         satu baris JSON per kode
    out.jsonl.meta    JSON ringkasan pengambilan (tanggal ambil, kurs spot Yahoo, statistik)

Catatan mata uang & kualitas data:
1. Yahoo Finance untuk emiten IDX yang melapor dalam valas (mis. USD: ADRO, BUMI, MEDC, ITMG):
   - trailingEps & trailingPE di Yahoo SUDAH dikonversi ke IDR.
   - bookValue masih dalam mata uang laporan (mis. USD, dibulatkan 3 desimal), sehingga priceToBook
     mentah Yahoo membagi harga IDR dengan bookValue USD (salah ±18.000x!).
   - Skrip ini mendeteksi financialCurrency != 'IDR', mengambil kurs spot Yahoo (<CCY>IDR=X),
     mencoba membaca ekuitas pemegang saham terbaru dari balance_sheet (agar tidak kena pembulatan
     3 desimal seperti BUMI 0.005 USD), mengonversi book_value_per_share ke IDR dengan kurs spot
     yang dicatat sumbernya, dan bila kurs gagal diambil maka book_value_per_share & pbv diset NULL.
2. Angka di luar batas kewajaran ditandai di `flags` dan diset NULL (tidak ditebak):
   - pbv: (0, 200]         -> pbv <= 0 (ekuitas negatif) atau > 200 diset NULL + flag
   - per: (0, 1000]        -> per <= 0 (rugi) atau > 1000 diset NULL + flag
   - roe: [-200, 200] (%)  -> |roe| > 200% diset NULL + flag
   - roa: [-100, 100] (%)  -> |roa| > 100% diset NULL + flag
   - der: [0, 50] (rasio)  -> der < 0 atau > 50x diset NULL + flag (Yahoo debtToEquity dibagi 100)
   - npm: [-200, 200] (%)  -> |npm| > 200% diset NULL + flag
   - dividend_yield: [0, 40] (%) -> < 0 atau > 40% diset NULL + flag
   - book_value_per_share: (0, 10_000_000] (IDR) -> <= 0 atau > 10 jt diset NULL + flag
   - eps: [-1_000_000, 1_000_000] (IDR) -> di luar rentang diset NULL + flag
"""
from __future__ import annotations

import argparse
import json
import math
import os
import sys
import time
from concurrent.futures import ThreadPoolExecutor, as_completed
from datetime import datetime, timezone
from typing import Any

SECTOR_MAP = {
    "Financial Services": "Keuangan",
    "Energy": "Energi",
    "Basic Materials": "Barang Baku",
    "Consumer Defensive": "Konsumer Primer",
    "Consumer Cyclical": "Konsumer Non-Primer",
    "Industrials": "Perindustrian",
    "Technology": "Teknologi",
    "Communication Services": "Infrastruktur & Telekomunikasi",
    "Healthcare": "Kesehatan",
    "Real Estate": "Properti & Real Estat",
    "Utilities": "Utilitas",
}

FX_PAIRS = {
    "USD": "USDIDR=X",
    "SGD": "SGDIDR=X",
    "JPY": "JPYIDR=X",
    "AUD": "AUDIDR=X",
    "EUR": "EURIDR=X",
    "HKD": "HKDIDR=X",
    "GBP": "GBPIDR=X",
    "CNY": "CNYIDR=X",
    "MYR": "MYRIDR=X",
}

# (min_val, max_val, min_inclusive, max_inclusive)
BOUNDS: dict[str, tuple[float, float, bool, bool]] = {
    "pbv": (0.0, 200.0, False, True),
    "per": (0.0, 1000.0, False, True),
    "roe": (-200.0, 200.0, True, True),
    "roa": (-100.0, 100.0, True, True),
    "der": (0.0, 50.0, True, True),
    "npm": (-200.0, 200.0, True, True),
    "dividend_yield": (0.0, 40.0, True, True),
    "book_value_per_share": (0.0, 10_000_000.0, False, True),
    "eps": (-1_000_000.0, 1_000_000.0, True, True),
}


def parse_args() -> argparse.Namespace:
    p = argparse.ArgumentParser()
    p.add_argument("--codes-file", required=True)
    p.add_argument("--out", required=True)
    p.add_argument("--workers", type=int, default=3)
    p.add_argument("--retries", type=int, default=3)
    p.add_argument("--resume", action="store_true", help="Pertahankan baris sukses yang sudah ada di --out")
    return p.parse_args()


def clean_num(v: Any) -> float | None:
    if v is None or isinstance(v, bool):
        return None
    try:
        f = float(v)
    except (TypeError, ValueError):
        return None
    if math.isnan(f) or math.isinf(f):
        return None
    return f


def check_bound(val: float | None, key: str, flags: list[str]) -> float | None:
    if val is None:
        return None
    lo, hi, inc_lo, inc_hi = BOUNDS[key]
    too_low = (val < lo) if inc_lo else (val <= lo)
    too_high = (val > hi) if inc_hi else (val >= hi)
    if too_low:
        flags.append(f"{key}_below_min:{round(val, 4)}")
        return None
    if too_high:
        flags.append(f"{key}_above_max:{round(val, 4)}")
        return None
    return round(val, 4)


def ts_to_date(v: Any) -> str | None:
    n = clean_num(v)
    if n is None or n <= 0:
        return None
    try:
        dt = datetime.fromtimestamp(int(n), tz=timezone.utc)
        if dt.year < 1990 or dt.year > 2100:
            return None
        return dt.strftime("%Y-%m-%d")
    except (OverflowError, OSError, ValueError):
        return None


def fetch_fx_rates(yf_mod: Any, retries: int = 3) -> dict[str, dict[str, Any]]:
    rates: dict[str, dict[str, Any]] = {"IDR": {"rate": 1.0, "pair": "IDR"}}
    for ccy, pair in FX_PAIRS.items():
        for attempt in range(max(1, retries)):
            try:
                info = yf_mod.Ticker(pair).info or {}
                price = clean_num(info.get("regularMarketPrice")) or clean_num(info.get("previousClose"))
                if price is not None and price > 0:
                    rates[ccy] = {"rate": round(price, 4), "pair": pair}
                break
            except Exception as exc:
                msg = str(exc)
                if "Too Many Requests" in msg or "Rate limit" in msg or "429" in msg:
                    time.sleep(2.5 * (attempt + 1))
                    continue
                break
    return rates


def extract_precise_bvps_ccy(ticker_obj: Any, shares: float | None) -> tuple[float | None, str | None]:
    """Ambil ekuitas / saham dari neraca kuartalan/tahunan bila tersedia (menghindari pembulatan 3 desimal)."""
    if shares is None or shares <= 0:
        return None, None
    equity_labels = ("Stockholders Equity", "Common Stock Equity", "Total Equity Gross Minority Interest")
    for attr in ("quarterly_balance_sheet", "balance_sheet"):
        try:
            df = getattr(ticker_obj, attr, None)
            if df is None or getattr(df, "empty", True) or len(df.columns) == 0:
                continue
            col = df.columns[0]
            col_date = col.strftime("%Y-%m-%d") if hasattr(col, "strftime") else None
            for label in equity_labels:
                if label in df.index:
                    eq = clean_num(df.loc[label, col])
                    if eq is not None:
                        return eq / shares, col_date
        except Exception:
            continue
    return None, None


def fetch_one(
    yf_mod: Any,
    code: str,
    fx_rates: dict[str, dict[str, Any]],
    fetched_date: str,
    retries: int = 3,
) -> dict[str, Any]:
    flags: list[str] = []
    t = None
    info: dict[str, Any] = {}
    last_exc = ""
    for attempt in range(max(1, retries)):
        try:
            t = yf_mod.Ticker(f"{code}.JK")
            info = t.info or {}
            break
        except Exception as exc:
            last_exc = str(exc)[:200]
            if "Too Many Requests" in last_exc or "Rate limit" in last_exc or "429" in last_exc:
                time.sleep(2.5 * (attempt + 1))
                continue
            return {
                "code": code,
                "error": last_exc,
                "source": "yfinance",
                "fetched_at": fetched_date,
                "flags": ["fetch_error"],
            }
    else:
        return {
            "code": code,
            "error": last_exc or "rate_limited",
            "source": "yfinance",
            "fetched_at": fetched_date,
            "flags": ["fetch_error"],
        }

    if not info or (info.get("quoteType") is None and info.get("regularMarketPrice") is None and info.get("bookValue") is None):
        return {
            "code": code,
            "error": "empty_info",
            "source": "yfinance",
            "fetched_at": fetched_date,
            "flags": ["empty_info"],
        }

    raw_sector = info.get("sector")
    sector = SECTOR_MAP.get(raw_sector, raw_sector) if isinstance(raw_sector, str) and raw_sector.strip() else None

    fin_ccy_raw = info.get("financialCurrency") or info.get("currency")
    fin_ccy = str(fin_ccy_raw).strip().upper() if fin_ccy_raw else None
    report_date = ts_to_date(info.get("mostRecentQuarter")) or ts_to_date(info.get("lastFiscalYearEnd"))

    yahoo_price = clean_num(info.get("currentPrice")) or clean_num(info.get("regularMarketPrice"))
    raw_eps = clean_num(info.get("trailingEps"))
    raw_pe = clean_num(info.get("trailingPE"))
    raw_bv = clean_num(info.get("bookValue"))
    raw_pb = clean_num(info.get("priceToBook"))
    raw_roe = clean_num(info.get("returnOnEquity"))
    raw_roa = clean_num(info.get("returnOnAssets"))
    raw_der = clean_num(info.get("debtToEquity"))
    raw_npm = clean_num(info.get("profitMargins"))
    raw_dy = clean_num(info.get("dividendYield"))
    shares = clean_num(info.get("sharesOutstanding"))
    net_income = clean_num(info.get("netIncomeToCommon"))

    fx_rate: float | None = None
    eps_idr: float | None = None
    bvps_idr: float | None = None
    pbv_val: float | None = None
    per_val: float | None = None

    if fin_ccy == "IDR" or fin_ccy is None:
        if fin_ccy is None:
            flags.append("missing_financial_currency")
        fx_rate = 1.0 if fin_ccy == "IDR" else None
        eps_idr = raw_eps
        bvps_idr = raw_bv
        pbv_val = raw_pb
        per_val = raw_pe
    else:
        flags.append(f"non_idr_currency:{fin_ccy}")
        fx_entry = fx_rates.get(fin_ccy)
        if fx_entry is None:
            flags.append(f"missing_fx_rate:{fin_ccy}")
            # Tidak boleh menebak kurs -> metrik berbasis mata uang laporan diset NULL
            eps_idr = None
            bvps_idr = None
            pbv_val = None
            per_val = None
        else:
            fx_rate = fx_entry["rate"]
            flags.append(f"fx_converted:{fx_entry['pair']}@{fx_rate}")

            # Cek apakah trailingEps Yahoo sudah dalam IDR atau masih dalam mata uang laporan
            if raw_eps is not None:
                eps_ccy_est = (net_income / shares) if (net_income is not None and shares and shares > 0) else None
                if eps_ccy_est is not None and abs(eps_ccy_est) > 1e-9:
                    ratio_eps = abs(raw_eps / eps_ccy_est)
                    if 0.5 * fx_rate <= ratio_eps <= 2.0 * fx_rate:
                        eps_idr = raw_eps  # Yahoo sudah mengonversi EPS ke IDR
                    elif 0.5 <= ratio_eps <= 2.0:
                        eps_idr = raw_eps * fx_rate
                        flags.append("eps_converted_with_fx")
                    else:
                        eps_idr = raw_eps
                        flags.append("eps_fx_ratio_unusual")
                elif yahoo_price and raw_pe and raw_pe > 0 and abs((yahoo_price / raw_eps) - raw_pe) / raw_pe < 0.15:
                    eps_idr = raw_eps
                else:
                    # Tanpa bukti silang yang jelas, set NULL ketimbang salah satuan
                    eps_idr = None
                    flags.append("eps_currency_ambiguous")

            if eps_idr is not None and eps_idr > 0 and yahoo_price and yahoo_price > 0:
                per_val = yahoo_price / eps_idr

            # Book value Yahoo pada laporan valas masih dalam valas (dan dibulatkan 3 desimal).
            precise_bv_ccy, bs_date = extract_precise_bvps_ccy(t, shares)
            if bs_date and report_date is None:
                report_date = bs_date
            if precise_bv_ccy is not None:
                bvps_idr = precise_bv_ccy * fx_rate
                flags.append("bvps_from_balance_sheet")
            elif raw_bv is not None:
                # Cek apakah raw_bv memang masih dalam valas (raw_pb Yahoo biasanya ~fx_rate kali lipat)
                if abs(raw_bv) >= 0.01:
                    bvps_idr = raw_bv * fx_rate
                    flags.append("bvps_from_info_fx")
                else:
                    # Terlalu kecil (<0.01 valas), pembulatan 3 desimal Yahoo bisa meleset >15%
                    bvps_idr = None
                    flags.append("bvps_precision_too_low")

            if bvps_idr is not None and bvps_idr > 0 and yahoo_price and yahoo_price > 0:
                pbv_val = yahoo_price / bvps_idr

    # Rasio tak berdimensi (sama di mata uang apa pun selama pembilang & penyebut sejenis)
    roe_pct = raw_roe * 100.0 if raw_roe is not None else None
    roa_pct = raw_roa * 100.0 if raw_roa is not None else None
    der_ratio = raw_der / 100.0 if raw_der is not None else None
    npm_pct = raw_npm * 100.0 if raw_npm is not None else None

    # Dividend yield di yfinance 1.2.0 sudah dalam persen (mis. 5.97 = 5,97%).
    # Verifikasi silang dengan trailingAnnualDividendYield (desimal, mis. 0.0538) atau dividendRate/price.
    dy_pct: float | None = None
    if raw_dy is not None:
        div_rate = clean_num(info.get("dividendRate"))
        if div_rate is not None and yahoo_price and yahoo_price > 0:
            expected_pct = (div_rate / yahoo_price) * 100.0
            if expected_pct > 0 and abs(raw_dy - expected_pct) <= max(1.5, 0.35 * expected_pct):
                dy_pct = raw_dy
            elif expected_pct > 0 and abs((raw_dy * 100.0) - expected_pct) <= max(1.5, 0.35 * expected_pct):
                dy_pct = raw_dy * 100.0
            else:
                dy_pct = raw_dy
        else:
            dy_pct = raw_dy

    eps_clean = check_bound(eps_idr, "eps", flags)
    bvps_clean = check_bound(bvps_idr, "book_value_per_share", flags)
    per_clean = check_bound(per_val, "per", flags)
    pbv_clean = check_bound(pbv_val, "pbv", flags)
    roe_clean = check_bound(roe_pct, "roe", flags)
    roa_clean = check_bound(roa_pct, "roa", flags)
    der_clean = check_bound(der_ratio, "der", flags)
    npm_clean = check_bound(npm_pct, "npm", flags)
    dy_clean = check_bound(dy_pct, "dividend_yield", flags)

    if raw_eps is not None and raw_eps <= 0:
        flags.append("negative_or_zero_eps")
    if (bvps_idr is not None and bvps_idr <= 0) or (raw_bv is not None and raw_bv <= 0):
        flags.append("negative_or_zero_equity")

    return {
        "code": code,
        "sector": sector,
        "sector_raw": raw_sector,
        "financial_currency": fin_ccy,
        "fx_rate": fx_rate,
        "financial_report_date": report_date,
        "fetched_at": fetched_date,
        "source": "yfinance",
        "yahoo_price": yahoo_price,
        "per": per_clean,
        "pbv": pbv_clean,
        "roe": roe_clean,
        "roa": roa_clean,
        "der": der_clean,
        "npm": npm_clean,
        "eps": eps_clean,
        "book_value_per_share": bvps_clean,
        "dividend_yield": dy_clean,
        "flags": sorted(set(flags)),
    }


def main() -> int:
    args = parse_args()
    try:
        import yfinance as yf
    except ImportError:
        print("yfinance tidak terpasang", file=sys.stderr)
        return 2

    with open(args.codes_file, encoding="utf-8") as fh:
        codes = [c.strip().upper() for c in fh if c.strip()]

    fetched_date = datetime.now().strftime("%Y-%m-%d")
    fx_rates = fetch_fx_rates(yf, args.retries)

    results: dict[str, dict[str, Any]] = {}
    if args.resume and os.path.isfile(args.out):
        try:
            with open(args.out, encoding="utf-8") as prev:
                for line in prev:
                    r = json.loads(line)
                    if (
                        isinstance(r, dict)
                        and r.get("code")
                        and "error" not in r
                        and not any(str(f).startswith("missing_fx_rate:") for f in r.get("flags", []))
                    ):
                        results[str(r["code"]).upper()] = r
        except Exception:
            results = {}

    pending_codes = [c for c in codes if c not in results]

    with ThreadPoolExecutor(max_workers=max(1, args.workers)) as ex:
        fut_map = {ex.submit(fetch_one, yf, c, fx_rates, fetched_date, args.retries): c for c in pending_codes}
        for fut in as_completed(fut_map):
            c = fut_map[fut]
            try:
                row = fut.result()
            except Exception as exc:
                row = {
                    "code": c,
                    "error": str(exc)[:200],
                    "source": "yfinance",
                    "fetched_at": fetched_date,
                    "flags": ["unhandled_exception"],
                }
            results[c] = row

    errors = sum(1 for c in codes if "error" in results.get(c, {"error": "missing"}))

    with open(args.out, "w", encoding="utf-8") as out:
        for c in codes:
            out.write(json.dumps(results[c], ensure_ascii=False) + "\n")

    meta = {
        "fetched_at": fetched_date,
        "source": "yfinance",
        "total_codes": len(codes),
        "errors": errors,
        "fx_rates": fx_rates,
        "bounds": {k: {"min": v[0], "max": v[1], "min_inclusive": v[2], "max_inclusive": v[3]} for k, v in BOUNDS.items()},
    }
    with open(args.out + ".meta.json", "w", encoding="utf-8") as mf:
        json.dump(meta, mf, indent=2, ensure_ascii=False)

    print(f"total={len(codes)} berhasil={len(codes) - errors} gagal={errors} fx_usd={fx_rates.get('USD', {}).get('rate')}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
