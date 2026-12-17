@php
    $mapId = $mapElementId ?? ('cargo-map-' . ($tracking['shipment_id'] ?? uniqid()));
    $steps = $tracking['steps'] ?? [];
    $overallProgress = (float) ($tracking['progress'] ?? 0);
    $currentLocation = $tracking['current_location'] ?? null;
    $customLocationOsmUrl = is_array($currentLocation) && ! empty($currentLocation['is_custom'])
        ? \App\Services\Warehouse\CargoRouteWaypoints::openStreetMapUrl($currentLocation['lat'], $currentLocation['lng'])
        : null;
@endphp

@if ($customLocationOsmUrl)
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2 px-2 py-1 rounded border bg-light small">
        <div>
            <i class="icon-base ti tabler-map-pin text-primary me-1"></i>
            <span class="fw-semibold">{{ __('admin.stage_location_heading') }}:</span>
            <span>{{ $currentLocation['name'] ?: $tracking['stage_label'] }}</span>
            <span class="font-monospace text-body-secondary ms-1">
                ({{ number_format((float) $currentLocation['lat'], 4) }}, {{ number_format((float) $currentLocation['lng'], 4) }})
            </span>
        </div>
        <a href="{{ $customLocationOsmUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-label-info">
            <i class="icon-base ti tabler-external-link me-1"></i>{{ __('admin.view_on_openstreetmap') }}
        </a>
    </div>
@endif

<div class="mb-3" wire:ignore>
    <div id="{{ $mapId }}" class="cargo-route-map-canvas border"></div>
</div>

@if (! empty($steps))
    <div class="d-flex flex-wrap gap-2 mt-2">
        @foreach ($steps as $step)
            @php
                $isReached = (bool) ($step['reached'] ?? false);
                $isCurrent = (bool) ($step['is_current'] ?? false);
                $badgeClass = ! $isReached
                    ? 'bg-label-secondary'
                    : ($isCurrent && $overallProgress < 1 ? 'bg-primary' : 'bg-success');
            @endphp
            <div style="flex: 1 1 135px; min-width: 130px;">
                <div class="p-2 rounded border h-100 {{ $isCurrent ? 'border-primary bg-label-primary' : ($isReached ? 'border-success bg-light' : 'bg-white') }}">
                    <div class="d-flex align-items-start gap-1 mb-1">
                        <span class="badge rounded-pill {{ $badgeClass }}">
                            {{ $step['step_number'] }}
                        </span>
                        <span class="small fw-semibold {{ $isReached ? 'text-heading' : 'text-body-secondary' }}" style="line-height: 1.25;">
                            {{ $step['label'] }}
                        </span>
                    </div>
                    <div class="text-body-secondary" style="font-size: 0.72rem;">
                        @if (! empty($step['location_name']))
                            <div class="text-primary fw-medium text-truncate">
                                <i class="icon-base ti tabler-map-pin me-1"></i>{{ $step['location_name'] }}
                            </div>
                        @endif
                        @if (! empty($step['date']))
                            {{ \Carbon\Carbon::parse($step['date'])->translatedFormat('d M Y H:i') }}
                        @elseif (! empty($step['eta']))
                            {{ __('admin.cargo_eta_short') }}: {{ \Carbon\Carbon::parse($step['eta'])->translatedFormat('d M') }}
                        @else
                            —
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>
@endif

<script>
    (function () {
        const mapId = @json($mapId);
        const initialTracking = @json($tracking);

        const renderNow = () => {
            if (window.initOrUpdateCargoRouteMap) {
                window.initOrUpdateCargoRouteMap(mapId, initialTracking);
            }
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', renderNow);
        } else {
            renderNow();
        }
        document.addEventListener('livewire:navigated', renderNow);

        window.addEventListener('cargo-tracking-updated', function (event) {
            const payload = event.detail && event.detail.tracking ? event.detail.tracking : initialTracking;
            if (window.initOrUpdateCargoRouteMap) {
                window.initOrUpdateCargoRouteMap(mapId, payload);
            }
        });
    })();
</script>
