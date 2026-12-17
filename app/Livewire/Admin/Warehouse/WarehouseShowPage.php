<?php

namespace App\Livewire\Admin\Warehouse;

use App\Models\Warehouse;
use App\Services\Admin\WarehouseLoginAccountService;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts::admin', ['title' => 'Warehouse Details'])]
class WarehouseShowPage extends Component
{
    public Warehouse $warehouse;

    public function mount(Warehouse $warehouse): void
    {
        $this->warehouse = $warehouse->load('workingHours');
    }

    public function render(WarehouseLoginAccountService $loginAccounts)
    {
        return view('livewire.admin.warehouse.warehouse-show-page', [
            'statuses' => Warehouse::statuses(),
            'hasLoginAccount' => $loginAccounts->findTajikistanAccount($this->warehouse) !== null,
        ])->title($this->warehouse->warehouse_name);
    }
}
