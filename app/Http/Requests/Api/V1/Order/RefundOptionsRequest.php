<?php

namespace App\Http\Requests\Api\V1\Order;

use App\Http\Requests\Api\ApiRequest;
use App\Services\Elim\ElimRefundApiService;
use Illuminate\Validation\Rule;

/**
 * GET refund options. Only `lang` is documented by Elim; other query keys (e.g. order line refs) are passed through.
 */
class RefundOptionsRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'lang' => ['nullable', 'string', Rule::in(ElimRefundApiService::LANGS)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function passthroughQuery(): array
    {
        return collect($this->query())
            ->except(['order_id'])
            ->filter(fn (mixed $value): bool => $value !== null && $value !== '')
            ->all();
    }
}
