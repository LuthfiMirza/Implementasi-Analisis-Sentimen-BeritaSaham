import pandas as pd, numpy as np, pymysql, warnings
warnings.filterwarnings("ignore")
pd.set_option("display.width", 250); pd.set_option("display.max_columns", 40); pd.set_option("display.max_rows", 200)

TICKERS = ["ENRG","RAJA","BUMI","DEWA","BRPT","TINS","ESSA","PTRO","UNVR","SMGR","INET","PSAB","DSSA",
           "BBCA","TLKM","BMRI","ASII","BBRI","ICBP","CENT","INDF","PACK"]
FEE = 0.8  # % roundtrip, sama dengan honest_fee_pct proyek

con = pymysql.connect(host="127.0.0.1", user="root", db="sentimena_dashboard")
q = f"""SELECT stock_code, bar_time, open, high, low, close, volume FROM intraday_prices
WHERE `interval`='15m' AND stock_code IN ({','.join("'"+t+"'" for t in TICKERS+['COMPOSITE'])})
AND SECOND(bar_time)=0 AND MINUTE(bar_time)%15=0 AND DATE(bar_time) < '2026-12-01'"""
df = pd.read_sql(q, con)
for c in ["open","high","low","close"]: df[c] = df[c].astype(float)
df["date"] = df.bar_time.dt.date
df["slot"] = df.bar_time.dt.strftime("%H:%M")
df = df.sort_values(["stock_code","bar_time"])

ihsg = df[df.stock_code=="COMPOSITE"]
df = df[df.stock_code!="COMPOSITE"]

# ---------- 1. ringkasan harian ----------
rows = []
for (t, d), g in df.groupby(["stock_code","date"]):
    g = g[g.slot <= "15:45"]  # 16:00 = closing auction, dipisah
    if len(g) < 10: continue
    i_lo = g.low.values.argmin(); i_hi = g.high.values.argmax()
    lo, hi = g.low.min(), g.high.max()
    rows.append(dict(t=t, date=d, o=g.open.iloc[0], h=hi, l=lo, c=g.close.iloc[-1],
                     lo_slot=g.slot.iloc[i_lo], hi_slot=g.slot.iloc[i_hi],
                     low_first=i_lo < i_hi, range_pct=(hi-lo)/lo*100,
                     vol=g.volume.sum(), vol_open=g.volume.iloc[:2].sum()))
D = pd.DataFrame(rows).sort_values(["t","date"])
D["prev_c"] = D.groupby("t").c.shift(1)
D["gap"] = (D.o/D.prev_c-1)*100
D["ret_day"] = (D.c/D.prev_c-1)*100
D["oc"] = (D.c/D.o-1)*100

print("=== 1. JAM TERBENTUKNYA LOW & HIGH HARIAN (semua saham, % hari) ===")
dist = pd.concat([D.lo_slot.value_counts(normalize=True).rename("LOW%"),
                  D.hi_slot.value_counts(normalize=True).rename("HIGH%")], axis=1).fillna(0).sort_index()*100
print(dist.round(1))
print(f"\nHari dengan LOW terjadi duluan sebelum HIGH: {D.low_first.mean()*100:.1f}%  (n={len(D)} saham-hari)")

print("\n=== 2. PER SAHAM: rentang harian & jam low/high paling sering ===")
per = D.groupby("t").agg(hari=("date","count"), range_med=("range_pct","median"),
        low_first=("low_first","mean"), lo_mode=("lo_slot", lambda s: s.mode()[0]),
        hi_mode=("hi_slot", lambda s: s.mode()[0]),
        lo_09=("lo_slot", lambda s: (s<"09:30").mean()), hi_09=("hi_slot", lambda s: (s<"09:30").mean()),
        oc_mean=("oc","mean"))
per["low_first"]*=100; per["lo_09"]*=100; per["hi_09"]*=100
print(per.round(2).sort_values("range_med", ascending=False))

# ---------- 3. apa yg beda di hari "low duluan lalu naik besar" ----------
D["up_day"] = D.low_first & ((D.c/D.l-1)*100 >= 3)
print("\n=== 3. HARI 'TURUN DULU LALU NAIK >=3% DARI LOW SAMPAI CLOSE' vs LAINNYA ===")
print("(fitur yang SUDAH diketahui pagi hari)")
first = df[df.slot.isin(["09:00","09:15"])].groupby(["stock_code","date"]).agg(
    o=("open","first"), c30=("close","last"), v30=("volume","sum")).reset_index()
