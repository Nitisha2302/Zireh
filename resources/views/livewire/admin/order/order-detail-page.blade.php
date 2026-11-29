<div class="container-xxl flex-grow-1 container-p-y">
    {{-- Page Header --}}
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
        <div>
            <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
                <h4 class="mb-0">{{ __('admin.order_number', ['id' => $order->id]) }}</h4>
                <span class="badge bg-label-secondary text-uppercase">{{ $order->platform }}</span>
                <span class="badge bg-label-{{ $order->displayStatusColor() }}">{{ $order->displayStatusLabel() }}</span>
                @if ($order->is_demo_order)
                    <span class="badge bg-label-warning">{{ __('admin.demo_order') }}</span>
                @endif
            </div>
            <div class="d-flex flex-wrap gap-3 text-body-secondary small">
                <span><strong>Elim ID:</strong> <code>{{ $order->elim_order_id ?: __('admin.no_elim_order_id') }}</code></span>
                @if ($order->parcel_code)
                    <span><strong>Parcel:</strong> <code>{{ $order->parcel_code }}</code></span>
                @endif
                <span><strong>{{ __('admin.created_date') }}:</strong> {{ $order->created_at?->translatedFormat('d M Y, H:i') }}</span>
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            @if ($order->elim_order_id && ! $order->is_demo_order && in_array($order->platform, ['taobao', '1688'], true))
                <button type="button" class="btn btn-label-primary" wire:click="syncElimOrder" wire:loading.attr="disabled" wire:target="syncElimOrder,refreshElimOrder">
                    <i class="icon-base ti tabler-refresh me-1"></i> {{ __('admin.sync_from_elim') }}
                </button>
                <button type="button" class="btn btn-label-info" wire:click="refreshElimOrder" wire:loading.attr="disabled" wire:target="syncElimOrder,refreshElimOrder">
                    <i class="icon-base ti tabler-cloud-download me-1"></i> {{ __('admin.force_refresh_elim') }}
                </button>
            @endif
            <a href="{{ route('admin.orders.index') }}" class="btn btn-label-secondary">
                <i class="icon-base ti tabler-arrow-left me-1"></i> {{ __('admin.back_to_orders') }}
            </a>
        </div>
    </div>

    {{-- Top 4 Financial & Status KPI Cards --}}
    @php
        $isPositiveProfit = $profit['profit_tjs'] >= 0;
        $walletTx = $order->walletTransaction;
        $refundTx = $order->cancellationRefundTransaction;
    @endphp
    <div class="row g-4 mb-4">
        <div class="col-sm-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <span class="text-body-secondary small fw-medium">Deducted from User</span>
                        <span class="avatar avatar-sm rounded bg-label-primary">
                            <i class="icon-base ti tabler-wallet"></i>
                        </span>
                    </div>
                    <h4 class="mb-1 fw-bold">{{ number_format($profit['revenue_tjs'], 2) }} TJS</h4>
                    <div class="small text-body-secondary">
                        {{ trans()->has('admin.payment_method_'.$order->payment_method) ? __('admin.payment_method_'.$order->payment_method) : ($order->payment_method ?: '—') }}
                        ·
                        <span class="fw-medium">{{ trans()->has('admin.payment_status_'.$order->payment_status) ? __('admin.payment_status_'.$order->payment_status) : $order->payment_status }}</span>
                    </div>
                    @if ($walletTx)
                        <div class="small text-body-secondary mt-1">
                            Wallet: {{ number_format((float) $walletTx->balance_before, 2) }} → <strong>{{ number_format((float) $walletTx->balance_after, 2) }} TJS</strong>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-sm-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <span class="text-body-secondary small fw-medium">Deducted by Elim (Cost)</span>
                        <span class="avatar avatar-sm rounded bg-label-warning">
                            <i class="icon-base ti tabler-shopping-bag"></i>
                        </span>
                    </div>
                    <h4 class="mb-1 fw-bold">¥{{ number_format($profit['elim_total_cny'], 2) }}</h4>
                    <div class="small text-body-secondary">
                        ≈ <strong>{{ number_format($profit['elim_total_tjs'], 2) }} TJS</strong>
                        (1 ¥ = {{ number_format($profit['rate'], 4) }} TJS)
                    </div>
                    @if ($elimSummary['elim_total_cny'] !== null && abs($elimSummary['elim_total_cny'] - $profit['elim_total_cny']) > 0.01)
                        <div class="small text-info mt-1">
                            Elim API reported: ¥{{ number_format($elimSummary['elim_total_cny'], 2) }}
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-sm-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <span class="text-body-secondary small fw-medium">Net Profit</span>
                        <span class="avatar avatar-sm rounded bg-label-{{ $isPositiveProfit ? 'success' : 'danger' }}">
                            <i class="icon-base ti tabler-trending-{{ $isPositiveProfit ? 'up' : 'down' }}"></i>
                        </span>
                    </div>
                    <h4 class="mb-1 fw-bold text-{{ $isPositiveProfit ? 'success' : 'danger' }}">
                        {{ $isPositiveProfit ? '+' : '' }}{{ number_format($profit['profit_tjs'], 2) }} TJS
                    </h4>
                    <div class="small text-body-secondary">
                        Margin: <span class="badge bg-label-{{ $isPositiveProfit ? 'success' : 'danger' }}">{{ number_format($profit['margin_percent'], 2) }}%</span>
                        @if ($profit['commission_percentage'] !== null)
                            · Slab: {{ number_format($profit['commission_percentage'], 2) }}%
                        @endif
                    </div>
                </div>
            </div>
        </div>

        <div class="col-sm-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <span class="text-body-secondary small fw-medium">Status Source</span>
                        <span class="avatar avatar-sm rounded bg-label-info">
                            <i class="icon-base ti tabler-truck-delivery"></i>
                        </span>
                    </div>
                    <div class="mb-1">
                        <span class="badge bg-label-{{ $order->displayStatusColor() }} fs-6">{{ $order->displayStatusLabel() }}</span>
                    </div>
                    <div class="small text-body-secondary">
                        Source: <strong class="text-uppercase">{{ $order->statusSource() }}</strong>
                        @if ($elimSummary['elim_status'])
                            · Elim: <code>{{ $elimSummary['elim_status'] }}</code>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Financial Breakdown + Status Controls --}}
    <div class="row g-4 mb-4">
        <div class="col-lg-8">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <h5 class="mb-0">Financial &amp; Profit Breakdown</h5>
                        <small class="text-body-secondary">Comparison of what Elim deducted vs what was charged to the customer wallet</small>
                    </div>
                    <span class="badge bg-label-secondary">Rate: 1 CNY = {{ number_format($profit['rate'], 4) }} TJS</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Charge Component</th>
                                <th class="text-end">Elim Deducted (CNY)</th>
                                <th class="text-end">Elim Cost (TJS)</th>
                                <th class="text-end">User Deducted (TJS)</th>
                                <th class="text-end">Profit / Diff (TJS)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @php
                                $goodsDiff = round($profit['user_items_tjs'] - $profit['goods_cost_tjs'], 2);
                                $shipDiff = round($profit['user_shipping_tjs'] - $profit['shipping_fee_tjs'], 2);
                                $serviceDiff = round($profit['user_service_fee_tjs'] - $profit['service_fee_tjs'], 2);
                            @endphp
                            <tr>
                                <td class="fw-medium">Goods / Products</td>
                                <td class="text-end">¥{{ number_format($profit['goods_cny'], 2) }}</td>
                                <td class="text-end">{{ number_format($profit['goods_cost_tjs'], 2) }} TJS</td>
                                <td class="text-end">{{ number_format($profit['user_items_tjs'], 2) }} TJS</td>
                                <td class="text-end fw-medium text-{{ $goodsDiff >= 0 ? 'success' : 'danger' }}">
                                    {{ $goodsDiff >= 0 ? '+' : '' }}{{ number_format($goodsDiff, 2) }} TJS
                                </td>
                            </tr>
                            <tr>
                                <td class="fw-medium">Elim China Domestic Shipping</td>
                                <td class="text-end">¥{{ number_format($profit['shipping_fee_cny'], 2) }}</td>
                                <td class="text-end">{{ number_format($profit['shipping_fee_tjs'], 2) }} TJS</td>
                                <td class="text-end">{{ number_format($profit['user_shipping_tjs'], 2) }} TJS</td>
                                <td class="text-end fw-medium text-{{ $shipDiff >= 0 ? 'success' : 'danger' }}">
                                    {{ $shipDiff >= 0 ? '+' : '' }}{{ number_format($shipDiff, 2) }} TJS
                                </td>
                            </tr>
                            <tr>
                                <td class="fw-medium">Elim Service Fee</td>
                                <td class="text-end">¥{{ number_format($profit['service_fee_cny'], 2) }}</td>
                                <td class="text-end">{{ number_format($profit['service_fee_tjs'], 2) }} TJS</td>
                                <td class="text-end">{{ number_format($profit['user_service_fee_tjs'], 2) }} TJS</td>
                                <td class="text-end fw-medium text-{{ $serviceDiff >= 0 ? 'success' : 'danger' }}">
                                    {{ $serviceDiff >= 0 ? '+' : '' }}{{ number_format($serviceDiff, 2) }} TJS
                                </td>
                            </tr>
                        </tbody>
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td>Total</td>
                                <td class="text-end">¥{{ number_format($profit['elim_total_cny'], 2) }}</td>
                                <td class="text-end">{{ number_format($profit['elim_total_tjs'], 2) }} TJS</td>
                                <td class="text-end">{{ number_format($profit['revenue_tjs'], 2) }} TJS</td>
                                <td class="text-end text-{{ $isPositiveProfit ? 'success' : 'danger' }}">
                                    {{ $isPositiveProfit ? '+' : '' }}{{ number_format($profit['profit_tjs'], 2) }} TJS
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <div class="card-body border-top pt-3">
                    <div class="row g-3 small">
                        <div class="col-md-6">
                            <div class="p-2 rounded bg-body-tertiary">
                                <div class="text-body-secondary mb-1">Customer Wallet Deduction</div>
                                @if ($walletTx)
                                    <div class="fw-semibold">
                                        Tx #{{ $walletTx->id }} · -{{ number_format((float) $walletTx->amount, 2) }} {{ $walletTx->currency }}
                                    </div>
                                    <div class="text-body-secondary">
                                        Balance: {{ number_format((float) $walletTx->balance_before, 2) }} → {{ number_format((float) $walletTx->balance_after, 2) }} {{ $walletTx->currency }}
                                    </div>
                                    @if ($walletTx->description)
                                        <div class="text-body-secondary mt-1">{{ $walletTx->description }}</div>
                                    @endif
                                @else
                                    <div class="text-body-secondary">No wallet debit recorded yet.</div>
                                @endif
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="p-2 rounded bg-body-tertiary">
                                <div class="text-body-secondary mb-1">Commission Slab &amp; Refund Info</div>
                                <div>
                                    {{ __('admin.commission_slab') }}: <strong>{{ $profit['commission_range_label'] ?: '—' }}</strong>
                                    ({{ $profit['commission_percentage'] !== null ? number_format($profit['commission_percentage'], 2).'%' : '—' }})
                                </div>
                                @if ($refundTx)
                                    <div class="text-success fw-semibold mt-1">
                                        Refunded to User Wallet: +{{ number_format((float) $refundTx->amount, 2) }} {{ $refundTx->currency }} (Tx #{{ $refundTx->id }})
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Right Column: Status Control & Customer --}}
        <div class="col-lg-4 d-flex flex-column gap-4">
            <div class="card">
                <div class="card-header"><h5 class="mb-0">{{ __('admin.order_status') }}</h5></div>
                <div class="card-body">
                    <p class="mb-2">
                        <strong>Cargo Status:</strong>
                        @if ($order->orderStatus)
                            <span class="badge {{ $order->orderStatus->badgeClass() }}">{{ $order->orderStatus->name }}</span>
                        @else
                            <span class="badge bg-label-secondary">{{ $order->status }}</span>
                        @endif
                    </p>
                    @if ($elimSummary['elim_status'])
                        <p class="mb-2">
                            <strong>Elim Status:</strong>
                            <span class="badge bg-label-{{ \App\Models\OrderStatus::elimStatusColor($elimSummary['elim_status']) }}">
                                {{ \App\Models\OrderStatus::elimStatusLabel($elimSummary['elim_status']) }}
                            </span>
                            <small class="text-body-secondary">({{ $elimSummary['elim_status'] }})</small>
                        </p>
                    @endif
                    <p class="mb-3">
                        <strong>{{ __('admin.payment') }}:</strong>
                        {{ trans()->has('admin.payment_status_'.$order->payment_status) ? __('admin.payment_status_'.$order->payment_status) : $order->payment_status }}
                        ({{ trans()->has('admin.payment_method_'.$order->payment_method) ? __('admin.payment_method_'.$order->payment_method) : $order->payment_method }})
                    </p>

                    <form wire:submit="updateStatus" class="border-top pt-3">
                        <label class="form-label">{{ __('admin.change_order_status') }}</label>
                        <select class="form-select mb-2 @error('statusCode') is-invalid @enderror" wire:model="statusCode">
                            @foreach ($statusOptions as $status)
                                <option value="{{ $status->code }}">{{ $status->name }}</option>
                            @endforeach
                        </select>
                        @error('statusCode') <div class="invalid-feedback d-block mb-2">{{ $message }}</div> @enderror
                        <button type="submit" class="btn btn-sm btn-primary w-100" wire:loading.attr="disabled">
                            <span wire:loading.remove wire:target="updateStatus">{{ __('admin.update_order_status') }}</span>
                            <span wire:loading wire:target="updateStatus">{{ __('admin.saving') }}...</span>
                        </button>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h5 class="mb-0">{{ __('admin.customer') }}</h5></div>
                <div class="card-body">
                    <p class="mb-1 fw-semibold">{{ $order->user?->name ?: '—' }}</p>
                    <p class="mb-1 text-body-secondary"><i class="icon-base ti tabler-phone me-1"></i>{{ $order->user?->phone ?: '—' }}</p>
                    <p class="mb-0 text-body-secondary"><i class="icon-base ti tabler-mail me-1"></i>{{ $order->user?->email ?: '—' }}</p>
                </div>
            </div>
        </div>
    </div>

    {{-- Elim Order API Details Card --}}
    @if ($order->elim_order_id || $elimSummary['has_snapshot'])
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <h5 class="mb-0">Elim Order API Details</h5>
                    <small class="text-body-secondary">Live fields synchronized from Elim API &amp; Webhooks</small>
                </div>
                @if ($elimSummary['last_webhook_event'])
                    <span class="badge bg-label-info">
                        Last Webhook: {{ $elimSummary['last_webhook_event'] }}
                        @if ($elimSummary['last_webhook_at'])
                            ({{ $elimSummary['last_webhook_at'] }})
                        @endif
                    </span>
                @endif
            </div>
            <div class="card-body">
                <div class="row g-3 small">
                    <div class="col-sm-6 col-md-3">
                        <span class="text-body-secondary d-block">Elim Order ID</span>
                        <code class="fw-semibold">{{ $elimSummary['elim_order_id'] ?: '—' }}</code>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <span class="text-body-secondary d-block">Platform Order ID</span>
                        <span class="fw-semibold">{{ $elimSummary['platform_order_id'] ?: '—' }}</span>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <span class="text-body-secondary d-block">Client Order ID</span>
                        <span class="fw-semibold">{{ $elimSummary['client_order_id'] ?: '—' }}</span>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <span class="text-body-secondary d-block">Seller / Shop</span>
                        <span class="fw-semibold">{{ $elimSummary['seller_name'] ?: '—' }}</span>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <span class="text-body-secondary d-block">Elim Status</span>
                        @if ($elimSummary['elim_status'])
                            <span class="badge bg-label-{{ \App\Models\OrderStatus::elimStatusColor($elimSummary['elim_status']) }}">
                                {{ \App\Models\OrderStatus::elimStatusLabel($elimSummary['elim_status']) }}
                            </span>
                            <span class="text-body-secondary ms-1">({{ $elimSummary['elim_status'] }})</span>
                        @else
                            <span>—</span>
                        @endif
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <span class="text-body-secondary d-block">Elim Payment Status</span>
                        <span class="fw-semibold">{{ $elimSummary['payment_status'] ?: '—' }}</span>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <span class="text-body-secondary d-block">Platform Payment Status</span>
                        <span class="fw-semibold">{{ $elimSummary['platform_payment_status'] ?: '—' }}</span>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <span class="text-body-secondary d-block">Elim Paid At</span>
                        <span class="fw-semibold">{{ $elimSummary['paid_at'] ?: '—' }}</span>
                    </div>
                    <div class="col-sm-6 col-md-6">
                        <span class="text-body-secondary d-block">China Tracking Numbers</span>
                        @if ($elimSummary['tracking_numbers'] !== [])
                            <div class="d-flex flex-wrap gap-1 mt-1">
                                @foreach ($elimSummary['tracking_numbers'] as $tracking)
                                    <span class="badge bg-label-primary"><code>{{ $tracking }}</code></span>
                                @endforeach
                            </div>
                        @else
                            <span>—</span>
                        @endif
                    </div>
                    <div class="col-sm-6 col-md-6">
                        <span class="text-body-secondary d-block">Elim Package IDs</span>
                        @if ($elimSummary['package_ids'] !== [])
                            <div class="d-flex flex-wrap gap-1 mt-1">
                                @foreach ($elimSummary['package_ids'] as $pkgId)
                                    <span class="badge bg-label-secondary"><code>{{ $pkgId }}</code></span>
                                @endforeach
                            </div>
                        @else
                            <span>—</span>
                        @endif
                    </div>
                </div>

                @if ($elimSummary['raw_snapshot'] !== [])
                    <details class="mt-3 pt-2 border-top">
                        <summary class="small text-body-secondary cursor-pointer">View Raw Elim API Payload (JSON)</summary>
                        <pre class="mt-2 mb-0 small bg-body-tertiary p-3 rounded" style="max-height: 260px; overflow: auto;">{{ json_encode($elimSummary['raw_snapshot'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                    </details>
                @endif
            </div>
        </div>
    @endif

    {{-- Elim Tracking Timeline --}}
    @if ($order->elim_order_id && ! $order->is_demo_order && in_array($order->platform, ['taobao', '1688'], true))
        <div class="card mb-4" wire:init="loadElimTracking">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2 py-3 border-bottom">
                <h5 class="mb-0 fw-semibold">Tracking</h5>
                <div class="d-flex align-items-center gap-2">
                    @if ($order->platform === 'taobao' && $elimSummary['package_ids'] === [])
                        <input type="text" class="form-control form-control-sm" style="width: 180px;" wire:model="logisticsPackageId" placeholder="Package ID (Taobao)">
                    @endif
                    <button type="button" class="btn btn-sm btn-label-secondary" wire:click="fetchElimLogistics" wire:loading.attr="disabled" wire:target="fetchElimLogistics,loadElimTracking">
                        <span wire:loading.remove wire:target="fetchElimLogistics,loadElimTracking"><i class="icon-base ti tabler-refresh me-1"></i> Refresh</span>
                        <span wire:loading wire:target="fetchElimLogistics,loadElimTracking">Loading...</span>
                    </button>
                </div>
            </div>
            <div class="card-body">
                @if (! $trackingLoaded)
                    <div class="d-flex align-items-center gap-2 text-body-secondary small py-2">
                        <span class="spinner-border spinner-border-sm" role="status"></span>
                        <span>Loading Elim tracking...</span>
                    </div>
                @elseif ($logisticsPackages !== [])
                    @foreach ($logisticsPackages as $pkg)
                        <div class="{{ ! $loop->last ? 'mb-4 pb-3 border-bottom' : '' }}">
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                                @if ($pkg['carrier'])
                                    <span class="fw-semibold">{{ $pkg['carrier'] }}</span>
                                @endif
                                @if ($pkg['tracking_number'])
                                    <span class="small text-body-secondary">Tracking no.: <span class="text-body fw-medium">{{ $pkg['tracking_number'] }}</span></span>
                                @endif
                                @if ($pkg['latest_step'])
                                    <span class="badge bg-label-secondary border fw-normal text-wrap text-start">{{ $pkg['latest_step'] }}</span>
                                @endif
                            </div>

                            @if ($pkg['steps'] !== [])
                                <div class="position-relative ps-4">
                                    @foreach ($pkg['steps'] as $step)
                                        <div class="position-relative {{ ! $loop->last ? 'pb-3' : '' }}">
                                            @if (! $loop->last)
                                                <span class="position-absolute" style="left: -17px; top: 12px; bottom: 0; width: 1.5px; background-color: var(--bs-border-color);"></span>
                                            @endif
                                            <span class="position-absolute rounded-circle" style="left: -21px; top: 4px; width: 10px; height: 10px; background-color: {{ $loop->first ? '#2F80ED' : '#8A92A6' }};"></span>
                                            @if ($step['time'])
                                                <div class="small text-body-secondary mb-1">{{ $step['time'] }}</div>
                                            @endif
                                            <div class="small {{ $loop->first ? 'fw-semibold text-body' : 'text-body' }}">{{ $step['description'] }}</div>
                                        </div>
                                    @endforeach
                                </div>
                            @else
                                <p class="mb-0 small text-body-secondary">No tracking updates yet.</p>
                            @endif
                        </div>
                    @endforeach
                @else
                    <p class="mb-0 small text-body-secondary">
                        {{ $trackingError ?: 'No Elim tracking events available yet.' }}
                    </p>
                @endif
            </div>
        </div>
    @endif

    {{-- Order Items with Per-Item Cost / Sell / Profit --}}
    <div class="card mb-4">
        <div class="card-header"><h5 class="mb-0">{{ __('admin.order_items') }}</h5></div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>{{ __('admin.product') }}</th>
                        <th>{{ __('admin.sku') }}</th>
                        <th class="text-center">{{ __('admin.qty') }}</th>
                        <th class="text-end">{{ __('admin.goods_price') }}</th>
                        <th class="text-end">Elim Cost (TJS)</th>
                        <th class="text-end">{{ __('admin.customer_paid') }}</th>
                        <th class="text-end">Item Profit</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($order->items as $item)
                        @php $line = $profit['items'][$item->id] ?? null; @endphp
                        <tr>
                            <td>
                                <div class="d-flex align-items-center gap-3">
                                    @if (! empty($item->product_snapshot['image']))
                                        <img src="{{ $item->product_snapshot['image'] }}" alt="" class="rounded" width="48" height="48" style="object-fit: cover;">
                                    @endif
                                    <div>
                                        <div class="fw-medium">{{ $item->product_snapshot['title'] ?? $item->product_id }}</div>
                                        <small class="text-body-secondary">ID: {{ $item->product_id }}</small>
                                    </div>
                                </div>
                            </td>
                            <td><code>{{ $item->sku_id ?: '—' }}</code></td>
                            <td class="text-center">{{ $item->quantity }}</td>
                            <td class="text-end">¥{{ number_format((float) $item->line_subtotal, 2) }}</td>
                            <td class="text-end">{{ $line ? number_format($line['cost_tjs'], 2).' TJS' : '—' }}</td>
                            <td class="text-end fw-semibold">{{ $line ? number_format($line['sell_tjs'], 2).' TJS' : '—' }}</td>
                            <td class="text-end fw-semibold text-{{ ($line['profit_tjs'] ?? 0) >= 0 ? 'success' : 'danger' }}">
                                @if ($line)
                                    {{ $line['profit_tjs'] >= 0 ? '+' : '' }}{{ number_format($line['profit_tjs'], 2) }} TJS
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    {{-- Warehouse & China Receiver Address --}}
    <div class="row g-4 mb-4">
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><h5 class="mb-0">{{ __('admin.warehouse') }}</h5></div>
                <div class="card-body">
                    @php $warehouse = $order->warehouse ?? $order->warehouse_snapshot; @endphp
                    @if (is_array($warehouse) || $order->warehouse)
                        <p class="mb-1 fw-semibold">{{ data_get($warehouse, 'warehouse_name', '—') }}</p>
                        <p class="mb-1 text-body-secondary">{{ data_get($warehouse, 'address') }}</p>
                        <p class="mb-1 text-body-secondary">{{ data_get($warehouse, 'city') }}, {{ data_get($warehouse, 'country', __('admin.tajikistan')) }}</p>
                        <p class="mb-0 text-body-secondary">{{ data_get($warehouse, 'contact_person') }} · {{ data_get($warehouse, 'contact_number') }}</p>
                    @else
                        <p class="mb-0 text-body-secondary">—</p>
                    @endif
                    @if ($order->shippingMethod)
                        <div class="mt-2 pt-2 border-top small">
                            <strong>{{ __('admin.shipping_method') }}:</strong> {{ $order->shippingMethod->name }} ({{ $order->shippingMethod->code }})
                        </div>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><h5 class="mb-0">{{ __('admin.china_receiver_address') }}</h5></div>
                <div class="card-body">
                    @if ($order->receiver_address)
                        <p class="mb-1 fw-semibold">{{ $order->receiver_address['name'] ?? '—' }} · {{ $order->receiver_address['mobile'] ?? $order->receiver_address['phone'] ?? '' }}</p>
                        <p class="mb-1 text-body-secondary">
                            {{ collect([
                                $order->receiver_address['province'] ?? null,
                                $order->receiver_address['city'] ?? null,
                                $order->receiver_address['area'] ?? null,
                                $order->receiver_address['town'] ?? null,
                            ])->filter()->implode(' ') }}
                        </p>
                        <p class="mb-0 text-body-secondary">{{ $order->receiver_address['address'] ?? '' }}</p>
                    @else
                        <p class="mb-0 text-body-secondary">—</p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{-- Order Refunds (Elim) --}}
    @if ($order->refunds->isNotEmpty())
        <div class="card mb-4">
            <div class="card-header"><h5 class="mb-0">Order Refunds (Elim)</h5></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Refund ID</th>
                            <th>Status</th>
                            <th>Type</th>
                            <th>Reason</th>
                            <th>Return Tracking</th>
                            <th>Created</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($order->refunds as $refund)
                            <tr>
                                <td><code>{{ $refund->elim_refund_id ?: '#'.$refund->id }}</code></td>
                                <td><span class="badge bg-label-info">{{ $refund->status }}</span></td>
                                <td>{{ $refund->refund_type ?: '—' }}</td>
                                <td>{{ $refund->reason ?: '—' }}</td>
                                <td>{{ $refund->return_tracking_number ? trim(($refund->return_carrier_code ?? '').' '.$refund->return_tracking_number) : '—' }}</td>
                                <td>{{ $refund->created_at?->translatedFormat('d M Y H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- Status History Timeline --}}
    @if ($order->statusHistories->isNotEmpty())
        <div class="card mb-4">
            <div class="card-header"><h5 class="mb-0">Order Status History</h5></div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Date</th>
                            <th>Transition</th>
                            <th>Source</th>
                            <th>Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($order->statusHistories->take(10) as $history)
                            <tr>
                                <td class="text-nowrap small">{{ $history->created_at?->translatedFormat('d M Y H:i') }}</td>
                                <td class="small">
                                    <code>{{ $history->from_status ?: 'new' }}</code> → <code>{{ $history->to_status }}</code>
                                </td>
                                <td><span class="badge bg-label-secondary">{{ $history->source }}</span></td>
                                <td class="small text-body-secondary">{{ $history->note ?: '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($order->remark)
        <div class="card mb-4">
            <div class="card-body">
                <strong>{{ __('admin.remark') }}:</strong> {{ $order->remark }}
            </div>
        </div>
    @endif

    @include('livewire.admin.order.partials.cancel-order-card', [
        'order' => $order,
        'canCancelOrder' => $canCancelOrder ?? false,
    ])
</div>
