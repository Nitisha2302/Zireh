@php
    $tracking = $cargoTrackingPreview ?? $shipment->toCargoTrackingArray();
    $progressPercent = (int) ($tracking['progress_percent'] ?? 0);
    $isMoving = (bool) ($tracking['is_moving'] ?? false);
    $stage = (string) ($tracking['tracking_stage'] ?? \App\Models\Shipment::STAGE_AT_CHINA_WAREHOUSE);
    $canConfigureTracking = $canEditTracking ?? true;
    $showTrackingForm = $showCargoTrackingForm ?? true;
@endphp

<div class="card mt-4">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <h5 class="mb-1">
                <i class="icon-base ti tabler-truck me-1"></i>
                {{ __('admin.cargo_tracking_settings') }}
            </h5>
            <small class="text-body-secondary">{{ __('admin.cargo_tracking_settings_hint') }}</small>
        </div>
        <span class="badge {{ \App\Models\Shipment::stageBadgeClass($stage) }} fs-6">
            {{ $tracking['stage_label'] }} ({{ $progressPercent }}%)
        </span>
    </div>

    <div class="card-body">
        {{-- Live Visual Route Preview (Matches Customer App View) --}}
        <div class="p-3 rounded border bg-lighter mb-4">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <div class="fw-semibold small text-heading">
                    {{ __('admin.cargo_tracking_customer_preview') }}
                </div>
                <div class="small text-body-secondary">
                    @if ($tracking['estimated_arrival_at'])
                        {{ __('admin.cargo_estimated_arrival') }}:
                        <strong class="text-heading">{{ \Carbon\Carbon::parse($tracking['estimated_arrival_at'])->translatedFormat('d M Y') }}</strong>
                    @elseif ($stage === \App\Models\Shipment::STAGE_ARRIVED_AT_BORDER)
                        <span class="text-warning fw-medium">{{ __('admin.cargo_waiting_at_border') }}</span>
                    @elseif ($stage === \App\Models\Shipment::STAGE_SORTING)
                        <span class="text-warning fw-medium">{{ __('admin.cargo_stage_sorting') }}</span>
                    @elseif ($stage === \App\Models\Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE)
                        <span class="text-success fw-medium">{{ __('admin.cargo_stage_arrived_at_tajikistan_warehouse') }}</span>
                    @else
                        {{ __('admin.cargo_total_estimate_days', ['days' => $tracking['total_estimated_days']]) }}
                    @endif
                </div>
            </div>

            @include('livewire.warehouse.partials.cargo-route-map-preview', [
                'tracking' => $tracking,
                'mapElementId' => 'shipment-cargo-map-' . $shipment->id,
            ])
        </div>

        @if ($showTrackingForm)
            @if (! $canConfigureTracking)
                <div class="alert alert-warning mb-3">
                    <i class="icon-base ti tabler-lock me-1"></i>
                    {{ __('admin.shipment_status_locked_in_tajikistan') }}
                </div>
            @endif

            {{-- Quick Checkpoint Stage Actions (7 Steps) --}}
            @if ($canConfigureTracking)
                <div class="mb-4">
                    <div class="form-label fw-semibold mb-2">{{ __('admin.cargo_quick_checkpoints') }}</div>
                    <div class="d-flex flex-wrap gap-2">
                        @foreach (\App\Models\Shipment::TRACKING_STAGES as $stageIndex => $stageOption)
                            <button
                                type="button"
                                class="btn btn-sm {{ $stage === $stageOption ? 'btn-primary' : 'btn-outline-secondary' }}"
                                wire:click="applyQuickTrackingStage('{{ $stageOption }}')"
                                wire:loading.attr="disabled"
                                wire:target="applyQuickTrackingStage,saveCargoTracking"
                            >
                                {{ ($stageIndex + 1) . '. ' . __('admin.cargo_stage_'.$stageOption) }}
                            </button>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- Detailed Duration & Date Form --}}
            <form wire:submit="saveCargoTracking" class="row g-3">
                <div class="col-md-4">
                    <label class="form-label" for="cargo-tracking-stage">{{ __('admin.cargo_current_stage') }}</label>
                    <select
                        id="cargo-tracking-stage"
                        class="form-select @error('trackingStage') is-invalid @enderror"
                        wire:model.live="trackingStage"
                        @disabled(! $canConfigureTracking)
                    >
                        @foreach (\App\Models\Shipment::TRACKING_STAGES as $stageOption)
                            <option value="{{ $stageOption }}">{{ __('admin.cargo_stage_'.$stageOption) }}</option>
                        @endforeach
                    </select>
                    @error('trackingStage') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-4">
                    <label class="form-label" for="china-to-border-days">{{ __('admin.china_to_border_days') }}</label>
                    <input
                        id="china-to-border-days"
                        type="number"
                        min="1"
                        max="365"
                        class="form-control @error('china_to_border_days') is-invalid @enderror"
                        wire:model="chinaToBorderDays"
                        @disabled(! $canConfigureTracking)
                    >
                    @error('china_to_border_days') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-4">
                    <label class="form-label" for="border-to-warehouse-days">{{ __('admin.border_to_warehouse_days') }}</label>
                    <input
                        id="border-to-warehouse-days"
                        type="number"
                        min="1"
                        max="365"
                        class="form-control @error('border_to_warehouse_days') is-invalid @enderror"
                        wire:model="borderToWarehouseDays"
                        @disabled(! $canConfigureTracking)
                    >
                    @error('border_to_warehouse_days') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                @php
                    $stagePickerId = 'shipment-stage-picker-' . $shipment->id;
                    $hasStageCoords = is_numeric($currentLatitude) && is_numeric($currentLongitude);
                    $stageOsmUrl = $hasStageCoords
                        ? \App\Services\Warehouse\CargoRouteWaypoints::openStreetMapUrl($currentLatitude, $currentLongitude)
                        : null;
                @endphp
                <div
                    class="col-12"
                    x-data="{
                        showLocationMap: false,
                        toggleLocationMap() {
                            this.showLocationMap = !this.showLocationMap;
                            if (this.showLocationMap) {
                                this.$nextTick(() => {
                                    setTimeout(() => {
                                        window.__warehousePickerMaps?.[@js($stagePickerId)]?.map?.invalidateSize();
                                    }, 80);
                                });
                            }
                        },
                        clearStageLocation() {
                            $wire.set('currentLatitude', '');
                            $wire.set('currentLongitude', '');
                            $wire.set('currentLocationName', '');
                            window.dispatchEvent(new CustomEvent('cargo-stage-picker-sync', { detail: { lat: '', lng: '' } }));
                        },
                    }"
                >
                    <div class="p-3 rounded border bg-lighter">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                            <div>
                                <div class="fw-semibold small text-heading">
                                    <i class="icon-base ti tabler-map-pin me-1"></i>{{ __('admin.stage_location_heading') }}
                                </div>
                                <small class="text-body-secondary">{{ __('admin.stage_location_hint') }}</small>
                            </div>
                            <div class="d-flex align-items-center flex-wrap gap-2">
                                @if ($stageOsmUrl)
                                    <a href="{{ $stageOsmUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-label-info">
                                        <i class="icon-base ti tabler-external-link me-1"></i>{{ __('admin.view_on_openstreetmap') }}
                                    </a>
                                @endif
                                @if ($canConfigureTracking)
                                    <button
                                        type="button"
                                        class="btn btn-xs btn-outline-primary"
                                        @click="toggleLocationMap()"
                                    >
                                        <i class="icon-base ti tabler-map me-1"></i>
                                        <span x-text="showLocationMap ? @js(__('admin.hide_map_picker')) : @js(__('admin.pick_on_openstreetmap'))">{{ __('admin.pick_on_openstreetmap') }}</span>
                                    </button>
                                @endif
                            </div>
                        </div>

                        <div class="row g-3">
                            <div class="col-md-5">
                                <label class="form-label" for="stage-location-name">{{ __('admin.stage_location_name') }}</label>
                                <input
                                    id="stage-location-name"
                                    type="text"
                                    maxlength="120"
                                    class="form-control @error('current_location_name') is-invalid @enderror"
                                    wire:model="currentLocationName"
                                    placeholder="{{ __('admin.stage_location_name_placeholder') }}"
                                    @disabled(! $canConfigureTracking)
                                >
                                @error('current_location_name') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                            </div>

                            <div class="col-md-3">
                                <label class="form-label" for="stage-current-latitude">{{ __('admin.latitude') }}</label>
                                <input
                                    id="stage-current-latitude"
                                    type="number"
                                    step="any"
                                    min="-90"
                                    max="90"
                                    class="form-control @error('current_latitude') is-invalid @enderror"
                                    wire:model.live.debounce.300ms="currentLatitude"
                                    placeholder="38.1510"
                                    @disabled(! $canConfigureTracking)
                                >
                                @error('current_latitude') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                            </div>

                            <div class="col-md-3">
                                <label class="form-label" for="stage-current-longitude">{{ __('admin.longitude') }}</label>
                                <input
                                    id="stage-current-longitude"
                                    type="number"
                                    step="any"
                                    min="-180"
                                    max="180"
                                    class="form-control @error('current_longitude') is-invalid @enderror"
                                    wire:model.live.debounce.300ms="currentLongitude"
                                    placeholder="74.8010"
                                    @disabled(! $canConfigureTracking)
                                >
                                @error('current_longitude') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                            </div>

                            @if ($canConfigureTracking)
                                <div class="col-md-1 d-flex align-items-end">
                                    <button
                                        type="button"
                                        class="btn btn-label-secondary w-100"
                                        title="{{ __('admin.clear_coordinates') }}"
                                        @click="clearStageLocation()"
                                    >
                                        <i class="icon-base ti tabler-x"></i>
                                    </button>
                                </div>
                            @endif
                        </div>

                        @if ($canConfigureTracking)
                            <div class="mt-3 pt-3 border-top" x-show="showLocationMap" style="display: none;">
                                @include('livewire.admin.warehouse.partials.coordinate-picker', [
                                    'mapId' => $stagePickerId,
                                    'latModel' => 'currentLatitude',
                                    'lngModel' => 'currentLongitude',
                                    'locationNameModel' => 'currentLocationName',
                                    'hideLatLngInputs' => true,
                                    'syncEvent' => 'cargo-stage-picker-sync',
                                    'defaultLat' => \App\Services\Warehouse\CargoRouteWaypoints::BORDER_LAT,
                                    'defaultLng' => \App\Services\Warehouse\CargoRouteWaypoints::BORDER_LNG,
                                    'defaultLabel' => __('admin.cargo_checkpoint_tajikistan_border'),
                                ])
                            </div>
                        @endif
                    </div>
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="china-departed-at">{{ __('admin.actual_china_departure_date') }}</label>
                    <input
                        id="china-departed-at"
                        type="datetime-local"
                        class="form-control @error('china_departed_at') is-invalid @enderror"
                        wire:model="chinaDepartedAt"
                        @disabled(! $canConfigureTracking)
                    >
                    @error('china_departed_at') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="border-arrived-at">{{ __('admin.actual_border_arrival_date') }}</label>
                    <input
                        id="border-arrived-at"
                        type="datetime-local"
                        class="form-control @error('border_arrived_at') is-invalid @enderror"
                        wire:model="borderArrivedAt"
                        @disabled(! $canConfigureTracking)
                    >
                    @error('border_arrived_at') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="border-crossed-at">{{ __('admin.actual_border_crossing_date') }}</label>
                    <input
                        id="border-crossed-at"
                        type="datetime-local"
                        class="form-control @error('border_crossed_at') is-invalid @enderror"
                        wire:model="borderCrossedAt"
                        @disabled(! $canConfigureTracking)
                    >
                    @error('border_crossed_at') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="en-route-to-dushanbe-at">{{ __('admin.actual_en_route_to_dushanbe_date') }}</label>
                    <input
                        id="en-route-to-dushanbe-at"
                        type="datetime-local"
                        class="form-control @error('en_route_to_dushanbe_at') is-invalid @enderror"
                        wire:model="enRouteToDushanbeAt"
                        @disabled(! $canConfigureTracking)
                    >
                    @error('en_route_to_dushanbe_at') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="sorting-at">{{ __('admin.actual_sorting_date') }}</label>
                    <input
                        id="sorting-at"
                        type="datetime-local"
                        class="form-control @error('sorting_at') is-invalid @enderror"
                        wire:model="sortingAt"
                        @disabled(! $canConfigureTracking)
                    >
                    @error('sorting_at') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="tajikistan-arrived-at">{{ __('admin.actual_tajikistan_arrival_date') }}</label>
                    <input
                        id="tajikistan-arrived-at"
                        type="datetime-local"
                        class="form-control @error('tajikistan_arrived_at') is-invalid @enderror"
                        wire:model="tajikistanArrivedAt"
                        @disabled(! $canConfigureTracking)
                    >
                    @error('tajikistan_arrived_at') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                @if ($canConfigureTracking)
                    <div class="col-12">
                        <button
                            type="submit"
                            class="btn btn-primary"
                            wire:loading.attr="disabled"
                            wire:target="saveCargoTracking,applyQuickTrackingStage"
                        >
                            <span wire:loading.remove wire:target="saveCargoTracking">{{ __('admin.save_cargo_tracking') }}</span>
                            <span wire:loading wire:target="saveCargoTracking">{{ __('admin.saving') }}...</span>
                        </button>
                    </div>
                @endif
            </form>
        @endif
    </div>
</div>
