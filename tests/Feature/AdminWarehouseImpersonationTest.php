<?php

use App\Livewire\Warehouse\China\OrderListPage as ChinaOrderListPage;
use App\Livewire\Warehouse\Tajikistan\OrderListPage as TajikistanOrderListPage;
use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Models\LoginLog;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Auth\PanelAuth;
use Database\Seeders\OrderStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(OrderStatusSeeder::class);
});

function makeImpersonationAdmin(string $role, ?int $warehouseId = null): Admin
{
    $token = str_replace('.', '', uniqid($role.'_', true));

    return Admin::create([
        'name' => ucfirst(str_replace('_', ' ', $role)).' '.$token,
        'username' => $token,
        'email' => $token.'@example.com',
        'role' => $role,
        'warehouse_id' => $warehouseId,
        'is_active' => true,
        'password' => Hash::make('password'),
        'email_verified_at' => now(),
    ]);
}

function makeImpersonationWarehouse(string $code, string $status = Warehouse::STATUS_ACTIVE): Warehouse
{
    return Warehouse::create([
        'warehouse_name' => 'Warehouse '.$code,
        'warehouse_code' => $code,
        'contact_person' => 'Manager '.$code,
        'contact_number' => '+992900'.random_int(100000, 999999),
        'country' => 'Tajikistan',
        'state' => 'Dushanbe',
        'city' => 'Dushanbe',
        'address' => 'Street '.$code,
        'latitude' => 38.55,
        'longitude' => 68.78,
        'status' => $status,
    ]);
}

