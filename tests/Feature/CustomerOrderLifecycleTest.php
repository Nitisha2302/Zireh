<?php

use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Models\OrderStatus;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Wallet\WalletService;
use App\Support\Elim\ElimApiConfig;
use Database\Seeders\OrderStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(OrderStatusSeeder::class);
    config([
        'services.elim.base_url' => 'https://openapi.elim.asia',
        'services.elim.demo_mode' => false,
        'services.elim.api_key' => null,
    ]);
    Cache::forget(ElimApiConfig::CACHE_KEY);
    Cache::put('elim:auth:access_token', 'test-elim-token', 3600);

    // Never let an un-faked request reach the live Elim API (it would use real credentials / quota).
    Http::preventStrayRequests();
});

function makeCustomerOrder(User $user, array $overrides = []): CustomerOrder
{
    return CustomerOrder::create(array_merge([
        'user_id' => $user->id,
        'platform' => 'taobao',
        'elim_order_id' => 'ORD0000000001',
        'status' => OrderStatus::CODE_PAID,
        'payment_status' => 'unpaid',
        'goods_subtotal_cny' => 100,
        'shipping_fee_cny' => 10,
        'elim_service_fee_cny' => 5,
        'commission_amount' => 3,
        'customer_total_cny' => 118,
        'customer_total_tjs' => 118,
        'final_amount_tjs' => 118,
        'receiver_address' => [
            'name' => 'Warehouse',
            'phone' => '02812345678',
            'mobile' => '13800138000',
            'address' => '广州市天河区体育西路123号',
            'province' => '广东省',
            'city' => '广州市',
            'area' => '天河区',
        ],
    ], $overrides));
}

it('returns payment preview with wallet deficit', function () {
    $user = User::factory()->create();
    $order = makeCustomerOrder($user);
    Sanctum::actingAs($user);

    $response = $this->getJson("/api/v1/auth/orders/{$order->id}/payment-preview");

    $response->assertOk()
        ->assertJsonPath('data.final_amount', 118)
        ->assertJsonPath('data.wallet.deficit_tjs', 118)
        ->assertJsonPath('data.can_pay', false);
});

it('pays order by deducting wallet and confirming with elim when confirm mode is opted in', function () {
    config(['services.elim.payment_mode' => ElimApiConfig::PAYMENT_MODE_CONFIRM]);
    Cache::forget(ElimApiConfig::CACHE_KEY);

    $user = User::factory()->create();
    $order = makeCustomerOrder($user);
    app(WalletService::class)->adminAddFunds(
        $user,
        200,
        'Test funds',
        Admin::create([
            'name' => 'Admin',
            'username' => 'admin',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ])
    );

    Http::fake([
        'https://openapi.elim.asia/v1/purchasing/orders/ORD0000000001/confirm' => Http::response([
            'order_id' => 'ORD0000000001',
            'goods_amount_cny' => 100,
            'shipping_fee_cny' => 10,
            'service_fee_cny' => 5,
            'total_amount_cny' => 115,
            'paid_at' => '2026-06-28T10:00:00.000Z',
            'balance_after' => 885,
        ], 200),
        'https://openapi.elim.asia/v1/orders/ORD0000000001' => Http::response([
            'data' => [
                'id' => 'ORD0000000001',
                'status' => 'paid',
                'payment_status' => 'paid',
            ],
        ], 200),
    ]);

    Sanctum::actingAs($user);

    $response = $this->postJson("/api/v1/auth/orders/{$order->id}/pay");

    $response->assertOk()
        ->assertJsonPath('data.payment_status', 'paid');

    expect((float) app(WalletService::class)->getBalance($user))->toBe(82.0)
        ->and($order->fresh()->payment_status)->toBe('paid')
        ->and($order->fresh()->paid_at)->not->toBeNull()
        ->and(WalletTransaction::query()->where('source', WalletTransaction::SOURCE_ORDER_PAYMENT)->count())->toBe(1);
});

