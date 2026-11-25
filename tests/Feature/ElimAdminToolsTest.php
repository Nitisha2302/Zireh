<?php

use App\Helpers\SettingHelper;
use App\Livewire\Admin\Settings\ElimApiSettingsPage;
use App\Livewire\Admin\Settings\ElimOrdersPage;
use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Models\OrderStatus;
use App\Models\Setting;
use App\Models\User;
use App\Support\Elim\ElimApiConfig;
use Database\Seeders\OrderStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(OrderStatusSeeder::class);
    config([
        'services.elim.base_url' => 'https://openapi.elim.asia',
        'services.elim.api_key' => null,
        'services.elim.email' => 'agent@example.com',
        'services.elim.password' => 'old-secret',
    ]);
    Cache::forget(ElimApiConfig::CACHE_KEY);
    Cache::put('elim:auth:access_token', 'test-elim-token', 3600);
    Http::preventStrayRequests();

    $this->actingAs(Admin::create([
        'name' => 'Tools Admin',
        'username' => 'toolsadmin',
        'email' => 'tools@example.com',
        'password' => Hash::make('secret-password'),
        'email_verified_at' => now(),
        'role' => Admin::ROLE_SUPER_ADMIN,
    ]), 'admin');
});

it('renders plan status and purchasing wallet using the documented response fields', function () {
    Http::fake([
        'https://openapi.elim.asia/v1/me/plan-status' => Http::response([
            'subscription' => [
                'plan' => ['name' => 'Pro', 'monthly_price' => 200000, 'included_requests' => 10000, 'overage_unit_price' => 0.001],
                'status' => 'active',
                'current_period_start' => '2026-11-01T00:00:00Z',
                'current_period_end' => '2026-12-31T00:00:00Z',
            ],
            'usage' => ['total_requests' => 5000, 'included_limit' => 10000, 'usage_percentage' => 50, 'remaining_quota' => 5000, 'overage_requests' => 0],
            'credit_balance' => 1000,
            'days_remaining' => 36,
        ], 200),
        'https://openapi.elim.asia/v1/purchasing/wallet' => Http::response([
            'balance' => 500, 'frozen_balance' => 100, 'available_balance' => 400,
            'total_deposited' => 1000, 'total_spent' => 500, 'updated_at' => '2026-11-25T00:00:00Z',
        ], 200),
    ]);

    Livewire::test(ElimApiSettingsPage::class)
        ->call('checkPlanAndWallet')
        ->assertSee('Pro')
        ->assertSee('active')
        ->assertSee('31 Dec 2026')
        ->assertSee('5,000 / 10,000')
        ->assertSee('¥400.00')
        ->assertSee('¥100.00')
        ->assertSee('¥1,000.00');
});

it('changes the elim password, stores it and clears cached tokens', function () {
    Http::fake([
        'https://openapi.elim.asia/v1/auth/change-password' => Http::response(['message' => 'Password changed successfully'], 200),
    ]);

    Livewire::test(ElimApiSettingsPage::class)
        ->set('current_elim_password', 'old-secret')
        ->set('new_elim_password', 'new-secret-123')
        ->set('new_elim_password_confirmation', 'new-secret-123')
        ->call('changeElimPassword')
        ->assertHasNoErrors();

    Http::assertSent(fn ($request) => $request->url() === 'https://openapi.elim.asia/v1/auth/change-password'
        && $request->data() === ['oldPassword' => 'old-secret', 'newPassword' => 'new-secret-123', 'confirmPassword' => 'new-secret-123']);

    SettingHelper::clearCache();

    expect(SettingHelper::get(ElimApiConfig::SETTING_PASSWORD))->toBe('new-secret-123')
        ->and(Cache::get('elim:auth:access_token'))->toBeNull();
});

it('shows the elim error and keeps the stored password when change-password fails', function () {
    Setting::setValue(ElimApiConfig::SETTING_PASSWORD, 'old-secret');

    Http::fake([
        'https://openapi.elim.asia/v1/auth/change-password' => Http::response(['message' => 'Current password is incorrect'], 400),
    ]);

    Livewire::test(ElimApiSettingsPage::class)
        ->set('current_elim_password', 'wrong')
        ->set('new_elim_password', 'new-secret-123')
        ->set('new_elim_password_confirmation', 'new-secret-123')
        ->call('changeElimPassword')
        ->assertHasErrors(['current_elim_password']);

    SettingHelper::clearCache();
    expect(SettingHelper::get(ElimApiConfig::SETTING_PASSWORD))->toBe('old-secret');
});

