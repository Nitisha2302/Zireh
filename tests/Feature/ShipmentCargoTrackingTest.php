<?php

use App\Livewire\Admin\Shipment\ShipmentCreatePage as AdminShipmentCreatePage;
use App\Livewire\Admin\Shipment\ShipmentDetailPage as AdminShipmentDetailPage;
use App\Livewire\Warehouse\China\ShipmentDetailPage as ChinaShipmentDetailPage;
use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Models\OrderStatus;
use App\Models\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Warehouse\ShipmentCargoTrackingCalculator;
use App\Services\Warehouse\ShipmentService;
use Carbon\Carbon;
use Database\Seeders\OrderStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(OrderStatusSeeder::class);
});

function createCargoTrackingAdmin(string $role): Admin
{
    return Admin::create([
        'name' => ucfirst(str_replace('_', ' ', $role)),
        'username' => $role.'_'.uniqid(),
        'email' => $role.'_'.uniqid().'@example.com',
        'role' => $role,
        'password' => Hash::make('password'),
        'email_verified_at' => now(),
    ]);
}

function createCargoTrackingWarehouse(): Warehouse
{
    return Warehouse::create([
        'warehouse_name' => 'Dushanbe Central',
        'warehouse_code' => 'WH-DUS-'.uniqid(),
        'contact_person' => 'Manager',
        'contact_number' => '+992900000010',
        'country' => 'Tajikistan',
        'state' => 'Dushanbe',
        'city' => 'Dushanbe',
        'address' => 'Main St 1',
        'latitude' => 38.55,
        'longitude' => 68.78,
        'status' => Warehouse::STATUS_ACTIVE,
    ]);
}

function createCargoTrackingOrder(User $user, Warehouse $warehouse, array $overrides = []): CustomerOrder
{
    return CustomerOrder::create(array_merge([
        'user_id' => $user->id,
        'warehouse_id' => $warehouse->id,
        'platform' => 'taobao',
        'elim_order_id' => 'ORD-TRK-'.random_int(100000, 999999),
        'status' => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
        'payment_status' => 'paid',
        'payment_method' => 'wallet',
        'goods_subtotal_cny' => 100,
        'shipping_fee_cny' => 10,
        'commission_amount' => 5,
        'commission_percentage' => 5,
        'customer_total_cny' => 115,
        'exchange_rate' => 1.5,
        'final_amount_tjs' => 172.5,
    ], $overrides));
}

