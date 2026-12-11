<?php

use App\Livewire\Admin\Settings\CashbackSettingsPage;
use App\Livewire\Admin\Wallet\WalletTransactionListPage;
use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Models\OrderStatus;
use App\Models\Setting;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Models\UserWallet;
use App\Models\WalletTransaction;
use App\Models\Warehouse;
use App\Services\Order\OrderPickupService;
use App\Services\Wallet\DeliveryCashbackService;
use Database\Seeders\OrderStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(OrderStatusSeeder::class);
});

function createCashbackOrderFixture(array $orderOverrides = [], float $walletBalance = 200.00): array
{
    $warehouse = Warehouse::create([
        'warehouse_name' => 'Dushanbe Central',
        'warehouse_code' => 'DUS-CB-'.Str::upper(Str::random(4)),
        'contact_person' => 'Manager',
        'contact_number' => '+992900000111',
        'country' => 'Tajikistan',
        'state' => 'Dushanbe',
        'city' => 'Dushanbe',
        'address' => 'Rudaki Ave 10',
        'latitude' => 38.5598,
        'longitude' => 68.7870,
        'status' => Warehouse::STATUS_ACTIVE,
    ]);

    $method = ShippingMethod::create([
        'name' => 'Cargo Standard',
        'code' => 'cargo-cb-'.Str::lower(Str::random(4)),
        'volumetric_divisor' => 5000,
        'minimum_charge' => 10,
        'is_active' => true,
    ]);

    $user = User::factory()->create(['warehouse_id' => $warehouse->id]);

    $wallet = UserWallet::create([
        'user_id' => $user->id,
        'balance' => $walletBalance,
        'currency' => UserWallet::CURRENCY_TJS,
    ]);

    $order = CustomerOrder::create(array_merge([
        'user_id' => $user->id,
        'warehouse_id' => $warehouse->id,
        'shipping_method_id' => $method->id,
        'platform' => 'taobao',
        'elim_order_id' => 'ORD-CB-'.Str::upper(Str::random(6)),
        'status' => OrderStatus::CODE_READY_FOR_PICKUP,
        'payment_status' => CustomerOrder::PAYMENT_STATUS_PAID,
        'payment_method' => CustomerOrder::PAYMENT_METHOD_WALLET,
        'goods_subtotal_cny' => 100,
        'shipping_fee_cny' => 10,
        'commission_amount' => 5,
        'commission_percentage' => 5,
        'customer_total_cny' => 115,
        'customer_total_tjs' => 115,
        'cargo_shipping_fee_tjs' => 100.00,
        'pickup_shipping_fee_tjs' => 100.00,
        'pickup_shipping_weight_fee_tjs' => 100.00,
        'pickup_shipping_calculation_method' => CustomerOrder::PICKUP_CALCULATION_WEIGHT,
        'pickup_payment_status' => CustomerOrder::PICKUP_PAYMENT_STATUS_PENDING,
        'pickup_token' => 'PKP-'.Str::upper(Str::random(10)),
        'pickup_confirmed_at' => now(),
        'receiver_address' => ['name' => 'China WH'],
        'warehouse_snapshot' => ['warehouse_name' => $warehouse->warehouse_name],
    ], $orderOverrides));

    return compact('warehouse', 'method', 'user', 'wallet', 'order');
}

it('credits 1 percent cashback (1 TJS per 100 TJS) when paying delivery via wallet', function () {
    ['user' => $user, 'order' => $order] = createCashbackOrderFixture([], 200.00);

    Sanctum::actingAs($user);

    $response = $this->postJson("/api/v1/auth/orders/{$order->id}/pickup/pay", [
        'payment_method' => CustomerOrder::PAYMENT_METHOD_WALLET,
    ]);

    $response->assertOk()
        ->assertJsonPath('data.pickup.payment_status', CustomerOrder::PICKUP_PAYMENT_STATUS_PAID)
        ->assertJsonPath('data.cashback.awarded', true)
        ->assertJsonPath('data.cashback.percentage', 1)
        ->assertJsonPath('data.cashback.awarded_amount_tjs', 1)
        ->assertJsonPath('data.pickup.cashback.awarded_amount_tjs', 1);

    $order->refresh();
    expect((float) $order->cashback_percentage)->toBe(1.0)
        ->and((float) $order->cashback_amount_tjs)->toBe(1.0)
        ->and($order->cashback_awarded_at)->not->toBeNull()
        ->and($order->cashback_wallet_transaction_id)->not->toBeNull();

    // Started with 200.00 TJS, paid 100.00 TJS, received +1.00 TJS cashback => 101.00 TJS
    expect((float) $user->wallet()->first()->balance)->toBe(101.00);

    $cashbackTx = WalletTransaction::query()->findOrFail($order->cashback_wallet_transaction_id);
    expect($cashbackTx->type)->toBe(WalletTransaction::TYPE_CREDIT)
        ->and($cashbackTx->source)->toBe(WalletTransaction::SOURCE_DELIVERY_CASHBACK)
        ->and((float) $cashbackTx->amount)->toBe(1.00)
        ->and((float) $cashbackTx->balance_before)->toBe(100.00)
        ->and((float) $cashbackTx->balance_after)->toBe(101.00);

    $this->getJson('/api/v1/auth/wallet')
        ->assertOk()
        ->assertJsonPath('data.balance', 101)
        ->assertJsonPath('data.total_cashback_earned', 1);
});

