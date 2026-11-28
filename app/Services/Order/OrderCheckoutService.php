<?php

namespace App\Services\Order;

use App\Exceptions\Elim\ElimRequestException;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderItem;
use App\Models\OrderStatus;
use App\Models\Platform;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Models\UserCartItem;
use App\Models\Warehouse;
use App\Services\Currency\CurrencyExchangeService;
use App\Services\Elim\ElimApiClient;
use App\Services\Elim\ElimDemoCheckoutService;
use App\Services\Elim\ElimOrderApiService;
use App\Services\PlatformCommissionService;
use App\Services\Shipping\ShippingRateService;
use App\Services\Wallet\WalletService;
use App\Support\Elim\ElimApiConfig;
use App\Support\Elim\ElimWarehouseAddress;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrderCheckoutService
{
    public function __construct(
        private readonly ShippingRateService $shippingRateService,
        private readonly CurrencyExchangeService $currencyExchangeService,
        private readonly ElimApiClient $elimClient,
        private readonly ElimDemoCheckoutService $demoCheckout,
        private readonly ElimOrderApiService $elimOrders,
        private readonly WalletService $walletService,
        private readonly PlatformCommissionService $platformCommissionService,
    ) {}

    public function isDemoMode(): bool
    {
        return $this->demoCheckout->isEnabled();
    }

    public function resolveContext(User $user, array $options): CheckoutContext
    {
        if ($user->warehouse_id === null) {
            throw ValidationException::withMessages([
                'warehouse_id' => [__('api.warehouse_not_selected')],
            ]);
        }

        $warehouse = Warehouse::query()
            ->whereKey($user->warehouse_id)
            ->where('status', Warehouse::STATUS_ACTIVE)
            ->first();

        if (! $warehouse) {
            throw ValidationException::withMessages([
                'warehouse_id' => [__('api.warehouse_not_available')],
            ]);
        }

        $shippingMethod = ShippingMethod::query()
            ->whereKey($options['shipping_method_id'])
            ->where('is_active', true)
            ->first();

        if (! $shippingMethod) {
            throw ValidationException::withMessages([
                'shipping_method_id' => [__('api.shipping_method_not_found')],
            ]);
        }

        $paymentMethod = (string) $options['payment_method'];

        if (! in_array($paymentMethod, [CustomerOrder::PAYMENT_METHOD_WALLET, CustomerOrder::PAYMENT_METHOD_ONLINE], true)) {
            throw ValidationException::withMessages([
                'payment_method' => [__('api.payment_method_invalid')],
            ]);
        }

        return new CheckoutContext(
            warehouse: $warehouse,
            address: null,
            shippingMethod: $shippingMethod,
            paymentMethod: $paymentMethod,
        );
    }

    public function callPreview(array $payload): array
    {
        if ($this->isDemoMode() || $this->isLocalCheckoutPlatform($payload)) {
            return $this->demoCheckout->preview($payload);
        }

        try {
            return $this->elimClient->post('/v1/orders/preview', $payload);
        } catch (ElimRequestException $exception) {
            throw ValidationException::withMessages([
                'preview' => [$exception->getMessage()],
            ]);
        }
    }

    public function callCreate(array $payload, array $parsedPreview): array
    {
        if (! empty($parsedPreview['preview_token']) && empty($payload['preview_token'])) {
            $payload['preview_token'] = $parsedPreview['preview_token'];
        }

        $payload = $this->orderCreatePayload($payload);

        if ($this->isDemoMode() || $this->isLocalCheckoutPlatform($payload)) {
            return $this->demoCheckout->create($payload, $parsedPreview);
        }

        try {
            $response = $this->elimClient->post('/v1/orders', $payload);
        } catch (ElimRequestException $exception) {
            throw ValidationException::withMessages([
                'checkout' => [$exception->getMessage()],
            ]);
        }

        return $this->ensureCreatedOrderId($response, $payload);
    }

    /**
     * Spec: POST /v1/orders answers `201 Order create request accepted` — creation may be asynchronous and the
     * body may not carry the ORD id yet. Resolve it via GET /v1/orders?client_order_id=… before anything is
     * persisted or charged. If it still cannot be resolved, stop with `order_create_unknown` (no wallet charge;
     * the stable idempotency_key makes a retry safe).
     */
    protected function ensureCreatedOrderId(array $response, array $payload): array
    {
        if ($this->extractElimOrderId($response) !== null) {
            return $response;
        }

        $clientOrderId = $payload['client_order_id'] ?? null;
        $orderId = is_string($clientOrderId) && $clientOrderId !== ''
            ? $this->lookupOrderIdByClientOrderId($clientOrderId)
            : null;

        if ($orderId === null) {
            Log::warning('Elim accepted the order but no ORD id could be resolved.', [
                'client_order_id' => $clientOrderId,
                'idempotency_key' => $payload['idempotency_key'] ?? null,
                'response' => $response,
            ]);

            throw ValidationException::withMessages([
                'checkout' => [__('api.order_create_unknown')],
            ]);
        }

        if (is_array($response['data'] ?? null)) {
            $response['data']['id'] = $orderId;
        } else {
            $response['id'] = $orderId;
        }

        return $response;
    }

    protected function lookupOrderIdByClientOrderId(string $clientOrderId): ?string
    {
        $attempts = max(1, (int) config('services.elim.create_lookup_attempts', 3));
        $sleepMs = max(0, (int) config('services.elim.create_lookup_sleep_ms', 700));

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $list = $this->elimOrders->listOrders(['client_order_id' => $clientOrderId, 'size' => 5]);
            } catch (ElimRequestException) {
                $list = [];
            }

            foreach ($this->elimOrders->extractOrderItems($list) as $item) {
                $matchesClient = ! isset($item['client_order_id']) || (string) $item['client_order_id'] === $clientOrderId;
                $id = $this->extractElimOrderId($item);

                if ($matchesClient && $id !== null) {
                    return $id;
                }
            }

            if ($attempt < $attempts && $sleepMs > 0) {
                usleep($sleepMs * 1000);
            }
        }

        return null;
    }

    public function extractElimOrderId(array $payload): ?string
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

        foreach (['id', 'order_id', 'internal_order_id'] as $key) {
            foreach ([$data, $payload] as $source) {
                $value = $source[$key] ?? null;

                if (is_scalar($value) && (string) $value !== '') {
                    return (string) $value;
                }
            }
        }

        return null;
    }

    /**
     * Stable client reference sent with every create; documented as a filter on GET /v1/orders, which lets us
     * find an asynchronously created order.
     *
     * @param  Collection<int, UserCartItem>  $items
     * @param  list<array<string, mixed>>  $lineItems
     */
    public function clientOrderId(string $platform, Collection $items, array $lineItems): string
    {
        return 'cargo-ord-'.substr($this->idempotencyKey($platform, $items, $lineItems), strlen('cargo-'), 200);
    }

    /**
     * Stable key for Elim `POST /v1/orders` so HTTP retries never create duplicate orders.
     * Same cart line(s) + same product/SKU/qty/price always produce the same key.
     *
     * @param  Collection<int, UserCartItem>  $items
     * @param  list<array<string, mixed>>  $lineItems
     */
    public function idempotencyKey(string $platform, Collection $items, array $lineItems): string
    {
        $userId = (string) ($items->first()?->user_id ?? '0');
        $cartItemIds = $items->pluck('id')->sort()->implode('_');
        $fingerprint = substr(sha1($platform.'|'.json_encode($lineItems)), 0, 16);

        return substr("cargo-{$platform}-{$userId}-{$cartItemIds}-{$fingerprint}", 0, 255);
    }

    /**
     * Order keys as in the Elim `OrdersController_createOrder_v1` spec; extra keys are kept at the end.
     */
    protected function orderCreatePayload(array $payload): array
    {
        $ordered = [];

        foreach (['platform', 'receiver_address', 'line_items', 'preview_token', 'idempotency_key', 'remark', 'promotion_id'] as $key) {
            if (array_key_exists($key, $payload)) {
                $ordered[$key] = $payload[$key];
            }
        }

        return $ordered + $payload;
    }

    public function parsePreviewResponse(array $response): array
    {
        $data = $response['data'] ?? $response;

        $goodsSubtotalCny = (float) (
            $data['total_product_amount']
            ?? $data['goods_amount_cny']
            ?? $data['goods_amount']
            ?? $data['goods_subtotal']
            ?? 0
        );

        $serviceFeeCny = $this->extractNullableFloat($data, [
            'service_fee_cny',
            'service_fee',
            'total_service_fee',
            'purchasing_service_fee',
        ]);

        if ($serviceFeeCny === null) {
            $estimated = app(ElimApiConfig::class)->estimateServiceFeeCny($goodsSubtotalCny);
            $serviceFeeCny = $estimated > 0 ? $estimated : null;
        }

        return [
            'goods_subtotal_cny' => $goodsSubtotalCny,
            'shipping_fee_cny' => (float) (
                $data['total_post_fee']
                ?? $data['shipping_fee_cny']
                ?? $data['shipping_fee']
                ?? 0
            ),
            'total_amount_cny' => (float) (
                $data['total_amount']
                ?? $data['total_amount_cny']
                ?? 0
            ),
            'service_fee_cny' => $serviceFeeCny,
            'preview_token' => isset($data['preview_token']) && is_string($data['preview_token']) && $data['preview_token'] !== ''
                ? $data['preview_token']
                : null,
            'shops' => is_array($data['shops'] ?? null) ? $data['shops'] : [],
            'unavailable_items' => $this->normalizeUnavailableItems($data['unavailable_items'] ?? []),
            'raw' => $response,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     */
    protected function extractNullableFloat(array $data, array $keys): ?float
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && is_numeric($data[$key])) {
                return round((float) $data[$key], 2);
            }
        }

        return null;
    }

    /**
     * Compute the full TJS breakdown including Elim domestic shipping and service fees.
     *
     * @return array{
     *     exchange_rate: float,
     *     items_subtotal_tjs: float,
     *     shipping_fee_cny: float,
     *     shipping_fee_tjs: float,
     *     elim_service_fee_cny: float,
     *     elim_service_fee_tjs: float,
     *     elim_fees_total_tjs: float,
     *     final_amount_tjs: float
     * }
     */
    public function calculateOrderPricing(
        float $itemsSubtotalTjs,
        float $shippingFeeCny,
        ?float $serviceFeeCny,
        ?float $exchangeRate = null,
    ): array {
        $rate = $exchangeRate ?? $this->currencyExchangeService->getRate();
        $shippingFeeCny = round(max($shippingFeeCny, 0), 2);
        $serviceFeeCny = round(max((float) ($serviceFeeCny ?? 0), 0), 2);

        $shippingFeeTjs = round($shippingFeeCny * $rate, 2);
        $serviceFeeTjs = round($serviceFeeCny * $rate, 2);
        $elimFeesTotalTjs = round($shippingFeeTjs + $serviceFeeTjs, 2);
        $itemsSubtotalTjs = round($itemsSubtotalTjs, 2);
        $finalAmountTjs = round($itemsSubtotalTjs + $elimFeesTotalTjs, 2);

        return [
            'exchange_rate' => $rate,
            'items_subtotal_tjs' => $itemsSubtotalTjs,
            'shipping_fee_cny' => $shippingFeeCny,
            'shipping_fee_tjs' => $shippingFeeTjs,
            'elim_service_fee_cny' => $serviceFeeCny,
            'elim_service_fee_tjs' => $serviceFeeTjs,
            'elim_fees_total_tjs' => $elimFeesTotalTjs,
            'final_amount_tjs' => $finalAmountTjs,
        ];
    }

    public function hasUnavailableCartItems(array $parsed): bool
    {
        if ($this->isDemoMode()) {
            return false;
        }

        return $this->normalizeUnavailableItems($parsed['unavailable_items'] ?? []) !== [];
    }

    public function isLocalCheckoutPlatform(array $payload): bool
    {
        return ($payload['platform'] ?? null) === UserCartItem::PLATFORM_JD;
    }

    /**
     * @return list<mixed>
     */
    public function normalizeUnavailableItems(mixed $value): array
    {
        if ($value === null || $value === false || $value === '') {
            return [];
        }

        if (! is_array($value)) {
            return [];
        }

        if (array_key_exists('items', $value) && is_array($value['items'])) {
            return $this->filterUnavailableEntries($value['items']);
        }

        if (array_key_exists('line_items', $value) && is_array($value['line_items'])) {
            return $this->filterUnavailableEntries($value['line_items']);
        }

        if (isset($value['count']) && (int) $value['count'] === 0) {
            return [];
        }

        if (array_is_list($value)) {
            return $this->filterUnavailableEntries($value);
        }

        return $this->filterUnavailableEntries(array_values($value));
    }

    /**
     * @param  array<int, mixed>  $items
     * @return list<mixed>
     */
    protected function filterUnavailableEntries(array $items): array
    {
        return array_values(array_filter(
            $items,
            fn (mixed $item): bool => $item !== null && $item !== false && $item !== ''
        ));
    }

    public function calculateCustomerTotalCny(
        float $goodsSubtotal,
        float $elimShippingFee,
        ?float $serviceFee,
        float $commissionAmount,
        float $cargoShippingFeeCny,
    ): float {
        return round(
            $goodsSubtotal + $elimShippingFee + ($serviceFee ?? 0) + $commissionAmount + $cargoShippingFeeCny,
            2
        );
    }

    /**
     * @param  Collection<int, UserCartItem>  $items
     */
    public function persistOrder(
        User $user,
        string $platformCode,
        Collection $items,
        CheckoutContext $context,
        array $previewResponse,
        array $createResponse,
        array $parsed,
        array $options,
    ): CustomerOrder {
        $orderData = $createResponse['data'] ?? $createResponse;
        $platform = Platform::query()->where('code', $platformCode)->firstOrFail();
        $receiverAddress = ElimWarehouseAddress::get();
        $itemsSubtotalTjs = round((float) $items->sum('final_amount_tjs'), 2);

        if ($itemsSubtotalTjs <= 0) {
            throw ValidationException::withMessages([
                'cart' => [__('api.cart_final_amount_invalid')],
            ]);
        }

        $isElimPlatform = $platformCode !== UserCartItem::PLATFORM_JD;
        $goodsSubtotalCny = (float) $parsed['goods_subtotal_cny'];
        $shippingFeeCny = $isElimPlatform ? (float) ($parsed['shipping_fee_cny'] ?? 0) : 0.0;
        $serviceFeeCny = $isElimPlatform && isset($parsed['service_fee_cny'])
            ? (float) $parsed['service_fee_cny']
            : null;
        $pricing = $this->calculateOrderPricing($itemsSubtotalTjs, $shippingFeeCny, $serviceFeeCny);
        $slab = $this->platformCommissionService->findActiveSlabOrNull($platform, $goodsSubtotalCny);
        $commissionPercentage = $slab ? (float) $slab->commission_percentage : 0;
        $commissionAmount = $slab
            ? round($goodsSubtotalCny * ($commissionPercentage / 100), 2)
            : 0;
        $customerTotalCny = $this->calculateCustomerTotalCny(
            $goodsSubtotalCny,
            $shippingFeeCny,
            $serviceFeeCny,
            $commissionAmount,
            0.0
        );

        $initialElimStatus = $isElimPlatform
            ? ($orderData['status'] ?? $createResponse['status'] ?? null)
            : null;
        $initialElimStatus = is_string($initialElimStatus) && trim($initialElimStatus) !== ''
            ? trim($initialElimStatus)
            : null;

        $order = CustomerOrder::query()->create([
            'user_id' => $user->id,
            'warehouse_id' => $context->warehouse->id,
            'user_address_id' => $context->address?->id,
            'shipping_method_id' => $context->shippingMethod->id,
            'platform_id' => $platform->id,
            'platform' => $platformCode,
            'elim_order_id' => (string) ($orderData['id'] ?? $orderData['order_id'] ?? $createResponse['id'] ?? $createResponse['order_id'] ?? ''),
            'elim_status' => $initialElimStatus,
            'status' => OrderStatus::CODE_PAID,
            'payment_status' => (string) ($orderData['payment_status'] ?? 'unpaid'),
            'payment_method' => $context->paymentMethod,
            'goods_subtotal_cny' => $goodsSubtotalCny,
            'shipping_fee_cny' => $shippingFeeCny,
            'cargo_shipping_fee_tjs' => 0,
            'cargo_shipping_fee_cny' => 0,
            'elim_service_fee_cny' => $serviceFeeCny,
            'commission_slab_id' => $slab?->id,
            'commission_percentage' => $commissionPercentage,
            'commission_amount' => $commissionAmount,
            'customer_total_cny' => $customerTotalCny,
            'exchange_rate' => $pricing['exchange_rate'],
            'customer_total_tjs' => $pricing['final_amount_tjs'],
            'final_amount_tjs' => $pricing['final_amount_tjs'],
            'receiver_address' => $receiverAddress,
            'warehouse_snapshot' => $context->warehouseSnapshot(),
            'address_snapshot' => $context->address ? $context->addressSnapshot() : null,
            'remark' => $options['remark'] ?? null,
            'elim_preview_snapshot' => $previewResponse,
            'elim_create_snapshot' => $createResponse,
            'is_demo_order' => $this->isDemoMode() || $platformCode === UserCartItem::PLATFORM_JD,
        ]);

        foreach ($items as $item) {
            CustomerOrderItem::query()->create([
                'customer_order_id' => $order->id,
                'product_id' => $item->product_id,
                'marketplace_id' => $item->marketplace_id,
                'sku_id' => $item->sku_id,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'line_subtotal' => $item->lineSubtotal(),
                'final_amount_tjs' => round((float) $item->final_amount_tjs, 2),
                'product_snapshot' => $item->product_snapshot,
                'selected_attributes' => $item->selected_attributes,
            ]);
        }

        return $order;
    }

    public function processWalletPayment(
        User $user,
        CustomerOrder $order,
        bool $onlyIfWalletMethod = true,
    ): CustomerOrder {
        if ($onlyIfWalletMethod && $order->payment_method !== CustomerOrder::PAYMENT_METHOD_WALLET) {
            return $order;
        }

        if (in_array($order->payment_status, [
            CustomerOrder::PAYMENT_STATUS_PAID,
            CustomerOrder::PAYMENT_STATUS_REQUESTED,
            CustomerOrder::PAYMENT_STATUS_APPROVED,
        ], true)) {
            return $order;
        }

        if ($order->wallet_transaction_id !== null && $order->walletTransaction) {
            $transaction = $order->walletTransaction;
        } else {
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
                $this->walletPaymentDescription($order)
            );
        }

        if ($this->isDemoMode() || $order->is_demo_order || $order->platform === UserCartItem::PLATFORM_JD) {
            $order->update([
                'payment_status' => 'paid',
                'paid_at' => now(),
                'wallet_transaction_id' => $transaction->id,
                'status' => OrderStatus::CODE_PAID,
            ]);

            return $order->fresh();
        }

        if (empty($order->elim_order_id)) {
            throw ValidationException::withMessages([
                'payment' => [__('api.order_elim_id_missing')],
            ]);
        }

        $paymentMode = app(ElimApiConfig::class)->paymentMode();

        try {
            if ($paymentMode === ElimApiConfig::PAYMENT_MODE_REQUEST) {
                $paymentResponse = $this->elimOrders->requestPayment($order->elim_order_id);
                $resolvedPaymentStatus = (string) ($paymentResponse['payment_status'] ?? CustomerOrder::PAYMENT_STATUS_REQUESTED);
            } else {
                $paymentResponse = $this->elimOrders->confirmPayment($order->elim_order_id);
                $resolvedPaymentStatus = (string) ($paymentResponse['payment_status'] ?? CustomerOrder::PAYMENT_STATUS_PAID);
            }
        } catch (ElimRequestException $exception) {
            $this->walletService->refundOrderPayment(
                $transaction,
                'Refund: Elim payment failed for '.$order->elim_order_id
            );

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

            if ($paymentMode === ElimApiConfig::PAYMENT_MODE_CONFIRM && $this->elimOrders->isUnsupportedEndpointError($exception)) {
                Log::warning('Elim /confirm endpoint is not available (it is not in the official docs). Switch the Elim payment mode to "request" in admin settings.', [
                    'order_id' => $order->id,
                    'elim_order_id' => $order->elim_order_id,
                    'status' => $exception->getCode(),
                ]);
            }

            throw ValidationException::withMessages([
                'payment' => [$exception->getMessage()],
            ]);
        }

        $paymentElimStatus = $paymentResponse['status'] ?? ($paymentResponse['data']['status'] ?? null);

        $order->update([
            'payment_status' => $resolvedPaymentStatus,
            'elim_status' => is_string($paymentElimStatus) && trim($paymentElimStatus) !== ''
                ? trim($paymentElimStatus)
                : $order->elim_status,
            'paid_at' => $resolvedPaymentStatus === CustomerOrder::PAYMENT_STATUS_PAID
                ? ($paymentResponse['paid_at'] ?? now())
                : $order->paid_at,
            'wallet_transaction_id' => $transaction->id,
            'elim_service_fee_cny' => $paymentResponse['service_fee_cny'] ?? $order->elim_service_fee_cny,
            'status' => OrderStatus::CODE_PAID,
        ]);

        return $order->fresh();
    }

    public function finalizeCheckout(User $user, CustomerOrder $order): CustomerOrder
    {
        return DB::transaction(function () use ($user, $order): CustomerOrder {
            if ($order->payment_method === CustomerOrder::PAYMENT_METHOD_WALLET) {
                $order = $this->processWalletPayment($user, $order);
            } elseif (
                $order->payment_method === CustomerOrder::PAYMENT_METHOD_ONLINE
                && ($this->isDemoMode() || $order->is_demo_order || $order->platform === UserCartItem::PLATFORM_JD)
            ) {
                $order->update([
                    'payment_status' => 'paid',
                    'paid_at' => now(),
                    'status' => OrderStatus::CODE_PAID,
                ]);
                $order = $order->fresh();
            }

            if ($order->payment_status === 'paid' && $order->status !== OrderStatus::CODE_CANCELLED) {
                $order->update(['status' => OrderStatus::CODE_PAID]);
                $order = $order->fresh();
            }

            return $order->load([
                'items',
                'orderStatus',
                'warehouse',
                'userAddress',
                'shippingMethod',
                'walletTransaction',
            ]);
        });
    }

    public function walletPaymentDescription(CustomerOrder $order): string
    {
        $base = 'Checkout payment for order '.($order->elim_order_id ?: '#'.$order->id);
        $parts = [];

        if ($order->shippingFeeTjs() > 0) {
            $parts[] = sprintf('Shipping: %.2f TJS', $order->shippingFeeTjs());
        }

        if ($order->elimServiceFeeTjs() > 0) {
            $parts[] = sprintf('Service: %.2f TJS', $order->elimServiceFeeTjs());
        }

        if ($parts === []) {
            return $base;
        }

        return sprintf(
            '%s (Items: %.2f TJS, %s)',
            $base,
            $order->itemsSubtotalTjs(),
            implode(', ', $parts)
        );
    }

    public function convertTjsToCny(float $tjs): float
    {
        $rate = $this->currencyExchangeService->getRate();

        if ($rate <= 0) {
            return 0.0;
        }

        return round($tjs / $rate, 2);
    }
}
