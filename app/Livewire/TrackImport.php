<?php

namespace App\Livewire;

use App\Models\Event;
use App\Models\EventTrack;
use App\Models\User;
use App\Support\EventMatch;
use App\Support\Strava;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use SimpleXMLElement;
use ZipArchive;

/**
 * Review-then-import for trail files: pull candidates from the viewer's own
 * Strava account or a zip of GPX files, score them against events, and only
 * write `EventTrack` rows once the matches look right.
 *
 * Candidates are parked in the cache (and, for zips, on the local disk) so the
 * review table only carries scalars in Livewire state.
 */
#[Layout('layouts.app')]
class TrackImport extends Component
{
    use WithFileUploads;

    /** Candidates reviewed at once, and events offered in the per-row picker. */
    private const MAX_CANDIDATES = 60;

    private const MAX_EVENTS = 100;

    /** `zip` (a .zip of .gpx files) or `strava`. */
    public string $source = 'zip';

    /** @var TemporaryUploadedFile|null */
    public $archive = null;

    public ?string $from = null;

    /** @var int|string|null */
    public $owner_id = null;

    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    /** @var array<int, string> */
    public array $eventOptions = [];

    /** @var array<int, string> */
    public array $userOptions = [];

    public ?string $batch = null;

    public string $status = '';

    public bool $stravaConnected = false;

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $this->stravaConnected = $user->stravaConnected();

        $this->eventOptions = Event::query()
            ->orderByDesc('starts_at')
            ->limit(self::MAX_EVENTS)
            ->get()
            ->mapWithKeys(fn (Event $event): array => [
                $event->id => ($event->event_tag ?: $event->name).' — '.$event->starts_at->format('Y-m-d'),
            ])
            ->all();

        if ($user->is_admin) {
            $this->userOptions = User::query()
                ->orderBy('name')
                ->limit(500)
                ->get(['id', 'name'])
                ->mapWithKeys(fn (User $hasher): array => [$hasher->id => $hasher->name])
                ->all();
        }