it('calculates stage 1 and stage 2 progress and enforces manual checkpoint overrides', function () {
    $admin = createCargoTrackingAdmin(Admin::ROLE_SUPER_ADMIN);
    $calculator = app(ShipmentCargoTrackingCalculator::class);
    $service = app(ShipmentService::class);

    $departedAt = Carbon::parse('2026-12-01 00:00:00');

    $shipment = Shipment::create([
        'shipment_code' => 'SHP-TRK-001',
        'status' => OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN,
        'tracking_stage' => Shipment::STAGE_DEPARTED_CHINA,
        'china_to_border_days' => 5,
        'border_to_warehouse_days' => 6,
        'china_departed_at' => $departedAt,
        'created_by_admin_id' => $admin->id,
    ]);

    // 2.5 days into a 5-day China -> Border stage = halfway along segment 1 (25%)
    $midStage1 = $calculator->forShipment($shipment, 'en', $departedAt->copy()->addHours(60));
    expect($midStage1['progress'])->toBe(0.25)
        ->and($midStage1['progress_percent'])->toBe(25)
        ->and($midStage1['is_moving'])->toBeTrue();

    // After 7 days (past 5-day estimate) without crossing border: stops at 50% (Border)
    $cappedAtBorder = $calculator->forShipment($shipment, 'en', $departedAt->copy()->addDays(7));
    expect($cappedAtBorder['progress'])->toBe(0.5)
        ->and($cappedAtBorder['progress_percent'])->toBe(50)
        ->and($cappedAtBorder['is_moving'])->toBeFalse();

    // Manual override after 3 days: Admin sets "Arrived at Border" -> immediately 50% and stopped
    Carbon::setTestNow($departedAt->copy()->addDays(3));
    $shipment = $service->updateCargoTracking($shipment, [
        'tracking_stage' => Shipment::STAGE_ARRIVED_AT_BORDER,
        'china_to_border_days' => 5,
        'border_to_warehouse_days' => 6,
    ], $admin);

    $atBorder = $calculator->forShipment($shipment, 'en', now());
    expect($atBorder['tracking_stage'])->toBe(Shipment::STAGE_ARRIVED_AT_BORDER)
        ->and($atBorder['progress'])->toBe(0.5)
        ->and($atBorder['is_moving'])->toBeFalse()
        ->and($shipment->border_arrived_at)->not->toBeNull();

    // Admin sets "Crossed the border" -> positioned just past the border (55%)
    $crossedAt = now();
    $shipment = $service->updateCargoTracking($shipment, [
        'tracking_stage' => Shipment::STAGE_BORDER_CROSSED,
        'china_to_border_days' => 5,
        'border_to_warehouse_days' => 6,
        'border_crossed_at' => $crossedAt,
    ], $admin);

    $borderCrossed = $calculator->forShipment($shipment, 'en', $crossedAt);
    expect($borderCrossed['tracking_stage'])->toBe(Shipment::STAGE_BORDER_CROSSED)
        ->and($borderCrossed['progress'])->toBe(0.55)
        ->and($borderCrossed['progress_percent'])->toBe(55)
        ->and($borderCrossed['is_moving'])->toBeFalse()
        ->and($borderCrossed['steps'])->toHaveCount(7)
        ->and($borderCrossed['route']['polyline'])->not->toBeEmpty()
        ->and($borderCrossed['route']['truck']['lat'])->toBeFloat();

    // Admin sets "En route to Dushanbe" -> starts moving along Tajikistan corridor (0.55 -> 0.90 over 6 days)
    $enRouteAt = $crossedAt->copy()->addHours(2);
    Carbon::setTestNow($enRouteAt);
    $shipment = $service->updateCargoTracking($shipment, [
        'tracking_stage' => Shipment::STAGE_EN_ROUTE_TO_DUSHANBE,
        'china_to_border_days' => 5,
        'border_to_warehouse_days' => 6,
        'en_route_to_dushanbe_at' => $enRouteAt,
    ], $admin);

    // 3 days into 6-day Tajikistan leg => 0.55 + (0.5 * 0.35) = 0.725 (73%)
    $midStage2 = $calculator->forShipment($shipment, 'en', $enRouteAt->copy()->addDays(3));
    expect($midStage2['tracking_stage'])->toBe(Shipment::STAGE_EN_ROUTE_TO_DUSHANBE)
        ->and($midStage2['progress'])->toBe(0.725)
        ->and($midStage2['progress_percent'])->toBe(73)
        ->and($midStage2['is_moving'])->toBeTrue();

    // Admin sets "Sorting" -> sits at 95% in Dushanbe sorting hub and syncs orders to sorting_center
    Carbon::setTestNow($enRouteAt->copy()->addDays(4));
    $shipment = $service->updateCargoTracking($shipment, [
        'tracking_stage' => Shipment::STAGE_SORTING,
        'china_to_border_days' => 5,
        'border_to_warehouse_days' => 6,
    ], $admin);

    $sorting = $calculator->forShipment($shipment, 'en', now());
    expect($sorting['tracking_stage'])->toBe(Shipment::STAGE_SORTING)
        ->and($sorting['progress'])->toBe(0.95)
        ->and($sorting['progress_percent'])->toBe(95)
        ->and($sorting['is_moving'])->toBeFalse()
        ->and($shipment->status)->toBe(OrderStatus::CODE_SORTING_CENTER)
        ->and($shipment->sorting_at)->not->toBeNull()
        ->and($shipment->isStatusUpdateLocked())->toBeFalse();

    // Manual override: Admin sets "Arrived at the warehouse in Dushanbe" -> immediately 100% and locked
    Carbon::setTestNow($enRouteAt->copy()->addDays(5));
    $shipment = $service->updateCargoTracking($shipment, [
        'tracking_stage' => Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE,
        'china_to_border_days' => 5,
        'border_to_warehouse_days' => 6,
    ], $admin);

    $arrived = $calculator->forShipment($shipment, 'en', now());
    expect($arrived['progress'])->toBe(1.0)
        ->and($arrived['progress_percent'])->toBe(100)
        ->and($arrived['is_moving'])->toBeFalse()
        ->and($shipment->status)->toBe(OrderStatus::CODE_ARRIVED_IN_TAJIKISTAN)
        ->and($shipment->tajikistan_arrived_at)->not->toBeNull()
        ->and($shipment->isStatusUpdateLocked())->toBeTrue();

    Carbon::setTestNow();
});

