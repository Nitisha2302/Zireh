<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerOrderItem extends Model
{
    protected $fillable = [
        'customer_order_id',
        'product_id',
        'marketplace_id',
        'sku_id',
        'quantity',
        'unit_price',
        'line_subtotal',
        'final_amount_tjs',
        'product_snapshot',
        'selected_attributes',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'line_subtotal' => 'decimal:2',
            'final_amount_tjs' => 'decimal:2',
            'product_snapshot' => 'array',
            'selected_attributes' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(CustomerOrder::class, 'customer_order_id');
    }

    public function resolvedTitle(): string
    {
        $snapshot = is_array($this->product_snapshot) ? $this->product_snapshot : [];

        foreach (['title', 'name', 'subject', 'product_name'] as $key) {
            $value = $snapshot[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return (string) ($this->product_id ?: 'Product #'.$this->id);
    }

    public function resolvedImageUrl(?CustomerOrder $order = null): ?string
    {
        $snapshot = is_array($this->product_snapshot) ? $this->product_snapshot : [];

        $candidates = [
            data_get($snapshot, 'sku.img_url'),
            data_get($snapshot, 'sku.image'),
            data_get($snapshot, 'sku.image_url'),
            $snapshot['image'] ?? null,
            $snapshot['image_url'] ?? null,
            $snapshot['img_url'] ?? null,
            $snapshot['pic_url'] ?? null,
            $snapshot['thumbnail'] ?? null,
            $snapshot['main_image'] ?? null,
            $snapshot['product_img_url'] ?? null,
            data_get($snapshot, 'images.0'),
            data_get($snapshot, 'product.image'),
            data_get($snapshot, 'product.img_url'),
        ];

        foreach ($candidates as $candidate) {
            $url = self::normalizeImageUrl($candidate);
            if ($url !== null) {
                return $url;
            }
        }

        // Fall back to Elim order detail snapshot (`products[]` or `line_items[]`).
        $order ??= $this->relationLoaded('order') ? $this->order : null;
        if ($order !== null) {
            $detailSnapshot = is_array($order->elim_detail_snapshot) ? $order->elim_detail_snapshot : [];
            $detailData = is_array($detailSnapshot['data'] ?? null) ? $detailSnapshot['data'] : $detailSnapshot;
            $elimItems = array_merge(
                is_array($detailData['products'] ?? null) ? $detailData['products'] : [],
                is_array($detailData['line_items'] ?? null) ? $detailData['line_items'] : []
            );

            foreach ($elimItems as $elimItem) {
                if (! is_array($elimItem)) {
                    continue;
                }

                $matchesProduct = (string) ($elimItem['product_id'] ?? $elimItem['product_ref'] ?? $elimItem['offer_id'] ?? '') === (string) $this->product_id
                    || (string) ($elimItem['sku_id'] ?? $elimItem['sku_ref'] ?? '') === (string) $this->sku_id;

                if (! $matchesProduct && count($elimItems) > 1) {
                    continue;
                }

                foreach (['image', 'image_url', 'img_url', 'product_img_url', 'pic_url', 'thumbnail'] as $key) {
                    $url = self::normalizeImageUrl($elimItem[$key] ?? null);
                    if ($url !== null) {
                        return $url;
                    }
                }
            }
        }

        return null;
    }

    protected static function normalizeImageUrl(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, '//')) {
            return 'https:'.$trimmed;
        }

        if (str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://') || str_starts_with($trimmed, '/')) {
            return $trimmed;
        }

        return null;
    }
}