it('validates the new elim password before calling elim', function () {
    Http::fake();

    Livewire::test(ElimApiSettingsPage::class)
        ->set('current_elim_password', 'old-secret')
        ->set('new_elim_password', 'short')
        ->set('new_elim_password_confirmation', 'different')
        ->call('changeElimPassword')
        ->assertHasErrors(['new_elim_password']);

    Http::assertNothingSent();
});

it('reconciles elim orders with local orders and shows stats', function () {
    $user = User::factory()->create();
    $baseOrder = [
        'user_id' => $user->id,
        'platform' => '1688',
        'status' => OrderStatus::CODE_PAID,
        'payment_status' => 'paid',
        'goods_subtotal_cny' => 100,
        'customer_total_cny' => 100,
        'customer_total_tjs' => 150,
        'final_amount_tjs' => 150,
        'receiver_address' => ['name' => 'WH'],
    ];
    $matched = CustomerOrder::create(array_merge($baseOrder, ['elim_order_id' => 'ORD0000000001']));
    $missing = CustomerOrder::create(array_merge($baseOrder, ['elim_order_id' => 'ORD0000000555']));

    Http::fake([
        'https://openapi.elim.asia/v1/orders/stats*' => Http::response([
            'total_orders' => 2,
            'total_amount' => 215.5,
            'by_status' => ['paid' => 1, 'pending_payment' => 1],
            'items' => [],
        ], 200),
        'https://openapi.elim.asia/v1/orders*' => Http::response([
            'items' => [
                ['id' => 'ORD0000000001', 'platform' => 'alibaba', 'status' => 'paid', 'payment_status' => 'paid', 'total_amount' => 115.5, 'created_at' => '2026-11-20T10:00:00Z'],
                ['id' => 'ORD0000000002', 'platform' => 'taobao', 'status' => 'pending_payment', 'payment_status' => 'unpaid', 'total_amount' => 100, 'created_at' => '2026-11-21T10:00:00Z'],
            ],
            'total' => 2,
            'page' => 1,
            'size' => 50,
        ], 200),
    ]);

    Livewire::test(ElimOrdersPage::class)
        ->assertSee('ORD0000000001')
        ->assertSee('#'.$matched->id)
        ->assertSee('ORD0000000002')
        ->assertSee(__('admin.elim_orders_not_in_cargo'))
        ->assertSee(__('admin.elim_orders_missing_at_elim'))
        ->assertSee('ORD0000000555')
        ->assertSee('Total Orders')
        ->assertSee('By Status Paid')
        ->set('platform', 'alibaba')
        ->set('status', 'paid')
        ->call('applyFilters')
        ->assertHasNoErrors();

    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://openapi.elim.asia/v1/orders?')
        && ($request->data()['platform'] ?? null) === 'alibaba'
        && ($request->data()['status'] ?? null) === 'paid'
        && isset($request->data()['created_from'], $request->data()['created_to'])
        && (int) $request->data()['size'] === ElimOrdersPage::PAGE_SIZE);

    expect($missing->fresh())->not->toBeNull();
});

it('shows a friendly error when elim orders cannot be loaded', function () {
    Http::fake([
        'https://openapi.elim.asia/v1/orders*' => Http::response(['message' => 'Exceeded request limit for Free plan.'], 429),
    ]);

    Livewire::test(ElimOrdersPage::class)
        ->assertSee('Exceeded request limit for Free plan.')
        ->assertSee(__('admin.elim_orders_none'));
});

it('lists the elim orders page in the admin sidebar route', function () {
    Http::fake([
        'https://openapi.elim.asia/v1/orders/stats*' => Http::response([], 200),
        'https://openapi.elim.asia/v1/orders*' => Http::response(['items' => []], 200),
    ]);

    $this->get(route('admin.settings.elim-orders'))
        ->assertOk()
        ->assertSee(__('admin.elim_orders'));
});
