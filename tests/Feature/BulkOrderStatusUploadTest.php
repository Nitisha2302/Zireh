<?php

use App\Livewire\Admin\Order\BulkStatusUploadPage as AdminBulkStatusUploadPage;
use App\Models\Admin;
use App\Models\BulkStatusUpload;
use App\Models\BulkStatusUploadItem;
use App\Models\CustomerOrder;
use App\Models\OrderStatus;
use App\Models\OrderStatusHistory;
use App\Models\Shipment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Warehouse\BulkOrderStatusUploadService;
use App\Services\Warehouse\SpreadsheetOrderCodeReader;
use Database\Seeders\OrderStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(OrderStatusSeeder::class);
    config([
        'services.firebase.enabled' => false,
        'services.firebase.client_email' => null,
        'services.firebase.private_key' => null,
    ]);
});

function createBulkTestAdmin(string $role, ?int $warehouseId = null): Admin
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

function createBulkTestWarehouse(string $code = 'WH-BLK-01'): Warehouse
{
    return Warehouse::create([
        'warehouse_name' => 'Dushanbe Bulk Hub '.$code,
        'warehouse_code' => $code,
        'contact_person' => 'Manager',
        'contact_number' => '+992900000001',
        'country' => 'Tajikistan',
        'state' => 'Dushanbe',
        'city' => 'Dushanbe',
        'address' => 'Street 1',
        'latitude' => 38.55,
        'longitude' => 68.78,
        'status' => Warehouse::STATUS_ACTIVE,
    ]);
}

