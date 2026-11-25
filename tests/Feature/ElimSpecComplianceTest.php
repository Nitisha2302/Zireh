<?php

use App\Exceptions\Elim\ElimAuthenticationException;
use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Models\OrderStatus;
use App\Models\Platform;
use App\Models\Setting;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Models\UserCartItem;
use App\Models\WalletTransaction;
use App\Models\Warehouse;
use App\Services\Elim\ElimAuthService;
use App\Services\Elim\ElimOrderApiService;
use App\Services\Order\OrderCheckoutService;
use App\Services\Wallet\WalletService;
use App\Support\Elim\ElimApiConfig;
use App\Support\Elim\ElimWarehouseAddress;
use Database\Seeders\OrderStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/*
 * Behaviour required by the official Elim OpenAPI spec (https://openapi.elim.asia/api-json, v1.1).
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(OrderStatusSeeder::class);
    config([
        'services.elim.base_url' => 'https://openapi.elim.asia',
        'services.elim.api_key' => null,
        'services.elim.demo_mode' => false,
        'services.elim.payment_mode' => null,
        'services.elim.retries' => 3,
        'services.elim.retry_sleep' => 0,
    ]);
    Cache::forget(ElimApiConfig::CACHE_KEY);
    Cache::put('elim:auth:access_token', 'test-elim-token', 3600);
    Http::preventStrayRequests();
});

function makeSpecOrder(User $user, array $overrides = []): CustomerOrder
{
    return CustomerOrder::create(array_merge([
        'user_id' => $user->id,
        'platform' => '1688',
        'elim_order_id' => 'ORD0000000123',
        'status' => OrderStatus::CODE_PAID,
        'payment_status' => 'unpaid',
        'payment_method' => CustomerOrder::PAYMENT_METHOD_WALLET,
        'goods_subtotal_cny' => 286.5,
        'shipping_fee_cny' => 0,
        'commission_amount' => 3,
        'customer_total_cny' => 289.5,
        'customer_total_tjs' => 150,
        'final_amount_tjs' => 150,
        'receiver_address' => ['name' => 'WH'],
    ], $overrides));
}

function fundSpecWallet(User $user, float $amount = 500): void
{
    app(WalletService::class)->adminAddFunds($user, $amount, 'Seed', Admin::create([
        'name' => 'Spec Admin',
        'username' => 'spec_admin_'.$user->id,
        'email' => "spec{$user->id}@test.com",
        'password' => bcrypt('x'),
        'email_verified_at' => now(),
    ]));
}

it('clamps v2 keyword search size to the documented minimum of 20', function () {
    Http::fake([
        'https://openapi.elim.asia/v2/products/search' => Http::response(['items' => [], 'paginate' => ['total' => 0, 'current' => 1, 'size' => 20]], 200),
    ]);

    $this->getJson('/api/v1/1688/search?q=bag&size=10')->assertOk();

    Http::assertSent(fn ($request) => $request->url() === 'https://openapi.elim.asia/v2/products/search'
        && $request['size'] === 20
        && $request['platform'] === 'alibaba');
});

it('sends imageHandle instead of the legacy raw imgId for image search', function () {
    Http::fake([
        'https://openapi.elim.asia/v2/products/search-by-image' => Http::response(['items' => []], 200),
    ]);

    $this->postJson('/api/v1/taobao/search-by-image', [
        'image_handle' => '9306061e-45c4-4da0-b13a-fd947228c95e',
        'img_id' => 'image-123',
    ])->assertOk();

    Http::assertSent(fn ($request) => $request->url() === 'https://openapi.elim.asia/v2/products/search-by-image'
        && $request['imageHandle'] === '9306061e-45c4-4da0-b13a-fd947228c95e'
        && ! array_key_exists('imgId', $request->data()));
});

it('passes the real elim error message through instead of a generic one', function () {
    Http::fake([
        'https://openapi.elim.asia/v2/products/find' => Http::response(['statusCode' => 400, 'message' => ['id must be a valid offerId']], 400),
    ]);

    $this->getJson('/api/v1/1688/products/abc?lang=en')
        ->assertStatus(400)
        ->assertJsonPath('message', 'id must be a valid offerId');
});

it('does not retry 4xx responses but retries 5xx and 429', function () {
    Http::fake([
        'https://openapi.elim.asia/v2/products/find' => Http::sequence()
            ->push(['message' => 'Invalid'], 400),
        'https://openapi.elim.asia/v2/products/search' => Http::sequence()
            ->push(['message' => 'busy'], 503)
            ->push(['message' => 'slow down'], 429)
            ->push(['items' => [], 'paginate' => ['total' => 0, 'current' => 1, 'size' => 20]], 200),
    ]);

    $this->getJson('/api/v1/1688/products/777?lang=en')->assertStatus(400);
    $this->getJson('/api/v1/1688/search?q=retry')->assertOk();

    Http::assertSentCount(4); // 1 × find (no retry on 400) + 3 × search (503, 429, 200)
});

it('falls back to GET order detail when admin-only refresh returns 403', function () {
    $user = User::factory()->create();
    $order = makeSpecOrder($user);

    Http::fake([
        'https://openapi.elim.asia/v1/orders/ORD0000000123/refresh' => Http::response(['message' => 'Forbidden'], 403),
        'https://openapi.elim.asia/v1/orders/ORD0000000123' => Http::response([
            'data' => ['id' => 'ORD0000000123', 'status' => 'ordered', 'payment_status' => 'paid'],
        ], 200),
    ]);

    Sanctum::actingAs($user);

    $this->postJson("/api/v1/auth/orders/{$order->id}/refresh")->assertOk();

    Http::assertSent(fn ($request) => $request->method() === 'GET'
        && $request->url() === 'https://openapi.elim.asia/v1/orders/ORD0000000123');
});

it('uses documented request-payment by default and stores the reserved service fee', function () {
    expect(app(ElimApiConfig::class)->paymentMode())->toBe(ElimApiConfig::PAYMENT_MODE_REQUEST);

    $user = User::factory()->create();
    fundSpecWallet($user);
    $order = makeSpecOrder($user);

    Http::fake([
        'https://openapi.elim.asia/v1/purchasing/orders/ORD0000000123/request-payment' => Http::response([
            'success' => true,
            'order_id' => 'ORD0000000123',
            'frozen_amount' => 301.5,
            'goods_amount_cny' => 286.5,
            'shipping_fee_cny' => 0,
            'service_fee_cny' => 15,
        ], 201),
        'https://openapi.elim.asia/v1/orders/ORD0000000123' => Http::response([
            'data' => ['id' => 'ORD0000000123', 'status' => 'pending_payment', 'payment_status' => 'requested'],
        ], 200),
    ]);

    Sanctum::actingAs($user);

    $this->postJson("/api/v1/auth/orders/{$order->id}/pay")
        ->assertOk()
        ->assertJsonPath('data.payment_status', CustomerOrder::PAYMENT_STATUS_REQUESTED);

    expect((float) $order->fresh()->elim_service_fee_cny)->toBe(15.0);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/confirm'));
});

it('refunds the wallet and explains when elim says payment is already under review (409)', function () {
    $user = User::factory()->create();
    fundSpecWallet($user, 500);
    $order = makeSpecOrder($user);

    Http::fake([
        'https://openapi.elim.asia/v1/purchasing/orders/ORD0000000123/request-payment' => Http::response([
            'message' => 'Payment for this order is under review.',
        ], 409),
    ]);

    Sanctum::actingAs($user);

    $this->postJson("/api/v1/auth/orders/{$order->id}/pay")
        ->assertUnprocessable()
        ->assertJsonPath('errors.payment.0', __('api.elim_payment_under_review'));

    expect((float) app(WalletService::class)->getBalance($user))->toBe(500.0)
        ->and($order->fresh()->payment_status)->toBe('unpaid')
        ->and(WalletTransaction::query()->where('source', WalletTransaction::SOURCE_ORDER_REFUND)->count())->toBe(1);
});

it('falls back to a local payment summary when the undocumented payment detail endpoint is missing', function () {
    $user = User::factory()->create();
    $order = makeSpecOrder($user, ['payment_status' => 'requested', 'elim_service_fee_cny' => 15]);

    Http::fake([
        'https://openapi.elim.asia/v1/purchasing/orders/ORD0000000123/payment' => Http::response(['message' => 'Cannot GET'], 404),
    ]);

    Sanctum::actingAs($user);

    $this->getJson("/api/v1/auth/orders/{$order->id}/payment")
        ->assertOk()
        ->assertJsonPath('data.source', 'local')
        ->assertJsonPath('data.payment_status', 'requested')
        ->assertJsonPath('data.service_fee_cny', 15);
});

it('falls back to the local CNY to TJS rate when the undocumented exchange-rates endpoint is missing', function () {
    $user = User::factory()->create();

    Http::fake([
        'https://openapi.elim.asia/v1/purchasing/exchange-rates' => Http::response(['message' => 'Cannot GET'], 404),
    ]);

    Sanctum::actingAs($user);

    $this->getJson('/api/v1/auth/orders/elim/exchange-rates')
        ->assertOk()
        ->assertJsonPath('data.source', 'local')
        ->assertJsonPath('data.rates.0.from', 'CNY')
        ->assertJsonPath('data.rates.0.to', 'TJS');
});

it('keeps the wallet unchanged when the undocumented cancel-payment-request endpoint is missing', function () {
    $user = User::factory()->create();
    fundSpecWallet($user, 500);
    $order = makeSpecOrder($user, ['payment_status' => CustomerOrder::PAYMENT_STATUS_REQUESTED]);

    Http::fake([
        'https://openapi.elim.asia/v1/purchasing/orders/ORD0000000123/cancel-payment-request' => Http::response(['message' => 'Cannot POST'], 404),
    ]);

    Sanctum::actingAs($user);

    $this->postJson("/api/v1/auth/orders/{$order->id}/cancel-payment-request")
        ->assertUnprocessable()
        ->assertJsonPath('errors.payment.0', __('api.elim_payment_cancel_unsupported'));

    expect($order->fresh()->payment_status)->toBe(CustomerOrder::PAYMENT_STATUS_REQUESTED)
        ->and((float) app(WalletService::class)->getBalance($user))->toBe(500.0);
});

/*
 * Async order creation (spec: POST /v1/orders → 201 "Order create request accepted").
 */
