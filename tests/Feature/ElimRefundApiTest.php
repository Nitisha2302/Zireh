<?php

use App\Models\CustomerOrder;
use App\Models\CustomerOrderRefund;
use App\Models\OrderStatus;
use App\Models\User;
use App\Support\Elim\ElimApiConfig;
use Database\Seeders\OrderStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(OrderStatusSeeder::class);
    config([
        'services.elim.base_url' => 'https://openapi.elim.asia',
        'services.elim.api_key' => null,
        'services.elim.demo_mode' => false,
    ]);
    Cache::forget(ElimApiConfig::CACHE_KEY);
    Cache::put('elim:auth:access_token', 'test-elim-token', 3600);
    Http::preventStrayRequests();
});

function makeRefundOrder(User $user, array $overrides = []): CustomerOrder
{
    return CustomerOrder::create(array_merge([
        'user_id' => $user->id,
        'platform' => '1688',
        'elim_order_id' => 'ORD0000000555',
        'status' => OrderStatus::CODE_PAID,
        'payment_status' => 'paid',
        'goods_subtotal_cny' => 100,
        'shipping_fee_cny' => 10,
        'commission_amount' => 3,
        'customer_total_cny' => 113,
        'customer_total_tjs' => 180,
        'final_amount_tjs' => 180,
        'receiver_address' => ['name' => 'WH'],
    ], $overrides));
}

it('fetches refund options with the order ORD id injected and lang passed through', function () {
    $user = User::factory()->create();
    $order = makeRefundOrder($user);

    Http::fake([
        'https://openapi.elim.asia/v1/refunds/options*' => Http::response([
            'data' => ['refund_types' => ['refund_only', 'return_and_refund'], 'reasons' => [['id' => 1, 'name' => 'Damaged']]],
        ], 200),
    ]);

    Sanctum::actingAs($user);

    $this->getJson("/api/v1/auth/orders/{$order->id}/refunds/options?lang=ru&line_item_id=L1&order_id=ORD_HACK")
        ->assertOk()
        ->assertJsonPath('data.refund_types.0', 'refund_only');

    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://openapi.elim.asia/v1/refunds/options')
        && $request->data()['order_id'] === 'ORD0000000555'
        && $request->data()['lang'] === 'ru'
        && $request->data()['line_item_id'] === 'L1');
});

it('rejects an unsupported refund options language', function () {
    $user = User::factory()->create();
    $order = makeRefundOrder($user);
    Http::fake();
    Sanctum::actingAs($user);

    $this->getJson("/api/v1/auth/orders/{$order->id}/refunds/options?lang=xx")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lang']);

    Http::assertNothingSent();
});