it('shows identical shipment-level cargo tracking on every order in the same shipment via customer api', function () {
    $admin = createCargoTrackingAdmin(Admin::ROLE_SUPER_ADMIN);
    $warehouse = createCargoTrackingWarehouse();
    $customer1 = User::factory()->create();
    $customer2 = User::factory()->create();

    $order1 = createCargoTrackingOrder($customer1, $warehouse, ['platform' => 'taobao']);
    $order2 = createCargoTrackingOrder($customer2, $warehouse, ['platform' => '1688']);

    $service = app(ShipmentService::class);
    $shipment = $service->createShipment($admin, [
        'shipment_code' => 'SHP-BATCH-1000',
        'status' => OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN,
        'tracking_stage' => Shipment::STAGE_DEPARTED_CHINA,
        'china_to_border_days' => 4,
        'border_to_warehouse_days' => 6,
        'china_departed_at' => now()->subDays(2),
        'order_ids' => [$order1->id, $order2->id],
    ]);

    Sanctum::actingAs($customer1);
    $resp1 = $this->getJson("/api/v1/auth/taobao/orders/{$order1->id}")
        ->assertOk();

    Sanctum::actingAs($customer2);
    $resp2 = $this->getJson("/api/v1/auth/1688/orders/{$order2->id}")
        ->assertOk();

    $track1 = $resp1->json('data.cargo_tracking');
    $track2 = $resp2->json('data.cargo_tracking');

    expect($track1)->not->toBeNull()
        ->and($track1['shipment_code'])->toBe('SHP-BATCH-1000')
        ->and($track1['tracking_stage'])->toBe(Shipment::STAGE_DEPARTED_CHINA)
        ->and($track1['china_to_border_days'])->toBe(4)
        ->and($track1['border_to_warehouse_days'])->toBe(6)
        ->and($track1['steps'])->toHaveCount(7)
        ->and($track1['route']['polyline'])->not->toBeEmpty()
        ->and($track2['shipment_code'])->toBe($track1['shipment_code'])
        ->and($track2['progress_percent'])->toBe($track1['progress_percent'])
        ->and($track2['tracking_stage'])->toBe($track1['tracking_stage']);

    // Admin updates shipment to "Arrived at Border" -> both customer orders immediately move to border (50%)
    $service->updateCargoTracking($shipment, [
        'tracking_stage' => Shipment::STAGE_ARRIVED_AT_BORDER,
    ], $admin);

    Sanctum::actingAs($customer1);
    $this->getJson("/api/v1/auth/taobao/orders/{$order1->id}")
        ->assertOk()
        ->assertJsonPath('data.cargo_tracking.tracking_stage', Shipment::STAGE_ARRIVED_AT_BORDER)
        ->assertJsonPath('data.cargo_tracking.progress_percent', 50);

    Sanctum::actingAs($customer2);
    $this->getJson("/api/v1/auth/1688/orders/{$order2->id}")
        ->assertOk()
        ->assertJsonPath('data.cargo_tracking.tracking_stage', Shipment::STAGE_ARRIVED_AT_BORDER)
        ->assertJsonPath('data.cargo_tracking.progress_percent', 50);
});

