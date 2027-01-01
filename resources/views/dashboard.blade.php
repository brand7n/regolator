<x-app-layout>
    @if (session('prompt_passkey'))
        <div x-data="{ status: '', error: '' }" class="px-4 pt-8">
            <div class="px-4 py-5 sm:p-6 bg-white dark:bg-gray-800 border-s-4 border-indigo-500 shadow-sm sm:rounded-lg">
                <h2 class="text-lg font-medium text-gray-900 dark:text-white">Skip the wait next time</h2>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                    Add a passkey and sign in with your fingerprint, face, or device PIN instead of waiting on a login link.
                </p>

                <button
                    type="button"
                    x-show="window.Passkeys?.isSupported()"
                    @click="
                        error = '';
                        window.Passkeys.register({ name: 'My device' })
                            .then(() => { status = 'Passkey added — use it to sign in next time.'; })
                            .catch(err => { error = err.message; });
                    "
                    class="mt-4 inline-flex items-center px-4 py-2 bg-gray-800 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-gray-700 dark:bg-gray-200 dark:text-gray-800 dark:hover:bg-white focus:outline-hidden focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 transition ease-in-out duration-150"
                >
                    Add a passkey
                </button>

                <p x-show="!window.Passkeys?.isSupported()" class="mt-4 text-sm text-gray-600 dark:text-gray-400">
                    Passkeys are not supported in this browser.
                </p>

                <p x-show="status" x-text="status" class="mt-3 text-sm text-green-600 dark:text-green-400"></p>
                <p x-show="error" x-text="error" class="mt-3 text-sm text-red-600 dark:text-red-400"></p>
            </div>
        </div>
    @endif

    <x-rego-section>
        <x-slot name="title">{{ $show === 'past' ? 'Past Events' : 'Upcoming Events' }}</x-slot>
        <x-slot name="content">
            @forelse($events as $event)
                <a href="{{ route('events.show', $event) }}" class="block mb-4 p-4 rounded-lg border border-gray-200 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-700 transition">
                    <div class="flex items-center gap-4">
                        @if($event->event_photo_path)
                            <img class="h-24 w-24 object-cover rounded-sm" src="{{ Storage::url($event->event_photo_path) }}" alt="{{ $event->name }}" />
                        @endif
                        <div>
                            <h2 class="text-lg font-bold text-gray-900 dark:text-white">{{ $event->name }}</h2>
                            <p class="text-sm text-gray-600 dark:text-gray-400">
                                {{ $event->starts_at->setTimezone('America/New_York')->format('F j, Y g:ia') }} - {{ $event->ends_at->setTimezone('America/New_York')->format('F j, Y g:ia') }}
                            </p>
                            <p class="text-sm text-gray-600 dark:text-gray-400">{{ $event->location }}</p>
                            <p class="text-sm font-semibold text-gray-800 dark:text-gray-200">${{ $event->base_price_in_dollars }}/rego</p>
                            @if($event->creator)
                                <p class="text-xs text-gray-500 dark:text-gray-400">Hosted by {{ $event->creator->name }}</p>
                            @endif
                        </div>
                    </div>
                </a>
            @empty
                <p class="text-gray-600 dark:text-gray-400">
                    {{ $show === 'past' ? 'No past events.' : 'No upcoming events.' }}
                </p>
            @endforelse

            <div class="mt-4 flex gap-4 text-sm">
                <a href="{{ route('dashboard') }}" class="{{ $show === 'past' ? 'underline text-gray-500' : 'font-bold' }}">Upcoming</a>
                <a href="{{ route('dashboard', ['show' => 'past']) }}" class="{{ $show === 'past' ? 'font-bold' : 'underline text-gray-500' }}">Past</a>
            </div>
        </x-slot>
    </x-rego-section>
</x-app-layout>