it('syncs order status from elim', function () {
    $user = User::factory()->create();
    $order = makeCustomerOrder($user);

    Http::fake([
        'https://openapi.elim.asia/v1/orders/ORD0000000001' => Http::response([
            'data' => [
                'id' => 'ORD0000000001',
                'status' => 'completed',
                'payment_status' => 'paid',
            ],
        ], 200),
    ]);

    Sanctum::actingAs($user);

    $response = $this->postJson("/api/v1/auth/orders/{$order->id}/sync");

    // Elim `completed` = receipt confirmed at our China warehouse address.
    $response->assertOk()
        ->assertJsonPath('data.status', OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE)
        ->assertJsonPath('data.payment_status', 'paid');

    expect($order->fresh()->status)->toBe(OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE);
});

it('cancels order via elim when status allows', function () {
    $user = User::factory()->create();
    $order = makeCustomerOrder($user, [
        'payment_status' => 'paid',
        'payment_method' => CustomerOrder::PAYMENT_METHOD_ONLINE,
    ]);

    Http::fake([
        'https://openapi.elim.asia/v1/orders/ORD0000000001/cancel' => Http::response([
            'success' => true,
        ], 200),
    ]);

    Sanctum::actingAs($user);

    $response = $this->postJson("/api/v1/auth/orders/{$order->id}/cancel");

    $response->assertOk()
        ->assertJsonPath('data.status', OrderStatus::CODE_CANCELLED);

    $order->refresh();

    expect($order->status)->toBe(OrderStatus::CODE_CANCELLED)
        ->and($order->payment_status)->toBe(CustomerOrder::PAYMENT_STATUS_REFUNDED)
        ->and($order->cancellation_refund_transaction_id)->not->toBeNull()
        ->and((float) app(WalletService::class)->getBalance($user))->toBe(118.0);
});

it('rejects cancel when order is not cancellable', function () {
    $user = User::factory()->create();
    $order = makeCustomerOrder($user, ['status' => OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN]);
    Sanctum::actingAs($user);

    $this->postJson("/api/v1/auth/orders/{$order->id}/cancel")
        ->assertUnprocessable();
});

it('refunds wallet payment amount once when cancelling a wallet-paid order', function () {
    $user = User::factory()->create();
    $admin = Admin::create([
        'name' => 'Wallet Admin',
        'username' => 'walletadmin',
        'email' => 'walletadmin@test.com',
        'password' => bcrypt('password'),
        'email_verified_at' => now(),
        'role' => Admin::ROLE_SUPER_ADMIN,
    ]);

    $walletService = app(WalletService::class);
    $walletService->adminAddFunds($user, 200, 'Seed', $admin);

    $order = makeCustomerOrder($user, [
        'payment_status' => 'paid',
        'payment_method' => CustomerOrder::PAYMENT_METHOD_WALLET,
        'final_amount_tjs' => 80,
        'customer_total_tjs' => 80,
    ]);

    $debit = $walletService->payForOrder($user, $order, 80, 'Order payment');
    $order->update(['wallet_transaction_id' => $debit->id]);

    Http::fake([
        'https://openapi.elim.asia/v1/orders/ORD0000000001/cancel' => Http::response(['success' => true], 200),
    ]);

    Sanctum::actingAs($user);

    $this->postJson("/api/v1/auth/orders/{$order->id}/cancel")->assertOk();

    expect((float) $walletService->getBalance($user))->toBe(200.0)
        ->and(WalletTransaction::query()->where('source', WalletTransaction::SOURCE_ORDER_REFUND)->count())->toBe(1);

    $this->postJson("/api/v1/auth/orders/{$order->id}/cancel")->assertUnprocessable();

    expect((float) $walletService->getBalance($user))->toBe(200.0)
        ->and(WalletTransaction::query()->where('source', WalletTransaction::SOURCE_ORDER_REFUND)->count())->toBe(1);
});

it('does not refund when elim cancellation fails', function () {
    $user = User::factory()->create();
    $order = makeCustomerOrder($user, [
        'payment_status' => 'paid',
        'payment_method' => CustomerOrder::PAYMENT_METHOD_ONLINE,
    ]);

    Http::fake([
        'https://openapi.elim.asia/v1/orders/ORD0000000001/cancel' => Http::response([
            'message' => 'Cannot cancel',
        ], 422),
    ]);

    Sanctum::actingAs($user);

    $this->postJson("/api/v1/auth/orders/{$order->id}/cancel")->assertUnprocessable();

    $order->refresh();

    expect($order->status)->toBe(OrderStatus::CODE_PAID)
        ->and($order->payment_status)->toBe('paid')
        ->and($order->cancellation_refund_transaction_id)->toBeNull()
        ->and((float) app(WalletService::class)->getBalance($user))->toBe(0.0);
});

