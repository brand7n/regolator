<?php

namespace App\Support;

use App\Models\EventTrack;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * The slice of the Strava API this app uses: the OAuth2 authorization-code and
 * refresh-token exchanges, an athlete's activity list, and one activity's GPS
 * stream as GPX.
 *
 * Tokens live on the `users` row (encrypted) so every hasher can import their
 * own activities; `client()` is the single account in STRAVA_REFRESH_TOKEN that
 * the CLI falls back to when nobody is connected.
 */
class Strava
{
    private const API = 'https://www.strava.com/api/v3';

    private const OAUTH = 'https://www.strava.com/oauth/token';

    /** Client credentials are the floor for both the code and refresh flows. */
    public static function configured(): bool
    {
        return filled(config('services.strava.client_id'))
            && filled(config('services.strava.client_secret'));
    }

    /** Where to send someone to lend us their activities. */
    public static function authorizeUrl(string $state): string
    {
        return 'https://www.strava.com/oauth/authorize?'.http_build_query([
            'client_id' => config('services.strava.client_id'),
            'redirect_uri' => route('strava.callback'),
            'response_type' => 'code',
            'approval_prompt' => 'auto',
            'scope' => 'read,activity:read_all',
            'state' => $state,
        ]);
    }

    /**
     * Code-for-token or refresh-token exchange; null when Strava says no.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    public static function exchange(array $params): ?array
    {
        if (! self::configured()) {
            return null;
        }

        $response = Http::asForm()->timeout(30)->connectTimeout(10)->post(self::OAUTH, [
            'client_id' => config('services.strava.client_id'),
            'client_secret' => config('services.strava.client_secret'),
            ...$params,
        ]);

        $payload = $response->successful() ? $response->json() : null;

        return is_array($payload) && is_string($payload['access_token'] ?? null) ? $payload : null;
    }

    /**
     * Save a token payload (either flow) onto the user.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function connect(User $user, array $payload): void
    {
        $user->forceFill(array_filter([
            'strava_athlete_id' => $payload['athlete']['id'] ?? null,
            'strava_access_token' => $payload['access_token'],
            // Strava may rotate the refresh token; keep the old one when it doesn't.
            'strava_refresh_token' => $payload['refresh_token'] ?? null,
            'strava_expires_at' => isset($payload['expires_at'])
                ? Carbon::createFromTimestamp((int) $payload['expires_at'])
                : null,
        ], fn (mixed $value): bool => $value !== null))->save();
    }

    /**
     * A request authorized as this user.
     *
     * The refresh token is exchanged on every call instead of trusting the
     * stored access token: revoking the app on strava.com leaves a token that
     * still *looks* unexpired, so expiry cannot tell us whether the grant is
     * alive — only Strava can. A dead grant is forgotten here, which turns
     * what would be a 401 into the page's "Connect Strava" link.
     */
    public static function forUser(User $user): ?PendingRequest
    {
        if (! filled($user->strava_refresh_token) || ! self::configured()) {
            return null;
        }

        $payload = self::exchange([
            'refresh_token' => $user->strava_refresh_token,
            'grant_type' => 'refresh_token',
        ]);

        if ($payload === null) {
            $user->forceFill([
                'strava_access_token' => null,
                'strava_refresh_token' => null,
                'strava_expires_at' => null,
            ])->save();

            return null;
        }

        self::connect($user, $payload);

        return self::api((string) $payload['access_token']);
    }

    /** The account in STRAVA_REFRESH_TOKEN, for the CLI when nobody is connected. */
    public static function client(): ?PendingRequest
    {
        $refresh = config('services.strava.refresh_token');

        if (! filled($refresh) || ! self::configured()) {
            return null;
        }

        $payload = self::exchange(['refresh_token' => $refresh, 'grant_type' => 'refresh_token']);

        return $payload === null ? null : self::api((string) $payload['access_token']);
    }

    private static function api(string $token): PendingRequest
    {
        return Http::withToken($token)->acceptJson()->timeout(30)->connectTimeout(10);
    }

    /**
     * Every activity after `$from`, newest page first.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function activities(PendingRequest $api, Carbon $from): array
    {
        $all = [];

        // ponytail: 10 pages = 2000 activities, Strava's daily read cap.
        for ($page = 1; $page <= 10; $page++) {
            $chunk = $api->get(self::API.'/athlete/activities', [
                'after' => $from->timestamp,
                'before' => now()->addDay()->timestamp,
                'page' => $page,
                'per_page' => 200,
            ])->throw()->json();

            if (! is_array($chunk) || $chunk === []) {
                break;
            }

            $all = [...$all, ...$chunk];

            if (count($chunk) < 200) {
                break;
            }
        }

        return array_values(array_filter($all, 'is_array'));
    }

    /** The activity's trail as GPX, or null when it carries no GPS stream. */
    public static function gpx(PendingRequest $api, int $activityId, string $name): ?string
    {
        $payload = $api->get(self::API."/activities/{$activityId}/streams", [
            'keys' => 'latlng',
            'key_by_type' => 'true',
        ])->throw()->json();

        $points = self::latlng($payload);

        return count($points) < 2 ? null : EventTrack::gpxXml($name, $points);
    }

    /**
     * Strava returns either `{'latlng': {'data': [...]}}` or `[{type, data}]`.
     *
     * @return array<int, array{0: float, 1: float}>
     */
    private static function latlng(mixed $payload): array
    {
        $data = null;

        if (is_array($payload) && isset($payload['latlng']['data'])) {
            $data = $payload['latlng']['data'];
        } elseif (is_array($payload)) {
            foreach ($payload as $stream) {
                if (is_array($stream) && ($stream['type'] ?? null) === 'latlng') {
                    $data = $stream['data'] ?? null;
                }
            }
        }

        $points = [];

        foreach (is_array($data) ? $data : [] as $pair) {
            if (! is_array($pair) || count($pair) < 2) {
                continue;
            }

            $points[] = [round((float) $pair[0], 6), round((float) $pair[1], 6)];
        }

        return $points;
    }
}
