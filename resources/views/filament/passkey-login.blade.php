@vite('resources/js/passkeys.js')

<div
    x-data="{
        busy: false,
        error: '',
        async signIn() {
            this.error = '';
            this.busy = true;

            try {
                await window.Passkeys.verify();

                window.location.href = '{{ filament()->getUrl() }}';
            } catch (exception) {
                this.error = exception.message ?? 'Passkey sign-in failed.';
                this.busy = false;
            }
        },
    }"
    x-show="window.Passkeys?.isSupported()"
    x-cloak
    style="margin-top: 1.5rem; display: flex; flex-direction: column; gap: 0.75rem"
>
    <x-filament::button
        type="button"
        color="gray"
        x-on:click="signIn"
        x-bind:disabled="busy"
    >
        {{ __('Sign in with a passkey') }}
    </x-filament::button>

    <p
        x-show="error"
        x-text="error"
        style="font-size: 0.875rem; color: var(--danger-600)"
    ></p>
</div>
