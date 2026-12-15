{{-- Chart interaktif + tanda saya. Dipakai di /trades/{id} dan /pola/{kode}. Butuh \$ticker. --}}
  {{-- ── INTERACTIVE STRATEGY CHART (timeframe, rentang, indikator, panel sinkron) ── --}}
  <div x-ref="chartCard" class="glass-card rounded-2xl border border-slate-800 overflow-hidden bg-[#0b1120]"
       :class="fullscreen ? 'rounded-none' : ''"
       :style="fullscreen && !nativeFullscreen ? 'position:fixed;inset:0;z-index:60;overflow-y:auto;background:#0b1120' : (fullscreen ? 'background:#0b1120;overflow-y:auto' : '')">

    {{-- Toolbar: baris 1 = waktu & tampilan layar, baris 2 = isi chart, tanda, dan jual otomatis --}}
    <div class="bg-slate-900/70 border-b border-slate-800 text-xs">
      <div class="flex flex-wrap items-center gap-2 px-3 sm:px-4 pt-3 pb-2">
        {{-- Timeframe --}}
        <div class="inline-flex items-center h-8 rounded-lg bg-slate-950/70 border border-slate-700/70 p-0.5" role="group" aria-label="Timeframe">
          <template x-for="tf in timeframeOptions" :key="tf.key">
            <button type="button"
                    @click="switchTimeframe(tf.key)"
                    :disabled="loading || !isAvailable(tf.key)"
                    :title="isAvailable(tf.key) ? tf.title : 'Data ' + tf.label + ' belum tersedia untuk tanggal trade ini'"
                    :class="timeframe === tf.key
                      ? 'bg-sky-500/25 text-sky-100'
                      : (isAvailable(tf.key) ? 'text-slate-400 hover:text-slate-100' : 'text-slate-600 cursor-not-allowed')"
                    class="h-full px-2.5 rounded-md font-semibold tabular-nums transition"
                    x-text="tf.label"></button>
          </template>
        </div>

        {{-- Rentang --}}
        <div class="inline-flex items-center h-8 rounded-lg bg-slate-950/70 border border-slate-700/70 p-0.5" role="group" aria-label="Rentang">
          <template x-for="r in rangeOptions" :key="r.key">
            <button type="button"
                    @click="applyRange(r.key)"
                    :class="activeRange === r.key ? 'bg-slate-700 text-slate-100' : 'text-slate-400 hover:text-slate-100'"
                    class="h-full px-2.5 rounded-md font-medium transition"
                    x-text="r.label"></button>
          </template>
          <button type="button" x-show="!stockMode" @click="applyRange('trade')"
                  :class="activeRange === 'trade' ? 'bg-sky-500/25 text-sky-100' : 'text-sky-300/80 hover:text-sky-200'"
                  class="h-full px-2.5 rounded-md font-medium transition">Fokus trade</button>
        </div>

        <div class="ml-auto flex items-center gap-2">
          <div x-show="liveAllowed" class="inline-flex items-center gap-2">
            <span class="hidden sm:inline text-[11px] text-slate-400 tabular-nums" x-show="liveOn && liveInfo" x-text="liveInfo"></span>
            <button type="button" @click="toggleLive()" :aria-pressed="liveOn ? 'true' : 'false'"
                    :class="liveOn ? 'border-emerald-500/50 text-emerald-200 bg-emerald-500/10' : 'border-slate-700 text-slate-400 hover:text-slate-200'"
                    class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border font-semibold transition"
                    title="Candle terbaru dari Yahoo tiap 30 detik pada jam bursa. Harga tertunda sekitar 10 menit.">
              <span class="w-1.5 h-1.5 rounded-full" :class="liveOn ? 'bg-emerald-400 animate-pulse' : 'bg-slate-600'"></span>
              Live
            </button>
          </div>
          <button type="button" @click="toggleFullscreen()"
                  class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-slate-700 text-slate-300 hover:text-slate-100 hover:bg-slate-800 transition"
                  :title="fullscreen ? 'Keluar layar penuh (Esc)' : 'Layar penuh'">
            <template x-if="!fullscreen"><x-heroicon-o-arrows-pointing-out class="w-3.5 h-3.5" /></template>
            <template x-if="fullscreen"><x-heroicon-o-arrows-pointing-in class="w-3.5 h-3.5" /></template>
            <span class="hidden md:inline" x-text="fullscreen ? 'Keluar' : 'Layar penuh'"></span>
          </button>
        </div>
      </div>

      <div class="relative flex flex-wrap items-center gap-x-4 gap-y-2 px-3 sm:px-4 pb-3">
        {{-- Tampilkan di chart --}}
        <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Tampilkan di chart">
          <div x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
            <button type="button" @click="open = !open" :aria-expanded="open ? 'true' : 'false'"
                    :class="open ? 'border-slate-500 bg-slate-800 text-slate-100' : 'border-slate-700 text-slate-300 hover:bg-slate-800'"
                    class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border font-medium transition">
              <x-heroicon-o-adjustments-horizontal class="w-3.5 h-3.5" /> Indikator
              <span class="px-1.5 rounded bg-slate-700 text-slate-200 tabular-nums" x-text="indicatorOptions.filter((i) => indicators[i.key]).length"></span>
              <x-heroicon-o-chevron-down class="w-3 h-3" />
            </button>
            <div x-show="open" x-cloak class="rounded-xl border border-slate-700 shadow-2xl p-1.5"
                 style="position:absolute;top:100%;left:12px;width:220px;z-index:30;background:#0f172a">
              <template x-for="ind in indicatorOptions" :key="ind.key">
                <button type="button" @click="toggleIndicator(ind.key)" :aria-pressed="indicators[ind.key] ? 'true' : 'false'"
                        class="w-full flex items-center gap-2 px-2.5 py-1.5 rounded-lg text-left hover:bg-slate-800 transition">
                  <span class="w-3 h-1 rounded-full" :style="'background:' + ind.color"></span>
                  <span class="flex-1" :class="indicators[ind.key] ? 'text-slate-100' : 'text-slate-500'" x-text="ind.label"></span>
                  <span x-show="indicators[ind.key]" class="text-emerald-400 font-bold">&#10003;</span>
                </button>
              </template>
            </div>
          </div>
          <button type="button" @click="togglePatterns()" :aria-pressed="showPatterns ? 'true' : 'false'"
                  :class="showPatterns ? 'bg-amber-500/20 border-amber-400/70 text-amber-100' : 'border-slate-700 text-slate-300 hover:bg-slate-800'"
                  class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border font-medium transition"
                  title="Pola candle, garis support/resisten, dan tanda tembus otomatis. Hanya keterangan, bukan sinyal.">
            <x-heroicon-o-eye class="w-3.5 h-3.5" /> Pola
          </button>
          <button type="button" @click="toggleSwings()" :aria-pressed="showSwings ? 'true' : 'false'"
                  :class="showSwings ? 'bg-lime-500/20 border-lime-400/70 text-lime-100' : 'border-slate-700 text-slate-300 hover:bg-slate-800'"
                  class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border font-medium transition"
                  title="Tandai tiap kenaikan 5% atau lebih (dari lembah ke puncak, puncak dianggap selesai setelah turun 5%). Dihitung setelah kejadian, jadi hanya keterangan, bukan sinyal beli.">
            <x-heroicon-o-arrow-trending-up class="w-3.5 h-3.5" /> Naik ≥5%
          </button>
          <button type="button" x-show="isIntraday" x-cloak @click="toggleDayExtremes()" :aria-pressed="showDayExtremes ? 'true' : 'false'"
                  :class="showDayExtremes ? 'bg-slate-500/25 border-slate-400/70 text-slate-100' : 'border-slate-700 text-slate-300 hover:bg-slate-800'"
                  class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border font-medium transition"
                  title="Tandai bar low dan high tiap hari (hanya timeframe 5m/15m/1J). Dilihat setelah hari berjalan, jadi hanya keterangan, bukan sinyal beli.">
            <x-heroicon-o-arrows-up-down class="w-3.5 h-3.5" /> Low/High
          </button>
          <button type="button" @click="toggleShapes()" :aria-pressed="showShapes ? 'true' : 'false'"
                  :class="showShapes ? 'bg-fuchsia-500/20 border-fuchsia-400/70 text-fuchsia-100' : 'border-slate-700 text-slate-300 hover:bg-slate-800'"
                  class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border font-medium transition"
                  title="Gambar dua puncak, dua lembah, segitiga, dan bendera otomatis, plus hitungan sebelum beli. Hanya keterangan, bukan sinyal.">
            <x-heroicon-o-presentation-chart-line class="w-3.5 h-3.5" /> Bentuk
          </button>
        </div>

        {{-- Tandai manual --}}
        <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Tandai di chart">
          <span class="text-slate-500">Tandai</span>
          <button type="button" @click="setAnnotateMode('buy')"
                  :class="annotateMode === 'buy' ? 'bg-cyan-500/25 border-cyan-400 text-cyan-100' : 'border-slate-700 text-cyan-300 hover:bg-cyan-500/10'"
                  class="h-8 px-2.5 rounded-lg border font-semibold transition">Beli</button>
          <button type="button" @click="setAnnotateMode('sell')"
                  :class="annotateMode === 'sell' ? 'bg-pink-500/25 border-pink-400 text-pink-100' : 'border-slate-700 text-pink-300 hover:bg-pink-500/10'"
                  class="h-8 px-2.5 rounded-lg border font-semibold transition">Jual</button>
          <button type="button" @click="setAnnotateMode('note')"
                  :class="annotateMode === 'note' ? 'bg-amber-500/25 border-amber-400 text-amber-100' : 'border-slate-700 text-amber-300 hover:bg-amber-500/10'"
                  class="h-8 px-2.5 rounded-lg border font-semibold transition">Catatan</button>
          <button type="button" @click="setAnnotateMode('position')"
                  :class="annotateMode === 'position' ? 'bg-emerald-500/25 border-emerald-400 text-emerald-100' : 'border-slate-700 text-emerald-300 hover:bg-emerald-500/10'"
                  class="inline-flex items-center gap-1 h-8 px-2.5 rounded-lg border font-semibold transition" title="Posisi Pembelian: entry, target, stop, trailing">
            <x-heroicon-o-arrows-up-down class="w-3.5 h-3.5" /> Posisi
          </button>
          <button type="button" @click="toggleTool('magnet')" :aria-pressed="magnet ? 'true' : 'false'"
                  :class="magnet ? 'bg-violet-500/25 border-violet-400 text-violet-100' : 'border-slate-700 text-slate-400 hover:bg-slate-800'"
                  class="inline-flex items-center justify-center h-8 w-8 rounded-lg border transition"
                  title="Magnet: klik menempel ke Open/High/Low/Close candle terdekat" aria-label="Magnet">
            <x-heroicon-o-cursor-arrow-ripple class="w-4 h-4" />
          </button>
          <button type="button" @click="toggleTool('ruler')" :aria-pressed="ruler ? 'true' : 'false'"
                  :class="ruler ? 'bg-violet-500/25 border-violet-400 text-violet-100' : 'border-slate-700 text-slate-400 hover:bg-slate-800'"
                  class="inline-flex items-center justify-center h-8 w-8 rounded-lg border transition"
                  title="Penggaris: tampilkan % dari harga beli dan dari puncak saat kursor bergerak" aria-label="Penggaris">
            <x-heroicon-o-calculator class="w-4 h-4" />
          </button>
        </div>

        {{-- Jual otomatis (pengaturan disembunyikan sampai dibuka) --}}
        <div class="ml-auto" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
          <button type="button" @click="open = !open" :aria-expanded="open ? 'true' : 'false'"
                  :class="open ? 'bg-orange-500/20 border-orange-400/70' : 'border-orange-500/40 hover:bg-orange-500/10'"
                  class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border text-orange-100 font-medium transition"
                  title="Jual otomatis: jual saat harga turun X% dari puncak sejak tanda Beli">
            <template x-if="isLockedSettings"><x-heroicon-o-lock-closed class="w-3.5 h-3.5 text-emerald-300" /></template>
            <span>Jual otomatis</span>
            <span class="text-orange-300 tabular-nums" x-text="trailPct + '%' + (trailTiered ? ' → ' + tightPct + '% setelah +' + tightAfter + '%' : '')"></span>
            <x-heroicon-o-chevron-down class="w-3 h-3" />
          </button>
          <div x-show="open" x-cloak class="rounded-xl border border-slate-700 shadow-2xl p-3 space-y-3 text-slate-300"
               style="position:absolute;top:100%;right:12px;width:min(380px, calc(100% - 24px));z-index:30;background:#0f172a">
            <p class="text-[11px] text-slate-400">Jual saat harga turun sekian persen dari puncak sejak tanda Beli (data 5 menit).</p>
            <div class="grid grid-cols-2 gap-3">
              <label class="flex flex-col gap-1"><span class="text-slate-400">Jarak trailing (%)</span>
                <input type="number" min="0.5" max="50" step="0.5" x-model.number="trailPct" @change="setTrail()"
                       class="w-full bg-slate-950 border border-slate-700 rounded-lg px-2 py-1.5 text-xs text-slate-100"></label>
              <label class="flex flex-col gap-1"><span class="text-slate-400">Dihitung dari</span>
                <select x-model="trailTrigger" @change="setTrail()" class="w-full bg-slate-950 border border-slate-700 rounded-lg py-1.5 text-xs text-slate-100">
                  <option value="low">sentuh (low)</option>
                  <option value="close">close bar</option>
                </select></label>
            </div>
            <label class="flex items-center gap-2 cursor-pointer" title="Trailing bertingkat: longgar di awal, dirapatkan setelah untung besar">
              <input type="checkbox" x-model="trailTiered" @change="setTrail()" class="rounded border-slate-600 bg-slate-950 text-orange-500">
              <span>Rapatkan setelah untung besar</span>
            </label>
            <div x-show="trailTiered" class="grid grid-cols-2 gap-3">
              <label class="flex flex-col gap-1"><span class="text-slate-400">Setelah untung (%)</span>
                <input type="number" min="0.5" max="500" step="1" x-model.number="tightAfter" @change="setTrail()"
                       class="w-full bg-slate-950 border border-slate-700 rounded-lg px-2 py-1.5 text-xs text-slate-100"></label>
              <label class="flex flex-col gap-1"><span class="text-slate-400">Jarak jadi (%)</span>
                <input type="number" min="0.5" max="50" step="0.5" x-model.number="tightPct" @change="setTrail()"
                       class="w-full bg-slate-950 border border-slate-700 rounded-lg px-2 py-1.5 text-xs text-slate-100"></label>
            </div>
            <label class="flex items-center gap-2 cursor-pointer" title="Trailing baru dipasang setelah untung X%; sebelum itu hanya stop awal tetap">
              <input type="checkbox" x-model="trailActivate" @change="setTrail()" class="rounded border-slate-600 bg-slate-950 text-orange-500">
              <span>Trailing baru aktif setelah untung</span>
            </label>
            <div x-show="trailActivate" class="space-y-2">
              <div class="grid grid-cols-2 gap-3">
                <label class="flex flex-col gap-1"><span class="text-slate-400">Aktif setelah (%)</span>
                  <input type="number" min="0.1" max="500" step="0.5" x-model.number="activateAt" @change="setTrail()"
                         class="w-full bg-slate-950 border border-slate-700 rounded-lg px-2 py-1.5 text-xs text-slate-100"></label>
                <label class="flex flex-col gap-1"><span class="text-slate-400">Stop awal (%)</span>
                  <input type="number" min="0" max="50" step="0.5" x-model="preSl" @change="setTrail()" placeholder="-"
                         class="w-full bg-slate-950 border border-slate-700 rounded-lg px-2 py-1.5 text-xs text-slate-100"></label>
              </div>
              <label class="flex items-center gap-2 cursor-pointer" title="Begitu trailing aktif, stop tidak boleh di bawah harga beli">
                <input type="checkbox" x-model="breakeven" @change="setTrail()" class="rounded border-slate-600 bg-slate-950 text-orange-500">
                <span>Stop minimal impas</span>
              </label>
            </div>
            <div class="pt-2 border-t border-slate-800">
              <span x-show="isLockedSettings" class="inline-flex items-center gap-1 text-emerald-300" title="Pengaturan sama dengan aturan yang dikunci 1 Des 2026">
                <x-heroicon-o-lock-closed class="w-3.5 h-3.5" /> Sama dengan aturan terkunci
              </span>
              <button type="button" x-show="lockedRule && !isLockedSettings" @click="useLockedRule()"
                      class="inline-flex items-center gap-1 h-8 px-2.5 rounded-lg border border-emerald-500/50 text-emerald-300 hover:bg-emerald-500/10">
                <x-heroicon-o-lock-closed class="w-3.5 h-3.5" /> Pakai aturan terkunci
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div x-show="annotateMode" x-cloak class="px-3 sm:px-4 py-2 border-b border-slate-800 text-[11px] bg-slate-900/60 text-slate-300 flex flex-wrap items-center gap-2">
      <span x-text="({buy:'Mode BELI aktif', sell:'Mode JUAL aktif', note:'Mode CATATAN aktif', position:'Mode POSISI PEMBELIAN aktif'})[annotateMode]" class="font-semibold"></span>
      <input x-show="annotateMode === 'note'" x-model="noteDraft" type="text" maxlength="255" placeholder="tulis catatan, lalu klik candle"
             class="px-2 py-1 rounded-md bg-slate-900 border border-amber-500/40 text-amber-100 text-xs" style="width:220px">
      <span x-show="annotateMode === 'position'" class="text-emerald-300">Klik candle untuk titik entry. Kotak target (+5%) & stop (-3,5%) dibuat otomatis.</span>
      <span class="text-slate-400" x-text="magnet ? 'Klik candle: harga menempel ke Open/High/Low/Close terdekat (Magnet aktif). Untuk presisi jam, pakai timeframe 5m/15m.' : 'Klik candle: harga = titik yang diklik (dibatasi rentang candle, dibulatkan ke fraksi harga). Penggaris menampilkan angkanya sebelum klik.'"></span>
      <span x-show="annotationError" class="text-rose-300" x-text="annotationError"></span>
    </div>

    {{-- Pola otomatis: candle dan garis support/resisten, dalam bahasa awam --}}
    <div x-show="showPatterns" x-cloak class="px-3 sm:px-4 py-3 border-b border-slate-800 bg-slate-950/40 text-xs text-slate-300 space-y-3">
      <div class="flex flex-wrap items-center gap-2">
        <span class="font-semibold text-amber-200 mr-1">Pola candle</span>
        <span class="ml-auto text-[11px] text-slate-500" x-show="payload.patterns?.last_closed" x-text="'candle selesai ' + patternWhen(payload.patterns?.last_closed)"></span>
      </div>
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
        <div class="rounded-lg border border-amber-500/30 bg-amber-500/5 px-3 py-2">
          <div class="text-[11px] text-slate-400">Atap terdekat (resisten): harga yang menahan kenaikan</div>
          <div class="flex flex-wrap items-baseline gap-2">
            <span class="text-lg font-mono font-semibold text-amber-300" x-text="payload.patterns?.resistance ? formatNum(payload.patterns.resistance.price) : '-'"></span>
            <span class="text-[11px] text-slate-500" x-show="payload.patterns?.resistance" x-text="payload.patterns?.resistance ? payload.patterns.resistance.touches + ' kali disentuh' : 'belum terbaca'"></span>
          </div>
        </div>
        <div class="rounded-lg border border-sky-500/30 bg-sky-500/5 px-3 py-2">
          <div class="text-[11px] text-slate-400">Lantai terdekat (support): harga yang menopang penurunan</div>
          <div class="flex flex-wrap items-baseline gap-2">
            <span class="text-lg font-mono font-semibold text-sky-300" x-text="payload.patterns?.support ? formatNum(payload.patterns.support.price) : '-'"></span>
            <span class="text-[11px] text-slate-500" x-show="payload.patterns?.support" x-text="payload.patterns?.support ? payload.patterns.support.touches + ' kali disentuh' : 'belum terbaca'"></span>
          </div>
        </div>
      </div>
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-2">
        <template x-for="e in recentPatterns" :key="e.at + e.code">
          <div class="rounded-lg border border-slate-800 px-3 py-2 space-y-0.5">
            <div class="flex flex-wrap items-center gap-2">
              <span class="font-semibold text-[11px]" :style="'color:' + patternColor(e.side)" x-text="e.short"></span>
              <span class="font-semibold text-slate-100" x-text="e.name + (e.level ? ' ' + formatNum(e.level) : '')"></span>
              <span class="ml-auto font-mono text-[11px] text-slate-500 whitespace-nowrap" x-text="patternWhen(e.at) + ' di ' + formatNum(e.close)"></span>
            </div>
            <p class="text-slate-300" x-text="guideOf(e.code)?.meaning"></p>
            <p class="text-[11px] text-slate-500" x-text="'Kata buku: ' + (guideOf(e.code)?.book || '-') + '. ' + testLine(e.code)"></p>
          </div>
        </template>
      </div>
      <p x-show="!recentPatterns.length" class="text-slate-500">Tidak ada pola pada candle yang terbaca.</p>
      <p class="text-[11px] text-slate-500">Keterangan saja, bukan sinyal beli atau jual.</p>
    </div>

    {{-- Bentuk besar: yang ditunggu di atas, riwayat dilipat, lalu hitungan sebelum beli --}}
    <div x-show="showShapes" x-cloak class="px-3 sm:px-4 py-3 border-b border-slate-800 bg-slate-950/40 text-xs text-slate-300 space-y-3">
      <div class="flex flex-wrap items-center gap-2">
        <span class="font-semibold text-fuchsia-200 mr-1">Bentuk</span>
        <span class="text-[11px] text-slate-500">garis putus dan tanda ? = belum jadi, garis penuh = sudah jadi</span>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-2 gap-2">
        <template x-for="s in formingShapes" :key="s.id">
          <div class="rounded-xl border border-violet-400/40 bg-violet-500/5 p-3 space-y-1">
            <div class="flex flex-wrap items-center gap-2">
              <span class="text-sm font-semibold text-violet-100" x-text="s.name"></span>
              <span class="ml-auto px-2 py-0.5 rounded border border-amber-400/60 bg-amber-500/10 text-amber-200 text-[10px] font-semibold">BELUM JADI</span>
            </div>
            <p class="text-slate-300" x-text="guideOf(s.code)?.meaning"></p>
            <p class="font-semibold text-slate-100" x-text="shapeWait(s)"></p>
            <p x-show="s.cancel" class="text-slate-400" x-text="s.cancel"></p>
            <p class="text-slate-400" x-text="shapeDistance(s)"></p>
            <p class="text-[11px] text-slate-500" x-text="'Kata buku: ' + (guideOf(s.code)?.book || '-') + '. ' + testLine(s.code)"></p>
          </div>
        </template>
      </div>
      <p x-show="!formingShapes.length" class="text-slate-400">Tidak ada bentuk yang sedang ditunggu di grafik ini.</p>

      <div x-show="confirmedShapes.length" class="space-y-1">
        <button type="button" @click="toggleShapeHistory()" :aria-expanded="showShapeHistory ? 'true' : 'false'"
                class="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-lg border border-slate-700 text-slate-300 hover:bg-slate-800 transition">
          <span class="inline-flex transition-transform" :class="showShapeHistory ? 'rotate-180' : ''"><x-heroicon-o-chevron-down class="w-3 h-3" /></span>
          <span x-text="'Riwayat yang sudah jadi (' + confirmedShapes.length + ')'"></span>
        </button>
        <div x-show="showShapeHistory" x-cloak class="space-y-1">
          <p class="text-[11px] text-slate-500">Klik satu baris untuk menggambarnya di chart. Klik lagi untuk menyembunyikan.</p>
          <template x-for="s in confirmedShapes" :key="s.id">
            <button type="button" @click="selectShape(s)" :aria-pressed="selectedShapeId === s.id ? 'true' : 'false'"
                    :class="selectedShapeId === s.id ? 'border-slate-500 bg-slate-800/80' : 'border-slate-800 hover:bg-slate-800/50'"
                    class="w-full flex flex-wrap items-center gap-x-2 gap-y-1 text-left px-3 py-2 rounded-lg border transition">
              <span class="px-1.5 py-0.5 rounded border border-slate-600 text-slate-200 text-[10px] font-semibold">SUDAH JADI</span>
              <span class="font-semibold" :style="'color:' + shapeColor(s)" x-text="s.name"></span>
              <span class="text-slate-400" x-text="s.note"></span>
              <span class="ml-auto font-mono text-[11px] text-slate-500" x-text="patternWhen(s.at)"></span>
              <span x-show="selectedShapeId === s.id" class="w-full text-slate-300" x-text="guideOf(s.code)?.meaning + ' Kata buku: ' + guideOf(s.code)?.book + '.'"></span>
              <span x-show="selectedShapeId === s.id" class="w-full text-[11px] text-slate-500" x-text="testLine(s.code)"></span>
            </button>
          </template>
        </div>
      </div>

      <div class="rounded-xl border border-slate-700 p-3 space-y-2">
        <div class="flex flex-wrap items-end gap-3">
          <span class="text-sm font-semibold text-slate-100 self-center">Hitung sebelum beli</span>
          <label class="flex flex-col gap-0.5"><span class="text-[11px] text-slate-400">Kalau beli di (Rp)</span>
            <input type="number" min="1" step="1" x-model="calcPrice" :placeholder="lastClose ?? ''"
                   class="bg-slate-950 border border-slate-700 rounded-lg px-2 py-1 text-xs text-slate-100" style="width:110px"></label>
          <label class="flex flex-col gap-0.5"><span class="text-[11px] text-slate-400">Jumlah lot</span>
            <input type="number" min="1" step="1" x-model.number="calcLots"
                   class="bg-slate-950 border border-slate-700 rounded-lg px-2 py-1 text-xs text-slate-100" style="width:80px"></label>
          <button type="button" x-show="calcPrice !== ''" @click="calcPrice = ''" class="h-8 px-2.5 rounded-lg border border-slate-700 text-slate-400 hover:text-slate-100">Pakai harga terakhir</button>
        </div>
        <template x-if="buyCalc">
          <div class="space-y-2">
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
              <div class="rounded-lg bg-slate-900/80 px-3 py-2">
                <div class="text-[11px] text-slate-400" x-text="'Ruang ke resisten' + (buyCalc.resistance ? ' ' + formatNum(buyCalc.resistance) : '')"></div>
                <div class="text-lg font-semibold text-emerald-300" x-text="buyCalc.room ? '+' + buyCalc.room.pct.toFixed(1) + '%' : '-'"></div>
                <div class="text-[11px] text-slate-500" x-text="buyCalc.room ? rupiah(buyCalc.room.rp) : 'tidak terbaca'"></div>
              </div>
              <div class="rounded-lg bg-slate-900/80 px-3 py-2">
                <div class="text-[11px] text-slate-400" x-text="'Rugi bila kena level jual' + (buyCalc.stop ? ' ' + formatNum(buyCalc.stop) : '')"></div>
                <div class="text-lg font-semibold text-rose-300" x-text="buyCalc.risk ? buyCalc.risk.pct.toFixed(1) + '%' : '-'"></div>
                <div class="text-[11px] text-slate-500" x-text="buyCalc.risk ? rupiah(buyCalc.risk.rp) : 'belum ada level jual awal'"></div>
              </div>
              <div class="rounded-lg bg-slate-900/80 px-3 py-2">
                <div class="text-[11px] text-slate-400">Biaya beli dan jual</div>
                <div class="text-lg font-semibold text-slate-200">sekitar 0.4%</div>
                <div class="text-[11px] text-slate-500" x-text="rupiah(buyCalc.cost)"></div>
              </div>
            </div>
            <p class="text-slate-200" x-show="buyCalc.compare" x-text="buyCalc.compare"></p>
            <p class="text-[11px] text-slate-500" x-show="buyCalc.stop" x-text="'Level jual dihitung ' + buyCalc.stopPct + '% di bawah harga beli (dari pengaturan Jual otomatis), belum termasuk biaya. Kalau harga loncat (gap), rugi bisa lebih besar.'"></p>
          </div>
        </template>
        <p class="text-[11px] text-slate-400">Jawab juga sebelum beli: apa alasannya dalam satu kalimat, apakah sahamnya ramai, dan IHSG sedang naik atau turun.</p>
      </div>
      <p class="text-[11px] text-slate-500">Keterangan dan hitungan saja, bukan sinyal atau saran beli. Yang belum jadi masih bisa batal.</p>
    </div>

    {{-- Legenda + info hover (OHLC, perubahan, volume, indikator, berita) --}}
    <div class="px-3 sm:px-4 py-2 border-b border-slate-800/80 text-[11px] min-h-[44px]">
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <span class="font-bold text-slate-200">{{ $ticker }}</span>
        <span class="text-slate-400" x-text="timeframeLabel"></span>
        <template x-if="hover">
          <span class="flex flex-wrap items-center gap-x-3 gap-y-1 font-mono tabular-nums text-slate-300">
            <span class="text-slate-400" x-text="hover.time"></span>
            <span>O <span class="text-slate-100" x-text="formatNum(hover.open)"></span></span>
            <span>H <span class="text-slate-100" x-text="formatNum(hover.high)"></span></span>
            <span>L <span class="text-slate-100" x-text="formatNum(hover.low)"></span></span>
            <span>C <span class="text-slate-100" x-text="formatNum(hover.close)"></span></span>
            <span :class="hover.change >= 0 ? 'text-emerald-400' : 'text-rose-400'"
                  x-text="hover.change === null ? '' : (hover.change >= 0 ? '+' : '') + hover.change.toFixed(2) + '%'"></span>
            <span x-show="hover.volume !== null">Vol <span class="text-slate-100" x-text="formatVolume(hover.volume)"></span></span>
            <span x-show="indicators.rsi && hover.rsi !== null" class="text-violet-300" x-text="'RSI ' + (hover.rsi ?? 0).toFixed(1)"></span>
            <span x-show="indicators.macd && hover.macd !== null" class="text-sky-300" x-text="'MACD ' + (hover.macd ?? 0).toFixed(2)"></span>
          </span>
        </template>
      </div>
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1 mt-1 text-slate-500">
        <span x-show="!stockMode" class="inline-flex items-center gap-1"><span class="w-3 h-0.5 bg-sky-400 inline-block"></span>Entry</span>
        <span x-show="!stockMode" class="inline-flex items-center gap-1"><span class="w-3 h-0.5 bg-rose-400 inline-block"></span>Stop loss</span>
        <span x-show="!stockMode" class="inline-flex items-center gap-1"><span class="w-3 h-0.5 bg-emerald-400 inline-block"></span>Target</span>
        <span x-show="!stockMode" class="inline-flex items-center gap-1"><span class="w-3 h-0.5 bg-orange-400 inline-block"></span>Trailing stop</span>
        <span class="inline-flex items-center gap-1"><span class="w-2 h-2 rounded-full bg-emerald-500/80 inline-block"></span><span class="w-2 h-2 rounded-full bg-rose-500/80 inline-block"></span>Berita (arahkan kursor)</span>
        <span x-show="indicators.volume" class="inline-flex items-center gap-1"><span class="w-2 h-2 rounded-sm bg-amber-400/80 inline-block"></span>Volume ≥1,5× rata-rata</span>
        <template x-if="hover && hover.news">
          <span class="text-slate-200" :class="hover.news.tag === 'CATALYST' ? 'text-emerald-300' : 'text-rose-300'"
                x-text="(hover.news.tag === 'CATALYST' ? 'Berita positif: ' : 'Berita risiko: ') + hover.news.title"></span>
        </template>
      </div>
    </div>

    {{-- Editor & ukuran Posisi Pembelian terpilih --}}
    <template x-if="selectedPosition">
      <div class="px-3 sm:px-4 py-3 border-b border-slate-800 bg-slate-950/40 text-[11px]">
        <div class="flex flex-wrap items-end gap-3">
          <div class="self-center">
            <div class="font-semibold text-emerald-300">Posisi Pembelian</div>
            <div class="text-slate-500" style="max-width:220px">Tarik badan kotak = geser. Tarik kotak kecil putih = ubah target/entry/stop, tepi kanan = durasi. Tombol × atau Delete = hapus.</div>
          </div>
          <label class="flex flex-col gap-0.5"><span class="text-slate-500">Entry (Rp)</span>
            <input type="number" step="any" class="w-24 bg-slate-900 border border-slate-700 rounded px-2 py-1 text-slate-100"
                   :value="selectedPosition.price" @change="updatePosition('price', $event.target.value)"></label>
          <label class="flex flex-col gap-0.5"><span class="text-emerald-400">Target (Rp)</span>
            <input type="number" step="any" class="w-24 bg-slate-900 border border-emerald-700/60 rounded px-2 py-1 text-slate-100"
                   :value="selectedPosition.meta.tp" @change="updatePosition('tp', $event.target.value)"></label>
          <label class="flex flex-col gap-0.5"><span class="text-rose-400">Stop (Rp)</span>
            <input type="number" step="any" class="w-24 bg-slate-900 border border-rose-700/60 rounded px-2 py-1 text-slate-100"
                   :value="selectedPosition.meta.sl" @change="updatePosition('sl', $event.target.value)"></label>
          <label class="flex flex-col gap-0.5"><span class="text-orange-300">Trailing (%)</span>
            <input type="number" step="0.5" min="0" class="w-20 bg-slate-900 border border-orange-700/60 rounded px-2 py-1 text-slate-100"
                   :value="selectedPosition.meta.trail_pct" @change="updatePosition('trail_pct', $event.target.value)"></label>
          <label class="flex flex-col gap-0.5"><span class="text-slate-500">Lama (bar)</span>
            <input type="number" step="1" min="1" class="w-16 bg-slate-900 border border-slate-700 rounded px-2 py-1 text-slate-100"
                   :value="positionStats?.bars ?? ''" @change="updatePosition('bars', $event.target.value)"></label>
          <button type="button" @click="deleteAnnotation(selectedPosition)" class="px-2 py-1 rounded border"
                  :class="pendingDeleteId === selectedPosition.id ? 'border-rose-500 bg-rose-600 text-white' : 'border-slate-700 text-slate-400 hover:text-rose-300'"
                  x-text="pendingDeleteId === selectedPosition.id ? 'Yakin? Klik lagi' : 'Hapus'"></button>
          <button type="button" @click="selectedPositionId = null; drawPositions()" class="px-2 py-1 rounded border border-slate-700 text-slate-400 hover:text-slate-200">Tutup</button>
        </div>
        <template x-if="positionStats">
          <div class="mt-2 grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-x-4 gap-y-1 font-mono tabular-nums">
            <div><span class="text-slate-500">Target</span> <span class="text-emerald-300" x-text="'+' + positionStats.tpPct.toFixed(2) + '%'"></span></div>
            <div><span class="text-slate-500">Stop</span> <span class="text-rose-300" x-text="positionStats.slPct.toFixed(2) + '%'"></span></div>
            <div><span class="text-slate-500">R:R</span> <span class="text-slate-100" x-text="positionStats.rr === null ? '-' : positionStats.rr.toFixed(2)"></span></div>
            <div><span class="text-slate-500">Puncak kotak</span> <span class="text-amber-300" x-text="formatNum(positionStats.peak) + ' (' + (positionStats.mfe >= 0 ? '+' : '') + positionStats.mfe.toFixed(2) + '%)'"></span></div>
            <div><span class="text-slate-500">Terendah</span> <span class="text-rose-300" x-text="formatNum(positionStats.low) + ' (' + positionStats.mae.toFixed(2) + '%)'"></span></div>
            <div><span class="text-slate-500">TS dari puncak kotak</span> <span class="text-orange-300" x-text="formatNum(positionStats.trailLevel) + ' (' + (positionStats.trailLevelPct >= 0 ? '+' : '') + positionStats.trailLevelPct.toFixed(2) + '%)'"></span></div>
            <div><span class="text-slate-500">Terakhir</span> <span :class="positionStats.lastPct >= 0 ? 'text-emerald-300' : 'text-rose-300'" x-text="formatNum(positionStats.last) + ' (' + (positionStats.lastPct >= 0 ? '+' : '') + positionStats.lastPct.toFixed(2) + '%)'"></span></div>
            <div><span class="text-slate-500">Dari puncak</span> <span class="text-slate-200" x-text="positionStats.fromPeakPct.toFixed(2) + '%'"></span></div>
          </div>
        </template>
        <template x-if="positionResults[selectedPosition.id]">
          <p class="mt-1.5 text-slate-300">
            <span class="text-slate-500">Hasil (data <span x-text="positionResults[selectedPosition.id].source"></span>, sentuh harga):</span>
            <span class="font-semibold" :class="positionResultPct(selectedPosition) >= 0 ? 'text-emerald-300' : 'text-rose-300'" x-text="positionResultText(selectedPosition)"></span>
            <span class="text-slate-500" x-text="' • puncak ' + formatNum(positionResults[selectedPosition.id].peak.price) + ' (+' + positionResults[selectedPosition.id].peak.pct.toFixed(2) + '%, ' + positionResults[selectedPosition.id].peak.time.slice(5, 16) + ')'"></span>
            <span class="text-slate-500" x-show="!(selectedPosition.meta.trail_pct > 0)"> • trailing mati (isi 0 = tanpa trailing)</span>
          </p>
        </template>
        <template x-if="!positionResults[selectedPosition.id] && positionStats">
          <p class="mt-1.5 text-slate-300"><span class="text-slate-500">Hasil (perkiraan dari candle di layar):</span> <span x-text="positionStats.outcomeText"></span></p>
        </template>
      </div>
    </template>

    {{-- Panel harga --}}
    <div class="relative">
      <div x-show="loading" class="absolute inset-0 z-10 flex items-center justify-center bg-slate-950/60 text-xs text-slate-300">
        Memuat data chart...
      </div>
      <div x-show="chartError" x-cloak class="absolute inset-0 z-10 flex items-center justify-center p-4 text-xs text-rose-300 bg-slate-950/80" x-text="chartError"></div>
      <div id="tradeMainChart" :style="'width:100%;height:' + mainHeight + 'px'"></div>
      <svg x-ref="posOverlay" class="absolute left-0 top-0 pointer-events-none" style="overflow:hidden;z-index:5" width="0" height="0"></svg>
      <div x-show="rulerTip" x-cloak class="absolute pointer-events-none rounded-md border border-violet-500/50 bg-slate-950/95 px-2 py-1 text-[11px] font-mono leading-tight shadow-lg"
           :style="rulerTip ? `left:${rulerTip.x}px;top:${rulerTip.y}px;z-index:6` : ''">
        <template x-for="(ln, i) in (rulerTip ? rulerTip.lines : [])" :key="i">
          <div :class="ln.cls" x-text="ln.t"></div>
        </template>
      </div>
    </div>

    {{-- Panel RSI --}}
    <div x-show="indicators.rsi" class="border-t border-slate-800/90">
      <div class="flex items-center justify-between px-4 py-1 bg-slate-900/40 text-[11px]">
        <span class="font-semibold text-violet-300">RSI (14)</span>
        <span class="text-slate-500">30 jenuh jual • 60 momentum</span>
      </div>
      <div id="tradeRsiChart" style="width:100%;height:120px"></div>
    </div>

    {{-- Panel MACD --}}
    <div x-show="indicators.macd" class="border-t border-slate-800/90">
      <div class="flex items-center justify-between px-4 py-1 bg-slate-900/40 text-[11px]">
        <span class="font-semibold text-sky-300">MACD (12, 26, 9)</span>
        <span class="text-slate-500"><span class="text-sky-400">MACD</span> • <span class="text-orange-400">Signal</span> • Histogram</span>
      </div>
      <div id="tradeMacdChart" style="width:100%;height:120px"></div>
    </div>
  </div>

  {{-- ── TANDA SAYA (posisi dari tanda beli → jual) ── --}}
  <div class="glass-card rounded-2xl p-4 border border-slate-800">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
      <h2 class="text-sm font-bold text-slate-200 flex items-center gap-2">
        <x-heroicon-o-pencil-square class="w-4 h-4 text-cyan-300" /> Tanda saya di {{ $ticker }}
      </h2>
      <p class="text-[11px] text-slate-400" x-show="positions.length">
        <span x-text="positions.length"></span> posisi •
        rata-rata <span :class="avgPositionPct >= 0 ? 'text-emerald-300' : 'text-rose-300'" x-text="(avgPositionPct >= 0 ? '+' : '') + avgPositionPct.toFixed(2) + '%'"></span>
        • untung <span x-text="positionsWinRate"></span>%
        <template x-if="trailSummary && !isLockedSettings">
          <span class="text-orange-200" x-text="' • coba ' + trailLabel + ': rata-rata ' + (trailSummary.avg >= 0 ? '+' : '') + trailSummary.avg.toFixed(2) + '%, untung ' + trailSummary.win + '%'"></span>
        </template>
      </p>
    </div>
    <div x-show="lockedRule && annotations.some((a) => a.kind === 'buy')" x-cloak
         class="mb-3 rounded-xl border border-emerald-500/30 bg-emerald-500/5 px-3 py-2 text-[11px] text-slate-300 flex flex-wrap items-center gap-x-4 gap-y-1">
      <span class="inline-flex items-center gap-1 font-semibold text-emerald-300"><x-heroicon-o-lock-closed class="w-3.5 h-3.5" /> Aturan terkunci <span x-text="lockedLabel"></span></span>
      <span>Uji maju: <b class="text-slate-100" x-text="lockedForward.n"></b> dari target 20–30 tanda
        <template x-if="lockedForward.n">
          <span x-text="' • rata-rata ' + (lockedForward.avg >= 0 ? '+' : '') + lockedForward.avg.toFixed(2) + '% • untung ' + lockedForward.win + '%'"></span>
        </template>
      </span>
      <span class="text-slate-500">Yang dihitung: tanda Beli mulai 2 Des 2026 yang dipasang paling lambat 3 hari setelah candle-nya. Tanda lama hanya untuk belajar pola.</span>
    </div>
    <template x-if="annotations.length === 0">
      <p class="text-xs text-slate-500">Belum ada tanda. Pilih <span class="text-cyan-300">Beli</span>, <span class="text-pink-300">Jual</span>, atau <span class="text-amber-300">Catatan</span> di toolbar chart, lalu klik candle.</p>
    </template>
    <p class="text-[11px] text-slate-500 mb-2" x-show="annotations.some((a) => a.kind === 'buy')">
      Jual otomatis: dari tiap tanda Beli, puncak tertinggi dilacak di data 5 menit (kalau tidak ada: 15 menit, lalu harian).
      Jual saat harga <span x-text="trailTrigger === 'low' ? 'menyentuh' : 'close di bawah'"></span> puncak − <span x-text="trailPct"></span>%
      (dibulatkan ke fraksi harga BEI; buka gap di bawah stop = jual di harga buka). Belum termasuk biaya.
      <span x-show="trailTiered" x-text="'Bertingkat: setelah puncak mencapai +' + tightAfter + '% dari harga beli, jaraknya dirapatkan jadi ' + tightPct + '% (stop tidak pernah turun).'"></span> Garis oranye bertangga di chart = level stop.
    </p>
    <div class="overflow-x-auto" x-show="annotations.length">
      <table class="w-full text-xs">
        <thead>
          <tr class="text-slate-500 border-b border-slate-800">
            <th class="text-left py-1.5 pr-3 font-medium">Tanggal</th>
            <th class="text-left py-1.5 pr-3 font-medium">Jenis</th>
            <th class="text-right py-1.5 pr-3 font-medium">Harga</th>
            <th class="text-left py-1.5 pr-3 font-medium">Posisi (beli → jual berikutnya / harga terakhir)</th>
            <th class="text-left py-1.5 pr-3 font-medium text-emerald-300" x-text="'Aturan terkunci ' + lockedLabel"></th>
            <th x-show="!isLockedSettings" class="text-left py-1.5 pr-3 font-medium text-orange-300" x-text="'Coba: ' + trailLabel"></th>
            <th class="text-left py-1.5 pr-3 font-medium">Pola / catatan</th>
            <th class="py-1.5"></th>
          </tr>
        </thead>
        <tbody>
          <template x-for="a in annotations.filter((x) => x.kind !== 'position')" :key="a.id">
            <tr class="border-b border-slate-800/60" :class="focusBuyId === a.id ? 'bg-cyan-500/10' : ''">
              <td class="py-1.5 pr-3 font-mono text-slate-300 whitespace-nowrap">
                <span x-text="a.bar_time ? a.bar_time.slice(0,16) : a.bar_date"></span>
                <span x-show="isForwardMark(a)" class="ml-1 px-1 rounded border border-emerald-500/40 text-emerald-300 text-[10px]" title="Dihitung di uji maju aturan terkunci">uji maju</span>
              </td>
              <td class="py-1.5 pr-3">
                <span class="px-1.5 py-0.5 rounded border text-[10px] font-semibold"
                      :class="a.kind === 'buy' ? 'border-cyan-500/40 text-cyan-300 bg-cyan-500/10' : (a.kind === 'sell' ? 'border-pink-500/40 text-pink-300 bg-pink-500/10' : 'border-amber-500/40 text-amber-300 bg-amber-500/10')"
                      x-text="a.kind === 'buy' ? 'BELI' : (a.kind === 'sell' ? 'JUAL' : 'CATATAN')"></span>
                <span class="text-slate-500 ml-1" x-text="a.timeframe"></span>
              </td>
              <td class="py-1.5 pr-3 text-right font-mono text-slate-200" x-text="formatNum(a.price)"></td>
              <td class="py-1.5 pr-3 font-mono">
                <template x-if="a.kind === 'buy' && positionFor(a)">
                  <span>
                    <span :class="positionFor(a).pct >= 0 ? 'text-emerald-300' : 'text-rose-300'" x-text="(positionFor(a).pct >= 0 ? '+' : '') + positionFor(a).pct.toFixed(2) + '%'"></span>
                    <span class="text-slate-500" x-text="positionFor(a).open ? ' (berjalan, harga terakhir ' + formatNum(positionFor(a).exit) + ')' : ' (jual ' + formatNum(positionFor(a).exit) + ' • ' + positionFor(a).exitLabel + ')'"></span>
                  </span>
                </template>
              </td>
              <td class="py-1.5 pr-3 font-mono">
                <template x-if="a.kind === 'buy' && lockedResults[a.id]">
                  <span>
                    <template x-if="lockedResults[a.id].exit">
                      <span>
                        <span :class="lockedResults[a.id].exit.pct >= 0 ? 'text-emerald-300' : 'text-rose-300'"
                              x-text="'jual ' + formatNum(lockedResults[a.id].exit.price) + ' (' + (lockedResults[a.id].exit.pct >= 0 ? '+' : '') + lockedResults[a.id].exit.pct.toFixed(2) + '%)'"></span>
                        <span class="text-slate-500" x-text="' ' + lockedResults[a.id].exit.time.slice(5, 16) + (lockedResults[a.id].exit.gap ? ' (gap)' : '')"></span>
                      </span>
                    </template>
                    <template x-if="!lockedResults[a.id].exit">
                      <span class="text-sky-300" x-text="'masih jalan • stop ' + formatNum(lockedResults[a.id].stop_now) + ' (' + (lockedResults[a.id].last.pct >= 0 ? '+' : '') + lockedResults[a.id].last.pct.toFixed(2) + '% skrg)'"></span>
                    </template>
                    <span class="text-slate-500" x-text="' • puncak +' + lockedResults[a.id].peak.pct.toFixed(1) + '%' + (lockedResults[a.id].tiered?.since ? ' • rapat ' + lockedResults[a.id].tiered.since.slice(5, 16) : '')"></span>
                  </span>
                </template>
              </td>
              <td x-show="!isLockedSettings" class="py-1.5 pr-3 font-mono">
                <template x-if="a.kind === 'buy' && trailing[a.id]">
                  <span>
                    <template x-if="trailing[a.id].exit">
                      <span>
                        <span :class="trailing[a.id].exit.pct >= 0 ? 'text-emerald-300' : 'text-rose-300'"
                              x-text="'jual ' + formatNum(trailing[a.id].exit.price) + ' (' + (trailing[a.id].exit.pct >= 0 ? '+' : '') + trailing[a.id].exit.pct.toFixed(2) + '%)'"></span>
                        <span class="text-slate-500" x-text="' ' + trailing[a.id].exit.time.slice(5, 16) + (trailing[a.id].exit.gap ? ' (gap)' : '')"></span>
                      </span>
                    </template>
                    <template x-if="!trailing[a.id].exit">
                      <span class="text-sky-300" x-text="'masih jalan • ' + (trailing[a.id].stop_now ? 'stop sekarang ' + formatNum(trailing[a.id].stop_now) : 'belum ada stop') + ' (' + (trailing[a.id].last.pct >= 0 ? '+' : '') + trailing[a.id].last.pct.toFixed(2) + '% skrg)'"></span>
                    </template>
                    <span x-show="trailing[a.id].activation" class="text-orange-300"
                          x-text="trailing[a.id].activation?.since ? ' • aktif ' + trailing[a.id].activation.since.slice(5, 16) : ' • trailing tidak pernah aktif'"></span>
                    <span x-show="trailing[a.id].tiered && trailing[a.id].tiered.since" class="text-orange-300" x-text="' • rapat sejak ' + (trailing[a.id].tiered?.since || '').slice(5, 16)"></span>
                    <span class="text-slate-500" x-text="' • puncak ' + formatNum(trailing[a.id].peak.price) + ' (+' + trailing[a.id].peak.pct.toFixed(1) + '%) • data ' + trailing[a.id].source"></span>
                  </span>
                </template>
              </td>
              <td class="py-1.5 pr-3">
                <input type="text" maxlength="255" list="patternOptions" :value="a.note || ''" @change="saveNote(a, $event.target.value)"
                       :placeholder="a.kind === 'buy' ? 'pola, mis. jenuh jual' : 'catatan'"
                       class="w-full border border-slate-700 hover:border-slate-500 focus:border-cyan-500 rounded px-1.5 py-0.5 text-xs"
                       style="min-width:170px;background:#0b1120;color:#e2e8f0">
                <div x-show="autoPola(a)" class="mt-0.5 text-[10px] leading-tight" :title="autoPolaTitle(a)">
                  <template x-if="autoPola(a) && (a.note || '') === autoPola(a).pola">
                    <span class="inline-flex items-center gap-1 text-slate-500"><x-heroicon-o-sparkles class="w-3 h-3" /> otomatis • <span x-text="autoPola(a).alasan"></span></span>
                  </template>
                  <template x-if="autoPola(a) && (a.note || '') !== autoPola(a).pola">
                    <span class="text-slate-500">saran aturan:
                      <button type="button" class="text-cyan-300 hover:underline" x-show="autoPola(a).pola !== 'lainnya'" @click="saveNote(a, autoPola(a).pola)" x-text="autoPola(a).pola"></button>
                      <span x-show="autoPola(a).pola === 'lainnya'">tidak cocok aturan mana pun</span>
                    </span>
                  </template>
                </div>
              </td>
              <td class="py-1.5 text-right whitespace-nowrap">
                <button type="button" x-show="a.kind === 'buy'" @click="toggleFocus(a)" class="mr-2"
                        :class="focusBuyId === a.id ? 'text-cyan-300' : 'text-slate-500 hover:text-cyan-300'"
                        :title="focusBuyId === a.id ? 'Tampilkan semua tanda' : 'Fokus: tampilkan garis & TS tanda ini saja di chart'">
                  <x-heroicon-o-eye class="w-3.5 h-3.5" />
                </button>
                <button type="button" @click="deleteAnnotation(a)" class="hover:text-rose-300 inline-flex items-center gap-1"
                        :class="pendingDeleteId === a.id ? 'text-rose-400' : 'text-slate-500'" title="Hapus tanda (klik 2x)">
                  <span x-show="pendingDeleteId === a.id" class="text-[11px]">klik lagi</span>
                  <x-heroicon-o-trash class="w-3.5 h-3.5" />
                </button>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
      <datalist id="patternOptions">
        <template x-for="o in patternOptions" :key="o"><option :value="o"></option></template>
      </datalist>
      <details class="mt-2 text-[11px] text-slate-400">
        <summary class="cursor-pointer text-slate-500 hover:text-slate-300">Aturan saran pola otomatis (diisi saat tanda Beli dibuat; boleh diganti)</summary>
        <ul class="mt-1 space-y-0.5 pl-3">
          @foreach(\App\Services\Trading\PatternClassifierService::PATTERNS as $nama => $aturan)
            <li><span class="font-mono text-slate-300">{{ $nama }}</span> — {{ $aturan }}</li>
          @endforeach
          <li class="text-slate-500">Dicek berurutan dari atas; hanya memakai candle harian sebelum tanggal tanda. Deskriptif, bukan sinyal beli.</li>
        </ul>
      </details>
      <p class="text-[11px] text-slate-500 mt-2">Hasil posisi belum dipotong biaya. Tanda disimpan per saham dan muncul di semua trade {{ $ticker }}.
        Klik ikon mata untuk melihat garis & TS satu tanda saja di chart.</p>

      <template x-if="positionJournal.length">
        <div class="mt-4">
          <div class="flex flex-wrap items-center justify-between gap-2 mb-1.5">
            <h3 class="text-xs font-semibold text-slate-300">Jurnal kotak Posisi (masuk → keluar)</h3>
            <p class="text-[11px] text-slate-400" x-show="positionJournalSummary">
              <span x-text="positionJournalSummary?.n"></span> posisi • rata-rata
              <span :class="(positionJournalSummary?.avg ?? 0) >= 0 ? 'text-emerald-300' : 'text-rose-300'" x-text="((positionJournalSummary?.avg ?? 0) >= 0 ? '+' : '') + (positionJournalSummary?.avg ?? 0).toFixed(2) + '%'"></span>
              • untung <span x-text="positionJournalSummary?.win"></span>%
            </p>
          </div>
          <table class="w-full text-xs">
            <thead>
              <tr class="text-slate-500 border-b border-slate-800">
                <th class="text-left py-1 pr-3 font-medium">Masuk</th>
                <th class="text-left py-1 pr-3 font-medium">Rencana</th>
                <th class="text-left py-1 pr-3 font-medium">Keluar</th>
                <th class="text-right py-1 pr-3 font-medium">Hasil</th>
                <th class="text-left py-1 pr-3 font-medium">Pola / catatan</th>
                <th class="py-1"></th>
              </tr>
            </thead>
            <tbody>
              <template x-for="p in positionJournal" :key="p.id">
                <tr class="border-b border-slate-800/60" :class="selectedPositionId === p.id ? 'bg-emerald-500/10' : ''">
                  <td class="py-1.5 pr-3 font-mono whitespace-nowrap">
                    <span class="text-slate-300" x-text="(p.bar_time ? p.bar_time.slice(0, 16) : p.bar_date)"></span>
                    <span class="text-slate-100" x-text="' @' + formatNum(p.price)"></span>
                  </td>
                  <td class="py-1.5 pr-3 font-mono text-slate-400 whitespace-nowrap"
                      x-text="'T ' + formatNum(p.meta.tp) + ' (+' + ((p.meta.tp / p.price - 1) * 100).toFixed(1) + '%) • S ' + formatNum(p.meta.sl) + ' (' + ((p.meta.sl / p.price - 1) * 100).toFixed(1) + '%)' + (p.meta.trail_pct > 0 ? ' • TS ' + p.meta.trail_pct + '%' : '')"></td>
                  <td class="py-1.5 pr-3 font-mono">
                    <template x-if="positionResults[p.id]?.exit">
                      <span>
                        <span class="text-slate-300" x-text="positionResults[p.id].exit.time.slice(0, 16) + ' @' + formatNum(positionResults[p.id].exit.price)"></span>
                        <span class="text-slate-500" x-text="' • ' + positionReasonLabel(p)"></span>
                      </span>
                    </template>
                    <template x-if="positionResults[p.id] && !positionResults[p.id].exit">
                      <span class="text-sky-300" x-text="'masih jalan' + (positionResults[p.id].stop_now ? ' • stop ' + formatNum(positionResults[p.id].stop_now) : '')"></span>
                    </template>
                  </td>
                  <td class="py-1.5 pr-3 text-right font-mono" :class="(positionResultPct(p) ?? 0) >= 0 ? 'text-emerald-300' : 'text-rose-300'"
                      x-text="positionResultPct(p) === null ? '-' : ((positionResultPct(p) >= 0 ? '+' : '') + positionResultPct(p).toFixed(2) + '%')"></td>
                  <td class="py-1.5 pr-3">
                    <input type="text" maxlength="255" list="patternOptions" :value="p.note || ''" @change="saveNote(p, $event.target.value)" placeholder="pola, mis. jenuh jual"
                           class="w-full border border-slate-700 hover:border-slate-500 focus:border-cyan-500 rounded px-1.5 py-0.5 text-xs"
                           style="min-width:170px;background:#0b1120;color:#e2e8f0">
                  </td>
                  <td class="py-1.5 text-right whitespace-nowrap">
                    <button type="button" @click="focusPosition(p)" class="mr-2 text-slate-500 hover:text-emerald-300" title="Tampilkan & pilih kotak ini di chart">
                      <x-heroicon-o-eye class="w-3.5 h-3.5" />
                    </button>
                    <button type="button" @click="deleteAnnotation(p)" class="hover:text-rose-300 inline-flex items-center gap-1"
                            :class="pendingDeleteId === p.id ? 'text-rose-400' : 'text-slate-500'" title="Hapus kotak (klik 2x)">
                      <span x-show="pendingDeleteId === p.id" class="text-[11px]">klik lagi</span>
                      <x-heroicon-o-trash class="w-3.5 h-3.5" />
                    </button>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
          <p class="text-[11px] text-slate-500 mt-1">Keluar dihitung dari data 5 menit: stop/trailing dicek dulu, baru target (kalau kena di bar yang sama, dianggap stop duluan). Trailing diukur dari harga tertinggi sejak masuk. Belum termasuk biaya.</p>
        </div>
      </template>

      <template x-if="patternSummary.length">
        <div class="mt-4">
          <h3 class="text-xs font-semibold text-slate-300 mb-1.5">Ringkasan per pola (aturan terkunci)</h3>
          <table class="w-full text-xs">
            <thead>
              <tr class="text-slate-500 border-b border-slate-800">
                <th class="text-left py-1 pr-3 font-medium">Pola</th>
                <th class="text-right py-1 pr-3 font-medium">Tanda</th>
                <th class="text-right py-1 pr-3 font-medium">Uji maju</th>
                <th class="text-right py-1 pr-3 font-medium">Rata-rata</th>
                <th class="text-right py-1 pr-3 font-medium">Untung</th>
                <th class="text-left py-1 font-medium">Kapan saja</th>
              </tr>
            </thead>
            <tbody>
              <template x-for="g in patternSummary" :key="g.pola">
                <tr class="border-b border-slate-800/60">
                  <td class="py-1 pr-3 text-slate-200" x-text="g.pola"></td>
                  <td class="py-1 pr-3 text-right font-mono" x-text="g.n"></td>
                  <td class="py-1 pr-3 text-right font-mono text-emerald-300" x-text="g.fwd"></td>
                  <td class="py-1 pr-3 text-right font-mono" :class="g.avg >= 0 ? 'text-emerald-300' : 'text-rose-300'" x-text="(g.avg >= 0 ? '+' : '') + g.avg.toFixed(2) + '%'"></td>
                  <td class="py-1 pr-3 text-right font-mono" x-text="g.winPct + '%'"></td>
                  <td class="py-1 font-mono text-slate-400" x-text="g.dates.join(', ')"></td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </template>
    </div>
  </div>

