<?php

namespace App\Livewire\Warehouse\China;

use App\Models\Admin;
use App\Models\LoginLog;
use App\Support\Auth\PanelAuth;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Validate;
use Livewire\Component;

#[Layout('layouts::app', ['title' => 'China Warehouse Login'])]
class LoginPage extends Component
{
    #[Validate('required|string|max:255')]
    public string $login = '';

    #[Validate('required|string')]
    public string $password = '';

    public bool $remember = false;

    public function mount(): void
    {
        $admin = PanelAuth::chinaUser();

        if (! $admin instanceof Admin) {
            return;
        }

        if ($admin->isChinaWarehouseStaff()) {
            $this->redirectRoute('china.orders.index', navigate: true);
        }
    }

    public function authenticate()
    {
        $login = trim($this->login);
        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';
        $admin = Admin::query()->where($field, $login)->first();

        if (! Auth::guard(PanelAuth::GUARD_CHINA)->attempt([$field => $login, 'password' => $this->password], $this->remember)) {
            LoginLog::recordFailure('china_warehouse', $login, request(), $admin, 'Invalid credentials');
            $this->addError('login', __('admin.invalid_credentials'));

            return null;
        }

        $admin = Auth::guard(PanelAuth::GUARD_CHINA)->user();

        if ($admin->isSuperAdmin()) {
            Auth::guard(PanelAuth::GUARD_CHINA)->logout();
            $this->addError('login', __('admin.use_admin_login'));

            return null;
        }

        if ($admin->isTajikistanWarehouseStaff()) {
            Auth::guard(PanelAuth::GUARD_CHINA)->logout();
            $this->addError('login', __('admin.use_tajikistan_warehouse_login'));

            return null;
        }

        if (! $admin->isChinaWarehouseStaff()) {
            Auth::guard(PanelAuth::GUARD_CHINA)->logout();
            $this->addError('login', __('admin.invalid_credentials'));

            return null;
        }

        if (request()->hasSession()) {
            request()->session()->forget('warehouse_impersonated_by.'.PanelAuth::GUARD_CHINA);
            request()->session()->regenerate();
        }

        LoginLog::recordSuccess($admin, 'china_warehouse', $login, request());

        Log::info('China warehouse staff logged in.', ['admin_id' => $admin->id]);

        flash()->success(__('admin.welcome_back', ['name' => $admin->name]));

        return $this->redirectRoute('china.orders.index', navigate: true);
    }

    public function render()
    {
        return view('livewire.warehouse.china.login-page')
            ->title(__('admin.china_warehouse_login'));
    }
}
