<div class="glass-card rounded-2xl p-4 border border-slate-800/80 space-y-3">
  <div class="flex flex-wrap items-center justify-between gap-2">
    <h2 class="text-sm font-semibold text-slate-100 flex items-center gap-1.5">
      <x-heroicon-o-beaker class="w-4 h-4 text-sky-400" /> Uji B-S8: Pola B dengan stop 8%
    </h2>
    <span class="text-[11px] px-2.5 py-1 rounded-lg border border-amber-500/30 bg-amber-500/10 text-amber-300">
      Uji coba tanpa uang, bukan saran beli
    </span>
  </div>

  @if (! $stopTest['available'])
    <p class="text-sm text-slate-400">Belum ada catatan uji.</p>
  @else
    <p class="text-[11px] text-slate-500">Data harga sampai {{ \Illuminate\Support\Carbon::parse($stopTest['data_date'])->format('d/m/Y') }}. Sinyal dihitung mulai 4/12/2026.</p>

    <div>
      <div class="flex justify-between text-xs text-slate-400">
        <span>Pasangan selesai (dengan stop dan tanpa stop)</span>
        <span>{{ $stopTest['pairs'] }} dari {{ $stopTest['target'] }}</span>
      </div>
      <div class="h-1.5 rounded bg-slate-800 mt-1.5">
        <div class="h-1.5 rounded bg-sky-500" style="width: {{ $stopTest['progress'] }}%"></div>
      </div>
      @if ($stopTest['avg_stop'] === null)
        <p class="text-[11px] text-slate-500 mt-1.5">Rata-rata untung atau rugi baru ditampilkan setelah {{ $stopTest['target'] }} pasangan.</p>
      @else
        <p class="text-xs text-slate-300 mt-1.5">
          Rata-rata per trade setelah biaya: dengan stop {{ number_format($stopTest['avg_stop'], 2, ',', '.') }}%,
          tanpa stop {{ number_format($stopTest['avg_no_stop'], 2, ',', '.') }}%. Vonis tetap mengikuti protokol.
        </p>
      @endif
    </div>

    @if ($stopTest['open'])
      <div class="overflow-x-auto">
        <table class="w-full text-xs whitespace-nowrap">
          <thead class="text-slate-500">
            <tr class="text-right">
              <th class="text-left py-1.5 font-medium">Saham</th>
              <th class="font-medium">Harga beli</th>
              <th class="font-medium">Level stop</th>
              <th class="font-medium">Harga tutup</th>
              <th class="font-medium" title="Perubahan harga, belum dipotong biaya 0,8%">Perubahan</th>
              <th class="font-medium">Hari ke</th>
            </tr>
          </thead>
          <tbody class="text-slate-300">
            @foreach ($stopTest['open'] as $t)
              <tr class="text-right border-t border-slate-800">
                <td class="text-left py-2 font-semibold">{{ $t['ticker'] }}</td>
                <td>{{ number_format($t['entry_price'], 0, ',', '.') }}</td>
                <td>{{ number_format($t['stop_level'], 0, ',', '.') }}</td>
                <td>{{ isset($t['mark_price']) ? number_format($t['mark_price'], 0, ',', '.') : '-' }}</td>
                <td class="{{ ($t['mark_pct'] ?? 0) >= 0 ? 'text-green-400' : 'text-rose-400' }}">{{ number_format($t['mark_pct'] ?? 0, 1, ',', '.') }}%</td>
                <td>{{ $t['days_held'] ?? 0 }}/{{ $stopTest['hold_days'] }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
      <p class="text-[11px] text-slate-500">Posisi dijual bila harga tutup sampai di level stop atau di bawahnya, atau di hari ke-{{ $stopTest['hold_days'] }}. Perubahan belum dipotong biaya 0,8%.</p>
    @else
      <p class="text-sm text-slate-400">Belum ada posisi berjalan.</p>
    @endif

    @if ($stopTest['signals'])
      <p class="text-xs text-slate-400">
        Sinyal menunggu harga beli (tutup hari bursa berikutnya):
        <span class="text-slate-200">{{ collect($stopTest['signals'])->pluck('ticker')->implode(', ') }}</span>
      </p>
    @endif

    @if ($stopTest['waiting'])
      <p class="text-xs text-slate-400">
        Sudah dijual, menunggu pembanding tanpa stop selesai:
        <span class="text-slate-200">{{ implode(', ', $stopTest['waiting']) }}</span>
      </p>
    @endif
  @endif
</div>
