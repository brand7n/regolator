<?php

use App\Livewire\TrackImport;
use App\Models\Event;
use App\Models\EventTrack;
use App\Models\Kennel;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/** Minimal GPX with a timestamp on every point, like a Strava export. */
function trackXml(string $name, string $startedAt): string
{
    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<gpx version="1.1" creator="test" xmlns="http://www.topografix.com/GPX/1/1">
  <trk><name>{$name}</name><trkseg>
    <trkpt lat="41.178093" lon="-77.549571"><time>{$startedAt}</time></trkpt>
    <trkpt lat="41.179000" lon="-77.551000"><time>{$startedAt}</time></trkpt>
    <trkpt lat="41.180000" lon="-77.552000"><time>{$startedAt}</time></trkpt>
  </trkseg></trk>
</gpx>
XML;
}

/** @param array<string, string> $files */
function trackZip(array $files): UploadedFile
{
    $path = sys_get_temp_dir().'/'.uniqid('tracks-', true).'.zip';
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

    foreach ($files as $name => $contents) {
        $zip->addFromString($name, $contents);
    }

    $zip->close();

    $contents = (string) file_get_contents($path);
    unlink($path);

    return UploadedFile::fake()->createWithContent('tracks.zip', $contents);
}

/** Give a user a live Strava connection, as the OAuth callback would. */
function stravaConnected(User $user, ?string $expiresAt = null): User
{
    $user->forceFill([
        'strava_athlete_id' => 42,
        'strava_access_token' => 'AT',
        'strava_refresh_token' => 'RT',
        'strava_expires_at' => $expiresAt === null ? now()->addHours(5) : now()->parse($expiresAt),
    ])->save();

    return $user;
}

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');

    $this->admin = User::create([
        'name' => 'Admin',
        'email' => 'admin@example.com',
        'password' => 'secret',
        'is_admin' => true,
    ]);

    $this->hasher = User::create([
        'name' => 'Hasher',
        'email' => 'hasher@example.com',
        'password' => 'secret',
    ]);

    $kennel = Kennel::create(['abbreviation' => 'NVHHH']);

    $this->event = Event::create([
        'name' => 'NVHHH #1317: HARE NEEDED',
        'kennel_id' => $kennel->id,
        'description' => 'Test',
        'location' => 'Test',
        // UTC columns holding New York wall clock: 23:00 EST = 04:00Z next day.
        'starts_at' => '2026-11-07 23:00:00',
        'ends_at' => '2026-11-08 03:00:00',
        'base_price' => 0,
        'event_tag' => 'NVHHH1317',
        'private' => false,
        'created_by' => $this->admin->id,
    ]);

    config([
        'services.strava.client_id' => '123',
        'services.strava.client_secret' => 'secret',
        'services.strava.refresh_token' => null,
    ]);
});

test('a zip of gpx files is matched to an event and imported for the viewer', function () {
    $zip = trackZip([
        'ride.gpx' => trackXml('NVHHH #1317 hash trail', '2026-11-08T04:30:00Z'),
        'walk.gpx' => trackXml('Morning dog walk', '2019-01-01T12:00:00Z'),
    ]);

    $component = Livewire::actingAs($this->hasher)
        ->test(TrackImport::class)
        ->set('source', 'zip')
        ->set('archive', $zip)
        ->call('find')
        ->assertHasNoErrors();

    $rows = collect($component->get('rows'))->keyBy('name');

    expect($rows)->toHaveCount(2)
        ->and($rows['NVHHH #1317 hash trail']['event_id'])->toBe($this->event->id)
        ->and($rows['NVHHH #1317 hash trail']['include'])->toBeTrue()
        ->and($rows['Morning dog walk']['event_id'])->toBeNull()
        ->and($rows['Morning dog walk']['include'])->toBeFalse();

    $component->call('import')->assertHasNoErrors();

    $track = EventTrack::where('event_id', $this->event->id)->firstOrFail();

    expect(EventTrack::count())->toBe(1)
        ->and($track->user_id)->toBe($this->hasher->id)
        ->and($track->name)->toBe('NVHHH #1317 hash trail')
        ->and($track->points)->toHaveCount(3)
        ->and(Storage::disk('public')->exists($track->path))->toBeTrue();
});