it('uploads refund evidence as multipart with order_id and file', function () {
    $user = User::factory()->create();
    $order = makeRefundOrder($user);

    Http::fake([
        'https://openapi.elim.asia/v1/refunds/evidence' => Http::response([
            'url' => 'https://cdn.elim.asia/evidence/abc.jpg',
        ], 201),
    ]);

    Sanctum::actingAs($user);

    $this->post("/api/v1/auth/orders/{$order->id}/refunds/evidence", [
        'file' => UploadedFile::fake()->image('damage.jpg'),
    ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.url', 'https://cdn.elim.asia/evidence/abc.jpg');

    Http::assertSent(function ($request) {
        if ($request->url() !== 'https://openapi.elim.asia/v1/refunds/evidence') {
            return false;
        }

        $parts = collect($request->data())->keyBy('name');

        return $request->isMultipart()
            && ($parts['order_id']['contents'] ?? null) === 'ORD0000000555'
            && isset($parts['file']);
    });
});

it('creates a refund, stores the elim refund id and never lets the app override order_id', function () {
    $user = User::factory()->create();
    $order = makeRefundOrder($user);

    Http::fake([
        'https://openapi.elim.asia/v1/refunds' => Http::response([
            'id' => 'RF0000000001',
            'status' => 'pending',
            'order_id' => 'ORD0000000555',
        ], 201),
    ]);

    Sanctum::actingAs($user);

    $this->postJson("/api/v1/auth/orders/{$order->id}/refunds", [
        'order_id' => 'ORD_SOMEONE_ELSE',
        'line_item_id' => 'L1',
        'refund_type' => 'refund_only',
        'reason' => 'Damaged',
        'image_urls' => ['https://cdn.elim.asia/evidence/abc.jpg'],
    ])
        ->assertCreated()
        ->assertJsonPath('data.elim_refund_id', 'RF0000000001')
        ->assertJsonPath('data.status', 'pending');

    Http::assertSent(fn ($request) => $request->url() === 'https://openapi.elim.asia/v1/refunds'
        && $request['order_id'] === 'ORD0000000555'
        && $request['line_item_id'] === 'L1'
        && $request['refund_type'] === 'refund_only'
        && $request['image_urls'] === ['https://cdn.elim.asia/evidence/abc.jpg']);

    expect(CustomerOrderRefund::query()->where('elim_refund_id', 'RF0000000001')->where('user_id', $user->id)->exists())->toBeTrue();
});

it('maps elim 409 and 422 refund errors to friendly messages', function () {
    $user = User::factory()->create();
    $order = makeRefundOrder($user);
    Sanctum::actingAs($user);

    Http::fake([
        'https://openapi.elim.asia/v1/refunds' => Http::sequence()
            ->push(['message' => 'Refund already open or unconfirmed'], 409)
            ->push(['statusCode' => 422], 422),
    ]);

    $this->postJson("/api/v1/auth/orders/{$order->id}/refunds", ['line_item_id' => 'L1'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.refund.0', __('api.refund_already_open'));

    $this->postJson("/api/v1/auth/orders/{$order->id}/refunds", ['line_item_id' => 'L1'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.refund.0', __('api.refund_not_allowed'));

    expect(CustomerOrderRefund::query()->count())->toBe(0);
});

it('shows, cancels, fetches return options and declares a return shipment for an owned refund', function () {
    $user = User::factory()->create();
    $order = makeRefundOrder($user);
    $refund = CustomerOrderRefund::create([
        'customer_order_id' => $order->id,
        'user_id' => $user->id,
        'elim_refund_id' => 'RF0000000002',
        'status' => 'pending',
    ]);

    Http::fake([
        'https://openapi.elim.asia/v1/refunds/RF0000000002/cancel' => Http::response(['id' => 'RF0000000002', 'status' => 'cancelled'], 201),
        'https://openapi.elim.asia/v1/refunds/RF0000000002/return-options' => Http::response([
            'address' => 'Seller warehouse, Yiwu',
            'carriers' => [['code' => 'SF', 'name' => 'SF Express']],
        ], 200),
        'https://openapi.elim.asia/v1/refunds/RF0000000002/return-shipment' => Http::response(['id' => 'RF0000000002', 'status' => 'return_shipped'], 201),
        'https://openapi.elim.asia/v1/refunds/RF0000000002' => Http::response(['id' => 'RF0000000002', 'status' => 'approved'], 200),
    ]);

    Sanctum::actingAs($user);

    $this->getJson("/api/v1/auth/refunds/{$refund->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    $this->getJson("/api/v1/auth/refunds/{$refund->id}/return-options")
        ->assertOk()
        ->assertJsonPath('data.carriers.0.code', 'SF');

    $this->postJson("/api/v1/auth/refunds/{$refund->id}/return-shipment", [
        'carrier_code' => 'SF',
        'tracking_number' => 'SF123456789',
    ])->assertOk()
        ->assertJsonPath('data.status', 'return_shipped');

    Http::assertSent(fn ($request) => $request->url() === 'https://openapi.elim.asia/v1/refunds/RF0000000002/return-shipment'
        && $request['tracking_number'] === 'SF123456789');

    $this->postJson("/api/v1/auth/refunds/{$refund->id}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $this->getJson("/api/v1/auth/orders/{$order->id}/refunds")
        ->assertOk()
        ->assertJsonCount(1, 'data.refunds');
});

it('maps a 409 on refund cancel to the cannot-cancel message', function () {
    $user = User::factory()->create();
    $order = makeRefundOrder($user);
    $refund = CustomerOrderRefund::create([
        'customer_order_id' => $order->id,
        'user_id' => $user->id,
        'elim_refund_id' => 'RF0000000003',
    ]);

    Http::fake([
        'https://openapi.elim.asia/v1/refunds/RF0000000003/cancel' => Http::response(['message' => 'Refund can no longer be cancelled'], 409),
    ]);

    Sanctum::actingAs($user);

    $this->postJson("/api/v1/auth/refunds/{$refund->id}/cancel")
        ->assertUnprocessable()
        ->assertJsonPath('errors.refund.0', __('api.refund_cannot_cancel'));
});

it('blocks access to another customer order or refund without calling elim', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $order = makeRefundOrder($owner);
    $refund = CustomerOrderRefund::create([
        'customer_order_id' => $order->id,
        'user_id' => $owner->id,
        'elim_refund_id' => 'RF0000000004',
    ]);

    Http::fake();
    Sanctum::actingAs($intruder);

    $this->getJson("/api/v1/auth/orders/{$order->id}/refunds/options")->assertUnprocessable();
    $this->postJson("/api/v1/auth/orders/{$order->id}/refunds", ['line_item_id' => 'L1'])->assertUnprocessable();
    $this->getJson("/api/v1/auth/orders/{$order->id}/refunds")->assertUnprocessable();
    $this->getJson("/api/v1/auth/refunds/{$refund->id}")->assertUnprocessable();
    $this->postJson("/api/v1/auth/refunds/{$refund->id}/cancel")->assertUnprocessable();

    Http::assertNothingSent();
});

it('rejects refunds for jd and demo orders', function () {
    $user = User::factory()->create();
    $jdOrder = makeRefundOrder($user, ['platform' => 'jd', 'elim_order_id' => null]);
    $demoOrder = makeRefundOrder($user, ['is_demo_order' => true, 'elim_order_id' => 'ORD_DEMO']);

    Http::fake();
    Sanctum::actingAs($user);

    $this->postJson("/api/v1/auth/orders/{$jdOrder->id}/refunds", ['line_item_id' => 'L1'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.refund.0', __('api.refund_order_not_eligible'));

    $this->getJson("/api/v1/auth/orders/{$demoOrder->id}/refunds/options")
        ->assertUnprocessable()
        ->assertJsonPath('errors.refund.0', __('api.refund_order_not_eligible'));

    Http::assertNothingSent();
});
