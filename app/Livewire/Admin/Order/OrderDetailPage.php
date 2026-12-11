<?php

namespace App\Livewire\Admin\Order;

use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Services\Elim\ElimOrderApiService;
use App\Services\Order\CustomerOrderLifecycleService;
use App\Services\Order\OrderProfitAnalytics;
use App\Services\Order\OrderStatusService;
use App\Services\Warehouse\ShipmentCargoTrackingCalculator;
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
        'shipment',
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

    public bool $trackingLoaded = false;

    public ?string $trackingError = null;

    public function loadElimTracking(ElimOrderApiService $elimOrders): void
    {
        $this->fetchElimLogistics($elimOrders, silent: true);
    }

    public function fetchElimLogistics(ElimOrderApiService $elimOrders, bool $silent = false): void
    {
        if (! $this->order->elim_order_id || $this->order->is_demo_order || ! in_array($this->order->platform, ['taobao', '1688'], true)) {
            $this->trackingLoaded = true;

            return;
        }

        $this->trackingError = null;
        $packageId = trim($this->logisticsPackageId) !== '' ? trim($this->logisticsPackageId) : null;

        if ($this->order->platform === 'taobao' && $packageId === null) {
            $summary = $this->elimDetailSummary();
            $packageId = $summary['package_ids'][0] ?? null;
        }

        try {
            if ($this->order->platform === 'taobao' && $packageId === null) {
                $this->elimLogistics = [];
                $this->trackingLoaded = true;

                return;
            }

            $response = $elimOrders->logisticDetail($this->order->elim_order_id, $packageId, 'en');
            $this->elimLogistics = is_array($response['data'] ?? null) ? $response['data'] : $response;
            $this->trackingLoaded = true;

            if (! $silent) {
                flash()->success('Elim tracking updated.');
            }
        } catch (\Throwable $exception) {
            // Fall back to embedded 1688 logistics inside elim_detail_snapshot if available.
            $detailSnapshot = is_array($this->order->elim_detail_snapshot) ? $this->order->elim_detail_snapshot : [];
            $detailData = is_array($detailSnapshot['data'] ?? null) ? $detailSnapshot['data'] : $detailSnapshot;
            $fallback = $detailData['logistics']['logistics_info']
                ?? $detailData['logistics_info']
                ?? $detailData['logistics']
                ?? null;

            if (is_array($fallback) && $fallback !== []) {
                $this->elimLogistics = $fallback;
            } else {
                $this->trackingError = $exception->getMessage();
            }

            $this->trackingLoaded = true;

            if (! $silent && $this->trackingError !== null) {
                flash()->error($this->trackingError);
            }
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
        $sellerData = is_array($merged['seller'] ?? null)
            ? $merged['seller']
            : (is_array($merged['shop'] ?? null) ? $merged['shop'] : []);
        $receiverData = is_array($merged['receiver_address'] ?? null)
            ? $merged['receiver_address']
            : (is_array($this->order->receiver_address) ? $this->order->receiver_address : []);
        $shippingAddressData = is_array($merged['shipping_address'] ?? null)
            ? $merged['shipping_address']
            : $receiverData;

        return [
            'has_snapshot' => $detailData !== [] || $createData !== [],
            'elim_order_id' => $this->order->elim_order_id,
            'platform_order_id' => $merged['platform_order_id'] ?? $merged['external_order_id'] ?? $merged['source_order_id'] ?? null,
            'client_order_id' => $merged['client_order_id'] ?? null,
            'alipay_trade_no' => $merged['alipay_trade_no'] ?? $merged['trade_no'] ?? $merged['payment_trade_no'] ?? null,
            'payment_window' => $merged['payment_window'] ?? $merged['pay_timeout'] ?? null,
            'elim_status' => $this->order->resolvedElimStatus(),
            'payment_status' => $merged['payment_status'] ?? $this->order->payment_status,
            'platform_payment_status' => $merged['platform_payment_status'] ?? null,
            'seller_name' => $merged['seller_name'] ?? $merged['shop_name'] ?? ($sellerData['name'] ?? $sellerData['company_name'] ?? null),
            'seller' => [
                'name' => $sellerData['name'] ?? $merged['seller_name'] ?? $merged['seller_contact_name'] ?? null,
                'company' => $sellerData['company'] ?? $sellerData['company_name'] ?? $merged['seller_company'] ?? $merged['shop_name'] ?? null,
                'mobile' => $sellerData['mobile'] ?? $merged['seller_mobile'] ?? null,
                'phone' => $sellerData['phone'] ?? $merged['seller_phone'] ?? null,
                'chat' => $sellerData['chat'] ?? $sellerData['im_in_platform'] ?? $merged['seller_im'] ?? null,
                'seller_id' => $sellerData['seller_id'] ?? $sellerData['id'] ?? $merged['seller_id'] ?? null,
            ],
            'receiver' => [
                'name' => $receiverData['name'] ?? $receiverData['full_name'] ?? null,
                'mobile' => $receiverData['mobile'] ?? $receiverData['phone'] ?? null,
                'address' => collect([
                    $receiverData['province'] ?? null,
                    $receiverData['city'] ?? null,
                    $receiverData['area'] ?? $receiverData['district'] ?? null,
                    $receiverData['town'] ?? null,
                    $receiverData['address'] ?? null,
                ])->filter(fn ($v) => is_string($v) && trim($v) !== '')->implode(' '),
            ],
            'shipping_address' => [
                'contact' => trim(implode('  ', array_filter([
                    $shippingAddressData['name'] ?? $shippingAddressData['full_name'] ?? null,
                    $shippingAddressData['mobile'] ?? $shippingAddressData['phone'] ?? null,
                ]))),
                'address' => collect([
                    $shippingAddressData['province'] ?? null,
                    $shippingAddressData['city'] ?? null,
                    $shippingAddressData['area'] ?? $shippingAddressData['district'] ?? null,
                    $shippingAddressData['town'] ?? null,
                    $shippingAddressData['address'] ?? null,
                ])->filter(fn ($v) => is_string($v) && trim($v) !== '')->implode(' '),
                'postal_code' => $shippingAddressData['postal_code'] ?? $shippingAddressData['zip_code'] ?? $shippingAddressData['post_code'] ?? null,
                'area_code' => $shippingAddressData['area_code'] ?? $shippingAddressData['district_code'] ?? null,
            ],
            'tracking_numbers' => $trackingNumbers,
            'package_ids' => $packageIds,
            'elim_total_cny' => isset($merged['total_amount_cny'])
                ? (float) $merged['total_amount_cny']
                : (isset($merged['total_amount']) ? (float) $merged['total_amount'] : null),
            'created_at' => $merged['created_at'] ?? null,
            'updated_at' => $merged['updated_at'] ?? null,
            'paid_at' => $merged['paid_at'] ?? $this->order->paid_at?->toIso8601String(),
            'delivered_at' => $merged['delivered_at'] ?? $merged['completed_at'] ?? null,
            'last_webhook_event' => $lastWebhook['event'] ?? null,
            'last_webhook_at' => $lastWebhook['created_at'] ?? null,
            'raw_snapshot' => $detailSnapshot !== [] ? $detailSnapshot : $createSnapshot,
        ];
    }

    /**
     * Normalize Elim logistics payload into clean packages & chronological steps (newest first).
     *
     * @return list<array{carrier: ?string, tracking_number: ?string, status: ?string, latest_step: ?string, steps: list<array{time: ?string, description: string, location: ?string}>}>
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
        } elseif (is_array($raw['logistics_info'] ?? null)) {
            $candidates = $raw['logistics_info'];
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

            $rawSteps = $pkg['logistics_trace']
                ?? $pkg['traces']
                ?? $pkg['steps']
                ?? $pkg['logistics_steps']
                ?? $pkg['events']
                ?? $pkg['detail']
                ?? [];

            $steps = [];
            if (is_array($rawSteps)) {
                foreach ($rawSteps as $step) {
                    if (! is_array($step)) {
                        continue;
                    }
                    $desc = trim((string) ($step['desc_en'] ?? $step['desc'] ?? $step['description'] ?? $step['context'] ?? $step['remark'] ?? $step['message'] ?? $step['status_desc'] ?? ''));
                    $time = trim((string) ($step['time'] ?? $step['accept_time'] ?? $step['acceptTime'] ?? $step['created_at'] ?? $step['date'] ?? ''));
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

            // Sort newest first when timestamps are present.
            usort($steps, static function (array $a, array $b): int {
                $ta = $a['time'] ? strtotime($a['time']) : false;
                $tb = $b['time'] ? strtotime($b['time']) : false;
                if ($ta === false || $tb === false) {
                    return 0;
                }

                return $tb <=> $ta;
            });

            $carrier = $pkg['carrier'] ?? $pkg['logistics_company'] ?? $pkg['company_name'] ?? $pkg['express_company'] ?? $pkg['cp_name'] ?? null;
            $tracking = $pkg['tracking_number'] ?? $pkg['mail_no'] ?? $pkg['waybill_no'] ?? $pkg['logistics_bill_no'] ?? $pkg['tracking_no'] ?? null;
            $status = $pkg['status'] ?? $pkg['logistics_status'] ?? null;

            if ($carrier || $tracking || $steps !== []) {
                $packages[] = [
                    'carrier' => is_scalar($carrier) ? (string) $carrier : null,
                    'tracking_number' => is_scalar($tracking) ? (string) $tracking : null,
                    'status' => is_scalar($status) ? (string) $status : null,
                    'latest_step' => $steps[0]['description'] ?? (is_scalar($status) ? (string) $status : null),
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
            'cargoTracking' => app(ShipmentCargoTrackingCalculator::class)->forOrder($this->order),
        ])->title('Order #'.$this->order->id);
    }
}
