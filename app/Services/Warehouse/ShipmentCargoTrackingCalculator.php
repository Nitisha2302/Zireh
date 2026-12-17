<?php

namespace App\Services\Warehouse;

use App\Models\CustomerOrder;
use App\Models\OrderStatus;
use App\Models\Shipment;
use App\Models\Warehouse;
use Carbon\CarbonInterface;

class ShipmentCargoTrackingCalculator
{
    public function __construct(
        protected CargoRouteWaypoints $routeWaypoints,
    ) {}

    /**
     * Compute real-time 7-stage progress, ETA, and geographic route map payload for a Shipment.
     *
     * Normalized track scale:
     * 1. at_china_warehouse               => 0.00
     * 2. departed_china                   => 0.00 -> 0.50 (clamped at 0.50 on border arrival)
     * 3. arrived_at_border                => 0.50 (stopped)
     * 4. border_crossed                   => 0.55 (cleared border)
     * 5. en_route_to_dushanbe             => 0.55 -> 0.90 (clamped at 0.90 until sorting/arrival)
     * 6. sorting                          => 0.95 (stopped in Dushanbe sorting center)
     * 7. arrived_at_tajikistan_warehouse  => 1.00 (stopped at Dushanbe warehouse)
     *
     * @return array<string, mixed>
     */
    public function forShipment(
        Shipment $shipment,
        ?string $locale = null,
        ?CarbonInterface $now = null,
        ?Warehouse $destinationWarehouse = null,
    ): array {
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
            $progress = 0.55;
            $isMoving = false;
            $stageStartedAt = $shipment->border_crossed_at ?? $shipment->updated_at ?? $now;
            $estimatedArrivalAt = $stageStartedAt->copy()->addDays($borderToWarehouseDays);
        } elseif ($stage === Shipment::STAGE_EN_ROUTE_TO_DUSHANBE) {
            $activeSegment = 2;
            $stageStartedAt = $shipment->en_route_to_dushanbe_at
                ?? $shipment->border_crossed_at
                ?? $shipment->updated_at
                ?? $now;
            $stageDurationDays = $borderToWarehouseDays;

            $elapsedSeconds = max(0, $now->getTimestamp() - $stageStartedAt->getTimestamp());
            $totalSeconds = $borderToWarehouseDays * 86400;
            $ratio = min(1.0, $elapsedSeconds / $totalSeconds);

            // Moves cleanly from Crossed Border (0.55) to Dushanbe approach (0.90)
            $progress = round(0.55 + ($ratio * 0.35), 4);
            $isMoving = $ratio < 1.0;

            $stageEtaAt = $stageStartedAt->copy()->addDays($borderToWarehouseDays);
            $estimatedArrivalAt = $stageEtaAt->copy();
        } elseif ($stage === Shipment::STAGE_SORTING) {
            $activeSegment = 2;
            $progress = 0.95;
            $isMoving = false;
            $stageStartedAt = $shipment->sorting_at ?? $shipment->updated_at ?? $now;
        } elseif ($stage === Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE) {
            $activeSegment = 2;
            $progress = 1.0;
            $isMoving = false;
            $stageStartedAt = $shipment->tajikistan_arrived_at
                ?? $shipment->received_in_tajikistan_at
                ?? $shipment->updated_at
                ?? $now;
        }

        $chinaDepartedAt = $shipment->china_departed_at;
        $borderArrivedAt = $shipment->border_arrived_at;
        $borderCrossedAt = $shipment->border_crossed_at;
        $enRouteToDushanbeAt = $shipment->en_route_to_dushanbe_at;
        $sortingAt = $shipment->sorting_at;
        $tajikistanArrivedAt = $shipment->tajikistan_arrived_at ?? $shipment->received_in_tajikistan_at;

        if ($destinationWarehouse === null && $shipment->relationLoaded('orders')) {
            $destinationWarehouse = $shipment->orders->first()?->warehouse;
        }

