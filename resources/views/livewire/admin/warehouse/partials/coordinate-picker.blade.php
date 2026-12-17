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
    $hideLatLngInputs = (bool) ($hideLatLngInputs ?? false);
    $syncEvent = $syncEvent ?? null;
    $locationNameModel = $locationNameModel ?? null;
    $hasStaticCoords = is_numeric($currentLat) && is_numeric($currentLng);
    $staticOsmUrl = $hasStaticCoords
        ? \App\Services\Warehouse\CargoRouteWaypoints::openStreetMapUrl($currentLat, $currentLng)
        : null;
@endphp

<div
    x-data="{
        mapInstance: null,
        currentLat: @js($readonly) ? @js($currentLat) : ($wire.get(@js($latModel)) ?? ''),
        currentLng: @js($readonly) ? @js($currentLng) : ($wire.get(@js($lngModel)) ?? ''),
        searchQuery: '',
        searching: false,
        searchError: '',
        searchResultLabel: '',
        init() {
            const mountPicker = () => {
                if (!window.initWarehouseCoordinateMap) return;
                this.mapInstance = window.initWarehouseCoordinateMap(@js($mapId), {
                    lat: this.currentLat,
                    lng: this.currentLng,
                    defaultLat: @js($defaultLat),
                    defaultLng: @js($defaultLng),
                    readonly: @js($readonly),
                    onSelect: (lat, lng) => {
                        if (@js($readonly)) return;
                        this.currentLat = String(lat);
                        this.currentLng = String(lng);
                        this.searchError = '';
                        $wire.set(@js($latModel), this.currentLat);
                        $wire.set(@js($lngModel), this.currentLng);
                    },
                });
            };

            this.$nextTick(mountPicker);

            if (!@js($readonly)) {
                this.$watch('$wire.' + @js($latModel), (val) => {
                    this.currentLat = val ?? '';
                    this.syncFromInputs(val, $wire.get(@js($lngModel)));
                });
                this.$watch('$wire.' + @js($lngModel), (val) => {
                    this.currentLng = val ?? '';
                    this.syncFromInputs($wire.get(@js($latModel)), val);
                });

                @if ($syncEvent)
                    window.addEventListener(@js($syncEvent), (event) => {
                        const detail = event.detail || {};
                        const nextLat = detail.lat ?? '';
                        const nextLng = detail.lng ?? '';
                        this.currentLat = nextLat === null ? '' : String(nextLat);
                        this.currentLng = nextLng === null ? '' : String(nextLng);
                        this.searchError = '';
                        this.searchResultLabel = '';
                        if (this.mapInstance) {
                            if (this.currentLat !== '' && this.currentLng !== '' && !isNaN(Number(this.currentLat)) && !isNaN(Number(this.currentLng))) {
                                this.mapInstance.setPosition(this.currentLat, this.currentLng, true);
                            } else {
                                this.mapInstance.clearPosition();
                            }
                        }
                    });
                @endif
            }
        },
        syncFromInputs(lat, lng) {
            if (!this.mapInstance) return;
            if (lat !== '' && lng !== '' && !isNaN(Number(lat)) && !isNaN(Number(lng))) {
                this.mapInstance.setPosition(lat, lng, true);
            }
        },
        openStreetMapUrl() {
            if (this.currentLat === null || this.currentLat === '' || this.currentLng === null || this.currentLng === '') {
                return null;
            }
            const parsedLat = Number(this.currentLat);
            const parsedLng = Number(this.currentLng);
            if (!Number.isFinite(parsedLat) || !Number.isFinite(parsedLng)) {
                return null;
            }
            const latStr = parsedLat.toFixed(7);
            const lngStr = parsedLng.toFixed(7);
            return 'https://www.openstreetmap.org/?mlat=' + latStr + '&mlon=' + lngStr + '#map=15/' + latStr + '/' + lngStr;
        },
        async searchLocation() {
            const q = (this.searchQuery || '').trim();
            if (!q || !window.searchOpenStreetMapLocation) {
                return;
            }
            this.searching = true;
            this.searchError = '';
            this.searchResultLabel = '';
            try {
                const hit = await window.searchOpenStreetMapLocation(q);
                if (!hit) {
                    this.searchError = @js(__('admin.location_not_found'));
                    return;
                }
                this.currentLat = String(hit.lat);
                this.currentLng = String(hit.lng);
                this.searchResultLabel = hit.displayName;
                $wire.set(@js($latModel), this.currentLat);
                $wire.set(@js($lngModel), this.currentLng);
                @if ($locationNameModel)
                    const currentNameVal = String($wire.get(@js($locationNameModel)) || '').trim();
                    if (!currentNameVal && hit.displayName) {
                        const shortName = String(hit.displayName).split(',')[0].trim().slice(0, 120);
                        if (shortName) {
                            $wire.set(@js($locationNameModel), shortName);
                        }
                    }
                @endif
                if (this.mapInstance) {
                    this.mapInstance.setPosition(hit.lat, hit.lng, true);
                }
            } catch (e) {
                this.searchError = @js(__('admin.map_search_failed'));
            } finally {
                this.searching = false;
            }
        },
        useDefault() {
            this.currentLat = String(@js($defaultLat));
            this.currentLng = String(@js($defaultLng));
            this.searchError = '';
            this.searchResultLabel = '';
            $wire.set(@js($latModel), this.currentLat);
            $wire.set(@js($lngModel), this.currentLng);
            if (this.mapInstance) {
                this.mapInstance.setPosition(@js($defaultLat), @js($defaultLng), true);
            }
        },
        clearCoords() {
            this.currentLat = '';
            this.currentLng = '';
            this.searchError = '';
            this.searchResultLabel = '';
            $wire.set(@js($latModel), '');
            $wire.set(@js($lngModel), '');
            @if ($locationNameModel)
                $wire.set(@js($locationNameModel), '');
            @endif
            if (this.mapInstance) {
                this.mapInstance.clearPosition();
            }
        },
    }"
