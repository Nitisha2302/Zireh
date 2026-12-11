<?php

namespace App\Services\Warehouse;

use App\Models\CustomerOrder;
use App\Models\OrderStatus;
use App\Models\Shipment;
use Carbon\CarbonInterface;

class ShipmentCargoTrackingCalculator
{
    /**
     * Compute real-time progress and ETA payload for a Shipment.
     *
     * Track scale is 0.0 (China Warehouse) -> 0.5 (Tajikistan Border) -> 1.0 (Tajikistan Warehouse).
     * Manual checkpoint statuses (arrived_at_border, arrived_at_tajikistan_warehouse)
     * immediately snap and stop the truck at 0.5 / 1.0 regardless of estimated days remaining.
     *
     * @return array<string, mixed>
     */
    public function forShipment(Shipment $shipment, ?string $locale = null, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $stage = $shipment->effectiveTrackingStage();

        $chinaToBorderDays = max(1, (int) ($shipment->china_to_border_days ?: Shipment::DEFAULT_CHINA_TO_BORDER_DAYS));
        $borderToWarehouseDays = max(1, (int) ($shipment->border_to_warehouse_days ?: Shipment::DEFAULT_BORDER_TO_WAREHOUSE_DAYS));

        $progress = 0.0;
        $isMoving = false;
        $activeSegment = 0;
        $stageStartedAt = null;
        $stageDurationDays = null;
        $stageEtaAt = null;
        $estimatedArrivalAt = null;

        if ($stage === Shipment::STAGE_DEPARTED_CHINA) {
            $activeSegment = 1;
            $stageStartedAt = $shipment->china_departed_at ?? $shipment->updated_at ?? $shipment->created_at ?? $now;
            $stageDurationDays = $chinaToBorderDays;

            $elapsedSeconds = max(0, $now->getTimestamp() - $stageStartedAt->getTimestamp());
            $totalSeconds = $chinaToBorderDays * 86400;
            $ratio = min(1.0, $elapsedSeconds / $totalSeconds);

            $progress = round($ratio * 0.5, 4);
            $isMoving = $ratio < 1.0;

            $stageEtaAt = $stageStartedAt->copy()->addDays($chinaToBorderDays);
            $estimatedArrivalAt = $stageEtaAt->copy()->addDays($borderToWarehouseDays);
        } elseif ($stage === Shipment::STAGE_ARRIVED_AT_BORDER) {
            $activeSegment = 1;
            $progress = 0.5;
            $isMoving = false;
            $stageStartedAt = $shipment->border_arrived_at ?? $shipment->updated_at ?? $now;
        } elseif ($stage === Shipment::STAGE_BORDER_CROSSED) {
            $activeSegment = 2;
            $stageStartedAt = $shipment->border_crossed_at ?? $shipment->updated_at ?? $now;
            $stageDurationDays = $borderToWarehouseDays;

            $elapsedSeconds = max(0, $now->getTimestamp() - $stageStartedAt->getTimestamp());
            $totalSeconds = $borderToWarehouseDays * 86400;
            $ratio = min(1.0, $elapsedSeconds / $totalSeconds);

            $progress = round(0.5 + ($ratio * 0.5), 4);
            $isMoving = $ratio < 1.0;

            $stageEtaAt = $stageStartedAt->copy()->addDays($borderToWarehouseDays);
            $estimatedArrivalAt = $stageEtaAt->copy();
        } elseif ($stage === Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE) {
            $activeSegment = 2;
            $progress = 1.0;
            $isMoving = false;
            $stageStartedAt = $shipment->tajikistan_arrived_at ?? $shipment->received_in_tajikistan_at ?? $shipment->updated_at ?? $now;
        }

        $chinaDepartedAt = $shipment->china_departed_at;
        $borderArrivedAt = $shipment->border_arrived_at;
        $borderCrossedAt = $shipment->border_crossed_at;
        $tajikistanArrivedAt = $shipment->tajikistan_arrived_at ?? $shipment->received_in_tajikistan_at;

        $borderReached = in_array($stage, [
            Shipment::STAGE_ARRIVED_AT_BORDER,
            Shipment::STAGE_BORDER_CROSSED,
            Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE,
        ], true) || $progress >= 0.5;

        $warehouseReached = $stage === Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE || $progress >= 1.0;

        $chinaReached = $stage !== Shipment::STAGE_AT_CHINA_WAREHOUSE || $chinaDepartedAt !== null || $shipment->created_at !== null;

        $checkpoints = [
            [
                'key' => 'china_warehouse',
                'position' => 0.0,
                'reached' => $chinaReached,
                'date' => ($chinaDepartedAt ?? $shipment->created_at)?->toIso8601String(),
                'eta' => null,
            ],
            [
                'key' => 'tajikistan_border',
                'position' => 0.5,
                'reached' => $borderReached,
                'date' => ($borderArrivedAt ?? $borderCrossedAt)?->toIso8601String(),
                'eta' => $stage === Shipment::STAGE_DEPARTED_CHINA ? $stageEtaAt?->toIso8601String() : null,
            ],
            [
                'key' => 'tajikistan_warehouse',
                'position' => 1.0,
                'reached' => $warehouseReached,
                'date' => $tajikistanArrivedAt?->toIso8601String(),
                'eta' => ! $warehouseReached ? $estimatedArrivalAt?->toIso8601String() : null,
            ],
        ];

        return [
            'has_shipment' => true,
            'shipment_id' => $shipment->id,
            'shipment_code' => $shipment->shipment_code,
            'tracking_stage' => $stage,
            'stage_label' => Shipment::stageLabel($stage, $locale),
            'progress' => $progress,
            'progress_percent' => (int) round($progress * 100),
            'is_moving' => $isMoving,
            'active_segment' => $activeSegment,
            'china_to_border_days' => $chinaToBorderDays,
            'border_to_warehouse_days' => $borderToWarehouseDays,
            'total_estimated_days' => $chinaToBorderDays + $borderToWarehouseDays,
            'china_departed_at' => $chinaDepartedAt?->toIso8601String(),
            'border_arrived_at' => $borderArrivedAt?->toIso8601String(),
            'border_crossed_at' => $borderCrossedAt?->toIso8601String(),
            'tajikistan_arrived_at' => $tajikistanArrivedAt?->toIso8601String(),
            'stage_started_at' => $stageStartedAt?->toIso8601String(),
            'stage_duration_days' => $stageDurationDays,
            'stage_eta_at' => $stageEtaAt?->toIso8601String(),
            'estimated_arrival_at' => $estimatedArrivalAt?->toIso8601String(),
            'server_time' => $now->toIso8601String(),
            'checkpoints' => $checkpoints,
        ];
    }