        $stageLocations = $shipment->normalizedStageLocations();
        $activeStageLocation = $stageLocations[$stage] ?? null;

        $route = $this->routeWaypoints->buildForProgress(
            progress: $progress,
            destinationWarehouse: $destinationWarehouse,
            locale: $locale,
            stageLocations: $stageLocations,
        );

        if ($activeStageLocation !== null) {
            if (in_array($stage, [Shipment::STAGE_DEPARTED_CHINA, Shipment::STAGE_EN_ROUTE_TO_DUSHANBE], true)) {
                $progress = round((float) ($route['stage_progress'][$stage] ?? $progress), 4);
                $isMoving = false;
            }

            $interpolated = $this->routeWaypoints->interpolate($route['polyline'], $progress);
            $route['truck'] = [
                'lat' => round((float) $activeStageLocation['lat'], 7),
                'lng' => round((float) $activeStageLocation['lng'], 7),
                'bearing' => $interpolated['bearing'],
            ];
        }

        $currentLocation = [
            'lat' => (float) $route['truck']['lat'],
            'lng' => (float) $route['truck']['lng'],
            'name' => $activeStageLocation['name'] ?? null,
            'is_custom' => $activeStageLocation !== null,
        ];

        $checkpoints = $this->buildLegacyCheckpoints(
            stage: $stage,
            progress: $progress,
            shipmentCreatedAt: $shipment->created_at,
            chinaDepartedAt: $chinaDepartedAt,
            borderArrivedAt: $borderArrivedAt,
            borderCrossedAt: $borderCrossedAt,
            tajikistanArrivedAt: $tajikistanArrivedAt,
            stageEtaAt: $stageEtaAt,
            estimatedArrivalAt: $estimatedArrivalAt,
        );

