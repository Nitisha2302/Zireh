<?php

namespace App\Http\Resources\Api\V1\Order;

use App\Http\Resources\Api\V1\WarehouseResource;
use App\Models\OrderStatus;
use App\Services\Wallet\DeliveryCashbackService;
use App\Services\Warehouse\ShipmentCargoTrackingCalculator;

trait MapsCustomerOrderDetails
{
    protected function customerOrderDetailFields(): array
    {
        $warehouse = null;

        if ($this->relationLoaded('warehouse') && $this->warehouse) {
            $this->warehouse->loadMissing('workingHours');
            $warehouse = (new WarehouseResource($this->warehouse))->resolve();
        } elseif (is_array($this->warehouse_snapshot)) {
            $warehouse = $this->warehouse_snapshot;
        }

        $deliveryAddress = null;

        if ($this->relationLoaded('userAddress') && $this->userAddress) {
            $deliveryAddress = [
                'id' => $this->userAddress->id,
                'full_name' => $this->userAddress->full_name,
                'phone' => $this->userAddress->phone,
                'address_line_1' => $this->userAddress->address_line_1,
                'address_line_2' => $this->userAddress->address_line_2,
                'city' => $this->userAddress->city,
                'state' => $this->userAddress->state,
                'country' => $this->userAddress->country,
                'postal_code' => $this->userAddress->postal_code,
                'latitude' => $this->userAddress->latitude,
                'longitude' => $this->userAddress->longitude,
            ];
        } elseif (is_array($this->address_snapshot)) {
            $deliveryAddress = $this->address_snapshot;
        }

        $shippingMethod = null;

        if ($this->relationLoaded('shippingMethod') && $this->shippingMethod) {
            $shippingMethod = [
                'id' => $this->shippingMethod->id,
                'name' => $this->shippingMethod->name,
                'code' => $this->shippingMethod->code,
            ];
        }

        $elimStatus = $this->resolvedElimStatus();
        $cashbackPreview = app(DeliveryCashbackService::class)->previewForOrder($this->resource);

        return [
            'payment_method' => $this->payment_method,
            'is_demo_order' => (bool) $this->is_demo_order,
            'elim_status' => $elimStatus,
            'elim_status_label' => $elimStatus !== null ? OrderStatus::elimStatusLabel($elimStatus) : null,
            'status_source' => $this->statusSource(),
            'parcel_code' => $this->parcel_code,
            'parcel_qr_payload' => $this->parcelQrPayload(),
            'parcel_tracking_id' => $this->parcel_tracking_id,
            'items_subtotal_tjs' => $this->itemsSubtotalTjs(),
            'goods_subtotal_cny' => (float) ($this->goods_subtotal_cny ?? 0),
            'shipping_fee_cny' => (float) ($this->shipping_fee_cny ?? 0),
            'shipping_fee_tjs' => $this->shippingFeeTjs(),
            'elim_service_fee_cny' => (float) ($this->elim_service_fee_cny ?? 0),
            'elim_service_fee_tjs' => $this->elimServiceFeeTjs(),
            'exchange_rate' => (float) ($this->exchange_rate ?? 0),
            'cargo_shipping_fee_tjs' => (float) ($this->cargo_shipping_fee_tjs ?? 0),
            'cargo_shipping_fee_cny' => (float) ($this->cargo_shipping_fee_cny ?? 0),
            'china_receiver_address' => $this->receiver_address,
            'warehouse' => $warehouse,
            'delivery_address' => $deliveryAddress,
            'shipping_method' => $shippingMethod,
            'cargo_tracking' => app(ShipmentCargoTrackingCalculator::class)->forOrder($this->resource),
            'cashback' => $cashbackPreview,
            'pickup' => $this->when(
                $this->pickup_token !== null || $this->isReadyForPickup(),
                fn () => [
                    'payment_status' => $this->pickup_payment_status,
                    'payment_method' => $this->pickup_payment_method,
                    'shipping_fee_tjs' => $this->pickup_shipping_fee_tjs !== null ? (float) $this->pickup_shipping_fee_tjs : null,
                    'weight_fee_tjs' => $this->pickup_shipping_weight_fee_tjs !== null ? (float) $this->pickup_shipping_weight_fee_tjs : null,
                    'volume_fee_tjs' => $this->pickup_shipping_volume_fee_tjs !== null ? (float) $this->pickup_shipping_volume_fee_tjs : null,
                    'calculation_method' => $this->pickup_shipping_calculation_method,
                    'package' => [
                        'length_cm' => $this->package_length_cm !== null ? (float) $this->package_length_cm : null,
                        'width_cm' => $this->package_width_cm !== null ? (float) $this->package_width_cm : null,
                        'height_cm' => $this->package_height_cm !== null ? (float) $this->package_height_cm : null,
                        'weight_kg' => $this->package_weight_kg !== null ? (float) $this->package_weight_kg : null,
                        'weight_g' => $this->packageWeightGrams(),
                        'volume_m3' => $this->package_volume_m3 !== null ? (float) $this->package_volume_m3 : null,
                    ],
                    'qr' => [
                        'token' => $this->pickup_token,
                        'payload' => $this->pickupQrPayload(),
                    ],
                    'paid_at' => $this->pickup_paid_at,
                    'cashback' => $cashbackPreview,
                ]
            ),
        ];
    }
}
