<?php

namespace App\Services\Warehouse;

use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Models\OrderStatus;
use App\Models\OrderStatusHistory;
use App\Models\Shipment;
use App\Services\Order\OrderAuditLogger;
use App\Services\Order\OrderStatusService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShipmentService
{
    public function __construct(
        private readonly OrderAuditLogger $auditLogger,
    ) {}

    public function unassignedOrdersQuery(?string $search = null): Builder
    {
        return CustomerOrder::query()
            ->with(['user', 'items', 'orderStatus', 'warehouse'])
            ->whereNull('shipment_id')
            ->where('status', '!=', OrderStatus::CODE_CANCELLED)
            ->when($search, function (Builder $query) use ($search): void {
                $query->where(function (Builder $inner) use ($search): void {
                    $inner->where('id', $search)
                        ->orWhere('elim_order_id', 'like', '%'.$search.'%')
                        ->orWhere('parcel_tracking_id', 'like', '%'.$search.'%')
                        ->orWhereHas('user', fn (Builder $userQuery) => $userQuery
                            ->where('name', 'like', '%'.$search.'%')
                            ->orWhere('phone', 'like', '%'.$search.'%'));
                });
            })
            ->latest('id');
    }

    public function listUnassignedOrders(?string $search = null): Collection
    {
        return $this->unassignedOrdersQuery($search)->get();
    }

    public function paginateAllShipments(
        ?string $search = null,
        ?string $statusFilter = null,
        ?string $stageFilter = null,
        int $perPage = 15,
    ): LengthAwarePaginator {
        return $this->baseShipmentQuery($search, $statusFilter)
            ->when($stageFilter, fn (Builder $query) => $query->where('tracking_stage', $stageFilter))
            ->paginate($perPage);
    }

    public function paginateChinaShipments(
        ?string $search = null,
        ?string $statusFilter = null,
        int $perPage = 15,
    ): LengthAwarePaginator {
        return $this->baseShipmentQuery($search, $statusFilter)
            ->paginate($perPage);
    }

    public function paginateTajikistanShipments(
        Admin $admin,
        ?string $search = null,
        ?string $statusFilter = null,
        int $perPage = 15,
    ): LengthAwarePaginator {
        return $this->tajikistanShipmentsQuery($admin, $search, $statusFilter)
            ->paginate($perPage);
    }

    public function tajikistanShipmentsQuery(
        Admin $admin,
        ?string $search = null,
        ?string $statusFilter = null,
    ): Builder {
        $query = $this->baseShipmentQuery($search, $statusFilter)
            ->whereHas('orders', function (Builder $orderQuery) use ($admin): void {
                $orderQuery->whereNotNull('warehouse_id');

                if ($admin->isTajikistanWarehouseStaff()) {
                    $orderQuery->where('warehouse_id', $admin->warehouse_id);
                }
            });

        if ($admin->isTajikistanWarehouseStaff()) {
            $query->withCount([
                'orders' => fn (Builder $orderQuery) => $orderQuery->where('warehouse_id', $admin->warehouse_id),
            ]);
        }

        return $query;
    }

    public function ensureChinaShipmentAccessible(Admin $admin, Shipment $shipment): void
    {
        if (! $admin->canAccessChinaWarehousePanel()) {
            abort(403);
        }
    }

    public function ensureTajikistanShipmentAccessible(Admin $admin, Shipment $shipment): void
    {
        if (! $admin->canAccessTajikistanWarehousePanel()) {
            abort(403);
        }

        if ($admin->isTajikistanWarehouseStaff()) {
            $hasWarehouseOrder = $shipment->orders()
                ->where('warehouse_id', $admin->warehouse_id)
                ->exists();

            if (! $hasWarehouseOrder) {
                abort(403);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createShipment(Admin $admin, array $data): Shipment
    {
        $shipmentCode = trim((string) ($data['shipment_code'] ?? ''));
        $statusCode = trim((string) ($data['status'] ?? OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE));
        $notes = isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null;
        $orderIds = array_values(array_unique(array_map('intval', array_filter((array) ($data['order_ids'] ?? [])))));
        $chinaToBorderDays = (int) ($data['china_to_border_days'] ?? Shipment::DEFAULT_CHINA_TO_BORDER_DAYS);
        $borderToWarehouseDays = (int) ($data['border_to_warehouse_days'] ?? Shipment::DEFAULT_BORDER_TO_WAREHOUSE_DAYS);
        $chinaDepartedAtInput = isset($data['china_departed_at']) && trim((string) $data['china_departed_at']) !== ''
            ? trim((string) $data['china_departed_at'])
            : null;
        $trackingStageInput = isset($data['tracking_stage']) && trim((string) $data['tracking_stage']) !== ''
            ? trim((string) $data['tracking_stage'])
            : null;

        validator([
            'shipment_code' => $shipmentCode,
            'status' => $statusCode,
            'notes' => $notes,
            'order_ids' => $orderIds,
            'china_to_border_days' => $chinaToBorderDays,
            'border_to_warehouse_days' => $borderToWarehouseDays,
            'china_departed_at' => $chinaDepartedAtInput,
            'tracking_stage' => $trackingStageInput,
        ], [
            'shipment_code' => ['required', 'string', 'max:120', 'unique:shipments,shipment_code'],
            'status' => ['required', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'order_ids' => ['required', 'array', 'min:1'],
            'order_ids.*' => ['integer', 'exists:customer_orders,id'],
            'china_to_border_days' => ['required', 'integer', 'min:1', 'max:365'],
            'border_to_warehouse_days' => ['required', 'integer', 'min:1', 'max:365'],
            'china_departed_at' => ['nullable', 'date'],
            'tracking_stage' => ['nullable', 'string', Rule::in(Shipment::TRACKING_STAGES)],
        ], [
            'shipment_code.required' => __('admin.shipment_code_required'),
            'shipment_code.unique' => __('admin.shipment_code_already_exists'),
            'order_ids.required' => __('admin.shipment_orders_required'),
            'order_ids.min' => __('admin.shipment_orders_required'),
        ])->validate();

        $status = $this->resolveValidStatus($statusCode);
        $trackingStage = $trackingStageInput ?? $this->inferStageFromStatus($status->code);

        return DB::transaction(function () use (
            $admin,
            $shipmentCode,
            $status,
            $notes,
            $orderIds,
            $chinaToBorderDays,
            $borderToWarehouseDays,
            $chinaDepartedAtInput,
            $trackingStage
        ): Shipment {
            $orders = CustomerOrder::query()
                ->whereIn('id', $orderIds)
                ->lockForUpdate()
                ->get();

            if ($orders->count() !== count($orderIds)) {
                throw ValidationException::withMessages([
                    'order_ids' => [__('admin.shipment_orders_invalid')],
                ]);
            }

            foreach ($orders as $order) {
                if ($order->status === OrderStatus::CODE_CANCELLED) {
                    throw ValidationException::withMessages([
                        'order_ids' => [__('admin.shipment_cancelled_order_not_allowed', ['id' => $order->id])],
                    ]);
                }

                if ($order->shipment_id !== null) {
                    throw ValidationException::withMessages([
                        'order_ids' => [__('admin.shipment_order_already_assigned', ['id' => $order->id])],
                    ]);
                }
            }

            $isSorting = $trackingStage === Shipment::STAGE_SORTING || $status->code === OrderStatus::CODE_SORTING_CENTER;
            $isTajikistanStatus = $trackingStage === Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE
                || (! $isSorting && in_array($status->code, Shipment::TAJIKISTAN_RECEIVED_STATUSES, true));
            $now = now();
            $chinaDepartedAt = $chinaDepartedAtInput !== null
                ? Carbon::parse($chinaDepartedAtInput)
                : ($trackingStage !== Shipment::STAGE_AT_CHINA_WAREHOUSE ? $now : null);

            $shipment = Shipment::query()->create([
                'shipment_code' => $shipmentCode,
                'status' => $status->code,
                'tracking_stage' => $trackingStage,
                'china_to_border_days' => $chinaToBorderDays,
                'border_to_warehouse_days' => $borderToWarehouseDays,
                'china_departed_at' => $chinaDepartedAt,
                'sorting_at' => $isSorting || $isTajikistanStatus ? $now : null,
                'tajikistan_arrived_at' => $isTajikistanStatus ? $now : null,
                'notes' => $notes,
                'created_by_admin_id' => $admin->id,
                'received_in_tajikistan_at' => $isTajikistanStatus ? $now : null,
                'received_by_admin_id' => $isTajikistanStatus ? $admin->id : null,
            ]);

            $this->auditLogger->withContext(
                OrderStatusHistory::SOURCE_MANUAL,
                $admin,
                sprintf('Assigned to shipment %s', $shipmentCode),
                ['shipment_id' => $shipment->id, 'shipment_code' => $shipmentCode],
                function () use ($orders, $shipment, $status): void {
                    foreach ($orders as $order) {
                        $order->update([
                            'shipment_id' => $shipment->id,
                            'status' => $status->code,
                        ]);
                    }
                }
            );

            return $shipment->fresh(['orderStatus', 'orders.user', 'orders.orderStatus', 'orders.warehouse']);
        });
    }

    /**
     * @param  list<int|string>  $orderIds
     */
    public function attachOrders(Shipment $shipment, array $orderIds): Shipment
    {
        if ($shipment->isStatusUpdateLocked()) {
            throw ValidationException::withMessages([
                'shipment' => [__('admin.shipment_status_locked_in_tajikistan')],
            ]);
        }

        $orderIds = array_values(array_unique(array_map('intval', array_filter($orderIds))));

        if ($orderIds === []) {
            throw ValidationException::withMessages([
                'order_ids' => [__('admin.shipment_orders_required')],
            ]);
        }

        return DB::transaction(function () use ($shipment, $orderIds): Shipment {
            $orders = CustomerOrder::query()
                ->whereIn('id', $orderIds)
                ->lockForUpdate()
                ->get();

            if ($orders->count() !== count($orderIds)) {
                throw ValidationException::withMessages([
                    'order_ids' => [__('admin.shipment_orders_invalid')],
                ]);
            }

            foreach ($orders as $order) {
                if ($order->status === OrderStatus::CODE_CANCELLED) {
                    throw ValidationException::withMessages([
                        'order_ids' => [__('admin.shipment_cancelled_order_not_allowed', ['id' => $order->id])],
                    ]);
                }

                if ($order->shipment_id !== null && (int) $order->shipment_id !== (int) $shipment->id) {
                    throw ValidationException::withMessages([
                        'order_ids' => [__('admin.shipment_order_already_assigned', ['id' => $order->id])],
                    ]);
                }
            }

            $this->auditLogger->withContext(
                OrderStatusHistory::SOURCE_MANUAL,
                null,
                sprintf('Attached to shipment %s', $shipment->shipment_code),
                ['shipment_id' => $shipment->id, 'shipment_code' => $shipment->shipment_code],
                function () use ($orders, $shipment): void {
                    foreach ($orders as $order) {
                        $order->update([
                            'shipment_id' => $shipment->id,
                            'status' => $shipment->status,
                        ]);
                    }
                }
            );

            return $shipment->fresh(['orderStatus', 'orders.user', 'orders.orderStatus', 'orders.warehouse']);
        });
    }

    public function detachOrder(Shipment $shipment, CustomerOrder $order): Shipment
    {
        if ($shipment->isStatusUpdateLocked()) {
            throw ValidationException::withMessages([
                'shipment' => [__('admin.shipment_status_locked_in_tajikistan')],
            ]);
        }

        if ((int) $order->shipment_id !== (int) $shipment->id) {
            throw ValidationException::withMessages([
                'order' => [__('admin.shipment_orders_invalid')],
            ]);
        }

        if ($shipment->orders()->count() <= 1) {
            throw ValidationException::withMessages([
                'order' => [__('admin.shipment_must_have_at_least_one_order')],
            ]);
        }

        $order->update(['shipment_id' => null]);

        return $shipment->fresh(['orderStatus', 'orders.user', 'orders.orderStatus', 'orders.warehouse']);
    }

    public function updateShipmentStatus(Shipment $shipment, string $statusCode, ?Admin $admin = null): Shipment
    {
        if ($shipment->isStatusUpdateLocked()) {
            throw ValidationException::withMessages([
                'statusCode' => [__('admin.shipment_status_locked_in_tajikistan')],
            ]);
        }

        $status = $this->resolveValidStatus($statusCode);

        return DB::transaction(function () use ($shipment, $status, $admin): Shipment {
            $inferredStage = $this->inferStageFromStatus($status->code, $shipment->effectiveTrackingStage());

            $updates = [
                'status' => $status->code,
                'tracking_stage' => $inferredStage,
            ];

            if ($inferredStage === Shipment::STAGE_DEPARTED_CHINA && $shipment->china_departed_at === null) {
                $updates['china_departed_at'] = now();
            }

            if (in_array($status->code, Shipment::TAJIKISTAN_RECEIVED_STATUSES, true)) {
                $now = now();
                $updates['china_departed_at'] = $shipment->china_departed_at ?? $now;
                $updates['border_arrived_at'] = $shipment->border_arrived_at ?? $now;
                $updates['border_crossed_at'] = $shipment->border_crossed_at ?? $now;
                $updates['en_route_to_dushanbe_at'] = $shipment->en_route_to_dushanbe_at ?? $now;
                $updates['sorting_at'] = $shipment->sorting_at ?? $now;

                if ($inferredStage === Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE) {
                    $updates['tajikistan_arrived_at'] = $shipment->tajikistan_arrived_at ?? $now;
                    $updates['received_in_tajikistan_at'] = $shipment->received_in_tajikistan_at ?? $now;
                    $updates['received_by_admin_id'] = $shipment->received_by_admin_id ?? $admin?->id;
                }
            }

            $shipment->update($updates);

            $orders = $shipment->orders()
                ->where('status', '!=', OrderStatus::CODE_CANCELLED)
                ->get();

            $this->auditLogger->withContext(
                OrderStatusHistory::SOURCE_MANUAL,
                $admin,
                sprintf('Shipment %s status updated', $shipment->shipment_code),
                ['shipment_id' => $shipment->id, 'shipment_code' => $shipment->shipment_code],
                function () use ($orders, $status): void {
                    foreach ($orders as $order) {
                        $order->update(['status' => $status->code]);
                    }
                }
            );

            return $shipment->fresh(['orderStatus', 'orders.user', 'orders.orderStatus', 'orders.warehouse']);
        });
    }

    /**
     * Configure shipment-level estimated transit durations, actual milestone dates,
     * and manual cargo tracking stage overrides, cascading corresponding order status updates.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateCargoTracking(
        Shipment $shipment,
        array $data,
        ?Admin $admin = null,
        bool $allowUnlockedOverride = false,
    ): Shipment {
        if (! $allowUnlockedOverride && $shipment->isStatusUpdateLocked()) {
            throw ValidationException::withMessages([
                'trackingStage' => [__('admin.shipment_status_locked_in_tajikistan')],
            ]);
        }

        $trackingStage = trim((string) ($data['tracking_stage'] ?? $shipment->effectiveTrackingStage()));
        $chinaToBorderDays = (int) ($data['china_to_border_days'] ?? $shipment->china_to_border_days ?? Shipment::DEFAULT_CHINA_TO_BORDER_DAYS);
        $borderToWarehouseDays = (int) ($data['border_to_warehouse_days'] ?? $shipment->border_to_warehouse_days ?? Shipment::DEFAULT_BORDER_TO_WAREHOUSE_DAYS);

        $parseNullableDate = static function (mixed $value): ?Carbon {
            if ($value instanceof Carbon) {
                return $value;
            }
            if (! is_string($value) || trim($value) === '') {
                return null;
            }

            return Carbon::parse(trim($value));
        };

        validator([
            'tracking_stage' => $trackingStage,
            'china_to_border_days' => $chinaToBorderDays,
            'border_to_warehouse_days' => $borderToWarehouseDays,
            'china_departed_at' => $data['china_departed_at'] ?? null,
            'border_arrived_at' => $data['border_arrived_at'] ?? null,
            'border_crossed_at' => $data['border_crossed_at'] ?? null,
            'en_route_to_dushanbe_at' => $data['en_route_to_dushanbe_at'] ?? null,
            'sorting_at' => $data['sorting_at'] ?? null,
            'tajikistan_arrived_at' => $data['tajikistan_arrived_at'] ?? null,
            'current_latitude' => $data['current_latitude'] ?? null,
            'current_longitude' => $data['current_longitude'] ?? null,
            'current_location_name' => $data['current_location_name'] ?? null,
        ], [
            'tracking_stage' => ['required', 'string', Rule::in(Shipment::TRACKING_STAGES)],
            'china_to_border_days' => ['required', 'integer', 'min:1', 'max:365'],
            'border_to_warehouse_days' => ['required', 'integer', 'min:1', 'max:365'],
            'china_departed_at' => ['nullable', 'date'],
            'border_arrived_at' => ['nullable', 'date'],
            'border_crossed_at' => ['nullable', 'date'],
            'en_route_to_dushanbe_at' => ['nullable', 'date'],
            'sorting_at' => ['nullable', 'date'],
            'tajikistan_arrived_at' => ['nullable', 'date'],
            'current_latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:current_longitude'],
            'current_longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:current_latitude'],
            'current_location_name' => ['nullable', 'string', 'max:120'],
        ])->validate();

        $chinaDepartedAt = array_key_exists('china_departed_at', $data)
            ? $parseNullableDate($data['china_departed_at'])
            : $shipment->china_departed_at;
        $borderArrivedAt = array_key_exists('border_arrived_at', $data)
            ? $parseNullableDate($data['border_arrived_at'])
            : $shipment->border_arrived_at;
        $borderCrossedAt = array_key_exists('border_crossed_at', $data)
            ? $parseNullableDate($data['border_crossed_at'])
            : $shipment->border_crossed_at;
        $enRouteToDushanbeAt = array_key_exists('en_route_to_dushanbe_at', $data)
            ? $parseNullableDate($data['en_route_to_dushanbe_at'])
            : $shipment->en_route_to_dushanbe_at;
        $sortingAt = array_key_exists('sorting_at', $data)
            ? $parseNullableDate($data['sorting_at'])
            : $shipment->sorting_at;
        $tajikistanArrivedAt = array_key_exists('tajikistan_arrived_at', $data)
            ? $parseNullableDate($data['tajikistan_arrived_at'])
            : $shipment->tajikistan_arrived_at;

        $now = now();
        $stageRank = array_flip(Shipment::TRACKING_STAGES);
        $targetRank = $stageRank[$trackingStage] ?? 0;

        if ($targetRank >= ($stageRank[Shipment::STAGE_DEPARTED_CHINA] ?? 1)) {
            $chinaDepartedAt ??= $now;
        }
        if ($targetRank >= ($stageRank[Shipment::STAGE_ARRIVED_AT_BORDER] ?? 2)) {
            $borderArrivedAt ??= $now;
        }
        if ($targetRank >= ($stageRank[Shipment::STAGE_BORDER_CROSSED] ?? 3)) {
            $borderCrossedAt ??= $now;
        }
        if ($targetRank >= ($stageRank[Shipment::STAGE_EN_ROUTE_TO_DUSHANBE] ?? 4)) {
            $enRouteToDushanbeAt ??= $now;
        }
        if ($targetRank >= ($stageRank[Shipment::STAGE_SORTING] ?? 5)) {
            $sortingAt ??= $now;
        }
        if ($targetRank >= ($stageRank[Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE] ?? 6)) {
            $tajikistanArrivedAt ??= $now;
        }

        $mappedOrderStatusCode = $this->orderStatusCodeForTrackingStage($trackingStage, $shipment->status);
        $targetStatus = $this->resolveValidStatus($mappedOrderStatusCode);

        $stageLocations = is_array($shipment->stage_locations) ? $shipment->stage_locations : [];
        $hasLocationKeys = array_key_exists('current_latitude', $data)
            || array_key_exists('current_longitude', $data)
            || array_key_exists('clear_stage_location', $data);
        $clearLocation = (bool) ($data['clear_stage_location'] ?? false);
        $rawLat = $data['current_latitude'] ?? null;
        $rawLng = $data['current_longitude'] ?? null;
        $rawLocationName = isset($data['current_location_name']) && trim((string) $data['current_location_name']) !== ''
            ? trim((string) $data['current_location_name'])
            : null;

        if (! $clearLocation && $rawLat !== null && $rawLat !== '' && $rawLng !== null && $rawLng !== '') {
            $resolvedLat = round((float) $rawLat, 7);
            $resolvedLng = round((float) $rawLng, 7);
            $resolvedLocationName = $rawLocationName;

            $stageLocations[$trackingStage] = [
                'lat' => $resolvedLat,
                'lng' => $resolvedLng,
                'name' => $resolvedLocationName,
                'updated_at' => $now->toIso8601String(),
            ];
        } elseif ($hasLocationKeys) {
            unset($stageLocations[$trackingStage]);
            $resolvedLat = null;
            $resolvedLng = null;
            $resolvedLocationName = null;
        } else {
            $existingForStage = $stageLocations[$trackingStage] ?? null;
            $resolvedLat = is_array($existingForStage) && is_numeric($existingForStage['lat'] ?? null)
                ? round((float) $existingForStage['lat'], 7)
                : null;
            $resolvedLng = is_array($existingForStage) && is_numeric($existingForStage['lng'] ?? null)
                ? round((float) $existingForStage['lng'], 7)
                : null;
            $resolvedLocationName = is_array($existingForStage) && isset($existingForStage['name']) && trim((string) $existingForStage['name']) !== ''
                ? trim((string) $existingForStage['name'])
                : null;
        }

        return DB::transaction(function () use (
            $shipment,
            $admin,
            $trackingStage,
            $chinaToBorderDays,
            $borderToWarehouseDays,
            $chinaDepartedAt,
            $borderArrivedAt,
            $borderCrossedAt,
            $enRouteToDushanbeAt,
            $sortingAt,
            $tajikistanArrivedAt,
            $resolvedLat,
            $resolvedLng,
            $resolvedLocationName,
            $stageLocations,
            $targetStatus
        ): Shipment {
            $isArrivedTj = $trackingStage === Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE;

            $shipment->update([
                'tracking_stage' => $trackingStage,
                'status' => $targetStatus->code,
                'china_to_border_days' => $chinaToBorderDays,
                'border_to_warehouse_days' => $borderToWarehouseDays,
                'china_departed_at' => $chinaDepartedAt,
                'border_arrived_at' => $borderArrivedAt,
                'border_crossed_at' => $borderCrossedAt,
                'en_route_to_dushanbe_at' => $enRouteToDushanbeAt,
                'sorting_at' => $sortingAt,
                'tajikistan_arrived_at' => $isArrivedTj ? $tajikistanArrivedAt : null,
                'current_latitude' => $resolvedLat,
                'current_longitude' => $resolvedLng,
                'current_location_name' => $resolvedLocationName,
                'stage_locations' => $stageLocations !== [] ? $stageLocations : null,
                'received_in_tajikistan_at' => $isArrivedTj
                    ? ($shipment->received_in_tajikistan_at ?? $tajikistanArrivedAt)
                    : null,
                'received_by_admin_id' => $isArrivedTj
                    ? ($shipment->received_by_admin_id ?? $admin?->id)
                    : null,
            ]);

            $orders = $shipment->orders()
                ->where('status', '!=', OrderStatus::CODE_CANCELLED)
                ->get();

            $locationSuffix = $resolvedLat !== null && $resolvedLng !== null
                ? sprintf(
                    ' @ %s%s, %s',
                    $resolvedLocationName ? $resolvedLocationName.' (' : '',
                    $resolvedLat,
                    $resolvedLng.($resolvedLocationName ? ')' : '')
                )
                : '';

            $this->auditLogger->withContext(
                OrderStatusHistory::SOURCE_MANUAL,
                $admin,
                sprintf(
                    'Shipment %s cargo tracking updated (%s%s)',
                    $shipment->shipment_code,
                    Shipment::stageLabel($trackingStage, 'en'),
                    $locationSuffix
                ),
                array_filter([
                    'shipment_id' => $shipment->id,
                    'shipment_code' => $shipment->shipment_code,
                    'tracking_stage' => $trackingStage,
                    'current_latitude' => $resolvedLat,
                    'current_longitude' => $resolvedLng,
                    'current_location_name' => $resolvedLocationName,
                ], fn (mixed $v): bool => $v !== null),
                function () use ($orders, $targetStatus): void {
                    foreach ($orders as $order) {
                        if ($order->status !== $targetStatus->code) {
                            $order->update(['status' => $targetStatus->code]);
                        }
                    }
                }
            );

            return $shipment->fresh(['orderStatus', 'orders.user', 'orders.orderStatus', 'orders.warehouse']);
        });
    }

    public function markReceivedInTajikistan(
        Shipment $shipment,
        Admin $admin,
        ?string $statusCode = null,
    ): Shipment {
        if ($shipment->isStatusUpdateLocked()) {
            throw ValidationException::withMessages([
                'shipment' => [__('admin.shipment_already_received_in_tajikistan')],
            ]);
        }

        $targetStatusCode = $statusCode ?: OrderStatus::CODE_ARRIVED_IN_TAJIKISTAN;
        $status = $this->resolveValidStatus($targetStatusCode);

        return DB::transaction(function () use ($shipment, $admin, $status): Shipment {
            $now = now();
            $finalStageLoc = $shipment->stageLocation(Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE);

            $shipment->update([
                'status' => $status->code,
                'tracking_stage' => Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE,
                'china_departed_at' => $shipment->china_departed_at ?? $now,
                'border_arrived_at' => $shipment->border_arrived_at ?? $now,
                'border_crossed_at' => $shipment->border_crossed_at ?? $now,
                'en_route_to_dushanbe_at' => $shipment->en_route_to_dushanbe_at ?? $now,
                'sorting_at' => $shipment->sorting_at ?? $now,
                'tajikistan_arrived_at' => $shipment->tajikistan_arrived_at ?? $now,
                'current_latitude' => $finalStageLoc['lat'] ?? null,
                'current_longitude' => $finalStageLoc['lng'] ?? null,
                'current_location_name' => $finalStageLoc['name'] ?? null,
                'received_in_tajikistan_at' => $now,
                'received_by_admin_id' => $admin->id,
            ]);

            $orders = $shipment->orders()
                ->where('status', '!=', OrderStatus::CODE_CANCELLED)
                ->get();

            $this->auditLogger->withContext(
                OrderStatusHistory::SOURCE_MANUAL,
                $admin,
                sprintf('Shipment %s received at Tajikistan warehouse', $shipment->shipment_code),
                ['shipment_id' => $shipment->id, 'shipment_code' => $shipment->shipment_code],
                function () use ($orders, $status): void {
                    foreach ($orders as $order) {
                        $order->update(['status' => $status->code]);
                    }
                }
            );

            return $shipment->fresh(['orderStatus', 'orders.user', 'orders.orderStatus', 'orders.warehouse']);
        });
    }

    protected function inferStageFromStatus(string $statusCode, ?string $currentStage = null): string
    {
        if ($statusCode === OrderStatus::CODE_SORTING_CENTER) {
            return Shipment::STAGE_SORTING;
        }

        if (in_array($statusCode, Shipment::TAJIKISTAN_RECEIVED_STATUSES, true)) {
            return Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE;
        }

        if ($statusCode === OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN) {
            if (in_array($currentStage, [
                Shipment::STAGE_ARRIVED_AT_BORDER,
                Shipment::STAGE_BORDER_CROSSED,
                Shipment::STAGE_EN_ROUTE_TO_DUSHANBE,
            ], true)) {
                return $currentStage;
            }

            return Shipment::STAGE_DEPARTED_CHINA;
        }

        return Shipment::STAGE_AT_CHINA_WAREHOUSE;
    }

    protected function orderStatusCodeForTrackingStage(string $stage, string $currentOrderStatus): string
    {
        return match ($stage) {
            Shipment::STAGE_AT_CHINA_WAREHOUSE => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
            Shipment::STAGE_DEPARTED_CHINA,
            Shipment::STAGE_ARRIVED_AT_BORDER,
            Shipment::STAGE_BORDER_CROSSED,
            Shipment::STAGE_EN_ROUTE_TO_DUSHANBE => OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN,
            Shipment::STAGE_SORTING => OrderStatus::CODE_SORTING_CENTER,
            Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE => in_array($currentOrderStatus, [
                OrderStatus::CODE_ARRIVED_IN_TAJIKISTAN,
                OrderStatus::CODE_SENT_TO_SELECTED_WAREHOUSE,
                OrderStatus::CODE_READY_FOR_PICKUP,
                OrderStatus::CODE_DELIVERED_TO_CUSTOMER,
            ], true)
                ? $currentOrderStatus
                : OrderStatus::CODE_ARRIVED_IN_TAJIKISTAN,
            default => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
        };
    }

    protected function resolveValidStatus(string $statusCode): OrderStatus
    {
        if (in_array($statusCode, OrderStatusService::FLOW_ONLY_STATUS_CODES, true)) {
            throw ValidationException::withMessages([
                'statusCode' => [__('admin.order_status_requires_pickup_flow')],
            ]);
        }

        if ($statusCode === OrderStatus::CODE_CANCELLED) {
            throw ValidationException::withMessages([
                'statusCode' => [__('admin.order_status_cancel_via_button_only')],
            ]);
        }

        $status = OrderStatus::query()
            ->where('code', $statusCode)
            ->where('is_active', true)
            ->first();

        if (! $status) {
            throw ValidationException::withMessages([
                'statusCode' => [__('admin.order_status_not_available')],
            ]);
        }

        return $status;
    }

    protected function baseShipmentQuery(?string $search = null, ?string $statusFilter = null): Builder
    {
        return Shipment::query()
            ->with(['orderStatus', 'createdByAdmin', 'receivedByAdmin'])
            ->withCount('orders')
            ->when($search, function (Builder $query) use ($search): void {
                $query->where(function (Builder $inner) use ($search): void {
                    $inner->where('shipment_code', 'like', '%'.$search.'%')
                        ->orWhereHas('orders', function (Builder $orderQuery) use ($search): void {
                            $orderQuery->where('id', $search)
                                ->orWhere('elim_order_id', 'like', '%'.$search.'%')
                                ->orWhere('parcel_tracking_id', 'like', '%'.$search.'%');
                        });
                });
            })
            ->when($statusFilter, fn (Builder $query) => $query->where('status', $statusFilter))
            ->latest('id');
    }
}
