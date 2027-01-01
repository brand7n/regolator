<?php

use App\Models\Event;
use App\Models\Kennel;
use App\Models\User;
use App\Support\Strava;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

Route::get('/', function () {
    return redirect('dashboard');
});

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
])->group(function () {
    Route::get('/dashboard', function (Request $request) {
        $show = $request->query('show') === 'past' ? 'past' : 'upcoming';

        $events = Event::with('creator')
            ->when(
                $show === 'past',
                fn ($query) => $query->past()->orderByDesc('starts_at'),
                fn ($query) => $query->upcoming()->orderBy('starts_at'),
            )
            ->get();

        return view('dashboard', ['events' => $events, 'show' => $show]);
    })->name('dashboard');
    Route::get('/tracks', function (Request $request) {
        $kennel = $request->integer('kennel') ? Kennel::find($request->integer('kennel')) : null;

        abort_if($request->integer('kennel') && ! $kennel, 404);

        $from = $request->date('from')?->toDateString();
        $to = $request->date('to')?->toDateString();

        $events = Event::query()
            ->withTrails($kennel?->id, $from, $to)
            ->with('kennel')
            ->withCount('tracks')
            ->orderByDesc('starts_at')
            ->get();

        return view('tracks', [
            'kennel' => $kennel,
            'events' => $events,
            'kennels' => $events->groupBy('kennel_id'),
            'from' => $from,
            'to' => $to,
        ]);
    })->name('tracks.index');
    Route::view('/tracks/import', 'tracks.import')->name('tracks.import');
    Route::get('/strava/connect', function (Request $request) {
        abort_unless(Strava::configured(), 404);

        $state = Str::random(40);
        $request->session()->put('strava_state', $state);

        return redirect()->away(Strava::authorizeUrl($state));
    })->name('strava.connect');
    Route::get('/strava/callback', function (Request $request) {
        $state = $request->session()->pull('strava_state');

        abort_unless(is_string($state) && hash_equals($state, (string) $request->query('state')), 403);

        if ($request->query('error') !== null) {
            return redirect('/tracks/import')->withErrors(['strava' => 'Strava authorization was declined.']);
        }

        $user = $request->user();
        $payload = $user instanceof User ? Strava::exchange([
            'code' => (string) $request->query('code'),
            'grant_type' => 'authorization_code',
        ]) : null;

        if (! $user instanceof User || $payload === null) {
            return redirect('/tracks/import')->withErrors(['strava' => 'Strava did not accept that connection — try again.']);
        }

        Strava::connect($user, $payload);

        return redirect('/tracks/import');
    })->name('strava.callback');
    Route::get('/events/{event}', function (Event $event) {
        $event->load('creator');

        return view('event', ['event' => $event]);
    })->name('events.show');
    // TODO: admin type routes
    // Route::get('/admin/users', function () {
    //     return view('users');
    // })->name('users');
});

Route::get('quicklogin/{key}', function ($key, Request $request) {
    Auth::logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();
    $result = User::fromQuickLogin($key);
    if ($result) {
        $user = $result['user'];
        Auth::login($user);
        activity()->causedBy($user)->withProperties([
            'expires_at' => $result['expires_at'],
            'ip' => $request->ip(),
        ])->log('quick login');
        $user->email_verified_at = Carbon::now();
        $user->save();

        if (! $user->hasPasskeysEnabled()) {
            $request->session()->flash('prompt_passkey', true);
        }

        $action = $request->query('action', 'dashboard');

        if ($action === 'unsubscribe') {
            activity()->causedBy($user)->withProperties([
                'ip' => $request->ip(),
            ])->log('unsubscribe requested');

            return redirect('dashboard');
        }

        return redirect($action);
    }
    abort(403, 'Invalid or expired login link.');
});

Route::get('/canihazemail', function () {
    return view('auth.quicklogin');
})->name('canihazemail');
