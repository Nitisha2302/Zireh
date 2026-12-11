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
                    @elseif ($stage === \App\Models\Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE)
                        <span class="text-success fw-medium">{{ __('admin.cargo_stage_arrived_at_tajikistan_warehouse') }}</span>
                    @else
                        {{ __('admin.cargo_total_estimate_days', ['days' => $tracking['total_estimated_days']]) }}
                    @endif
                </div>
            </div>

            <div class="position-relative pt-4 pb-2 px-3">
                {{-- Track Base Line --}}
                <div class="progress" style="height: 8px;">
                    <div
                        class="progress-bar {{ $isMoving ? 'progress-bar-striped progress-bar-animated' : '' }} {{ $progressPercent >= 100 ? 'bg-success' : 'bg-primary' }}"
                        role="progressbar"
                        style="width: {{ $progressPercent }}%;"
                        aria-valuenow="{{ $progressPercent }}"
                        aria-valuemin="0"
                        aria-valuemax="100"
                    ></div>
                </div>

                {{-- Moving Truck Badge --}}
                <div
                    class="position-absolute top-0 translate-middle-x"
                    style="left: calc({{ $progressPercent }}% * 0.94 + 3%);"
                >
                    <span class="badge rounded-pill {{ $progressPercent >= 100 ? 'bg-success' : 'bg-primary' }} shadow-sm px-2 py-1">
                        <i class="icon-base ti tabler-truck-delivery"></i>
                    </span>
                </div>
            </div>

            {{-- 3 Checkpoints --}}
            <div class="row text-center mt-2 g-2 small">
                @foreach ($tracking['checkpoints'] as $cp)
                    <div class="col-4 {{ $loop->first ? 'text-start' : ($loop->last ? 'text-end' : 'text-center') }}">
                        <div class="fw-semibold {{ $cp['reached'] ? 'text-primary' : 'text-body-secondary' }}">
                            <i class="icon-base ti {{ $cp['reached'] ? 'tabler-circle-check-filled text-success' : 'tabler-circle' }} me-1"></i>
                            {{ __('admin.cargo_checkpoint_'.$cp['key']) }}
                        </div>
                        <div class="text-body-secondary" style="font-size: 0.75rem;">
                            @if ($cp['date'])
                                {{ \Carbon\Carbon::parse($cp['date'])->translatedFormat('d M Y H:i') }}
                            @elseif ($cp['eta'])
                                {{ __('admin.cargo_eta_short') }}: {{ \Carbon\Carbon::parse($cp['eta'])->translatedFormat('d M Y') }}
                            @else
                                —
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        @if ($showTrackingForm)
            @if (! $canConfigureTracking)
                <div class="alert alert-warning mb-3">
                    <i class="icon-base ti tabler-lock me-1"></i>
                    {{ __('admin.shipment_status_locked_in_tajikistan') }}
                </div>
            @endif

            {{-- Quick Checkpoint Stage Actions --}}
            @if ($canConfigureTracking)
                <div class="mb-4">
                    <div class="form-label fw-semibold mb-2">{{ __('admin.cargo_quick_checkpoints') }}</div>
                    <div class="d-flex flex-wrap gap-2">
                        @foreach (\App\Models\Shipment::TRACKING_STAGES as $stageOption)
                            <button
                                type="button"
                                class="btn btn-sm {{ $stage === $stageOption ? 'btn-primary' : 'btn-outline-secondary' }}"
                                wire:click="applyQuickTrackingStage('{{ $stageOption }}')"
                                wire:loading.attr="disabled"
                                wire:target="applyQuickTrackingStage,saveCargoTracking"
                            >
                                {{ __('admin.cargo_stage_'.$stageOption) }}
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
                        wire:model="trackingStage"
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