it('allows super admin and china warehouse to manage shipment tracking settings in panel ui', function () {
    $superAdmin = createCargoTrackingAdmin(Admin::ROLE_SUPER_ADMIN);
    $chinaAdmin = createCargoTrackingAdmin(Admin::ROLE_CHINA_WAREHOUSE);
    $warehouse = createCargoTrackingWarehouse();
    $customer = User::factory()->create();
    $order = createCargoTrackingOrder($customer, $warehouse);

    $this->actingAs($superAdmin, 'admin');

    Livewire::test(AdminShipmentCreatePage::class)
        ->set('shipmentCode', 'SHP-ADMIN-UI-01')
        ->set('statusCode', OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE)
        ->set('chinaToBorderDays', 5)
        ->set('borderToWarehouseDays', 7)
        ->set('selectedOrderIds', [$order->id])
        ->call('save')
        ->assertHasNoErrors();

    $shipment = Shipment::query()->where('shipment_code', 'SHP-ADMIN-UI-01')->firstOrFail();

    Livewire::test(AdminShipmentDetailPage::class, ['shipment' => $shipment])
        ->set('chinaToBorderDays', 4)
        ->set('borderToWarehouseDays', 8)
        ->call('applyQuickTrackingStage', Shipment::STAGE_BORDER_CROSSED)
        ->assertHasNoErrors();

    $shipment->refresh();
    expect($shipment->tracking_stage)->toBe(Shipment::STAGE_BORDER_CROSSED)
        ->and($shipment->china_to_border_days)->toBe(4)
        ->and($shipment->border_to_warehouse_days)->toBe(8)
        ->and($order->fresh()->status)->toBe(OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN);

    $this->actingAs($superAdmin, 'admin')
        ->get(route('admin.shipments.index'))
        ->assertOk()
        ->assertSee('SHP-ADMIN-UI-01');

    $this->actingAs($chinaAdmin, 'admin')
        ->get(route('china.shipments.show', $shipment))
        ->assertOk()
        ->assertSee('5. En route to Dushanbe')
        ->assertSee('6. Sorting');

    Livewire::actingAs($chinaAdmin, 'admin')
        ->test(ChinaShipmentDetailPage::class, ['shipment' => $shipment])
        ->call('applyQuickTrackingStage', Shipment::STAGE_EN_ROUTE_TO_DUSHANBE)
        ->assertHasNoErrors();

    expect($shipment->fresh()->tracking_stage)->toBe(Shipment::STAGE_EN_ROUTE_TO_DUSHANBE)
        ->and($order->fresh()->status)->toBe(OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN);

    Livewire::actingAs($chinaAdmin, 'admin')
        ->test(ChinaShipmentDetailPage::class, ['shipment' => $shipment])
        ->call('applyQuickTrackingStage', Shipment::STAGE_SORTING)
        ->assertHasNoErrors();

    expect($shipment->fresh()->tracking_stage)->toBe(Shipment::STAGE_SORTING)
        ->and($order->fresh()->status)->toBe(OrderStatus::CODE_SORTING_CENTER);

    Livewire::actingAs($chinaAdmin, 'admin')
        ->test(ChinaShipmentDetailPage::class, ['shipment' => $shipment])
        ->call('applyQuickTrackingStage', Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE)
        ->assertHasNoErrors();

    expect($shipment->fresh()->tracking_stage)->toBe(Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE)
        ->and($order->fresh()->status)->toBe(OrderStatus::CODE_ARRIVED_IN_TAJIKISTAN);
});