it('fetches taobao logistics by package id', function () {
    $user = User::factory()->create();
    $order = makeCustomerOrder($user);

    Http::fake([
        'https://openapi.elim.asia/v1/orders/ORD0000000001/logistic-detail*' => Http::response([
            'data' => [
                ['status' => 'in_transit', 'time' => '2026-06-28T08:00:00.000Z'],
            ],
        ], 200),
    ]);

    Sanctum::actingAs($user);

    $response = $this->getJson("/api/v1/auth/orders/{$order->id}/logistics?package_id=12345&lang=ru");

    $response->assertOk()
        ->assertJsonPath('data.platform', 'taobao')
        ->assertJsonPath('data.package_id', 12345);

    // Spec: always the ORD id in the path, package_id as query; lang only vi|en (ru is dropped).
    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://openapi.elim.asia/v1/orders/ORD0000000001/logistic-detail')
        && $request->data()['package_id'] === '12345'
        && ! array_key_exists('lang', $request->data()));
});

it('returns 1688 logistics from synced order detail', function () {
    $user = User::factory()->create();
    $order = makeCustomerOrder($user, [
        'platform' => '1688',
        'elim_detail_snapshot' => [
            'data' => [
                'logistics' => [
                    'logistics_info' => [
                        ['status' => 'delivered'],
                    ],
                ],
            ],
        ],
    ]);

    Sanctum::actingAs($user);

    // Live 1688 logistic-detail (no package_id → every package) fails → fall back to the stored snapshot.
    Http::fake([
        'https://openapi.elim.asia/v1/orders/ORD0000000001/logistic-detail*' => Http::response(['message' => 'Order or package not found'], 404),
    ]);

    $response = $this->getJson("/api/v1/auth/orders/{$order->id}/logistics");

    $response->assertOk()
        ->assertJsonPath('data.platform', '1688')
        ->assertJsonPath('data.source', 'order_detail');
});

it('returns live 1688 logistics for every package when package_id is omitted', function () {
    $user = User::factory()->create();
    $order = makeCustomerOrder($user, ['platform' => '1688']);

    Http::fake([
        'https://openapi.elim.asia/v1/orders/ORD0000000001/logistic-detail*' => Http::response([
            'data' => [['package_id' => 'P1', 'status' => 'in_transit'], ['package_id' => 'P2', 'status' => 'delivered']],
        ], 200),
    ]);

    Sanctum::actingAs($user);

    $this->getJson("/api/v1/auth/orders/{$order->id}/logistics?lang=en")
        ->assertOk()
        ->assertJsonPath('data.source', 'logistic_detail')
        ->assertJsonCount(2, 'data.logistics');

    Http::assertSent(fn ($request) => ! array_key_exists('package_id', $request->data())
        && $request->data()['lang'] === 'en');
});

it('refunds customer wallet when elim request-payment fails for insufficient balance', function () {
    $user = User::factory()->create();
    $order = makeCustomerOrder($user);
    app(WalletService::class)->adminAddFunds(
        $user,
        200,
        'Test funds',
        Admin::create([
            'name' => 'Admin2',
            'username' => 'admin2',
            'email' => 'admin2@test.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ])
    );

    Http::fake([
        'https://openapi.elim.asia/v1/purchasing/orders/ORD0000000001/request-payment' => Http::response([
            'error' => 'insufficient_balance',
            'deficit' => 50,
            'current_balance' => 65,
            'required' => 115,
        ], 400),
    ]);

    Sanctum::actingAs($user);

    $this->postJson("/api/v1/auth/orders/{$order->id}/pay")
        ->assertUnprocessable();

    expect((float) app(WalletService::class)->getBalance($user))->toBe(200.0)
        ->and($order->fresh()->payment_status)->toBe('unpaid')
        ->and(WalletTransaction::query()->where('source', WalletTransaction::SOURCE_ORDER_REFUND)->count())->toBe(1);
});
