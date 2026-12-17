@php
    $mapId = $mapId ?? ('wh-coord-map-' . uniqid());
    $latModel = $latModel ?? 'latitude';
    $lngModel = $lngModel ?? 'longitude';
    $defaultLat = (float) ($defaultLat ?? 38.5598);
    $defaultLng = (float) ($defaultLng ?? 68.7870);
    $defaultLabel = $defaultLabel ?? 'Dushanbe';
    $currentLat = $currentLat ?? '';
    $currentLng = $currentLng ?? '';
    $readonly = (bool) ($readonly ?? false);
@endphp

<div
    x-data="{
        mapInstance: null,
        init() {
            const mountPicker = () => {
                if (!window.initWarehouseCoordinateMap) return;
                this.mapInstance = window.initWarehouseCoordinateMap(@js($mapId), {
                    lat: @js($readonly) ? @js($currentLat) : $wire.get(@js($latModel)),
                    lng: @js($readonly) ? @js($currentLng) : $wire.get(@js($lngModel)),
                    defaultLat: @js($defaultLat),
                    defaultLng: @js($defaultLng),
                    readonly: @js($readonly),
                    onSelect: (lat, lng) => {
                        if (@js($readonly)) return;
                        $wire.set(@js($latModel), String(lat));
                        $wire.set(@js($lngModel), String(lng));
                    },
                });
            };

            this.$nextTick(mountPicker);

            if (!@js($readonly)) {
                this.$watch('$wire.' + @js($latModel), (val) => this.syncFromInputs(val, $wire.get(@js($lngModel))));
                this.$watch('$wire.' + @js($lngModel), (val) => this.syncFromInputs($wire.get(@js($latModel)), val));
            }
        },
        syncFromInputs(lat, lng) {
            if (!this.mapInstance) return;
            if (lat !== '' && lng !== '' && !isNaN(Number(lat)) && !isNaN(Number(lng))) {
                this.mapInstance.setPosition(lat, lng, true);
            }
        },
        useDefault() {
            $wire.set(@js($latModel), String(@js($defaultLat)));
            $wire.set(@js($lngModel), String(@js($defaultLng)));
            if (this.mapInstance) {
                this.mapInstance.setPosition(@js($defaultLat), @js($defaultLng), true);
            }
        },
        clearCoords() {
            $wire.set(@js($latModel), '');
            $wire.set(@js($lngModel), '');
            if (this.mapInstance) {
                this.mapInstance.clearPosition();
            }
        },
    }"
>
    @if (! $readonly)
        <div class="row g-3 mb-3">
            <div class="col-md-6">
                <label class="form-label" for="{{ $mapId }}-lat">{{ __('admin.latitude') }}</label>
                <input
                    id="{{ $mapId }}-lat"
                    type="number"
                    step="any"
                    min="-90"
                    max="90"
                    wire:model.live.debounce.300ms="{{ $latModel }}"
                    class="form-control @error($latModel) is-invalid @enderror"
                    placeholder="{{ __('admin.latitude_placeholder', ['example' => $defaultLat]) }}"
                >
                @error($latModel) <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
            </div>
            <div class="col-md-6">
                <label class="form-label" for="{{ $mapId }}-lng">{{ __('admin.longitude') }}</label>
                <input
                    id="{{ $mapId }}-lng"
                    type="number"
                    step="any"
                    min="-180"
                    max="180"
                    wire:model.live.debounce.300ms="{{ $lngModel }}"
                    class="form-control @error($lngModel) is-invalid @enderror"
                    placeholder="{{ __('admin.longitude_placeholder', ['example' => $defaultLng]) }}"
                >
                @error($lngModel) <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
            </div>
        </div>

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
            <small class="text-body-secondary">
                <i class="icon-base ti tabler-map-pin me-1"></i>{{ __('admin.coordinates_picker_hint') }}
            </small>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-xs btn-label-primary" @click="useDefault()">
                    {{ __('admin.use_default_coordinates', ['place' => $defaultLabel]) }}
                </button>
                <button type="button" class="btn btn-xs btn-label-secondary" @click="clearCoords()">
                    {{ __('admin.clear_coordinates') }}
                </button>
            </div>
        </div>
    @endif

    <div wire:ignore>
        <div id="{{ $mapId }}" class="warehouse-picker-map-canvas border"></div>
    </div>
</div>
