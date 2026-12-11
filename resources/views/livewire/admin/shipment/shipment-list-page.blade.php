<div class="container-xxl flex-grow-1 container-p-y">
    <div class="card">
        <div class="card-header">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                <div>
                    <h4 class="mb-1">{{ __('admin.shipment_management') }}</h4>
                    <p class="mb-0 text-body-secondary">{{ __('admin.shipment_management_description') }}</p>
                </div>
                <a href="{{ route('admin.shipments.create') }}" class="btn btn-primary">
                    <i class="icon-base ti tabler-plus me-1"></i> {{ __('admin.create_shipment') }}
                </a>
            </div>
        </div>

        <div class="card-body border-top border-bottom">
            <div class="row align-items-center g-3">
                <div class="col-md-4">
                    <div class="input-group">
                        <span class="input-group-text"><i class="icon-base ti tabler-search"></i></span>
                        <input type="text" class="form-control" placeholder="{{ __('admin.search_shipments_placeholder') }}" wire:model.live.debounce.500ms="search">
                    </div>
                </div>
                <div class="col-md-3">
                    <select class="form-select" wire:model.live="stageFilter">
                        <option value="">{{ __('admin.cargo_all_stages') }}</option>
                        @foreach ($stageOptions as $stageOption)
                            <option value="{{ $stageOption }}">{{ __('admin.cargo_stage_'.$stageOption) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <select class="form-select" wire:model.live="statusFilter">
                        <option value="">{{ __('admin.all_statuses') }}</option>
                        @foreach ($statusOptions as $status)
                            <option value="{{ $status->code }}">{{ $status->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 text-md-end">
                    <span class="badge bg-label-primary fs-6">{{ __('admin.total') }}: {{ $shipments->total() }}</span>
                </div>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>{{ __('admin.shipment_id') }}</th>
                        <th>{{ __('admin.cargo_current_stage') }}</th>
                        <th>{{ __('admin.cargo_estimated_days_column') }}</th>
                        <th>{{ __('admin.status') }}</th>
                        <th>{{ __('admin.orders_count') }}</th>
                        <th>{{ __('admin.created_date') }}</th>
                        <th class="text-end">{{ __('admin.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($shipments as $shipment)
                        @php
                            $stage = $shipment->effectiveTrackingStage();
                            $tracking = $shipment->toCargoTrackingArray();
                        @endphp
                        <tr>
                            <td class="fw-semibold">
                                <a href="{{ route('admin.shipments.show', $shipment) }}" class="text-heading">
                                    {{ $shipment->shipment_code }}
                                </a>
                            </td>
                            <td>
                                <span class="badge {{ \App\Models\Shipment::stageBadgeClass($stage) }}">
                                    {{ $tracking['stage_label'] }} ({{ $tracking['progress_percent'] }}%)
                                </span>
                            </td>
                            <td class="small text-body-secondary">
                                {{ $tracking['china_to_border_days'] }}d → {{ $tracking['border_to_warehouse_days'] }}d
                            </td>
                            <td>
                                @if ($shipment->orderStatus)
                                    <span class="badge {{ $shipment->orderStatus->badgeClass() }}">{{ $shipment->orderStatus->name }}</span>
                                @else
                                    <span class="badge bg-label-secondary">{{ $shipment->status }}</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge bg-label-info">{{ $shipment->orders_count }}</span>
                            </td>
                            <td class="small text-body-secondary">{{ $shipment->created_at?->translatedFormat('d M Y H:i') }}</td>
                            <td class="text-end">
                                <a href="{{ route('admin.shipments.show', $shipment) }}" class="btn btn-sm btn-icon btn-text-secondary" title="{{ __('admin.view') }}">
                                    <i class="icon-base ti tabler-eye"></i>
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center py-4 text-body-secondary">{{ __('admin.no_shipments_found') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($shipments->hasPages())
            <div class="card-footer">{{ $shipments->links('livewire::bootstrap') }}</div>
        @endif
    </div>
</div>
