<?php

use App\Livewire\Admin\Order\OrderDetailPage;
use App\Livewire\Admin\Order\OrderListPage;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderItem;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Elim\ElimWebhookService;
use App\Services\Order\OrderProfitAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('displays actual Elim status from webhook before China warehouse and hands over to Cargo workflow at China warehouse', function () {
    OrderStatus::query()->updateOrCreate(
        ['code' => OrderStatus::CODE_PAID],
        ['name' => ['en' => 'Order Created'], 'color' => 'primary', 'is_system' => true, 'is_active' => true, 'sort_order' => 1]
    );
    OrderStatus::query()->updateOrCreate(
        ['code' => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE],
        ['name' => ['en' => 'Received at China Warehouse'], 'color' => 'info', 'is_system' => true, 'is_active' => true, 'sort_order' => 2]
    );
    OrderStatus::query()->updateOrCreate(
        ['code' => OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN],
        ['name' => ['en' => 'In Transit'], 'color' => 'warning', 'is_system' => true, 'is_active' => true, 'sort_order' => 3]
    );

    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $order = CustomerOrder::query()->create([
        'user_id' => $user->id,
        'platform' => '1688',
        'elim_order_id' => 'ORD-ELIM-STATUS-1',
        'elim_status' => 'pending_payment',
        'status' => OrderStatus::CODE_PAID,
        'payment_status' => CustomerOrder::PAYMENT_STATUS_REQUESTED,
        'final_amount_tjs' => 100.0,
        'is_demo_order' => false,
    ]);

    // 1. Before China warehouse: shows actual Elim status (`pending_payment`).
    $this->getJson("/api/v1/auth/1688/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('data.status', OrderStatus::CODE_PAID)
        ->assertJsonPath('data.elim_status', 'pending_payment')
        ->assertJsonPath('data.status_source', 'elim')
        ->assertJsonPath('data.status_label', 'Pending Payment');

    // 2. Elim webhook updates status to `shipped` (moving inside China).
    $webhookService = app(ElimWebhookService::class);
    $webhookService->handleWebhook([
        'event' => 'order.updated',
        'data' => [
            'id' => 'ORD-ELIM-STATUS-1',
            'status' => 'shipped',
            'payment_status' => 'paid',
            'updated_at' => now()->addMinute()->toIso8601String(),
        ],
    ]);

    $this->getJson("/api/v1/auth/1688/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('data.status', OrderStatus::CODE_PAID)
        ->assertJsonPath('data.elim_status', 'shipped')
        ->assertJsonPath('data.status_source', 'elim')
        ->assertJsonPath('data.status_label', 'Shipped by Seller');

    // 3. Elim webhook reports `completed` -> reaches China warehouse, hands over to Cargo workflow.
    $webhookService->handleWebhook([
        'event' => 'order.updated',
        'data' => [
            'id' => 'ORD-ELIM-STATUS-1',
            'status' => 'completed',
            'payment_status' => 'paid',
            'updated_at' => now()->addMinutes(2)->toIso8601String(),
        ],
    ]);

    $this->getJson("/api/v1/auth/1688/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('data.status', OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE)
        ->assertJsonPath('data.elim_status', 'completed')
        ->assertJsonPath('data.status_source', 'cargo')
        ->assertJsonPath('data.status_label', 'Received at China Warehouse');

    // 4. Cargo workflow advances to In Transit -> subsequent Elim webhooks do not revert it.
    $order->refresh()->update(['status' => OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN]);

    $webhookService->handleWebhook([
        'event' => 'order.updated',
        'data' => [
            'id' => 'ORD-ELIM-STATUS-1',
            'status' => 'completed',
            'payment_status' => 'paid',
            'updated_at' => now()->addMinutes(3)->toIso8601String(),
        ],
    ]);

    $this->getJson("/api/v1/auth/1688/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('data.status', OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN)
        ->assertJsonPath('data.status_source', 'cargo')
        ->assertJsonPath('data.status_label', 'In Transit');
});

it('calculates exact Elim cost vs customer wallet deduction and profit and renders Admin OrderDetailPage', function () {
    $user = User::factory()->create();
    $order = CustomerOrder::query()->create([
        'user_id' => $user->id,
        'platform' => '1688',
        'elim_order_id' => 'ORD-PROFIT-1',
        'elim_status' => 'shipped',
        'status' => OrderStatus::CODE_PAID,
        'payment_status' => CustomerOrder::PAYMENT_STATUS_PAID,
        'payment_method' => CustomerOrder::PAYMENT_METHOD_WALLET,
        'goods_subtotal_cny' => 10.0,
        'shipping_fee_cny' => 3.0,
        'elim_service_fee_cny' => 2.0,
        'exchange_rate' => 1.5,
        'final_amount_tjs' => 27.5, // Items 20.0 TJS + Shipping 4.5 TJS + Service 3.0 TJS
        'customer_total_tjs' => 27.5,
        'elim_detail_snapshot' => [
            'data' => [
                'id' => 'ORD-PROFIT-1',
                'platform_order_id' => '1688-EXT-999',
                'status' => 'shipped',
                'payment_status' => 'paid',
                'tracking_numbers' => ['SF987654321'],
            ],
        ],
    ]);

    $item = CustomerOrderItem::query()->create([
        'customer_order_id' => $order->id,
        'product_id' => '954712274438',
        'quantity' => 1,
        'unit_price' => 10.0,
        'line_subtotal' => 10.0,
        'final_amount_tjs' => 20.0,
        'product_snapshot' => [
            'title' => 'Sample Product',
            'images' => ['//cbu01.alicdn.com/img/sample.jpg'],
        ],
    ]);

    expect($item->resolvedImageUrl($order))->toBe('https://cbu01.alicdn.com/img/sample.jpg')
        ->and($order->primaryItemImageUrl())->toBe('https://cbu01.alicdn.com/img/sample.jpg');

    $profit = app(OrderProfitAnalytics::class)->forOrder($order);

    expect($profit['elim_total_cny'])->toBe(15.0)
        ->and($profit['elim_total_tjs'])->toBe(22.5)
        ->and($profit['revenue_tjs'])->toBe(27.5)
        ->and($profit['profit_tjs'])->toBe(5.0)
        ->and($profit['user_shipping_tjs'])->toBe(4.5)
        ->and($profit['user_service_fee_tjs'])->toBe(3.0);

    Livewire::test(OrderDetailPage::class, ['order' => $order])
        ->assertOk()
        ->assertSee('Deducted from User')
        ->assertSee('Payment to Elim (Our Cost)')
        ->assertSee('Net Profit')
        ->assertSee('Marketplace order total')
        ->assertSee('1688-EXT-999')
        ->assertSee('https://cbu01.alicdn.com/img/sample.jpg')
        ->assertSee('no-referrer');

    Livewire::test(OrderListPage::class)
        ->assertOk()
        ->assertSee('Sample Product')
        ->assertSee('https://cbu01.alicdn.com/img/sample.jpg');
});
