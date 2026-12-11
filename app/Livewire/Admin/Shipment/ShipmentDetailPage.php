<?php

namespace App\Livewire\Admin\Shipment;

use App\Livewire\Concerns\ManagesShipmentCargoTracking;
use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Models\Shipment;
use App\Services\Order\OrderStatusService;
use App\Services\Warehouse\ShipmentService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts::admin', ['title' => 'Shipment Details'])]
class ShipmentDetailPage extends Component
{
    use ManagesShipmentCargoTracking;

    public Shipment $shipment;

    public string $statusCode = '';

    public string $orderToAdd = '';

    public function mount(Shipment $shipment): void
    {
        $this->reloadTrackingShipment($shipment);
        $this->statusCode = $this->shipment->status;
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
        $this->statusCode = $this->shipment->status;
    }

    protected function allowsUnlockedTrackingOverride(): bool
    {
        return true;
    }

    public function updateStatus(ShipmentService $shipmentService): void
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();

        $this->validate([
            'statusCode' => ['required', 'string', 'max:50'],
        ]);

        try {
            $updated = $shipmentService->updateShipmentStatus($this->shipment, $this->statusCode, $admin);
            $this->reloadTrackingShipment($updated);
            $this->syncTrackingFieldsFromShipment();
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        flash()->success(__('admin.shipment_status_updated'));
    }

    public function addOrderToShipment(ShipmentService $shipmentService): void
    {
        if ($this->orderToAdd === '') {
            return;
        }

        try {
            $updated = $shipmentService->attachOrders($this->shipment, [(int) $this->orderToAdd]);
            $this->reloadTrackingShipment($updated);
            $this->orderToAdd = '';
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        flash()->success(__('admin.shipment_order_added'));
    }

    public function removeOrderFromShipment(int $orderId, ShipmentService $shipmentService): void
    {
        $order = CustomerOrder::query()->findOrFail($orderId);

        try {
            $updated = $shipmentService->detachOrder($this->shipment, $order);
            $this->reloadTrackingShipment($updated);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        flash()->success(__('admin.shipment_order_removed'));
    }

    public function render(ShipmentService $shipmentService, OrderStatusService $orderStatusService)
    {
        return view('livewire.admin.shipment.shipment-detail-page', [
            'statusOptions' => $orderStatusService->listActiveForWarehouseUpdate(),
            'unassignedOrders' => $this->shipment->isStatusUpdateLocked()
                ? collect()
                : $shipmentService->listUnassignedOrders(),
            'isLocked' => $this->shipment->isStatusUpdateLocked(),
            'canEditTracking' => $this->canEditTracking(),
            'cargoTrackingPreview' => $this->cargoTrackingPreview(),
        ])->title(__('admin.shipment').' '.$this->shipment->shipment_code);
    }
}
