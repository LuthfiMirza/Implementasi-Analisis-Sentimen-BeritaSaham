"""OD1: tarik data (DB read-only + Yahoo 1 menit). Tidak menulis ke database."""
import io, subprocess, time, datetime as dt
from pathlib import Path
import pandas as pd, yfinance as yf

OUT = Path(__file__).resolve().parent / "data"
MYSQL = ["/Applications/XAMPP/xamppfiles/bin/mysql", "-uroot", "-h127.0.0.1", "sentimena_dashboard", "-B", "-e"]

def q(sql):
    return pd.read_csv(io.StringIO(subprocess.run(MYSQL + [sql], capture_output=True, text=True, check=True).stdout), sep="\t")

daily = q("select s.code ticker, date(p.price_date) date, p.open, p.high, p.low, p.close, p.volume from stock_prices p "
          "join stocks s on s.id=p.stock_id where p.source='yahoo_history_incremental' and p.volume>0 order by 1,2")
daily.to_csv(OUT / "daily.csv", index=False)
m5 = q("select stock_code ticker, bar_time, open, high, low, close, volume from intraday_prices "
       "where `interval`='5m' order by 1,2")
m5.to_csv(OUT / "m5.csv", index=False)
print("harian", len(daily), daily.ticker.nunique(), daily.date.min(), daily.date.max())
print("5m", len(m5), m5.ticker.nunique(), m5.bar_time.min(), m5.bar_time.max())

# kelompok likuid sekarang (untuk 1 menit): rata-rata nilai transaksi 20 hari terakhir >= 30 M
daily["val"] = daily.close * daily.volume
liq = daily.groupby("ticker").tail(20).groupby("ticker").val.mean()
tickers = sorted(set(liq[liq >= 30e9].index) | {"BUMI"})
print("saham likuid untuk 1m:", len(tickers))
frames, end = [], dt.date.today() + dt.timedelta(days=1)
for i in range(4):  # 4 potongan x 7 hari
    b = end - dt.timedelta(days=7 * (i + 1)); e = end - dt.timedelta(days=7 * i)
    if (dt.date.today() - b).days > 29:
        b = dt.date.today() - dt.timedelta(days=29)
    raw = yf.download([t + ".JK" for t in tickers], start=b, end=e, interval="1m", group_by="ticker",
                      auto_adjust=False, progress=False, threads=True)
    for t in tickers:
        if t + ".JK" in raw.columns.get_level_values(0):
            g = raw[t + ".JK"].dropna(subset=["Close"])
            if len(g):
                g = g.rename(columns=str.lower)[["open", "high", "low", "close", "volume"]]
                g.index = g.index.tz_convert("Asia/Jakarta").tz_localize(None)
                frames.append(g.assign(ticker=t, bar_time=g.index))
    time.sleep(1)
m1 = pd.concat(frames).drop_duplicates(["ticker", "bar_time"]).sort_values(["ticker", "bar_time"])
m1.to_csv(OUT / "m1.csv", index=False)
print("1m", len(m1), m1.ticker.nunique(), m1.bar_time.min(), m1.bar_time.max(), "BUMI hari:", m1[m1.ticker == "BUMI"].bar_time.dt.date.nunique())
