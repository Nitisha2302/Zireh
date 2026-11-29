<?php

use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderItem;
use App\Models\OrderStatus;
use App\Models\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\OrderStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(OrderStatusSeeder::class);
});

function createExportTestAdmin(string $role, ?int $warehouseId = null): Admin
{
    return Admin::create([
        'name' => ucfirst(str_replace('_', ' ', $role)),
        'username' => $role.'_'.uniqid(),
        'email' => $role.'_'.uniqid().'@example.com',
        'role' => $role,
        'warehouse_id' => $warehouseId,
        'password' => Hash::make('password'),
        'email_verified_at' => now(),
    ]);
}

function createExportTestWarehouse(string $code = 'WH-EXP-01'): Warehouse
{
    return Warehouse::create([
        'warehouse_name' => 'Dushanbe Export Hub',
        'warehouse_code' => $code,
        'contact_person' => 'Manager',
        'contact_number' => '+992900000099',
        'country' => 'Tajikistan',
        'state' => 'Dushanbe',
        'city' => 'Dushanbe',
        'address' => 'Main Road 10',
        'latitude' => 38.55,
        'longitude' => 68.78,
        'status' => Warehouse::STATUS_ACTIVE,
    ]);
}

it('exports all products, order ids, and statuses for a china warehouse shipment as csv', function () {
    $chinaAdmin = createExportTestAdmin(Admin::ROLE_CHINA_WAREHOUSE);
    $warehouse = createExportTestWarehouse();
    $customer = User::factory()->create(['name' => 'Ali', 'phone' => '+992901112233']);

    $shipment = Shipment::create([
        'shipment_code' => 'SHP-CN-2026-009',
        'status' => OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN,
        'created_by_admin_id' => $chinaAdmin->id,
    ]);

    $otherShipment = Shipment::create([
        'shipment_code' => 'SHP-CN-2026-OTHER',
        'status' => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
        'created_by_admin_id' => $chinaAdmin->id,
    ]);

    $order = CustomerOrder::create([
        'user_id' => $customer->id,
        'warehouse_id' => $warehouse->id,
        'shipment_id' => $shipment->id,
        'platform' => 'taobao',
        'elim_order_id' => 'ORD0000099001',
        'parcel_tracking_id' => 'TRK-CN-778899',
        'status' => OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN,
        'payment_status' => 'paid',
        'payment_method' => 'wallet',
        'goods_subtotal_cny' => 80,
        'shipping_fee_cny' => 10,
        'commission_amount' => 4,
        'commission_percentage' => 5,
        'customer_total_cny' => 94,
        'exchange_rate' => 1.5,
        'final_amount_tjs' => 141,
    ]);

    CustomerOrderItem::create([
        'customer_order_id' => $order->id,
        'product_id' => 'TB-PROD-101',
        'sku_id' => 'SKU-RED-XL',
        'quantity' => 3,
        'unit_price' => 20,
        'line_subtotal' => 60,
        'final_amount_tjs' => 90,
        'product_snapshot' => ['title' => 'Winter Jacket Red XL'],
    ]);

    CustomerOrderItem::create([
        'customer_order_id' => $order->id,
        'product_id' => 'TB-PROD-102',
        'sku_id' => 'SKU-BLUE-M',
        'quantity' => 1,
        'unit_price' => 20,
        'line_subtotal' => 20,
        'final_amount_tjs' => 30,
        'product_snapshot' => ['title' => 'Cotton Scarf Blue'],
    ]);

    // Order in a different shipment must NOT appear in this export.
    CustomerOrder::create([
        'user_id' => $customer->id,
        'warehouse_id' => $warehouse->id,
        'shipment_id' => $otherShipment->id,
        'platform' => '1688',
        'elim_order_id' => 'ORD0000099999',
        'status' => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
        'payment_status' => 'paid',
        'payment_method' => 'wallet',
        'goods_subtotal_cny' => 50,
        'shipping_fee_cny' => 5,
        'commission_amount' => 2.5,
        'commission_percentage' => 5,
        'customer_total_cny' => 57.5,
        'exchange_rate' => 1.5,
        'final_amount_tjs' => 86.25,
    ]);

    $response = $this->actingAs($chinaAdmin, 'admin')
        ->get(route('china.shipments.export', $shipment));

    $response->assertOk();
    $response->assertHeader('content-type', 'text/csv; charset=UTF-8');
    expect((string) $response->headers->get('content-disposition'))
        ->toContain('attachment;')
        ->toContain('shipment-SHP-CN-2026-009-');

    $csv = $response->streamedContent();
    expect(str_starts_with($csv, "\xEF\xBB\xBF"))->toBeTrue();

    $lines = array_values(array_filter(
        preg_split("/\r\n|\n|\r/", ltrim($csv, "\xEF\xBB\xBF")) ?: [],
        fn (string $line): bool => $line !== ''
    ));

    // Header + 2 product rows from $order (otherShipment order excluded).
    expect($lines)->toHaveCount(3);

    $headers = str_getcsv($lines[0]);
    expect($headers)->toContain('Shipment Code', 'Shipment Status', 'Order ID', 'Elim Order ID', 'Order Status', 'Product ID', 'Product Title', 'Quantity');

    $row1 = array_combine($headers, str_getcsv($lines[1]));
    $row2 = array_combine($headers, str_getcsv($lines[2]));

    expect($row1['Shipment Code'])->toBe('SHP-CN-2026-009')
        ->and($row1['Order ID'])->toBe('#'.$order->id)
        ->and($row1['Elim Order ID'])->toBe('ORD0000099001')
        ->and($row1['Parcel Tracking ID'])->toBe('TRK-CN-778899')
        ->and($row1['Product ID'])->toBe('TB-PROD-101')
        ->and($row1['Product Title'])->toBe('Winter Jacket Red XL')
        ->and($row1['SKU ID'])->toBe('SKU-RED-XL')
        ->and($row1['Quantity'])->toBe('3')
        ->and($row1['Customer Name'])->toBe('Ali')
        ->and($row1['Destination Warehouse'])->toBe('Dushanbe Export Hub');

    expect($row2['Product ID'])->toBe('TB-PROD-102')
        ->and($row2['Product Title'])->toBe('Cotton Scarf Blue')
        ->and($row2['Quantity'])->toBe('1');

    expect($csv)->not->toContain('ORD0000099999');
});

