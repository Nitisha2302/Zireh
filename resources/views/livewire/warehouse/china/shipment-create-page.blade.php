<div class="container-xxl flex-grow-1 container-p-y">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1">{{ __('admin.create_shipment') }}</h4>
            <p class="mb-0 text-body-secondary">{{ __('admin.create_shipment_description') }}</p>
        </div>
        <a href="{{ route('china.shipments.index') }}" class="btn btn-label-secondary">
            <i class="icon-base ti tabler-arrow-left me-1"></i> {{ __('admin.back_to_shipments') }}
        </a>
    </div>

    <div class="card">
        <div class="card-body">
            @if ($errors->any())
                <div class="alert alert-danger">
                    <ul class="mb-0 ps-3">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form wire:submit="save" class="row g-4">
                <div class="col-md-6">
                    <label class="form-label" for="shipment-code">{{ __('admin.shipment_id') }} <span class="text-danger">*</span></label>
                    <input
                        id="shipment-code"
                        type="text"
                        class="form-control @error('shipment_code') is-invalid @enderror"
                        wire:model="shipmentCode"
                        maxlength="120"
                        placeholder="{{ __('admin.shipment_id_placeholder') }}"
                    >
                    @error('shipment_code') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-6">
                    <label class="form-label" for="shipment-status">{{ __('admin.initial_shipment_status') }} <span class="text-danger">*</span></label>
                    <select id="shipment-status" class="form-select @error('status') is-invalid @enderror" wire:model="statusCode">
                        @foreach ($statusOptions as $status)
                            <option value="{{ $status->code }}">{{ $status->name }}</option>
                        @endforeach
                    </select>
                    @error('status') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-6">
                    <label class="form-label" for="china-create-border-days">{{ __('admin.china_to_border_days') }} <span class="text-danger">*</span></label>
                    <input
                        id="china-create-border-days"
                        type="number"
                        min="1"
                        max="365"
                        class="form-control @error('china_to_border_days') is-invalid @enderror"
                        wire:model="chinaToBorderDays"
                    >
                    @error('china_to_border_days') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-6">
                    <label class="form-label" for="china-create-warehouse-days">{{ __('admin.border_to_warehouse_days') }} <span class="text-danger">*</span></label>
                    <input
                        id="china-create-warehouse-days"
                        type="number"
                        min="1"
                        max="365"
                        class="form-control @error('border_to_warehouse_days') is-invalid @enderror"
                        wire:model="borderToWarehouseDays"
                    >
                    @error('border_to_warehouse_days') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                <div class="col-12">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                        <div>
                            <label class="form-label mb-0 fw-semibold">
                                {{ __('admin.select_unassigned_orders') }} <span class="text-danger">*</span>
                            </label>
                            <div class="form-text mt-0">{{ __('admin.unassigned_orders_multiselect_hint') }}</div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge bg-label-primary fs-6">
                                {{ __('admin.selected_orders') }}: {{ $selectedOrders->count() }} / {{ $totalUnassignedCount }}
                            </span>
                            @if ($selectedOrders->isNotEmpty())
                                <button
                                    type="button"
                                    class="btn btn-sm btn-label-danger"
                                    wire:click="clearSelection"
                                >
                                    <i class="icon-base ti tabler-x me-1"></i>{{ __('admin.clear') }}
                                </button>
                            @endif
                        </div>
                    </div>

                    @if ($selectedOrders->isNotEmpty())
                        <div class="d-flex flex-wrap gap-2 mb-3 p-2 bg-lighter rounded border">
                            @foreach ($selectedOrders as $selectedOrder)
                                <span
                                    wire:key="selected-chip-{{ $selectedOrder->id }}"
                                    class="badge bg-label-primary d-inline-flex align-items-center gap-1 py-1 px-2"
                                >
                                    <span>#{{ $selectedOrder->id }}</span>
                                    @if ($selectedOrder->elim_order_id)
                                        <span class="opacity-75">· {{ $selectedOrder->elim_order_id }}</span>
                                    @endif
                                    <button
                                        type="button"
                                        class="btn-close ms-1"
                                        style="font-size: 0.55rem;"
                                        aria-label="{{ __('admin.remove') }}"
                                        wire:click="removeSelectedOrder({{ $selectedOrder->id }})"
                                    ></button>
                                </span>
                            @endforeach
                        </div>
                    @endif

                    <div class="border rounded @error('order_ids') border-danger @enderror">
                        <div class="p-3 border-bottom bg-lighter">
                            <div class="row g-2 align-items-center">
                                <div class="col-md-8">
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text"><i class="icon-base ti tabler-search"></i></span>
                                        <input
                                            type="text"
                                            class="form-control"
                                            placeholder="{{ __('admin.search_orders_placeholder') }}"
                                            wire:model.live.debounce.300ms="orderSearch"
                                        >
                                    </div>
                                </div>
                                <div class="col-md-4 text-md-end">
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-outline-primary"
                                        wire:click="toggleSelectAllVisible"
                                        @disabled($unassignedOrders->isEmpty())
                                    >
                                        <i class="icon-base ti {{ $allVisibleSelected ? 'tabler-square-minus' : 'tabler-checkbox' }} me-1"></i>
                                        {{ $allVisibleSelected ? __('admin.deselect_all') : __('admin.select_all') }}
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light sticky-top">
                                    <tr>
                                        <th style="width: 44px;" class="text-center">
                                            <input
                                                type="checkbox"
                                                class="form-check-input"
                                                aria-label="{{ __('admin.select_all') }}"
                                                @checked($allVisibleSelected)
                                                @disabled($unassignedOrders->isEmpty())
                                                wire:click="toggleSelectAllVisible"
                                            >
                                        </th>
                                        <th>ID</th>
                                        <th>{{ __('admin.elim_order_id') }}</th>
                                        <th>{{ __('admin.platforms') }}</th>
                                        <th>{{ __('admin.customer') }}</th>
                                        <th>{{ __('admin.status') }}</th>
                                        <th>{{ __('admin.tajikistan_warehouse') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($unassignedOrders as $order)
                                        @php
                                            $isSelected = in_array($order->id, $selectedIds, true);
                                        @endphp
                                        <tr
                                            wire:key="unassigned-order-{{ $order->id }}"
                                            class="{{ $isSelected ? 'table-primary' : '' }}"
                                            style="cursor: pointer;"
                                            wire:click="toggleOrder({{ $order->id }})"
                                        >
                                            <td class="text-center" wire:click.stop>
                                                <input
                                                    type="checkbox"
                                                    class="form-check-input"
                                                    id="order-checkbox-{{ $order->id }}"
                                                    @checked($isSelected)
                                                    wire:click="toggleOrder({{ $order->id }})"
                                                >
                                            </td>
                                            <td class="fw-semibold">#{{ $order->id }}</td>
                                            <td><code>{{ $order->elim_order_id ?? '—' }}</code></td>
                                            <td>
                                                <span class="badge bg-label-info text-uppercase">{{ $order->platform }}</span>
                                            </td>
                                            <td>
                                                <div class="fw-medium">{{ $order->user?->name ?? '—' }}</div>
                                                @if ($order->user?->phone)
                                                    <small class="text-body-secondary">{{ $order->user->phone }}</small>
                                                @endif
                                            </td>
                                            <td>
                                                @if ($order->orderStatus)
                                                    <span class="badge {{ $order->orderStatus->badgeClass() }}">{{ $order->orderStatus->name }}</span>
                                                @else
                                                    <span class="badge bg-label-secondary">{{ $order->status }}</span>
                                                @endif
                                            </td>
                                            <td>
                                                {{ $order->warehouse?->warehouse_name ?? data_get($order->warehouse_snapshot, 'warehouse_name', '—') }}
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="7" class="text-center py-4 text-body-secondary">
                                                {{ __('admin.no_unassigned_orders_available') }}
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                    @error('order_ids') <div class="invalid-feedback d-block mt-1">{{ $message }}</div> @enderror
                </div>

                <div class="col-12">
                    <label class="form-label" for="shipment-notes">{{ __('admin.notes') }}</label>
                    <textarea id="shipment-notes" class="form-control" rows="2" wire:model="notes" maxlength="1000"></textarea>
                </div>

                <div class="col-12 d-flex gap-2">
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">{{ __('admin.create_shipment') }}</span>
                        <span wire:loading wire:target="save">{{ __('admin.saving') }}...</span>
                    </button>
                    <a href="{{ route('china.shipments.index') }}" class="btn btn-label-secondary">{{ __('admin.cancel') }}</a>
                </div>
            </form>
        </div>
    </div>
</div>
