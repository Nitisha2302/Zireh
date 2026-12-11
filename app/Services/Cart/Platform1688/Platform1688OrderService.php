<?php

namespace App\Services\Cart\Platform1688;

use App\Models\CustomerOrder;
use App\Models\User;
use App\Models\UserCartItem;
use App\Services\Order\CustomerOrderLifecycleService;
use App\Services\Order\OrderCheckoutService;
use App\Support\Elim\ElimWarehouseAddress;
use App\Support\Elim\ProductNormalizer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Platform1688OrderService
{
    public function __construct(
        protected Platform1688CartService $cartService,
        protected ProductNormalizer $normalizer,
        protected CustomerOrderLifecycleService $lifecycleService,
        protected OrderCheckoutService $checkoutService,
    ) {}

    public function preview(User $user, array $options = []): array
    {
        $item = $this->cartService->resolveCartItem($user, (int) $options['cart_item_id']);
        $items = $this->itemsForCheckout($item);

        $context = $this->checkoutService->resolveContext($user, $options);
        $payload = $this->buildPreviewPayload($items);
        $previewResponse = $this->checkoutService->callPreview($payload);
        $parsed = $this->checkoutService->parsePreviewResponse($previewResponse);

        if ($this->checkoutService->hasUnavailableCartItems($parsed)) {
            throw ValidationException::withMessages([
                'cart' => [__('api.cart_unavailable_items')],
            ]);
        }

        $pricing = $this->checkoutService->calculateOrderPricing(
            round((float) $item->final_amount_tjs, 2),
            (float) ($parsed['shipping_fee_cny'] ?? 0),
            $parsed['service_fee_cny'] ?? null
        );

        return [
            'platform' => UserCartItem::PLATFORM_1688,
            'cart_item_id' => $item->id,
            'demo_mode' => $this->checkoutService->isDemoMode(),
            'items' => $items->values()->all(),
            'checkout' => $context->toPreviewArray(),
            'items_subtotal_tjs' => $pricing['items_subtotal_tjs'],
            'final_amount' => $pricing['final_amount_tjs'],
            'preview_token' => $parsed['preview_token'] ?? null,
            'goods_subtotal_cny' => $parsed['goods_subtotal_cny'] ?? 0,
            'shipping_fee_cny' => $pricing['shipping_fee_cny'],
            'shipping_fee_tjs' => $pricing['shipping_fee_tjs'],
            'elim_service_fee_cny' => $pricing['elim_service_fee_cny'],
            'elim_service_fee_tjs' => $pricing['elim_service_fee_tjs'],
            'elim_fees_total_tjs' => $pricing['elim_fees_total_tjs'],
            'exchange_rate' => $pricing['exchange_rate'],
        ];
    }

    public function checkout(User $user, array $options = []): CustomerOrder
    {
        $item = $this->cartService->resolveCartItem($user, (int) $options['cart_item_id']);
        $items = $this->itemsForCheckout($item);

        $context = $this->checkoutService->resolveContext($user, $options);
        $previewResponse = $this->checkoutService->callPreview($this->buildPreviewPayload($items));
        $parsed = $this->checkoutService->parsePreviewResponse($previewResponse);

        if ($this->checkoutService->hasUnavailableCartItems($parsed)) {
            throw ValidationException::withMessages([
                'unavailable_items' => [__('api.cart_unavailable_items')],
            ]);
        }

        $createResponse = $this->checkoutService->callCreate($this->buildCreatePayload($items, $options), $parsed);

        if (($createResponse['status'] ?? null) === 'unknown') {
            throw ValidationException::withMessages([
                'checkout' => [__('api.order_create_unknown')],
            ]);
        }

        return DB::transaction(function () use (
            $user,
            $item,
            $items,
            $context,
            $previewResponse,
            $createResponse,
            $parsed,
            $options
        ): CustomerOrder {
            $order = $this->checkoutService->persistOrder(
                $user,
                UserCartItem::PLATFORM_1688,
                $items,
                $context,
                $previewResponse,
                $createResponse,
                $parsed,
                $options,
            );

            $this->cartService->removeCartItem($user, $item);

            return $this->checkoutService->finalizeCheckout($user, $order);
        });
    }

    public function list(User $user, int $perPage = 15): LengthAwarePaginator
    {
        return CustomerOrder::query()
            ->where('user_id', $user->id)
            ->where('platform', UserCartItem::PLATFORM_1688)
            ->with(['items', 'orderStatus', 'warehouse', 'userAddress', 'shippingMethod', 'shipment'])
            ->latest()
            ->paginate($perPage);
    }

    public function show(User $user, CustomerOrder $order, bool $syncFromElim = false): CustomerOrder
    {
        $this->ensureOwnership($user, $order);

        if ($syncFromElim && $order->elim_order_id && ! $order->is_demo_order) {
            return $this->lifecycleService->syncFromElim($user, $order)->load('shipment');
        }

        return $order->load(['items', 'orderStatus', 'warehouse', 'userAddress', 'shippingMethod', 'shipment']);
    }

    protected function itemsForCheckout(UserCartItem $item): Collection
    {
        return collect([$item]);
    }

    /**
     * Body for Elim `POST /v1/orders/preview`: platform, receiver_address, line_items only.
     */
    protected function buildPreviewPayload($items): array
    {
        return [
            'platform' => 'alibaba',
            'receiver_address' => ElimWarehouseAddress::get(),
            'line_items' => $items->map(fn (UserCartItem $item): array => $this->normalizer->toElimLineItem(
                (string) ($item->marketplace_id ?: $item->product_id),
                (string) $item->product_id,
                (string) ($item->sku_id ?? ''),
                (int) $item->quantity,
                (float) $item->unit_price,
                'alibaba',
                is_array($item->product_snapshot) ? $item->product_snapshot : null
            ))->values()->all(),
        ];
    }

    /**
     * Body for Elim `POST /v1/orders`: preview body plus optional order-creation fields.
     */
    protected function buildCreatePayload($items, array $options): array
    {
        $payload = $this->buildPreviewPayload($items);

        foreach (['remark', 'promotion_id', 'preview_token', 'idempotency_key', 'client_order_id'] as $optionalField) {
            if (! empty($options[$optionalField]) && is_string($options[$optionalField])) {
                $payload[$optionalField] = $options[$optionalField];
            }
        }

        $payload['idempotency_key'] ??= $this->checkoutService->idempotencyKey('alibaba', $items, $payload['line_items']);
        $payload['client_order_id'] ??= $this->checkoutService->clientOrderId('alibaba', $items, $payload['line_items']);

        return $payload;
    }

    protected function ensureOwnership(User $user, CustomerOrder $order): void
    {
        if ($order->user_id !== $user->id || $order->platform !== UserCartItem::PLATFORM_1688) {
            throw ValidationException::withMessages([
                'order' => [__('api.order_not_found')],
            ]);
        }
    }
}
