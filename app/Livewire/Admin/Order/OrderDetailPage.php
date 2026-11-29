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

    /** @var list<string> */
    private const ORDER_RELATIONS = [
        'user',
        'items',
        'commissionSlab',
        'orderStatus',
        'warehouse',
        'shippingMethod',
        'refunds',
        'walletTransaction',
        'cancellationRefundTransaction',
        'statusHistories',
    ];

    public function mount(CustomerOrder $order): void
    {
        $this->order = $order->load(self::ORDER_RELATIONS);
        $this->statusCode = $order->status;
    }

    public function updateStatus(OrderStatusService $orderStatusService): void
    {
        $this->validate([
            'statusCode' => ['required', 'string', 'max:50'],
        ]);

        try {
            $this->order = $orderStatusService->updateOrderStatus($this->order, $this->statusCode)
                ->load(self::ORDER_RELATIONS);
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
                ->load(self::ORDER_RELATIONS);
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
                ->load(self::ORDER_RELATIONS);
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
                ->load(self::ORDER_RELATIONS);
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

    /**
     * Extract structured, human-readable Elim Order API fields from stored snapshots.
     *
     * @return array<string, mixed>
     */
    protected function elimDetailSummary(): array
    {
        $detailSnapshot = is_array($this->order->elim_detail_snapshot) ? $this->order->elim_detail_snapshot : [];
        $createSnapshot = is_array($this->order->elim_create_snapshot) ? $this->order->elim_create_snapshot : [];
        $detailData = is_array($detailSnapshot['data'] ?? null) ? $detailSnapshot['data'] : $detailSnapshot;
        $createData = is_array($createSnapshot['data'] ?? null) ? $createSnapshot['data'] : $createSnapshot;
        $merged = array_merge($createData, $detailData);

        $trackingNumbers = [];
        foreach ([$merged['tracking_numbers'] ?? null, $merged['logistics_bill_no'] ?? null, $this->order->parcel_tracking_id] as $candidate) {
            if (is_array($candidate)) {
                foreach ($candidate as $item) {
                    if (is_scalar($item) && trim((string) $item) !== '') {
                        $trackingNumbers[] = trim((string) $item);
                    }
                }
            } elseif (is_scalar($candidate) && trim((string) $candidate) !== '') {
                $trackingNumbers[] = trim((string) $candidate);
            }
        }
        $trackingNumbers = array_values(array_unique($trackingNumbers));

        $packageIds = [];
        foreach ([$merged['package_ids'] ?? null, $merged['packages'] ?? null, $merged['logistics'] ?? null] as $source) {
            if (! is_array($source)) {
                continue;
            }
            foreach ($source as $entry) {
                if (is_scalar($entry) && trim((string) $entry) !== '') {
                    $packageIds[] = trim((string) $entry);
                } elseif (is_array($entry)) {
                    $pid = $entry['package_id'] ?? $entry['packageId'] ?? $entry['id'] ?? null;
                    if (is_scalar($pid) && trim((string) $pid) !== '') {
                        $packageIds[] = trim((string) $pid);
                    }
                }
            }
        }
        $packageIds = array_values(array_unique($packageIds));

        $lastWebhook = is_array($detailSnapshot['_last_webhook'] ?? null) ? $detailSnapshot['_last_webhook'] : null;

        return [
            'has_snapshot' => $detailData !== [] || $createData !== [],
            'elim_order_id' => $this->order->elim_order_id,
            'platform_order_id' => $merged['platform_order_id'] ?? $merged['external_order_id'] ?? $merged['source_order_id'] ?? null,
            'client_order_id' => $merged['client_order_id'] ?? null,
            'elim_status' => $this->order->resolvedElimStatus(),
            'payment_status' => $merged['payment_status'] ?? $this->order->payment_status,
            'platform_payment_status' => $merged['platform_payment_status'] ?? null,
            'seller_name' => $merged['seller_name'] ?? $merged['shop_name'] ?? data_get($merged, 'shop.name') ?? null,
            'tracking_numbers' => $trackingNumbers,
            'package_ids' => $packageIds,
            'elim_total_cny' => isset($merged['total_amount_cny'])
                ? (float) $merged['total_amount_cny']
                : (isset($merged['total_amount']) ? (float) $merged['total_amount'] : null),
            'created_at' => $merged['created_at'] ?? null,
            'updated_at' => $merged['updated_at'] ?? null,
            'paid_at' => $merged['paid_at'] ?? $this->order->paid_at?->toIso8601String(),
            'last_webhook_event' => $lastWebhook['event'] ?? null,
            'last_webhook_at' => $lastWebhook['created_at'] ?? null,
            'raw_snapshot' => $detailSnapshot !== [] ? $detailSnapshot : $createSnapshot,
        ];
    }

    /**
     * Normalize Elim logistics payload into clean packages & chronological steps for Blade.
     *
     * @return list<array{carrier: ?string, tracking_number: ?string, status: ?string, steps: list<array{time: ?string, description: string, location: ?string}>}>
     */
    protected function normalizedLogisticsPackages(): array
    {
        if (! is_array($this->elimLogistics)) {
            return [];
        }

        $raw = $this->elimLogistics;
        $candidates = [];

        if (array_is_list($raw)) {
            $candidates = $raw;
        } elseif (is_array($raw['packages'] ?? null)) {
            $candidates = $raw['packages'];
        } elseif (is_array($raw['list'] ?? null)) {
            $candidates = $raw['list'];
        } else {
            $candidates = [$raw];
        }

        $packages = [];
        foreach ($candidates as $pkg) {
            if (! is_array($pkg)) {
                continue;
            }

            $rawSteps = $pkg['traces'] ?? $pkg['steps'] ?? $pkg['logistics_steps'] ?? $pkg['events'] ?? $pkg['detail'] ?? [];
            $steps = [];
            if (is_array($rawSteps)) {
                foreach ($rawSteps as $step) {
                    if (! is_array($step)) {
                        continue;
                    }
                    $desc = trim((string) ($step['desc'] ?? $step['description'] ?? $step['context'] ?? $step['remark'] ?? $step['message'] ?? ''));
                    $time = trim((string) ($step['time'] ?? $step['accept_time'] ?? $step['acceptTime'] ?? $step['created_at'] ?? ''));
                    $location = trim((string) ($step['location'] ?? $step['city'] ?? ''));
                    if ($desc !== '' || $time !== '') {
                        $steps[] = [
                            'time' => $time !== '' ? $time : null,
                            'description' => $desc !== '' ? $desc : '—',
                            'location' => $location !== '' ? $location : null,
                        ];
                    }
                }
            }

            $carrier = $pkg['carrier'] ?? $pkg['logistics_company'] ?? $pkg['company_name'] ?? $pkg['express_company'] ?? $pkg['cp_name'] ?? null;
            $tracking = $pkg['tracking_number'] ?? $pkg['mail_no'] ?? $pkg['waybill_no'] ?? $pkg['logistics_bill_no'] ?? null;
            $status = $pkg['status'] ?? $pkg['logistics_status'] ?? null;

            if ($carrier || $tracking || $steps !== []) {
                $packages[] = [
                    'carrier' => is_scalar($carrier) ? (string) $carrier : null,
                    'tracking_number' => is_scalar($tracking) ? (string) $tracking : null,
                    'status' => is_scalar($status) ? (string) $status : null,
                    'steps' => $steps,
                ];
            }
        }

        return $packages;
    }

    public function render(OrderStatusService $orderStatusService, OrderProfitAnalytics $profitAnalytics)
    {
        return view('livewire.admin.order.order-detail-page', [
            'statusOptions' => $orderStatusService->listActiveForManualUpdate(),
            'canCancelOrder' => $this->order->isCancellable(),
            'profit' => $profitAnalytics->forOrder($this->order),
            'elimSummary' => $this->elimDetailSummary(),
            'logisticsPackages' => $this->normalizedLogisticsPackages(),
        ])->title('Order #'.$this->order->id);
    }
}
