<x-app-layout>
<div class="space-y-5">
  <x-ui.section-header kicker="Riset" title="Papan Uji Maju" tag="h1"
      subtitle="Semua aturan yang sedang diuji tanpa uang, dan sejauh mana datanya terkumpul." />

  <x-ui.page-explainer :sources="['research']">
    <p>Aturan dikunci dulu, lalu dicatat ke depan tanpa uang. Baru boleh disimpulkan setelah syaratnya terpenuhi.</p>
    <p>Angka untung atau rugi sengaja disembunyikan sebelum itu. Tidak ada satu pun di halaman ini yang merupakan saran beli.</p>
  </x-ui.page-explainer>

  <div class="space-y-3">
    @foreach($rows as $row)
      <x-ui.card padding="p-4">
        <div class="grid grid-cols-1 gap-3 lg:grid-cols-[minmax(0,1fr)_260px_150px] lg:items-center">
          <div class="min-w-0">
            <h2 class="text-sm font-semibold text-slate-100">{{ $row['name'] }}</h2>
            <p class="mt-1 text-xs text-slate-400">{{ $row['rule'] }}</p>
            <p class="mt-1 text-[11px] text-slate-500">
              Mulai {{ $row['start']->format('d/m/Y') }}
              @if($row['deadline']) · batas evaluasi {{ $row['deadline']->format('d/m/Y') }} @endif
              · protokol <span class="font-mono">{{ $row['protocol'] }}</span>
            </p>
          </div>
          <div>
            <div class="flex justify-between text-xs text-slate-400">
              <span>{{ $row['unit'] }}</span>
              <span class="font-mono tabular-nums text-slate-200">{{ $row['count'] }} dari {{ $row['target'] }}</span>
            </div>
            <div class="mt-1.5 h-1.5 rounded bg-slate-800">
              <div class="h-1.5 rounded bg-sky-500" style="width: {{ $row['progress'] }}%"></div>
            </div>
            @if($row['state'])
              <p class="mt-1.5 text-[11px] text-slate-500">{{ $row['state'] }}</p>
            @endif
          </div>
          <div class="text-xs lg:text-right">
            <x-ui.badge :variant="$row['ready'] ? 'info' : 'netral'">{{ $row['ready'] ? 'Siap dievaluasi' : 'Mengumpulkan data' }}</x-ui.badge>
            @if($row['data_date'])
              <p class="mt-1.5 text-[11px] {{ $row['stale'] ? 'text-amber-400' : 'text-slate-500' }}">
                Data s/d {{ $row['data_date']->format('d/m/Y') }}@if($row['stale']) · belum diperbarui @endif
              </p>
            @endif
          </div>
        </div>
        @if($row['result'])
          <p class="mt-3 border-t border-slate-800 pt-2 text-xs text-slate-300">{{ $row['result'] }} Vonis tetap mengikuti seluruh syarat di protokol.</p>
        @endif
      </x-ui.card>
    @endforeach
  </div>
</div>
</x-app-layout>
