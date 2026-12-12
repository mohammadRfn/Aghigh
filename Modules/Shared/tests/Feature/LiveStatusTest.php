<?php

declare(strict_types=1);

it('serves the live status publicly with every section present', function (): void {
    $response = $this->getJson('/api/v1/status/live')->assertOk();
    $response->assertJsonStructure(['data' => ['collected_at', 'cpu' => ['load1', 'cores', 'pct'], 'memory', 'latency' => ['redis_ms', 'database_ms'], 'http', 'queue', 'websocket']]);
    expect($response->json('data.latency.database_ms'))->toBeNumeric();
});

it('exposes aggregates only', function (): void {
    $body = (string) $this->getJson('/api/v1/status/live')->assertOk()->getContent();
    expect($body)->not->toContain('@')->not->toContain('token')->not->toContain('password');
});