function createBulkTestOrder(User $user, Warehouse $warehouse, array $overrides = []): CustomerOrder
{
    return CustomerOrder::create(array_merge([
        'user_id' => $user->id,
        'warehouse_id' => $warehouse->id,
        'platform' => 'taobao',
        'elim_order_id' => 'ORD-BLK-'.random_int(100000, 999999),
        'status' => OrderStatus::CODE_PAID,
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

function makeTempXlsxFile(array $rows): string
{
    $binary = SpreadsheetOrderCodeReader::buildXlsxContent($rows);
    $path = tempnam(sys_get_temp_dir(), 'test_bulk_').'.xlsx';
    file_put_contents($path, $binary);

    return $path;
}

it('reads headerless single-column and multi-column xlsx scanner files accurately', function () {
    $reader = app(SpreadsheetOrderCodeReader::class);

    // 1. Single-column headerless barcode scanner export
    $headerlessPath = makeTempXlsxFile([
        ['PCL-2026-AAA11111'],
        ['PCL-2026-BBB22222'],
        ['9823796835672'],
    ]);

    try {
        $parsed = $reader->inspect($headerlessPath, 'xlsx');
        expect($parsed['has_header'])->toBeFalse()
            ->and($parsed['selected_column'])->toBe('A')
            ->and($parsed['rows'])->toHaveCount(3)
            ->and($parsed['rows'][0]['raw_code'])->toBe('PCL-2026-AAA11111')
            ->and($parsed['rows'][2]['raw_code'])->toBe('9823796835672');
    } finally {
        @unlink($headerlessPath);
    }

    // 2. Multi-column export with sequence number, timestamp, and Barcode in column B
    $multiColPath = makeTempXlsxFile([
        ['No', 'Scanned Barcode', 'Scan Time'],
        ['1', 'ORD0000012597', '2026-12-06 09:00:01'],
        ['2', 'PCL-2026-CCC33333', '2026-12-06 09:00:05'],
    ]);

    try {
        $parsed = $reader->inspect($multiColPath, 'xlsx');
        expect($parsed['has_header'])->toBeTrue()
            ->and($parsed['selected_column'])->toBe('B')
            ->and($parsed['rows'])->toHaveCount(2)
            ->and($parsed['rows'][0]['row_number'])->toBe(2)
            ->and($parsed['rows'][0]['raw_code'])->toBe('ORD0000012597')
            ->and($parsed['rows'][1]['raw_code'])->toBe('PCL-2026-CCC33333');
    } finally {
        @unlink($multiColPath);
    }
});

it('previews, deduplicates, isolates missing/cancelled orders, updates in bulk, and logs admin history', function () {
    $admin = createBulkTestAdmin(Admin::ROLE_SUPER_ADMIN);
    $warehouse = createBulkTestWarehouse();
    $customer = User::factory()->create(['preferred_language' => 'en']);

    $orderByParcel = createBulkTestOrder($customer, $warehouse, [
        'parcel_code' => 'PCL-2026-MATCH001',
        'status' => OrderStatus::CODE_PAID,
    ]);
    $orderByElim = createBulkTestOrder($customer, $warehouse, [
        'elim_order_id' => 'ORD-MATCH-002',
        'status' => OrderStatus::CODE_PAID,
    ]);
    $orderByTracking = createBulkTestOrder($customer, $warehouse, [
        'parcel_tracking_id' => 'SF9988776655',
        'status' => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
    ]);
    $orderAlreadyTarget = createBulkTestOrder($customer, $warehouse, [
        'parcel_code' => 'PCL-2026-ALREADY1',
        'status' => OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN,
    ]);
    $orderCancelled = createBulkTestOrder($customer, $warehouse, [
        'parcel_code' => 'PCL-2026-CANCEL01',
        'status' => OrderStatus::CODE_CANCELLED,
    ]);

    $xlsxPath = makeTempXlsxFile([
        ['Order Code', 'Scanner Note'],
        ['cargo-parcel:'.$orderByParcel->parcel_code, 'scan 1'],
        [strtolower($orderByParcel->parcel_code), 'duplicate code in file'],
        ['ORD-MATCH-002', 'scan 3'],
        ['SF9988776655', 'scan 4'],
        [$orderByTracking->parcel_code, 'same order different code'],
        ['PCL-2026-ALREADY1', 'already target status'],
        ['PCL-2026-CANCEL01', 'cancelled'],
        ['NON-EXISTENT-9999', 'missing'],
    ]);

    try {
        /** @var BulkOrderStatusUploadService $service */
        $service = app(BulkOrderStatusUploadService::class);

        // Preview step must NOT mutate the database.
        $preview = $service->analyze(
            $admin,
            BulkStatusUpload::PANEL_ADMIN,
            $xlsxPath,
            'xlsx',
            'scanner_export.xlsx',
            OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN,
        );

        expect($preview['summary']['total_codes_found'])->toBe(8)
            ->and($preview['summary']['ready_to_update_count'])->toBe(3)
            ->and($preview['summary']['already_at_status_count'])->toBe(1)
            ->and($preview['summary']['duplicate_count'])->toBe(2)
            ->and($preview['summary']['not_found_count'])->toBe(1)
            ->and($preview['summary']['error_count'])->toBe(1);

        expect($orderByParcel->fresh()->status)->toBe(OrderStatus::CODE_PAID);

        // Apply step updates only the 3 valid non-duplicate non-skipped orders.
        $upload = $service->apply(
            $admin,
            BulkStatusUpload::PANEL_ADMIN,
            $xlsxPath,
            'xlsx',
            'scanner_export.xlsx',
            OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN,
            $preview['file_info']['selected_column'],
            $preview['file_info']['has_header'],
            'Night batch truck #4',
        );

        expect($upload->admin_id)->toBe($admin->id)
            ->and($upload->target_status_code)->toBe(OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN)
            ->and($upload->updated_count)->toBe(3)
            ->and($upload->skipped_count)->toBe(1)
            ->and($upload->duplicate_count)->toBe(2)
            ->and($upload->not_found_count)->toBe(1)
            ->and($upload->error_count)->toBe(1);

        expect($orderByParcel->fresh()->status)->toBe(OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN)
            ->and($orderByElim->fresh()->status)->toBe(OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN)
            ->and($orderByTracking->fresh()->status)->toBe(OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN)
            ->and($orderCancelled->fresh()->status)->toBe(OrderStatus::CODE_CANCELLED);

        // Audit logs recorded once per updated order with source excel_upload and employee admin_id.
        $auditLogs = OrderStatusHistory::query()
            ->where('source', OrderStatusHistory::SOURCE_EXCEL_UPLOAD)
            ->where('admin_id', $admin->id)
            ->get();

        expect($auditLogs)->toHaveCount(3)
            ->and($auditLogs->pluck('customer_order_id')->sort()->values()->all())
            ->toBe([$orderByParcel->id, $orderByElim->id, $orderByTracking->id]);

        expect(BulkStatusUploadItem::query()->where('bulk_status_upload_id', $upload->id)->count())->toBe(8);
    } finally {
        @unlink($xlsxPath);
    }
});

it('handles 500 orders in a single xlsx upload efficiently', function () {
    $admin = createBulkTestAdmin(Admin::ROLE_CHINA_WAREHOUSE);
    $warehouse = createBulkTestWarehouse('WH-500');
    $customer = User::factory()->create();

    $rows = [['Barcode']];
    $orderIds = [];
    $now = now();

    $insertRows = [];
    for ($i = 1; $i <= 500; $i++) {
        $code = sprintf('PCL-2026-BULK%04d', $i);
        $rows[] = [$code];
        $insertRows[] = [
            'user_id' => $customer->id,
            'warehouse_id' => $warehouse->id,
            'platform' => 'taobao',
            'elim_order_id' => 'ORD-500-'.$i,
            'parcel_code' => $code,
            'status' => OrderStatus::CODE_PAID,
            'payment_status' => 'paid',
            'payment_method' => 'wallet',
            'goods_subtotal_cny' => 10,
            'shipping_fee_cny' => 2,
            'commission_amount' => 1,
            'commission_percentage' => 5,
            'customer_total_cny' => 13,
            'exchange_rate' => 1.5,
            'final_amount_tjs' => 19.5,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    CustomerOrder::query()->insert($insertRows);
    $orderIds = CustomerOrder::query()->pluck('id')->all();

    $xlsxPath = makeTempXlsxFile($rows);

    try {
        /** @var BulkOrderStatusUploadService $service */
        $service = app(BulkOrderStatusUploadService::class);

        $upload = $service->apply(
            $admin,
            BulkStatusUpload::PANEL_CHINA,
            $xlsxPath,
            'xlsx',
            '500_parcels.xlsx',
            OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
        );

        expect($upload->total_rows_count)->toBe(500)
            ->and($upload->matched_count)->toBe(500)
            ->and($upload->updated_count)->toBe(500)
            ->and(CustomerOrder::query()->whereIn('id', $orderIds)->where('status', OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE)->count())->toBe(500);
    } finally {
        @unlink($xlsxPath);
    }
});

it('dispatches localized fcm push notifications when firebase credentials are configured', function () {
    $opensslConfigCandidates = array_filter([
        getenv('OPENSSL_CONF') ?: null,
        'C:/Users/itshi/.config/herd/openssl.cnf',
        'C:/Program Files/Common Files/SSL/openssl.cnf',
        '/etc/ssl/openssl.cnf',
    ], fn (?string $p): bool => $p !== null && is_file($p));

    $pkeyOptions = [
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ];
    if ($opensslConfigCandidates !== []) {
        $pkeyOptions['config'] = reset($opensslConfigCandidates);
    }

    $keyPair = openssl_pkey_new($pkeyOptions);
    expect($keyPair)->not->toBeFalse();
    $exported = openssl_pkey_export($keyPair, $privateKeyPem, null, $pkeyOptions);
    expect($exported)->toBeTrue();

    config([
        'services.firebase.enabled' => true,
        'services.firebase.project_id' => 'zirehcargo-test',
        'services.firebase.client_email' => 'fcm-test@zirehcargo-test.iam.gserviceaccount.com',
        'services.firebase.private_key' => $privateKeyPem,
        'services.firebase.queue_pushes' => false,
    ]);
    Cache::flush();

    Http::preventStrayRequests();
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'mock-google-oauth-token',
            'expires_in' => 3600,
        ], 200),
        'https://fcm.googleapis.com/v1/projects/zirehcargo-test/messages:send' => Http::response([
            'name' => 'projects/zirehcargo-test/messages/msg-1',
        ], 200),
    ]);

    $admin = createBulkTestAdmin(Admin::ROLE_SUPER_ADMIN);
    $warehouse = createBulkTestWarehouse('WH-FCM');

    $ruCustomer = User::factory()->create([
        'preferred_language' => 'ru',
        'device_token' => 'fcm-device-token-ru',
    ]);
    $noTokenCustomer = User::factory()->create([
        'preferred_language' => 'en',
        'device_token' => null,
    ]);

    $order1 = createBulkTestOrder($ruCustomer, $warehouse, ['parcel_code' => 'PCL-2026-PUSH0001']);
    $order2 = createBulkTestOrder($noTokenCustomer, $warehouse, ['parcel_code' => 'PCL-2026-PUSH0002']);

    $xlsxPath = makeTempXlsxFile([
        [$order1->parcel_code],
        [$order2->parcel_code],
    ]);

    try {
        /** @var BulkOrderStatusUploadService $service */
        $service = app(BulkOrderStatusUploadService::class);
        $upload = $service->apply(
            $admin,
            BulkStatusUpload::PANEL_ADMIN,
            $xlsxPath,
            'xlsx',
            'push_test.xlsx',
            OrderStatus::CODE_ARRIVED_IN_TAJIKISTAN,
        );

        expect($upload->updated_count)->toBe(2)
            ->and($upload->push_sent_count)->toBe(1);

        Http::assertSent(function ($request): bool {
            if ($request->url() !== 'https://fcm.googleapis.com/v1/projects/zirehcargo-test/messages:send') {
                return false;
            }

            $message = $request['message'] ?? [];

            return ($message['token'] ?? null) === 'fcm-device-token-ru'
                && ($message['data']['status'] ?? null) === OrderStatus::CODE_ARRIVED_IN_TAJIKISTAN
                && ($message['data']['parcel_code'] ?? null) === 'PCL-2026-PUSH0001'
                && ($message['notification']['title'] ?? null) === __('api.push_order_status_title', [], 'ru');
        });
    } finally {
        @unlink($xlsxPath);
    }
});

it('supports livewire preview, apply, history view, and role permissions across panels', function () {
    $superAdmin = createBulkTestAdmin(Admin::ROLE_SUPER_ADMIN);
    $chinaAdmin = createBulkTestAdmin(Admin::ROLE_CHINA_WAREHOUSE);
    $warehouse1 = createBulkTestWarehouse('WH-UI-01');
    $warehouse2 = createBulkTestWarehouse('WH-UI-02');
    $tajikAdmin = createBulkTestAdmin(Admin::ROLE_TAJIKISTAN_WAREHOUSE, $warehouse1->id);

    $customer = User::factory()->create();
    $orderForWh1 = createBulkTestOrder($customer, $warehouse1, ['parcel_code' => 'PCL-2026-UI00001']);
    $orderForWh2 = createBulkTestOrder($customer, $warehouse2, ['parcel_code' => 'PCL-2026-UI00002']);

    // Cross-panel route protection
    $this->actingAs($chinaAdmin, 'admin')->get(route('admin.orders.bulk-upload'))->assertRedirect(route('china.orders.index'));
    $this->actingAs($chinaAdmin, 'admin')->get(route('tajikistan.orders.bulk-upload'))->assertStatus(403);
    $this->actingAs($chinaAdmin, 'admin')->get(route('china.orders.bulk-upload'))->assertOk();
    $this->actingAs($tajikAdmin, 'admin')->get(route('tajikistan.orders.bulk-upload'))->assertOk();
    $this->actingAs($superAdmin, 'admin')->get(route('admin.orders.bulk-upload'))->assertOk();

    // China warehouse cannot update an order locked by an unreceived shipment
    $shipment = Shipment::create([
        'shipment_code' => 'SHP-LOCKED-1',
        'status' => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
        'created_by_admin_id' => $chinaAdmin->id,
    ]);
    $lockedOrder = createBulkTestOrder($customer, $warehouse1, [
        'parcel_code' => 'PCL-2026-LOCKED1',
        'shipment_id' => $shipment->id,
        'status' => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
    ]);

    /** @var BulkOrderStatusUploadService $service */
    $service = app(BulkOrderStatusUploadService::class);
    $lockedPath = makeTempXlsxFile([[$lockedOrder->parcel_code]]);
    try {
        $chinaPreview = $service->analyze(
            $chinaAdmin,
            BulkStatusUpload::PANEL_CHINA,
            $lockedPath,
            'xlsx',
            'locked.xlsx',
            OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN
        );
        expect($chinaPreview['summary']['error_count'])->toBe(1)
            ->and($chinaPreview['summary']['ready_to_update_count'])->toBe(0);

        // Tajikistan staff cannot update orders belonging to a different warehouse
        $wrongWhPath = makeTempXlsxFile([[$orderForWh2->parcel_code], [$orderForWh1->parcel_code]]);
        try {
            $tajikPreview = $service->analyze(
                $tajikAdmin,
                BulkStatusUpload::PANEL_TAJIKISTAN,
                $wrongWhPath,
                'xlsx',
                'tajik.xlsx',
                OrderStatus::CODE_SORTING_CENTER
            );
            expect($tajikPreview['summary']['ready_to_update_count'])->toBe(1)
                ->and($tajikPreview['summary']['error_count'])->toBe(1);
        } finally {
            @unlink($wrongWhPath);
        }
    } finally {
        @unlink($lockedPath);
    }

    // Livewire Admin UI upload, preview & apply flow
    $this->actingAs($superAdmin, 'admin');
    $xlsxBinary = SpreadsheetOrderCodeReader::buildXlsxContent([
        ['Order Code'],
        [$orderForWh1->parcel_code],
        ['MISSING-CODE-XYZ'],
    ]);
    $uploadedFile = UploadedFile::fake()->createWithContent('morning_scan.xlsx', $xlsxBinary);

    Livewire::test(AdminBulkStatusUploadPage::class)
        ->set('targetStatusCode', OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE)
        ->set('spreadsheetFile', $uploadedFile)
        ->assertSet('previewData.summary.ready_to_update_count', 1)
        ->assertSet('previewData.summary.not_found_count', 1)
        ->set('notes', 'UI Test Batch')
        ->call('applyBulkUpdate')
        ->assertHasNoErrors();

    expect($orderForWh1->fresh()->status)->toBe(OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE);

    $upload = BulkStatusUpload::query()->latest('id')->first();
    expect($upload)->not->toBeNull()
        ->and($upload->original_filename)->toBe('morning_scan.xlsx')
        ->and($upload->updated_count)->toBe(1)
        ->and($upload->not_found_count)->toBe(1);

    $this->actingAs($superAdmin, 'admin')
        ->get(route('admin.orders.bulk-uploads.show', $upload))
        ->assertOk()
        ->assertSee($orderForWh1->parcel_code)
        ->assertSee('MISSING-CODE-XYZ');
});

it('handles client scanner format with leading blank row, empty column A, chinese header 单号, and snapshot tracking numbers', function () {
    $admin = createBulkTestAdmin(Admin::ROLE_CHINA_WAREHOUSE);
    $warehouse = createBulkTestWarehouse('WH-CLIENT-01');
    $customer = User::factory()->create();

    $orderDirect = createBulkTestOrder($customer, $warehouse, [
        'parcel_tracking_id' => 'JT5514478038566',
        'status' => OrderStatus::CODE_PAID,
    ]);

    // Order whose tracking number was stored in Elim detail snapshot rather than parcel_tracking_id
    $orderFromSnapshot = createBulkTestOrder($customer, $warehouse, [
        'parcel_tracking_id' => null,
        'status' => OrderStatus::CODE_PAID,
        'elim_detail_snapshot' => [
            'data' => [
                'tracking_numbers' => ['YT8893918328057'],
                'logistics' => [
                    'logistics_info' => [
                        ['mail_no' => '79128648611968'],
                    ],
                ],
            ],
        ],
    ]);

    $csvContent = implode("\n", [
        ',,',
        ',单号,Status',
        ',8201640990121,New',
        ',JT5514478038566,New',
        ',YT8893918328057,New',
        ',79128648611968,New',
        ',79128648611968,New',
    ]);

    $csvPath = tempnam(sys_get_temp_dir(), 'client_scan_').'.csv';
    file_put_contents($csvPath, $csvContent);

    try {
        /** @var BulkOrderStatusUploadService $service */
        $service = app(BulkOrderStatusUploadService::class);
        $preview = $service->analyze(
            $admin,
            BulkStatusUpload::PANEL_CHINA,
            $csvPath,
            'csv',
            'client_scanner.csv',
            OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
        );

        expect($preview['file_info']['has_header'])->toBeTrue()
            ->and($preview['file_info']['selected_column'])->toBe('B')
            ->and($preview['summary']['total_codes_found'])->toBe(5)
            ->and($preview['summary']['ready_to_update_count'])->toBe(2)
            ->and($preview['summary']['duplicate_count'])->toBe(2) // second tracking on same snapshot order + literal duplicate row
            ->and($preview['summary']['not_found_count'])->toBe(1);

        $upload = $service->apply(
            $admin,
            BulkStatusUpload::PANEL_CHINA,
            $csvPath,
            'csv',
            'client_scanner.csv',
            OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
        );

        expect($upload->updated_count)->toBe(2)
            ->and($orderDirect->fresh()->status)->toBe(OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE)
            ->and($orderFromSnapshot->fresh()->status)->toBe(OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE);
    } finally {
        @unlink($csvPath);
    }

    // Also verify the exact same layout encoded inside an .xlsx workbook (empty col A, row 1 blank, row 2 header)
    $xlsxPath = makeTempXlsxFile([
        ['', '', ''],
        ['', '单号', 'Status'],
        ['', '777435182051736', 'New'],
        ['', 'SF5119174399038', 'New'],
    ]);

    try {
        $reader = app(SpreadsheetOrderCodeReader::class);
        $parsed = $reader->inspect($xlsxPath, 'xlsx');

        expect($parsed['has_header'])->toBeTrue()
            ->and($parsed['selected_column'])->toBe('B')
            ->and($parsed['rows'])->toHaveCount(2)
            ->and($parsed['rows'][0]['raw_code'])->toBe('777435182051736')
            ->and($parsed['rows'][1]['raw_code'])->toBe('SF5119174399038');
    } finally {
        @unlink($xlsxPath);
    }
});
