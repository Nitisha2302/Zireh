<?php

namespace App\Http\Requests\Api\V1\Order;

use App\Http\Requests\Api\ApiRequest;

/**
 * POST refund evidence photo (Elim: JPEG/PNG/WebP, used for 1688 refunds and return shipments).
 */
class RefundEvidenceRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ];
    }
}
