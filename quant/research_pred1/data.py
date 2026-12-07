"""PRED1 T4 — Frozen OHLCV research dataset builder, integrity checks, and loaders.

Rules (locked in docs/research/PRED1_PLAN_perbaikan_prediksi.md §6):
- Universe: all distinct stock codes in MySQL `idx_daily_summaries` (~965) + `IHSG` (`^JKSE`).
- Fetch via `quant/rebuild_yfinance_ohlcv.py` with `period=max` into `quant/research_pred1/cache/` (gitignored).
- Frozen on a single date; record SHA-256 checksums, succeeded/failed counts, date range.
- Limitations always carried in metadata/reports:
  1) Survivorship bias: only stocks still listed in 2026 (`idx_daily_summaries`), so absolute returns tend to look too optimistic.
  2) Yahoo Finance corporate-action artifacts: daily jumps > 35% are audited and excluded from labels, NEVER hand-repaired.
- Strictly read-only with respect to MySQL and `data/stocks/*.csv`.
"""
from __future__ import annotations

import argparse
from concurrent.futures import ThreadPoolExecutor, as_completed
from datetime import date, datetime, timedelta
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
from typing import Callable, Iterable, Sequence

import numpy as np
import pandas as pd


HERE = Path(__file__).resolve().parent
QUANT_DIR = HERE.parent
LARAVEL_ROOT = QUANT_DIR.parent
CACHE_DIR = HERE / "cache"
STOCKS_CACHE_DIR = CACHE_DIR / "stocks"
MANIFEST_PATH = CACHE_DIR / "manifest.json"
AUDIT_SUMMARY_PATH = LARAVEL_ROOT / "output" / "research_pred1" / "dataset_manifest.json"
REBUILD_SCRIPT = QUANT_DIR / "rebuild_yfinance_ohlcv.py"
VENV_FUNDAMENTALS_PYTHON = QUANT_DIR / ".venv-fundamentals" / "bin" / "python3"

OFFICIAL_10_TICKERS: tuple[str, ...] = (
    "BBCA",
    "BBRI",
    "BMRI",
    "TLKM",
    "ASII",
    "GOTO",
    "INDF",
    "ICBP",
    "ADRO",
    "UNVR",
)
DAILY_JUMP_THRESHOLD = 0.35
TICKER_PATTERN = re.compile(r"^[A-Z][A-Z0-9]{1,5}$")

MANDATORY_LIMITATIONS: list[str] = [
    "Bias bertahan hidup (survivorship bias): daftar saham diambil dari idx_daily_summaries tahun 2026, sehingga hanya mencakup emiten yang masih tercatat pada 2026; hasil historis cenderung tampak terlalu bagus.",
    "Kesalahan aksi korporasi Yahoo Finance: harga harian dari yfinance dapat memiliki lonjakan palsu akibat stock split/right issue/dividen; lonjakan harian > 35% dilaporkan dan dikeluarkan dari label, tidak diperbaiki dengan tangan.",
]


def parse_env_file(env_path: Path) -> dict[str, str]:
    values: dict[str, str] = {}
    if not env_path.is_file():
        return values
    for raw_line in env_path.read_text(encoding="utf-8").splitlines():
        line = raw_line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, val = line.split("=", 1)
        key = key.strip()
        val = val.strip()
        if len(val) >= 2 and val[0] == val[-1] and val[0] in ("'", '"'):
            val = val[1:-1]
        values[key] = val
    return values


def normalize_tickers(raw_codes: Iterable[str]) -> list[str]:
    seen: set[str] = set()
    cleaned: list[str] = []
    for raw in raw_codes:
        code = str(raw).strip().upper()
        if not code or code == "IHSG":
            continue
        if not TICKER_PATTERN.match(code):
            continue
        if code not in seen:
            seen.add(code)
            cleaned.append(code)
    cleaned.sort()
    return cleaned


