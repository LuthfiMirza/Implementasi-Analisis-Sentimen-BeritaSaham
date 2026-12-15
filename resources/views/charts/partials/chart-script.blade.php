{{-- Komponen Alpine tradeDetailChart (cfg.stockMode = laman Lab Pola tanpa trade). --}}
<script src="{{ asset('vendor/lightweight-charts.standalone.production.js') }}"></script>
<script>
function tradeDetailChart(cfg) {
  const INDICATOR_STORE = 'tradeChart.indicators.v1';
  const DEFAULT_INDICATORS = { ma20: true, ma50: false, ma200: false, bb: false, volume: true, rsi: true, macd: true };
  const loadIndicators = () => {
    try {
      const saved = JSON.parse(localStorage.getItem(INDICATOR_STORE) || 'null');
      return saved && typeof saved === 'object' ? { ...DEFAULT_INDICATORS, ...saved } : { ...DEFAULT_INDICATORS };
    } catch (e) {
      return { ...DEFAULT_INDICATORS };
    }
  };

  // Referensi series & garis harga disimpan di luar objek Alpine (tidak perlu reaktif)
  let feeds = [];
  let priceLines = [];
  let patternLines = [];
  let shapeSeries = [];
  let shapeChart = null;
  // Garis stop per tanda Beli dipakai ulang. Series TIDAK boleh disimpan di state Alpine: lewat proxy,
  // library tidak mengenalinya saat removeSeries sehingga garis lama menumpuk tiap penyegaran.
  let trailLines = new Map(); // id tanda -> { series, sig }
  let trailChart = null;
  let trailBusy = false;
  let trailAgain = false;
  let trailBody = '';
  let lastLiveAt = 0;
  const valueMaps = new WeakMap(); // array indikator -> Map(waktu -> nilai)
  // Objek chart/series jangan dibungkus proxy reaktif Alpine
  const unwrapped = (o) => Object.defineProperty(o, '__v_skip', { value: true });

  return {
    tradeId: cfg.tradeId ?? null,
    ticker: cfg.ticker,
    isOpen: cfg.isOpen,
    chartDataUrl: cfg.chartDataUrl,
    quoteUrl: cfg.quoteUrl,
    payload: cfg.initialPayload,
    timeframe: cfg.initialPayload.timeframe || '1d',
    hasIntraday: !!cfg.initialPayload.has_intraday,
    available: cfg.initialPayload.available_timeframes || { '1d': true, '15m': !!cfg.initialPayload.has_intraday },
    fallbackNotice: !!cfg.initialPayload.fallback_to_daily,
    levels: cfg.initialPayload.levels,
    loading: false,
    chartError: null,
    showCloseModal: false,
    hover: null,
    stockMode: !!cfg.stockMode,
    activeRange: cfg.stockMode ? '3M' : 'trade',
    showSwings: (() => { try { return localStorage.getItem('chart.swings') === '1'; } catch (e) { return false; } })(),
showDayExtremes: (() => { try { return localStorage.getItem('chart.dayExtremes') === '1'; } catch (e) { return false; } })(),
showPatterns: (() => { try { return localStorage.getItem('chart.patterns') === '1'; } catch (e) { return false; } })(),
    showShapes: (() => { try { return localStorage.getItem('chart.shapes') === '1'; } catch (e) { return false; } })(),
    patternGuide: @js(\App\Services\Trading\ChartPatternGuide::all()),
    showShapeHistory: false,
    selectedShapeId: null,
    calcPrice: '',
    calcLots: 10,
    indicators: loadIndicators(),
    fullscreen: false,
    nativeFullscreen: false,
    annotationsUrl: cfg.annotationsUrl,
    trailingUrl: cfg.trailingUrl,
    positionsUrl: cfg.positionsUrl,
    positionResults: {},
    magnet: (() => { try { return localStorage.getItem('chart.magnet') !== '0'; } catch (e) { return true; } })(),
    ruler: (() => { try { return localStorage.getItem('chart.ruler') !== '0'; } catch (e) { return true; } })(),
    trailPct: (() => { try { return Number(localStorage.getItem('chart.trailPct')) || 5; } catch (e) { return 5; } })(),
    trailTrigger: (() => { try { return localStorage.getItem('chart.trailTrigger') || 'low'; } catch (e) { return 'low'; } })(),
    trailTiered: (() => { try { return localStorage.getItem('chart.trailTiered') !== '0'; } catch (e) { return true; } })(),
    tightAfter: (() => { try { return Number(localStorage.getItem('chart.tightAfter')) || 10; } catch (e) { return 10; } })(),
    tightPct: (() => { try { return Number(localStorage.getItem('chart.tightPct')) || 2.5; } catch (e) { return 2.5; } })(),
    trailActivate: (() => { try { return localStorage.getItem('chart.trailActivate') === '1'; } catch (e) { return false; } })(),
    activateAt: (() => { try { return Number(localStorage.getItem('chart.activateAt')) || 1; } catch (e) { return 1; } })(),
    preSl: (() => { try { const v = localStorage.getItem('chart.preSl'); return v === null ? 2 : (v === '' ? '' : Number(v)); } catch (e) { return 2; } })(),
    breakeven: (() => { try { return localStorage.getItem('chart.breakeven') === '1'; } catch (e) { return false; } })(),
    trailing: {},
    lockedResults: {},
    lockedRule: cfg.lockedRule || null,
    focusBuyId: null,
    rulerTip: null,
    csrf: cfg.csrf,
    annotateMode: null,
    annotations: [],
    lastClose: null,
    annotationError: '',
    baseMarkers: [],
    selectedPositionId: null,
    pendingDeleteId: null,
    noteDraft: '',
    posDrag: null,
    _posRaf: null,
    liveStatusText: 'Menunggu quote...',
    livePrice: null,
    pollTimer: null,
    liveOn: (() => { try { return localStorage.getItem('chart.live') !== '0'; } catch (e) { return true; } })(),
    liveInfo: '',
    liveBusy: false,
    resizeHandler: null,
    keyHandler: null,

    timeframeOptions: [
      { key: '5m', label: '5m', title: '5 menit' },
      { key: '15m', label: '15m', title: '15 menit' },
      { key: '1h', label: '1H', title: '1 jam (gabungan bar 15 menit)' },
      { key: '1d', label: '1D', title: 'Harian' },
      { key: '1w', label: '1W', title: 'Mingguan (gabungan harian)' },
    ],
    indicatorOptions: [
      { key: 'ma20', label: 'MA20', color: '#f59e0b' },
      { key: 'ma50', label: 'MA50', color: '#a3e635' },
      { key: 'ma200', label: 'MA200', color: '#e879f9' },
      { key: 'bb', label: 'Bollinger', color: 'rgba(56,189,248,0.8)' },
      { key: 'volume', label: 'Volume', color: 'rgba(148,163,184,0.8)' },
      { key: 'rsi', label: 'RSI', color: '#a78bfa' },
      { key: 'macd', label: 'MACD', color: '#38bdf8' },
    ],

    // Chart instances
    mainChart: null,
    rsiChart: null,
    macdChart: null,
    candleSeries: null,
    rsiSeries: null,
    macdLineSeries: null,
    candleIndex: null,
    newsByTime: null,

    get isIntraday() {
      return ['5m', '15m', '1h'].includes(this.timeframe);
    },

    get timeframeLabel() {
      return ({ '5m': '5 menit (WIB)', '15m': '15 menit (WIB)', '1h': '1 jam (WIB)', '1d': 'Harian', '1w': 'Mingguan' })[this.timeframe] || this.timeframe;
    },

    get rangeOptions() {
      return this.isIntraday
        ? [{ key: '1D', label: '1 hari' }, { key: '5D', label: '5 hari' }, { key: 'all', label: 'Semua' }]
        : [{ key: '1M', label: '1B' }, { key: '3M', label: '3B' }, { key: '6M', label: '6B' }, { key: '1Y', label: '1T' }, { key: 'all', label: 'Semua' }];
    },

    get mainHeight() {
      if (!this.fullscreen) return 420;
      const panes = (this.indicators.rsi ? 145 : 0) + (this.indicators.macd ? 145 : 0);
      return Math.max(320, window.innerHeight - 140 - panes);
    },

    get displayPrice() {
      if (this.isOpen) {
        if (this.livePrice && this.livePrice > 0) return this.livePrice;
        return this.payload.last_bar ? this.payload.last_bar.close : this.payload.trade.entry_price;
      }
      return this.payload.trade.exit_price || this.payload.trade.entry_price;
    },

    get displayPnlPct() {
      if (!this.isOpen && this.payload.trade.pnl_percent !== null) {
        return Number(this.payload.trade.pnl_percent);
      }
      const entry = Number(this.payload.trade.entry_price || 0);
      if (entry <= 0) return 0;
      return ((this.displayPrice - entry) / entry) * 100;
    },

    get displayPnlRp() {
      if (!this.isOpen && this.payload.trade.pnl_total !== null) {
        return Number(this.payload.trade.pnl_total);
      }
      const entry = Number(this.payload.trade.entry_price || 0);
      const shares = Number(this.payload.trade.lot_size || 0);
      return (this.displayPrice - entry) * shares;
    },

    get distanceToSlPct() {
      const p = Number(this.displayPrice || 0);
      const sl = Number(this.levels?.stop_loss || 0);
      if (p <= 0 || sl <= 0) return null;
      return ((sl - p) / p) * 100;
    },

    formatNum(v) {
      if (v === null || v === undefined || isNaN(v)) return '0';
      return Math.round(Number(v)).toLocaleString('id-ID');
    },

    formatVolume(v) {
      const n = Number(v || 0);
      if (n >= 1e9) return (n / 1e9).toFixed(2) + ' M';
      if (n >= 1e6) return (n / 1e6).toFixed(1) + ' jt';
      if (n >= 1e3) return (n / 1e3).toFixed(0) + ' rb';
      return String(Math.round(n));
    },

    formatTime(t) {
      if (typeof t === 'number') {
        // Waktu intraday disimpan sebagai jam dinding WIB yang diperlakukan sebagai UTC
        const d = new Date(t * 1000);
        const pad = (x) => String(x).padStart(2, '0');
        return `${pad(d.getUTCDate())}/${pad(d.getUTCMonth() + 1)} ${pad(d.getUTCHours())}:${pad(d.getUTCMinutes())}`;
      }
      if (typeof t === 'string') {
        const [y, m, d] = t.split('-');
        return this.timeframe === '1w' ? `Minggu ${d}/${m}/${y}` : `${d}/${m}/${y}`;
      }
      if (t && typeof t === 'object' && 'year' in t) {
        return `${String(t.day).padStart(2, '0')}/${String(t.month).padStart(2, '0')}/${t.year}`;
      }
      return '';
    },

    isAvailable(tf) {
      return !!(this.available && this.available[tf]);
    },

    init() {
      // Alpine memanggil init() otomatis; dulu x-init="init()" ikut memanggilnya lagi sehingga
      // chart digambar dua kali dan menumpuk (sumbu harga 'aneh' di panel RSI/MACD).
      if (this._initialized) return;
      this._initialized = true;
      this.keyHandler = (e) => { if (e.key === 'Escape' && this.fullscreen && !document.fullscreenElement) this.toggleFullscreen(); };
      window.addEventListener('keydown', this.keyHandler);
      document.addEventListener('fullscreenchange', () => {
        this.nativeFullscreen = document.fullscreenElement === this.$refs.chartCard;
        this.fullscreen = this.nativeFullscreen;
        this.rerender();
      });
      this.loadAnnotations();
      this.$nextTick(() => {
        this.renderCharts();
        if (!this.liveAllowed) return;
        this.pollLive(true);
        this.pollTimer = setInterval(() => this.pollLive(false), 30000);
        // pindah-pindah tab tidak boleh memicu unduhan beruntun
        document.addEventListener('visibilitychange', () => { if (!document.hidden && Date.now() - lastLiveAt > 15000) this.pollLive(false); });
      });
    },

    // ── Mode live ─────────────────────────────────────────────────────────────
    // Candle terbaru diambil server dari Yahoo (tertunda ±10 menit) dan digabung ke chart tiap 30 detik.
    get liveAllowed() {
      return this.isOpen || this.stockMode;
    },

    // Jam bursa IDX (WIB) + jeda untuk data yang tertunda
    inMarketWindow() {
      const wib = new Date(Date.now() + 7 * 3600 * 1000);
      const day = wib.getUTCDay();
      const min = wib.getUTCHours() * 60 + wib.getUTCMinutes();
      return day >= 1 && day <= 5 && min >= 8 * 60 + 55 && min <= 16 * 60 + 30;
    },

    pollLive(first) {
      if (!first && (document.hidden || !this.inMarketWindow())) return;
      if (this.liveOn) this.refreshLive();
      else if (this.isOpen) this.fetchLiveQuote();
    },

    toggleLive() {
      this.liveOn = !this.liveOn;
      try { localStorage.setItem('chart.live', this.liveOn ? '1' : '0'); } catch (e) { /* opsional */ }
      if (this.liveOn) { this.refreshLive(); return; }
      this.liveInfo = '';
      this.liveStatusText = 'LIVE MATI';
    },

    chartUrl(tf) {
      return `${this.chartDataUrl}?tf=${tf}` + (this.liveAllowed && this.liveOn ? '&live=1' : '');
    },

    async refreshLive() {
      if (this.liveBusy || this.loading || this.posDrag) return;
      this.liveBusy = true;
      lastLiveAt = Date.now();
      const tf = this.timeframe;
      try {
        const res = await fetch(this.chartUrl(tf), { headers: { 'Accept': 'application/json' } });
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const data = await res.json();
        if (tf !== this.timeframe || !this.liveOn || data.timeframe !== tf) return;
        this.applyLiveData(data);
        this.describeLive(data.live);
        this.loadTrailing();   // garis jual tanda uji maju ikut bar berjalan
      } catch (e) {
        this.liveInfo = 'gagal ambil data live';
        this.liveStatusText = 'OFFLINE';
      } finally {
        this.liveBusy = false;
      }
    },

    // Perbarui series di tempat (tanpa menggambar ulang chart) agar zoom, geser, dan kursor tidak hilang
    applyLiveData(data) {
      if (!this.mainChart || !this.candleSeries) return;
      const ts = this.mainChart.timeScale();
      const range = ts.getVisibleLogicalRange();
      const oldLen = (this.payload.candles || []).length;

      this.payload = data;
      this.levels = data.levels;
      const candles = data.candles || [];
      this.candleIndex = new Map(candles.map((c, i) => [String(c.time), i]));
      feeds.forEach(([series, get]) => series.setData(get()));
      priceLines.forEach((line) => this.candleSeries.removePriceLine(line));
      priceLines = [];
      this.drawStrategyPriceLines();
      patternLines = [];
      this.drawPatternLines();
      const last = candles[candles.length - 1];
      if (last) this.lastClose = last.close;
      this.setBaseMarkers();
      this.applyMarkers();

      const added = candles.length - oldLen;
      if (range) {
        // kalau sedang melihat candle terakhir, ikut bergeser mengikuti candle baru
        const follow = added > 0 && range.to >= oldLen - 1;
        ts.setVisibleLogicalRange(follow ? { from: range.from + added, to: range.to + added } : range);
      }
    },

    describeLive(live) {
      if (!live || !live.ok || !live.market_time) {
        this.liveInfo = 'data live tidak tersedia';
        this.liveStatusText = 'SNAPSHOT';
        return;
      }
      if (live.price > 0) this.livePrice = live.price;
      const at = live.market_time;                     // 'YYYY-MM-DD HH:mm:ss' WIB
      const delay = Math.round((Date.now() - Date.parse(at.replace(' ', 'T') + '+07:00')) / 60000);
      const label = at.slice(8, 10) + '/' + at.slice(5, 7) + ' ' + at.slice(11, 16) + ' WIB';
      const open = this.inMarketWindow() && delay < 180;
      this.liveInfo = open ? `harga per ${label} (tertunda ${Math.max(0, delay)} mnt)` : `data terakhir ${label}`;
      this.liveStatusText = open ? 'LIVE (tertunda)' : 'BURSA TUTUP';
    },

    setBaseMarkers() {
      // Penanda: buang field tambahan (news) sebelum diberikan ke library
      this.newsByTime = new Map();
      this.baseMarkers = (this.payload.markers || []).map((m) => {
        if (m.news) this.newsByTime.set(String(m.time), m.news);
        const { news, ...rest } = m;
        return rest;
      });
    },

    async switchTimeframe(tf) {
      if (this.loading || !this.isAvailable(tf) || tf === this.timeframe) return;
      this.loading = true;
      try {
        const res = await fetch(this.chartUrl(tf), { headers: { 'Accept': 'application/json' } });
        if (!res.ok) return;
        const data = await res.json();
        this.payload = data;
        this.timeframe = data.timeframe;
        this.levels = data.levels;
        this.available = data.available_timeframes || this.available;
        this.fallbackNotice = !!data.fallback_to_daily;
        this.activeRange = this.stockMode ? (this.isIntraday ? '5D' : '3M') : 'trade';
        this.rerender(false);
      } catch (e) {
        console.error('Failed to switch timeframe:', e);
      } finally {
        this.loading = false;
      }
    },

    toggleIndicator(key) {
      this.indicators[key] = !this.indicators[key];
      try { localStorage.setItem(INDICATOR_STORE, JSON.stringify(this.indicators)); } catch (e) { /* opsional */ }
      this.rerender();
    },

    // Layar penuh memakai Fullscreen API browser (lapisan paling atas, tidak tertutup sidebar/topbar).
    // Fallback ke mode CSS kalau API tidak tersedia.
    toggleFullscreen() {
      const card = this.$refs.chartCard;
      const cssFallback = () => {
        this.nativeFullscreen = false;
        this.fullscreen = !this.fullscreen;
        document.body.style.overflow = this.fullscreen ? 'hidden' : '';
        this.rerender();
      };
      if (document.fullscreenElement) { document.exitFullscreen(); return; }
      if (!this.fullscreen && card && card.requestFullscreen && document.fullscreenEnabled) {
        // state & render diurus listener 'fullscreenchange'; kalau browser menolak, pakai mode CSS
        let settled = false;
        const req = card.requestFullscreen();
        if (req && req.then) req.then(() => { settled = true; }).catch(() => { settled = true; cssFallback(); });
        // Beberapa browser tertanam tidak pernah menjawab permintaan ini: pakai mode CSS setelah 0,5 detik
        setTimeout(() => { if (!settled && !document.fullscreenElement && !this.fullscreen) cssFallback(); }, 500);
        return;
      }
      cssFallback();
    },

    // keepView=true: pertahankan zoom/geser yang sedang dilihat (ganti indikator / layar penuh).
    rerender(keepView = true) {
      const keepRange = keepView && this.mainChart ? this.mainChart.timeScale().getVisibleLogicalRange() : null;
      this.destroyCharts();
      this.$nextTick(() => {
        this.renderCharts();
        if (keepRange && this.mainChart) {
          this.mainChart.timeScale().setVisibleLogicalRange(keepRange);
        }
      });
    },

    applyRange(key) {
      if (key === 'trade' && this.stockMode) key = this.isIntraday ? '5D' : '3M';
      this.activeRange = key;
      const ts = this.mainChart?.timeScale();
      const candles = this.payload.candles || [];
      if (!ts || candles.length === 0) return;
      const last = candles.length - 1;

      if (key === 'all') {
        ts.fitContent();
        return;
      }

      if (key === 'trade') {
        const entryDate = this.payload.trade.entry_date;
        const exitDate = this.payload.trade.exit_date || null;
        const idxOf = (dateStr, fallback) => {
          if (!dateStr) return fallback;
          const i = candles.findIndex((c) => this.dateOf(c.time) >= dateStr);
          return i < 0 ? fallback : i;
        };
        const from = idxOf(entryDate, last);
        const to = exitDate ? idxOf(exitDate, last) : last;
        const pad = this.isIntraday ? 40 : (this.timeframe === '1w' ? 12 : 45);
        ts.setVisibleLogicalRange({ from: Math.max(0, from - pad), to: Math.min(last + Math.max(3, this.labelRoom), to + Math.ceil(pad / 2)) });
        return;
      }

      const lastDate = this.dateOf(candles[last].time);
      const d = new Date(lastDate + 'T00:00:00Z');
      const days = { '1D': 1, '5D': 7, '1M': 31, '3M': 92, '6M': 183, '1Y': 366 }[key] || 92;
      d.setUTCDate(d.getUTCDate() - days);
      const startStr = d.toISOString().slice(0, 10);
      let from = candles.findIndex((c) => this.dateOf(c.time) > startStr);
      if (key === '1D') {
        from = candles.findIndex((c) => this.dateOf(c.time) === lastDate);
      }
      ts.setVisibleLogicalRange({ from: Math.max(0, from), to: last + this.labelRoom });
    },

    // Ruang kosong di kanan chart supaya label bentuk yang belum jadi (di candle terakhir) tidak terpotong
    get labelRoom() {
      return this.showShapes && this.formingShapes.length ? 9 : 2;
    },

    makeLabelRoom() {
      const ts = this.mainChart?.timeScale();
      const range = ts?.getVisibleLogicalRange();
      const last = (this.payload.candles || []).length - 1;
      if (range && range.to >= last && range.to < last + this.labelRoom) ts.setVisibleLogicalRange({ from: range.from, to: last + this.labelRoom });
    },

    dateOf(t) {
      if (typeof t === 'number') return new Date(t * 1000).toISOString().slice(0, 10);
      return String(t);
    },

    destroyCharts() {
      if (this.resizeHandler) {
        window.removeEventListener('resize', this.resizeHandler);
        this.resizeHandler = null;
      }
      if (this.mainChart) { this.mainChart.remove(); this.mainChart = null; }
      if (this.rsiChart) { this.rsiChart.remove(); this.rsiChart = null; }
      if (this.macdChart) { this.macdChart.remove(); this.macdChart = null; }
      this.candleSeries = null;
      this.rsiSeries = null;
      this.macdLineSeries = null;
      feeds = [];
      priceLines = [];
      patternLines = [];
    },

    // Isi series indikator dengan titik kosong (whitespace) untuk setiap waktu candle, supaya indeks
    // logis semua panel sama persis -> zoom/geser/kursor sejajar walau RSI/MACD mulai lebih lambat.
    padToCandles(points) {
      const map = new Map((points || []).map((p) => [String(p.time), p]));
      return (this.payload.candles || []).map((c) => map.get(String(c.time)) || { time: c.time });
    },

    renderCharts(attempt = 0) {
      if (typeof LightweightCharts === 'undefined') {
        if (attempt < 20) {
          setTimeout(() => this.renderCharts(attempt + 1), 150);
        } else {
          this.chartError = 'Library chart gagal dimuat. Coba refresh halaman (Cmd+Shift+R).';
        }
        return;
      }

      const mainEl = document.getElementById('tradeMainChart');
      const rsiEl = document.getElementById('tradeRsiChart');
      const macdEl = document.getElementById('tradeMacdChart');
      if (!mainEl) return;

      this.chartError = null;
      const width = mainEl.clientWidth || mainEl.parentElement?.clientWidth || 900;
      const LC = LightweightCharts;

      try {
        const baseOptions = {
          layout: { background: { type: 'solid', color: '#0b1120' }, textColor: '#94a3b8', fontSize: 11 },
          grid: { vertLines: { color: 'rgba(51, 65, 85, 0.22)' }, horzLines: { color: 'rgba(51, 65, 85, 0.22)' } },
          crosshair: {
            mode: LC.CrosshairMode.Normal,
            vertLine: { color: 'rgba(148, 163, 184, 0.45)', style: LC.LineStyle.Dashed, labelBackgroundColor: '#1e293b' },
            horzLine: { color: 'rgba(148, 163, 184, 0.45)', style: LC.LineStyle.Dashed, labelBackgroundColor: '#1e293b' },
          },
          rightPriceScale: { borderColor: 'rgba(51, 65, 85, 0.6)', minimumWidth: 72 },
          timeScale: { borderColor: 'rgba(51, 65, 85, 0.6)', timeVisible: this.isIntraday, secondsVisible: false, rightOffset: 4 },
          localization: { priceFormatter: (p) => Number(p).toLocaleString('id-ID', { maximumFractionDigits: p < 100 ? 2 : 0 }) },
        };
        const candles = this.payload.candles || [];
        this.candleIndex = new Map(candles.map((c, i) => [String(c.time), i]));

        // 1. Panel harga
        this.mainChart = unwrapped(LC.createChart(mainEl, { ...baseOptions, width, height: this.mainHeight }));
        this.candleSeries = unwrapped(this.mainChart.addCandlestickSeries({
          upColor: '#10b981', downColor: '#f43f5e', borderVisible: false,
          wickUpColor: '#10b981', wickDownColor: '#f43f5e',
          priceLineVisible: false,
        }));
        this.candleSeries.priceScale().applyOptions({
          scaleMargins: { top: 0.06, bottom: this.indicators.volume ? 0.24 : 0.06 },
        });
        this.candleSeries.setData(candles);
        feeds = [[this.candleSeries, () => this.payload.candles || []]];
        priceLines = [];

        this.setBaseMarkers();
        this.applyMarkers();

        // Mode tandai: klik candle -> simpan tanda beli/jual/catatan
        this.mainChart.subscribeClick((param) => {
          if (!this.annotateMode || !param || param.time === undefined) return;
          if (this.annotateMode === 'position') { this.addPositionAt(param); return; }
          this.addAnnotationAt(param);
        });
        // Gambar ulang kotak posisi saat chart digeser/di-zoom
        this.mainChart.timeScale().subscribeVisibleLogicalRangeChange(() => this.drawPositions());

        if (this.indicators.volume) {
          const volSeries = this.mainChart.addHistogramSeries({ priceFormat: { type: 'volume' }, priceScaleId: 'vol', lastValueVisible: false, priceLineVisible: false });
          volSeries.priceScale().applyOptions({ scaleMargins: { top: 0.80, bottom: 0 }, visible: false });
          volSeries.setData(this.payload.volume || []);
          feeds.push([volSeries, () => this.payload.volume || []]);
        }

        const addLine = (key, opts) => {
          const data = this.payload[key];
          if (!Array.isArray(data) || data.length === 0) return null;
          const s = this.mainChart.addLineSeries({ priceLineVisible: false, lastValueVisible: false, crosshairMarkerVisible: false, ...opts });
          s.setData(data);
          feeds.push([s, () => this.payload[key] || []]);
          return s;
        };
        if (this.indicators.ma20) addLine('ma20', { color: '#f59e0b', lineWidth: 1.5 });
        if (this.indicators.ma50) addLine('ma50', { color: '#a3e635', lineWidth: 1.5 });
        if (this.indicators.ma200) addLine('ma200', { color: '#e879f9', lineWidth: 1.5 });
        if (this.indicators.bb) {
          addLine('bb_upper', { color: 'rgba(56, 189, 248, 0.55)', lineWidth: 1, lineStyle: LC.LineStyle.Dotted });
          addLine('bb_lower', { color: 'rgba(56, 189, 248, 0.55)', lineWidth: 1, lineStyle: LC.LineStyle.Dotted });
        }

        this.drawStrategyPriceLines();
        patternLines = [];
        this.drawPatternLines();
        const charts = [this.mainChart];

        // 2. Panel RSI (skala dikunci 0-100)
        if (this.indicators.rsi && rsiEl) {
          this.rsiChart = unwrapped(LC.createChart(rsiEl, { ...baseOptions, width, height: 120 }));
          this.rsiSeries = unwrapped(this.rsiChart.addLineSeries({
            color: '#a78bfa', lineWidth: 2, priceLineVisible: false, lastValueVisible: true,
            autoscaleInfoProvider: () => ({ priceRange: { minValue: 0, maxValue: 100 } }),
          }));
          this.rsiSeries.priceScale().applyOptions({ scaleMargins: { top: 0.08, bottom: 0.08 } });
          this.rsiSeries.setData(this.padToCandles(this.payload.rsi14));
          feeds.push([this.rsiSeries, () => this.padToCandles(this.payload.rsi14)]);
          this.rsiSeries.createPriceLine({ price: 60, color: 'rgba(16, 185, 129, 0.5)', lineWidth: 1, lineStyle: LC.LineStyle.Dashed, axisLabelVisible: true, title: '' });
          this.rsiSeries.createPriceLine({ price: 30, color: 'rgba(244, 63, 94, 0.55)', lineWidth: 1, lineStyle: LC.LineStyle.Dashed, axisLabelVisible: true, title: '' });
          charts.push(this.rsiChart);
        }

        // 3. Panel MACD
        if (this.indicators.macd && macdEl) {
          this.macdChart = unwrapped(LC.createChart(macdEl, { ...baseOptions, width, height: 120 }));
          const hist = this.macdChart.addHistogramSeries({ priceLineVisible: false, lastValueVisible: false });
          hist.setData(this.padToCandles(this.payload.macd?.histogram));
          this.macdLineSeries = unwrapped(this.macdChart.addLineSeries({ color: '#38bdf8', lineWidth: 1.5, priceLineVisible: false, lastValueVisible: false }));
          this.macdLineSeries.setData(this.padToCandles(this.payload.macd?.macd));
          const sig = this.macdChart.addLineSeries({ color: '#fb923c', lineWidth: 1.5, priceLineVisible: false, lastValueVisible: false });
          sig.setData(this.padToCandles(this.payload.macd?.signal));
          feeds.push(
            [hist, () => this.padToCandles(this.payload.macd?.histogram)],
            [this.macdLineSeries, () => this.padToCandles(this.payload.macd?.macd)],
            [sig, () => this.padToCandles(this.payload.macd?.signal)],
          );
          charts.push(this.macdChart);
        }

        // Hanya panel paling bawah yang menampilkan sumbu waktu
        charts.forEach((c, i) => c.timeScale().applyOptions({ visible: i === charts.length - 1 }));

        // Sinkron zoom/geser antar panel (indeks logis sama karena padding whitespace)
        let syncing = false;
        charts.forEach((src) => {
          src.timeScale().subscribeVisibleLogicalRangeChange((range) => {
            if (syncing || !range) return;
            syncing = true;
            charts.forEach((dst) => { if (dst !== src) dst.timeScale().setVisibleLogicalRange(range); });
            syncing = false;
          });
        });

        // Sinkron kursor + info hover
        const seriesOf = new Map([[this.mainChart, this.candleSeries], [this.rsiChart, this.rsiSeries], [this.macdChart, this.macdLineSeries]]);
        charts.forEach((src) => {
          src.subscribeCrosshairMove((param) => {
            if (syncing) return;
            if (Alpine.raw(src) === Alpine.raw(this.mainChart)) this.updateRuler(param);
            if (!param || param.time === undefined) {
              this.hover = null;
              charts.forEach((dst) => { if (dst !== src && dst.clearCrosshairPosition) dst.clearCrosshairPosition(); });
              return;
            }
            this.updateHover(param.time);
            syncing = true;
            charts.forEach((dst) => {
              const s = seriesOf.get(dst);
              if (dst !== src && s && dst.setCrosshairPosition) {
                const v = this.valueAt(s, param.time);
                if (v !== null) dst.setCrosshairPosition(v, param.time, s); else dst.clearCrosshairPosition();
              }
            });
            syncing = false;
          });
        });

        this.applyRange(this.activeRange || 'trade');

        this.resizeHandler = () => {
          const w = mainEl.clientWidth || 800;
          charts.forEach((c) => c.applyOptions({ width: w }));
          this.drawPositions();
          if (this.fullscreen && this.mainChart) this.mainChart.applyOptions({ height: this.mainHeight });
        };
        window.addEventListener('resize', this.resizeHandler);
        // Lebar kontainer bisa berubah setelah render (mis. masuk/keluar layar penuh): sesuaikan sekali lagi
        setTimeout(() => { this.resizeHandler && this.resizeHandler(); this.drawPositions(); }, 60);
      } catch (err) {
        console.error('Chart render error:', err);
        this.chartError = 'Gagal merender chart: ' + (err?.message || err);
      }
    },

    // ── Tanda manual (beli/jual/catatan) ──────────────────────────────────────
    async loadAnnotations() {
      try {
        const res = await fetch(`${this.annotationsUrl}?code=${encodeURIComponent(this.ticker)}`, { headers: { 'Accept': 'application/json' } });
        if (!res.ok) return;
        const data = await res.json();
        this.annotations = data.annotations || [];
        this.lastClose = data.last_close;
        this.applyMarkers();
        this.loadTrailing();
        this.loadPositionResults();
      } catch (e) { /* tidak fatal */ }
    },

    setAnnotateMode(kind) {
      this.annotateMode = this.annotateMode === kind ? null : kind;
      this.annotationError = '';
    },

    async addAnnotationAt(param) {
      const key = String(param.time);
      const i = this.candleIndex?.get(key);
      if (i === undefined) return;
      const c = this.payload.candles[i];
      const price = this.snapPrice(c, param.point ? this.candleSeries.coordinateToPrice(param.point.y) : null);
      let note = null;
      if (this.annotateMode === 'note') {
        note = (this.noteDraft || '').trim();
        if (!note) { this.annotationError = 'Tulis catatannya dulu di kotak sebelah tombol Catatan, baru klik candle.'; return; }
      }
      const isIntra = typeof c.time === 'number';
      const d = isIntra ? new Date(c.time * 1000) : null;
      const pad = (x) => String(x).padStart(2, '0');
      const barDate = isIntra ? `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())}` : String(c.time);
      const barTime = isIntra ? `${barDate} ${pad(d.getUTCHours())}:${pad(d.getUTCMinutes())}:00` : null;
      try {
        const res = await fetch(this.annotationsUrl, {
          method: 'POST',
          headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf },
          body: JSON.stringify({ stock_code: this.ticker, kind: this.annotateMode, timeframe: this.timeframe, bar_date: barDate, bar_time: barTime, price, note }),
        });
        if (!res.ok) { this.annotationError = 'Gagal menyimpan tanda (' + res.status + ').'; return; }
        this.annotations.push(await res.json());
        this.annotations.sort((a, b) => (this.annoKey(a) < this.annoKey(b) ? -1 : 1));
        this.annotationError = '';
        if (this.annotateMode === 'note') this.noteDraft = '';
        this.applyMarkers();
        if (this.annotateMode === 'buy') this.loadTrailing();
      } catch (e) {
        this.annotationError = 'Gagal menyimpan tanda.';
      }
    },

    // Hapus 2 langkah (klik sekali = minta konfirmasi, klik lagi = hapus). confirm() tidak jalan di semua browser.
    async deleteAnnotation(a, now = false) {
      if (!now && this.pendingDeleteId !== a.id) {
        this.pendingDeleteId = a.id;
        clearTimeout(this._delTimer);
        this._delTimer = setTimeout(() => { this.pendingDeleteId = null; this.drawPositions(); }, 4000);
        this.drawPositions();
        return;
      }
      this.pendingDeleteId = null;
      const res = await fetch(`${this.annotationsUrl}/${a.id}`, { method: 'DELETE', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf } });
      if (!res.ok && res.status !== 404) { this.annotationError = 'Gagal menghapus (' + res.status + ').'; return; }
      {
        this.annotations = this.annotations.filter((x) => x.id !== a.id);
        if (this.selectedPositionId === a.id) this.selectedPositionId = null;
        if (a.kind === 'buy') delete this.trailing[a.id];
        if (a.kind === 'position') delete this.positionResults[a.id];
        this.applyMarkers();
      }
    },

    annoKey(a) { return (a.bar_time || (a.bar_date + ' 99:99:99')) + '#' + String(a.id).padStart(9, '0'); },

    // Cari candle di timeframe saat ini untuk sebuah tanda. Dipanggil puluhan kali per gambar ulang, jadi
    // dicari dengan belah dua pada array asli (tanpa proxy), bukan menelusuri semua candle.
    annotationCandleTime(a) {
      const candles = Alpine.raw(this.payload).candles || [];
      if (!candles.length) return null;
      // indeks candle pertama yang memenuhi isPast (candle terurut waktu)
      const firstWhere = (isPast) => {
        let lo = 0, hi = candles.length;
        while (lo < hi) { const mid = (lo + hi) >> 1; if (isPast(candles[mid])) hi = mid; else lo = mid + 1; }
        return lo;
      };
      if (typeof candles[0].time === 'number') {
        const dayStart = Date.UTC(+a.bar_date.slice(0, 4), +a.bar_date.slice(5, 7) - 1, +a.bar_date.slice(8, 10)) / 1000;
        const dayEnd = dayStart + 86400;
        const target = a.bar_time
          ? Date.UTC(+a.bar_time.slice(0, 4), +a.bar_time.slice(5, 7) - 1, +a.bar_time.slice(8, 10), +a.bar_time.slice(11, 13), +a.bar_time.slice(14, 16)) / 1000
          : dayStart + 86340;
        // candle terakhir pada hari itu sampai jam tanda; kalau tidak ada, candle pertama hari itu
        const i = firstWhere((c) => c.time > target || c.time >= dayEnd) - 1;
        if (i >= 0 && candles[i].time >= dayStart) return candles[i].time;
        const f = firstWhere((c) => c.time >= dayStart);
        return f < candles.length && candles[f].time < dayEnd ? candles[f].time : null;
      }
      const i = firstWhere((c) => String(c.time) > a.bar_date) - 1;
      return i >= 0 ? candles[i].time : null;
    },

    applyMarkers() {
      if (!this.candleSeries) return;
      const mine = [];
      for (const a of this.annotations) {
        const t = this.annotationCandleTime(a);
        if (t === null) continue;
        if (a.kind === 'position') continue;
        if (a.kind === 'buy') mine.push({ time: t, position: 'belowBar', color: this.focusBuyId && this.focusBuyId !== a.id ? '#155e75' : '#22d3ee', shape: 'arrowUp', text: (this.focusBuyId && this.focusBuyId !== a.id) ? '' : 'B ' + this.formatNum(a.price) });
        else if (a.kind === 'sell') mine.push({ time: t, position: 'aboveBar', color: '#f472b6', shape: 'arrowDown', text: 'S ' + this.formatNum(a.price) });
        else mine.push({ time: t, position: 'aboveBar', color: '#fbbf24', shape: 'square', text: (a.note || 'catatan').slice(0, 18) });
      }
      // Jual otomatis (TS): beberapa tanda yang keluar di candle & harga yang sama digabung jadi satu penanda
      const ts = new Map();
      for (const a of this.annotations) {
        if (a.kind !== 'buy' || (this.focusBuyId && this.focusBuyId !== a.id)) continue;
        const r = this.trailing[a.id];
        if (!r || !r.exit) continue;
        const et = this.annotationCandleTime({ bar_date: r.exit.time.slice(0, 10), bar_time: r.exit.time.length > 10 ? r.exit.time : null });
        if (et === null) continue;
        const key = String(et) + '|' + r.exit.price;
        const cur = ts.get(key) || { time: et, price: r.exit.price, n: 0, pct: r.exit.pct };
        cur.n++; ts.set(key, cur);
      }
      for (const x of ts.values()) {
        mine.push({ time: x.time, position: 'aboveBar', color: '#fb923c', shape: 'arrowDown',
          text: 'TS ' + this.formatNum(x.price) + (x.n > 1 ? ' ×' + x.n : (this.focusBuyId ? ' (' + (x.pct >= 0 ? '+' : '') + x.pct.toFixed(1) + '%)' : '')) });
      }
      const all = [...(this.baseMarkers || []), ...this.patternMarkers(), ...this.shapeMarkers(), ...this.dayExtremeMarkers(), ...this.swingMarkers(), ...mine].sort((x, y) => (x.time < y.time ? -1 : x.time > y.time ? 1 : 0));
      this.candleSeries.setMarkers(all);
      this.drawTrailLines();
      this.drawShapes();
      this.drawPositions();
    },

    // Posisi: tanda beli -> tanda jual berikutnya (atau harga terakhir bila belum ada)
    positionFor(a) {
      if (a.kind !== 'buy') return null;
      const k = this.annoKey(a);
      const sell = this.annotations.find((x) => x.kind === 'sell' && this.annoKey(x) > k);
      const exit = sell ? sell.price : (this.lastClose ?? null);
      if (!exit || !a.price) return null;
      return { exit, open: !sell, pct: (exit / a.price - 1) * 100, exitLabel: sell ? (sell.bar_time ? sell.bar_time.slice(0, 16) : sell.bar_date) : '' };
    },

    get positions() {
      return this.annotations.filter((a) => a.kind === 'buy').map((a) => this.positionFor(a)).filter(Boolean);
    },

    get avgPositionPct() {
      const p = this.positions;
      return p.length ? p.reduce((s, x) => s + x.pct, 0) / p.length : 0;
    },

    get positionsWinRate() {
      const p = this.positions;
      return p.length ? Math.round((100 * p.filter((x) => x.pct > 0).length) / p.length) : 0;
    },

    // ── Alat Posisi Pembelian ──────────────────────────────────────────────────
    get positionsTool() { return this.annotations.filter((a) => a.kind === 'position'); },
    get selectedPosition() { return this.positionsTool.find((p) => p.id === this.selectedPositionId) || null; },

    // Fraksi harga BEI
    tickSize(p) { return p < 200 ? 1 : p < 500 ? 2 : p < 2000 ? 5 : p < 5000 ? 10 : 25; },
    roundPrice(p) { const t = this.tickSize(p); return Math.round(p / t) * t; },
    tickFloor(p) { const t = this.tickSize(p); return Math.floor(p / t + 1e-9) * t; },

    // Harga dari titik klik: magnet = OHLC terdekat; tanpa magnet = dibatasi rentang candle + fraksi harga
    snapPrice(c, raw) {
      const r = Number(raw);
      if (raw === null || raw === undefined || isNaN(r)) return c.close;
      if (this.magnet) {
        return [c.open, c.high, c.low, c.close].reduce((best, v) => (Math.abs(v - r) < Math.abs(best - r) ? v : best), c.close);
      }
      return this.roundPrice(Math.min(c.high, Math.max(c.low, r)));
    },

    toggleTool(name) {
      this[name] = !this[name];
      try { localStorage.setItem('chart.' + name, this[name] ? '1' : '0'); } catch (e) {}
      if (name === 'ruler' && !this.ruler) this.rulerTip = null;
    },

    setTrail() {
      const v = Number(this.trailPct);
      if (!isFinite(v) || v < 0.5 || v > 50) return;
      if (this.trailTiered && (!(this.tightPct >= 0.5 && this.tightPct <= 50) || !(this.tightAfter >= 0.5 && this.tightAfter <= 500))) return;
      try {
        localStorage.setItem('chart.trailPct', String(v)); localStorage.setItem('chart.trailTrigger', this.trailTrigger);
        localStorage.setItem('chart.trailTiered', this.trailTiered ? '1' : '0');
        localStorage.setItem('chart.tightAfter', String(this.tightAfter)); localStorage.setItem('chart.tightPct', String(this.tightPct));
        localStorage.setItem('chart.trailActivate', this.trailActivate ? '1' : '0');
        localStorage.setItem('chart.breakeven', this.breakeven ? '1' : '0');
        localStorage.setItem('chart.activateAt', String(this.activateAt)); localStorage.setItem('chart.preSl', String(this.preSl ?? ''));
      } catch (e) {}
      this.loadTrailing();
    },

    // Satu permintaan saja dalam satu waktu; panggilan yang datang saat sibuk diulang sekali sesudahnya.
    async loadTrailing() {
      if (!this.annotations.some((a) => a.kind === 'buy')) { this.trailing = {}; trailBody = ''; this.applyMarkers(); return; }
      if (trailBusy) { trailAgain = true; return; }
      trailBusy = true;
      try {
        do { trailAgain = false; await this.fetchTrailing(); } while (trailAgain);
      } finally {
        trailBusy = false;
      }
    },

    async fetchTrailing() {
      try {
        let q = `code=${encodeURIComponent(this.ticker)}&pct=${encodeURIComponent(this.trailPct)}&trigger=${this.trailTrigger}`;
        if (this.trailTiered) q += `&tight_after=${encodeURIComponent(this.tightAfter)}&tight_pct=${encodeURIComponent(this.tightPct)}`;
        if (this.liveAllowed && this.liveOn) q += '&live=1';
        if (this.trailActivate) {
          q += `&activate_at=${encodeURIComponent(this.activateAt)}`;
          if (Number(this.preSl) > 0) q += `&pre_sl=${encodeURIComponent(this.preSl)}`;
          if (this.breakeven) q += '&breakeven=1';
        }
        const res = await fetch(`${this.trailingUrl}?${q}`, { headers: { 'Accept': 'application/json' } });
        if (!res.ok) return;
        const body = await res.text();
        if (body === trailBody) return; // hasil sama: tidak perlu menggambar ulang
        const data = JSON.parse(body);
        trailBody = body;
        this.trailing = data.results || {};
        this.lockedResults = data.locked || {};
        this.lockedRule = data.locked_rule || null;
        this.applyMarkers();
      } catch (e) { /* tidak fatal */ }
    },

    get isLockedSettings() {
      const L = this.lockedRule;
      return !!L && !this.trailActivate && Number(this.trailPct) === L.pct && this.trailTrigger === L.trigger && this.trailTiered
        && Number(this.tightAfter) === L.tight_after && Number(this.tightPct) === L.tight_pct;
    },

    useLockedRule() {
      const L = this.lockedRule;
      if (!L) return;
      this.trailPct = L.pct; this.trailTrigger = L.trigger; this.trailTiered = true; this.trailActivate = false;
      this.tightAfter = L.tight_after; this.tightPct = L.tight_pct;
      this.setTrail();
    },

    get lockedLabel() {
      const L = this.lockedRule;
      return L ? `${L.pct}% → ${L.tight_pct}% setelah +${L.tight_after}%` : '';
    },

    // hasil aturan terkunci untuk 1 tanda: % keluar, atau % sekarang kalau masih jalan
    lockedPct(a) {
      const r = this.lockedResults[a.id];
      return r ? (r.exit ? r.exit.pct : r.last.pct) : null;
    },

    // uji maju: tanda Beli tanggal >= hari setelah kunci dan dipasang maks 3 hari setelah candle-nya
    isForwardMark(a) {
      const L = this.lockedRule;
      if (!L || a.kind !== 'buy' || !a.created_at) return false;
      if (a.bar_date <= L.lock_date) return false;
      const lim = new Date(a.bar_date + 'T00:00:00Z'); lim.setUTCDate(lim.getUTCDate() + 4);
      return a.created_at.slice(0, 10) < lim.toISOString().slice(0, 10);
    },

    get lockedForward() {
      const xs = this.annotations.filter((a) => this.isForwardMark(a)).map((a) => this.lockedPct(a)).filter((x) => x !== null);
      return { n: xs.length, avg: xs.length ? xs.reduce((x, y) => x + y, 0) / xs.length : 0, win: xs.length ? Math.round(100 * xs.filter((x) => x > 0).length / xs.length) : 0 };
    },

    // ringkasan per pola (isi kolom catatan tanda Beli), memakai aturan terkunci
    get patternSummary() {
      const g = {};
      for (const a of this.annotations) {
        if (a.kind !== 'buy') continue;
        const k = (a.note || '').trim().toLowerCase() || '(belum diberi pola)';
        const v = this.lockedPct(a);
        (g[k] ??= { pola: k, n: 0, sum: 0, win: 0, fwd: 0, dates: [] });
        g[k].n++; g[k].dates.push((a.bar_time || a.bar_date).slice(5, 16));
        if (this.isForwardMark(a)) g[k].fwd++;
        if (v !== null) { g[k].sum += v; if (v > 0) g[k].win++; }
      }
      return Object.values(g).map((x) => ({ ...x, avg: x.n ? x.sum / x.n : 0, winPct: x.n ? Math.round(100 * x.win / x.n) : 0 }))
        .sort((x, y) => y.n - x.n);
    },

    get patternOptions() {
      const base = @js(array_keys(\App\Services\Trading\PatternClassifierService::PATTERNS));
      const used = this.annotations.map((a) => (a.note || '').trim()).filter(Boolean);
      return [...new Set([...used, ...base])];
    },

    autoPola(a) {
      return a.kind === 'buy' ? (a.meta?.pola_auto || null) : null;
    },

    autoPolaTitle(a) {
      const p = this.autoPola(a);
      if (!p) return '';
      const x = p.angka || {};
      const f = (v) => (v >= 0 ? '+' : '') + Number(v).toFixed(1).replace('.', ',') + '%';
      return 'Saran otomatis: ' + p.pola + ' (' + p.alasan + ')\n'
        + 'Konteks: ' + f(x.vs_ma20) + ' dari MA20, MA20 ' + f(x.ma20_5hari) + ' dalam 5 hari, ' + f(x.vs_high60) + ' dari high 60 hari.\n'
        + 'Dihitung dari candle harian SEBELUM tanggal tanda. Deskriptif, bukan sinyal beli.';
    },

    async saveNote(a, value) {
      const note = (value || '').trim() || null;
      if (note === (a.note || null)) return;
      const res = await fetch(`${this.annotationsUrl}/${a.id}`, {
        method: 'PATCH', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf },
        body: JSON.stringify({ note }),
      });
      if (res.ok) { a.note = note; if (a.kind === 'note') this.applyMarkers(); }
      else this.annotationError = 'Gagal menyimpan catatan (' + res.status + ').';
    },

    toggleFocus(a) {
      this.focusBuyId = this.focusBuyId === a.id ? null : a.id;
      this.applyMarkers();
    },

    get trailLabel() {
      const act = this.trailActivate ? `aktif setelah +${this.activateAt}% (stop awal ${Number(this.preSl) > 0 ? this.preSl + '%' : 'tidak ada'}${this.breakeven ? ', lalu minimal impas' : ''}), ` : '';
      return act + 'trailing ' + this.trailPct + '%' + (this.trailTiered ? ` → ${this.tightPct}% setelah +${this.tightAfter}%` : '');
    },

    // Jarak trailing yang berlaku untuk puncak tertentu (bertingkat bila aktif)
    trailDistFor(entry, peak) {
      return (this.trailTiered && peak >= entry * (1 + this.tightAfter / 100) ? this.tightPct : this.trailPct) / 100;
    },

    get trailSummary() {
      const rs = this.annotations.filter((a) => a.kind === 'buy' && this.trailing[a.id])
        .map((a) => { const r = this.trailing[a.id]; return r.exit ? r.exit.pct : r.last.pct; });
      if (!rs.length) return null;
      return { avg: rs.reduce((x, y) => x + y, 0) / rs.length, win: Math.round((100 * rs.filter((x) => x > 0).length) / rs.length) };
    },

    candleKey(c) { const i = this.candleBarInfo(c); return i.time || i.date; },

    // Garis stop trailing bertangga untuk tiap tanda Beli. Hanya garis yang datanya berubah yang digambar ulang.
    drawTrailLines() {
      const chart = this.mainChart ? Alpine.raw(this.mainChart) : null;
      if (trailChart !== chart) { trailLines = new Map(); trailChart = chart; } // chart lama sudah dibuang beserta garisnya
      if (!chart) return;
      const candles = Alpine.raw(this.payload)?.candles || [];
      const keys = candles.map((c) => this.candleKey(c)); // sekali untuk semua garis
      const seen = new Set();
      for (const a of candles.length ? this.annotations : []) {
        if (this.focusBuyId && this.focusBuyId !== a.id) continue;
        const r = a.kind === 'buy' ? this.trailing[a.id] : null;
        if (!r || !r.path?.length) continue;
        const st = this.annotationCandleTime(a);
        const si = st === null ? undefined : this.candleIndex.get(String(st));
        if (si === undefined) continue;
        let ei = candles.length - 1;
        if (r.exit) {
          const et = this.annotationCandleTime({ bar_date: r.exit.time.slice(0, 10), bar_time: r.exit.time.length > 10 ? r.exit.time : null });
          const k = et === null ? undefined : this.candleIndex.get(String(et));
          if (k !== undefined) ei = Math.max(si, k);
        }
        const path = Alpine.raw(r).path;
        const data = [];
        let pi = -1;
        for (let k = si; k <= ei; k++) {
          const nextKey = k + 1 < candles.length ? keys[k + 1] : '9999';
          while (pi + 1 < path.length && path[pi + 1].t < nextKey) pi++;
          if (pi >= 0) data.push({ time: candles[k].time, value: path[pi].stop });
        }
        if (!data.length) continue;
        seen.add(a.id);
        const sig = JSON.stringify(data);
        let line = trailLines.get(a.id);
        if (line && line.sig === sig) continue;
        if (!line) {
          line = { series: chart.addLineSeries({ color: '#fb923c', lineWidth: 1, lineStyle: 2, lineType: 1,
            priceLineVisible: false, lastValueVisible: false, crosshairMarkerVisible: false }) };
          trailLines.set(a.id, line);
        }
        line.series.setData(data);
        line.sig = sig;
      }
      for (const [id, line] of trailLines) {
        if (!seen.has(id)) { chart.removeSeries(line.series); trailLines.delete(id); }
      }
    },

    // Penggaris: harga di kursor, % dari beli, % dari puncak sejak beli, level trailing
    updateRuler(param) {
      if (!this.ruler || !param || !param.point || param.time === undefined || !this.candleSeries) { this.rulerTip = null; return; }
      const candles = this.payload.candles || [];
      const idx = this.candleIndex?.get(String(param.time));
      if (idx === undefined) { this.rulerTip = null; return; }
      const raw = Alpine.raw(this.candleSeries).coordinateToPrice(param.point.y);
      if (raw === null) { this.rulerTip = null; return; }
      const price = this.annotateMode ? this.snapPrice(candles[idx], raw) : this.roundPrice(raw);
      const sign = (x) => (x >= 0 ? '+' : '') + x.toFixed(2) + '%';
      const lines = [{ t: 'Rp ' + this.formatNum(price) + (this.annotateMode && this.magnet ? '  (magnet)' : ''), cls: 'text-slate-100' }];
      // acuan: posisi terpilih, atau tanda Beli terakhir sebelum/di candle ini
      let ref = null;
      const sp = this.selectedPosition;
      if (sp) { const pi = this.positionIndexes(sp); if (pi && pi.start <= idx) ref = { price: sp.price, idx: pi.start, label: 'entry' }; }
      if (!ref) {
        for (const a of this.annotations) {
          if (a.kind !== 'buy') continue;
          const t = this.annotationCandleTime(a);
          const k = t === null ? undefined : this.candleIndex.get(String(t));
          if (k !== undefined && k <= idx && (!ref || k >= ref.idx)) ref = { price: a.price, idx: k, label: 'beli' };
        }
      }
      if (ref) {
        lines.push({ t: sign((price / ref.price - 1) * 100) + ' dari ' + ref.label + ' ' + this.formatNum(ref.price), cls: price >= ref.price ? 'text-emerald-300' : 'text-rose-300' });
        if (idx > ref.idx) {
          let peak = ref.price;
          for (let k = ref.idx + 1; k <= idx; k++) peak = Math.max(peak, candles[k].high);
          lines.push({ t: sign((price / peak - 1) * 100) + ' dari puncak ' + this.formatNum(peak), cls: 'text-amber-300' });
          if (this.trailActivate && peak < ref.price * (1 + this.activateAt / 100)) {
            const sl = Number(this.preSl) > 0 ? 'stop awal ' + this.formatNum(this.tickFloor(ref.price * (1 - this.preSl / 100))) : 'tanpa stop awal';
            lines.push({ t: 'trailing belum aktif (perlu puncak ≥ ' + this.formatNum(ref.price * (1 + this.activateAt / 100)) + ') • ' + sl, cls: 'text-orange-300' });
            const el0 = document.getElementById('tradeMainChart');
            const w0 = el0 ? el0.clientWidth : 800;
            this.rulerTip = { x: Math.max(0, param.point.x + 16 + 260 > w0 ? param.point.x - 16 - 260 : param.point.x + 16), y: Math.max(0, param.point.y - 10), lines };
            return;
          }
          const dist = this.trailDistFor(ref.price, peak);
          let lvl = this.tickFloor(peak * (1 - dist));
          const be = this.trailActivate && this.breakeven && lvl < ref.price;
          if (be) lvl = ref.price;
          lines.push({ t: 'stop trailing ' + +(dist * 100).toFixed(2) + '%: ' + this.formatNum(lvl) + (be ? ' (impas)' : ''), cls: 'text-orange-300' });
        }
      }
      const el = document.getElementById('tradeMainChart');
      const w = el ? el.clientWidth : 800;
      const x = param.point.x + 16 + 210 > w ? param.point.x - 16 - 210 : param.point.x + 16;
      const y = Math.max(0, param.point.y - 10 - (param.point.y > 300 ? 60 : 0));
      this.rulerTip = { x: Math.max(0, x), y, lines };
    },

    candleBarInfo(c) {
      const isIntra = typeof c.time === 'number';
      const d = isIntra ? new Date(c.time * 1000) : null;
      const pad = (x) => String(x).padStart(2, '0');
      const date = isIntra ? `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())}` : String(c.time);
      return { date, time: isIntra ? `${date} ${pad(d.getUTCHours())}:${pad(d.getUTCMinutes())}:00` : null };
    },

    // Tanggal akhir = bar ke-n setelah entry (di timeframe saat ini); kalau melewati data, perkirakan hari bursa ke depan
    endFor(startIdx, nBars) {
      const candles = this.payload.candles;
      const j = startIdx + nBars;
      if (j < candles.length) return this.candleBarInfo(candles[j]);
      const last = this.candleBarInfo(candles[candles.length - 1]);
      const extra = j - (candles.length - 1);
      const perDay = this.isIntraday ? Math.max(1, Math.round(candles.length / Math.max(1, new Set(candles.map((c) => this.dateOf(c.time))).size))) : 1;
      let days = this.timeframe === '1w' ? extra * 5 : Math.ceil(extra / perDay);
      const d = new Date(last.date + 'T00:00:00Z');
      while (days > 0) { d.setUTCDate(d.getUTCDate() + 1); if (d.getUTCDay() !== 0 && d.getUTCDay() !== 6) days--; }
      return { date: d.toISOString().slice(0, 10), time: null };
    },

    async addPositionAt(param) {
      const i = this.candleIndex?.get(String(param.time));
      if (i === undefined) return;
      const c = this.payload.candles[i];
      const price = this.snapPrice(c, param.point ? this.candleSeries.coordinateToPrice(param.point.y) : null);
      const start = this.candleBarInfo(c);
      const end = this.endFor(i, 20);
      const body = {
        stock_code: this.ticker, kind: 'position', timeframe: this.timeframe, bar_date: start.date, bar_time: start.time, price,
        meta: { tp: this.roundPrice(price * 1.05), sl: this.roundPrice(price * 0.965), end_date: end.date, end_time: end.time, trail_pct: 5 },
      };
      const res = await fetch(this.annotationsUrl, {
        method: 'POST', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf }, body: JSON.stringify(body),
      });
      if (!res.ok) { this.annotationError = 'Gagal menyimpan posisi (' + res.status + ').'; return; }
      const saved = await res.json();
      setTimeout(() => this.loadPositionResults(), 0);
      this.annotations.push(saved);
      this.selectedPositionId = saved.id;
      this.annotateMode = null;
      this.drawPositions();
    },

    async savePosition(p) {
      const res = await fetch(`${this.annotationsUrl}/${p.id}`, {
        method: 'PATCH', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf },
        body: JSON.stringify({ price: p.price, bar_date: p.bar_date, bar_time: p.bar_time, meta: p.meta }),
      });
      if (res.status === 404) {
        // posisi sudah terhapus di server (mis. dari tab lain): buang juga dari layar
        this.annotations = this.annotations.filter((x) => x.id !== p.id);
        if (this.selectedPositionId === p.id) this.selectedPositionId = null;
        this.annotationError = 'Posisi ini sudah terhapus (mungkin dari tab lain). Muat ulang halaman bila perlu.';
        this.drawPositions();
      } else if (!res.ok) {
        this.annotationError = 'Gagal menyimpan posisi (' + res.status + ').';
      } else {
        this.loadPositionResults();
      }
    },

    updatePosition(field, value) {
      const p = this.selectedPosition;
      if (!p) return;
      const v = Number(value);
      if (!isFinite(v) || v <= 0) return;
      if (field === 'price') p.price = v;
      else if (field === 'bars') {
        const s = this.positionIndexes(p);
        if (s) { const e = this.endFor(s.start, Math.round(v)); p.meta.end_date = e.date; p.meta.end_time = e.time; }
      } else p.meta[field] = v;
      this.drawPositions();
      this.savePosition(p);
    },

    // Indeks logis awal & akhir posisi pada timeframe yang sedang tampil
    positionIndexes(p) {
      const candles = this.payload.candles || [];
      if (!candles.length) return null;
      const st = this.annotationCandleTime(p);
      if (st === null || st === undefined) return null;
      const start = this.candleIndex.get(String(st));
      let end = null;
      const endKey = p.meta?.end_time || p.meta?.end_date;
      if (endKey) {
        for (let k = start; k < candles.length; k++) {
          const info = this.candleBarInfo(candles[k]);
          const key = p.meta.end_time && info.time ? info.time : info.date;
          if (key <= endKey) end = k; else break;
        }
        const lastInfo = this.candleBarInfo(candles[candles.length - 1]);
        if (end === candles.length - 1 && p.meta.end_date > lastInfo.date) {
          let days = 0; const d = new Date(lastInfo.date + 'T00:00:00Z'); const target = p.meta.end_date;
          while (d.toISOString().slice(0, 10) < target && days < 400) { d.setUTCDate(d.getUTCDate() + 1); if (d.getUTCDay() !== 0 && d.getUTCDay() !== 6) days++; }
          const perDay = this.isIntraday ? Math.max(1, Math.round(candles.length / Math.max(1, new Set(candles.map((c) => this.dateOf(c.time))).size))) : 1;
          end = candles.length - 1 + (this.timeframe === '1w' ? Math.ceil(days / 5) : days * perDay);
        }
      }
      if (end === null || end <= start) end = start + 1;
      return { start, end };
    },

    // Ukuran posisi dari candle setelah entry sampai batas waktu
    statsFor(p) {
      const idx = this.positionIndexes(p);
      if (!idx) return null;
      const candles = this.payload.candles;
      const e = Number(p.price), tp = Number(p.meta.tp), sl = Number(p.meta.sl), trail = Number(p.meta.trail_pct || 0) / 100;
      const lastK = Math.min(idx.end, candles.length - 1);
      let peak = e, peakT = null, low = e, outcome = null, trailExit = null, runPeak = e;
      for (let k = idx.start + 1; k <= lastK; k++) {
        const c = candles[k];
        if (!outcome) {
          if (c.low <= sl) outcome = { kind: 'SL', price: Math.min(sl, c.open), when: this.formatTime(c.time) };
          else if (c.high >= tp) outcome = { kind: 'TP', price: Math.max(tp, c.open), when: this.formatTime(c.time) };
        }
        if (c.high > peak) { peak = c.high; peakT = c.time; }
        low = Math.min(low, c.low);
        runPeak = Math.max(runPeak, c.close);
        if (!trailExit && trail > 0 && runPeak > e && c.close <= runPeak * (1 - trail)) trailExit = { price: c.close, when: this.formatTime(c.time) };
      }
      const last = lastK > idx.start ? candles[lastK].close : e;
      const pct = (x) => (x / e - 1) * 100;
      const trailLevel = peak * (1 - trail);
      const reached = lastK > idx.start;
      return {
        bars: idx.end - idx.start,
        tpPct: pct(tp), slPct: pct(sl), rr: e - sl > 0 ? (tp - e) / (e - sl) : null,
        peak, peakT, mfe: pct(peak), low, mae: pct(low), last, lastPct: pct(last),
        fromPeakPct: (last / peak - 1) * 100, trailLevel, trailLevelPct: pct(trailLevel),
        outcomeText: !reached ? 'belum ada candle setelah entry'
          : outcome ? `${outcome.kind === 'TP' ? 'Target kena' : 'Stop kena'} duluan di ${this.formatNum(outcome.price)} (${outcome.when}, ${(pct(outcome.price) >= 0 ? '+' : '') + pct(outcome.price).toFixed(2)}%)`
            : (idx.end > candles.length - 1 ? 'masih berjalan, target & stop belum kena' : `tidak kena target/stop sampai batas waktu, tutup ${this.formatNum(last)} (${(pct(last) >= 0 ? '+' : '') + pct(last).toFixed(2)}%)`),
        trailText: trailExit ? `keluar ${this.formatNum(trailExit.price)} (${trailExit.when}, ${(pct(trailExit.price) >= 0 ? '+' : '') + pct(trailExit.price).toFixed(2)}%)` : 'belum kena',
      };
    },

    async loadPositionResults() {
      if (!this.positionsTool.length) { this.positionResults = {}; return; }
      try {
        const res = await fetch(`${this.positionsUrl}?code=${encodeURIComponent(this.ticker)}`, { headers: { 'Accept': 'application/json' } });
        if (!res.ok) return;
        this.positionResults = (await res.json()).results || {};
        this.drawPositions();
      } catch (e) { /* tidak fatal */ }
    },

    positionResultPct(p) {
      const r = this.positionResults[p.id];
      return r ? (r.exit ? r.exit.pct : r.last.pct) : null;
    },

    positionReasonLabel(p) {
      const r = this.positionResults[p.id];
      if (!r || !r.exit) return '';
      return ({ tp: 'kena target', sl: 'kena stop', trail: 'kena trailing ' + (p.meta.trail_pct || 0) + '% dari puncak', end: 'batas waktu kotak (tutup)' })[r.exit.reason] + (r.exit.gap ? ', buka gap' : '');
    },

    positionResultText(p) {
      const r = this.positionResults[p.id];
      if (!r) return '';
      const sg = (x) => (x >= 0 ? '+' : '') + x.toFixed(2) + '%';
      if (r.exit) return `keluar ${this.formatNum(r.exit.price)} (${sg(r.exit.pct)}) ${r.exit.time.slice(5, 16)}, ${this.positionReasonLabel(p)}`;
      return `masih jalan • ${r.stop_now ? 'stop sekarang ' + this.formatNum(r.stop_now) : 'tanpa stop'} • terakhir ${this.formatNum(r.last.price)} (${sg(r.last.pct)})`;
    },

    get positionJournal() {
      return this.positionsTool.slice().sort((x, y) => (this.annoKey(x) < this.annoKey(y) ? -1 : 1));
    },

    get positionJournalSummary() {
      const xs = this.positionsTool.map((p) => this.positionResultPct(p)).filter((x) => x !== null);
      return xs.length ? { n: xs.length, avg: xs.reduce((a, b) => a + b, 0) / xs.length, win: Math.round(100 * xs.filter((x) => x > 0).length / xs.length) } : null;
    },

    focusPosition(p) {
      this.selectedPositionId = p.id;
      const idx = this.positionIndexes(p);
      if (idx && this.mainChart) {
        const span = Math.max(10, idx.end - idx.start);
        Alpine.raw(this.mainChart).timeScale().setVisibleLogicalRange({ from: idx.start - span, to: idx.end + Math.ceil(span / 2) });
      }
      document.getElementById('tradeMainChart')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      this.drawPositions();
    },

    get positionStats() { return this.selectedPosition ? this.statsFor(this.selectedPosition) : null; },

    drawPositions() {
      if (this._posRaf) cancelAnimationFrame(this._posRaf);
      this._posRaf = requestAnimationFrame(() => this._drawPositions());
    },

    _drawPositions() {
      const svg = this.$refs.posOverlay;
      const el = document.getElementById('tradeMainChart');
      if (!svg || !el) return;
      svg.setAttribute('width', el.clientWidth);
      svg.setAttribute('height', el.clientHeight);
      if (!this.mainChart || !this.candleSeries) { svg.innerHTML = ''; return; }
      const ts = Alpine.raw(this.mainChart).timeScale();
      const ser = Alpine.raw(this.candleSeries);
      let psW = 0; try { psW = Alpine.raw(this.mainChart).priceScale('right').width() || 0; } catch (e) {}
      const plotW = Math.max(ts.width() || 0, el.clientWidth - psW);
      const out = [];
      for (const p of this.positionsTool) {
        const idx = this.positionIndexes(p);
        if (!idx) continue;
        let x1 = ts.logicalToCoordinate(idx.start), x2 = ts.logicalToCoordinate(idx.end);
        if (x1 === null || x2 === null) continue;
        if (x2 < 0 || x1 > plotW) continue;
        x1 = Math.max(0, x1); x2 = Math.min(plotW, x2);
        const yE = ser.priceToCoordinate(p.price), yT = ser.priceToCoordinate(p.meta.tp), yS = ser.priceToCoordinate(p.meta.sl);
        if (yE === null || yT === null || yS === null) continue;
        const st = this.statsFor(p);
        const sel = p.id === this.selectedPositionId;
        const w = Math.max(2, x2 - x1);
        const pctT = (p.meta.tp / p.price - 1) * 100, pctS = (p.meta.sl / p.price - 1) * 100;
        out.push(`<g data-pos="${p.id}">`);
        out.push(`<rect x="${x1}" y="${Math.min(yE, yT)}" width="${w}" height="${Math.abs(yT - yE)}" fill="rgba(16,185,129,${sel ? 0.22 : 0.14})" stroke="rgba(16,185,129,0.6)" stroke-width="${sel ? 1.5 : 0.5}" style="pointer-events:auto;cursor:pointer" data-part="body"/>`);
        out.push(`<rect x="${x1}" y="${Math.min(yE, yS)}" width="${w}" height="${Math.abs(yS - yE)}" fill="rgba(244,63,94,${sel ? 0.22 : 0.14})" stroke="rgba(244,63,94,0.6)" stroke-width="${sel ? 1.5 : 0.5}" style="pointer-events:auto;cursor:pointer" data-part="body"/>`);
        out.push(`<line x1="${x1}" x2="${x1 + w}" y1="${yE}" y2="${yE}" stroke="#e2e8f0" stroke-width="1.5"/>`);
        const pr = this.positionResults[p.id];
        if (pr) {
          // garis stop (trailing) bertangga dari mesin 5 menit + titik keluar
          const xOf = (t) => {
            const ct = this.annotationCandleTime({ bar_date: t.slice(0, 10), bar_time: t.length > 10 ? t : null });
            const k = ct === null ? undefined : this.candleIndex.get(String(ct));
            return k === undefined ? null : ts.logicalToCoordinate(k);
          };
          const xEnd = pr.exit ? xOf(pr.exit.time) : x1 + w;
          for (let i = 0; i < (pr.path || []).length; i++) {
            const xa = xOf(pr.path[i].t), xb = i + 1 < pr.path.length ? xOf(pr.path[i + 1].t) : xEnd;
            const yy = ser.priceToCoordinate(pr.path[i].stop);
            if (xa === null || xb === null || yy === null) continue;
            out.push(`<line x1="${xa}" x2="${Math.max(xa, xb)}" y1="${yy}" y2="${yy}" stroke="#fb923c" stroke-width="1.3" stroke-dasharray="4 2"/>`);
            if (i + 1 < pr.path.length) {
              const yn = ser.priceToCoordinate(pr.path[i + 1].stop);
              if (yn !== null && xb !== null) out.push(`<line x1="${xb}" x2="${xb}" y1="${yy}" y2="${yn}" stroke="#fb923c" stroke-width="1.3" stroke-dasharray="4 2"/>`);
            }
          }
          if (pr.exit && xEnd !== null) {
            const ye = ser.priceToCoordinate(pr.exit.price);
            if (ye !== null) {
              const col = pr.exit.pct >= 0 ? '#34d399' : '#fb7185';
              out.push(`<circle cx="${xEnd}" cy="${ye}" r="5" fill="${col}" stroke="#0b1120" stroke-width="2"/>`);
              out.push(`<text x="${xEnd + 8}" y="${ye + 4}" fill="${col}" font-size="10.5" font-family="ui-monospace,monospace" style="paint-order:stroke;stroke:#0b1120;stroke-width:3px;pointer-events:none">keluar ${this.formatNum(pr.exit.price)} (${pr.exit.pct >= 0 ? '+' : ''}${pr.exit.pct.toFixed(1)}%)</text>`);
            }
          }
        }
        if (!pr && st && st.trailLevel && st.peak > p.price) {
          const yTr = ser.priceToCoordinate(st.trailLevel), yPk = ser.priceToCoordinate(st.peak);
          if (yTr !== null) out.push(`<line x1="${x1}" x2="${x1 + w}" y1="${yTr}" y2="${yTr}" stroke="#fb923c" stroke-width="1.2" stroke-dasharray="5 3"/>`);
          if (yPk !== null) out.push(`<line x1="${x1}" x2="${x1 + w}" y1="${yPk}" y2="${yPk}" stroke="#fbbf24" stroke-width="0.8" stroke-dasharray="2 3"/>`);
        }
        const txt = (x, y, t, color, anchor = 'start', size = 10.5) => `<text x="${x}" y="${y}" text-anchor="${anchor}" fill="${color}" font-size="${size}" font-family="ui-monospace,monospace" style="paint-order:stroke;stroke:#0b1120;stroke-width:3px;pointer-events:none">${t}</text>`;
        out.push(txt(x1 + 4, Math.min(yE, yT) - 5, `Target ${this.formatNum(p.meta.tp)} (+${pctT.toFixed(2)}%)`, '#6ee7b7'));
        out.push(txt(x1 + 4, Math.max(yE, yS) + 13, `Stop ${this.formatNum(p.meta.sl)} (${pctS.toFixed(2)}%)`, '#fda4af'));
        if (st) {
          const info = `${this.formatNum(p.price)} • R:R ${st.rr === null ? '-' : st.rr.toFixed(2)}${st.peak > p.price ? ' • puncak +' + st.mfe.toFixed(1) + '%' : ''}`;
          const room = plotW - (x1 + w) > info.length * 6.4 + 10;
          out.push(room ? txt(x1 + w + 6, yE + 4, info, '#e2e8f0') : txt(x1 + 4, yE + 13 > Math.max(yE, yS) ? yE - 3 : yE + 13, info, '#e2e8f0'));
        }
        if (sel) {
          const cx = x1 + w / 2;
          // garis bantu tarik (tebal 14px, tidak terlihat) + kotak pegangan kecil yang terlihat
          const grip = (y, part, cursor) => `<rect x="${x1}" y="${y - 7}" width="${w}" height="14" fill="transparent" style="pointer-events:auto;cursor:${cursor}" data-part="${part}"/>`
            + `<rect x="${cx - 5}" y="${y - 5}" width="10" height="10" rx="2" fill="#0b1120" stroke="#e2e8f0" stroke-width="1.5" style="pointer-events:auto;cursor:${cursor}" data-part="${part}"/>`;
          out.push(grip(yT, 'tp', 'ns-resize'));
          out.push(grip(yS, 'sl', 'ns-resize'));
          out.push(grip(yE, 'entry', 'ns-resize'));
          const yTop = Math.min(yT, yS), yBot = Math.max(yT, yS);
          out.push(`<rect x="${x1 + w - 7}" y="${yTop}" width="14" height="${yBot - yTop}" fill="transparent" style="pointer-events:auto;cursor:ew-resize" data-part="end"/>`);
          out.push(`<rect x="${x1 + w - 5}" y="${yE - 5}" width="10" height="10" rx="2" fill="#0b1120" stroke="#94a3b8" stroke-width="1.5" style="pointer-events:auto;cursor:ew-resize" data-part="end"/>`);
          // tombol hapus di pojok kanan atas kotak
          const asking = this.pendingDeleteId === p.id;
          const bx = x1 + w - 9, by = yTop + 9;
          out.push(`<g style="pointer-events:auto;cursor:pointer" data-part="delete"><circle cx="${bx}" cy="${by}" r="8" fill="${asking ? '#e11d48' : '#0b1120'}" stroke="#fda4af" stroke-width="1.2" data-part="delete"/>`
            + `<path d="M${bx - 3} ${by - 3} L${bx + 3} ${by + 3} M${bx + 3} ${by - 3} L${bx - 3} ${by + 3}" stroke="#fff" stroke-width="1.6" data-part="delete"/></g>`);
          if (asking) out.push(txt(bx - 12, by + 4, 'klik lagi untuk hapus', '#fda4af', 'end'));
        }
        out.push('</g>');
      }
      svg.innerHTML = out.join('');
      if (!svg._bound) {
        svg._bound = true;
        svg.addEventListener('mousedown', (ev) => this.onPositionMouseDown(ev));
        window.addEventListener('keydown', (ev) => this.onPositionKey(ev));
      }
    },

    onPositionMouseDown(ev) {
      const t = ev.target;
      const part = t?.getAttribute?.('data-part') || t?.closest?.('[data-part]')?.getAttribute('data-part');
      const g = t?.closest?.('[data-pos]');
      if (!part || !g || ev.button !== 0) return;
      ev.preventDefault(); ev.stopPropagation();
      const id = Number(g.getAttribute('data-pos'));
      const wasSelected = this.selectedPositionId === id;
      this.selectedPositionId = id;
      const p = this.selectedPosition;
      if (!p) return;
      if (part === 'delete') { this.deleteAnnotation(p, true); return; }
      const chart = Alpine.raw(this.mainChart), ser = Alpine.raw(this.candleSeries);
      const el = document.getElementById('tradeMainChart');
      chart.applyOptions({ handleScroll: false, handleScale: false });
      const r0 = el.getBoundingClientRect();
      const s0 = this.positionIndexes(p);
      const orig = { price: p.price, tp: p.meta.tp, sl: p.meta.sl, bars: s0 ? s0.end - s0.start : 20, start: s0 ? s0.start : 0,
        lg: chart.timeScale().coordinateToLogical(ev.clientX - r0.left), pr: ser.coordinateToPrice(ev.clientY - r0.top) };
      let moved = false;
      const move = (e) => {
        if (!moved && Math.abs(e.clientX - ev.clientX) + Math.abs(e.clientY - ev.clientY) < 3) return;
        moved = true;
        const r = el.getBoundingClientRect();
        if (part === 'end') {
          const lg = chart.timeScale().coordinateToLogical(e.clientX - r.left);
          const s = this.positionIndexes(p);
          if (lg !== null && s) { const end = this.endFor(s.start, Math.max(1, Math.round(lg) - s.start)); p.meta.end_date = end.date; p.meta.end_time = end.time; }
        } else if (part === 'body') {
          // geser seluruh kotak: waktu entry + semua harga ikut bergeser
          const lg = chart.timeScale().coordinateToLogical(e.clientX - r.left);
          const pr = ser.coordinateToPrice(e.clientY - r.top);
          const candles = this.payload.candles;
          if (lg !== null && orig.lg !== null) {
            const k = Math.min(candles.length - 1, Math.max(0, orig.start + Math.round(lg - orig.lg)));
            const info = this.candleBarInfo(candles[k]);
            p.bar_date = info.date; p.bar_time = info.time;
            const end = this.endFor(k, orig.bars); p.meta.end_date = end.date; p.meta.end_time = end.time;
          }
          if (pr !== null && orig.pr !== null) {
            const d = pr - orig.pr;
            if (orig.sl + d > 0) { p.price = this.roundPrice(orig.price + d); p.meta.tp = this.roundPrice(orig.tp + d); p.meta.sl = this.roundPrice(orig.sl + d); }
          }
        } else {
          const price = ser.coordinateToPrice(e.clientY - r.top);
          if (price !== null && price > 0) {
            const v = this.roundPrice(price);
            if (part === 'tp' && v > p.price) p.meta.tp = v;
            if (part === 'sl' && v < p.price && v > 0) p.meta.sl = v;
            if (part === 'entry' && v < p.meta.tp && v > p.meta.sl) p.price = v;
          }
        }
        this.drawPositions();
      };
      const up = () => {
        window.removeEventListener('mousemove', move); window.removeEventListener('mouseup', up);
        chart.applyOptions({ handleScroll: true, handleScale: true });
        if (moved) this.savePosition(p);
        else if (part === 'body' && wasSelected) { /* klik biasa: tetap terpilih */ }
        this.drawPositions();
      };
      window.addEventListener('mousemove', move); window.addEventListener('mouseup', up);
      this.drawPositions();
    },

    onPositionKey(e) {
      if (!this.selectedPosition) return;
      const tag = (e.target?.tagName || '').toLowerCase();
      if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
      if (e.key === 'Delete' || e.key === 'Backspace') { e.preventDefault(); this.deleteAnnotation(this.selectedPosition, true); }
      if (e.key === 'Escape') { this.selectedPositionId = null; this.drawPositions(); }
    },

    valueAt(series, time) {
      const pts = series === this.candleSeries ? this.payload.candles
        : series === this.rsiSeries ? this.payload.rsi14
          : this.payload.macd?.macd;
      const p = (pts || []).find((x) => String(x.time) === String(time));
      if (!p) return null;
      return p.close !== undefined ? p.close : p.value;
    },

    updateHover(time) {
      const key = String(time);
      const i = this.candleIndex?.get(key);
      if (i === undefined) { this.hover = null; return; }
      const c = this.payload.candles[i];
      const prev = i > 0 ? this.payload.candles[i - 1] : null;
      const find = (arr) => {
        if (!arr) return null;
        const list = Alpine.raw(arr);
        let map = valueMaps.get(list);
        if (!map) { map = new Map(list.map((x) => [String(x.time), x.value])); valueMaps.set(list, map); }
        return map.has(key) ? Number(map.get(key)) : null;
      };
      this.hover = {
        time: this.formatTime(c.time),
        open: c.open, high: c.high, low: c.low, close: c.close,
        change: prev && prev.close ? ((c.close - prev.close) / prev.close) * 100 : null,
        volume: find(this.payload.volume),
        rsi: find(this.payload.rsi14),
        macd: find(this.payload.macd?.macd),
        news: this.newsByTime?.get(key) || null,
      };
    },

    // ── Low/High harian (keterangan, bukan sinyal): hanya timeframe intraday ──
    toggleDayExtremes() {
      this.showDayExtremes = !this.showDayExtremes;
      try { localStorage.setItem('chart.dayExtremes', this.showDayExtremes ? '1' : '0'); } catch (e) { /* opsional */ }
      this.applyMarkers();
    },

    // ── Kenaikan >=5% (zigzag harga tutup; dihitung setelah kejadian, BUKAN sinyal beli) ──
    toggleSwings() {
      this.showSwings = !this.showSwings;
      try { localStorage.setItem('chart.swings', this.showSwings ? '1' : '0'); } catch (e) { /* opsional */ }
      this.applyMarkers();
    },

    swingLegs(th = 0.05) {
      const c = this.payload.candles || [];
      if (c.length < 2) return [];
      const legs = [];
      let lo = c[0].close, il = 0, hi = c[0].close, ih = 0, dir = 0;
      for (let i = 1; i < c.length; i++) {
        const p = c[i].close;
        if (dir >= 0) {
          if (p > hi) { hi = p; ih = i; }
          if (dir === 0 && hi >= lo * (1 + th)) dir = 1;
          if (dir === 1 && p <= hi * (1 - th)) { legs.push([il, ih]); dir = -1; lo = p; il = i; }
          else if (dir === 0 && p < lo) { lo = p; il = i; }
        } else {
          if (p < lo) { lo = p; il = i; }
          if (p >= lo * (1 + th)) { dir = 1; hi = p; ih = i; }
        }
      }
      if (dir === 1) legs.push([il, ih]);
      return legs.filter(([a, b]) => c[b].close >= c[a].close * (1 + th));
    },

    swingMarkers() {
      if (!this.showSwings) return [];
      const c = this.payload.candles || [];
      const out = [];
      for (const [a, b] of this.swingLegs()) {
        const pct = (c[b].close / c[a].close - 1) * 100;
        out.push({ time: c[a].time, position: 'belowBar', color: '#a3e635', shape: 'arrowUp', size: 0.8, text: 'mulai' });
        out.push({ time: c[b].time, position: 'aboveBar', color: '#a3e635', shape: 'circle', size: 0.6, text: '+' + pct.toFixed(1).replace('.', ',') + '%' });
      }
      return out;
    },

    dayExtremeMarkers() {
      if (!this.showDayExtremes || !this.isIntraday) return [];
      const days = new Map();
      for (const c of (this.payload.candles || [])) {
        const d = Math.floor(Number(c.time) / 86400);
        const g = days.get(d) || { lo: c, hi: c };
        if (c.low < g.lo.low) g.lo = c;
        if (c.high > g.hi.high) g.hi = c;
        days.set(d, g);
      }
      const out = [];
      for (const g of days.values()) {
        out.push({ time: g.lo.time, position: 'belowBar', color: '#94a3b8', shape: 'circle', size: 0.5, text: 'L ' + this.formatNum(g.lo.low) });
        out.push({ time: g.hi.time, position: 'aboveBar', color: '#94a3b8', shape: 'circle', size: 0.5, text: 'H ' + this.formatNum(g.hi.high) });
      }
      return out;
    },

    // ── Pola otomatis (keterangan, bukan sinyal) ──────────────────────────────
    togglePatterns() {
      this.showPatterns = !this.showPatterns;
      try { localStorage.setItem('chart.patterns', this.showPatterns ? '1' : '0'); } catch (e) { /* opsional */ }
      this.drawPatternLines();
      this.applyMarkers();
    },

    patternColor(side) {
      return side === 'up' ? '#34d399' : (side === 'down' ? '#fb7185' : '#cbd5e1');
    },

    patternMarkers() {
      if (!this.showPatterns) return [];
      return (this.payload.patterns?.events || []).map((e) => ({
        time: e.time,
        position: e.side === 'up' ? 'belowBar' : 'aboveBar',
        color: this.patternColor(e.side),
        shape: e.code.startsWith('break') ? 'square' : 'circle',
        size: 0.6,
        text: e.short,
      }));
    },

    drawPatternLines() {
      if (!this.candleSeries) return;
      patternLines.forEach((line) => this.candleSeries.removePriceLine(line));
      patternLines = [];
      if (!this.showPatterns) return;
      const p = this.payload.patterns || {};
      for (const [level, color, title] of [[p.resistance, '#fbbf24', 'RESISTEN'], [p.support, '#60a5fa', 'SUPPORT']]) {
        if (!level) continue;
        patternLines.push(this.candleSeries.createPriceLine({
          price: Number(level.price), color, lineWidth: 1, lineStyle: LightweightCharts.LineStyle.LargeDashed,
          axisLabelVisible: true, title: `${title} ×${level.touches}`,
        }));
      }
    },

    // ── Bentuk besar: double top/bottom, segitiga, bendera ────────────────────
    toggleShapes() {
      this.showShapes = !this.showShapes;
      try { localStorage.setItem('chart.shapes', this.showShapes ? '1' : '0'); } catch (e) { /* opsional */ }
      this.applyMarkers();
      this.makeLabelRoom();
    },

    shapeColor(s) {
      if (s.status !== 'sah') return '#c4b5fd';
      return s.side === 'up' ? '#2dd4bf' : '#f472b6';
    },

    // Yang digambar: bentuk yang masih ditunggu + satu riwayat yang diklik. Riwayat lain tidak menumpuk di chart.
    get visibleShapes() {
      return (this.payload.shapes || []).filter((s) => s.status !== 'sah' || s.id === this.selectedShapeId);
    },

    get formingShapes() {
      return (this.payload.shapes || []).filter((s) => s.status !== 'sah').reverse();
    },

    get confirmedShapes() {
      return (this.payload.shapes || []).filter((s) => s.status === 'sah').reverse();
    },

    toggleShapeHistory() {
      this.showShapeHistory = !this.showShapeHistory;
      if (!this.showShapeHistory && this.selectedShapeId) { this.selectedShapeId = null; this.applyMarkers(); }
    },

    selectShape(s) {
      this.selectedShapeId = this.selectedShapeId === s.id ? null : s.id;
      this.applyMarkers();
    },

    guideOf(code) {
      return this.patternGuide.entries[code] || null;
    },

    get timeframeWords() {
      return ({ '5m': '5 menit', '15m': '15 menit', '1h': '1 jam', '1d': 'harian', '1w': 'mingguan' })[this.timeframe] || this.timeframe;
    },

    // Hasil uji hanya diukur pada grafik 15 menit; di grafik lain angkanya tidak dipakai
    testLine(code) {
      const g = this.guideOf(code);
      if (this.timeframe !== this.patternGuide.timeframe) return 'Grafik ' + this.timeframeWords + ' belum diuji.';
      if (!g || !g.test) return 'Belum ada angka uji untuk bentuk yang belum tembus.';
      const pct = (v) => (v >= 0 ? '+' : '') + v.toFixed(2) + '%';
      return `Uji kita (${g.test.n} kali): dibeli setelah muncul, harga naik sampai sore ${g.test.up} dari 100. Rata-rata ${pct(g.test.net)} setelah biaya, beli acak ${pct(g.test.random)}.`;
    },

    shapeWait(s) {
      const text = String(s.note || '');
      return text.charAt(0).toUpperCase() + text.slice(1) + ' (candle ' + this.timeframeWords + ').';
    },

    // Seberapa jauh harga terakhir dari batas yang ditunggu
    shapeDistance(s) {
      const price = Number(this.lastClose);
      if (!(price > 0) || !(s.triggers || []).length) return '';
      const parts = s.triggers.map((t) => {
        const gap = t.dir === 'below' ? price - t.price : t.price - price;
        const word = t.dir === 'below' ? 'di bawah' : 'di atas';
        if (gap === 0) return `tepat di batas ${this.formatNum(t.price)}, belum melewatinya`;
        if (gap < 0) return `sudah ${word} batas, tunggu candle selesai`;
        return `masih ${this.formatNum(Math.round(gap))} poin (${(100 * gap / price).toFixed(1)}%) dari batas ${t.dir === 'below' ? 'bawah' : 'atas'}`;
      });
      return 'Harga terakhir ' + this.formatNum(price) + ': ' + parts.join('; ') + '.';
    },

    // Hitungan untuk pembelian BARU: ruang ke resisten vs rugi bila level jual awal tersentuh. Bukan saran.
    get buyCalc() {
      const price = Number(this.calcPrice === '' ? this.lastClose : this.calcPrice);
      const shares = Math.max(1, Math.floor(Number(this.calcLots) || 0)) * 100;
      if (!(price > 0)) return null;
      const stopPct = this.trailActivate ? Number(this.preSl) : Number(this.trailPct);
      const stop = stopPct > 0 ? this.tickFloor(price * (1 - stopPct / 100)) : null;
      const level = Number(this.payload.patterns?.resistance?.price || 0);
      const resistance = level > price ? level : null;
      const room = resistance === null ? null : { pct: 100 * (resistance / price - 1), rp: (resistance - price) * shares };
      const risk = stop === null ? null : { pct: 100 * (stop / price - 1), rp: (price - stop) * shares };
      let compare = '';
      if (room && risk && room.rp > 0) {
        const ratio = risk.rp / room.rp;
        compare = ratio > 1.05 ? `Risikonya ${ratio.toFixed(1)} kali lebih besar daripada ruang ke resisten.`
          : (ratio < 0.95 ? `Ruang ke resisten ${(1 / ratio).toFixed(1)} kali lebih besar daripada risikonya.` : 'Risiko dan ruang ke resisten kira-kira sama besar.');
      } else if (!room) {
        compare = 'Tidak ada resisten terbaca di atas harga ini, jadi ruang naiknya tidak bisa diukur dari chart.';
      }
      return { price, stop, stopPct, resistance, room, risk, compare, cost: 0.004 * price * shares };
    },

    rupiah(v) {
      return 'Rp' + this.formatNum(Math.round(v));
    },

    shapeMarkers() {
      if (!this.showShapes) return [];
      return this.visibleShapes.map((s) => ({
        time: s.time,
        position: s.side === 'up' ? 'belowBar' : 'aboveBar',
        color: this.shapeColor(s),
        shape: s.side === 'up' ? 'arrowUp' : (s.side === 'down' ? 'arrowDown' : 'circle'),
        text: s.short,
      }));
    },

    drawShapes() {
      const chart = this.mainChart ? Alpine.raw(this.mainChart) : null;
      if (shapeChart && shapeChart === chart) {
        for (const series of shapeSeries) { try { chart.removeSeries(series); } catch (e) {} }
      }
      shapeSeries = [];
      shapeChart = chart;
      if (!chart || !this.showShapes) return;
      for (const s of this.visibleShapes) {
        for (const points of s.lines) {
          // library menolak dua titik di waktu yang sama
          const data = points.filter((p, i) => i === 0 || p.time !== points[i - 1].time);
          if (data.length < 2) continue;
          const series = chart.addLineSeries({
            color: this.shapeColor(s), lineWidth: 2,
            lineStyle: s.status === 'sah' ? LightweightCharts.LineStyle.Solid : LightweightCharts.LineStyle.Dashed,
            priceLineVisible: false, lastValueVisible: false, crosshairMarkerVisible: false,
            autoscaleInfoProvider: () => null,
          });
          series.setData(data);
          shapeSeries.push(series);
        }
      }
    },

    // 6 kejadian terbaru untuk daftar di bawah legenda
    get recentPatterns() {
      return (this.payload.patterns?.events || []).slice(-6).reverse();
    },

    patternWhen(at) {
      const s = String(at || '');
      return s.slice(8, 10) + '/' + s.slice(5, 7) + (s.length > 10 ? ' ' + s.slice(11, 16) : '');
    },

    drawStrategyPriceLines() {
      if (!this.candleSeries || !this.levels) return;
      const lv = this.levels;
      const line = (opts) => priceLines.push(this.candleSeries.createPriceLine(opts));

      if (lv.entry > 0) {
        line({
          price: Number(lv.entry),
          color: '#38bdf8',
          lineWidth: 2,
          lineStyle: LightweightCharts.LineStyle.Solid,
          axisLabelVisible: true,
          title: 'ENTRY',
        });
      }
      if (lv.stop_loss > 0) {
        line({
          price: Number(lv.stop_loss),
          color: '#f43f5e',
          lineWidth: 2,
          lineStyle: LightweightCharts.LineStyle.Dashed,
          axisLabelVisible: true,
          title: lv.stop_title || `SL ${lv.sl_pct}%`,
        });
      }
      if (lv.target_1 > 0) {
        line({
          price: Number(lv.target_1),
          color: '#10b981',
          lineWidth: 1.5,
          lineStyle: LightweightCharts.LineStyle.Dashed,
          axisLabelVisible: true,
          title: `TP1 (+${lv.tp1_pct}%)`,
        });
      }
      if (lv.target_2 && lv.target_2 > 0) {
        line({
          price: Number(lv.target_2),
          color: '#34d399',
          lineWidth: 1,
          lineStyle: LightweightCharts.LineStyle.Dotted,
          axisLabelVisible: true,
          title: `TP2 (+${lv.tp2_pct}%)`,
        });
      }
      if (lv.trailing_active && lv.trailing_stop > 0) {
        line({
          price: Number(lv.trailing_stop),
          color: '#fb923c',
          lineWidth: 2,
          lineStyle: LightweightCharts.LineStyle.LargeDashed,
          axisLabelVisible: true,
          title: `TRAIL ${lv.trailing_pullback_pct}%`,
        });
      }
    },

    // Hanya dipakai saat mode live dimatikan: perbarui angka harga di header, TIDAK mengubah candle
    // (dulu harga hari ini ditempelkan ke candle terakhir arsip sehingga muncul candle palsu).
    async fetchLiveQuote() {
      try {
        const res = await fetch(this.quoteUrl, { headers: { 'Accept': 'application/json' } });
        if (!res.ok) return;
        const q = await res.json();
        const last = Number(q.last ?? q.price ?? 0);
        if (last <= 0) return;
        this.livePrice = last;
        this.liveStatusText = 'LIVE MATI';
      } catch (e) {
        this.liveStatusText = 'OFFLINE';
      }
    },
  };
}
</script>
