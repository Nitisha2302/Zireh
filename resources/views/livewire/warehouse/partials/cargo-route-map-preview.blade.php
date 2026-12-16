@php
    $mapId = $mapElementId ?? ('cargo-map-' . ($tracking['shipment_id'] ?? uniqid()));
    $steps = $tracking['steps'] ?? [];
    $overallProgress = (float) ($tracking['progress'] ?? 0);
@endphp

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
