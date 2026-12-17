<?php

namespace App\Livewire\Warehouse\Concerns;

use App\Models\Admin;
use App\Support\Auth\PanelAuth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

trait ManagesWarehouseProfile
{
    public string $currentPassword = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function updatePassword(): void
    {
        $admin = PanelAuth::userForComponent($this);

        $this->validate([
            'currentPassword' => ['required', 'string'],
            'password' => ['required', 'string', Password::min(8), 'confirmed'],
        ]);

        if (! Hash::check($this->currentPassword, $admin->password)) {
            $this->addError('currentPassword', __('admin.current_password_incorrect'));

            return;
        }

        $admin->update([
            'password' => Hash::make($this->password),
        ]);

        $this->reset(['currentPassword', 'password', 'password_confirmation']);

        flash()->success(__('admin.password_updated'));
    }

    protected function renderProfile(string $panelTitle)
    {
        $admin = PanelAuth::userForComponent($this);

        return view('livewire.warehouse.profile-page', [
            'admin' => $admin?->load('warehouse.workingHours'),
            'roleLabel' => Admin::roles()[$admin?->role] ?? '',
            'panelTitle' => $panelTitle,
        ])->title(__('admin.my_profile'));
    }
}
