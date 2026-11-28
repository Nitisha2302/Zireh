<?php

namespace App\Livewire\Admin\Order;

use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Services\Elim\ElimOrderApiService;
use App\Services\Order\CustomerOrderLifecycleService;
use App\Services\Order\OrderProfitAnalytics;
use App\Services\Order\OrderStatusService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts::admin', ['title' => 'Order Details'])]
class OrderDetailPage extends Component
{
    public CustomerOrder $order;

    public string $statusCode = '';

    public string $logisticsPackageId = '';

    /** @var array<string, mixed>|null */
    public ?array $elimLogistics = null;

    public function mount(CustomerOrder $order): void
    {
        $this->order = $order->load(['user', 'items', 'commissionSlab', 'orderStatus', 'warehouse', 'shippingMethod', 'refunds']);
        $this->statusCode = $order->status;
    }

    public function updateStatus(OrderStatusService $orderStatusService): void
    {
        $this->validate([
            'statusCode' => ['required', 'string', 'max:50'],
        ]);

        try {
            $this->order = $orderStatusService->updateOrderStatus($this->order, $this->statusCode)
                ->load(['user', 'items', 'commissionSlab', 'orderStatus', 'warehouse', 'shippingMethod', 'refunds']);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        flash()->success(__('admin.order_status_changed'));
    }

    public function cancelOrder(CustomerOrderLifecycleService $lifecycleService): void
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();

        try {
            $this->order = $lifecycleService->cancelByStaff($admin, $this->order)
                ->load(['user', 'items', 'commissionSlab', 'orderStatus', 'warehouse', 'shippingMethod', 'refunds']);
            $this->statusCode = $this->order->status;
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        flash()->success(__('admin.order_cancelled_and_refunded'));
    }

    public function syncElimOrder(CustomerOrderLifecycleService $lifecycleService): void
    {
        try {
            $this->order = $lifecycleService->syncFromElimByStaff($this->order, false)
                ->load(['user', 'items', 'commissionSlab', 'orderStatus', 'warehouse', 'shippingMethod', 'refunds']);
            $this->statusCode = $this->order->status;
            flash()->success(__('admin.elim_order_synced'));
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->getMessageBag());
        } catch (\Throwable $exception) {
            flash()->error($exception->getMessage());
        }
    }

    public function refreshElimOrder(CustomerOrderLifecycleService $lifecycleService): void
    {
        try {
            $this->order = $lifecycleService->syncFromElimByStaff($this->order, true)
                ->load(['user', 'items', 'commissionSlab', 'orderStatus', 'warehouse', 'shippingMethod', 'refunds']);
            $this->statusCode = $this->order->status;
            flash()->success(__('admin.elim_order_refreshed'));
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->getMessageBag());
        } catch (\Throwable $exception) {
            flash()->error($exception->getMessage());
        }
    }

    public function fetchElimLogistics(ElimOrderApiService $elimOrders): void
    {
        if (! $this->order->elim_order_id || $this->order->is_demo_order) {
            return;
        }

        $packageId = trim($this->logisticsPackageId) !== '' ? trim($this->logisticsPackageId) : null;

        try {
            $response = $elimOrders->logisticDetail($this->order->elim_order_id, $packageId, 'en');
            $this->elimLogistics = is_array($response['data'] ?? null) ? $response['data'] : $response;
            flash()->success('Elim logistics fetched.');
        } catch (\Throwable $exception) {
            flash()->error($exception->getMessage());
        }
    }

    public function render(OrderStatusService $orderStatusService, OrderProfitAnalytics $profitAnalytics)
    {
        return view('livewire.admin.order.order-detail-page', [
            'statusOptions' => $orderStatusService->listActiveForManualUpdate(),
            'canCancelOrder' => $this->order->isCancellable(),
            'profit' => $profitAnalytics->forOrder($this->order),
        ])->title('Order #'.$this->order->id);
    }
}
