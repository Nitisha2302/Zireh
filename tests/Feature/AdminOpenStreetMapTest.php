<?php

use App\Models\Admin;
use App\Models\ChinaWarehouse;
use App\Models\CustomerOrder;
use App\Models\OrderStatus;
use App\Models\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Auth\PanelAuth;
use Database\Seeders\OrderStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(OrderStatusSeeder::class);
});

function makeOsmTestSuperAdmin(): Admin
{
    $token = str_replace('.', '', uniqid('osm_', true));

    return Admin::create([
        'name' => 'OSM Super Admin',
        'username' => $token,
        'email' => $token.'@example.com',
        'role' => Admin::ROLE_SUPER_ADMIN,
        'is_active' => true,
        'password' => Hash::make('password'),
        'email_verified_at' => now(),
    ]);
}

it('uses openstreetmap tiles and search on warehouse management pages', function () {
    $admin = makeOsmTestSuperAdmin();
    $warehouse = Warehouse::create([
        'warehouse_name' => 'Dushanbe Central OSM',
        'warehouse_code' => 'DUS-OSM-01',
        'contact_person' => 'Manager',
        'contact_number' => '+992900001234',
        'country' => 'Tajikistan',
        'state' => 'Dushanbe',
        'city' => 'Dushanbe',
        'address' => 'Rudaki Ave 10',
        'latitude' => 38.5598,
        'longitude' => 68.7870,
        'status' => Warehouse::STATUS_ACTIVE,
    ]);

    $osmLink = 'https://www.openstreetmap.org/?mlat=38.5598000&mlon=68.7870000#map=15/38.5598000/68.7870000';

    $this->actingAs($admin, PanelAuth::GUARD_ADMIN)
        ->get(route('admin.warehouses.create'))
        ->assertOk()
        ->assertSee('https://tile.openstreetmap.org/{z}/{x}/{y}.png', false)
        ->assertSee('nominatim.openstreetmap.org/search', false)
        ->assertSee(__('admin.search_location_placeholder'))
        ->assertDontSee('basemaps.cartocdn.com', false);

    $this->get(route('admin.warehouses.index'))
        ->assertOk()
        ->assertSee('https://tile.openstreetmap.org/{z}/{x}/{y}.png', false)
        ->assertSee($osmLink)
        ->assertDontSee('basemaps.cartocdn.com', false);

    $this->get(route('admin.warehouses.show', $warehouse))
        ->assertOk()
        ->assertSee('https://tile.openstreetmap.org/{z}/{x}/{y}.png', false)
        ->assertSee($osmLink)
        ->assertSee(__('admin.view_on_openstreetmap'))
        ->assertDontSee('basemaps.cartocdn.com', false);
});

it('uses openstreetmap tiles and links on china warehouse settings', function () {
    $admin = makeOsmTestSuperAdmin();
    ChinaWarehouse::create([
        'label' => 'Yiwu Main',
        'name' => 'Zireh China',
        'phone' => '13800138000',
        'mobile' => '13800138000',
        'province' => 'Zhejiang',
        'city' => 'Jinhua',
        'area' => 'Yiwu',
        'address' => 'Choucheng Rd 10',
        'latitude' => 29.3069,
        'longitude' => 120.0750,
        'is_default' => true,
        'is_active' => true,
    ]);

    $osmLink = 'https://www.openstreetmap.org/?mlat=29.3069000&mlon=120.0750000#map=15/29.3069000/120.0750000';

    $this->actingAs($admin, PanelAuth::GUARD_ADMIN)
        ->get(route('admin.settings.elim-warehouse'))
        ->assertOk()
        ->assertSee('https://tile.openstreetmap.org/{z}/{x}/{y}.png', false)
        ->assertSee($osmLink)
        ->assertDontSee('basemaps.cartocdn.com', false);
});

it('uses openstreetmap tiles on order detail and shipment detail cargo route maps', function () {
    $admin = makeOsmTestSuperAdmin();
    $warehouse = Warehouse::create([
        'warehouse_name' => 'Khujand OSM',
        'warehouse_code' => 'KHU-OSM-01',
        'contact_person' => 'Manager',
        'contact_number' => '+992900005678',
        'country' => 'Tajikistan',
        'state' => 'Sughd',
        'city' => 'Khujand',
        'address' => 'Somoni 5',
        'latitude' => 40.2826,
        'longitude' => 69.6222,
        'status' => Warehouse::STATUS_ACTIVE,
    ]);

    $shipment = Shipment::create([
        'shipment_code' => 'SHP-OSM-2026-001',
        'status' => OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN,
        'created_by_admin_id' => $admin->id,
        'tracking_stage' => Shipment::STAGE_DEPARTED_CHINA,
    ]);

    $user = User::factory()->create();
    $order = CustomerOrder::create([
        'user_id' => $user->id,
        'warehouse_id' => $warehouse->id,
        'shipment_id' => $shipment->id,
        'platform' => 'taobao',
        'elim_order_id' => 'ORD-OSM-001',
        'status' => OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN,
        'payment_status' => 'paid',
        'payment_method' => 'wallet',
        'goods_subtotal_cny' => 100,
        'shipping_fee_cny' => 10,
        'commission_amount' => 5,
        'commission_percentage' => 5,
        'customer_total_cny' => 115,
        'customer_total_tjs' => 115,
        'receiver_address' => ['name' => 'China WH'],
        'warehouse_snapshot' => ['warehouse_name' => $warehouse->warehouse_name],
        'address_snapshot' => ['full_name' => 'Customer'],
    ]);

    $this->actingAs($admin, PanelAuth::GUARD_ADMIN)
        ->get(route('admin.orders.show', $order))
        ->assertOk()
        ->assertSee('https://tile.openstreetmap.org/{z}/{x}/{y}.png', false)
        ->assertSee('window.initOrUpdateCargoRouteMap', false)
        ->assertDontSee('basemaps.cartocdn.com', false);

    $this->get(route('admin.shipments.show', $shipment))
        ->assertOk()
        ->assertSee('https://tile.openstreetmap.org/{z}/{x}/{y}.png', false)
        ->assertSee('window.initOrUpdateCargoRouteMap', false)
        ->assertDontSee('basemaps.cartocdn.com', false);
});