function makeImpersonationOrder(User $user, Warehouse $warehouse, string $elimOrderId): CustomerOrder
{
    return CustomerOrder::create([
        'user_id' => $user->id,
        'warehouse_id' => $warehouse->id,
        'platform' => 'taobao',
        'elim_order_id' => $elimOrderId,
        'status' => 'paid',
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
}

it('logs super admin into a tajikistan warehouse without logging out admin session', function () {
    $superAdmin = makeImpersonationAdmin(Admin::ROLE_SUPER_ADMIN);
    $warehouse1 = makeImpersonationWarehouse('TJ-01');
    $warehouse2 = makeImpersonationWarehouse('TJ-02');
    $account1 = makeImpersonationAdmin(Admin::ROLE_TAJIKISTAN_WAREHOUSE, $warehouse1->id);
    $account2 = makeImpersonationAdmin(Admin::ROLE_TAJIKISTAN_WAREHOUSE, $warehouse2->id);

    $user = User::factory()->create();
    makeImpersonationOrder($user, $warehouse1, 'ORD-TJ1-VISIBLE');
    makeImpersonationOrder($user, $warehouse2, 'ORD-TJ2-OTHER');

    $this->actingAs($superAdmin, PanelAuth::GUARD_ADMIN)
        ->post(route('admin.warehouses.login-as', $warehouse1))
        ->assertRedirect(route('tajikistan.orders.index'));

    expect(Auth::guard(PanelAuth::GUARD_TAJIKISTAN)->id())->toBe($account1->id)
        ->and(Auth::guard(PanelAuth::GUARD_ADMIN)->id())->toBe($superAdmin->id)
        ->and(session('warehouse_impersonated_by.'.PanelAuth::GUARD_TAJIKISTAN))->toMatchArray([
            'super_admin_id' => $superAdmin->id,
            'super_admin_name' => $superAdmin->name,
            'warehouse_id' => $warehouse1->id,
            'warehouse_name' => $warehouse1->warehouse_name,
        ])
        ->and(LoginLog::whereMorphedTo('authenticatable', $account1)->where('guard', PanelAuth::GUARD_TAJIKISTAN)->exists())->toBeTrue();

    // Super admin still works in Tab 1 and Tajikistan warehouse works in Tab 2.
    $this->get(route('admin.dashboard'))->assertOk();
    $this->get(route('tajikistan.orders.index'))
        ->assertOk()
        ->assertSee('ORD-TJ1-VISIBLE')
        ->assertDontSee('ORD-TJ2-OTHER')
        ->assertSee(__('admin.impersonated_by_super_admin'));

    // Livewire actions inside the warehouse panel use the tajikistan_warehouse guard cleanly.
    Livewire::test(TajikistanOrderListPage::class)
        ->set('search', 'ORD-TJ1-VISIBLE')
        ->assertSee('ORD-TJ1-VISIBLE');

    // Switching directly to another active warehouse replaces the tajikistan_warehouse session cleanly.
    $this->post(route('admin.warehouses.login-as', $warehouse2))
        ->assertRedirect(route('tajikistan.orders.index'));

    expect(Auth::guard(PanelAuth::GUARD_TAJIKISTAN)->id())->toBe($account2->id)
        ->and(Auth::guard(PanelAuth::GUARD_ADMIN)->id())->toBe($superAdmin->id);

    $this->get(route('tajikistan.orders.index'))
        ->assertOk()
        ->assertSee('ORD-TJ2-OTHER')
        ->assertDontSee('ORD-TJ1-VISIBLE');

    // Logging out the warehouse panel preserves the Super Admin session.
    PanelAuth::logoutPanelGuard(PanelAuth::GUARD_TAJIKISTAN, request());

    expect(Auth::guard(PanelAuth::GUARD_TAJIKISTAN)->check())->toBeFalse()
        ->and(Auth::guard(PanelAuth::GUARD_ADMIN)->id())->toBe($superAdmin->id)
        ->and(session('warehouse_impersonated_by.'.PanelAuth::GUARD_TAJIKISTAN))->toBeNull();

    $this->get(route('tajikistan.orders.index'))->assertForbidden();
    $this->get(route('admin.dashboard'))->assertOk();
});

it('rejects impersonating an inactive tajikistan warehouse', function () {
    $superAdmin = makeImpersonationAdmin(Admin::ROLE_SUPER_ADMIN);
    $inactiveWarehouse = makeImpersonationWarehouse('TJ-INACTIVE', Warehouse::STATUS_INACTIVE);
    makeImpersonationAdmin(Admin::ROLE_TAJIKISTAN_WAREHOUSE, $inactiveWarehouse->id);

    $this->actingAs($superAdmin, PanelAuth::GUARD_ADMIN)
        ->from(route('admin.warehouses.index'))
        ->post(route('admin.warehouses.login-as', $inactiveWarehouse))
        ->assertRedirect(route('admin.warehouses.index'));

    expect(Auth::guard(PanelAuth::GUARD_TAJIKISTAN)->check())->toBeFalse()
        ->and(Auth::guard(PanelAuth::GUARD_ADMIN)->id())->toBe($superAdmin->id);
});

it('redirects to edit page when tajikistan warehouse has no login account', function () {
    $superAdmin = makeImpersonationAdmin(Admin::ROLE_SUPER_ADMIN);
    $warehouse = makeImpersonationWarehouse('TJ-NOACC');

    $this->actingAs($superAdmin, PanelAuth::GUARD_ADMIN)
        ->post(route('admin.warehouses.login-as', $warehouse))
        ->assertRedirect(route('admin.warehouses.edit', $warehouse));

    expect(Auth::guard(PanelAuth::GUARD_TAJIKISTAN)->check())->toBeFalse();
});

it('logs super admin into china warehouse without logging out admin session', function () {
    $superAdmin = makeImpersonationAdmin(Admin::ROLE_SUPER_ADMIN);
    $chinaAccount = makeImpersonationAdmin(Admin::ROLE_CHINA_WAREHOUSE);
    $warehouse = makeImpersonationWarehouse('TJ-CH-01');
    $user = User::factory()->create();
    makeImpersonationOrder($user, $warehouse, 'ORD-CHINA-IMP-01');

    $this->actingAs($superAdmin, PanelAuth::GUARD_ADMIN)
        ->post(route('admin.settings.china-warehouse.login-as'))
        ->assertRedirect(route('china.orders.index'));

    expect(Auth::guard(PanelAuth::GUARD_CHINA)->id())->toBe($chinaAccount->id)
        ->and(Auth::guard(PanelAuth::GUARD_ADMIN)->id())->toBe($superAdmin->id)
        ->and(session('warehouse_impersonated_by.'.PanelAuth::GUARD_CHINA))->toMatchArray([
            'super_admin_id' => $superAdmin->id,
            'super_admin_name' => $superAdmin->name,
            'warehouse_name' => 'China Warehouse',
        ]);

    $this->get(route('admin.dashboard'))->assertOk();
    $this->get(route('china.orders.index'))
        ->assertOk()
        ->assertSee('ORD-CHINA-IMP-01')
        ->assertSee(__('admin.impersonated_by_super_admin'));

    Livewire::test(ChinaOrderListPage::class)
        ->set('search', 'ORD-CHINA-IMP-01')
        ->assertSee('ORD-CHINA-IMP-01');

    PanelAuth::logoutPanelGuard(PanelAuth::GUARD_CHINA, request());

    expect(Auth::guard(PanelAuth::GUARD_CHINA)->check())->toBeFalse()
        ->and(Auth::guard(PanelAuth::GUARD_ADMIN)->id())->toBe($superAdmin->id);

    $this->get(route('china.orders.index'))->assertForbidden();
    $this->get(route('admin.dashboard'))->assertOk();
});

it('blocks guests and warehouse staff from warehouse impersonation endpoints', function () {
    $warehouse = makeImpersonationWarehouse('TJ-AUTH-01');
    $chinaStaff = makeImpersonationAdmin(Admin::ROLE_CHINA_WAREHOUSE);
    $tajikistanStaff = makeImpersonationAdmin(Admin::ROLE_TAJIKISTAN_WAREHOUSE, $warehouse->id);

    $this->post(route('admin.warehouses.login-as', $warehouse))->assertRedirect(route('login'));
    $this->post(route('admin.settings.china-warehouse.login-as'))->assertRedirect(route('login'));

    $this->actingAs($chinaStaff, PanelAuth::GUARD_ADMIN)
        ->post(route('admin.warehouses.login-as', $warehouse))
        ->assertRedirect(route('china.orders.index'));

    expect(Auth::guard(PanelAuth::GUARD_TAJIKISTAN)->check())->toBeFalse();

    $this->actingAs($tajikistanStaff, PanelAuth::GUARD_ADMIN)
        ->post(route('admin.settings.china-warehouse.login-as'))
        ->assertRedirect(route('tajikistan.orders.index'));

    expect(Auth::guard(PanelAuth::GUARD_CHINA)->check())->toBeFalse();
});

it('renders login with warehouse buttons on admin warehouse and china settings pages', function () {
    $superAdmin = makeImpersonationAdmin(Admin::ROLE_SUPER_ADMIN);
    $warehouse = makeImpersonationWarehouse('TJ-BTN-01');
    makeImpersonationAdmin(Admin::ROLE_TAJIKISTAN_WAREHOUSE, $warehouse->id);
    makeImpersonationAdmin(Admin::ROLE_CHINA_WAREHOUSE);

    $this->actingAs($superAdmin, PanelAuth::GUARD_ADMIN)
        ->get(route('admin.warehouses.index'))
        ->assertOk()
        ->assertSee(__('admin.login_with_warehouse'))
        ->assertSee(route('admin.warehouses.login-as', $warehouse));

    $this->get(route('admin.warehouses.show', $warehouse))
        ->assertOk()
        ->assertSee(__('admin.login_with_warehouse'))
        ->assertSee(route('admin.warehouses.login-as', $warehouse));

    $this->get(route('admin.settings.elim-warehouse'))
        ->assertOk()
        ->assertSee(__('admin.login_with_china_warehouse'))
        ->assertSee(route('admin.settings.china-warehouse.login-as'));

    $this->get(route('admin.settings.china-warehouse-login'))
        ->assertOk()
        ->assertSee(__('admin.login_with_china_warehouse'))
        ->assertSee(route('admin.settings.china-warehouse.login-as'));
});
