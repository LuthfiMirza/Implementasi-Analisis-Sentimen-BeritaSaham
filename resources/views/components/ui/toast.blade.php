{{-- Notifikasi seragam untuk hasil form (UI1 F6). Membaca flash session; status kunci internal Breeze dilewati. --}}
@php
    $skip = ['password-updated', 'profile-updated', 'verification-link-sent'];
    $messages = [];
    foreach (['status' => 'success', 'success' => 'success', 'error' => 'error'] as $key => $type) {
        $text = session($key);
        if (is_string($text) && $text !== '' && ! in_array($text, $skip, true)) {
            $messages[] = [$type, $text];
        }
    }
@endphp

@if($messages)
<div class="fixed bottom-4 right-4 z-50 flex w-[min(92vw,24rem)] flex-col gap-2">
    @foreach($messages as [$type, $text])
        <div x-data="{ show: true }" x-show="show" x-init="setTimeout(() => show = false, {{ $type === 'error' ? 12000 : 7000 }})"
             x-transition.opacity role="{{ $type === 'error' ? 'alert' : 'status' }}" data-toast="{{ $type }}"
             class="flex items-start gap-2 rounded-xl border p-3 text-sm shadow-xl {{ $type === 'error' ? 'border-rose-500/40 bg-rose-950 text-rose-100' : 'border-emerald-500/40 bg-emerald-950 text-emerald-100' }}">
            @if($type === 'error')
                <x-heroicon-o-exclamation-triangle class="h-5 w-5 shrink-0" />
            @else
                <x-heroicon-o-check-circle class="h-5 w-5 shrink-0" />
            @endif
            <p class="min-w-0 flex-1">{{ $text }}</p>
            <button type="button" @click="show = false" class="shrink-0 opacity-70 hover:opacity-100" aria-label="Tutup notifikasi">
                <x-heroicon-o-x-mark class="h-4 w-4" />
            </button>
        </div>
    @endforeach
</div>
@endif