first["ret30"] = (first.c30/first.o-1)*100
D2 = D.merge(first[["stock_code","date","ret30","v30"]], left_on=["t","date"], right_on=["stock_code","date"])
D2["v30_rel"] = D2.v30 / D2.groupby("t").v30.transform(lambda s: s.shift(1).rolling(20, min_periods=5).mean())
D2["prev_ret"] = D2.groupby("t").ret_day.shift(1)
print(D2.groupby("up_day")[["gap","ret30","v30_rel","prev_ret"]].median().round(2))
print(D2.up_day.value_counts())

# ---------- 4. uji strategi entry JUJUR (pakai info yg sudah ada saat entry) ----------
def bar(t, d, s):
    g = df[(df.stock_code==t)&(df.date==d)&(df.slot==s)]
    return None if g.empty else g.iloc[0]

idx = df.set_index(["stock_code","date","slot"]).sort_index()
def px(t,d,s,col):
    try: return float(idx.loc[(t,d,s), col])
    except KeyError: return np.nan

res = []
for r in D2.itertuples():
    t, d = r.t, r.date
    o = r.o; c1545 = px(t,d,"15:45","close")
    c0915 = px(t,d,"09:15","close"); c1000 = px(t,d,"10:00","close")
    o1330 = px(t,d,"13:30","open"); c1145 = px(t,d,"11:45","close")
    g = df[(df.stock_code==t)&(df.date==d)]
    or_hi = g[g.slot.isin(["09:00","09:15"])].high.max()
    # ORB: entry di close bar pertama yg close > range 30m pertama
    later = g[(g.slot>="09:30")&(g.slot<="14:30")]
    brk = later[later.close > or_hi]
    orb = (c1545/brk.close.iloc[0]-1)*100 if len(brk) else np.nan
    res.append(dict(t=t, date=d,
        A_buy0915_all=(c1545/c0915-1)*100,
        B_dip_10am=(c1545/c1000-1)*100 if (c1000/o-1)*100 <= -2 else np.nan,
        C_gapdown_buy0915=(c1545/c0915-1)*100 if r.gap <= -2 else np.nan,
        D_orb=orb,
        E_sesi2_after_red_morning=(c1545/o1330-1)*100 if (c1145/o-1)*100 <= -1.5 else np.nan,
        HINDSIGHT_low_to_close=(r.c/r.l-1)*100))
R = pd.DataFrame(res)
print("\n=== 4. UJI ENTRY INTRADAY (exit 15:45, biaya 0,8% roundtrip) ===")
out = []
for col in [c for c in R.columns if c not in ("t","date")]:
    s = R[col].dropna()
    net = s - FEE
    out.append(dict(strategi=col, n=len(s), gross_avg=s.mean(), net_avg=net.mean(),
                    win_net=(net>0).mean()*100, t_stat=net.mean()/(net.std()/np.sqrt(len(net))) if len(net)>2 else np.nan))
print(pd.DataFrame(out).round(2).to_string(index=False))

# split waktu: paruh awal vs akhir untuk cek stabilitas
R["half"] = np.where(pd.to_datetime(R.date) < pd.Timestamp("2026-10-15"), "Aug-Oct14", "Oct15-Nov")
print("\nStabilitas (net avg per paruh periode):")
print(R.drop(columns=["t","date"]).groupby("half").apply(lambda x: (x.drop(columns="half")-FEE).mean()).round(2).T)

# ---------- 5. posisi entry trades nyata/simulasi di rentang harian ----------
tr = pd.read_sql("SELECT ticker t, entry_date date, entry_price, strategy_label, is_real FROM trades WHERE entry_date>='2026-08-26' AND entry_date<'2026-12-01'", con)
tr["entry_price"] = tr.entry_price.astype(float)
tr["date"] = pd.to_datetime(tr.date).dt.date
M = tr.merge(D[["t","date","h","l","c","lo_slot","hi_slot","range_pct"]], on=["t","date"])
M["pos_in_range"] = (M.entry_price-M.l)/(M.h-M.l).replace(0,np.nan)
M["entry_vs_low"] = (M.entry_price/M.l-1)*100
print("\n=== 5. ENTRY TRADES (simulasi+riil) DIBANDING LOW/HIGH HARI ITU ===")
print("pos_in_range: 0 = beli pas di low, 1 = beli pas di high")
print(M.groupby("strategy_label")[["pos_in_range","entry_vs_low","range_pct"]].agg(["median","count"]).round(2))
print(M[M.is_real==1][["t","date","entry_price","l","h","lo_slot","hi_slot","pos_in_range"]])
D.to_csv("output/research_il/daily_lowhigh.csv", index=False)
