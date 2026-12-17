<div class="container-xxl flex-grow-1 container-p-y">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <div>
            <h4 class="mb-1">China Warehouses (Elim Receiver Address)</h4>
            <p class="mb-0 text-body-secondary">Manage China warehouse addresses. The <strong>Default</strong> warehouse is automatically used as <code>receiver_address</code> whenever a user previews or places an Elim order.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            @if ($hasChinaLoginAccount ?? false)
                <form method="POST" action="{{ route('admin.settings.china-warehouse.login-as') }}" target="_blank" class="d-inline">
                    @csrf
                    <button type="submit" class="btn btn-success">
                        <i class="icon-base ti tabler-login me-1"></i>{{ __('admin.login_with_china_warehouse') }}
                    </button>
                </form>
            @endif
            @if (! $showForm)
                <button type="button" class="btn btn-primary" wire:click="openCreateForm">
                    <i class="icon-base ti tabler-plus me-1"></i> Add China Warehouse
                </button>
            @endif
        </div>
    </div>

    {{-- Add / Edit China Warehouse Form --}}
    @if ($showForm)
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center py-3 border-bottom">
                <h5 class="mb-0 fw-semibold">
                    {{ $editingId ? 'Edit China Warehouse' : 'Add China Warehouse' }}
                </h5>
                <button type="button" class="btn btn-sm btn-label-secondary" wire:click="cancelForm">Cancel</button>
            </div>
            <div class="card-body">
                <form wire:submit="save">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Warehouse Name / Label <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('label') is-invalid @enderror" wire:model="label" placeholder="e.g. Yiwu Main Warehouse">
                            @error('label') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">{{ __('admin.contact_name') }} <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('name') is-invalid @enderror" wire:model="name" placeholder="e.g. Shamshod">
                            @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">{{ __('admin.phone') }} <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('phone') is-invalid @enderror" wire:model="phone" placeholder="e.g. 19558476800">
                            @error('phone') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">{{ __('admin.mobile') }} <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('mobile') is-invalid @enderror" wire:model="mobile" placeholder="e.g. 15214704944">
                            @error('mobile') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">{{ __('admin.province') }} <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('province') is-invalid @enderror" wire:model="province" placeholder="e.g. 浙江省">
                            @error('province') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">{{ __('admin.city') }} <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('city') is-invalid @enderror" wire:model="city" placeholder="e.g. 金华市">
                            @error('city') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">{{ __('admin.area') }} <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('area') is-invalid @enderror" wire:model="area" placeholder="e.g. 义乌市">
                            @error('area') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">{{ __('admin.town') }}</label>
                            <input type="text" class="form-control @error('town') is-invalid @enderror" wire:model="town" placeholder="e.g. 后宅街道">
                            @error('town') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-12">
                            <label class="form-label">{{ __('admin.address') }} <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('address') is-invalid @enderror" wire:model="address" placeholder="e.g. 群英路4号多乐玩具厂内3号楼1楼">
                            @error('address') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        <div class="col-12">
                            <div class="border rounded p-3 bg-lighter">
                                <h6 class="fw-semibold mb-1">{{ __('admin.gps_coordinates') }}</h6>
                                <p class="text-body-secondary small mb-3">{{ __('admin.warehouse_location_hint') }}</p>
                                @include('livewire.admin.warehouse.partials.coordinate-picker', [
                                    'mapId' => 'china-warehouse-picker-' . ($editingId ?? 'create'),
                                    'defaultLat' => \App\Models\ChinaWarehouse::DEFAULT_LATITUDE,
                                    'defaultLng' => \App\Models\ChinaWarehouse::DEFAULT_LONGITUDE,
                                    'defaultLabel' => 'Yiwu',
                                ])
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch mt-2">
                                <input class="form-check-input" type="checkbox" id="china_wh_is_default" wire:model="is_default">
                                <label class="form-check-label fw-medium" for="china_wh_is_default">
                                    Use as Default China Warehouse for Elim Orders
                                </label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch mt-2">
                                <input class="form-check-input" type="checkbox" id="china_wh_is_active" wire:model="is_active">
                                <label class="form-check-label" for="china_wh_is_active">Active</label>
                            </div>
                        </div>
                    </div>
                    <div class="mt-4 d-flex gap-2">
                        <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save">
                            <span wire:loading.remove wire:target="save">{{ $editingId ? 'Update China Warehouse' : 'Save China Warehouse' }}</span>
                            <span wire:loading wire:target="save">Saving...</span>
                        </button>
                        <button type="button" class="btn btn-label-secondary" wire:click="cancelForm">Cancel</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    {{-- China Warehouses List --}}
    <div class="card">
        <div class="card-header py-3 border-bottom d-flex justify-content-between align-items-center">
            <h5 class="mb-0 fw-semibold">Configured China Warehouses</h5>
            <span class="badge bg-label-primary">{{ $warehouses->count() }} total</span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light small">
                    <tr>
                        <th>Warehouse</th>
                        <th>Receiver</th>
                        <th>China Address (Sent to Elim)</th>
                        <th>Status</th>
                        <th class="text-end" style="width: 220px;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($warehouses as $wh)
                        <tr>
                            <td>
                                <div class="fw-semibold">{{ $wh->label }}</div>
                                @if ($wh->is_default)
                                    <span class="badge bg-label-success mt-1">Default for Elim Orders</span>
                                @endif
                            </td>
                            <td class="small">
                                <div class="fw-medium">{{ $wh->name }}</div>
                                <div class="text-body-secondary">{{ $wh->mobile }} / {{ $wh->phone }}</div>
                            </td>
                            <td class="small" style="max-width: 360px;">
                                <div>{{ $wh->fullAddress() }}</div>
                                @if ($wh->latitude !== null && $wh->longitude !== null)
                                    <a
                                        href="{{ \App\Services\Warehouse\CargoRouteWaypoints::openStreetMapUrl($wh->latitude, $wh->longitude) }}"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        title="{{ __('admin.view_on_openstreetmap') }}"
                                        class="badge bg-label-info mt-1 font-monospace text-decoration-none"
                                        style="font-size: 0.72rem;"
                                    >
                                        <i class="icon-base ti tabler-map-pin me-1"></i>{{ number_format((float) $wh->latitude, 4) }}, {{ number_format((float) $wh->longitude, 4) }}
                                    </a>
                                @else
                                    <span class="badge bg-label-secondary mt-1" style="font-size: 0.72rem;">
                                        {{ __('admin.no_coordinates_set') }}
                                    </span>
                                @endif
                            </td>
                            <td>
                                @if ($wh->is_active)
                                    <span class="badge bg-label-success">Active</span>
                                @else
                                    <span class="badge bg-label-secondary">Inactive</span>
                                @endif
                            </td>
                            <td class="text-end text-nowrap">
                                @if (! $wh->is_default)
                                    <button type="button" class="btn btn-xs btn-label-success me-1" wire:click="setDefault({{ $wh->id }})">
                                        Set Default
                                    </button>
                                @endif
                                <button type="button" class="btn btn-xs btn-label-primary me-1" wire:click="edit({{ $wh->id }})">
                                    Edit
                                </button>
                                <button
                                    type="button"
                                    class="btn btn-xs btn-label-danger"
                                    wire:click="delete({{ $wh->id }})"
                                    wire:confirm="Delete China warehouse {{ $wh->label }}?"
                                >
                                    Delete
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center py-5 text-body-secondary">
                                No China warehouses configured yet. Click <strong>Add China Warehouse</strong> to add one.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
