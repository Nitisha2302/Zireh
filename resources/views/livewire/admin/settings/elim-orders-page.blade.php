<div class="container-xxl flex-grow-1 container-p-y">
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h4 class="mb-1">{{ __('admin.elim_orders') }}</h4>
                <p class="mb-0 text-body-secondary">{{ __('admin.elim_orders_description') }}</p>
            </div>
            <a href="{{ route('admin.settings.elim-api') }}" class="btn btn-label-secondary">
                <i class="icon-base ti tabler-settings me-1"></i>{{ __('admin.elim_api_settings') }}
            </a>
        </div>
        <div class="card-body">
            <form wire:submit="applyFilters" class="row g-3 align-items-end">
                <div class="col-md-2">
                    <label class="form-label" for="eo-status">{{ __('admin.status') }}</label>
                    <input id="eo-status" type="text" class="form-control" wire:model="status" placeholder="pending_payment">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="eo-payment-status">{{ __('admin.payment') }}</label>
                    <input id="eo-payment-status" type="text" class="form-control" wire:model="paymentStatus" placeholder="paid">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="eo-platform">{{ __('admin.platforms') }}</label>
                    <select id="eo-platform" class="form-select @error('platform') is-invalid @enderror" wire:model="platform">
                        <option value="">{{ __('admin.all_platforms') }}</option>
                        <option value="taobao">Taobao</option>
                        <option value="alibaba">1688</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="eo-from">{{ __('admin.elim_orders_filter_from') }}</label>
                    <input id="eo-from" type="date" class="form-control @error('createdFrom') is-invalid @enderror" wire:model="createdFrom">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="eo-to">{{ __('admin.elim_orders_filter_to') }}</label>
                    <input id="eo-to" type="date" class="form-control @error('createdTo') is-invalid @enderror" wire:model="createdTo">
                    @error('createdTo') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="eo-internal">{{ __('admin.elim_order_id') }}</label>
                    <input id="eo-internal" type="text" class="form-control" wire:model="internalOrderId" placeholder="ORD0000000001">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="eo-platform-order">{{ __('admin.elim_platform_order_id') }}</label>
                    <input id="eo-platform-order" type="text" class="form-control" wire:model="platformOrderId">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="eo-client">{{ __('admin.elim_client_order_id') }}</label>
                    <input id="eo-client" type="text" class="form-control" wire:model="clientOrderId" placeholder="cargo-ord-...">
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100" wire:loading.attr="disabled" wire:target="applyFilters,goToPage">
                        <span wire:loading.remove wire:target="applyFilters,goToPage">{{ __('admin.search') }}</span>
                        <span wire:loading wire:target="applyFilters,goToPage">{{ __('admin.calculating') }}...</span>
                    </button>
                </div>
            </form>
        </div>
    </div>

    @if ($loadError)
        <div class="alert alert-danger">{{ $loadError }}</div>
    @endif

    @if ($stats !== [])
        <div class="card mb-4">
            <div class="card-header"><h5 class="mb-0">{{ __('admin.elim_orders_stats') }}</h5></div>
            <div class="card-body">
                <div class="row g-3">
                    @foreach ($stats as $label => $value)
                        <div class="col-6 col-md-3 col-xl-2">
                            <div class="border rounded p-3 h-100">
                                <div class="text-body-secondary small">{{ $label }}</div>
                                <div class="fs-5 fw-semibold">{{ is_numeric($value) ? number_format((float) $value, (float) $value == (int) $value ? 0 : 2) : $value }}</div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @endif

    <div class="card mb-4">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>{{ __('admin.elim_order_id') }}</th>
                        <th>{{ __('admin.platforms') }}</th>
                        <th>{{ __('admin.status') }}</th>
                        <th>{{ __('admin.payment') }}</th>
                        <th class="text-end">{{ __('admin.elim_orders_amount') }}</th>
                        <th>{{ __('admin.created_date') }}</th>
                        <th>{{ __('admin.elim_orders_local_order') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $order)
                        <tr wire:key="elim-order-{{ $order['elim_order_id'] }}">
                            <td>
                                <div class="fw-medium">{{ $order['elim_order_id'] ?: '—' }}</div>
                                @if ($order['platform_order_id'])
                                    <small class="text-body-secondary">{{ $order['platform_order_id'] }}</small>
                                @endif
                            </td>
                            <td class="text-uppercase">{{ $order['platform'] ?: '—' }}</td>
                            <td><span class="badge bg-label-secondary">{{ $order['status'] ?: '—' }}</span></td>
                            <td><span class="badge bg-label-info">{{ $order['payment_status'] ?: '—' }}</span></td>
                            <td class="text-end">{{ $order['amount'] !== null ? '¥'.number_format($order['amount'], 2) : '—' }}</td>
                            <td>{{ $order['created_at'] ? \Illuminate\Support\Carbon::parse($order['created_at'])->format('d M Y H:i') : '—' }}</td>
                            <td>
                                @if ($order['local_order_id'])
                                    <a href="{{ route('admin.orders.show', $order['local_order_id']) }}">#{{ $order['local_order_id'] }}</a>
                                @else
                                    <span class="badge bg-label-danger">{{ __('admin.elim_orders_not_in_cargo') }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-body-secondary py-4">{{ __('admin.elim_orders_none') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @php
            $lastPage = $pagination['total'] !== null ? max(1, (int) ceil($pagination['total'] / max(1, $pagination['size']))) : null;
        @endphp
        @if ($page > 1 || count($orders) >= $pagination['size'])
            <div class="card-footer d-flex justify-content-between align-items-center">
                <small class="text-body-secondary">
                    {{ $page }}{{ $lastPage ? ' / '.$lastPage : '' }}{{ $pagination['total'] !== null ? ' · '.$pagination['total'] : '' }}
                </small>
                <div class="btn-group">
                    <button type="button" class="btn btn-sm btn-label-secondary" wire:click="goToPage({{ $page - 1 }})" @disabled($page <= 1)>&laquo;</button>
                    <button type="button" class="btn btn-sm btn-label-secondary" wire:click="goToPage({{ $page + 1 }})" @disabled($lastPage ? $page >= $lastPage : count($orders) < $pagination['size'])>&raquo;</button>
                </div>
            </div>
        @endif
    </div>

    @if ($missingAtElim !== [])
        <div class="card border-warning">
            <div class="card-header">
                <h5 class="mb-1">{{ __('admin.elim_orders_missing_at_elim') }}</h5>
                <p class="mb-0 text-body-secondary small">{{ __('admin.elim_orders_missing_at_elim_hint') }}</p>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>{{ __('admin.elim_orders_local_order') }}</th>
                            <th>{{ __('admin.elim_order_id') }}</th>
                            <th>{{ __('admin.platforms') }}</th>
                            <th>{{ __('admin.status') }}</th>
                            <th>{{ __('admin.payment') }}</th>
                            <th>{{ __('admin.created_date') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($missingAtElim as $local)
                            <tr wire:key="missing-{{ $local['id'] }}">
                                <td><a href="{{ route('admin.orders.show', $local['id']) }}">#{{ $local['id'] }}</a></td>
                                <td>{{ $local['elim_order_id'] }}</td>
                                <td class="text-uppercase">{{ $local['platform'] }}</td>
                                <td>{{ $local['status'] }}</td>
                                <td>{{ $local['payment_status'] }}</td>
                                <td>{{ $local['created_at'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
