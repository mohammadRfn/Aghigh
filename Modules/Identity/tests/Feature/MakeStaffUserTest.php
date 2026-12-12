<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\User;

uses(RefreshDatabase::class);

it('creates a verified admin with a policy-compliant password', function (): void {
    $this->artisan('identity:make-staff', ['email' => 'Boss@Example.test', '--role' => 'admin', '--password' => 'Zq7-vault-Lantern-4821!', '--name' => 'Boss'])
        ->assertSuccessful();

    $user = User::query()->where('email', 'boss@example.test')->firstOrFail();
    expect($user->role->value)->toBe('admin')
        ->and($user->name)->toBe('Boss')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(Hash::check('Zq7-vault-Lantern-4821!', $user->password))->toBeTrue();
});

it('promotes an existing account and leaves its password alone', function (): void {
    $user = User::factory()->unverified()->create(['email' => 'agent@example.test']);
    $before = $user->password;

    $this->artisan('identity:make-staff', ['email' => 'agent@example.test', '--role' => 'support_agent'])->assertSuccessful();

    $fresh = $user->fresh();
    expect($fresh->role->value)->toBe('support_agent')
        ->and($fresh->email_verified_at)->not->toBeNull()
        ->and($fresh->password)->toBe($before);
});

it('refuses the customer role, weak passwords and invalid addresses', function (): void {
    $this->artisan('identity:make-staff', ['email' => 'x@example.test', '--role' => 'customer', '--password' => 'Zq7-vault-Lantern-4821!'])->assertFailed();
    $this->artisan('identity:make-staff', ['email' => 'weak@example.test', '--role' => 'admin', '--password' => 'short'])->assertFailed();
    $this->artisan('identity:make-staff', ['email' => 'not-an-email', '--role' => 'admin', '--password' => 'Zq7-vault-Lantern-4821!'])->assertFailed();

    expect(User::query()->whereIn('email', ['x@example.test', 'weak@example.test', 'not-an-email'])->count())->toBe(0);
});
