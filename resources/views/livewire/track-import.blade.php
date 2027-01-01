<div>
    <x-rego-section>
        <x-slot name="title">Import tracks</x-slot>
        <x-slot name="content">
            <p class="mb-6 text-sm text-gray-600 dark:text-gray-400">
                Pull trails from Strava or upload a zip of GPX files, then confirm which event each one belongs to.
                A trail you file under your own name shows up on the event map and in
                <a href="{{ route('tracks.index') }}" class="underline">the trail maps</a>.
            </p>

            <form wire:submit="find" class="space-y-6">
                <div class="flex flex-wrap gap-6 text-sm">
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input type="radio" wire:model.live="source" value="zip" class="text-indigo-600">
                        <span>Zip of GPX files</span>
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input type="radio" wire:model.live="source" value="strava" class="text-indigo-600">
                        <span>My Strava activities</span>
                    </label>
                </div>

                <div class="grid max-w-xl gap-4">
                    @if ($source === 'zip')
                        <div>
                            <label for="archive" class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                                GPX archive (.zip, up to 50 MB)
                            </label>
                            <input id="archive" type="file" wire:model="archive" accept=".zip"
                                   class="mt-1 block w-full text-sm text-gray-700 file:mr-3 file:rounded-md file:border-0 file:bg-indigo-600 file:px-4 file:py-2 file:text-sm file:font-semibold file:text-white hover:file:bg-indigo-500 dark:text-gray-300">
                            @error('archive')
                                <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                The first 60 files with a usable track are read. Names and timestamps are matched
                                against events; a track with neither needs a manual pick.
                            </p>
                        </div>
                    @else
                        @unless ($stravaConnected)
                            <div class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-900/30 dark:text-amber-200">
                                Your account is not linked to Strava yet.
                                <a href="{{ route('strava.connect') }}" class="font-semibold underline">Connect Strava</a>
                                &mdash; read-only access to your activities, revocable at any time.
                            </div>
                        @endunless

                        @if ($errors->has('strava'))
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $errors->first('strava') }}</p>
                        @endif

                        <div>
                            <label for="from" class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                                Activities since
                            </label>
                            <input id="from" type="date" wire:model="from"
                                   class="mt-1 block rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">
                            @error('from')
                                <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                The newest 60 activities are listed; GPS data is only fetched for the rows you keep.
                            </p>
                        </div>
                    @endif

                    @if ($userOptions !== [])
                        <div>
                            <label for="owner_id" class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                                Tracks belong to
                            </label>
                            <select id="owner_id" wire:model="owner_id"
                                    class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">
                                @foreach ($userOptions as $id => $name)
                                    <option value="{{ $id }}">{{ $name }}</option>
                                @endforeach
                            </select>
                            @error('owner_id')
                                <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif

                    <div>
                        <button type="submit" wire:loading.attr="disabled"
                                class="rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500 disabled:opacity-50">
                            Find matches
                        </button>
                        <span wire:loading class="ml-3 text-sm text-gray-600 dark:text-gray-400">Reading tracks…</span>
                    </div>
                </div>
            </form>
        </x-slot>
    </x-rego-section>

    @if ($rows !== [])
        <x-rego-section>
            <x-slot name="title">Matches</x-slot>
            <x-slot name="content">
                <p class="mb-4 text-sm text-gray-600 dark:text-gray-400">
                    Uncheck a row to leave it alone, or pick a different event.
                </p>

                <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-sm">
                        <thead>
                            <tr class="text-left font-semibold text-gray-800 dark:text-gray-200">
                                <th class="p-2"></th>
                                <th class="p-2">Track</th>
                                <th class="p-2">Started</th>
                                <th class="p-2">Points</th>
                                <th class="p-2">Score</th>
                                <th class="p-2">Event</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $index => $row)
                                <tr wire:key="candidate-{{ $row['key'] }}" class="border-t border-gray-200 dark:border-gray-700">
                                    <td class="p-2">
                                        <input type="checkbox" wire:model="rows.{{ $index }}.include" class="text-indigo-600">
                                    </td>
                                    <td class="p-2 text-gray-900 dark:text-gray-100">{{ $row['name'] }}</td>
                                    <td class="p-2 whitespace-nowrap text-gray-600 dark:text-gray-400">{{ $row['started_at'] ?? '—' }}</td>
                                    <td class="p-2 text-gray-600 dark:text-gray-400">{{ $row['points'] ?? '—' }}</td>
                                    <td class="p-2 text-gray-600 dark:text-gray-400">{{ $row['score'] }}</td>
                                    <td class="p-2 min-w-72">
                                        <select wire:model="rows.{{ $index }}.event_id"
                                                class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">
                                            <option value="">&mdash; skip &mdash;</option>
                                            @foreach ($eventOptions as $id => $label)
                                                <option value="{{ $id }}">{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="mt-4 flex items-center gap-4">
                    <button type="button" wire:click="import" wire:loading.attr="disabled"
                            class="rounded-md bg-gray-800 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-700 disabled:opacity-50">
                        Save selected
                    </button>
                    <span class="text-sm text-gray-700 dark:text-gray-300">{{ $status }}</span>
                </div>
            </x-slot>
        </x-rego-section>
    @elseif ($status !== '')
        <div class="px-4 pb-8 text-sm text-gray-700 dark:text-gray-300">{{ $status }}</div>
    @endif
</div>
