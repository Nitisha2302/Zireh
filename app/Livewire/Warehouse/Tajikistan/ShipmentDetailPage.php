<?php

namespace App\Livewire\Warehouse\Tajikistan;

use App\Livewire\Concerns\ManagesShipmentCargoTracking;
use App\Models\Admin;
use App\Models\Shipment;
use App\Services\Warehouse\ShipmentService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts::tajikistan-warehouse', ['title' => 'Tajikistan Shipment Details'])]
class ShipmentDetailPage extends Component
{
    use ManagesShipmentCargoTracking;

    public Shipment $shipment;

    public function mount(Shipment $shipment, ShipmentService $shipmentService): void
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();
        $shipmentService->ensureTajikistanShipmentAccessible($admin, $shipment);

        $this->reloadTrackingShipment($shipment);
        $this->syncTrackingFieldsFromShipment();
    }

    protected function trackingShipment(): Shipment
    {
        return $this->shipment;
    }

    protected function reloadTrackingShipment(Shipment $shipment): void
    {
        $this->shipment = $shipment->load([
            'orderStatus',
            'createdByAdmin',
            'receivedByAdmin',
            'orders.user',
            'orders.orderStatus',
            'orders.warehouse',
        ]);
    }

    public function markReceived(ShipmentService $shipmentService): void
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();
        $shipmentService->ensureTajikistanShipmentAccessible($admin, $this->shipment);

        try {
            $updated = $shipmentService->markReceivedInTajikistan($this->shipment, $admin);
            $this->reloadTrackingShipment($updated);
            $this->syncTrackingFieldsFromShipment();
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        flash()->success(__('admin.shipment_received_in_tajikistan_success'));
    }

    public function render()
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();

        $orders = $this->shipment->orders;
        if ($admin->isTajikistanWarehouseStaff()) {
            $orders = $orders->where('warehouse_id', $admin->warehouse_id)->values();
        }

        return view('livewire.warehouse.tajikistan.shipment-detail-page', [
            'orders' => $orders,
            'isLocked' => $this->shipment->isStatusUpdateLocked(),
            'assignedWarehouse' => $admin->warehouse,
            'canEditTracking' => $this->canEditTracking(),
            'cargoTrackingPreview' => $this->cargoTrackingPreview(),
        ])->title(__('admin.shipment').' '.$this->shipment->shipment_code);
    }
}