function makeSpecCheckoutFixtures(User $user): array
{
    Setting::updateOrCreate(
        ['key' => ElimWarehouseAddress::SETTING_KEY],
        ['value' => json_encode(ElimWarehouseAddress::DEFAULT_RECEIVER_ADDRESS, JSON_UNESCAPED_UNICODE)]
    );

    $platform = Platform::firstOrCreate(
        ['code' => '1688'],
        ['name' => ['en' => '1688'], 'logo' => [], 'is_available' => true]
    );

    $warehouse = Warehouse::create([
        'warehouse_name' => 'Dushanbe Hub',
        'warehouse_code' => 'DUS-ASYNC-'.$user->id,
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

    $method = ShippingMethod::create([
        'name' => 'Road',
        'code' => 'road_'.$user->id,
        'volumetric_divisor' => 5000,
        'minimum_charge' => 50,
        'is_active' => true,
    ]);

    $user->forceFill(['warehouse_id' => $warehouse->id])->save();

    $cartItem = UserCartItem::create([
        'user_id' => $user->id,
        'platform' => '1688',
        'product_id' => '954712274438',
        'marketplace_id' => '954712274438',
        'sku_id' => 'internal_sku_1',
        'quantity' => 1,
        'unit_price' => 48,
        'final_amount_tjs' => 100,
        'product_snapshot' => ['title' => 'Toy', 'sku' => ['spec_id' => 'ff1a301d352f3e3034db99c6e6fe5967']],
        'synced_at' => now(),
    ]);

    return compact('platform', 'warehouse', 'method', 'cartItem');
}

/**
 * Routes fake Elim responses by method + path. $listItems is what GET /v1/orders returns.
 */
function fakeAsyncElimCreate(array $listItems): void
{
    Http::fake(function (Request $request) use ($listItems) {
        $path = parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $path === '/v1/orders/preview' => Http::response([
                'total_product_amount' => 48, 'total_post_fee' => 5, 'total_amount' => 53,
                'preview_token' => 'prev_async', 'unavailable_items' => [],
            ], 201),
            $path === '/v1/orders' && $request->method() === 'POST' => Http::response([
                'success' => true, 'status' => 'pending', 'message' => 'Order create request accepted',
            ], 201),
            $path === '/v1/orders' && $request->method() === 'GET' => Http::response([
                'items' => $listItems, 'total' => count($listItems), 'page' => 1, 'size' => 5,
            ], 200),
            str_starts_with($path, '/v1/purchasing/orders/') => Http::response([
                'success' => true, 'order_id' => 'ORD0000000999', 'frozen_amount' => 53,
                'goods_amount_cny' => 48, 'shipping_fee_cny' => 5, 'service_fee_cny' => 0,
            ], 201),
            str_starts_with($path, '/v1/orders/ORD') => Http::response(['data' => ['id' => 'ORD0000000999']], 200),
            default => Http::response(['message' => 'unexpected '.$path], 500),
        };
    });
}

it('resolves an asynchronously created order id via GET /v1/orders?client_order_id', function () {
    config(['services.elim.create_lookup_sleep_ms' => 0]);
    $user = User::factory()->create();
    fundSpecWallet($user, 500);
    $fx = makeSpecCheckoutFixtures($user);

    $clientOrderId = app(OrderCheckoutService::class)->clientOrderId(
        'alibaba',
        collect([$fx['cartItem']]),
        [['product_ref' => '954712274438', 'sku_ref' => 'ff1a301d352f3e3034db99c6e6fe5967', 'quantity' => 1, 'price' => 48.0]],
    );

    fakeAsyncElimCreate([
        ['id' => 'ORD0000000999', 'client_order_id' => $clientOrderId, 'status' => 'pending_payment'],
    ]);

    Sanctum::actingAs($user);

    $this->postJson('/api/v1/auth/1688/cart/checkout', [
        'cart_item_id' => $fx['cartItem']->id,
        'shipping_method_id' => $fx['method']->id,
        'payment_method' => 'wallet',
    ])->assertCreated();

    expect(CustomerOrder::query()->where('elim_order_id', 'ORD0000000999')->exists())->toBeTrue();

    Http::assertSent(fn ($request) => $request->method() === 'GET'
        && str_starts_with($request->url(), 'https://openapi.elim.asia/v1/orders?')
        && $request->data()['client_order_id'] === $clientOrderId);
});

it('stops before charging the wallet when an accepted order id cannot be resolved', function () {
    config(['services.elim.create_lookup_sleep_ms' => 0, 'services.elim.create_lookup_attempts' => 2]);
    $user = User::factory()->create();
    fundSpecWallet($user, 500);
    $fx = makeSpecCheckoutFixtures($user);

    fakeAsyncElimCreate([]);

    Sanctum::actingAs($user);

    $this->postJson('/api/v1/auth/1688/cart/checkout', [
        'cart_item_id' => $fx['cartItem']->id,
        'shipping_method_id' => $fx['method']->id,
        'payment_method' => 'wallet',
    ])->assertUnprocessable()
        ->assertJsonPath('errors.checkout.0', __('api.order_create_unknown'));

    expect(CustomerOrder::query()->count())->toBe(0)
        ->and(UserCartItem::query()->whereKey($fx['cartItem']->id)->exists())->toBeTrue()
        ->and((float) app(WalletService::class)->getBalance($user))->toBe(500.0);

    Http::assertSentCount(4); // preview + create + 2 × list lookups — no payment call
});

it('does not retry a 401 login failure', function () {
    Cache::forget('elim:auth:access_token');
    config(['services.elim.email' => 'agent@example.com', 'services.elim.password' => 'wrong']);
    Cache::forget(ElimApiConfig::CACHE_KEY);

    Http::fake([
        'https://openapi.elim.asia/v1/auth/login' => Http::response(['message' => 'Invalid credentials'], 401),
    ]);

    expect(fn () => app(ElimAuthService::class)->login())
        ->toThrow(ElimAuthenticationException::class);

    Http::assertSentCount(1);
});

it('refreshes the bearer token with the refresh token on 401 and retries the request', function () {
    Cache::put('elim:auth:access_token', 'expired-token', 3600);
    Cache::put('elim:auth:refresh_token', 'refresh-abc', 3600);

    Http::fake([
        'https://openapi.elim.asia/v1/purchasing/wallet' => Http::sequence()
            ->push(['message' => 'Unauthorized'], 401)
            ->push(['balance' => 500, 'frozen_balance' => 100, 'available_balance' => 400, 'total_deposited' => 1000, 'total_spent' => 500, 'updated_at' => '2026-11-25T00:00:00Z'], 200),
        'https://openapi.elim.asia/v1/auth/refresh' => Http::response([
            'user' => [], 'access_token' => 'fresh-token', 'expires_in' => now()->addHour()->getTimestampMs(), 'refresh_token' => 'refresh-def',
        ], 200),
    ]);

    $wallet = app(ElimOrderApiService::class)->purchasingWallet();

    expect($wallet['available_balance'])->toBe(400);

    Http::assertSent(fn ($request) => $request->url() === 'https://openapi.elim.asia/v1/auth/refresh'
        && $request->hasHeader('Authorization', 'Bearer refresh-abc'));
    Http::assertSent(fn ($request) => $request->url() === 'https://openapi.elim.asia/v1/purchasing/wallet'
        && $request->hasHeader('Authorization', 'Bearer fresh-token'));
});

it('only forwards documented query keys to GET /v1/orders and /v1/orders/stats', function () {
    Http::fake([
        'https://openapi.elim.asia/v1/orders/stats*' => Http::response(['total' => 0], 200),
        'https://openapi.elim.asia/v1/orders*' => Http::response(['items' => []], 200),
    ]);

    $api = app(ElimOrderApiService::class);
    $api->listOrders(['status' => 'paid', 'platform' => 'alibaba', 'evil' => 'x', 'page' => 2, 'client_order_id' => '']);
    $api->orderStats(['from' => '2026-11-01', 'created_from' => 'nope', 'status' => 'paid']);

    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://openapi.elim.asia/v1/orders?')
        && $request->data() == ['status' => 'paid', 'platform' => 'alibaba', 'page' => 2]);
    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://openapi.elim.asia/v1/orders/stats')
        && $request->data() == ['from' => '2026-11-01', 'status' => 'paid']);
});
