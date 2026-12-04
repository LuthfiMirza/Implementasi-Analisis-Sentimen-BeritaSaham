<x-guest-layout>
    <x-slot:heading>Verifikasi email</x-slot:heading>
    <div class="mb-4 guest-copy text-sm">
        Buka tautan verifikasi yang dikirim ke email Anda. Jika belum diterima, kirim ulang lewat tombol berikut.
    </div>

    @if (session('status') == 'verification-link-sent')
        <div class="mb-4 font-medium text-sm text-green-300">
            {{ __('Tautan verifikasi baru telah dikirim ke alamat email yang Anda daftarkan.') }}
        </div>
    @endif

    <div class="mt-4 flex items-center justify-between">
        <form method="POST" action="{{ route('verification.send') }}">
            @csrf

            <div>
                <x-primary-button>
                    {{ __('Kirim ulang email verifikasi') }}
                </x-primary-button>
            </div>
        </form>

        <form method="POST" action="{{ route('logout') }}">
            @csrf

            <button type="submit" class="guest-link">
                {{ __('Keluar') }}
            </button>
        </form>
    </div>
</x-guest-layout>
