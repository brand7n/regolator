<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->hasher = User::create([
        'name' => 'Hasher',
        'email' => 'hasher@example.com',
        'password' => 'secret',
    ]);

    config([
        'services.strava.client_id' => '123',
        'services.strava.client_secret' => 'secret',
        'services.strava.refresh_token' => null,
    ]);
});

function stravaTokenResponse(array $overrides = []): array
{
    return [
        'token_type' => 'Bearer',
        'access_token' => 'AT',
        'refresh_token' => 'RT',
        'expires_at' => now()->addHours(6)->timestamp,
        'athlete' => ['id' => 4242],
        ...$overrides,
    ];
}

test('connecting sends the user to strava with a state we remember', function () {
    $response = $this->actingAs($this->hasher)->get('/strava/connect');

    $target = (string) $response->headers->get('Location');

    expect($target)->toStartWith('https://www.strava.com/oauth/authorize?')
        ->and($target)->toContain('client_id=123')
        ->and($target)->toContain('scope=read%2Cactivity%3Aread_all')
        ->and($target)->toContain('state='.session('strava_state'));
});

test('the callback stores the tokens encrypted on the user', function () {
    Http::fake(['www.strava.com/oauth/token' => Http::response(stravaTokenResponse())]);

    $this->actingAs($this->hasher)
        ->withSession(['strava_state' => 'state-abc'])
        ->get('/strava/callback?code=CODE&state=state-abc')
        ->assertRedirect('/tracks/import');

    $user = $this->hasher->refresh();

    expect($user->stravaConnected())->toBeTrue()
        ->and($user->strava_access_token)->toBe('AT')
        ->and($user->strava_refresh_token)->toBe('RT')
        ->and($user->strava_athlete_id)->toBe(4242)
        ->and($user->strava_expires_at->timestamp)->toBe(stravaTokenResponse()['expires_at'])
        // never readable straight out of the database
        ->and(DB::table('users')->where('id', $user->id)->value('strava_access_token'))->not->toBe('AT');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'oauth/token')
        && $request['code'] === 'CODE'
        && $request['grant_type'] === 'authorization_code');
});

test('a mismatched state is refused', function () {
    Http::fake();

    $this->actingAs($this->hasher)
        ->withSession(['strava_state' => 'state-abc'])
        ->get('/strava/callback?code=CODE&state=other')
        ->assertForbidden();

    expect($this->hasher->refresh()->stravaConnected())->toBeFalse();
});

test('a declined authorization comes back as an error, not a connection', function () {
    Http::fake();

    $this->actingAs($this->hasher)
        ->withSession(['strava_state' => 'state-abc'])
        ->get('/strava/callback?error=access_denied&state=state-abc')
        ->assertRedirect('/tracks/import')
        ->assertSessionHasErrors('strava');

    expect($this->hasher->refresh()->stravaConnected())->toBeFalse();
    Http::assertNothingSent();
});

test('connect is a 404 when no strava app is configured', function () {
    config(['services.strava.client_id' => null]);

    $this->actingAs($this->hasher)->get('/strava/connect')->assertNotFound();
});
