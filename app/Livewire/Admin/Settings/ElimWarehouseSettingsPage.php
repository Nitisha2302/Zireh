<?php

namespace App\Livewire\Admin\Settings;

use App\Helpers\SettingHelper;
use App\Livewire\Admin\Warehouse\Concerns\ManagesWarehouseLocation;
use App\Models\ChinaWarehouse;
use App\Models\Setting;
use App\Services\Admin\WarehouseLoginAccountService;
use App\Support\Elim\ElimWarehouseAddress;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts::admin', ['title' => 'China Warehouses (Elim)'])]
class ElimWarehouseSettingsPage extends Component
{
    use ManagesWarehouseLocation;

    public ?int $editingId = null;

    public bool $showForm = false;

    public string $label = '';

    public string $name = '';

    public string $phone = '';

    public string $mobile = '';

    public string $address = '';

    public string $province = '';

    public string $city = '';

    public string $area = '';

    public string $town = '';

    public bool $is_default = true;

    public bool $is_active = true;

    public function mount(): void
    {
        if (ChinaWarehouse::query()->count() === 0) {
            $this->openCreateForm(prefillDefault: true);
        }
    }

    public function openCreateForm(bool $prefillDefault = false): void
    {
        $this->resetValidation();
        $this->editingId = null;
        $this->showForm = true;

        $defaults = $prefillDefault ? ElimWarehouseAddress::DEFAULT_RECEIVER_ADDRESS : [];
        $this->label = $prefillDefault ? 'Yiwu Main Warehouse' : '';
        $this->name = (string) ($defaults['name'] ?? '');
        $this->phone = (string) ($defaults['phone'] ?? '');
        $this->mobile = (string) ($defaults['mobile'] ?? '');
        $this->province = (string) ($defaults['province'] ?? '');
        $this->city = (string) ($defaults['city'] ?? '');
        $this->area = (string) ($defaults['area'] ?? '');
        $this->town = (string) ($defaults['town'] ?? '');
        $this->address = (string) ($defaults['address'] ?? '');
        $this->fillLocationFromCoordinates(
            $prefillDefault ? ChinaWarehouse::DEFAULT_LATITUDE : null,
            $prefillDefault ? ChinaWarehouse::DEFAULT_LONGITUDE : null,
        );
        $this->is_default = ChinaWarehouse::query()->count() === 0;
        $this->is_active = true;
    }

    public function edit(int $id): void
    {
        $warehouse = ChinaWarehouse::query()->findOrFail($id);
        $this->resetValidation();
        $this->editingId = $warehouse->id;
        $this->showForm = true;
        $this->label = $warehouse->label;
        $this->name = $warehouse->name;
        $this->phone = $warehouse->phone;
        $this->mobile = $warehouse->mobile;
        $this->province = $warehouse->province;
        $this->city = $warehouse->city;
        $this->area = $warehouse->area;
        $this->town = (string) ($warehouse->town ?? '');
        $this->address = $warehouse->address;
        $this->fillLocationFromCoordinates($warehouse->latitude, $warehouse->longitude);
        $this->is_default = (bool) $warehouse->is_default;
        $this->is_active = (bool) $warehouse->is_active;
    }

    public function cancelForm(): void
    {
        $this->resetValidation();
        $this->editingId = null;
        $this->showForm = false;
    }

    public function save(): void
    {
        $this->normalizeLocationInputs();

        $validated = $this->validate(array_merge([
            'label' => ['required', 'string', 'max:150'],
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:30'],
            'mobile' => ['required', 'string', 'max:30'],
            'address' => ['required', 'string', 'max:500'],
            'province' => ['required', 'string', 'max:120'],
            'city' => ['required', 'string', 'max:120'],
            'area' => ['required', 'string', 'max:120'],
            'town' => ['nullable', 'string', 'max:120'],
            'is_default' => ['boolean'],
            'is_active' => ['boolean'],
        ], $this->locationRules()));

        $makeDefault = $this->is_default || ChinaWarehouse::query()->count() === 0;
        $isActive = $makeDefault ? true : $this->is_active;
        $coords = $this->mapValidatedLocation($validated);

        $warehouse = DB::transaction(function () use ($makeDefault, $isActive, $coords): ChinaWarehouse {
            $attributes = [
                'label' => trim($this->label),
                'name' => trim($this->name),
                'phone' => trim($this->phone),
                'mobile' => trim($this->mobile),
                'province' => trim($this->province),
                'city' => trim($this->city),
                'area' => trim($this->area),
                'town' => trim($this->town) !== '' ? trim($this->town) : null,
                'address' => trim($this->address),
                'latitude' => $coords['latitude'],
                'longitude' => $coords['longitude'],
                'is_default' => $makeDefault,
                'is_active' => $isActive,
            ];

            if ($this->editingId !== null) {
                $record = ChinaWarehouse::query()->findOrFail($this->editingId);
                $record->update($attributes);
            } else {
                $record = ChinaWarehouse::query()->create($attributes);
            }

            if ($makeDefault) {
                $record->markAsDefault();
            }

            return $record;
        });

        $this->editingId = null;
        $this->showForm = false;
        flash()->success("China warehouse \"{$warehouse->label}\" saved successfully.");
    }

    public function setDefault(int $id): void
    {
        $warehouse = ChinaWarehouse::query()->findOrFail($id);
        $warehouse->markAsDefault();

        flash()->success("\"{$warehouse->label}\" is now the default China warehouse for all Elim orders.");
    }

    public function delete(int $id): void
    {
        $warehouse = ChinaWarehouse::query()->findOrFail($id);
        $wasDefault = $warehouse->is_default;
        $label = $warehouse->label;
        $warehouse->delete();

        if ($wasDefault) {
            $next = ChinaWarehouse::query()->where('is_active', true)->orderBy('id')->first();
            if ($next !== null) {
                $next->markAsDefault();
            } else {
                Setting::query()->where('key', ElimWarehouseAddress::SETTING_KEY)->delete();
                SettingHelper::clearCache();
            }
        }

        if ($this->editingId === $id) {
            $this->cancelForm();
        }

        flash()->success("China warehouse \"{$label}\" deleted.");
    }

    public function render(WarehouseLoginAccountService $loginAccounts)
    {
        return view('livewire.admin.settings.elim-warehouse-settings-page', [
            'warehouses' => ChinaWarehouse::query()
                ->orderByDesc('is_default')
                ->orderByDesc('is_active')
                ->orderBy('id')
                ->get(),
            'hasChinaLoginAccount' => $loginAccounts->findChinaAccount() !== null,
        ])->title('China Warehouses (Elim)');
    }
}