it('credits delivery cashback when paying delivery online', function () {
    ['user' => $user, 'order' => $order] = createCashbackOrderFixture([], 50.00);

    Sanctum::actingAs($user);

    $this->postJson("/api/v1/auth/orders/{$order->id}/pickup/pay", [
        'payment_method' => CustomerOrder::PAYMENT_METHOD_ONLINE,
    ])
        ->assertOk()
        ->assertJsonPath('data.cashback.awarded', true)
        ->assertJsonPath('data.cashback.awarded_amount_tjs', 1);

    // Online payment doesn't deduct wallet balance, so 50.00 + 1.00 cashback = 51.00
    expect((float) $user->wallet()->first()->balance)->toBe(51.00);
});

it('credits delivery cashback when warehouse staff marks cash payment received', function () {
    ['warehouse' => $warehouse, 'user' => $user, 'order' => $order] = createCashbackOrderFixture([], 15.00);

    $staff = Admin::create([
        'name' => 'TJ Cashier',
        'username' => 'tj_cashier',
        'email' => 'tj_cashier@example.com',
        'role' => Admin::ROLE_TAJIKISTAN_WAREHOUSE,
        'warehouse_id' => $warehouse->id,
        'password' => Hash::make('password'),
        'email_verified_at' => now(),
    ]);

    app(OrderPickupService::class)->markPaymentReceived($order, $staff);

    $order->refresh();
    expect($order->pickup_payment_status)->toBe(CustomerOrder::PICKUP_PAYMENT_STATUS_PAID)
        ->and($order->pickup_payment_method)->toBe('cash')
        ->and((float) $order->cashback_amount_tjs)->toBe(1.00)
        ->and((float) $user->wallet()->first()->balance)->toBe(16.00);
});

it('respects cashback settings toggles, min threshold, max cap, and cash toggle', function () {
    Setting::setValue(DeliveryCashbackService::SETTING_ENABLED, '0');
    ['order' => $disabledOrder, 'user' => $disabledUser] = createCashbackOrderFixture([], 200.00);
    Sanctum::actingAs($disabledUser);
    $this->postJson("/api/v1/auth/orders/{$disabledOrder->id}/pickup/pay", [
        'payment_method' => CustomerOrder::PAYMENT_METHOD_WALLET,
    ])->assertOk()->assertJsonPath('data.cashback.awarded', false);
    expect((float) $disabledUser->wallet()->first()->balance)->toBe(100.00);

    // Enable with 5% rate, min 50 TJS, max 3 TJS cap, cash disabled
    Setting::setValue(DeliveryCashbackService::SETTING_ENABLED, '1');
    Setting::setValue(DeliveryCashbackService::SETTING_PERCENTAGE, '5.00');
    Setting::setValue(DeliveryCashbackService::SETTING_MIN_DELIVERY_TJS, '50.00');
    Setting::setValue(DeliveryCashbackService::SETTING_MAX_PER_ORDER_TJS, '3.00');
    Setting::setValue(DeliveryCashbackService::SETTING_APPLY_ON_CASH, '0');

    // Below minimum (40 TJS < 50 TJS) => no cashback
    ['order' => $smallOrder, 'user' => $smallUser] = createCashbackOrderFixture([
        'pickup_shipping_fee_tjs' => 40.00,
    ], 100.00);
    Sanctum::actingAs($smallUser);
    $this->postJson("/api/v1/auth/orders/{$smallOrder->id}/pickup/pay", [
        'payment_method' => CustomerOrder::PAYMENT_METHOD_WALLET,
    ])->assertOk()->assertJsonPath('data.cashback.awarded', false);
    expect((float) $smallUser->wallet()->first()->balance)->toBe(60.00);

    // Capped (100 TJS * 5% = 5.00 TJS -> capped at 3.00 TJS)
    ['order' => $cappedOrder, 'user' => $cappedUser] = createCashbackOrderFixture([
        'pickup_shipping_fee_tjs' => 100.00,
    ], 200.00);
    Sanctum::actingAs($cappedUser);
    $this->postJson("/api/v1/auth/orders/{$cappedOrder->id}/pickup/pay", [
        'payment_method' => CustomerOrder::PAYMENT_METHOD_WALLET,
    ])->assertOk()
        ->assertJsonPath('data.cashback.awarded', true)
        ->assertJsonPath('data.cashback.awarded_amount_tjs', 3);
    expect((float) $cappedUser->wallet()->first()->balance)->toBe(103.00);

    // Cash payment skipped when apply_on_cash = false
    ['warehouse' => $warehouse, 'order' => $cashOrder, 'user' => $cashUser] = createCashbackOrderFixture([], 20.00);
    $staff = Admin::create([
        'name' => 'TJ Staff 2',
        'username' => 'tj_staff_2',
        'email' => 'tj_staff_2@example.com',
        'role' => Admin::ROLE_TAJIKISTAN_WAREHOUSE,
        'warehouse_id' => $warehouse->id,
        'password' => Hash::make('password'),
        'email_verified_at' => now(),
    ]);
    app(OrderPickupService::class)->markPaymentReceived($cashOrder, $staff);
    expect((float) $cashUser->wallet()->first()->balance)->toBe(20.00)
        ->and($cashOrder->fresh()->hasReceivedCashback())->toBeFalse();
});