def fetch_idx_tickers_from_db(env_path: Path | None = None) -> list[str]:
    """Read distinct stock_code from MySQL `idx_daily_summaries` (strictly SELECT / read-only)."""
    env = parse_env_file(env_path or (LARAVEL_ROOT / ".env"))
    host = os.environ.get("DB_HOST") or env.get("DB_HOST") or "127.0.0.1"
    port = int(os.environ.get("DB_PORT") or env.get("DB_PORT") or 3306)
    database = os.environ.get("DB_DATABASE") or env.get("DB_DATABASE") or "sentimena_dashboard"
    user = os.environ.get("DB_USERNAME") or env.get("DB_USERNAME") or "root"
    password = os.environ.get("DB_PASSWORD") if "DB_PASSWORD" in os.environ else env.get("DB_PASSWORD", "")

    sql = (
        "SELECT DISTINCT UPPER(TRIM(stock_code)) AS stock_code "
        "FROM idx_daily_summaries "
        "WHERE stock_code IS NOT NULL AND TRIM(stock_code) <> '' "
        "ORDER BY stock_code"
    )

    try:
        import pymysql  # type: ignore

        conn = pymysql.connect(
            host=host,
            port=port,
            user=user,
            password=password,
            database=database,
            charset="utf8mb4",
            read_timeout=30,
        )
        try:
            with conn.cursor() as cur:
                cur.execute(sql)
                rows = [r[0] for r in cur.fetchall()]
        finally:
            conn.close()
        return normalize_tickers(rows)
    except ImportError:
        # Fallback to read-only mysql CLI if pymysql is absent in this interpreter.
        mysql_bin = shutil.which("mysql") or "/Applications/XAMPP/xamppfiles/bin/mysql"
        cmd = [mysql_bin, f"-h{host}", f"-P{port}", f"-u{user}", "-N", "-B", database, "-e", sql]
        env = os.environ.copy()
        if password:
            env["MYSQL_PWD"] = password
        proc = subprocess.run(cmd, capture_output=True, text=True, check=True, timeout=30, env=env)
        return normalize_tickers(proc.stdout.splitlines())


def compute_before_exclusive(freeze_date: str) -> str:
    parsed = date.fromisoformat(freeze_date)
    return (parsed + timedelta(days=1)).isoformat()


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(65536), b""):
            digest.update(chunk)
    return digest.hexdigest()


def compute_dataset_sha256(file_hashes: dict[str, str]) -> str:
    lines = [f"{rel}:{file_hashes[rel]}\n" for rel in sorted(file_hashes)]
    return hashlib.sha256("".join(lines).encode("utf-8")).hexdigest()


def detect_jump_dates(
    df: pd.DataFrame,
    threshold: float = DAILY_JUMP_THRESHOLD,
    price_col: str = "adj_close",
) -> pd.Series:
    """Return boolean Series aligned to df.index; True where |price(t)/price(t-1) - 1| > threshold."""
    if df.empty or price_col not in df.columns:
        return pd.Series(False, index=df.index, dtype=bool)
    prices = pd.to_numeric(df[price_col], errors="coerce")
    prev = prices.shift(1)
    valid = (prices > 0) & (prev > 0)
    ret = (prices / prev) - 1.0
    return (valid & (ret.abs() > (threshold + 1e-9))).fillna(False).astype(bool)


def label_jump_contaminated_mask(
    df: pd.DataFrame,
    horizon: int,
    threshold: float = DAILY_JUMP_THRESHOLD,
    price_col: str = "adj_close",
) -> pd.Series:
    """Return True on row t if ANY daily step in (t, t + horizon] has |ret| > threshold.

    Used to exclude jump-contaminated labels without hand-editing any prices.
    """
    if horizon <= 0:
        raise ValueError("horizon must be >= 1")
    if df.empty:
        return pd.Series(False, index=df.index, dtype=bool)
    jumps = detect_jump_dates(df, threshold=threshold, price_col=price_col).to_numpy(dtype=bool)
    n = len(jumps)
    contaminated = np.zeros(n, dtype=bool)
    # Prefix sum of jump flags allows O(n) range check for (t, t + horizon] => indices [t+1 .. min(n-1, t+horizon)]
    prefix = np.concatenate([[0], np.cumsum(jumps.astype(np.int64))])
    for t in range(n):
        hi = min(n, t + horizon + 1)
        lo = min(n, t + 1)
        if prefix[hi] - prefix[lo] > 0:
            contaminated[t] = True
    return pd.Series(contaminated, index=df.index, dtype=bool)


