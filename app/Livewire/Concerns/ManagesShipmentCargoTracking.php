<?php

namespace App\Livewire\Concerns;

use App\Models\Admin;
use App\Models\Shipment;
use App\Services\Warehouse\ShipmentCargoTrackingCalculator;
use App\Services\Warehouse\ShipmentService;
use App\Support\Auth\PanelAuth;
use Illuminate\Validation\ValidationException;

trait ManagesShipmentCargoTracking
{
    public string $trackingStage = Shipment::STAGE_AT_CHINA_WAREHOUSE;

    public int|string $chinaToBorderDays = Shipment::DEFAULT_CHINA_TO_BORDER_DAYS;

    public int|string $borderToWarehouseDays = Shipment::DEFAULT_BORDER_TO_WAREHOUSE_DAYS;

    public string $chinaDepartedAt = '';

    public string $borderArrivedAt = '';

    public string $borderCrossedAt = '';

    public string $enRouteToDushanbeAt = '';

    public string $sortingAt = '';

    public string $tajikistanArrivedAt = '';

    public string $currentLatitude = '';

    public string $currentLongitude = '';

    public string $currentLocationName = '';

    abstract protected function trackingShipment(): Shipment;

    abstract protected function reloadTrackingShipment(Shipment $shipment): void;

    protected function allowsUnlockedTrackingOverride(): bool
    {
        return false;
    }

    protected function canEditTracking(): bool
    {
        if ($this->allowsUnlockedTrackingOverride()) {
            return true;
        }

        return ! $this->trackingShipment()->isStatusUpdateLocked();
    }

    protected function syncTrackingFieldsFromShipment(): void
    {
        $shipment = $this->trackingShipment();

        $this->trackingStage = $shipment->effectiveTrackingStage();
        $this->chinaToBorderDays = (int) ($shipment->china_to_border_days ?: Shipment::DEFAULT_CHINA_TO_BORDER_DAYS);
        $this->borderToWarehouseDays = (int) ($shipment->border_to_warehouse_days ?: Shipment::DEFAULT_BORDER_TO_WAREHOUSE_DAYS);
        $this->chinaDepartedAt = $shipment->china_departed_at?->format('Y-m-d\TH:i') ?? '';
        $this->borderArrivedAt = $shipment->border_arrived_at?->format('Y-m-d\TH:i') ?? '';
        $this->borderCrossedAt = $shipment->border_crossed_at?->format('Y-m-d\TH:i') ?? '';
        $this->enRouteToDushanbeAt = $shipment->en_route_to_dushanbe_at?->format('Y-m-d\TH:i') ?? '';
        $this->sortingAt = $shipment->sorting_at?->format('Y-m-d\TH:i') ?? '';
        $this->tajikistanArrivedAt = ($shipment->tajikistan_arrived_at ?? $shipment->received_in_tajikistan_at)?->format('Y-m-d\TH:i') ?? '';
        $this->syncLocationInputsForStage($this->trackingStage);
    }

    protected function syncLocationInputsForStage(string $stage): void
    {
        $location = $this->trackingShipment()->stageLocation($stage);

        $this->currentLatitude = $location !== null ? (string) $location['lat'] : '';
        $this->currentLongitude = $location !== null ? (string) $location['lng'] : '';
        $this->currentLocationName = $location['name'] ?? '';
    }

    public function updatedTrackingStage(string $stage): void
    {
        $this->syncLocationInputsForStage($stage);
        $this->dispatch('cargo-stage-picker-sync', lat: $this->currentLatitude, lng: $this->currentLongitude);
    }

    public function saveCargoTracking(ShipmentService $shipmentService): void
    {
        $this->resetErrorBag([
            'trackingStage',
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
        ]);

        /** @var Admin $admin */
        $admin = PanelAuth::userForComponent($this);

        try {
            $updated = $shipmentService->updateCargoTracking(
                $this->trackingShipment(),
                [
                    'tracking_stage' => $this->trackingStage,
                    'china_to_border_days' => (int) $this->chinaToBorderDays,
                    'border_to_warehouse_days' => (int) $this->borderToWarehouseDays,
                    'china_departed_at' => $this->chinaDepartedAt !== '' ? $this->chinaDepartedAt : null,
                    'border_arrived_at' => $this->borderArrivedAt !== '' ? $this->borderArrivedAt : null,
                    'border_crossed_at' => $this->borderCrossedAt !== '' ? $this->borderCrossedAt : null,
                    'en_route_to_dushanbe_at' => $this->enRouteToDushanbeAt !== '' ? $this->enRouteToDushanbeAt : null,
                    'sorting_at' => $this->sortingAt !== '' ? $this->sortingAt : null,
                    'tajikistan_arrived_at' => $this->tajikistanArrivedAt !== '' ? $this->tajikistanArrivedAt : null,
                    'current_latitude' => $this->currentLatitude !== '' ? $this->currentLatitude : null,
                    'current_longitude' => $this->currentLongitude !== '' ? $this->currentLongitude : null,
                    'current_location_name' => $this->currentLocationName !== '' ? $this->currentLocationName : null,
                    'clear_stage_location' => $this->currentLatitude === '' && $this->currentLongitude === '',
                ],
                $admin,
                allowUnlockedOverride: $this->allowsUnlockedTrackingOverride(),
            );
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $this->reloadTrackingShipment($updated);
        $this->syncTrackingFieldsFromShipment();
        $this->dispatch('cargo-stage-picker-sync', lat: $this->currentLatitude, lng: $this->currentLongitude);
        $this->dispatch('cargo-tracking-updated', tracking: $this->cargoTrackingPreview());

        flash()->success(__('admin.cargo_tracking_updated'));
    }

    public function applyQuickTrackingStage(string $stage, ShipmentService $shipmentService): void
    {
        $this->trackingStage = $stage;
        $this->syncLocationInputsForStage($stage);

        // Clear timestamps of future stages only if needed; auto-populate the chosen checkpoint when blank.
        $nowFormatted = now()->format('Y-m-d\TH:i');
        if ($stage === Shipment::STAGE_DEPARTED_CHINA && $this->chinaDepartedAt === '') {
            $this->chinaDepartedAt = $nowFormatted;
        } elseif ($stage === Shipment::STAGE_ARRIVED_AT_BORDER && $this->borderArrivedAt === '') {
            $this->borderArrivedAt = $nowFormatted;
        } elseif ($stage === Shipment::STAGE_BORDER_CROSSED && $this->borderCrossedAt === '') {
            $this->borderCrossedAt = $nowFormatted;
        } elseif ($stage === Shipment::STAGE_EN_ROUTE_TO_DUSHANBE && $this->enRouteToDushanbeAt === '') {
            $this->enRouteToDushanbeAt = $nowFormatted;
        } elseif ($stage === Shipment::STAGE_SORTING && $this->sortingAt === '') {
            $this->sortingAt = $nowFormatted;
        } elseif ($stage === Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE && $this->tajikistanArrivedAt === '') {
            $this->tajikistanArrivedAt = $nowFormatted;
        }

        $this->saveCargoTracking($shipmentService);
    }

    /**
     * @return array<string, mixed>
     */
    protected function cargoTrackingPreview(): array
    {
        return app(ShipmentCargoTrackingCalculator::class)->forShipment($this->trackingShipment());
    }
}
