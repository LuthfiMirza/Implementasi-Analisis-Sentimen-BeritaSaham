"""TM1 data: satu snapshot beku (amandemen TM1-A1 §A1.1). Read-only terhadap DB."""
from __future__ import annotations

import hashlib
import sys
from pathlib import Path

import pandas as pd

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
sys.path.insert(0, str(ROOT / "quant" / "research_r1"))
import load_data as L  # noqa: E402

FREEZE = "2026-12-02"
SNAPSHOT = HERE / "cache" / "prices_frozen.csv"
IHSG_SNAPSHOT = HERE / "cache" / "ihsg_frozen.csv"


def build_snapshot() -> pd.DataFrame:
    conn = L.get_conn()
    try:
        with conn.cursor() as cur:
            cur.execute("""SELECT s.code ticker, DATE_FORMAT(sp.price_date,'%%Y-%%m-%%d') date,
                                  sp.open, sp.high, sp.low, sp.close, sp.volume
                           FROM stock_prices sp JOIN stocks s ON s.id = sp.stock_id
                           WHERE sp.source = 'yahoo_history_incremental' AND sp.price_date < DATE_ADD(%s, INTERVAL 1 DAY)
                           ORDER BY s.code, sp.price_date""", (FREEZE,))
            df = pd.DataFrame(cur.fetchall())
    finally:
        conn.close()
    for c in ["open", "high", "low", "close", "volume"]:
        df[c] = pd.to_numeric(df[c], errors="coerce")
    df = df.drop_duplicates(["ticker", "date"], keep="last").sort_values(["ticker", "date"])
    df = L.apply_price_adjustments(df, write_cache=False)  # jangan menulis cache riset R1
    SNAPSHOT.parent.mkdir(parents=True, exist_ok=True)
    df.to_csv(SNAPSHOT, index=False)
    return df


def sha256(path: Path = SNAPSHOT) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def load_ihsg() -> pd.DataFrame:
    """IHSG beku <= FREEZE: sumber R5 (s/d 30 Nov) + yfinance ^JKSE untuk sisa hari."""
    if not IHSG_SNAPSHOT.is_file():
        import yfinance as yf

        sys.path.insert(0, str(ROOT / "quant" / "research_r5"))
        import trend_market as TM

        old = TM.load_ihsg()
        y = yf.download("^JKSE", start="2026-11-01", end="2026-12-03", progress=False, auto_adjust=False)
        y.columns = [c[0] if isinstance(c, tuple) else c for c in y.columns]
        y = y.reset_index().rename(columns=str.lower)[["date", "open", "high", "low", "close", "volume"]]
        df = pd.concat([old, y[y.date > old.date.max()]], ignore_index=True)
        df = df[df.date <= FREEZE]
        if df.date.max() < pd.Timestamp(FREEZE):
            raise RuntimeError(f"IHSG hanya sampai {df.date.max().date()}, butuh {FREEZE}")
        IHSG_SNAPSHOT.parent.mkdir(parents=True, exist_ok=True)
        df.to_csv(IHSG_SNAPSHOT, index=False)
    return pd.read_csv(IHSG_SNAPSHOT, parse_dates=["date"])


def load_prices() -> pd.DataFrame:
    """Selalu baca snapshot; dibuat sekali, tidak pernah ditimpa otomatis."""
    if not SNAPSHOT.is_file():
        build_snapshot()
    df = pd.read_csv(SNAPSHOT)
    df["date"] = df["date"].astype(str)
    return df


def ticker_frames(px: pd.DataFrame | None = None) -> dict[str, pd.DataFrame]:
    px = load_prices() if px is None else px
    return {str(t): g.sort_values("date").reset_index(drop=True) for t, g in px.groupby("ticker")}


if __name__ == "__main__":
    d = load_prices()
    print(f"baris={len(d)} saham={d.ticker.nunique()} {d.date.min()} -> {d.date.max()}\nsha256={sha256()}")
