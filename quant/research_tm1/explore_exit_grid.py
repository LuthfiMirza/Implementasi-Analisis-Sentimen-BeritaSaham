"""EKSPLORASI (bukan uji terkunci): banyak variasi cara jual pada sinyal S1/S2/S6/S8, data beku TM1."""
import itertools, sys, time
import numpy as np, pandas as pd
sys.path.insert(0, 'quant/research_tm1')
import data as D, engine as E, signals as S

def gen_exit(op, hi, lo, cl, e, sl, act, pb, lock, max_hold):
    entry = cl[e]; stop = entry * (1 - sl) if sl else -1; peak = entry; locked = False
    for d in range(e + 1, len(cl)):
        if cl[d] <= stop: return d, float(cl[d]), 'stop'
        if locked and lo[d] <= entry * (1 + lock[1]): return d, float(min(op[d], entry * (1 + lock[1]))), 'lock'
        if act is not None and peak >= entry * (1 + act) and lo[d] <= peak * (1 - pb):
            return d, float(min(op[d], peak * (1 - pb))), 'trail'
        peak = max(peak, hi[d])
        if lock and peak >= entry * (1 + lock[0]): locked = True
        if max_hold and d - e >= max_hold: return d, float(cl[d]), 'time'
    return None

orig = E.run_exit
def run_exit(g, arr, e, spec):
    if spec[0] == 'gen': return gen_exit(arr['open'], arr['high'], arr['low'], arr['close'], e, *spec[1:])
    return orig(g, arr, e, spec)
E.run_exit = run_exit

frames = {t: S.indicators(g) for t, g in D.ticker_frames().items()}
SL = [0.035, 0.05, 0.08, None]
TR = [(0.02, 0.02), (0.03, 0.02), (0.03, 0.03), (0.05, 0.03), (0.05, 0.05), (0.10, 0.05), (None, None)]
LOCK = [None, (0.03, 0.01)]
HOLD = [3, 5, 10, 20]
rows = []
for key, uni in [('S1', 'asal'), ('S2', 'asal'), ('S1', 'luas'), ('S6', 'luas'), ('S8', 'luas')]:
    t0 = time.time()
    for sl, (act, pb), lock, mh in itertools.product(SL, TR, LOCK, HOLD):
        if act is None and lock is None and sl is None and False: pass
        tr, _ = E.strategy_trades(key, frames, uni, exit_spec=('gen', sl, act, pb, lock, mh))
        if not len(tr): continue
        n = tr.net.to_numpy()
        p1, p2 = tr.period == 'P1', tr.period == 'P2'
        rows.append(dict(strat=f'{key}_{uni}', sl=sl or 0, act=act or 0, pb=pb or 0, lock=bool(lock), hold=mh, n=len(n),
                         avg=n.mean(), p1=n[p1].mean(), p2=n[p2].mean(), pf=E.profit_factor(n), win=(n > 0).mean()))
    print(key, uni, round(time.time() - t0), 's', flush=True)
r = pd.DataFrame(rows); r.to_csv(sys.argv[1], index=False)
pd.set_option('display.width', 220)
for s, g in r.groupby('strat', sort=False):
    both = g[(g.p1 > 0) & (g.p2 > 0)]
    print(f"\n### {s}: {len(g)} variasi | positif P1&P2: {len(both)} | rata semua variasi {g.avg.mean()*100:+.2f}% | terbaik {g.avg.max()*100:+.2f}% terburuk {g.avg.min()*100:+.2f}%")
    base = g[(g.sl == 0.035) & (g.act == 0.02) & (g.pb == 0.02) & (~g.lock) & (g.hold == 10)]
    print('  aturan sekarang (SL3.5 TS2/2 10h):', (base[['avg', 'p1', 'p2', 'pf', 'win']] * [100, 100, 100, 1, 100]).round(2).to_dict('records'))
    for col in ['sl', 'act', 'lock', 'hold']:
        print(f'  per {col}:', g.groupby(col).avg.mean().mul(100).round(2).to_dict())
    print(g.sort_values('avg', ascending=False).head(5)[['sl', 'act', 'pb', 'lock', 'hold', 'n', 'avg', 'p1', 'p2', 'pf', 'win']].round(4).to_string(index=False))