def audit_daily_jumps(
    stocks_dir: Path,
    threshold: float = DAILY_JUMP_THRESHOLD,
    tickers: Iterable[str] | None = None,
) -> dict[str, object]:
    """Audit all daily jumps > threshold across frozen stock CSVs (both adj_close and raw close)."""
    adj_events: list[dict[str, object]] = []
    close_events_count = 0
    adj_tickers: set[str] = set()
    close_tickers: set[str] = set()
    total_rows = 0

    if tickers is not None:
        csv_paths = [stocks_dir / f"{str(t).strip().upper()}.csv" for t in sorted(set(tickers))]
        csv_paths = [p for p in csv_paths if p.is_file()]
    else:
        csv_paths = sorted(stocks_dir.glob("*.csv"))

    for csv_path in csv_paths:
        ticker = csv_path.stem.upper()
        df = pd.read_csv(csv_path)
        if df.empty or "date" not in df.columns:
            continue
        df = df.sort_values("date").reset_index(drop=True)
        total_rows += len(df)

        adj_mask = detect_jump_dates(df, threshold=threshold, price_col="adj_close")
        if adj_mask.any():
            adj_tickers.add(ticker)
            prices = pd.to_numeric(df["adj_close"], errors="coerce")
            prev = prices.shift(1)
            ret = (prices / prev) - 1.0
            for idx in np.flatnonzero(adj_mask.to_numpy()):
                adj_events.append(
                    {
                        "ticker": ticker,
                        "prev_date": str(df.at[idx - 1, "date"]),
                        "date": str(df.at[idx, "date"]),
                        "prev_adj_close": round(float(prev.iat[idx]), 6),
                        "adj_close": round(float(prices.iat[idx]), 6),
                        "ret_pct": round(float(ret.iat[idx]) * 100.0, 2),
                    }
                )

        close_mask = detect_jump_dates(df, threshold=threshold, price_col="close")
        if close_mask.any():
            close_tickers.add(ticker)
            close_events_count += int(close_mask.sum())

    adj_events.sort(key=lambda e: (-abs(float(e["ret_pct"])), str(e["ticker"]), str(e["date"])))
    return {
        "threshold_pct": round(threshold * 100.0, 2),
        "policy": "excluded_from_labels_not_hand_repaired",
        "total_stock_rows_audited": total_rows,
        "adj_close_jump_count": len(adj_events),
        "adj_close_affected_tickers": len(adj_tickers),
        "raw_close_jump_count": close_events_count,
        "raw_close_affected_tickers": len(close_tickers),
        "top_examples": adj_events[:25],
    }


def default_python_binary() -> str:
    if VENV_FUNDAMENTALS_PYTHON.is_file():
        return str(VENV_FUNDAMENTALS_PYTHON)
    return sys.executable


def run_rebuild_chunk(
    series: Sequence[tuple[str, str]],
    target_dir: Path,
    *,
    period: str = "max",
    before_exclusive: str,
    python_binary: str | None = None,
    timeout_seconds: int = 600,
) -> list[dict[str, object]]:
    """Run `quant/rebuild_yfinance_ohlcv.py` in an isolated temp dir, then atomically move CSVs to target_dir."""
    py_bin = python_binary or default_python_binary()
    target_dir.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix="pred1_chunk_") as tmpdir:
        tmp_path = Path(tmpdir)
        cmd = [
            py_bin,
            str(REBUILD_SCRIPT),
            "--output-dir",
            str(tmp_path),
            "--period",
            period,
            "--before",
            before_exclusive,
            "--drop-incomplete-rows",
            "--allow-gaps",
        ]
        for name, symbol in series:
            cmd.extend(["--series", f"{name}={symbol}"])

        proc = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout_seconds)
        stdout = proc.stdout.strip()
        if not stdout:
            return [
                {
                    "name": name,
                    "symbol": symbol,
                    "status": "invalid",
                    "rows": 0,
                    "date_start": None,
                    "date_end": None,
                    "issues": [f"runner_no_output_rc_{proc.returncode}"],
                }
                for name, symbol in series
            ]

        payload = json.loads(stdout)
        records: list[dict[str, object]] = list(payload.get("series", []))
        for rec in records:
            if rec.get("status") == "rebuilt":
                name = str(rec["name"])
                src = tmp_path / f"{name}.csv"
                dst = target_dir / f"{name}.csv"
                if src.is_file():
                    shutil.move(str(src), str(dst))
                    rec["output_path"] = str(dst)
        return records


ChunkRunner = Callable[[Sequence[tuple[str, str]], Path, str, str], list[dict[str, object]]]


def _default_chunk_runner(
    series: Sequence[tuple[str, str]],
    target_dir: Path,
    period: str,
    before_exclusive: str,
) -> list[dict[str, object]]:
    return run_rebuild_chunk(series, target_dir, period=period, before_exclusive=before_exclusive)


