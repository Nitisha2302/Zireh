<?php

namespace App\Http\Resources\Api\V1\Cart\Taobao;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaobaoCheckoutPreviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $items = collect($this->resource['items'] ?? []);

        return [
            'platform' => $this->resource['platform'] ?? 'taobao',
            'cart_item_id' => $this->resource['cart_item_id'] ?? null,
            'items' => TaobaoCartItemResource::collection($items)->resolve(),
            'checkout' => $this->resource['checkout'] ?? [],
            'demo_mode' => (bool) ($this->resource['demo_mode'] ?? false),
            'items_subtotal_tjs' => (float) ($this->resource['items_subtotal_tjs'] ?? 0),
            'final_amount' => (float) ($this->resource['final_amount'] ?? 0),
            'preview_token' => $this->resource['preview_token'] ?? null,
            'goods_subtotal_cny' => (float) ($this->resource['goods_subtotal_cny'] ?? 0),
            'shipping_fee_cny' => (float) ($this->resource['shipping_fee_cny'] ?? 0),
            'shipping_fee_tjs' => (float) ($this->resource['shipping_fee_tjs'] ?? 0),
            'elim_service_fee_cny' => (float) ($this->resource['elim_service_fee_cny'] ?? 0),
            'elim_service_fee_tjs' => (float) ($this->resource['elim_service_fee_tjs'] ?? 0),
            'elim_fees_total_tjs' => (float) ($this->resource['elim_fees_total_tjs'] ?? 0),
            'exchange_rate' => (float) ($this->resource['exchange_rate'] ?? 0),
        ];
    }
}