    /**
     * Resolve cargo tracking for a CustomerOrder (shipment-first, with fallback once in China or Tajikistan).
     *
     * @return array<string, mixed>|null
     */
    public function forOrder(CustomerOrder $order, ?string $locale = null, ?CarbonInterface $now = null): ?array
    {
        if ($order->status === OrderStatus::CODE_CANCELLED) {
            return null;
        }

        if ($order->shipment_id !== null) {
            $shipment = $order->relationLoaded('shipment')
                ? $order->shipment
                : $order->shipment()->first();

            if ($shipment instanceof Shipment) {
                return $this->forShipment($shipment, $locale, $now);
            }
        }

        $now ??= now();

        if (in_array($order->status, Shipment::TAJIKISTAN_RECEIVED_STATUSES, true)) {
            $arrivedAt = $order->updated_at ?? $order->created_at;

            return [
                'has_shipment' => false,
                'shipment_id' => null,
                'shipment_code' => null,
                'tracking_stage' => Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE,
                'stage_label' => Shipment::stageLabel(Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE, $locale),
                'progress' => 1.0,
                'progress_percent' => 100,
                'is_moving' => false,
                'active_segment' => 2,
                'china_to_border_days' => Shipment::DEFAULT_CHINA_TO_BORDER_DAYS,
                'border_to_warehouse_days' => Shipment::DEFAULT_BORDER_TO_WAREHOUSE_DAYS,
                'total_estimated_days' => Shipment::DEFAULT_CHINA_TO_BORDER_DAYS + Shipment::DEFAULT_BORDER_TO_WAREHOUSE_DAYS,
                'china_departed_at' => null,
                'border_arrived_at' => null,
                'border_crossed_at' => null,
                'tajikistan_arrived_at' => $arrivedAt?->toIso8601String(),
                'stage_started_at' => $arrivedAt?->toIso8601String(),
                'stage_duration_days' => null,
                'stage_eta_at' => null,
                'estimated_arrival_at' => null,
                'server_time' => $now->toIso8601String(),
                'checkpoints' => [
                    ['key' => 'china_warehouse', 'position' => 0.0, 'reached' => true, 'date' => null, 'eta' => null],
                    ['key' => 'tajikistan_border', 'position' => 0.5, 'reached' => true, 'date' => null, 'eta' => null],
                    ['key' => 'tajikistan_warehouse', 'position' => 1.0, 'reached' => true, 'date' => $arrivedAt?->toIso8601String(), 'eta' => null],
                ],
            ];
        }

        if ($order->status === OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE) {
            $receivedAt = $order->updated_at ?? $order->created_at;

            return [
                'has_shipment' => false,
                'shipment_id' => null,
                'shipment_code' => null,
                'tracking_stage' => Shipment::STAGE_AT_CHINA_WAREHOUSE,
                'stage_label' => Shipment::stageLabel(Shipment::STAGE_AT_CHINA_WAREHOUSE, $locale),
                'progress' => 0.0,
                'progress_percent' => 0,
                'is_moving' => false,
                'active_segment' => 0,
                'china_to_border_days' => Shipment::DEFAULT_CHINA_TO_BORDER_DAYS,
                'border_to_warehouse_days' => Shipment::DEFAULT_BORDER_TO_WAREHOUSE_DAYS,
                'total_estimated_days' => Shipment::DEFAULT_CHINA_TO_BORDER_DAYS + Shipment::DEFAULT_BORDER_TO_WAREHOUSE_DAYS,
                'china_departed_at' => null,
                'border_arrived_at' => null,
                'border_crossed_at' => null,
                'tajikistan_arrived_at' => null,
                'stage_started_at' => $receivedAt?->toIso8601String(),
                'stage_duration_days' => null,
                'stage_eta_at' => null,
                'estimated_arrival_at' => null,
                'server_time' => $now->toIso8601String(),
                'checkpoints' => [
                    ['key' => 'china_warehouse', 'position' => 0.0, 'reached' => true, 'date' => $receivedAt?->toIso8601String(), 'eta' => null],
                    ['key' => 'tajikistan_border', 'position' => 0.5, 'reached' => false, 'date' => null, 'eta' => null],
                    ['key' => 'tajikistan_warehouse', 'position' => 1.0, 'reached' => false, 'date' => null, 'eta' => null],
                ],
            ];
        }

        return null;
    }
}
