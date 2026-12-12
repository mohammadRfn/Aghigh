<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Identity\Models\User;
use Tests\Support\IdentityTesting;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    IdentityTesting::configure();
});

/** A real access token of a fresh, verified user with this role. */
function adminUsersToken(string $role): string
{
    return IdentityTesting::access(User::factory()->create(['role' => $role, 'email_verified_at' => now()]));
}

it('allows only admins and answers 403 before it validates the query', function (string $role, int $status): void {
    if ($role !== 'anonymous') {
        $this->withToken(adminUsersToken($role));
    }

    // per_page above the maximum is a 422 for an admin, but must never be reached by anybody else.
    $this->getJson('/api/v1/admin/users?per_page=9999')->assertStatus($status === 200 ? 422 : $status);
})->with([['anonymous', 401], ['customer', 403], ['support_agent', 403], ['admin', 200]]);

it('lists accounts with the public profile shape only and private no-store headers', function (): void {
    User::factory()->create(['name' => 'Alice Example', 'email' => 'alice@example.test', 'email_verified_at' => now()]);
    $this->withToken(adminUsersToken('admin'));

    $response = $this->getJson('/api/v1/admin/users?q=alice')->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and(array_keys($response->json('data.0')))->toBe(['id', 'name', 'email', 'role', 'email_verified'])
        ->and($response->json('data.0.email'))->toBe('alice@example.test')
        ->and($response->json('data.0.email_verified'))->toBeTrue()
        ->and($response->json('meta.next_cursor'))->toBeNull()
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('matches the search text literally, not as a LIKE pattern', function (): void {
    User::factory()->create(['email' => 'a_b@example.test']);
    User::factory()->create(['email' => 'axb@example.test']);
    $this->withToken(adminUsersToken('admin'));

    $emails = collect($this->getJson('/api/v1/admin/users?q=a_b')->assertOk()->json('data'))->pluck('email')->all();

    expect($emails)->toBe(['a_b@example.test']);
});

it('filters by role and rejects unknown roles', function (): void {
    User::factory()->create(['role' => 'support_agent', 'email_verified_at' => now()]);
    $this->withToken(adminUsersToken('admin'));

    $roles = collect($this->getJson('/api/v1/admin/users?role=support_agent')->assertOk()->json('data'))->pluck('role')->unique()->all();

    expect($roles)->toBe(['support_agent']);
    $this->getJson('/api/v1/admin/users?role=root')->assertStatus(422);
});

it('pages with a keyset cursor without gaps or duplicates', function (): void {
    User::factory()->count(5)->create();
    $this->withToken(adminUsersToken('admin'));

    $seen = [];
    $cursor = null;
    for ($i = 0; $i < 6; $i++) {
        $page = $this->getJson('/api/v1/admin/users?per_page=2'.($cursor === null ? '' : '&cursor='.$cursor))->assertOk();
        foreach ($page->json('data') as $row) {
            $seen[] = $row['id'];
        }
        $cursor = $page->json('meta.next_cursor');
        if ($cursor === null) {
            break;
        }
    }

    expect($seen)->toHaveCount(6)->and(array_unique($seen))->toHaveCount(6);
});

it('rejects a malformed cursor and an oversized page', function (): void {
    $this->withToken(adminUsersToken('admin'));

    $this->getJson('/api/v1/admin/users?cursor=not-a-cursor')->assertStatus(422);
    $this->getJson('/api/v1/admin/users?per_page=51')->assertStatus(422);
});
