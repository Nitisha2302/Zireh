<?php

namespace App\Models;

use App\Services\Warehouse\ShipmentCargoTrackingCalculator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Shipment extends Model
{
    public const STAGE_AT_CHINA_WAREHOUSE = 'at_china_warehouse';

    public const STAGE_DEPARTED_CHINA = 'departed_china';

    public const STAGE_ARRIVED_AT_BORDER = 'arrived_at_border';

    public const STAGE_BORDER_CROSSED = 'border_crossed';

    public const STAGE_EN_ROUTE_TO_DUSHANBE = 'en_route_to_dushanbe';

    public const STAGE_SORTING = 'sorting';

    public const STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE = 'arrived_at_tajikistan_warehouse';

    public const DEFAULT_CHINA_TO_BORDER_DAYS = 5;

    public const DEFAULT_BORDER_TO_WAREHOUSE_DAYS = 6;

    /** @var list<string> */
    public const TRACKING_STAGES = [
        self::STAGE_AT_CHINA_WAREHOUSE,
        self::STAGE_DEPARTED_CHINA,
        self::STAGE_ARRIVED_AT_BORDER,
        self::STAGE_BORDER_CROSSED,
        self::STAGE_EN_ROUTE_TO_DUSHANBE,
        self::STAGE_SORTING,
        self::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE,
    ];

    /** @var list<string> */
    public const TAJIKISTAN_RECEIVED_STATUSES = [
        OrderStatus::CODE_ARRIVED_IN_TAJIKISTAN,
        OrderStatus::CODE_SORTING_CENTER,
        OrderStatus::CODE_SENT_TO_SELECTED_WAREHOUSE,
        OrderStatus::CODE_READY_FOR_PICKUP,
        OrderStatus::CODE_DELIVERED_TO_CUSTOMER,
    ];

    protected $fillable = [
        'shipment_code',
        'status',
        'tracking_stage',
        'china_to_border_days',
        'border_to_warehouse_days',
        'china_departed_at',
        'border_arrived_at',
        'border_crossed_at',
        'en_route_to_dushanbe_at',
        'sorting_at',
        'tajikistan_arrived_at',
        'current_latitude',
        'current_longitude',
        'current_location_name',
        'stage_locations',
        'notes',
        'created_by_admin_id',
        'received_in_tajikistan_at',
        'received_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'china_to_border_days' => 'integer',
            'border_to_warehouse_days' => 'integer',
            'china_departed_at' => 'datetime',
            'border_arrived_at' => 'datetime',
            'border_crossed_at' => 'datetime',
            'en_route_to_dushanbe_at' => 'datetime',
            'sorting_at' => 'datetime',
            'tajikistan_arrived_at' => 'datetime',
            'received_in_tajikistan_at' => 'datetime',
            'current_latitude' => 'decimal:7',
            'current_longitude' => 'decimal:7',
            'stage_locations' => 'array',
        ];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(CustomerOrder::class);
    }

    public function orderStatus(): BelongsTo
    {
        return $this->belongsTo(OrderStatus::class, 'status', 'code');
    }

    public function createdByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }

    public function receivedByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'received_by_admin_id');
    }

    public function isReceivedInTajikistan(): bool
    {
        return $this->received_in_tajikistan_at !== null
            || $this->tajikistan_arrived_at !== null
            || $this->tracking_stage === self::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE
            || ($this->tracking_stage !== self::STAGE_SORTING && in_array($this->status, self::TAJIKISTAN_RECEIVED_STATUSES, true));
    }

    public function isStatusUpdateLocked(): bool
    {
        return $this->isReceivedInTajikistan();
    }

    public function effectiveTrackingStage(): string
    {
        $stage = $this->tracking_stage;
        if (is_string($stage) && in_array($stage, self::TRACKING_STAGES, true)) {
            return $stage;
        }

        if ($this->status === OrderStatus::CODE_SORTING_CENTER) {
            return self::STAGE_SORTING;
        }

        if ($this->isReceivedInTajikistan()) {
            return self::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE;
        }

        if ($this->status === OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN) {
            return self::STAGE_DEPARTED_CHINA;
        }

        return self::STAGE_AT_CHINA_WAREHOUSE;
    }

    public static function stageLabel(string $stage, ?string $locale = null): string
    {
        $key = 'admin.cargo_stage_'.$stage;
        $translated = __($key, [], $locale ?? app()->getLocale());

        return $translated !== $key
            ? $translated
            : (string) str($stage)->replace('_', ' ')->title();
    }

    public static function stageBadgeClass(string $stage): string
    {
        return match ($stage) {
            self::STAGE_DEPARTED_CHINA,
            self::STAGE_EN_ROUTE_TO_DUSHANBE => 'bg-label-info',
            self::STAGE_ARRIVED_AT_BORDER,
            self::STAGE_SORTING => 'bg-label-warning',
            self::STAGE_BORDER_CROSSED => 'bg-label-primary',
            self::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE => 'bg-label-success',
            default => 'bg-label-secondary',
        };
    }

    /**
     * Resolve the custom coordinates recorded for a specific transportation stage, if any.
     *
     * @return array{lat: float, lng: float, name: ?string}|null
     */
    public function stageLocation(string $stage): ?array
    {
        $locations = is_array($this->stage_locations) ? $this->stage_locations : [];
        $entry = $locations[$stage] ?? null;

        if (is_array($entry) && is_numeric($entry['lat'] ?? null) && is_numeric($entry['lng'] ?? null)) {
            $name = isset($entry['name']) && trim((string) $entry['name']) !== ''
                ? trim((string) $entry['name'])
                : null;

            return [
                'lat' => round((float) $entry['lat'], 7),
                'lng' => round((float) $entry['lng'], 7),
                'name' => $name,
            ];
        }

        if ($this->effectiveTrackingStage() === $stage
            && $this->current_latitude !== null
            && $this->current_longitude !== null) {
            $name = $this->current_location_name !== null && trim((string) $this->current_location_name) !== ''
                ? trim((string) $this->current_location_name)
                : null;

            return [
                'lat' => round((float) $this->current_latitude, 7),
                'lng' => round((float) $this->current_longitude, 7),
                'name' => $name,
            ];
        }

        return null;
    }

    /**
     * @return array<string, array{lat: float, lng: float, name: ?string}>
     */
    public function normalizedStageLocations(): array
    {
        $normalized = [];

        foreach (self::TRACKING_STAGES as $stage) {
            $location = $this->stageLocation($stage);
            if ($location !== null) {
                $normalized[$stage] = $location;
            }
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    public function toCargoTrackingArray(?string $locale = null): array
    {
        return app(ShipmentCargoTrackingCalculator::class)->forShipment($this, $locale);
    }
}
