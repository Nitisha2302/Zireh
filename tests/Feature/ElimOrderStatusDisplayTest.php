<?php

use App\Models\CustomerOrder;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Elim\ElimWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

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
