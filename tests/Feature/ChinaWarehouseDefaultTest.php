<?php

use App\Livewire\Admin\Settings\ElimWarehouseSettingsPage;
use App\Models\Admin;
use App\Models\ChinaWarehouse;
use App\Models\Platform;
use App\Models\PlatformCommissionSlab;
use App\Models\ShippingMethod;
use App\Models\ShippingRate;
use App\Models\User;
use App\Models\UserAddress;
use App\Models\UserCartItem;
use App\Models\Warehouse;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Warehouse\CargoRouteWaypoints;
use App\Support\Elim\ElimApiConfig;
use App\Support\Elim\ElimWarehouseAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.elim.base_url' => 'https://openapi.elim.asia',
        'services.elim.api_key' => 'test-elim-api-key',
        'services.elim.demo_mode' => false,
    ]);
    Cache::forget(ElimApiConfig::CACHE_KEY);
    Cache::put('elim:auth:access_token', 'test-elim-token', 3600);
    Http::preventStrayRequests();
});

function createTestAdmin(): Admin
{
    return Admin::create([
        'name' => 'Super Admin',
        'username' => 'superadmin_'.uniqid(),
        'email' => 'admin_'.uniqid().'@example.com',
        'password' => bcrypt('password'),
        'role' => Admin::ROLE_SUPER_ADMIN,
    ]);
}

it('adds a china warehouse from admin panel and uses it as default', function () {
    $admin = createTestAdmin();
    $this->actingAs($admin, 'admin');

    Livewire::test(ElimWarehouseSettingsPage::class)
        ->set('label', 'Yiwu Main Warehouse')
        ->set('name', 'Shamshod')
        ->set('phone', '15214704944')
        ->set('mobile', '15214704944')
        ->set('province', '浙江省')
        ->set('city', '金华市')
        ->set('area', '义乌市')
        ->set('town', '后宅街道')
        ->set('address', '后宅街道柳青一区88号')
        ->set('is_default', true)
        ->set('is_active', true)
        ->call('save')
        ->assertHasNoErrors();

    $warehouse = ChinaWarehouse::query()->first();
    expect($warehouse)->not->toBeNull()
        ->and($warehouse->is_default)->toBeTrue()
        ->and($warehouse->is_active)->toBeTrue();

    $resolved = ElimWarehouseAddress::get();
    expect($resolved)->not->toBeNull()
        ->and($resolved['name'])->toBe('Shamshod')
        ->and($resolved['province'])->toBe('浙江省')
        ->and($resolved['city'])->toBe('金华市')
        ->and($resolved['area'])->toBe('义乌市')
        ->and($resolved['town'])->toBe('后宅街道')
        ->and($resolved['address'])->toBe('后宅街道柳青一区88号');

    $this->getJson('/api/v1/public/china-warehouse')
        ->assertOk()
        ->assertJsonPath('data.name', 'Shamshod')
        ->assertJsonPath('data.city', '金华市');
});

it('switches default china warehouse and promotes next active warehouse on delete', function () {
    $admin = createTestAdmin();
    $this->actingAs($admin, 'admin');

    $first = ChinaWarehouse::create([
        'label' => 'Yiwu Hub',
        'name' => 'Yiwu Receiver',
        'phone' => '05791234567',
        'mobile' => '13800138001',
        'province' => '浙江省',
        'city' => '金华市',
        'area' => '义乌市',
        'town' => null,
        'address' => '义乌测试地址1号',
        'is_default' => true,
        'is_active' => true,
    ]);

    $second = ChinaWarehouse::create([
        'label' => 'Guangzhou Hub',
        'name' => 'GZ Receiver',
        'phone' => '02012345678',
        'mobile' => '13800138002',
        'province' => '广东省',
        'city' => '广州市',
        'area' => '白云区',
        'town' => null,
        'address' => '广州测试地址2号',
        'is_default' => false,
        'is_active' => true,
    ]);

    Livewire::test(ElimWarehouseSettingsPage::class)
        ->call('setDefault', $second->id);

    expect($first->fresh()->is_default)->toBeFalse()
        ->and($second->fresh()->is_default)->toBeTrue()
        ->and(ElimWarehouseAddress::get()['name'])->toBe('GZ Receiver');

    $this->getJson('/api/v1/public/china-warehouse')
        ->assertOk()
        ->assertJsonPath('data.name', 'GZ Receiver')
        ->assertJsonPath('data.city', '广州市');

    Livewire::test(ElimWarehouseSettingsPage::class)
        ->call('delete', $second->id);

    expect(ChinaWarehouse::query()->count())->toBe(1)
        ->and($first->fresh()->is_default)->toBeTrue()
        ->and(ElimWarehouseAddress::get()['name'])->toBe('Yiwu Receiver');
});

