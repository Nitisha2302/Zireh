<?php

use App\Support\Elim\ElimApiConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.elim.base_url' => 'https://openapi.elim.asia',
        'services.elim.api_key' => null,
        'services.elim.retries' => 1,
    ]);
    Cache::forget(ElimApiConfig::CACHE_KEY);
    Cache::put('elim:auth:access_token', 'test-elim-token', 3600);
    Http::preventStrayRequests();
});

function fakeElimVerifyResponses(array $overrides = []): void
{
    Http::fake(array_merge([
        'https://openapi.elim.asia/v1/me/plan-status' => Http::response([
            'subscription' => ['plan' => ['name' => 'Pro'], 'status' => 'active', 'current_period_end' => '2026-12-31T00:00:00Z'],
            'usage' => ['total_requests' => 10, 'included_limit' => 1000, 'remaining_quota' => 990, 'usage_percentage' => 1],
            'credit_balance' => 100,
            'days_remaining' => 36,
        ], 200),
        'https://openapi.elim.asia/v1/purchasing/wallet/transactions*' => Http::response([
            'total' => 0, 'page' => 1, 'size' => 1, 'items' => [],
        ], 200),
        'https://openapi.elim.asia/v1/purchasing/wallet' => Http::response([
            'balance' => 500, 'frozen_balance' => 100, 'available_balance' => 400,
            'total_deposited' => 1000, 'total_spent' => 500, 'updated_at' => '2026-11-25T00:00:00Z',
        ], 200),
        'https://openapi.elim.asia/v1/webhooks' => Http::response([
            ['id' => 'wh_1', 'url' => route('webhooks.elim'), 'events' => ['order.updated', 'payment.updated']],
        ], 200),
        'https://openapi.elim.asia/v1/utils/unshorten*' => Http::response([
            'success' => true, 'final_url' => 'https://item.taobao.com/item.htm?id=0&mi_id=X', 'product_id' => 'X',
        ], 200),
    ], $overrides));
}

it('passes every read-only check with spec-shaped responses and only sends GET requests', function () {
    fakeElimVerifyResponses();

    $this->artisan('elim:verify')
        ->expectsOutputToContain('All 5 Elim checks passed')
        ->assertSuccessful();

    Http::assertSentCount(5);
    Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
});

it('fails and names missing spec keys or failed endpoints', function () {
    fakeElimVerifyResponses([
        'https://openapi.elim.asia/v1/me/plan-status' => Http::response(['plan_name' => 'Pro'], 200),
        'https://openapi.elim.asia/v1/purchasing/wallet' => Http::response(['message' => 'Unauthorized'], 403),
    ]);

    $this->artisan('elim:verify')
        ->expectsOutputToContain('missing spec keys: subscription, usage, credit_balance, days_remaining')
        ->expectsOutputToContain('2 of 5 Elim checks failed')
        ->assertFailed();

    Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
});

it('warns when no webhook is registered', function () {
    fakeElimVerifyResponses([
        'https://openapi.elim.asia/v1/webhooks' => Http::response([], 200),
    ]);

    $this->artisan('elim:verify')
        ->expectsOutputToContain('no webhook registered')
        ->assertSuccessful();
});