        $steps = $this->buildSevenSteps(
            stage: $stage,
            polyline: $route['polyline'],
            locale: $locale,
            timestamps: [
                Shipment::STAGE_AT_CHINA_WAREHOUSE => $shipment->created_at,
                Shipment::STAGE_DEPARTED_CHINA => $chinaDepartedAt,
                Shipment::STAGE_ARRIVED_AT_BORDER => $borderArrivedAt,
                Shipment::STAGE_BORDER_CROSSED => $borderCrossedAt,
                Shipment::STAGE_EN_ROUTE_TO_DUSHANBE => $enRouteToDushanbeAt,
                Shipment::STAGE_SORTING => $sortingAt,
                Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE => $tajikistanArrivedAt,
            ],
            stageEtaAt: $stage === Shipment::STAGE_DEPARTED_CHINA ? $stageEtaAt : null,
            estimatedArrivalAt: $estimatedArrivalAt,
            stageLocations: $stageLocations,
            stageProgress: $route['stage_progress'] ?? [],
        );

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
            'en_route_to_dushanbe_at' => $enRouteToDushanbeAt?->toIso8601String(),
            'sorting_at' => $sortingAt?->toIso8601String(),
            'tajikistan_arrived_at' => $tajikistanArrivedAt?->toIso8601String(),
            'stage_started_at' => $stageStartedAt?->toIso8601String(),
            'stage_duration_days' => $stageDurationDays,
            'stage_eta_at' => $stageEtaAt?->toIso8601String(),
            'estimated_arrival_at' => $estimatedArrivalAt?->toIso8601String(),
            'server_time' => $now->toIso8601String(),
            'current_location' => $currentLocation,
            'checkpoints' => $checkpoints,
            'steps' => $steps,
            'route' => $route,
        ];
    }

    /**
     * Resolve cargo tracking for a CustomerOrder (shipment-first, with fallback & post-arrival order stages).
     *
     * @return array<string, mixed>|null
     */
    public function forOrder(CustomerOrder $order, ?string $locale = null, ?CarbonInterface $now = null): ?array
    {
        if ($order->status === OrderStatus::CODE_CANCELLED) {
            return null;
        }

        $now ??= now();
        $destinationWarehouse = $this->routeWaypoints->resolveDestinationWarehouseForOrder($order);

        if ($order->shipment_id !== null) {
            $shipment = $order->relationLoaded('shipment')
                ? $order->shipment
                : $order->shipment()->first();

            if ($shipment instanceof Shipment) {
                $payload = $this->forShipment($shipment, $locale, $now, $destinationWarehouse);

                // If individual order moved forward into Sorting / Ready / Delivered after shipment arrival,
                // keep step 6 or step 7 synchronized on customer order view.
                $overrideStage = $this->resolvePostArrivalOrderOverrideStage($order, $payload['tracking_stage']);
                if ($overrideStage !== null) {
                    $syntheticShipment = $shipment->replicate();
                    $syntheticShipment->tracking_stage = $overrideStage;
                    $syntheticShipment->sorting_at ??= $order->updated_at;
                    $syntheticShipment->tajikistan_arrived_at ??= $order->updated_at;

                    $overridePayload = $this->forShipment($syntheticShipment, $locale, $now, $destinationWarehouse);
                    $overridePayload['shipment_id'] = $shipment->id;
                    $overridePayload['shipment_code'] = $shipment->shipment_code;

                    return $overridePayload;
                }

                return $payload;
            }
        }

        if (in_array($order->status, [
            OrderStatus::CODE_SORTING_CENTER,
            OrderStatus::CODE_READY_FOR_PICKUP,
            OrderStatus::CODE_DELIVERED_TO_CUSTOMER,
            OrderStatus::CODE_SENT_TO_SELECTED_WAREHOUSE,
            OrderStatus::CODE_ARRIVED_IN_TAJIKISTAN,
        ], true)) {
            $stage = match ($order->status) {
                OrderStatus::CODE_SORTING_CENTER => Shipment::STAGE_SORTING,
                default => Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE,
            };

            $progress = $stage === Shipment::STAGE_SORTING ? 0.95 : 1.0;
            $timestamp = $order->updated_at ?? $order->created_at;
            $route = $this->routeWaypoints->buildForProgress(
                progress: $progress,
                destinationWarehouse: $destinationWarehouse,
                locale: $locale,
            );

            return [
                'has_shipment' => false,
                'shipment_id' => null,
                'shipment_code' => null,
                'tracking_stage' => $stage,
                'stage_label' => Shipment::stageLabel($stage, $locale),
                'progress' => $progress,
                'progress_percent' => (int) round($progress * 100),
                'is_moving' => false,
                'active_segment' => 2,
                'china_to_border_days' => Shipment::DEFAULT_CHINA_TO_BORDER_DAYS,
                'border_to_warehouse_days' => Shipment::DEFAULT_BORDER_TO_WAREHOUSE_DAYS,
                'total_estimated_days' => Shipment::DEFAULT_CHINA_TO_BORDER_DAYS + Shipment::DEFAULT_BORDER_TO_WAREHOUSE_DAYS,
                'china_departed_at' => null,
                'border_arrived_at' => null,
                'border_crossed_at' => null,
                'en_route_to_dushanbe_at' => null,
                'sorting_at' => $stage === Shipment::STAGE_SORTING ? $timestamp?->toIso8601String() : null,
                'tajikistan_arrived_at' => $stage === Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE ? $timestamp?->toIso8601String() : null,
                'stage_started_at' => $timestamp?->toIso8601String(),
                'stage_duration_days' => null,
                'stage_eta_at' => null,
                'estimated_arrival_at' => null,
                'server_time' => $now->toIso8601String(),
                'current_location' => [
                    'lat' => (float) $route['truck']['lat'],
                    'lng' => (float) $route['truck']['lng'],
                    'name' => null,
                    'is_custom' => false,
                ],
                'checkpoints' => $this->buildLegacyCheckpoints(
                    stage: $stage,
                    progress: $progress,
                    shipmentCreatedAt: $order->created_at,
                    chinaDepartedAt: null,
                    borderArrivedAt: null,
                    borderCrossedAt: null,
                    tajikistanArrivedAt: $stage === Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE ? $timestamp : null,
                    stageEtaAt: null,
                    estimatedArrivalAt: null,
                ),
                'steps' => $this->buildSevenSteps(
                    stage: $stage,
                    polyline: $route['polyline'],
                    locale: $locale,
                    timestamps: [
                        Shipment::STAGE_AT_CHINA_WAREHOUSE => $order->created_at,
                        Shipment::STAGE_SORTING => $stage === Shipment::STAGE_SORTING ? $timestamp : null,
                        Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE => $stage === Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE ? $timestamp : null,
                    ],
                    stageEtaAt: null,
                    estimatedArrivalAt: null,
                ),
                'route' => $route,
            ];
        }

        if ($order->status === OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE) {
            $receivedAt = $order->updated_at ?? $order->created_at;
            $route = $this->routeWaypoints->buildForProgress(
                progress: 0.0,
                destinationWarehouse: $destinationWarehouse,
                locale: $locale,
            );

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
                'en_route_to_dushanbe_at' => null,
                'sorting_at' => null,
                'tajikistan_arrived_at' => null,
                'stage_started_at' => $receivedAt?->toIso8601String(),
                'stage_duration_days' => null,
                'stage_eta_at' => null,
                'estimated_arrival_at' => null,
                'server_time' => $now->toIso8601String(),
                'current_location' => [
                    'lat' => (float) $route['truck']['lat'],
                    'lng' => (float) $route['truck']['lng'],
                    'name' => null,
                    'is_custom' => false,
                ],
                'checkpoints' => $this->buildLegacyCheckpoints(
                    stage: Shipment::STAGE_AT_CHINA_WAREHOUSE,
                    progress: 0.0,
                    shipmentCreatedAt: $receivedAt,
                    chinaDepartedAt: null,
                    borderArrivedAt: null,
                    borderCrossedAt: null,
                    tajikistanArrivedAt: null,
                    stageEtaAt: null,
                    estimatedArrivalAt: null,
                ),
                'steps' => $this->buildSevenSteps(
                    stage: Shipment::STAGE_AT_CHINA_WAREHOUSE,
                    polyline: $route['polyline'],
                    locale: $locale,
                    timestamps: [
                        Shipment::STAGE_AT_CHINA_WAREHOUSE => $receivedAt,
                    ],
                    stageEtaAt: null,
                    estimatedArrivalAt: null,
                ),
                'route' => $route,
            ];
        }

        return null;
    }

    private function resolvePostArrivalOrderOverrideStage(CustomerOrder $order, string $shipmentStage): ?string
    {
        if (! in_array($shipmentStage, [
            Shipment::STAGE_SORTING,
            Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE,
        ], true)) {
            return null;
        }

        if (in_array($order->status, [
            OrderStatus::CODE_READY_FOR_PICKUP,
            OrderStatus::CODE_DELIVERED_TO_CUSTOMER,
            OrderStatus::CODE_SENT_TO_SELECTED_WAREHOUSE,
        ], true) && $shipmentStage !== Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE) {
            return Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE;
        }

        if ($order->status === OrderStatus::CODE_SORTING_CENTER && $shipmentStage !== Shipment::STAGE_SORTING) {
            return Shipment::STAGE_SORTING;
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildLegacyCheckpoints(
        string $stage,
        float $progress,
        ?CarbonInterface $shipmentCreatedAt,
        ?CarbonInterface $chinaDepartedAt,
        ?CarbonInterface $borderArrivedAt,
        ?CarbonInterface $borderCrossedAt,
        ?CarbonInterface $tajikistanArrivedAt,
        ?CarbonInterface $stageEtaAt,
        ?CarbonInterface $estimatedArrivalAt,
    ): array {
        $borderReached = in_array($stage, [
            Shipment::STAGE_ARRIVED_AT_BORDER,
            Shipment::STAGE_BORDER_CROSSED,
            Shipment::STAGE_EN_ROUTE_TO_DUSHANBE,
            Shipment::STAGE_SORTING,
            Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE,
        ], true) || $progress >= 0.5;

        $warehouseReached = $stage === Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE || $progress >= 1.0;
        $chinaReached = $stage !== Shipment::STAGE_AT_CHINA_WAREHOUSE || $chinaDepartedAt !== null || $shipmentCreatedAt !== null;

        return [
            [
                'key' => 'china_warehouse',
                'position' => 0.0,
                'reached' => $chinaReached,
                'date' => ($chinaDepartedAt ?? $shipmentCreatedAt)?->toIso8601String(),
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
    }

    /**
     * @param  list<array{lat: float, lng: float, t: float}>  $polyline
     * @param  array<string, ?CarbonInterface>  $timestamps
     * @param  array<string, array{lat: float, lng: float, name: ?string}>  $stageLocations
     * @param  array<string, float>  $stageProgress
     * @return list<array<string, mixed>>
     */
    private function buildSevenSteps(
        string $stage,
        array $polyline,
        ?string $locale,
        array $timestamps,
        ?CarbonInterface $stageEtaAt,
        ?CarbonInterface $estimatedArrivalAt,
        array $stageLocations = [],
        array $stageProgress = [],
    ): array {
        $definitions = [
            ['key' => Shipment::STAGE_AT_CHINA_WAREHOUSE, 'position' => $stageProgress[Shipment::STAGE_AT_CHINA_WAREHOUSE] ?? 0.0],
            ['key' => Shipment::STAGE_DEPARTED_CHINA, 'position' => $stageProgress[Shipment::STAGE_DEPARTED_CHINA] ?? 0.25],
            ['key' => Shipment::STAGE_ARRIVED_AT_BORDER, 'position' => $stageProgress[Shipment::STAGE_ARRIVED_AT_BORDER] ?? 0.5],
            ['key' => Shipment::STAGE_BORDER_CROSSED, 'position' => $stageProgress[Shipment::STAGE_BORDER_CROSSED] ?? 0.55],
            ['key' => Shipment::STAGE_EN_ROUTE_TO_DUSHANBE, 'position' => $stageProgress[Shipment::STAGE_EN_ROUTE_TO_DUSHANBE] ?? 0.72],
            ['key' => Shipment::STAGE_SORTING, 'position' => $stageProgress[Shipment::STAGE_SORTING] ?? 0.95],
            ['key' => Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE, 'position' => $stageProgress[Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE] ?? 1.0],
        ];

        $stageOrder = array_flip(Shipment::TRACKING_STAGES);
        $currentIndex = $stageOrder[$stage] ?? 0;

        $steps = [];
        foreach ($definitions as $index => $def) {
            $key = $def['key'];
            $customLoc = $stageLocations[$key] ?? null;
            $coords = $customLoc !== null
                ? ['lat' => $customLoc['lat'], 'lng' => $customLoc['lng']]
                : $this->routeWaypoints->interpolate($polyline, $def['position']);

            $eta = match ($key) {
                Shipment::STAGE_ARRIVED_AT_BORDER => $index > $currentIndex ? $stageEtaAt?->toIso8601String() : null,
                Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE => $index > $currentIndex ? $estimatedArrivalAt?->toIso8601String() : null,
                default => null,
            };

            $steps[] = [
                'step_number' => $index + 1,
                'key' => $key,
                'label' => Shipment::stageLabel($key, $locale),
                'position' => $def['position'],
                'reached' => $index <= $currentIndex,
                'is_current' => $index === $currentIndex,
                'date' => ($timestamps[$key] ?? null)?->toIso8601String(),
                'eta' => $eta,
                'lat' => $coords['lat'],
                'lng' => $coords['lng'],
                'location_name' => $customLoc['name'] ?? null,
            ];
        }

        return $steps;
    }
}