>
    @if (! $readonly)
        @if (! $hideLatLngInputs)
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
        @endif

        <div class="mb-2">
            <div class="input-group input-group-sm">
                <span class="input-group-text"><i class="icon-base ti tabler-search"></i></span>
                <input
                    type="text"
                    class="form-control"
                    x-model="searchQuery"
                    @keydown.enter.prevent="searchLocation()"
                    placeholder="{{ __('admin.search_location_placeholder') }}"
                >
                <button
                    type="button"
                    class="btn btn-outline-primary"
                    :disabled="searching"
                    @click="searchLocation()"
                >
                    <span x-text="searching ? @js(__('admin.searching_map')) : @js(__('admin.search_map'))">{{ __('admin.search_map') }}</span>
                </button>
            </div>
            <template x-if="searchError">
                <div class="text-danger small mt-1" x-text="searchError"></div>
            </template>
            <template x-if="searchResultLabel && !searchError">
                <div class="text-success small mt-1 text-truncate" x-text="searchResultLabel"></div>
            </template>
        </div>

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
            <small class="text-body-secondary">
                <i class="icon-base ti tabler-map-pin me-1"></i>{{ __('admin.coordinates_picker_hint') }}
            </small>
            <div class="d-flex align-items-center flex-wrap gap-2">
                <template x-if="openStreetMapUrl()">
                    <a
                        :href="openStreetMapUrl()"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="btn btn-xs btn-label-info"
                    >
                        <i class="icon-base ti tabler-external-link me-1"></i>{{ __('admin.view_on_openstreetmap') }}
                    </a>
                </template>
                <button type="button" class="btn btn-xs btn-label-primary" @click="useDefault()">
                    {{ __('admin.use_default_coordinates', ['place' => $defaultLabel]) }}
                </button>
                <button type="button" class="btn btn-xs btn-label-secondary" @click="clearCoords()">
                    {{ __('admin.clear_coordinates') }}
                </button>
            </div>
        </div>
    @elseif ($staticOsmUrl)
        <div class="d-flex justify-content-end mb-2">
            <a
                href="{{ $staticOsmUrl }}"
                target="_blank"
                rel="noopener noreferrer"
                class="btn btn-xs btn-label-info"
            >
                <i class="icon-base ti tabler-external-link me-1"></i>{{ __('admin.view_on_openstreetmap') }}
            </a>
        </div>
    @endif

    <div wire:ignore>
        <div id="{{ $mapId }}" class="warehouse-picker-map-canvas border"></div>
    </div>
</div>