        $this->owner_id = $user->id;
        $this->from = now()->subMonth()->toDateString();
    }

    /** A different source means different candidates, so drop the old batch. */
    public function updated(string $property): void
    {
        if ($property === 'source') {
            $this->discardBatch();
            $this->rows = [];
            $this->status = '';
        }
    }

    /** Read the source and score every candidate against every plausible event. */
    public function find(): void
    {
        $this->status = '';
        $this->rows = [];

        $this->validate([
            'source' => ['required', 'in:zip,strava'],
            'archive' => [$this->source === 'zip' ? 'required' : 'nullable', 'file', 'max:51200', 'extensions:zip'],
            'from' => [$this->source === 'strava' ? 'required' : 'nullable', 'date'],
        ]);

        $this->discardBatch();

        $batch = Str::random(16);
        $candidates = $this->source === 'zip' ? $this->fromArchive($batch) : $this->fromStrava();

        if ($candidates === []) {
            $this->addError('archive', $this->source === 'zip'
                ? 'No GPX tracks with at least two points in that zip.'
                : 'No Strava activities in that range.');

            return;
        }

        $events = Event::with('kennel')->orderByDesc('starts_at')->get();

        foreach ($candidates as $key => $candidate) {
            [$event, $score, $delta] = $this->match($events, $candidate['name'], $candidate['started_at']);

            $this->rows[] = [
                'key' => $key,
                'name' => $candidate['name'],
                'started_at' => $candidate['started_at']?->format('Y-m-d H:i'),
                'points' => $candidate['points'],
                'score' => $score,
                'delta' => $delta,
                'event_id' => $event?->id,
                'include' => $event !== null,
            ];
        }

        Cache::put(self::cacheKey($batch), $candidates, 3600);

        $this->batch = $batch;
        $this->status = count($this->rows).' track(s) found, '.count(array_filter($this->rows, fn (array $row): bool => $row['include'])).' matched.';
    }

    /** Write the checked rows as tracks for the owner. */
    public function import(): void
    {
        $this->status = '';

        $viewer = auth()->user();

        if (! $viewer instanceof User) {
            abort(403);
        }

        $owner = $viewer->is_admin ? User::find($this->owner_id) : $viewer;

        if (! $owner instanceof User) {
            $this->addError('owner_id', 'Pick who these tracks belong to.');

            return;
        }

        $candidates = $this->batch === null ? null : Cache::get(self::cacheKey($this->batch));

        if (! is_array($candidates)) {
            $this->addError('archive', 'That batch expired — find matches again.');

            return;
        }

        $api = $this->source === 'strava' ? Strava::forUser($viewer) : null;
        $saved = 0;
        $skipped = 0;

        foreach ($this->rows as $row) {
            $candidate = $candidates[$row['key'] ?? -1] ?? null;
            $eventId = (int) ($row['event_id'] ?? 0);

            if (! ($row['include'] ?? false) || $eventId === 0 || ! is_array($candidate)) {
                continue;
            }

            $event = Event::find($eventId);
            $xml = $event instanceof Event ? $this->xml($api, $candidate) : null;

            if (! $event instanceof Event || $xml === null) {
                $skipped++;

                continue;
            }

            $points = EventTrack::pointsFrom($xml);

            if (count($points) < 2) {
                $skipped++;

                continue;
            }

            $activityId = (int) ($candidate['activity_id'] ?? 0);
            $path = 'gpx/'.$event->id.'/'.($activityId > 0
                ? 'strava-'.$activityId
                : 'import-'.substr(md5($xml), 0, 10)).'.gpx';

            $track = EventTrack::firstOrNew(['event_id' => $event->id, 'user_id' => $owner->id]);
            $previous = $track->path;

            $track->fill([
                'name' => mb_substr((string) $candidate['name'], 0, 200),
                'path' => $path,
                'size' => strlen($xml),
                'points' => $points,
                'points_overview' => EventTrack::overview($points),
            ])->save();

            Storage::disk('public')->put($path, $xml);

            if ($previous && $previous !== $path) {
                Storage::disk('public')->delete($previous);
            }

            $saved++;
        }

        $this->discardBatch();
        $this->reset('rows', 'batch');

        $this->status = 'Saved '.$saved.' track(s)'.($skipped > 0 ? ", skipped {$skipped}." : '.');
    }

    public function render(): View
    {
        return view('livewire.track-import');
    }

    /**
     * Best-scoring event for one candidate, or `[null, 0, null]` when nothing
     * tied it down. A candidate with a timestamp only competes for events
     * within half a day of it — the same window the command uses.
     *
     * @param  Collection<int, Event>  $events
     * @return array{0: Event|null, 1: int, 2: int|null}
     */
    private function match(Collection $events, string $name, ?Carbon $at): array
    {
        $best = null;

        foreach ($events as $event) {
            $score = EventMatch::score($event, $name, $at);

            if ($score === 0) {
                continue;
            }

            $delta = $at === null ? null : EventMatch::delta($event, $at);

            if ($at !== null) {
                [$start, $end] = EventMatch::window($event);

                if ($at->lt($start->copy()->subHours(12)) || $at->gt($end->copy()->addHours(12))) {
                    continue;
                }
            }

            $closer = $delta !== null && ($best === null || $best[2] === null || abs($delta) < abs($best[2]));

            if ($best === null || $score > $best[1] || ($score === $best[1] && $closer)) {
                $best = [$event, $score, $delta];
            }
        }

        return $best ?? [null, 0, null];
    }

    /**
     * Every .gpx in the uploaded zip that carries a usable track. Files are
     * parked on the local disk until the import runs.
     *
     * @return array<int, array{name: string, started_at: Carbon|null, points: int|null, activity_id: int|null, file: string|null}>
     */
    private function fromArchive(string $batch): array
    {
        $zip = new ZipArchive;
        $path = (string) $this->archive?->getRealPath();

        if ($path === '' || $zip->open($path) !== true) {
            throw ValidationException::withMessages(['archive' => 'Could not read that zip.']);
        }

        $candidates = [];

        for ($index = 0; $index < $zip->numFiles && count($candidates) < self::MAX_CANDIDATES; $index++) {
            $entry = (string) $zip->getNameIndex($index);

            if (! str_ends_with(strtolower($entry), '.gpx')) {
                continue;
            }

            $stat = $zip->statIndex($index);

            if (! is_array($stat) || $stat['size'] > 10 * 1024 * 1024) {
                continue;
            }

            $xml = $zip->getFromIndex($index);

            if (! is_string($xml)) {
                continue;
            }

            $points = EventTrack::pointsFrom($xml);

            if (count($points) < 2) {
                continue;
            }

            [$name, $startedAt] = $this->describe($xml, basename($entry));
            $file = "track-import/{$batch}/".count($candidates).'.gpx';

            Storage::disk('local')->put($file, $xml);

            $candidates[] = [
                'name' => $name,
                'started_at' => $startedAt,
                'points' => count($points),
                'activity_id' => null,
                'file' => $file,
            ];
        }

        $zip->close();

        return $candidates;
    }

    /**
     * The viewer's Strava activities in the date range. GPS streams are fetched
     * per activity only when the import runs, so reviewing — and unchecking —
     * stays a single API call.
     *
     * @return array<int, array{name: string, started_at: Carbon|null, points: int|null, activity_id: int|null, file: string|null}>
     */
    private function fromStrava(): array
    {
        $viewer = auth()->user();
        $api = $viewer instanceof User ? Strava::forUser($viewer) : null;

        if ($api === null) {
            $this->stravaConnected = $viewer instanceof User && $viewer->stravaConnected();

            throw ValidationException::withMessages([
                'from' => 'Strava access is gone — connect your account again.',
            ]);
        }

        $activities = Strava::activities($api, Carbon::parse((string) $this->from));
        $candidates = [];

        foreach (array_slice($activities, 0, self::MAX_CANDIDATES) as $activity) {
            $candidates[] = [
                'name' => (string) ($activity['name'] ?? '(untitled)'),
                'started_at' => isset($activity['start_date']) ? Carbon::parse($activity['start_date'])->utc() : null,
                'points' => null,
                'activity_id' => (int) ($activity['id'] ?? 0) ?: null,
                'file' => null,
            ];
        }

        return $candidates;
    }

    /**
     * The name and first timestamp inside a GPX file. A Strava bulk export
     * names its files after the activity id, so the title inside is what
     * matching has to work with.
     *
     * @return array{0: string, 1: Carbon|null}
     */
    private function describe(string $xml, string $fallback): array
    {
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $doc instanceof SimpleXMLElement) {
            return [$fallback, null];
        }

        $name = trim((string) ($doc->xpath('//*[local-name()="trk"]/*[local-name()="name"]')[0] ?? ''));
        $time = trim((string) ($doc->xpath('//*[local-name()="time"]')[0] ?? ''));

        return [
            $name !== '' ? $name : $fallback,
            $time !== '' && strtotime($time) !== false ? Carbon::parse($time)->utc() : null,
        ];
    }

    /** @param array<string, mixed> $candidate */
    private function xml(?PendingRequest $api, array $candidate): ?string
    {
        $activityId = (int) ($candidate['activity_id'] ?? 0);

        if ($activityId > 0) {
            return $api instanceof PendingRequest
                ? Strava::gpx($api, $activityId, (string) $candidate['name'])
                : null;
        }

        $file = (string) ($candidate['file'] ?? '');

        return $file !== '' && Storage::disk('local')->exists($file)
            ? Storage::disk('local')->get($file)
            : null;
    }

    private function discardBatch(): void
    {
        if ($this->batch === null) {
            return;
        }

        Cache::forget(self::cacheKey($this->batch));
        Storage::disk('local')->deleteDirectory('track-import/'.$this->batch);
    }

    private static function cacheKey(string $batch): string
    {
        return 'track-import:'.$batch;
    }
}
