<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actors;
use Tests\Support\OrderingTesting;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    OrderingTesting::configure();
});

it('snapshots the product name on the order line and keeps it after a rename', function (): void {
    $product = OrderingTesting::product(5, ['name' => 'Original name', 'price_minor' => 1000]);
    $this->withToken(Actors::user()['token']);

    $created = $this->postJson('/api/v1/orders', ['items' => [['product_id' => $product, 'quantity' => 1]]], ['Idempotency-Key' => OrderingTesting::key()])
        ->assertCreated()
        ->assertJsonPath('data.items.0.product_name', 'Original name');
    $orderId = (string) $created->json('data.id');

    DB::table('products')->where('id', $product)->update(['name' => 'Renamed later']);

    $this->getJson('/api/v1/orders/'.$orderId)->assertOk()->assertJsonPath('data.items.0.product_name', 'Original name');
});

it('answers null for lines written before the column existed', function (): void {
    $product = OrderingTesting::product(5, ['price_minor' => 1000]);
    $this->withToken(Actors::user()['token']);

    $orderId = (string) $this->postJson('/api/v1/orders', ['items' => [['product_id' => $product, 'quantity' => 1]]], ['Idempotency-Key' => OrderingTesting::key()])
        ->assertCreated()->json('data.id');
    DB::table('order_items')->where('order_id', $orderId)->update(['product_name' => null]);

    $this->getJson('/api/v1/orders/'.$orderId)->assertOk()->assertJsonPath('data.items.0.product_name', null);
});
