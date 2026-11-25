<?php

namespace App\Services\Elim;

use App\Exceptions\Elim\ElimException;
use App\Support\Elim\ElimWarehouseAddress;

class TaobaoService extends AbstractElimProductService
{
    public function platform(): string
    {
        return 'taobao';
    }

    public function shippingFee(string $id, ?array $addressInfo = null): array
    {
        if ($addressInfo === null || $addressInfo === []) {
            $warehouse = ElimWarehouseAddress::get();
            $addressInfo = array_filter([
                'country' => 'CN',
                'state' => $warehouse['province'] ?? null,
                'city' => $warehouse['city'] ?? null,
                'district' => $warehouse['area'] ?? null,
            ], fn (mixed $v): bool => $v !== null && $v !== '');
        }

        $response = $this->client->post('/v2/products/shipping-fee', [
            'platform' => 'taobao',
            'id' => $this->findIdentifier($id),
            'addressInfo' => $addressInfo,
        ]);

        $data = is_array($response['data'] ?? null) ? $response['data'] : $response;

        // Spec (ProductShippingFeeV2ResponseDto) returns `post_fee` in CNY; expose `shipping_fee` as a stable alias.
        $postFee = $data['post_fee'] ?? $data['shipping_fee'] ?? null;

        return array_merge($data, [
            'post_fee' => is_numeric($postFee) ? (float) $postFee : null,
            'shipping_fee' => is_numeric($postFee) ? (float) $postFee : null,
            'currency' => $data['currency'] ?? 'CNY',
        ]);
    }

    /**
     * Taobao accepts mi_id, a Taobao/Tmall link carrying mi_id, a tb.cn short link or a tao_password.
     * Per the Elim spec a bare numeric item_id (or an item.htm?id= link without mi_id) is rejected upstream.
     */
    protected function findIdentifier(string $id): string
    {
        $id = parent::findIdentifier($id);

        if ($id !== '' && ctype_digit($id)) {
            throw new ElimException(__('api.taobao_mi_id_required'), 422, context: [
                'id' => [__('api.taobao_mi_id_required')],
            ]);
        }

        return $id;
    }
}
