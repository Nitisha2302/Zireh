<?php

use App\Models\Platform;
use App\Models\PlatformSlider;
use App\Models\Warehouse;
use App\Support\Elim\ElimApiConfig;
use Database\Seeders\OrderStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(OrderStatusSeeder::class);

    config([
        'services.elim.base_url' => 'https://openapi.elim.asia',
        'services.elim.api_key' => null,
    ]);
    Cache::forget(ElimApiConfig::CACHE_KEY);
    Cache::put('elim:auth:access_token', 'test-elim-token', 3600);
    Http::preventStrayRequests();
});

it('allows guest access to platform catalog routes without token', function () {
    $platform = Platform::create([
        'code' => 'taobao',
        'name' => ['en' => 'Taobao'],
        'logo' => ['en' => 'platforms/taobao.png'],
        'is_available' => true,
    ]);

    $slider = PlatformSlider::create([
        'heading' => 'Summer Sale',
        'link' => 'https://example.com',
        'image' => 'sliders/summer.png',
    ]);
    $slider->platforms()->attach($platform->id);

    $this->getJson('/api/v1/platforms')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.platforms.0.code', 'taobao');

    $this->getJson('/api/v1/public/platforms')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.platforms.0.code', 'taobao');

    $this->getJson('/api/v1/platform-sliders')
        ->assertOk()
        ->assertJsonPath('data.sliders.0.heading', 'Summer Sale');

    $this->getJson('/api/v1/public/platform-sliders')
        ->assertOk()
        ->assertJsonPath('data.sliders.0.heading', 'Summer Sale');
});

it('allows guest access to product listing and detail without token', function () {
    Http::fake([
        'https://openapi.elim.asia/v2/products/search' => Http::response([
            'items' => [
                ['id' => '00001MIID_A', 'mi_id' => '00001MIID_A', 'title' => 'Guest Product', 'price' => 10],
            ],
            'paginate' => ['total' => 1, 'current' => 1, 'size' => 20],
        ], 200),
        'https://openapi.elim.asia/v2/products/find' => Http::response([
            'id' => '00001MIID_A',
            'mi_id' => '00001MIID_A',
            'title' => 'Guest Product',
            'price' => 10,
        ], 200),
    ]);

    $this->getJson('/api/v1/taobao/products?lang=en')
        ->assertOk()
        ->assertJsonPath('success', true);

    $this->getJson('/api/v1/public/taobao/products?lang=en')
        ->assertOk()
        ->assertJsonPath('success', true);

    $this->getJson('/api/v1/public/taobao/products/00001MIID_A?lang=en')
        ->assertOk()
        ->assertJsonPath('data.id', '00001MIID_A');

    // Spec: Taobao `id` is the mi_id, sent as-is (no item.htm?id= link, which Elim rejects).
    Http::assertSent(function ($request): bool {
        if (! str_ends_with($request->url(), '/v2/products/find')) {
            return false;
        }

        $payload = $request->data();

        return ($payload['id'] ?? null) === '00001MIID_A'
            && ($payload['platform'] ?? null) === 'taobao';
    });
});

it('rejects numeric taobao item ids locally because elim requires mi_id', function () {
    Http::fake();

    $this->getJson('/api/v1/public/taobao/products/650436686182?lang=en')
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', __('api.taobao_mi_id_required'));

    Http::assertNothingSent();
});

it('allows guest access to active warehouses without token', function () {
    $active = Warehouse::create([
        'warehouse_name' => 'Dushanbe Hub',
        'warehouse_code' => 'DUS-01',
        'contact_person' => 'Manager',
        'contact_number' => '+992900000000',
        'country' => 'Tajikistan',
        'state' => 'Dushanbe',
        'city' => 'Dushanbe',
        'address' => 'Main Street 1',
        'latitude' => 38.5598,
        'longitude' => 68.7870,
        'status' => Warehouse::STATUS_ACTIVE,
    ]);

    Warehouse::create([
        'warehouse_name' => 'Closed Hub',
        'warehouse_code' => 'CLS-01',
        'contact_person' => 'Manager',
        'contact_number' => '+992900000001',
        'country' => 'Tajikistan',
        'state' => 'Dushanbe',
        'city' => 'Dushanbe',
        'address' => 'Side Street 2',
        'latitude' => 38.5600,
        'longitude' => 68.7880,
        'status' => Warehouse::STATUS_INACTIVE,
    ]);

    $this->getJson('/api/v1/warehouses')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(1, 'data.warehouses')
        ->assertJsonPath('data.warehouses.0.id', $active->id)
        ->assertJsonPath('data.warehouses.0.warehouse_code', 'DUS-01')
        ->assertJsonStructure([
            'data' => [
                'warehouses' => [
                    ['id', 'is_open', 'working_hours'],
                ],
            ],
        ]);

    $this->getJson('/api/v1/public/warehouses')
        ->assertOk()
        ->assertJsonCount(1, 'data.warehouses')
        ->assertJsonPath('data.warehouses.0.id', $active->id);
});

it('requires token for authenticated customer routes', function () {
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    $this->getJson('/api/v1/auth/taobao/cart')->assertUnauthorized();
});
