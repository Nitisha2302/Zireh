<?php

namespace App\Livewire\Admin\Shipment;

use App\Models\Shipment;
use App\Services\Order\OrderStatusService;
use App\Services\Warehouse\ShipmentService;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts::admin', ['title' => 'Shipments'])]
class ShipmentListPage extends Component
{
    use WithPagination;

    protected string $paginationTheme = 'bootstrap';

    public string $search = '';

    public string $statusFilter = '';

    public string $stageFilter = '';

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingStageFilter(): void
    {
        $this->resetPage();
    }

    public function render(ShipmentService $shipmentService, OrderStatusService $orderStatusService)
    {
        return view('livewire.admin.shipment.shipment-list-page', [
            'shipments' => $shipmentService->paginateAllShipments(
                $this->search,
                $this->statusFilter,
                $this->stageFilter,
            ),
            'statusOptions' => $orderStatusService->listActiveForManualUpdate(),
            'stageOptions' => Shipment::TRACKING_STAGES,
        ])->title(__('admin.shipment_management'));
    }
}