it('awards cashback idempotently once per order and exposes preview on pickup & order detail', function () {
    ['user' => $user, 'order' => $order] = createCashbackOrderFixture([], 200.00);

    Sanctum::actingAs($user);

    $this->getJson("/api/v1/auth/orders/{$order->id}/pickup")
        ->assertOk()
        ->assertJsonPath('data.cashback.enabled', true)
        ->assertJsonPath('data.cashback.percentage', 1)
        ->assertJsonPath('data.cashback.estimated_amount_tjs', 1)
        ->assertJsonPath('data.cashback.awarded', false);

    $service = app(DeliveryCashbackService::class);
    $firstTx = $service->awardForDeliveryPayment($order, 100.00, 'wallet');
    $secondTx = $service->awardForDeliveryPayment($order, 100.00, 'wallet');

    expect($firstTx)->not->toBeNull()
        ->and($secondTx)->toBeNull()
        ->and(WalletTransaction::query()
            ->where('reference_id', $order->id)
            ->where('source', WalletTransaction::SOURCE_DELIVERY_CASHBACK)
            ->count())->toBe(1);

    $this->getJson("/api/v1/auth/taobao/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('data.cashback.awarded', true)
        ->assertJsonPath('data.cashback.awarded_amount_tjs', 1);
});

it('allows super admin to manage cashback settings and filter cashback wallet transactions', function () {
    $superAdmin = Admin::create([
        'name' => 'Super Admin',
        'username' => 'super_cb',
        'email' => 'super_cb@example.com',
        'role' => Admin::ROLE_SUPER_ADMIN,
        'password' => Hash::make('password'),
        'email_verified_at' => now(),
    ]);

    Livewire::actingAs($superAdmin, 'admin')
        ->test(CashbackSettingsPage::class)
        ->set('cashback_enabled', true)
        ->set('cashback_percentage', '2.5')
        ->set('cashback_min_delivery_tjs', '10')
        ->set('cashback_max_per_order_tjs', '50')
        ->set('cashback_apply_on_cash', false)
        ->call('save')
        ->assertHasNoErrors();

    $settings = app(DeliveryCashbackService::class)->settings();
    expect($settings['enabled'])->toBeTrue()
        ->and($settings['percentage'])->toBe(2.5)
        ->and($settings['min_delivery_tjs'])->toBe(10.0)
        ->and($settings['max_per_order_tjs'])->toBe(50.0)
        ->and($settings['apply_on_cash'])->toBeFalse();

    ['user' => $user, 'order' => $order] = createCashbackOrderFixture([], 200.00);
    app(DeliveryCashbackService::class)->awardForDeliveryPayment($order, 100.00, 'wallet');

    Livewire::actingAs($superAdmin, 'admin')
        ->test(WalletTransactionListPage::class)
        ->set('sourceFilter', WalletTransaction::SOURCE_DELIVERY_CASHBACK)
        ->assertSee('Delivery cashback (2.50%) for order #'.$order->id);
});