it('shows the export link on both shipment list and shipment detail pages', function () {
    $chinaAdmin = createExportTestAdmin(Admin::ROLE_CHINA_WAREHOUSE);

    $shipment = Shipment::create([
        'shipment_code' => 'SHP-CN-UI-001',
        'status' => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
        'created_by_admin_id' => $chinaAdmin->id,
    ]);

    $exportUrl = route('china.shipments.export', $shipment);

    $this->actingAs($chinaAdmin, 'admin')
        ->get(route('china.shipments.index'))
        ->assertOk()
        ->assertSee($exportUrl, false);

    $this->actingAs($chinaAdmin, 'admin')
        ->get(route('china.shipments.show', $shipment))
        ->assertOk()
        ->assertSee($exportUrl, false);
});

it('blocks unauthorized users from exporting china shipments', function () {
    $chinaAdmin = createExportTestAdmin(Admin::ROLE_CHINA_WAREHOUSE);
    $warehouse = createExportTestWarehouse('WH-EXP-02');
    $tajikAdmin = createExportTestAdmin(Admin::ROLE_TAJIKISTAN_WAREHOUSE, $warehouse->id);

    $shipment = Shipment::create([
        'shipment_code' => 'SHP-CN-AUTH-001',
        'status' => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
        'created_by_admin_id' => $chinaAdmin->id,
    ]);

    // Unauthenticated user is redirected.
    $this->get(route('china.shipments.export', $shipment))
        ->assertRedirect();

    // Tajikistan warehouse staff cannot access China shipment export.
    $this->actingAs($tajikAdmin, 'admin')
        ->get(route('china.shipments.export', $shipment))
        ->assertStatus(403);
});
