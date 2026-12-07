{{-- Status pencatat bukti uji maju (RecorderStatusService). Terbuka otomatis bila ada yang tertinggal. --}}
@php
    $overall = $recorderStatus['overall'] ?? 'warn';
    $tone = ['ok' => 'default', 'warn' => 'warn', 'late' => 'down'][$overall];
    $summary = match (true) {
        $recorderStatus === null => 'Status pencatat tidak bisa dibaca',
        $overall === 'late' => $recorderStatus['late'].' pencatat tertinggal',
        $overall === 'warn' => $recorderStatus['warn'].' pencatat perlu dicek',
        default => 'Semua pencatat mutakhir',
    };
    $badge = ['ok' => ['naik', 'Mutakhir'], 'warn' => ['peringatan', 'Cek'], 'late' => ['turun', 'Tertinggal']];
@endphp

<x-ui.card :tone="$tone" padding="p-0" data-testid="recorder-status">
    <details @if($overall === 'late') open @endif>
        <summary class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3 cursor-pointer text-sm">
            @if($overall === 'ok')
                <x-heroicon-o-check-circle class="w-5 h-5 text-ui-up shrink-0" />
            @else
                <x-heroicon-o-exclamation-triangle class="w-5 h-5 {{ $overall === 'late' ? 'text-ui-down' : 'text-ui-warn' }} shrink-0" />
            @endif
            <span class="font-semibold text-slate-100">{{ $summary }}</span>
            @if($recorderStatus !== null)
                <span class="text-[11px] text-slate-500">pencatat uji maju • dicek {{ $recorderStatus['checked_at'] }}</span>
            @endif
        </summary>

        @if($recorderStatus !== null)
            <ul class="border-t border-ui-border divide-y divide-ui-border text-xs">
                @foreach($recorderStatus['rows'] as $row)
                    <li class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2" data-recorder="{{ $row['key'] }}" data-status="{{ $row['status'] }}">
                        <span class="w-24 shrink-0"><x-ui.badge :variant="$badge[$row['status']][0]">{{ $badge[$row['status']][1] }}</x-ui.badge></span>
                        <span class="text-slate-200 font-medium">{{ $row['label'] }}</span>
                        <span class="text-slate-400 font-mono tabular-nums">{{ $row['last'] }}</span>
                        @if($row['note'] !== '')
                            <span class="text-slate-400 basis-full sm:basis-auto">{{ $row['note'] }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </details>
</x-ui.card>
