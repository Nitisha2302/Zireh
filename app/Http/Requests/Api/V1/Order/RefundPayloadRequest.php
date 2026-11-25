<?php

namespace App\Http\Requests\Api\V1\Order;

use App\Http\Requests\Api\ApiRequest;

/**
 * Body for POST /v1/refunds and POST /v1/refunds/{id}/return-shipment.
 *
 * Elim publishes CreateRefundDto / ReturnShipmentDto without a field list, so the body is passed through.
 * We only guard the shape of the fields we know about (`image_urls` from the evidence upload) and the size.
 */
class RefundPayloadRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'image_urls' => ['nullable', 'array', 'max:10'],
            'image_urls.*' => ['string', 'url', 'max:2048'],
            'reason' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:2000'],
            'quantity' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function passthroughPayload(): array
    {
        // order_id is always injected server-side from the customer's own order.
        return collect($this->json()->all() ?: $this->all())
            ->except(['order_id'])
            ->all();
    }
}
