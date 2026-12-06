<div class="container-xxl flex-grow-1 container-p-y">
    <div class="card">
        <div class="card-header">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                <div>
                    <h4 class="mb-1">{{ __('admin.customer_orders') }}</h4>
                    <p class="mb-0 text-body-secondary">{{ __('admin.customer_orders_description') }}</p>
                </div>
                <a href="{{ route('admin.orders.bulk-upload') }}" class="btn btn-primary">
                    <i class="icon-base ti tabler-file-spreadsheet me-1"></i> {{ __('admin.bulk_status_upload') }}
                </a>
            </div>
        </div>

        <div class="card-body border-top border-bottom">
            <div class="row align-items-center g-3">
                <div class="col-md-4">
                    <div class="input-group">
                        <span class="input-group-text"><i class="icon-base ti tabler-search"></i></span>
                        <input type="text" class="form-control" placeholder="{{ __('admin.search_orders_placeholder') }}" wire:model.live.debounce.500ms="search">
                    </div>
                </div>
                <div class="col-md-3">
                    <select class="form-select" wire:model.live="platformFilter">
                        <option value="">{{ __('admin.all_platforms') }}</option>
                        <option value="taobao">Taobao</option>
                        <option value="1688">1688</option>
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
                    <span class="badge bg-label-primary fs-6">{{ __('admin.total') }}: {{ $orders->total() }}</span>
                </div>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th width="70">ID</th>
                        <th>{{ __('admin.product') }}</th>
                        <th>{{ __('admin.elim_order') }}</th>
                        <th>{{ __('admin.customer') }}</th>
                        <th>{{ __('admin.platforms') }}</th>
                        <th>{{ __('admin.status') }}</th>
                        <th>{{ __('admin.payment') }}</th>
                        <th>{{ __('admin.final_amount') }} (TJS)</th>
                        <th>{{ __('admin.created_date') }}</th>
                        <th width="70"></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $order)
                        @php
                            $thumbUrl = $order->primaryItemImageUrl();
                            $primaryTitle = $order->primaryItemTitle();
                            $extraItemsCount = max(0, $order->items->count() - 1);
                        @endphp
                        <tr>
                            <td><span class="fw-semibold">#{{ $order->id }}</span></td>
                            <td style="width: 250px; max-width: 250px;">
                                <div class="d-flex align-items-center gap-2 overflow-hidden" style="max-width: 240px;">
                                    @if ($thumbUrl)
                                        <img
                                            src="{{ $thumbUrl }}"
                                            alt=""
                                            referrerpolicy="no-referrer"
                                            loading="lazy"
                                            class="rounded border flex-shrink-0"
                                            width="44"
                                            height="44"
                                            style="object-fit: cover;"
                                        >
                                    @else
                                        <div class="rounded border bg-body-tertiary d-flex align-items-center justify-content-center flex-shrink-0 text-body-secondary" style="width: 44px; height: 44px;">
                                            <i class="icon-base ti tabler-photo-off"></i>
                                        </div>
                                    @endif
                                    <div class="overflow-hidden" style="max-width: 185px;">
                                        <div class="fw-medium text-truncate" style="max-width: 185px;" title="{{ $primaryTitle }}">{{ $primaryTitle ?? '—' }}</div>
                                        @if ($extraItemsCount > 0)
                                            <small class="badge bg-label-secondary">+{{ $extraItemsCount }} more</small>
                                        @elseif ($order->items->first())
                                            <small class="text-body-secondary">Qty: {{ $order->items->first()->quantity }}</small>
                                        @endif
                                    </div>
                                </div>
                            </td>
                            <td><code>{{ $order->elim_order_id ?? '—' }}</code></td>
                            <td>
                                <div class="fw-medium">{{ $order->user?->name ?? '—' }}</div>
                                <small class="text-body-secondary">{{ $order->user?->phone }}</small>
                            </td>
                            <td><span class="badge bg-label-info text-uppercase">{{ $order->platform }}</span></td>
                            <td>
                                <span class="badge bg-label-{{ $order->displayStatusColor() }}">{{ $order->displayStatusLabel() }}</span>
                                @if ($order->isPreChinaWarehouse())
                                    <div class="small text-body-secondary mt-1">Elim: <code>{{ $order->resolvedElimStatus() }}</code></div>
                                @endif
                            </td>
                            <td><span class="badge bg-label-warning">{{ trans()->has('admin.payment_status_'.$order->payment_status) ? __('admin.payment_status_'.$order->payment_status) : $order->payment_status }}</span></td>
                            <td class="fw-semibold">{{ number_format($order->paymentAmountTjs(), 2) }} TJS</td>
                            <td>{{ $order->created_at?->translatedFormat('d M Y H:i') }}</td>
                            <td>
                                <a href="{{ route('admin.orders.show', $order) }}" class="btn btn-sm btn-icon btn-text-secondary">
                                    <i class="icon-base ti tabler-eye"></i>
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="text-center py-5 text-body-secondary">{{ __('admin.no_orders_found') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($orders->hasPages())
            <div class="card-footer">{{ $orders->links() }}</div>
        @endif
    </div>
</div>
