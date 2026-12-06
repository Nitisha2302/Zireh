<div>
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <h4 class="mb-1">{{ __('admin.bulk_upload_report_title', ['id' => $upload->id]) }}</h4>
            <p class="mb-0 text-body-secondary">
                {{ $upload->original_filename }} · {{ $upload->created_at?->translatedFormat('d M Y H:i:s') }}
                @if ($upload->admin)
                    · {{ $upload->admin->name }} ({{ $upload->panelLabel() }})
                @endif
            </p>
        </div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-primary" wire:click="exportCsv">
                <i class="icon-base ti tabler-download me-1"></i> {{ __('admin.export_csv') }}
            </button>
            <a href="{{ route($backRouteName) }}" class="btn btn-label-secondary">
                <i class="icon-base ti tabler-arrow-left me-1"></i> {{ __('admin.back') }}
            </a>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-6 col-md-2">
            <div class="card card-body p-3 text-center">
                <small class="text-body-secondary">{{ __('admin.bulk_upload_total_codes') }}</small>
                <h4 class="mb-0 mt-1">{{ $upload->total_rows_count }}</h4>
            </div>
        </div>
        <div class="col-6 col-md-2">
            <div class="card card-body p-3 text-center">
                <small class="text-body-secondary">{{ __('admin.bulk_upload_matched') }}</small>
                <h4 class="mb-0 mt-1 text-primary">{{ $upload->matched_count }}</h4>
            </div>
        </div>
        <div class="col-6 col-md-2">
            <div class="card card-body p-3 text-center">
                <small class="text-body-secondary">{{ __('admin.bulk_upload_updated') }}</small>
                <h4 class="mb-0 mt-1 text-success">{{ $upload->updated_count }}</h4>
            </div>
        </div>
        <div class="col-6 col-md-2">
            <div class="card card-body p-3 text-center">
                <small class="text-body-secondary">{{ __('admin.bulk_upload_not_found') }}</small>
                <h4 class="mb-0 mt-1 text-secondary">{{ $upload->not_found_count }}</h4>
            </div>
        </div>
        <div class="col-6 col-md-2">
            <div class="card card-body p-3 text-center">
                <small class="text-body-secondary">{{ __('admin.bulk_upload_duplicates') }}</small>
                <h4 class="mb-0 mt-1 text-warning">{{ $upload->duplicate_count }}</h4>
            </div>
        </div>
        <div class="col-6 col-md-2">
            <div class="card card-body p-3 text-center">
                <small class="text-body-secondary">{{ __('admin.bulk_upload_push_sent') }}</small>
                <h4 class="mb-0 mt-1 text-info">{{ $upload->push_sent_count }}</h4>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header border-bottom">
            <div class="row g-3 align-items-center">
                <div class="col-md-5">
                    <input
                        type="text"
                        class="form-control"
                        wire:model.live.debounce.300ms="search"
                        placeholder="{{ __('admin.bulk_upload_item_search_placeholder') }}"
                    >
                </div>
                <div class="col-md-4">
                    <select class="form-select" wire:model.live="outcomeFilter">
                        <option value="">{{ __('admin.all_statuses') }}</option>
                        <option value="updated">{{ __('admin.bulk_upload_outcome_updated') }}</option>
                        <option value="skipped">{{ __('admin.bulk_upload_outcome_skipped') }}</option>
                        <option value="duplicate">{{ __('admin.bulk_upload_outcome_duplicate') }}</option>
                        <option value="not_found">{{ __('admin.bulk_upload_outcome_not_found') }}</option>
                        <option value="error">{{ __('admin.bulk_upload_outcome_error') }}</option>
                    </select>
                </div>
                <div class="col-md-3 text-md-end">
                    <span class="badge {{ $upload->targetOrderStatus?->badgeClass() ?? 'bg-label-primary' }}">
                        {{ $upload->targetOrderStatus?->name ?? $upload->target_status_code }}
                    </span>
                </div>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>{{ __('admin.row_number') }}</th>
                        <th>{{ __('admin.scanned_code') }}</th>
                        <th>{{ __('admin.orders') }}</th>
                        <th>{{ __('admin.customer') }}</th>
                        <th>{{ __('admin.status') }}</th>
                        <th>{{ __('admin.bulk_upload_outcome') }}</th>
                        <th>{{ __('admin.bulk_upload_push_sent') }}</th>
                        <th>{{ __('admin.details') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($items as $item)
                        <tr>
                            <td class="text-body-secondary">#{{ $item->row_number }}</td>
                            <td><code>{{ $item->normalized_code ?: $item->raw_code }}</code></td>
                            <td>
                                @if ($item->order)
                                    <a href="{{ route($orderDetailRouteName, $item->order) }}" class="fw-semibold">
                                        #{{ $item->order->id }} · {{ $item->order->parcel_code }}
                                    </a>
                                    @if ($item->order->elim_order_id)
                                        <div class="small text-body-secondary">{{ $item->order->elim_order_id }}</div>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                            <td>
                                @if ($item->order?->user)
                                    <div>{{ $item->order->user->name }}</div>
                                    <small class="text-body-secondary">{{ $item->order->user->phone }}</small>
                                @else
                                    —
                                @endif
                            </td>
                            <td>
                                @if ($item->from_status)
                                    <span class="badge {{ $item->fromOrderStatus?->badgeClass() ?? 'bg-label-secondary' }}">
                                        {{ $item->fromOrderStatus?->name ?? $item->from_status }}
                                    </span>
                                    @if ($item->to_status && $item->outcome === 'updated')
                                        <i class="icon-base ti tabler-arrow-right mx-1 small"></i>
                                        <span class="badge {{ $item->toOrderStatus?->badgeClass() ?? 'bg-label-success' }}">
                                            {{ $item->toOrderStatus?->name ?? $item->to_status }}
                                        </span>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $item->outcomeBadgeClass() }}">
                                    {{ __('admin.bulk_upload_outcome_'.$item->outcome) }}
                                </span>
                            </td>
                            <td>
                                @if ($item->outcome === 'updated')
                                    <span class="badge {{ $item->push_sent ? 'bg-label-success' : 'bg-label-secondary' }}">
                                        {{ $item->push_sent ? __('admin.yes') : __('admin.no') }}
                                    </span>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="small text-body-secondary">{{ $item->message ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center py-4 text-body-secondary">{{ __('admin.no_orders_found') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($items->hasPages())
            <div class="card-footer">
                {{ $items->links('livewire::bootstrap') }}
            </div>
        @endif
    </div>
</div>
