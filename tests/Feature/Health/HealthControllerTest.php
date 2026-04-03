<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

test('health endpoint returns 200 when all dependencies are healthy', function () {
    $response = $this->getJson('/up');

    $response->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('checks.database', true)
        ->assertJsonPath('checks.cache', true)
        ->assertJsonPath('checks.queue', true);
});

test('health endpoint returns 503 when database is unreachable', function () {
    DB::shouldReceive('select')->with('SELECT 1')->once()->andThrow(new RuntimeException('DB down'));
    DB::shouldReceive('table')->with('jobs')->once()->andReturn(
        Mockery::mock(['count' => 0])
    );

    Cache::shouldReceive('has')->with('health')->once()->andReturn(false);

    $response = $this->getJson('/up');

    $response->assertServiceUnavailable()
        ->assertJsonPath('status', 'degraded')
        ->assertJsonPath('checks.database', false)
        ->assertJsonPath('checks.cache', true)
        ->assertJsonPath('checks.queue', true);
});

test('health endpoint returns 503 when cache is unreachable', function () {
    DB::shouldReceive('select')->with('SELECT 1')->once()->andReturn([1]);
    DB::shouldReceive('table')->with('jobs')->once()->andReturn(
        Mockery::mock(['count' => 0])
    );

    Cache::shouldReceive('has')->with('health')->once()->andThrow(new RuntimeException('Cache down'));

    $response = $this->getJson('/up');

    $response->assertServiceUnavailable()
        ->assertJsonPath('status', 'degraded')
        ->assertJsonPath('checks.database', true)
        ->assertJsonPath('checks.cache', false)
        ->assertJsonPath('checks.queue', true);
});

test('health endpoint returns 503 when queue table is unreachable', function () {
    DB::shouldReceive('select')->with('SELECT 1')->once()->andReturn([1]);
    DB::shouldReceive('table')->with('jobs')->once()->andThrow(new RuntimeException('Queue down'));

    Cache::shouldReceive('has')->with('health')->once()->andReturn(false);

    $response = $this->getJson('/up');

    $response->assertServiceUnavailable()
        ->assertJsonPath('status', 'degraded')
        ->assertJsonPath('checks.database', true)
        ->assertJsonPath('checks.cache', true)
        ->assertJsonPath('checks.queue', false);
});
