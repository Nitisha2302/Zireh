<?php

namespace App\Services\Order;

use App\Exceptions\Elim\ElimRequestException;
use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Models\OrderStatus;
use App\Models\OrderStatusHistory;
use App\Models\User;
use App\Models\UserCartItem;
use App\Models\UserWallet;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Elim\ElimOrderApiService;
use App\Services\Wallet\DeliveryCashbackService;
use App\Services\Wallet\WalletService;
use App\Services\Warehouse\OrderExceptionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerOrderLifecycleService
{
    public function __construct(
        private readonly ElimOrderApiService $elimOrders,
        private readonly WalletService $walletService,
        private readonly DeliveryCashbackService $deliveryCashbackService,
        private readonly OrderCheckoutService $checkoutService,
        private readonly OrderPickupService $pickupService,
        private readonly OrderAuditLogger $auditLogger,
        private readonly OrderExceptionService $exceptionService,
    ) {}

    public function syncFromElim(User $user, CustomerOrder $order, bool $forceRefresh = false): CustomerOrder
    {
        $this->ensureOwnership($user, $order);

        return $this->performElimSync($order, $forceRefresh);
    }

    public function refreshFromElim(User $user, CustomerOrder $order): CustomerOrder
    {
        return $this->syncFromElim($user, $order, forceRefresh: true);
    }

    public function syncFromElimByStaff(CustomerOrder $order, bool $forceRefresh = false): CustomerOrder
    {
        return $this->performElimSync($order, $forceRefresh);
    }

    protected function performElimSync(CustomerOrder $order, bool $forceRefresh = false): CustomerOrder
    {
        if ($order->platform === UserCartItem::PLATFORM_JD) {
            throw ValidationException::withMessages([
                'sync' => [__('api.jd_order_sync_unavailable')],
            ]);
        }

        if ($order->is_demo_order) {
            throw ValidationException::withMessages([
                'sync' => [__('api.order_demo_sync_unavailable')],
            ]);
        }

        $this->assertHasElimOrderId($order);

        try {
            $response = $forceRefresh
                ? $this->refreshOrDetail($order->elim_order_id)
                : $this->elimOrders->detail($order->elim_order_id);
        } catch (ElimRequestException $exception) {
            $this->exceptionService->reportElimApiError(
                $order,
                $forceRefresh ? 'refreshOrder' : 'detail',
                $exception->getMessage()
            );

            throw ValidationException::withMessages([
                'sync' => [$exception->getMessage()],
            ]);
        }

        return $this->applyElimDetail($order, $response);
    }

    /**
     * POST /v1/orders/{id}/refresh is admin-only per the spec (403 for normal API accounts).
     * Fall back to GET /v1/orders/{id} so customers still receive the latest stored detail.
     */
    protected function refreshOrDetail(string $elimOrderId): array
    {
        try {
            return $this->elimOrders->refreshOrder($elimOrderId);
        } catch (ElimRequestException $exception) {
            if (! in_array($exception->getCode(), [403, 404, 405], true)) {
                throw $exception;
            }

            return $this->elimOrders->detail($elimOrderId);
        }
    }

    public function cancel(User $user, CustomerOrder $order): CustomerOrder
    {
        $this->ensureOwnership($user, $order);

        if (! $order->isCancellable()) {
            throw ValidationException::withMessages([
                'order' => [__('api.order_not_cancellable')],
            ]);
        }

        return $this->cancelAndRefund($order, null, $user);
    }

    public function cancelByStaff(Admin $admin, CustomerOrder $order): CustomerOrder
    {
        return $this->cancelAndRefund($order, $admin);
    }

    public function cancelAndRefund(CustomerOrder $order, ?Admin $admin = null, ?User $customer = null): CustomerOrder
    {
        if (! $order->isCancellable()) {
            throw ValidationException::withMessages([
                'order' => [__('admin.order_not_cancellable')],
            ]);
        }

        if (! $order->is_demo_order && $order->platform !== UserCartItem::PLATFORM_JD) {
            $this->assertHasElimOrderId($order);

            if ($order->payment_status === CustomerOrder::PAYMENT_STATUS_REQUESTED) {
                try {
                    $this->elimOrders->cancelPaymentRequest($order->elim_order_id);
                } catch (ElimRequestException) {
                    // Proceed with order cancellation even if payment request was already processed/cancelled.
                }
            }

            try {
                $this->elimOrders->cancel($order->elim_order_id);
            } catch (ElimRequestException $exception) {
                $this->exceptionService->reportElimApiError(
                    $order,
                    'cancel',
                    $exception->getMessage(),
                    [],
                    $admin
                );

                throw ValidationException::withMessages([
                    'cancel' => [$exception->getMessage()],
                ]);
            }
        }

        return DB::transaction(function () use ($order, $admin, $customer): CustomerOrder {
            $lockedOrder = CustomerOrder::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedOrder->isCancellable()) {
                throw ValidationException::withMessages([
                    'order' => [__('admin.order_already_cancelled_or_refunded')],
                ]);
            }

            $needsWalletRefund = $lockedOrder->wallet_transaction_id !== null
                || in_array($lockedOrder->payment_status, [
                    CustomerOrder::PAYMENT_STATUS_PAID,
                    CustomerOrder::PAYMENT_STATUS_REQUESTED,
                    CustomerOrder::PAYMENT_STATUS_APPROVED,
                ], true);

            $refundTransaction = null;
            $refundAmount = 0.0;

            if ($needsWalletRefund) {
                $refundAmount = $lockedOrder->paymentAmountTjs();

                if ($refundAmount <= 0) {
                    throw ValidationException::withMessages([
                        'order' => [__('admin.order_refund_amount_invalid')],
                    ]);
                }

                $description = __('admin.order_cancellation_refund_description', [
                    'id' => $lockedOrder->id,
                    'elim' => $lockedOrder->elim_order_id ?: '#'.$lockedOrder->id,
                    'method' => $lockedOrder->payment_method ?: 'unknown',
                ]);

                $refundTransaction = $this->walletService->creditOrderCancellationRefund(
                    $lockedOrder,
                    $refundAmount,
                    $description,
                    $admin
                );
            }

            $actorLabel = $customer !== null
                ? sprintf(' by customer #%d (%s)', $customer->id, $customer->name ?? $customer->phone ?? '—')
                : '';

            $this->auditLogger->withContext(
                OrderStatusHistory::SOURCE_MANUAL,
                $admin,
                ($needsWalletRefund ? 'Order cancelled and refunded' : 'Unpaid order cancelled').$actorLabel,
                array_filter([
                    'refund_amount_tjs' => $needsWalletRefund ? $refundAmount : null,
                    'cancelled_by' => $customer !== null ? 'customer' : ($admin !== null ? 'staff' : null),
                    'customer_id' => $customer?->id,
                    'detached_shipment_id' => $lockedOrder->shipment_id,
                ], fn ($value) => $value !== null),
                function () use ($lockedOrder, $refundTransaction, $needsWalletRefund, $admin): void {
                    $lockedOrder->update([
                        'status' => OrderStatus::CODE_CANCELLED,
                        'payment_status' => $needsWalletRefund
                            ? CustomerOrder::PAYMENT_STATUS_REFUNDED
                            : $lockedOrder->payment_status,
                        'cancellation_refund_transaction_id' => $refundTransaction?->id,
                        'cancelled_by_admin_id' => $admin?->id,
                        'cancelled_at' => now(),
                        // A cancelled order must not stay inside a shipment.
                        'shipment_id' => null,
                    ]);
                }
            );

            return $lockedOrder->fresh()->load([
                'items',
                'orderStatus',
                'warehouse',
                'userAddress',
                'shippingMethod',
                'user',
                'walletTransaction',
                'cancellationRefundTransaction',
                'cancelledByAdmin',
            ]);
        });
    }

    public function pickupPreview(User $user, CustomerOrder $order): array
    {
        $this->ensureOwnership($user, $order);

        $details = $this->pickupService->pickupDetailsForCustomer($order);
        $amountDue = $order->pickupPaymentAmountTjs();
        $walletBalance = $this->walletService->getBalance($user);
        $pending = $order->pickup_payment_status === CustomerOrder::PICKUP_PAYMENT_STATUS_PENDING
            && $amountDue > 0;
        $canPayWallet = $pending && $walletBalance >= $amountDue;
        $canPayOnline = $pending;

        return array_merge($details, [
            'wallet' => [
                'balance' => $walletBalance,
                'currency' => UserWallet::CURRENCY_TJS,
                'deficit_tjs' => max(0, round($amountDue - $walletBalance, 2)),
            ],
            'payment_methods' => [
                CustomerOrder::PAYMENT_METHOD_WALLET => [
                    'can_pay' => $canPayWallet,
                ],
                CustomerOrder::PAYMENT_METHOD_ONLINE => [
                    'can_pay' => $canPayOnline,
                ],
            ],
            'can_pay' => $canPayWallet || $canPayOnline,
            'cashback' => $this->deliveryCashbackService->previewForOrder($order),
        ]);
    }

    public function payPickupShipping(User $user, CustomerOrder $order, string $paymentMethod): CustomerOrder
    {
        $this->ensureOwnership($user, $order);

        if (! $order->isReadyForPickup()) {
            throw ValidationException::withMessages([
                'pickup' => [__('api.pickup_not_ready')],
            ]);
        }

        if ($order->isPickupShippingPaid()) {
            throw ValidationException::withMessages([
                'pickup_payment' => [__('api.pickup_shipping_already_paid')],
            ]);
        }

        $amountDue = $order->pickupPaymentAmountTjs();

        if ($amountDue <= 0) {
            throw ValidationException::withMessages([
                'pickup_payment' => [__('api.pickup_shipping_amount_invalid')],
            ]);
        }

        $description = 'Pickup shipping payment for order #'.$order->id;

        DB::transaction(function () use ($user, $order, $paymentMethod, $amountDue, $description): void {
            $transaction = $paymentMethod === CustomerOrder::PAYMENT_METHOD_ONLINE
                ? $this->walletService->recordPickupShippingOnlinePayment($user, $order, $amountDue, $description)
                : $this->walletService->payForPickupShipping($user, $order, $amountDue, $description);

            $order->update([
                'pickup_payment_status' => CustomerOrder::PICKUP_PAYMENT_STATUS_PAID,
                'pickup_payment_method' => $paymentMethod,
                'pickup_paid_at' => now(),
                'pickup_wallet_transaction_id' => $transaction->id,
            ]);

            $this->deliveryCashbackService->awardForDeliveryPayment($order, $amountDue, $paymentMethod);
        });

        return $order->fresh()->load([
            'items',
            'orderStatus',
            'warehouse',
            'shippingMethod',
            'pickupWalletTransaction',
            'cashbackWalletTransaction',
        ]);
    }

    public function paymentPreview(User $user, CustomerOrder $order): array
    {
        $this->ensureOwnership($user, $order);

        $amountDue = $order->paymentAmountTjs();
        $walletBalance = $this->walletService->getBalance($user);

        return [
            'order_id' => $order->id,
            'elim_order_id' => $order->elim_order_id,
            'payment_status' => $order->payment_status,
            'status' => $order->status,
            'items_subtotal_tjs' => $order->itemsSubtotalTjs(),
            'shipping_fee_cny' => (float) ($order->shipping_fee_cny ?? 0),
            'shipping_fee_tjs' => $order->shippingFeeTjs(),
            'elim_service_fee_cny' => (float) ($order->elim_service_fee_cny ?? 0),
            'elim_service_fee_tjs' => $order->elimServiceFeeTjs(),
            'exchange_rate' => (float) ($order->exchange_rate ?? 0),
            'final_amount' => $amountDue,
            'payment_method' => $order->payment_method,
            'wallet' => [
                'balance' => $walletBalance,
                'balance_tjs' => $walletBalance,
                'currency' => UserWallet::CURRENCY_TJS,
                'available_tjs' => $walletBalance,
                'deficit_tjs' => max(0, round($amountDue - $walletBalance, 2)),
            ],
            'can_pay' => in_array($order->payment_status, ['unpaid', 'rejected'], true) && $walletBalance >= $amountDue,
        ];
    }

    public function pay(User $user, CustomerOrder $order): CustomerOrder
    {
        $this->ensureOwnership($user, $order);

        if (in_array($order->payment_status, [
            CustomerOrder::PAYMENT_STATUS_PAID,
            CustomerOrder::PAYMENT_STATUS_REQUESTED,
            CustomerOrder::PAYMENT_STATUS_APPROVED,
            CustomerOrder::PAYMENT_STATUS_REFUNDED,
        ], true)) {
            throw ValidationException::withMessages([
                'payment' => [__('api.order_already_paid')],
            ]);
        }

        if ($order->status === 'unknown') {
            throw ValidationException::withMessages([
                'payment' => [__('api.order_create_unknown')],
            ]);
        }

        if ($order->status === OrderStatus::CODE_CANCELLED) {
            throw ValidationException::withMessages([
                'payment' => [__('api.order_cancelled_cannot_pay')],
            ]);
        }

        $order = $this->checkoutService->processWalletPayment($user, $order, onlyIfWalletMethod: false);

        if (! $order->is_demo_order && $order->elim_order_id) {
            try {
                return $this->applyElimDetail(
                    $order,
                    $this->elimOrders->detail($order->elim_order_id)
                )->load(['items', 'orderStatus', 'warehouse', 'userAddress', 'shippingMethod', 'walletTransaction']);
            } catch (ElimRequestException) {
                // Payment succeeded locally; return order without live sync.
            }
        }

        return $order->load(['items', 'orderStatus', 'warehouse', 'userAddress', 'shippingMethod', 'walletTransaction']);
    }

    public function requestPayment(User $user, CustomerOrder $order): CustomerOrder
    {
        $this->ensureOwnership($user, $order);

        if (in_array($order->payment_status, ['paid', 'requested', 'approved'], true)) {
            throw ValidationException::withMessages([
                'payment' => [__('api.order_already_paid')],
            ]);
        }

        if ($order->status === 'unknown') {
            throw ValidationException::withMessages([
                'payment' => [__('api.order_create_unknown')],
            ]);
        }

        if ($order->status === OrderStatus::CODE_CANCELLED) {
            throw ValidationException::withMessages([
                'payment' => [__('api.order_cancelled_cannot_pay')],
            ]);
        }

        $this->assertHasElimOrderId($order);

        $transaction = null;

        if ($order->wallet_transaction_id === null) {
            $amountDue = $order->paymentAmountTjs();
            $walletBalance = $this->walletService->getBalance($user);

            if ($walletBalance < $amountDue) {
                throw ValidationException::withMessages([
                    'wallet' => [__('api.wallet_insufficient_balance')],
                    'deficit' => [(string) max(0, round($amountDue - $walletBalance, 2))],
                ]);
            }

            $transaction = $this->walletService->payForOrder(
                $user,
                $order,
                $amountDue,
                'Payment request for order '.$order->elim_order_id
            );
        }

        try {
            $response = $this->elimOrders->requestPayment($order->elim_order_id);
        } catch (ElimRequestException $exception) {
            if ($transaction !== null) {
                $this->walletService->refundOrderPayment(
                    $transaction,
                    'Refund: Elim payment request failed for '.$order->elim_order_id
                );
            }

            if ($this->elimOrders->isInsufficientBalanceError($exception)) {
                $payload = $this->elimOrders->insufficientBalancePayload($exception);

                throw ValidationException::withMessages([
                    'elim_wallet' => [__('api.elim_purchasing_wallet_insufficient')],
                    'deficit' => [(string) $payload['deficit']],
                    'required' => [(string) $payload['required']],
                ]);
            }

            if ($this->elimOrders->isUnderReviewError($exception)) {
                throw ValidationException::withMessages([
                    'payment' => [__('api.elim_payment_under_review')],
                ]);
            }

            throw ValidationException::withMessages([
                'payment' => [$exception->getMessage()],
            ]);
        }

        $order->update([
            'payment_status' => CustomerOrder::PAYMENT_STATUS_REQUESTED,
            'wallet_transaction_id' => $transaction ? $transaction->id : $order->wallet_transaction_id,
            'elim_service_fee_cny' => $response['service_fee_cny'] ?? $order->elim_service_fee_cny,
        ]);

        return $order->fresh()->load(['items', 'orderStatus', 'warehouse', 'userAddress', 'shippingMethod', 'walletTransaction']);
    }

    public function cancelPaymentRequest(User $user, CustomerOrder $order): CustomerOrder
    {
        $this->ensureOwnership($user, $order);

        if ($order->payment_status !== CustomerOrder::PAYMENT_STATUS_REQUESTED) {
            throw ValidationException::withMessages([
                'payment' => ['Payment request can only be cancelled while in requested state.'],
            ]);
        }

        $this->assertHasElimOrderId($order);

        try {
            $this->elimOrders->cancelPaymentRequest($order->elim_order_id);
        } catch (ElimRequestException $exception) {
            // cancel-payment-request is not in the official Elim docs: no wallet change, point the customer to order cancel.
            throw ValidationException::withMessages([
                'payment' => [$this->elimOrders->isUnsupportedEndpointError($exception)
                    ? __('api.elim_payment_cancel_unsupported')
                    : $exception->getMessage()],
            ]);
        }

        return DB::transaction(function () use ($order): CustomerOrder {
            $lockedOrder = CustomerOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($lockedOrder->wallet_transaction_id !== null && $lockedOrder->walletTransaction) {
                $this->walletService->refundOrderPayment(
                    $lockedOrder->walletTransaction,
                    'Refund: Payment request withdrawn for '.$lockedOrder->elim_order_id
                );
            }

            $lockedOrder->update([
                'payment_status' => CustomerOrder::PAYMENT_STATUS_UNPAID,
                'wallet_transaction_id' => null,
            ]);

            return $lockedOrder->fresh()->load(['items', 'orderStatus', 'warehouse', 'userAddress', 'shippingMethod']);
        });
    }

    public function paymentDetail(User $user, CustomerOrder $order): array
    {
        $this->ensureOwnership($user, $order);
        $this->assertHasElimOrderId($order);

        try {
            $response = $this->elimOrders->paymentDetail($order->elim_order_id);
        } catch (ElimRequestException $exception) {
            if ($this->elimOrders->isUnsupportedEndpointError($exception)) {
                return $this->localPaymentSummary($order);
            }

            throw ValidationException::withMessages([
                'payment' => [$exception->getMessage()],
            ]);
        }

        return $response['data'] ?? $response;
    }

    /**
     * Fallback for the undocumented GET /v1/purchasing/orders/{id}/payment endpoint.
     *
     * @return array<string, mixed>
     */
    protected function localPaymentSummary(CustomerOrder $order): array
    {
        return [
            'source' => 'local',
            'order_id' => $order->elim_order_id,
            'payment_status' => $order->payment_status,
            'payment_method' => $order->payment_method,
            'paid_at' => $order->paid_at,
            'goods_amount_cny' => (float) $order->goods_subtotal_cny,
            'shipping_fee_cny' => (float) $order->shipping_fee_cny,
            'service_fee_cny' => $order->elim_service_fee_cny !== null ? (float) $order->elim_service_fee_cny : null,
            'final_amount_tjs' => $order->paymentAmountTjs(),
            'wallet_transaction_id' => $order->wallet_transaction_id,
        ];
    }

    public function logistics(User $user, CustomerOrder $order, int|string|null $packageId = null, ?string $lang = null): array
    {
        $this->ensureOwnership($user, $order);

        $packageId = $packageId === '' ? null : $packageId;

        if ($order->platform === UserCartItem::PLATFORM_1688) {
            // Spec: package_id is optional for 1688 — omit it to receive every package.
            if ($order->elim_order_id && ! $order->is_demo_order) {
                try {
                    $response = $this->elimOrders->logisticDetail($order->elim_order_id, $packageId, $lang);

                    return [
                        'platform' => UserCartItem::PLATFORM_1688,
                        'source' => 'logistic_detail',
                        'package_id' => $packageId,
                        'logistics' => $response['data'] ?? $response,
                    ];
                } catch (ElimRequestException $exception) {
                    if ($packageId !== null) {
                        throw ValidationException::withMessages([
                            'logistics' => [$exception->getMessage()],
                        ]);
                    }
                    // No package requested: fall back to the stored order-detail snapshot below.
                }
            }

            $detail = $order->elim_detail_snapshot;

            if ((! is_array($detail) || empty($detail)) && $order->elim_order_id && ! $order->is_demo_order) {
                $order = $this->syncFromElim($user, $order);
                $detail = $order->elim_detail_snapshot;
            }

            $data = is_array($detail) ? ($detail['data'] ?? $detail) : [];
            $fallbackLogistics = $data['logistics']['logistics_info']
                ?? $data['logistics_info']
                ?? $data['logistics']
                ?? [];

            return [
                'platform' => UserCartItem::PLATFORM_1688,
                'source' => 'order_detail',
                'logistics' => $fallbackLogistics,
            ];
        }

        if ($order->platform === UserCartItem::PLATFORM_JD) {
            return [
                'platform' => UserCartItem::PLATFORM_JD,
                'source' => 'local',
                'logistics' => [],
                'message' => __('api.jd_order_logistics_unavailable'),
            ];
        }

        // Taobao: auto-resolve package_id from stored Elim snapshot if caller omitted it.
        if ($packageId === null) {
            $packageId = $this->extractTaobaoPackageId($order);
        }

        if ($packageId === null) {
            throw ValidationException::withMessages([
                'package_id' => [__('api.order_logistics_package_required')],
            ]);
        }

        $this->assertHasElimOrderId($order);

        try {
            $response = $this->elimOrders->logisticDetail($order->elim_order_id, $packageId, $lang);
        } catch (ElimRequestException $exception) {
            throw ValidationException::withMessages([
                'logistics' => [$exception->getMessage()],
            ]);
        }

        return [
            'platform' => UserCartItem::PLATFORM_TAOBAO,
            'source' => 'logistic_detail',
            'package_id' => $packageId,
            'logistics' => $response['data'] ?? $response,
        ];
    }

    public function elimPurchasingWallet(): array
    {
        try {
            $response = $this->elimOrders->purchasingWallet();
        } catch (ElimRequestException $exception) {
            throw ValidationException::withMessages([
                'elim_wallet' => [$exception->getMessage()],
            ]);
        }

        $data = $response['data'] ?? $response;
        $balance = (float) ($data['balance'] ?? 0);
        $frozen = (float) ($data['frozen_balance'] ?? 0);
        $available = (float) ($data['available_balance'] ?? $data['available'] ?? max(0, $balance - $frozen));

        return [
            'balance' => $balance,
            'frozen_balance' => $frozen,
            'available' => $available,
            'available_balance' => $available,
            'total_deposited' => isset($data['total_deposited']) ? (float) $data['total_deposited'] : null,
            'total_spent' => isset($data['total_spent']) ? (float) $data['total_spent'] : null,
            'updated_at' => $data['updated_at'] ?? null,
        ];
    }

    public function elimPurchasingTransactions(array $query = []): array
    {
        try {
            $response = $this->elimOrders->purchasingTransactions($query);
        } catch (ElimRequestException $exception) {
            throw ValidationException::withMessages([
                'elim_wallet' => [$exception->getMessage()],
            ]);
        }

        return $response['data'] ?? $response;
    }

    public function elimExchangeRates(): array
    {
        try {
            $response = $this->elimOrders->exchangeRates();
        } catch (ElimRequestException $exception) {
            if ($this->elimOrders->isUnsupportedEndpointError($exception)) {
                // exchange-rates is not in the official Elim docs: fall back to our own CNY → TJS rate.
                $currency = app(CurrencyExchangeService::class);

                return array_merge($currency->meta(), [
                    'source' => 'local',
                    'rates' => [
                        ['from' => 'CNY', 'to' => 'TJS', 'rate' => $currency->getRate()],
                    ],
                ]);
            }

            throw ValidationException::withMessages([
                'exchange_rates' => [$exception->getMessage()],
            ]);
        }

        return $response['data'] ?? $response;
    }

    public function applyWebhookOrderUpdate(CustomerOrder $order, array $orderData, array $webhookPayload = []): CustomerOrder
    {
        return DB::transaction(function () use ($order, $orderData, $webhookPayload): CustomerOrder {
            $lockedOrder = CustomerOrder::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $existingSnapshot = is_array($lockedOrder->elim_detail_snapshot) ? $lockedOrder->elim_detail_snapshot : [];
            $existingData = is_array($existingSnapshot['data'] ?? null) ? $existingSnapshot['data'] : $existingSnapshot;

            $mergedData = array_merge($existingData, $orderData);
            $snapshot = [
                'data' => $mergedData,
                '_last_webhook' => [
                    'id' => $webhookPayload['id'] ?? null,
                    'event' => $webhookPayload['event'] ?? null,
                    'created_at' => $webhookPayload['created_at'] ?? null,
                    'order_updated_at' => $orderData['updated_at'] ?? null,
                ],
            ];

            $elimStatus = isset($orderData['status']) ? (string) $orderData['status'] : null;
            $paymentStatus = isset($orderData['payment_status']) ? (string) $orderData['payment_status'] : null;

            return $this->applyElimOrderState(
                $lockedOrder,
                $snapshot,
                $elimStatus,
                $paymentStatus,
                $orderData['tracking_numbers'] ?? null
            );
        });
    }

    protected function applyElimDetail(CustomerOrder $order, array $response): CustomerOrder
    {
        return DB::transaction(function () use ($order, $response): CustomerOrder {
            $lockedOrder = CustomerOrder::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $parsed = $this->elimOrders->parseDetailResponse($response);

            $existingSnapshot = is_array($lockedOrder->elim_detail_snapshot) ? $lockedOrder->elim_detail_snapshot : [];
            $snapshot = $response;
            if (isset($existingSnapshot['_last_webhook']) && ! isset($snapshot['_last_webhook'])) {
                $snapshot['_last_webhook'] = $existingSnapshot['_last_webhook'];
            }

            return $this->applyElimOrderState(
                $lockedOrder,
                $snapshot,
                $parsed['status'],
                $parsed['payment_status'],
                $parsed['data']['tracking_numbers'] ?? null
            );
        });
    }

    protected function applyElimOrderState(
        CustomerOrder $lockedOrder,
        array $snapshot,
        ?string $elimStatus,
        ?string $paymentStatus,
        mixed $trackingNumbers = null,
    ): CustomerOrder {
        $updates = [
            'elim_detail_snapshot' => $snapshot,
        ];

        if ($elimStatus !== null && $elimStatus !== '') {
            $updates['elim_status'] = trim($elimStatus);
            $mappedStatus = OrderStatus::mapFromElimStatus($elimStatus);

            if ($mappedStatus !== null && $this->shouldApplyElimStatusTransition($lockedOrder->status, $mappedStatus)) {
                $updates['status'] = $mappedStatus;
            }
        }

        if ($paymentStatus !== null && $paymentStatus !== '') {
            $updates['payment_status'] = $paymentStatus;

            if ($paymentStatus === CustomerOrder::PAYMENT_STATUS_PAID && $lockedOrder->paid_at === null) {
                $updates['paid_at'] = now();
            }
        }

        if (empty($lockedOrder->parcel_tracking_id) && is_array($trackingNumbers) && ! empty($trackingNumbers[0]) && is_string($trackingNumbers[0])) {
            $updates['parcel_tracking_id'] = trim($trackingNumbers[0]);
        }

        // Automatic customer wallet refund when Elim cancels/closes a paid order or refunds payment
        $elimCancelled = $elimStatus !== null
            && OrderStatus::mapFromElimStatus($elimStatus) === OrderStatus::CODE_CANCELLED;

        if (
            ($paymentStatus === CustomerOrder::PAYMENT_STATUS_REFUNDED || $elimCancelled)
            && $lockedOrder->cancellation_refund_transaction_id === null
            && (
                $lockedOrder->wallet_transaction_id !== null
                || in_array($lockedOrder->payment_status, [
                    CustomerOrder::PAYMENT_STATUS_PAID,
                    CustomerOrder::PAYMENT_STATUS_REQUESTED,
                    CustomerOrder::PAYMENT_STATUS_APPROVED,
                ], true)
            )
        ) {
            $refundAmount = $lockedOrder->paymentAmountTjs();

            if ($refundAmount > 0 && $lockedOrder->user) {
                $description = __('admin.order_cancellation_refund_description', [
                    'id' => $lockedOrder->id,
                    'elim' => $lockedOrder->elim_order_id ?: '#'.$lockedOrder->id,
                    'method' => $lockedOrder->payment_method ?: 'elim_sync',
                ]);

                $refundTransaction = $this->walletService->creditOrderCancellationRefund(
                    $lockedOrder,
                    $refundAmount,
                    $description
                );

                $updates['status'] = OrderStatus::CODE_CANCELLED;
                $updates['payment_status'] = CustomerOrder::PAYMENT_STATUS_REFUNDED;
                $updates['cancellation_refund_transaction_id'] = $refundTransaction->id;
                $updates['cancelled_at'] = $lockedOrder->cancelled_at ?? now();
            }
        } elseif (
            $paymentStatus === CustomerOrder::PAYMENT_STATUS_REJECTED
            && $lockedOrder->wallet_transaction_id !== null
            && $lockedOrder->cancellation_refund_transaction_id === null
            && $lockedOrder->walletTransaction
        ) {
            $this->walletService->refundOrderPayment(
                $lockedOrder->walletTransaction,
                'Refund: Elim rejected payment request for '.($lockedOrder->elim_order_id ?: '#'.$lockedOrder->id)
            );
            $updates['wallet_transaction_id'] = null;
        }

        $this->auditLogger->withContext(
            OrderStatusHistory::SOURCE_ELIM_API,
            null,
            sprintf('Synchronized from Elim API (elim_status: %s)', (string) ($elimStatus ?? '—')),
            [
                'elim_order_id' => $lockedOrder->elim_order_id,
                'elim_status' => $elimStatus,
                'payment_status' => $paymentStatus,
            ],
            function () use ($lockedOrder, $updates): void {
                $lockedOrder->update($updates);
            }
        );

        return $lockedOrder->fresh()->load(['items', 'orderStatus']);
    }

    protected function shouldApplyElimStatusTransition(string $currentStatus, string $mappedElimStatus): bool
    {
        if ($mappedElimStatus === OrderStatus::CODE_CANCELLED) {
            return true;
        }

        $statusRank = [
            OrderStatus::CODE_PAID => 10,
            OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE => 20,
            OrderStatus::CODE_PREPARING_FOR_SHIPMENT => 30,
            OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN => 40,
            OrderStatus::CODE_ARRIVED_IN_TAJIKISTAN => 50,
            OrderStatus::CODE_SORTING_CENTER => 60,
            OrderStatus::CODE_SENT_TO_SELECTED_WAREHOUSE => 70,
            OrderStatus::CODE_READY_FOR_PICKUP => 80,
            OrderStatus::CODE_DELIVERED_TO_CUSTOMER => 90,
        ];

        $currentRank = $statusRank[$currentStatus] ?? 0;
        $targetRank = $statusRank[$mappedElimStatus] ?? 0;

        if ($currentRank > 0 && $targetRank > 0 && $targetRank < $currentRank) {
            return false;
        }

        return true;
    }

    protected function extractTaobaoPackageId(CustomerOrder $order): ?string
    {
        $snapshot = is_array($order->elim_detail_snapshot) ? $order->elim_detail_snapshot : [];
        $data = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : $snapshot;

        foreach ([$data['package_ids'] ?? null, $data['packages'] ?? null, $data['logistics'] ?? null, $data['line_items'] ?? null] as $source) {
            if (! is_array($source)) {
                continue;
            }
            foreach ($source as $entry) {
                if (is_scalar($entry) && trim((string) $entry) !== '') {
                    return trim((string) $entry);
                }
                if (is_array($entry)) {
                    $pid = $entry['package_id'] ?? $entry['packageId'] ?? null;
                    if (is_scalar($pid) && trim((string) $pid) !== '') {
                        return trim((string) $pid);
                    }
                }
            }
        }

        return null;
    }

    protected function ensureOwnership(User $user, CustomerOrder $order): void
    {
        if ($order->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'order' => [__('api.order_not_found')],
            ]);
        }
    }

    protected function assertHasElimOrderId(CustomerOrder $order): void
    {
        if (empty($order->elim_order_id)) {
            throw ValidationException::withMessages([
                'order' => [__('api.order_elim_id_missing')],
            ]);
        }
    }
}
