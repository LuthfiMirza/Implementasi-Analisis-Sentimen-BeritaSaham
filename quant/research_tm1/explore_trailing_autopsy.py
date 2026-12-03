import sys
import numpy as np, pandas as pd
sys.path.insert(0, 'quant/research_tm1'); sys.path.insert(0, 'quant/research_r1')
import data as D, load_data as L
conn = L.get_conn()
with conn.cursor() as c:
    c.execute("""SELECT ticker, strategy_label s, DATE_FORMAT(entry_date,'%%Y-%%m-%%d') ed, entry_price ep, honest_exit_price xp,
                 honest_result r, honest_pnl_percent g, DATE_FORMAT(honest_exit_at,'%%Y-%%m-%%d %%H:%%i') xat
                 FROM trades WHERE honest_method='exit_engine_v1_15m' AND honest_result IS NOT NULL""", ())
    tr = pd.DataFrame(c.fetchall())
    c.execute("""SELECT stock_code t, bar_time, high, low, close FROM intraday_prices WHERE `interval`='15m'
                 AND bar_time>='2026-08-20' AND MINUTE(bar_time)%%15=0 AND SECOND(bar_time)=0""", ())
    bars = pd.DataFrame(c.fetchall())
conn.close()
for k in ['ep', 'xp', 'g']: tr[k] = tr[k].astype(float)
for k in ['high', 'low', 'close']: bars[k] = bars[k].astype(float)
bars['bar_time'] = pd.to_datetime(bars.bar_time)
fr = D.ticker_frames()
rows = []
for r in tr.itertuples():
    b = bars[(bars.t == r.ticker) & (bars.bar_time.dt.strftime('%Y-%m-%d') > r.ed) & (bars.bar_time <= pd.Timestamp(r.xat))]
    peak = b.high.max() / r.ep - 1 if len(b) else np.nan
    g = fr.get(r.ticker)
    after = {}
    if g is not None:
        dates = g.date.tolist()
        if r.ed in dates:
            i = dates.index(r.ed); xd = r.xat[:10]
            if abs(g.close.iloc[i] / r.ep - 1) > 0.03: continue  # skala harga beda (koreksi split)
            j = dates.index(xd) if xd in dates else None
            for h in (5, 10, 20):
                after[f'hold{h}'] = g.close.iloc[i + h] / r.ep - 1 if i + h < len(g) else np.nan
            if j is not None and j + 10 < len(g):
                after['max10_setelah_jual'] = g.high.iloc[j + 1:j + 11].max() / r.xp - 1
                after['close10_setelah_jual'] = g.close.iloc[j + 10] / r.xp - 1
    rows.append(dict(ticker=r.ticker, s=r.s, r=r.r, gross=r.g / 100, peak=peak, **after))
x = pd.DataFrame(rows)
x['net'] = x.gross - 0.008
pd.set_option('display.width', 200)
print('JUMLAH', len(x), 'net rata %.2f%%' % (x.net.mean() * 100))
for res, gr in x.groupby('r'):
    print(f"\n== {res} n={len(gr)}")
    print('  gross rata %.2f%%  net %.2f%%  median gross %.2f%%' % (gr.gross.mean()*100, gr.net.mean()*100, gr.gross.median()*100))
    print('  puncak sebelum jual: rata %.2f%%  median %.2f%%' % (gr.peak.mean()*100, gr.peak.median()*100))
    if res == 'trailing_stop':
        bins = pd.cut(gr.peak, [-1, 0.03, 0.05, 0.10, 9], labels=['puncak 2-3%', '3-5%', '5-10%', '>10%'])
        print(gr.groupby(bins, observed=True).agg(n=('net', 'size'), puncak=('peak', 'mean'), gross=('gross', 'mean'), net=('net', 'mean')).mul([1, 100, 100, 100]).round(2))
        print('  net<=0 meski kena trailing: %d dari %d' % ((gr.net <= 0).sum(), len(gr)))
    if res == 'stop_loss':
        print('  rugi lebih dari 3,5%%: %d dari %d' % ((gr.gross < -0.035).sum(), len(gr)))
    for k in ['max10_setelah_jual', 'close10_setelah_jual', 'hold5', 'hold10', 'hold20']:
        if k in gr: print(f'  {k:22s} rata {gr[k].mean()*100:+.2f}%  median {gr[k].median()*100:+.2f}%  n={gr[k].notna().sum()}')
print('\nSEMUA trade kalau ditahan saja (gross): ', {h: round(x[f"hold{h}"].mean()*100, 2) for h in (5, 10, 20)}, 'n', x.hold10.notna().sum())
x.to_csv(sys.argv[1], index=False)