it('automatically sends the default china warehouse address to elim api on order preview', function () {
    ChinaWarehouse::create([
        'label' => 'Guangzhou Default Hub',
        'name' => 'Zireh GZ',
        'phone' => '02088889999',
        'mobile' => '13900139000',
        'province' => '广东省',
        'city' => '广州市',
        'area' => '天河区',
        'town' => '天河南街道',
        'address' => '体育西路123号',
        'is_default' => true,
        'is_active' => true,
    ]);

    $platform = Platform::create([
        'code' => '1688',
        'name' => ['en' => '1688'],
        'logo' => [],
        'is_available' => true,
    ]);

    PlatformCommissionSlab::create([
        'platform_id' => $platform->id,
        'min_amount' => 0,
        'max_amount' => 100000,
        'commission_percentage' => 5,
        'is_active' => true,
    ]);

    $this->mock(CurrencyExchangeService::class, function ($mock) {
        $mock->shouldReceive('getRate')->andReturn(1.5);
    });

    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $tajikWarehouse = Warehouse::create([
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

    UserAddress::create([
        'user_id' => $user->id,
        'full_name' => 'Test User',
        'phone' => '+992900000001',
        'address_line_1' => 'Customer Street 5',
        'city' => 'Dushanbe',
        'state' => 'Dushanbe',
        'country' => 'Tajikistan',
        'postal_code' => '734000',
        'latitude' => 38.5598,
        'longitude' => 68.7870,
        'is_default' => true,
    ]);

    $shippingMethod = ShippingMethod::create([
        'name' => 'Cargo',
        'code' => 'cargo',
        'volumetric_divisor' => 5000,
        'minimum_charge' => 50,
        'is_active' => true,
    ]);

    ShippingRate::create([
        'shipping_method_id' => $shippingMethod->id,
        'min_weight' => 0,
        'max_weight' => 100,
        'rate_per_kg' => 10,
        'is_active' => true,
    ]);

    $user->forceFill(['warehouse_id' => $tajikWarehouse->id])->save();

    $cartItem = UserCartItem::create([
        'user_id' => $user->id,
        'platform' => UserCartItem::PLATFORM_1688,
        'product_id' => '9988776655',
        'marketplace_id' => '9988776655',
        'sku_id' => 'spec-1',
        'quantity' => 2,
        'unit_price' => 20.00,
        'product_snapshot' => [
            'title' => 'Sample 1688 Product',
            'spec_id' => 'spec-1',
        ],
        'synced_at' => now(),
    ]);

    Http::fake([
        'https://openapi.elim.asia/v1/orders/preview' => Http::response([
            'success' => true,
            'data' => [
                'preview_total' => 45.00,
                'shipping_fee' => 5.00,
                'service_fee' => 2.00,
                'currency' => 'CNY',
            ],
        ], 200),
    ]);

    $this->postJson('/api/v1/auth/1688/cart/preview', [
        'cart_item_id' => $cartItem->id,
        'shipping_method_id' => $shippingMethod->id,
        'payment_method' => 'online',
    ])
        ->assertOk()
        ->assertJsonPath('success', true);

    Http::assertSent(function ($request) {
        if ($request->url() !== 'https://openapi.elim.asia/v1/orders/preview') {
            return false;
        }

        $receiver = $request['receiver_address'] ?? [];

        return ($receiver['name'] ?? null) === 'Zireh GZ'
            && ($receiver['phone'] ?? null) === '02088889999'
            && ($receiver['mobile'] ?? null) === '13900139000'
            && ($receiver['province'] ?? null) === '广东省'
            && ($receiver['city'] ?? null) === '广州市'
            && ($receiver['area'] ?? null) === '天河区'
            && ($receiver['town'] ?? null) === '天河南街道'
            && ($receiver['address'] ?? null) === '体育西路123号';
    });
});

it('saves, validates, and displays custom latitude and longitude for china warehouses and updates cargo map origin', function () {
    $admin = createTestAdmin();
    $this->actingAs($admin, 'admin');

    Livewire::test(ElimWarehouseSettingsPage::class)
        ->set('label', 'Guangzhou Hub')
        ->set('name', 'GZ Receiver')
        ->set('phone', '02088889999')
        ->set('mobile', '13900139000')
        ->set('province', '广东省')
        ->set('city', '广州市')
        ->set('area', '白云区')
        ->set('address', '白云大道88号')
        ->set('latitude', '23.1291')
        ->set('longitude', '')
        ->call('save')
        ->assertHasErrors(['longitude']);

    Livewire::test(ElimWarehouseSettingsPage::class)
        ->set('label', 'Guangzhou Hub')
        ->set('name', 'GZ Receiver')
        ->set('phone', '02088889999')
        ->set('mobile', '13900139000')
        ->set('province', '广东省')
        ->set('city', '广州市')
        ->set('area', '白云区')
        ->set('address', '白云大道88号')
        ->set('latitude', '23.1291')
        ->set('longitude', '113.2644')
        ->set('is_default', true)
        ->set('is_active', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('23.1291, 113.2644');

    $chinaWh = ChinaWarehouse::query()->firstOrFail();
    expect((float) $chinaWh->latitude)->toBe(23.1291)
        ->and((float) $chinaWh->longitude)->toBe(113.2644);

    // Editing preserves & updates coordinates cleanly
    Livewire::test(ElimWarehouseSettingsPage::class)
        ->call('edit', $chinaWh->id)
        ->assertSet('latitude', '23.1291000')
        ->assertSet('longitude', '113.2644000')
        ->set('latitude', '43.8256')
        ->set('longitude', '87.6168')
        ->call('save')
        ->assertHasNoErrors();

    expect((float) $chinaWh->fresh()->latitude)->toBe(43.8256)
        ->and((float) $chinaWh->fresh()->longitude)->toBe(87.6168);

    // Cargo route origin automatically uses configured China warehouse coordinates
    $route = app(CargoRouteWaypoints::class)->buildForProgress(0.0);
    expect($route['polyline'][0]['lat'])->toBe(43.8256)
        ->and($route['polyline'][0]['lng'])->toBe(87.6168);
});