def _inspect_existing_csv(csv_path: Path, name: str, symbol: str, freeze_date: str | None = None) -> dict[str, object] | None:
    if not csv_path.is_file() or csv_path.stat().st_size == 0:
        return None
    try:
        df = pd.read_csv(csv_path, usecols=["date"])
    except Exception:
        return None
    if df.empty:
        return None
    date_end = str(df["date"].iloc[-1])
    if freeze_date is not None and date_end > freeze_date:
        return None
    return {
        "name": name,
        "symbol": symbol,
        "status": "rebuilt",
        "rows": int(len(df)),
        "date_start": str(df["date"].iloc[0]),
        "date_end": date_end,
        "issues": ["resumed_existing"],
        "output_path": str(csv_path),
    }


def build_frozen_dataset(
    tickers: Sequence[str],
    freeze_date: str,
    *,
    cache_dir: Path = CACHE_DIR,
    audit_summary_path: Path | None = AUDIT_SUMMARY_PATH,
    chunk_size: int = 20,
    max_workers: int = 4,
    period: str = "max",
    force: bool = False,
    resume: bool = True,
    chunk_runner: ChunkRunner | None = None,
) -> dict[str, object]:
    """Freeze OHLCV dataset for IHSG + all requested tickers into `cache_dir`."""
    manifest_path = cache_dir / "manifest.json"
    if manifest_path.is_file() and not force:
        raise FileExistsError(
            f"Frozen manifest already exists at {manifest_path}. Pass --force to rebuild intentionally."
        )

    runner = chunk_runner or _default_chunk_runner
    before_exclusive = compute_before_exclusive(freeze_date)
    cleaned_tickers = normalize_tickers(tickers)
    stocks_dir = cache_dir / "stocks"
    cache_dir.mkdir(parents=True, exist_ok=True)
    stocks_dir.mkdir(parents=True, exist_ok=True)

    # 1. Fetch IHSG (^JKSE)
    ihsg_csv = cache_dir / "IHSG.csv"
    ihsg_record = _inspect_existing_csv(ihsg_csv, "IHSG", "^JKSE", freeze_date) if (resume and not force) else None
    if ihsg_record is None:
        ihsg_records = runner([("IHSG", "^JKSE")], cache_dir, period, before_exclusive)
        ihsg_record = ihsg_records[0] if ihsg_records else {
            "name": "IHSG",
            "symbol": "^JKSE",
            "status": "invalid",
            "rows": 0,
            "date_start": None,
            "date_end": None,
            "issues": ["missing_ihsg_record"],
        }

    # 2. Fetch all stock tickers in parallel chunks
    records_by_ticker: dict[str, dict[str, object]] = {}
    to_fetch: list[tuple[str, str]] = []
    for code in cleaned_tickers:
        existing = _inspect_existing_csv(stocks_dir / f"{code}.csv", code, f"{code}.JK", freeze_date) if (resume and not force) else None
        if existing is not None:
            records_by_ticker[code] = existing
        else:
            to_fetch.append((code, f"{code}.JK"))

    chunks = [to_fetch[i : i + chunk_size] for i in range(0, len(to_fetch), chunk_size)]
    if chunks:
        workers = max(1, min(max_workers, len(chunks)))
        if workers == 1:
            for chunk in chunks:
                for rec in runner(chunk, stocks_dir, period, before_exclusive):
                    records_by_ticker[str(rec["name"]).upper()] = rec
        else:
            with ThreadPoolExecutor(max_workers=workers) as pool:
                futures = [pool.submit(runner, chunk, stocks_dir, period, before_exclusive) for chunk in chunks]
                for fut in as_completed(futures):
                    for rec in fut.result():
                        records_by_ticker[str(rec["name"]).upper()] = rec

    # 3. Single retry pass for transient fetch_failed errors
    retry_series = [
        (code, f"{code}.JK")
        for code, rec in sorted(records_by_ticker.items())
        if rec.get("status") != "rebuilt"
        and any(str(issue).startswith("fetch_failed") or str(issue).startswith("runner_no_output") for issue in (rec.get("issues") or []))
    ]
    if retry_series:
        for i in range(0, len(retry_series), chunk_size):
            batch = retry_series[i : i + chunk_size]
            for rec in runner(batch, stocks_dir, period, before_exclusive):
                records_by_ticker[str(rec["name"]).upper()] = rec

    # 4. Compute deterministic SHA-256 checksums & date range stats
    file_hashes: dict[str, str] = {}
    succeeded: list[dict[str, object]] = []
    failed: list[dict[str, object]] = []
    gap_flagged_tickers: list[str] = []
    min_date: str | None = None
    max_date: str | None = None

    if ihsg_csv.is_file() and ihsg_record.get("status") == "rebuilt":
        file_hashes["IHSG.csv"] = sha256_file(ihsg_csv)

    for code in cleaned_tickers:
        rec = records_by_ticker.get(code)
        csv_path = stocks_dir / f"{code}.csv"
        if rec and rec.get("status") == "rebuilt" and csv_path.is_file():
            rel = f"stocks/{code}.csv"
            digest = sha256_file(csv_path)
            file_hashes[rel] = digest
            ds = rec.get("date_start")
            de = rec.get("date_end")
            if isinstance(ds, str) and (min_date is None or ds < min_date):
                min_date = ds
            if isinstance(de, str) and (max_date is None or de > max_date):
                max_date = de
            issues = list(rec.get("issues") or [])
            if any(i in ("non_daily_gap_detected", "mixed_frequency_contamination_detected") for i in issues):
                gap_flagged_tickers.append(code)
            succeeded.append(
                {
                    "ticker": code,
                    "rows": int(rec.get("rows") or 0),
                    "date_start": ds,
                    "date_end": de,
                    "sha256": digest,
                    "issues": issues,
                }
            )
        else:
            failed.append(
                {
                    "ticker": code,
                    "issues": list((rec or {}).get("issues") or ["missing_record"]),
                }
            )

    dataset_sha256 = compute_dataset_sha256(file_hashes)
    succeeded_codes = {item["ticker"] for item in succeeded}
    jump_audit = audit_daily_jumps(stocks_dir, threshold=DAILY_JUMP_THRESHOLD, tickers=succeeded_codes)

    missing_official10 = [t for t in OFFICIAL_10_TICKERS if t not in succeeded_codes]

    failure_reasons: dict[str, int] = {}
    for item in failed:
        reason_key = "|".join(str(x) for x in item["issues"]) or "unknown"
        failure_reasons[reason_key] = failure_reasons.get(reason_key, 0) + 1

    manifest: dict[str, object] = {
        "schema_version": 1,
        "freeze_date_inclusive": freeze_date,
        "before_exclusive": before_exclusive,
        "period": period,
        "created_at": datetime.now().astimezone().isoformat(timespec="seconds"),
        "dataset_sha256": dataset_sha256,
        "ihsg": {
            "status": ihsg_record.get("status"),
            "rows": int(ihsg_record.get("rows") or 0),
            "date_start": ihsg_record.get("date_start"),
            "date_end": ihsg_record.get("date_end"),
            "sha256": file_hashes.get("IHSG.csv"),
            "issues": list(ihsg_record.get("issues") or []),
        },
        "universe": {
            "requested_tickers": len(cleaned_tickers),
            "succeeded_tickers": len(succeeded),
            "failed_tickers": len(failed),
            "gap_flagged_tickers": len(gap_flagged_tickers),
            "missing_official10": missing_official10,
            "date_start_min": min_date,
            "date_end_max": max_date,
            "failure_reasons_summary": failure_reasons,
        },
        "daily_jump_audit": jump_audit,
        "limitations": list(MANDATORY_LIMITATIONS),
        "files_sha256": file_hashes,
        "failed": failed,
    }

    manifest_path.write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")

    if audit_summary_path is not None:
        audit_summary_path.parent.mkdir(parents=True, exist_ok=True)
        compact = {k: v for k, v in manifest.items() if k != "files_sha256"}
        compact["files_hashed_count"] = len(file_hashes)
        audit_summary_path.write_text(json.dumps(compact, indent=2) + "\n", encoding="utf-8")

    return manifest


