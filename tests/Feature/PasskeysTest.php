<?php

use App\Models\User;

test('passkey routes are registered by fortify', function () {
    expect(route('passkey.registration-options'))->toEndWith('/user/passkeys/options')
        ->and(route('passkey.store'))->toEndWith('/user/passkeys')
        ->and(route('passkey.login-options'))->toEndWith('/passkeys/login/options')
        ->and(route('passkey.login'))->toEndWith('/passkeys/login');
});

test('passkey management requires authentication', function () {
    $this->getJson('/user/passkeys/options')->assertUnauthorized();
    $this->postJson('/user/passkeys')->assertUnauthorized();
});

test('the admin login page offers passkey sign in', function () {
    $this->get('/admin/login')
        ->assertSuccessful()
        ->assertSee('Sign in with a passkey')
        ->assertSee('window.Passkeys.verify', false)
        ->assertSee('assets/passkeys-', false);
});

test('the canihazemail page offers passkey sign in', function () {
    $this->get('/canihazemail')
        ->assertSuccessful()
        ->assertSee('Sign in with a passkey')
        ->assertSee('window.Passkeys.verify', false);
});

test('logging in without a passkey prompts to add one', function () {
    $user = User::create([
        'name' => 'No Passkey',
        'email' => 'nopasskey@example.com',
        'password' => 'secret',
    ]);

    $this->followingRedirects()
        ->get('/quicklogin/'.$user->getQuickLogin())
        ->assertSuccessful()
        ->assertSee('Skip the wait next time');
});

test('logging in with a passkey does not prompt', function () {
    $user = User::create([
        'name' => 'Has Passkey',
        'email' => 'haspasskey@example.com',
        'password' => 'secret',
    ]);

    $user->passkeys()->create([
        'name' => 'Test device',
        'credential_id' => 'credential-id',
        'credential' => ['id' => 'credential-id'],
    ]);

    $this->followingRedirects()
        ->get('/quicklogin/'.$user->getQuickLogin())
        ->assertSuccessful()
        ->assertDontSee('Skip the wait next time');
});

test('an authenticated user gets registration options without a password confirmation', function () {
    $user = User::create([
        'name' => 'Passkey User',
        'email' => 'passkey@example.com',
        'password' => 'secret',
    ]);

    $response = $this->actingAs($user)->getJson('/user/passkeys/options');

    $response->assertOk()->assertJsonStructure(['options' => ['challenge', 'rp', 'user', 'pubKeyCredParams']]);
});
