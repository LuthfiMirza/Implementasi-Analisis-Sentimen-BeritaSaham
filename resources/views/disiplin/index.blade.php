<x-app-layout>
@php
    $rp = fn ($v) => 'Rp'.number_format((float) $v, 0, ',', '.');
    $num = fn ($v) => number_format((float) $v, 0, ',', '.');
    $start = \Illuminate\Support\Carbon::parse(\App\Services\Trading\DisciplineService::START)->format('d/m/Y');
    $window = \App\Services\Trading\DisciplineService::PLAN_WINDOW_DAYS;
@endphp

<div class="space-y-5">
  <x-ui.section-header kicker="Trading" title="Evaluasi Disiplin" tag="h1"
      subtitle="Apakah trade riilmu mengikuti rencana yang kamu buat sebelum masuk." />

  <x-ui.page-explainer :sources="['manual']">
    <p>Dibandingkan: trade riil sejak {{ $start }} dengan <a href="{{ route('rencana-trade.index') }}" class="text-sky-400 hover:text-sky-300">Rencana Trade</a> saham yang sama, dicatat paling lama {{ $window }} hari sebelum masuk dan tidak sesudahnya.</p>
    <p>Halaman ini menilai kebiasaan, bukan bagus tidaknya saham atau strategi. Rugi sudah termasuk biaya 0,8%.</p>
  </x-ui.page-explainer>

  @if($r['total'] === 0)
    <x-ui.empty-state :card="true" title="Belum ada trade riil yang bisa dinilai"
        description="Buat Rencana Trade sebelum membeli, lalu catat trade dan tandai sebagai riil.">
      <x-slot:action>
        <a href="{{ route('rencana-trade.index') }}" class="inline-flex rounded-lg bg-sky-500 px-4 py-2 text-sm font-semibold text-slate-900">Buat Rencana Trade</a>
      </x-slot:action>
    </x-ui.empty-state>
  @else
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
      <x-ui.stat label="Punya rencana" :value="$r['with_plan'].' dari '.$r['total']" hint="trade riil" />
      <x-ui.stat label="Tidak lewat stop" :value="$r['stop_respected'].' dari '.$r['closed_with_plan']" hint="trade selesai yang berencana" />
      <x-ui.stat label="Rugi melebihi batas" :value="$r['loss_exceeded']" :tone="$r['loss_exceeded'] ? 'down' : 'default'" hint="dibanding rugi maksimum rencana" />
      <x-ui.stat label="Beli kebanyakan" :value="$r['oversized']" :tone="$r['oversized'] ? 'warn' : 'default'" hint="lot di atas rencana" />
    </div>

    @if($r['open_below_stop'])
      <x-ui.card tone="down" padding="p-4">
        <p class="text-sm text-rose-200">{{ $r['open_below_stop'] }} posisi masih dipegang di bawah stop rencanamu (menurut harga tutup harian terakhir).</p>
      </x-ui.card>
    @endif

    @if($r['worst'])
      <p class="text-xs text-slate-400">Rugi terbesar pada trade berencana: <span class="font-semibold text-slate-200">{{ $r['worst']['ticker'] }} {{ $rp($r['worst']['net_loss']) }}</span>, batas rencananya {{ $rp($r['worst']['plan']['max_loss']) }}.</p>
    @endif

    <x-ui.table>
      <x-slot:head>
        <tr><th class="text-left">Saham</th><th class="text-left">Masuk</th><th data-numeric>Harga masuk</th><th data-numeric>Keluar</th><th data-numeric>Stop rencana</th><th data-numeric>Lembar / rencana</th><th class="text-left">Catatan</th></tr>
      </x-slot:head>
      @foreach($r['rows'] as $row)
        <tr>
          <td><a href="{{ route('trades.show', $row['id']) }}" class="font-semibold hover:text-sky-300">{{ $row['ticker'] }}</a></td>
          <td>{{ $row['entry_date']->format('d/m/Y') }}</td>
          <td data-numeric>{{ $num($row['entry']) }}</td>
          <td data-numeric>{{ $row['closed'] ? $num($row['exit']) : 'terbuka' }}</td>
          <td data-numeric>{{ $row['plan'] ? $num($row['plan']['stop']) : '—' }}</td>
          <td data-numeric>{{ $num($row['shares']) }}{{ $row['plan'] ? ' / '.$num($row['plan']['shares']) : '' }}</td>
          <td>
            <div class="flex flex-wrap gap-1">
              @if(! $row['plan'])
                <x-ui.badge variant="peringatan">tanpa rencana</x-ui.badge>
              @else
                @if($row['stop_ok'] === false) <x-ui.badge variant="turun">keluar di bawah stop</x-ui.badge> @endif
                @if($row['loss_ok'] === false) <x-ui.badge variant="turun">rugi melebihi batas</x-ui.badge> @endif
                @if($row['size_ok'] === false) <x-ui.badge variant="peringatan">beli kebanyakan</x-ui.badge> @endif
                @if($row['below_stop']) <x-ui.badge variant="turun">masih dipegang di bawah stop</x-ui.badge> @endif
                @if($row['size_ok'] && $row['stop_ok'] !== false && $row['loss_ok'] !== false && ! $row['below_stop'])
                  <x-ui.badge variant="info">sesuai rencana</x-ui.badge>
                @endif
              @endif
            </div>
          </td>
        </tr>
      @endforeach
    </x-ui.table>
  @endif

  @if($r['older_count'])
    <p class="text-[11px] text-slate-500">{{ $r['older_count'] }} trade riil sebelum {{ $start }} tidak dinilai karena halaman Rencana Trade belum ada. Catatan BSJP Tracker juga tidak dihitung.</p>
  @endif
</div>
</x-app-layout>
