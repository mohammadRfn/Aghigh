<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Modules\Identity\Models\User;
use Tests\Support\IdentityTesting;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    IdentityTesting::configure();
    Queue::fake();
    Mail::fake();
});

it('keeps the JSON answer for browsers while the redirect is off (default)', function (): void {
    config(['identity.verify_redirect' => false]); // dev .env.docker may enable it
    $user = User::factory()->unverified()->create();
    $url = URL::temporarySignedRoute('api.v1.auth.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);

    $this->get($url, ['Accept' => 'text/html'])->assertOk()->assertJsonPath('message', 'Email verified.');
    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

it('redirects a browser navigation to the frontend when enabled', function (): void {
    config(['identity.verify_redirect' => true, 'identity.frontend_url' => 'https://app.example.test']);
    $user = User::factory()->unverified()->create();
    $url = URL::temporarySignedRoute('api.v1.auth.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);

    $this->get($url, ['Accept' => 'text/html'])->assertRedirect('https://app.example.test/verify-email?status=success');
    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

it('redirects a bad signature to the invalid page and verifies nothing', function (): void {
    config(['identity.verify_redirect' => true, 'identity.frontend_url' => 'https://app.example.test']);
    $user = User::factory()->unverified()->create();
    $url = URL::temporarySignedRoute('api.v1.auth.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);

    $this->get(str_replace('signature=', 'signature=invalid', $url), ['Accept' => 'text/html'])
        ->assertRedirect('https://app.example.test/verify-email?status=invalid');
    expect($user->fresh()->email_verified_at)->toBeNull();
});

it('never redirects JSON clients', function (): void {
    config(['identity.verify_redirect' => true, 'identity.frontend_url' => 'https://app.example.test']);
    $user = User::factory()->unverified()->create();
    $url = URL::temporarySignedRoute('api.v1.auth.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);

    $this->getJson($url)->assertOk()->assertJsonPath('message', 'Email verified.');
    $this->getJson(str_replace('signature=', 'signature=invalid', $url))->assertStatus(403);
});
