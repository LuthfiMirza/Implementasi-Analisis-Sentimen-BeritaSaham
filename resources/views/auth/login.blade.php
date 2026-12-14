<x-guest-layout>
    <x-slot:heading>Masuk</x-slot:heading>
    <!-- Session Status -->
    <x-auth-session-status class="mb-4 !text-green-300" :status="session('status')" />

    <form method="POST" action="{{ route('login') }}">
        @csrf

        <!-- Email Address -->
        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required autofocus autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <!-- Password -->
        <div class="mt-4">
            <x-input-label for="password" :value="__('Kata sandi')" />

            <div class="relative mt-1" x-data="{ visible: false }">
                <x-text-input id="password" class="block w-full pr-12" type="password"
                    x-bind:type="visible ? 'text' : 'password'" name="password" required autocomplete="current-password" />
                <button type="button" class="absolute inset-y-0 right-0 px-3 text-slate-300"
                    aria-label="Tampilkan kata sandi" aria-controls="password"
                    :aria-label="visible ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'" @click="visible = !visible">
                    <x-heroicon-o-eye class="h-5 w-5" aria-hidden="true" x-show="!visible" />
                    <x-heroicon-o-eye-slash class="h-5 w-5" aria-hidden="true" x-show="visible" x-cloak />
                </button>
            </div>

            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <!-- Remember Me -->
        <div class="block mt-4">
            <label for="remember_me" class="inline-flex items-center">
                <input id="remember_me" type="checkbox" class="rounded" name="remember">
                <span class="ms-2 guest-copy text-sm">{{ __('Ingat saya') }}</span>
            </label>
        </div>

        <div class="flex items-center justify-end mt-4">
            @if (Route::has('password.request'))
                <a class="guest-link" href="{{ route('password.request') }}">
                    {{ __('Lupa kata sandi?') }}
                </a>
            @endif

            <x-primary-button class="ms-3">
                {{ __('Masuk') }}
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