it('updates cargo map track, truck position, and customer api when custom lat and lng are saved with transportation stage', function () {
    $superAdmin = createCargoTrackingAdmin(Admin::ROLE_SUPER_ADMIN);
    $warehouse = createCargoTrackingWarehouse();
    $customer = User::factory()->create();
    $order = createCargoTrackingOrder($customer, $warehouse, ['platform' => 'taobao']);

    $service = app(ShipmentService::class);
    $shipment = $service->createShipment($superAdmin, [
        'shipment_code' => 'SHP-STAGE-GEO-01',
        'status' => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
        'order_ids' => [$order->id],
    ]);

    $this->actingAs($superAdmin, 'admin');

    // Stage 2 with explicit Urumqi arrival coordinates updates map polyline, pins, and truck marker.
    Livewire::test(AdminShipmentDetailPage::class, ['shipment' => $shipment])
        ->set('trackingStage', Shipment::STAGE_DEPARTED_CHINA)
        ->set('currentLatitude', '43.8256')
        ->set('currentLongitude', '87.6168')
        ->set('currentLocationName', 'Urumqi Hub')
        ->call('saveCargoTracking')
        ->assertHasNoErrors()
        ->assertDispatched('cargo-tracking-updated');

    $shipment->refresh();
    expect((float) $shipment->current_latitude)->toBe(43.8256)
        ->and((float) $shipment->current_longitude)->toBe(87.6168)
        ->and($shipment->current_location_name)->toBe('Urumqi Hub')
        ->and($shipment->stageLocation(Shipment::STAGE_DEPARTED_CHINA))->toMatchArray([
            'lat' => 43.8256,
            'lng' => 87.6168,
            'name' => 'Urumqi Hub',
        ]);

    Sanctum::actingAs($customer);
    $apiResp = $this->getJson("/api/v1/auth/taobao/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('data.cargo_tracking.current_location.name', 'Urumqi Hub')
        ->assertJsonPath('data.cargo_tracking.current_location.is_custom', true)
        ->assertJsonPath('data.cargo_tracking.is_moving', false);

    $track = $apiResp->json('data.cargo_tracking');
    expect((float) $track['route']['truck']['lat'])->toBe(43.8256)
        ->and((float) $track['route']['truck']['lng'])->toBe(87.6168)
        ->and(collect($track['route']['polyline'])->contains(
            fn (array $pt): bool => abs((float) $pt['lat'] - 43.8256) < 0.0001 && abs((float) $pt['lng'] - 87.6168) < 0.0001
        ))->toBeTrue();

    // Switching stage in the dropdown to a stage without custom coords clears stale coordinate inputs,
    // while retaining Stage 2 Urumqi history on the polyline.
    $component = Livewire::test(AdminShipmentDetailPage::class, ['shipment' => $shipment])
        ->set('trackingStage', Shipment::STAGE_ARRIVED_AT_BORDER)
        ->assertSet('currentLatitude', '')
        ->assertSet('currentLongitude', '')
        ->assertSet('currentLocationName', '')
        ->set('currentLatitude', '39.7010')
        ->set('currentLongitude', '73.9280')
        ->set('currentLocationName', 'Irkeshtam Pass')
        ->call('saveCargoTracking')
        ->assertHasNoErrors();

    // Advance to Stage 5 (En route to Dushanbe) at Khorog and check admin order view shows arrival location.
    $component
        ->set('trackingStage', Shipment::STAGE_EN_ROUTE_TO_DUSHANBE)
        ->assertSet('currentLatitude', '')
        ->set('currentLatitude', '37.4897')
        ->set('currentLongitude', '71.5530')
        ->set('currentLocationName', 'Khorog Transit')
        ->call('saveCargoTracking')
        ->assertHasNoErrors();

    $payloadAfterKhorog = $shipment->fresh()->toCargoTrackingArray('en');
    expect((float) $payloadAfterKhorog['route']['truck']['lat'])->toBe(37.4897)
        ->and((float) $payloadAfterKhorog['route']['truck']['lng'])->toBe(71.5530)
        ->and(collect($payloadAfterKhorog['route']['pins'])->pluck('label')->all())
        ->toContain('Urumqi Hub', 'Irkeshtam Pass', 'Khorog Transit');

    $this->actingAs($superAdmin, 'admin')
        ->get(route('admin.orders.show', $order))
        ->assertOk()
        ->assertSee('Khorog Transit')
        ->assertSee('https://www.openstreetmap.org/?mlat=37.4897000&mlon=71.5530000#map=15/37.4897000/71.5530000');

    // Selecting Stage 2 again reloads Urumqi coordinates automatically.
    Livewire::test(AdminShipmentDetailPage::class, ['shipment' => $shipment->fresh()])
        ->set('trackingStage', Shipment::STAGE_DEPARTED_CHINA)
        ->assertSet('currentLatitude', '43.8256')
        ->assertSet('currentLongitude', '87.6168')
        ->assertSet('currentLocationName', 'Urumqi Hub');
});

it('validates partial or out of range cargo stage coordinates', function () {
    $superAdmin = createCargoTrackingAdmin(Admin::ROLE_SUPER_ADMIN);
    $warehouse = createCargoTrackingWarehouse();
    $order = createCargoTrackingOrder(User::factory()->create(), $warehouse);
    $shipment = app(ShipmentService::class)->createShipment($superAdmin, [
        'shipment_code' => 'SHP-STAGE-GEO-ERR',
        'status' => OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN,
        'order_ids' => [$order->id],
    ]);

    $this->actingAs($superAdmin, 'admin');

    Livewire::test(AdminShipmentDetailPage::class, ['shipment' => $shipment])
        ->set('trackingStage', Shipment::STAGE_DEPARTED_CHINA)
        ->set('currentLatitude', '43.8256')
        ->set('currentLongitude', '')
        ->call('saveCargoTracking')
        ->assertHasErrors(['current_longitude']);

    Livewire::test(AdminShipmentDetailPage::class, ['shipment' => $shipment])
        ->set('trackingStage', Shipment::STAGE_DEPARTED_CHINA)
        ->set('currentLatitude', '120.5')
        ->set('currentLongitude', '87.6168')
        ->call('saveCargoTracking')
        ->assertHasErrors(['current_latitude']);
});
