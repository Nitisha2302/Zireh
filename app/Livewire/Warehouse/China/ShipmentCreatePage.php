<?php

namespace App\Livewire\Warehouse\China;

use App\Models\Admin;
use App\Models\OrderStatus;
use App\Models\Shipment;
use App\Services\Order\OrderStatusService;
use App\Services\Warehouse\ShipmentService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts::china-warehouse', ['title' => 'Create Shipment'])]
class ShipmentCreatePage extends Component
{
    public string $shipmentCode = '';

    public string $statusCode = OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE;

    public int|string $chinaToBorderDays = Shipment::DEFAULT_CHINA_TO_BORDER_DAYS;

    public int|string $borderToWarehouseDays = Shipment::DEFAULT_BORDER_TO_WAREHOUSE_DAYS;

    public string $notes = '';

    public string $orderSearch = '';

    /** @var list<int|string> */
    public array $selectedOrderIds = [];

    public function toggleOrder(int $orderId): void
    {
        if ($orderId <= 0) {
            return;
        }

        $currentIds = array_map('intval', $this->selectedOrderIds);

        if (in_array($orderId, $currentIds, true)) {
            $this->selectedOrderIds = array_values(array_filter(
                $currentIds,
                fn (int $id): bool => $id !== $orderId
            ));

            return;
        }

        $currentIds[] = $orderId;
        $this->selectedOrderIds = array_values(array_unique($currentIds));
    }

    public function toggleSelectAllVisible(ShipmentService $shipmentService): void
    {
        $visibleIds = $shipmentService
            ->listUnassignedOrders($this->orderSearch !== '' ? $this->orderSearch : null)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($visibleIds === []) {
            return;
        }

        $currentIds = array_map('intval', $this->selectedOrderIds);
        $allVisibleSelected = count(array_diff($visibleIds, $currentIds)) === 0;

        if ($allVisibleSelected) {
            $this->selectedOrderIds = array_values(array_diff($currentIds, $visibleIds));

            return;
        }

        $this->selectedOrderIds = array_values(array_unique(array_merge($currentIds, $visibleIds)));
    }

    public function removeSelectedOrder(int $orderId): void
    {
        $this->selectedOrderIds = array_values(array_filter(
            array_map('intval', $this->selectedOrderIds),
            fn (int $id): bool => $id !== $orderId
        ));
    }

    public function clearSelection(): void
    {
        $this->selectedOrderIds = [];
    }

    public function save(ShipmentService $shipmentService)
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();

        if (! $admin->canAccessChinaWarehousePanel()) {
            abort(403);
        }

        try {
            $shipment = $shipmentService->createShipment($admin, [
                'shipment_code' => $this->shipmentCode,
                'status' => $this->statusCode,
                'china_to_border_days' => (int) $this->chinaToBorderDays,
                'border_to_warehouse_days' => (int) $this->borderToWarehouseDays,
                'notes' => $this->notes,
                'order_ids' => array_map('intval', $this->selectedOrderIds),
            ]);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        flash()->success(__('admin.shipment_created'));

        return $this->redirect(route('china.shipments.show', $shipment), navigate: true);
    }

    public function render(ShipmentService $shipmentService, OrderStatusService $orderStatusService)
    {
        $allUnassignedOrders = $shipmentService->listUnassignedOrders();
        $visibleOrders = $this->orderSearch !== ''
            ? $shipmentService->listUnassignedOrders($this->orderSearch)
            : $allUnassignedOrders;

        $selectedIds = array_map('intval', $this->selectedOrderIds);
        $visibleIds = $visibleOrders->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $allVisibleSelected = $visibleIds !== [] && count(array_diff($visibleIds, $selectedIds)) === 0;

        return view('livewire.warehouse.china.shipment-create-page', [
            'unassignedOrders' => $visibleOrders,
            'totalUnassignedCount' => $allUnassignedOrders->count(),
            'selectedOrders' => $allUnassignedOrders->whereIn('id', $selectedIds)->values(),
            'selectedIds' => $selectedIds,
            'allVisibleSelected' => $allVisibleSelected,
            'statusOptions' => $orderStatusService->listActiveForWarehouseUpdate(),
        ])->title(__('admin.create_shipment'));
    }
}
