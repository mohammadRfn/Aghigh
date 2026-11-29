<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Catalog\Models\Product;
use Tests\Support\CatalogTesting;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    CatalogTesting::configure();
});

it('allows only admins and answers 403 before it validates the query', function (string $role, int $status): void {
    if ($role !== 'anonymous') {
        $this->withToken(CatalogTesting::token($role));
    }

    $this->getJson('/api/v1/admin/products?per_page=9999')->assertStatus($status === 200 ? 422 : $status);
})->with([['anonymous', 401], ['customer', 403], ['admin', 200]]);

it('lists products of every status with the admin shape and private no-store headers', function (): void {
    Product::factory()->create(['status' => 'draft']);
    Product::factory()->create(['status' => 'archived']);
    Product::factory()->create(['status' => 'active']);
    $this->withToken(CatalogTesting::token());

    $response = $this->getJson('/api/v1/admin/products')->assertOk();

    expect(collect($response->json('data'))->pluck('status')->sort()->values()->all())->toBe(['active', 'archived', 'draft'])
        ->and($response->json('data.0'))->toHaveKeys(['id', 'sku', 'name', 'slug', 'price_minor', 'currency', 'category', 'primary_image', 'status', 'category_id'])
        ->and($response->json('meta.next_cursor'))->toBeNull()
        ->and($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
});

it('filters by status and by literal name or SKU text', function (): void {
    Product::factory()->create(['name' => 'Rate 100% pure', 'status' => 'draft']);
    Product::factory()->create(['name' => 'Rate 1000 pure', 'status' => 'draft']);
    Product::factory()->create(['name' => 'Other thing', 'status' => 'active']);
    $this->withToken(CatalogTesting::token());

    $drafts = collect($this->getJson('/api/v1/admin/products?status=draft')->assertOk()->json('data'));
    $literal = collect($this->getJson('/api/v1/admin/products?q='.urlencode('100%'))->assertOk()->json('data'))->pluck('name')->all();

    expect($drafts)->toHaveCount(2)->and($drafts->pluck('status')->unique()->all())->toBe(['draft'])
        ->and($literal)->toBe(['Rate 100% pure']);
    $this->getJson('/api/v1/admin/products?status=deleted')->assertStatus(422);
});

it('pages with a keyset cursor without gaps or duplicates', function (): void {
    Product::factory()->count(5)->create();
    $this->withToken(CatalogTesting::token());

    $seen = [];
    $cursor = null;
    for ($i = 0; $i < 6; $i++) {
        $page = $this->getJson('/api/v1/admin/products?per_page=2'.($cursor === null ? '' : '&cursor='.$cursor))->assertOk();
        foreach ($page->json('data') as $row) {
            $seen[] = $row['id'];
        }
        $cursor = $page->json('meta.next_cursor');
        if ($cursor === null) {
            break;
        }
    }

    expect($seen)->toHaveCount(5)->and(array_unique($seen))->toHaveCount(5);
});

it('rejects a malformed cursor and a page above the configured maximum', function (): void {
    $this->withToken(CatalogTesting::token());

    $this->getJson('/api/v1/admin/products?cursor=not-a-cursor')->assertStatus(422);
    $this->getJson('/api/v1/admin/products?per_page='.((int) config('catalog.per_page_max') + 1))->assertStatus(422);
});
