<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\LoginLog;
use App\Models\Warehouse;
use App\Services\Admin\WarehouseLoginAccountService;
use App\Support\Auth\PanelAuth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class WarehouseImpersonationController extends Controller
{
    public function __construct(
        protected WarehouseLoginAccountService $loginAccounts,
    ) {}

    public function loginTajikistan(Request $request, Warehouse $warehouse): RedirectResponse
    {
        /** @var Admin $superAdmin */
        $superAdmin = PanelAuth::adminUser();

        if (! $warehouse->isActive()) {
            flash()->error(__('admin.warehouse_inactive_cannot_login'));

            return redirect()->back();
        }

        $account = $this->loginAccounts->findTajikistanAccount($warehouse);

        if (! $account) {
            flash()->error(__('admin.warehouse_login_account_missing'));

            return redirect()->route('admin.warehouses.edit', $warehouse);
        }

        Auth::guard(PanelAuth::GUARD_TAJIKISTAN)->login($account);

        if ($request->hasSession()) {
            $request->session()->put('warehouse_impersonated_by.'.PanelAuth::GUARD_TAJIKISTAN, [
                'super_admin_id' => $superAdmin->id,
                'super_admin_name' => $superAdmin->name,
                'warehouse_id' => $warehouse->id,
                'warehouse_name' => $warehouse->warehouse_name,
            ]);
        }

        LoginLog::recordSuccess($account, PanelAuth::GUARD_TAJIKISTAN, $account->username ?: $account->email, $request);

        Log::info('Super Admin logged in with Tajikistan warehouse.', [
            'super_admin_id' => $superAdmin->id,
            'warehouse_id' => $warehouse->id,
            'warehouse_admin_id' => $account->id,
        ]);

        return redirect()->route('tajikistan.orders.index');
    }

    public function loginChina(Request $request): RedirectResponse
    {
        /** @var Admin $superAdmin */
        $superAdmin = PanelAuth::adminUser();
        $account = $this->loginAccounts->findChinaAccount();

        if (! $account) {
            flash()->error(__('admin.warehouse_login_account_missing'));

            return redirect()->route('admin.settings.china-warehouse-login');
        }

        Auth::guard(PanelAuth::GUARD_CHINA)->login($account);

        if ($request->hasSession()) {
            $request->session()->put('warehouse_impersonated_by.'.PanelAuth::GUARD_CHINA, [
                'super_admin_id' => $superAdmin->id,
                'super_admin_name' => $superAdmin->name,
                'warehouse_name' => 'China Warehouse',
            ]);
        }

        LoginLog::recordSuccess($account, PanelAuth::GUARD_CHINA, $account->username ?: $account->email, $request);

        Log::info('Super Admin logged in with China warehouse.', [
            'super_admin_id' => $superAdmin->id,
            'china_admin_id' => $account->id,
        ]);

        return redirect()->route('china.orders.index');
    }
}
