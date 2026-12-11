<div class="container-xxl flex-grow-1 container-p-y">
    @php
        $isPositiveProfit = $profit['profit_tjs'] >= 0;
        $walletTx = $order->walletTransaction;
        $refundTx = $order->cancellationRefundTransaction;
        $totalItemsCount = $order->items->count();
        $totalPiecesCount = (int) $order->items->sum('quantity');
        $marketplaceTotalCny = round($profit['goods_cny'] + $profit['shipping_fee_cny'], 2);
    @endphp

    {{-- 1. Top Order Overview & Metadata Card (Elim Portal Style) --}}
    @if ($cargoTracking)
        @php
            $ctPercent = (int) ($cargoTracking['progress_percent'] ?? 0);
            $ctMoving = (bool) ($cargoTracking['is_moving'] ?? false);
            $ctStage = (string) ($cargoTracking['tracking_stage'] ?? 'at_china_warehouse');
        @endphp
        <div class="card mb-4">
            <div class="card-body py-3">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                    <div class="d-flex align-items-center gap-2">
                        <span class="fw-semibold"><i class="icon-base ti tabler-truck me-1"></i> {{ __('admin.cargo_transit_progress') }}</span>
                        <span class="badge {{ \App\Models\Shipment::stageBadgeClass($ctStage) }}">{{ $cargoTracking['stage_label'] }} ({{ $ctPercent }}%)</span>
                        @if ($order->shipment)
                            <a href="{{ route('admin.shipments.show', $order->shipment) }}" class="badge bg-label-secondary text-decoration-none">
                                {{ $order->shipment->shipment_code }}
                            </a>
                        @endif
                    </div>
                    <div class="small text-body-secondary">
                        @if ($cargoTracking['estimated_arrival_at'])
                            {{ __('admin.cargo_estimated_arrival') }}: <strong>{{ \Carbon\Carbon::parse($cargoTracking['estimated_arrival_at'])->translatedFormat('d M Y') }}</strong>
                        @elseif ($ctStage === \App\Models\Shipment::STAGE_ARRIVED_AT_BORDER)
                            <span class="text-warning">{{ __('admin.cargo_waiting_at_border') }}</span>
                        @endif
                    </div>
                </div>
                <div class="position-relative pt-4 pb-1 px-2">
                    <div class="progress" style="height: 7px;">
                        <div class="progress-bar {{ $ctMoving ? 'progress-bar-striped progress-bar-animated' : '' }} {{ $ctPercent >= 100 ? 'bg-success' : 'bg-primary' }}" style="width: {{ $ctPercent }}%;"></div>
                    </div>
                    <div class="position-absolute top-0 translate-middle-x" style="left: calc({{ $ctPercent }}% * 0.94 + 3%);">
                        <span class="badge rounded-pill {{ $ctPercent >= 100 ? 'bg-success' : 'bg-primary' }} px-2 py-1">
                            <i class="icon-base ti tabler-truck-delivery"></i>
                        </span>
                    </div>
                </div>
                <div class="row mt-1 small">
                    @foreach ($cargoTracking['checkpoints'] as $cp)
                        <div class="col-4 {{ $loop->first ? 'text-start' : ($loop->last ? 'text-end' : 'text-center') }} {{ $cp['reached'] ? 'text-primary fw-medium' : 'text-body-secondary' }}">
                            {{ __('admin.cargo_checkpoint_'.$cp['key']) }}
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @endif

    <div class="card mb-4">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-3">
                <div>
                    <div class="d-flex align-items-center flex-wrap gap-2 mb-2">
                        <h4 class="mb-0 fw-bold font-monospace">
                            {{ $order->elim_order_id ?: __('admin.order_number', ['id' => $order->id]) }}
                        </h4>
                        @if ($order->elim_order_id)
                            <button
                                type="button"
                                class="btn btn-xs btn-icon btn-text-secondary"
                                title="Copy Elim Order ID"
                                onclick="navigator.clipboard?.writeText('{{ $order->elim_order_id }}')"
                            >
                                <i class="icon-base ti tabler-copy"></i>
                            </button>
                        @endif
                        <span class="badge bg-label-secondary">#{{ $order->id }}</span>
                        @if ($order->parcel_code)
                            <span class="badge bg-label-secondary font-monospace">{{ $order->parcel_code }}</span>
                        @endif
                    </div>
                    <div class="d-flex align-items-center flex-wrap gap-2">
                        <span class="badge bg-label-dark text-uppercase">{{ $order->platform }}</span>
                        <span class="badge bg-label-{{ $order->displayStatusColor() }}">{{ $order->displayStatusLabel() }}</span>
                        @if ($elimSummary['elim_status'] && ! $order->isPreChinaWarehouse())
                            <span class="badge bg-label-{{ \App\Models\OrderStatus::elimStatusColor($elimSummary['elim_status']) }}">
                                Elim: {{ \App\Models\OrderStatus::elimStatusLabel($elimSummary['elim_status']) }}
                            </span>
                        @endif
                        <span class="badge bg-label-{{ in_array($order->payment_status, ['paid', 'approved'], true) ? 'success' : 'warning' }}">
                            {{ trans()->has('admin.payment_status_'.$order->payment_status) ? __('admin.payment_status_'.$order->payment_status) : $order->payment_status }}
                        </span>
                        @if ($order->is_demo_order)
                            <span class="badge bg-label-warning">{{ __('admin.demo_order') }}</span>
                        @endif
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    @if ($order->elim_order_id && ! $order->is_demo_order && in_array($order->platform, ['taobao', '1688'], true))
                        <button type="button" class="btn btn-sm btn-label-primary" wire:click="syncElimOrder" wire:loading.attr="disabled" wire:target="syncElimOrder,refreshElimOrder">
                            <i class="icon-base ti tabler-refresh me-1"></i> {{ __('admin.sync_from_elim') }}
                        </button>
                        <button type="button" class="btn btn-sm btn-label-secondary" wire:click="refreshElimOrder" wire:loading.attr="disabled" wire:target="syncElimOrder,refreshElimOrder">
                            <i class="icon-base ti tabler-cloud-download me-1"></i> Refresh
                        </button>
                    @endif
                    <a href="{{ route('admin.orders.index') }}" class="btn btn-sm btn-label-secondary">
                        <i class="icon-base ti tabler-arrow-left me-1"></i> {{ __('admin.back_to_orders') }}
                    </a>
                </div>
            </div>

            {{-- Structured 2-Column Metadata Grid --}}
            <div class="table-responsive">
                <table class="table table-bordered table-sm mb-0 small">
                    <tbody>
                        <tr>
                            <th class="bg-body-tertiary text-body-secondary fw-medium" style="width: 18%;">Platform Order ID</th>
                            <td class="font-monospace" style="width: 32%;">{{ $elimSummary['platform_order_id'] ?: '—' }}</td>
                            <th class="bg-body-tertiary text-body-secondary fw-medium" style="width: 18%;">Created At</th>
                            <td style="width: 32%;">{{ $elimSummary['created_at'] ?: ($order->created_at?->format('Y-m-d H:i:s') ?? '—') }}</td>
                        </tr>
                        <tr>
                            <th class="bg-body-tertiary text-body-secondary fw-medium">Paid at</th>
                            <td>{{ $elimSummary['paid_at'] ?: ($order->paid_at?->format('Y-m-d H:i:s') ?? '—') }}</td>
                            <th class="bg-body-tertiary text-body-secondary fw-medium">Updated At</th>
                            <td>{{ $elimSummary['updated_at'] ?: ($order->updated_at?->format('Y-m-d H:i:s') ?? '—') }}</td>
                        </tr>
                        <tr>
                            <th class="bg-body-tertiary text-body-secondary fw-medium">Delivered at</th>
                            <td>{{ $elimSummary['delivered_at'] ?: '—' }}</td>
                            <th class="bg-body-tertiary text-body-secondary fw-medium">Payment window</th>
                            <td>{{ $elimSummary['payment_window'] ?: '—' }}</td>
                        </tr>
                        <tr>
                            <th class="bg-body-tertiary text-body-secondary fw-medium">Alipay trade no.</th>
                            <td class="font-monospace">{{ $elimSummary['alipay_trade_no'] ?: '—' }}</td>
                            <th class="bg-body-tertiary text-body-secondary fw-medium">Customer</th>
                            <td>
                                <span class="fw-medium">{{ $order->user?->name ?: '—' }}</span>
                                @if ($order->user?->phone)
                                    <span class="text-body-secondary ms-1">({{ $order->user->phone }})</span>
                                @endif
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- 2. Items Card (with Product Images, Per-Item Profit & Marketplace Order Total) --}}
    <div class="card mb-4">
        <div class="card-header py-3 border-bottom d-flex justify-content-between align-items-center">
            <h5 class="mb-0 fw-semibold">Items</h5>
            <span class="small text-body-secondary">{{ $totalItemsCount }} items · {{ $totalPiecesCount }} pcs</span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light small">
                    <tr>
                        <th style="width: 44px;">#</th>
                        <th>Product</th>
                        <th class="text-end">Price</th>
                        <th class="text-center">Qty</th>
                        <th class="text-end">Subtotal</th>
                        <th class="text-end">Elim Cost (TJS)</th>
                        <th class="text-end">User Paid (TJS)</th>
                        <th class="text-end">Profit</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($order->items as $item)
                        @php
                            $line = $profit['items'][$item->id] ?? null;
                            $imageUrl = $item->resolvedImageUrl($order);
                            $title = $item->resolvedTitle();
                        @endphp
                        <tr>
                            <td class="text-body-secondary small">{{ $loop->iteration }}</td>
                            <td style="min-width: 280px;">
                                <div class="d-flex align-items-center gap-3">
                                    @if ($imageUrl)
                                        <a href="{{ $imageUrl }}" target="_blank" rel="noopener noreferrer" class="flex-shrink-0">
                                            <img
                                                src="{{ $imageUrl }}"
                                                alt="{{ $title }}"
                                                referrerpolicy="no-referrer"
                                                loading="lazy"
                                                class="rounded border"
                                                width="52"
                                                height="52"
                                                style="object-fit: cover;"
                                            >
                                        </a>
                                    @else
                                        <div class="rounded border bg-body-tertiary d-flex align-items-center justify-content-center flex-shrink-0 text-body-secondary" style="width: 52px; height: 52px;">
                                            <i class="icon-base ti tabler-photo-off"></i>
                                        </div>
                                    @endif
                                    <div class="min-w-0">
                                        <div class="fw-medium">{{ $title }}</div>
                                        <div class="small text-body-secondary font-monospace">
                                            ID: {{ $item->product_id }}
                                            @if ($item->sku_id)
                                                · SKU: {{ $item->sku_id }}
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            </td>
                            <td class="text-end text-nowrap">CN¥{{ number_format((float) $item->unit_price, 2) }}</td>
                            <td class="text-center">{{ $item->quantity }}</td>
                            <td class="text-end fw-semibold text-nowrap">CN¥{{ number_format((float) $item->line_subtotal, 2) }}</td>
                            <td class="text-end text-nowrap">{{ $line ? number_format($line['cost_tjs'], 2).' TJS' : '—' }}</td>
                            <td class="text-end fw-semibold text-nowrap">{{ $line ? number_format($line['sell_tjs'], 2).' TJS' : '—' }}</td>
                            <td class="text-end fw-semibold text-nowrap text-{{ ($line['profit_tjs'] ?? 0) >= 0 ? 'success' : 'danger' }}">
                                @if ($line)
                                    {{ $line['profit_tjs'] >= 0 ? '+' : '' }}{{ number_format($line['profit_tjs'], 2) }} TJS
                                @else
                                    —
                                @endif
                            </td>
                            <td>
                                <span class="badge bg-label-{{ $order->displayStatusColor() }}">{{ $order->displayStatusLabel() }}</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="card-body border-top">
            <div class="row justify-content-end">
                <div class="col-md-5 col-lg-4 small">
                    <div class="d-flex justify-content-between py-1">
                        <span class="text-body-secondary">Items</span>
                        <span>{{ $totalItemsCount }} items · {{ $totalPiecesCount }} pcs</span>
                    </div>
                    <div class="d-flex justify-content-between py-1">
                        <span class="text-body-secondary">Goods Amount</span>
                        <span>CN¥{{ number_format($profit['goods_cny'], 2) }}</span>
                    </div>
                    <div class="d-flex justify-content-between py-1">
                        <span class="text-body-secondary">Shipping Fee</span>
                        <span>+CN¥{{ number_format($profit['shipping_fee_cny'], 2) }}</span>
                    </div>
                    <div class="d-flex justify-content-between pt-2 mt-1 border-top fw-bold fs-6">
                        <span>Marketplace order total</span>
                        <span>CN¥{{ number_format($marketplaceTotalCny, 2) }}</span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- 3. Payment to Elim + Deducted from User Wallet & Net Profit Card --}}
    <div class="card mb-4">
        <div class="card-header py-3 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
            <h5 class="mb-0 fw-semibold">Payment to Elim &amp; Profit Summary</h5>
            <span class="badge bg-label-secondary">Exchange Rate: 1 CNY = {{ number_format($profit['rate'], 4) }} TJS</span>
        </div>
        <div class="card-body">
            <div class="row g-4">
                {{-- Left: Customer Wallet Deduction & Net Profit --}}
                <div class="col-lg-6 border-end-lg">
                    <h6 class="text-body-secondary text-uppercase small fw-semibold mb-3">Deducted from User Wallet &amp; Profit</h6>
                    <div class="small">
                        <div class="d-flex justify-content-between py-1">
                            <span class="text-body-secondary">Items Subtotal (User)</span>
                            <span>{{ number_format($profit['user_items_tjs'], 2) }} TJS</span>
                        </div>
                        <div class="d-flex justify-content-between py-1">
                            <span class="text-body-secondary">Elim Shipping (User)</span>
                            <span>+{{ number_format($profit['user_shipping_tjs'], 2) }} TJS</span>
                        </div>
                        <div class="d-flex justify-content-between py-1">
                            <span class="text-body-secondary">Elim Service Fee (User)</span>
                            <span>+{{ number_format($profit['user_service_fee_tjs'], 2) }} TJS</span>
                        </div>
                        <div class="d-flex justify-content-between pt-2 mt-1 border-top fw-bold fs-6">
                            <span>Deducted from User</span>
                            <span class="text-primary">{{ number_format($profit['revenue_tjs'], 2) }} TJS</span>
                        </div>
                        <div class="d-flex justify-content-between pt-2 mt-2 border-top fw-bold fs-6">
                            <span>Net Profit</span>
                            <span class="text-{{ $isPositiveProfit ? 'success' : 'danger' }}">
                                {{ $isPositiveProfit ? '+' : '' }}{{ number_format($profit['profit_tjs'], 2) }} TJS
                                <span class="badge bg-label-{{ $isPositiveProfit ? 'success' : 'danger' }} ms-1">{{ number_format($profit['margin_percent'], 2) }}%</span>
                            </span>
                        </div>
                    </div>

                    <div class="mt-3 p-2 rounded bg-body-tertiary small">
                        @if ($walletTx)
                            <div>
                                <strong>Wallet Tx #{{ $walletTx->id }}:</strong>
                                -{{ number_format((float) $walletTx->amount, 2) }} {{ $walletTx->currency }}
                                ({{ number_format((float) $walletTx->balance_before, 2) }} → <strong>{{ number_format((float) $walletTx->balance_after, 2) }} {{ $walletTx->currency }}</strong>)
                            </div>
                            @if ($walletTx->description)
                                <div class="text-body-secondary mt-1">{{ $walletTx->description }}</div>
                            @endif
                        @else
                            <div class="text-body-secondary">Payment method: {{ $order->payment_method ?: '—' }} (no wallet debit recorded yet)</div>
                        @endif
                        @if ($profit['commission_range_label'])
                            <div class="text-body-secondary mt-1">
                                {{ __('admin.commission_slab') }}: {{ $profit['commission_range_label'] }} ({{ number_format((float) $profit['commission_percentage'], 2) }}%)
                            </div>
                        @endif
                        @if ($refundTx)
                            <div class="text-success fw-semibold mt-1">
                                Refunded to User Wallet: +{{ number_format((float) $refundTx->amount, 2) }} {{ $refundTx->currency }} (Tx #{{ $refundTx->id }})
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Right: Payment to Elim (exact Elim Portal style) --}}
                <div class="col-lg-6">
                    <h6 class="text-body-secondary text-uppercase small fw-semibold mb-3">Payment to Elim (Our Cost)</h6>
                    <div class="small">
                        <div class="d-flex justify-content-between py-1">
                            <span class="text-body-secondary">Goods</span>
                            <span>CN¥{{ number_format($profit['goods_cny'], 2) }} <span class="text-body-secondary">({{ number_format($profit['goods_cost_tjs'], 2) }} TJS)</span></span>
                        </div>
                        <div class="d-flex justify-content-between py-1">
                            <span class="text-body-secondary">Shipping</span>
                            <span>+CN¥{{ number_format($profit['shipping_fee_cny'], 2) }} <span class="text-body-secondary">({{ number_format($profit['shipping_fee_tjs'], 2) }} TJS)</span></span>
                        </div>
                        <div class="d-flex justify-content-between py-1">
                            <span class="text-body-secondary">Service fee</span>
                            <span>+CN¥{{ number_format($profit['service_fee_cny'], 2) }} <span class="text-body-secondary">({{ number_format($profit['service_fee_tjs'], 2) }} TJS)</span></span>
                        </div>
                        <div class="d-flex justify-content-between pt-2 mt-1 border-top fw-bold fs-6">
                            <span>Deducted by Elim (Charged to wallet)</span>
                            <span class="text-warning">CN¥{{ number_format($profit['elim_total_cny'], 2) }}</span>
                        </div>
                        <div class="d-flex justify-content-between py-1 text-body-secondary">
                            <span>Elim Cost in TJS</span>
                            <span class="fw-semibold">{{ number_format($profit['elim_total_tjs'], 2) }} TJS</span>
                        </div>
                        <div class="d-flex justify-content-between py-1 text-body-secondary">
                            <span>Charged at</span>
                            <span>{{ $elimSummary['paid_at'] ?: ($order->paid_at?->format('Y-m-d H:i:s') ?? '—') }}</span>
                        </div>
                        <div class="text-body-secondary mt-2 pt-2 border-top" style="font-size: 0.78rem;">
                            Total = goods + shipping + service fee.
                            @if ($elimSummary['elim_total_cny'] !== null && abs($elimSummary['elim_total_cny'] - $profit['elim_total_cny']) > 0.01)
                                Elim API reported total: CN¥{{ number_format($elimSummary['elim_total_cny'], 2) }}.
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- 4. 3-Column Seller / Receiver / Shipping Address Card (Elim Portal Style) --}}
    <div class="card mb-4">
        <div class="card-body">
            <div class="row g-4 small">
                <div class="col-md-4">
                    <h6 class="fw-semibold mb-3">Seller</h6>
                    <dl class="row mb-0">
                        <dt class="col-4 text-body-secondary fw-normal">Name</dt>
                        <dd class="col-8 mb-1">{{ $elimSummary['seller']['name'] ?: '—' }}</dd>
                        <dt class="col-4 text-body-secondary fw-normal">Company</dt>
                        <dd class="col-8 mb-1">{{ $elimSummary['seller']['company'] ?: '—' }}</dd>
                        <dt class="col-4 text-body-secondary fw-normal">Mobile</dt>
                        <dd class="col-8 mb-1">{{ $elimSummary['seller']['mobile'] ?: '—' }}</dd>
                        <dt class="col-4 text-body-secondary fw-normal">Phone</dt>
                        <dd class="col-8 mb-1">{{ $elimSummary['seller']['phone'] ?: '—' }}</dd>
                        <dt class="col-4 text-body-secondary fw-normal">Chat</dt>
                        <dd class="col-8 mb-1">{{ $elimSummary['seller']['chat'] ?: '—' }}</dd>
                        <dt class="col-4 text-body-secondary fw-normal">Seller ID</dt>
                        <dd class="col-8 mb-0 font-monospace">{{ $elimSummary['seller']['seller_id'] ?: '—' }}</dd>
                    </dl>
                </div>

                <div class="col-md-4">
                    <h6 class="fw-semibold mb-3">Receiver (China WH)</h6>
                    <dl class="row mb-0">
                        <dt class="col-4 text-body-secondary fw-normal">Name</dt>
                        <dd class="col-8 mb-1">{{ $elimSummary['receiver']['name'] ?: '—' }}</dd>
                        <dt class="col-4 text-body-secondary fw-normal">Mobile</dt>
                        <dd class="col-8 mb-1">{{ $elimSummary['receiver']['mobile'] ?: '—' }}</dd>
                        <dt class="col-4 text-body-secondary fw-normal">Address</dt>
                        <dd class="col-8 mb-0">{{ $elimSummary['receiver']['address'] ?: '—' }}</dd>
                    </dl>
                </div>

                <div class="col-md-4">
                    <h6 class="fw-semibold mb-3">Shipping &amp; Pickup Warehouse</h6>
                    @php $warehouse = $order->warehouse ?? $order->warehouse_snapshot; @endphp
                    <dl class="row mb-0">
                        <dt class="col-4 text-body-secondary fw-normal">Contact</dt>
                        <dd class="col-8 mb-1">{{ $elimSummary['shipping_address']['contact'] ?: '—' }}</dd>
                        <dt class="col-4 text-body-secondary fw-normal">Postal code</dt>
                        <dd class="col-8 mb-1">{{ $elimSummary['shipping_address']['postal_code'] ?: '—' }}</dd>
                        <dt class="col-4 text-body-secondary fw-normal">Pickup WH</dt>
                        <dd class="col-8 mb-1 fw-medium">{{ data_get($warehouse, 'warehouse_name', '—') }}</dd>
                        <dt class="col-4 text-body-secondary fw-normal">WH Address</dt>
                        <dd class="col-8 mb-1">{{ data_get($warehouse, 'address') ? data_get($warehouse, 'address').', '.data_get($warehouse, 'city') : '—' }}</dd>
                        <dt class="col-4 text-body-secondary fw-normal">Method</dt>
                        <dd class="col-8 mb-1">{{ $order->shippingMethod ? $order->shippingMethod->name.' ('.$order->shippingMethod->code.')' : '—' }}</dd>
                        @if ($order->pickup_shipping_fee_tjs !== null)
                            <dt class="col-4 text-body-secondary fw-normal">Delivery Fee</dt>
                            <dd class="col-8 mb-1">{{ number_format((float) $order->pickup_shipping_fee_tjs, 2) }} TJS ({{ $order->pickup_payment_status ?? 'pending' }})</dd>
                        @endif
                        @if ($order->hasReceivedCashback())
                            <dt class="col-4 text-body-secondary fw-normal">{{ __('admin.delivery_cashback') }}</dt>
                            <dd class="col-8 mb-0 text-success fw-semibold">+{{ number_format((float) $order->cashback_amount_tjs, 2) }} TJS ({{ number_format((float) $order->cashback_percentage, 2) }}%)</dd>
                        @endif
                    </dl>
                </div>
            </div>
        </div>
    </div>

    {{-- 5. Tracking Card (Clean Elim Tracking Timeline) --}}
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
                                    <span class="small text-body-secondary">Tracking no.: <span class="text-body fw-medium font-monospace">{{ $pkg['tracking_number'] }}</span></span>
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

    {{-- 6. Cargo Status Control & Order Refunds --}}
    <div class="row g-4 mb-4">
        <div class="col-lg-5">
            <div class="card h-100">
                <div class="card-header py-3 border-bottom"><h5 class="mb-0 fw-semibold">{{ __('admin.change_order_status') }}</h5></div>
                <div class="card-body">
                    <form wire:submit="updateStatus">
                        <label class="form-label small text-body-secondary">Cargo Workflow Status</label>
                        <select class="form-select mb-3 @error('statusCode') is-invalid @enderror" wire:model="statusCode">
                            @foreach ($statusOptions as $status)
                                <option value="{{ $status->code }}">{{ $status->name }}</option>
                            @endforeach
                        </select>
                        @error('statusCode') <div class="invalid-feedback d-block mb-2">{{ $message }}</div> @enderror
                        <button type="submit" class="btn btn-sm btn-primary" wire:loading.attr="disabled">
                            <span wire:loading.remove wire:target="updateStatus">{{ __('admin.update_order_status') }}</span>
                            <span wire:loading wire:target="updateStatus">{{ __('admin.saving') }}...</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="card h-100">
                <div class="card-header py-3 border-bottom"><h5 class="mb-0 fw-semibold">Order Refunds (Elim)</h5></div>
                @if ($order->refunds->isNotEmpty())
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light small">
                                <tr>
                                    <th>Refund ID</th>
                                    <th>Status</th>
                                    <th>Type</th>
                                    <th>Reason</th>
                                    <th>Return Tracking</th>
                                </tr>
                            </thead>
                            <tbody class="small">
                                @foreach ($order->refunds as $refund)
                                    <tr>
                                        <td><code>{{ $refund->elim_refund_id ?: '#'.$refund->id }}</code></td>
                                        <td><span class="badge bg-label-info">{{ $refund->status }}</span></td>
                                        <td>{{ $refund->refund_type ?: '—' }}</td>
                                        <td>{{ $refund->reason ?: '—' }}</td>
                                        <td>{{ $refund->return_tracking_number ? trim(($refund->return_carrier_code ?? '').' '.$refund->return_tracking_number) : '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="card-body small text-body-secondary">No refund requests for this order.</div>
                @endif
            </div>
        </div>
    </div>

    {{-- Status History Timeline --}}
    @if ($order->statusHistories->isNotEmpty())
        <div class="card mb-4">
            <div class="card-header py-3 border-bottom"><h5 class="mb-0 fw-semibold">Order Status History</h5></div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light small">
                        <tr>
                            <th>Date</th>
                            <th>Transition</th>
                            <th>Source</th>
                            <th>Note</th>
                        </tr>
                    </thead>
                    <tbody class="small">
                        @foreach ($order->statusHistories->take(10) as $history)
                            <tr>
                                <td class="text-nowrap">{{ $history->created_at?->translatedFormat('d M Y H:i') }}</td>
                                <td><code>{{ $history->from_status ?: 'new' }}</code> → <code>{{ $history->to_status }}</code></td>
                                <td><span class="badge bg-label-secondary">{{ $history->source }}</span></td>
                                <td class="text-body-secondary">{{ $history->note ?: '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if ($order->remark)
        <div class="card mb-4">
            <div class="card-body small">
                <strong>{{ __('admin.remark') }}:</strong> {{ $order->remark }}
            </div>
        </div>
    @endif

    @include('livewire.admin.order.partials.cancel-order-card', [
        'order' => $order,
        'canCancelOrder' => $canCancelOrder ?? false,
    ])
</div>