def load_manifest(cache_dir: Path = CACHE_DIR) -> dict[str, object]:
    path = cache_dir / "manifest.json"
    if not path.is_file():
        raise FileNotFoundError(f"Frozen manifest not found at {path}")
    return json.loads(path.read_text(encoding="utf-8"))


def verify_manifest_checksums(cache_dir: Path = CACHE_DIR) -> tuple[bool, list[str]]:
    manifest = load_manifest(cache_dir)
    files_sha: dict[str, str] = dict(manifest.get("files_sha256", {}))
    mismatches: list[str] = []
    for rel, expected in sorted(files_sha.items()):
        path = cache_dir / rel
        if not path.is_file():
            mismatches.append(f"missing:{rel}")
            continue
        actual = sha256_file(path)
        if actual != expected:
            mismatches.append(f"checksum_mismatch:{rel}")

    recomputed = compute_dataset_sha256(files_sha)
    if recomputed != manifest.get("dataset_sha256"):
        mismatches.append("dataset_sha256_mismatch")

    return (len(mismatches) == 0, mismatches)


def _read_frozen_csv(path: Path, freeze_date: str | None = None) -> pd.DataFrame:
    df = pd.read_csv(path)
    df["date"] = pd.to_datetime(df["date"], errors="coerce")
    df = df.dropna(subset=["date"]).sort_values("date").drop_duplicates(subset=["date"], keep="last")
    if freeze_date is not None:
        df = df[df["date"] <= pd.Timestamp(freeze_date)]
    for col in ("open", "high", "low", "close", "adj_close", "volume", "dividends", "splits"):
        if col in df.columns:
            df[col] = pd.to_numeric(df[col], errors="coerce")
    return df.reset_index(drop=True)


