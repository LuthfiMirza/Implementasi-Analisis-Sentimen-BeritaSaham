# Aturan repo day-trader-skill (ORB 15 mnt, close di atas range, stop tengah range, target 1R/2R, flat 15:45)
# diuji di bar 5m IDX. Long only, 1 trigger/saham/hari, masuk <=15:00, stop dicek dulu bila satu bar kena dua-duanya.
import pandas as pd, numpy as np, pymysql, warnings; warnings.filterwarnings("ignore")
con=pymysql.connect(host="127.0.0.1",user="root",db="sentimena_dashboard")
df=pd.read_sql("""SELECT stock_code t,bar_time,open,high,low,close,volume FROM intraday_prices
 WHERE `interval`='5m' AND stock_code<>'COMPOSITE' AND bar_time<'2026-12-03'""",con)
for c in ["open","high","low","close","volume"]: df[c]=df[c].astype(float)
df["d"]=df.bar_time.dt.date; df["m"]=df.bar_time.dt.hour*60+df.bar_time.dt.minute
df=df[df.m<=945].sort_values(["t","bar_time"])
res={1:[],2:[]}
for (t,d),g in df.groupby(["t","d"]):
    r=g[g.m<555]
    if len(r)<3 or (g.close*g.volume).sum()<10e9: continue   # likuiditas hari itu (sedikit lookahead, menguntungkan aturan)
    hi,lo=r.high.max(),r.low.min()
    H,L,C,M=g.high.values,g.low.values,g.close.values,g.m.values
    idx=np.where((M>=555)&(M<=900)&(C>hi))[0]
    if not len(idx): continue
    i=idx[0]; e=C[i]; stop=(hi+lo)/2; risk=e-stop
    if risk/e<0.0005: continue
    for R in (1,2):
        tg=e+R*risk; x=C[-1]; why="flat"
        for j in range(i+1,len(g)):
            if L[j]<=stop: x=min(stop,g.open.values[j]); why="stop"; break
            if H[j]>=tg: x=tg; why="target"; break
        res[R].append(dict(t=t,d=d,gross=(x/e-1)*100,risk=risk/e*100,why=why))
print("periode:",df.d.min(),"s/d",df.d.max())
for R,v in res.items():
    X=pd.DataFrame(v)
    print(f"\nTarget {R}R: n={len(X)} saham={X.t.nunique()} median risiko={X.risk.median():.2f}%")
    print((X.why.value_counts(normalize=True)*100).round(1).to_dict())
    for fee in (0,0.4,0.8):
        n=X.gross-fee; day=n.groupby(X.d).mean()
        print(f"  biaya {fee}%: net/trade {n.mean():+.2f}% win {(n>0).mean()*100:.1f}% PF {n[n>0].sum()/-n[n<=0].sum():.2f} | per tanggal {day.mean():+.2f}% t={day.mean()/(day.std()/len(day)**.5):+.2f} (n={len(day)})")