test('an admin can file the imported tracks under someone else', function () {
    Livewire::actingAs($this->admin)
        ->test(TrackImport::class)
        ->set('archive', trackZip(['ride.gpx' => trackXml('NVHHH #1317 hash trail', '2026-11-08T04:30:00Z')]))
        ->set('owner_id', $this->hasher->id)
        ->call('find')
        ->assertHasNoErrors()
        ->call('import')
        ->assertHasNoErrors();

    expect(EventTrack::firstOrFail()->user_id)->toBe($this->hasher->id);
});

test('strava activities are matched and imported with their stream', function () {
    stravaConnected($this->hasher);

    Http::fake([
        'www.strava.com/oauth/token' => Http::response(['access_token' => 'AT']),
        'www.strava.com/api/v3/athlete/activities*' => Http::response([[
            'id' => 9001,
            'name' => 'NVHHH #1317 hash trail',
            'start_date' => '2026-11-08T04:30:00Z',
        ]]),
        'www.strava.com/api/v3/activities/*/streams*' => Http::response([
            'latlng' => ['data' => [[40.7, -77.8], [40.72, -77.82]]],
        ]),
    ]);

    Livewire::actingAs($this->hasher)
        ->test(TrackImport::class)
        ->set('source', 'strava')
        ->set('from', '2026-11-01')
        ->call('find')
        ->assertHasNoErrors()
        ->assertSet('rows.0.event_id', $this->event->id)
        ->call('import')
        ->assertHasNoErrors();

    $track = EventTrack::where('event_id', $this->event->id)->firstOrFail();

    expect($track->user_id)->toBe($this->hasher->id)
        ->and($track->path)->toBe('gpx/'.$this->event->id.'/strava-9001.gpx')
        ->and($track->points)->toBe([[40.7, -77.8], [40.72, -77.82]])
        ->and(Storage::disk('public')->exists($track->path))->toBeTrue();
});

test('an unconnected visitor is told to connect strava instead of importing the env account', function () {
    config(['services.strava.refresh_token' => 'refresh']);

    Http::fake(['*' => Http::response(['access_token' => 'NOT-YOURS'])]);

    Livewire::actingAs($this->hasher)
        ->test(TrackImport::class)
        ->set('source', 'strava')
        ->set('from', '2026-11-01')
        ->call('find')
        ->assertHasErrors('from');

    Http::assertNothingSent();
    expect(EventTrack::count())->toBe(0);
});

test('a stale token is refreshed and saved back to the user', function () {
    stravaConnected($this->hasher, '-1 hour');

    Http::fake([
        'www.strava.com/oauth/token' => Http::response([
            'access_token' => 'NEW',
            'refresh_token' => 'RT2',
            'expires_at' => now()->addHours(5)->timestamp,
        ]),
        'www.strava.com/api/v3/athlete/activities*' => Http::response([]),
    ]);

    Livewire::actingAs($this->hasher)
        ->test(TrackImport::class)
        ->set('source', 'strava')
        ->set('from', '2026-11-01')
        ->call('find');

    $user = $this->hasher->refresh();

    expect($user->strava_access_token)->toBe('NEW')
        ->and($user->strava_refresh_token)->toBe('RT2');
});

test('a revoked strava grant is forgotten instead of blowing up with a 401', function () {
    stravaConnected($this->hasher);

    Http::fake(['www.strava.com/oauth/token' => Http::response(['message' => 'Authorization Error'], 401)]);

    Livewire::actingAs($this->hasher)
        ->test(TrackImport::class)
        ->set('source', 'strava')
        ->set('from', '2026-11-01')
        ->call('find')
        ->assertHasErrors('from')
        ->assertSet('stravaConnected', false);

    expect($this->hasher->refresh()->stravaConnected())->toBeFalse();

    Http::assertSentCount(1);
});

test('a zip with no usable tracks reports an error and writes nothing', function () {
    Livewire::actingAs($this->hasher)
        ->test(TrackImport::class)
        ->set('archive', trackZip(['notes.txt' => 'not a track']))
        ->call('find')
        ->assertHasErrors('archive');

    expect(EventTrack::count())->toBe(0);
});

test('any signed-in user can open the import page', function () {
    $this->actingAs($this->hasher)->get('/tracks/import')->assertSuccessful()->assertSee('Find matches');
});

test('admins also get the owner picker', function () {
    $this->actingAs($this->admin)->get('/tracks/import')->assertSuccessful()->assertSee('Tracks belong to');
});

test('guests are sent to the login page', function () {
    $this->get('/tracks/import')->assertRedirect('/canihazemail');
});