def load_ihsg(cache_dir: Path = CACHE_DIR) -> pd.DataFrame:
    manifest = load_manifest(cache_dir)
    freeze_date = str(manifest["freeze_date_inclusive"])
    return _read_frozen_csv(cache_dir / "IHSG.csv", freeze_date=freeze_date)


def load_ticker(ticker: str, cache_dir: Path = CACHE_DIR) -> pd.DataFrame:
    manifest = load_manifest(cache_dir)
    freeze_date = str(manifest["freeze_date_inclusive"])
    code = str(ticker).strip().upper()
    return _read_frozen_csv(cache_dir / "stocks" / f"{code}.csv", freeze_date=freeze_date)


def load_all_tickers(
    cache_dir: Path = CACHE_DIR,
    tickers: Sequence[str] | None = None,
) -> dict[str, pd.DataFrame]:
    manifest = load_manifest(cache_dir)
    freeze_date = str(manifest["freeze_date_inclusive"])
    wanted = {t.strip().upper() for t in tickers} if tickers is not None else None
    files_sha: dict[str, str] = dict(manifest.get("files_sha256", {}))
    frames: dict[str, pd.DataFrame] = {}
    for rel in sorted(files_sha):
        if not rel.startswith("stocks/") or not rel.endswith(".csv"):
            continue
        code = Path(rel).stem.upper()
        if wanted is not None and code not in wanted:
            continue
        csv_path = cache_dir / rel
        if csv_path.is_file():
            frames[code] = _read_frozen_csv(csv_path, freeze_date=freeze_date)
    return frames


def main(argv: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Build or verify PRED1 T4 frozen OHLCV research cache.")
    parser.add_argument("--freeze-date", default=date.today().isoformat(), help="Inclusive freeze date YYYY-MM-DD.")
    parser.add_argument("--cache-dir", default=str(CACHE_DIR), help="Cache output directory.")
    parser.add_argument("--tickers-file", default=None, help="Optional newline-delimited ticker list (instead of MySQL).")
    parser.add_argument("--chunk-size", type=int, default=20)
    parser.add_argument("--workers", type=int, default=4)
    parser.add_argument("--force", action="store_true", help="Overwrite existing frozen manifest.")
    parser.add_argument("--no-resume", action="store_true", help="Re-fetch existing CSVs instead of resuming.")
    parser.add_argument("--verify", action="store_true", help="Verify SHA-256 checksums of an existing frozen cache.")
    args = parser.parse_args(argv)

    cache_dir = Path(args.cache_dir)
    if args.verify:
        ok, mismatches = verify_manifest_checksums(cache_dir)
        manifest = load_manifest(cache_dir)
        print(
            json.dumps(
                {
                    "verified": ok,
                    "dataset_sha256": manifest.get("dataset_sha256"),
                    "files_checked": len(manifest.get("files_sha256", {})),
                    "mismatches": mismatches,
                },
                indent=2,
            )
        )
        return 0 if ok else 1

    if args.tickers_file:
        raw_tickers = Path(args.tickers_file).read_text(encoding="utf-8").splitlines()
        tickers = normalize_tickers(raw_tickers)
    else:
        tickers = fetch_idx_tickers_from_db()

    audit_summary_path = AUDIT_SUMMARY_PATH if cache_dir.resolve() == CACHE_DIR.resolve() else None
    manifest = build_frozen_dataset(
        tickers=tickers,
        freeze_date=args.freeze_date,
        cache_dir=cache_dir,
        audit_summary_path=audit_summary_path,
        chunk_size=args.chunk_size,
        max_workers=args.workers,
        force=args.force,
        resume=not args.no_resume,
    )
    summary = {k: v for k, v in manifest.items() if k != "files_sha256"}
    summary["files_hashed_count"] = len(manifest.get("files_sha256", {}))
    print(json.dumps(summary, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
