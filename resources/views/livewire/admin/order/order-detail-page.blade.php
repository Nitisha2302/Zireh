<div class="container-xxl flex-grow-1 container-p-y">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <div>
            <h4 class="mb-1">{{ __('admin.order_number', ['id' => $order->id]) }}</h4>
            <p class="mb-0 text-body-secondary">{{ $order->elim_order_id ?? __('admin.no_elim_order_id') }}</p>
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

    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-header"><h5 class="mb-0">{{ __('admin.customer') }}</h5></div>
                <div class="card-body">
                    <p class="mb-1 fw-medium">{{ $order->user?->name }}</p>
                    <p class="mb-1 text-body-secondary">{{ $order->user?->phone }}</p>
                    <p class="mb-0 text-body-secondary">{{ $order->user?->email }}</p>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-header"><h5 class="mb-0">{{ __('admin.order_status') }}</h5></div>
                <div class="card-body">
                    <p class="mb-2"><strong>{{ __('admin.platforms') }}:</strong> <span class="text-uppercase">{{ $order->platform }}</span></p>
                    <p class="mb-2">
                        <strong>{{ __('admin.status') }}:</strong>
                        <span class="badge bg-label-{{ $order->displayStatusColor() }}">{{ $order->displayStatusLabel() }}</span>
                    </p>
                    @if ($order->resolvedElimStatus())
                        <p class="mb-2">
                            <strong>Elim Status:</strong>
                            <span class="badge bg-label-{{ \App\Models\OrderStatus::elimStatusColor($order->resolvedElimStatus()) }}">
                                {{ \App\Models\OrderStatus::elimStatusLabel($order->resolvedElimStatus()) }}
                            </span>
                            <small class="text-body-secondary">({{ $order->resolvedElimStatus() }})</small>
                        </p>
                    @endif
                    <p class="mb-2"><strong>{{ __('admin.payment') }}:</strong>
                        {{ trans()->has('admin.payment_status_'.$order->payment_status) ? __('admin.payment_status_'.$order->payment_status) : $order->payment_status }}
                        ({{ trans()->has('admin.payment_method_'.$order->payment_method) ? __('admin.payment_method_'.$order->payment_method) : $order->payment_method }})
                    </p>
                    @if ($order->is_demo_order)
                        <p class="mb-2"><span class="badge bg-label-warning">{{ __('admin.demo_order') }}</span></p>
                    @endif
                    <p class="mb-3"><strong>{{ __('admin.created_date') }}:</strong> {{ $order->created_at?->translatedFormat('d M Y H:i') }}</p>

                    <form wire:submit="updateStatus" class="border-top pt-3">
                        <label class="form-label">{{ __('admin.change_order_status') }}</label>
                        <select class="form-select mb-2 @error('statusCode') is-invalid @enderror" wire:model="statusCode">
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
        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-header"><h5 class="mb-0">{{ __('admin.order_totals') }}</h5></div>
                <div class="card-body">
                    <p class="mb-2">
                        <span class="text-body-secondary d-block">{{ __('admin.goods_price') }}</span>
                        <span class="fw-semibold fs-5">¥{{ number_format($profit['goods_cny'], 2) }}</span>
                    </p>
                    <p class="mb-3">
                        <span class="text-body-secondary d-block">{{ __('admin.customer_paid') }}</span>
                        <span class="fw-semibold fs-5">{{ number_format($profit['revenue_tjs'], 2) }} TJS</span>
                    </p>
                    @if ($order->shippingFeeTjs() > 0 || $order->elimServiceFeeTjs() > 0)
                        <p class="mb-1 text-body-secondary">Elim Shipping: {{ number_format($order->shippingFeeTjs(), 2) }} TJS (¥{{ number_format((float) $order->shipping_fee_cny, 2) }})</p>
                        <p class="mb-2 text-body-secondary">Elim Service Fee: {{ number_format($order->elimServiceFeeTjs(), 2) }} TJS (¥{{ number_format((float) $order->elim_service_fee_cny, 2) }})</p>
                    @endif
                    <p class="mb-1 text-body-secondary">{{ __('admin.commission_slab') }}: {{ $profit['commission_range_label'] ?: '—' }}</p>
                    <p class="mb-0 text-body-secondary">{{ __('admin.commission_percent') }}: {{ $profit['commission_percentage'] !== null ? number_format($profit['commission_percentage'], 2).'%' : '—' }}</p>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4 mt-0">
        <div class="col-lg-12">
            <div class="card h-100">
                <div class="card-header"><h5 class="mb-0">{{ __('admin.warehouse') }}</h5></div>
                <div class="card-body">
                    @php $warehouse = $order->warehouse ?? $order->warehouse_snapshot; @endphp
                    @if (is_array($warehouse) || $order->warehouse)
                        <p class="mb-1 fw-medium">{{ data_get($warehouse, 'warehouse_name', '—') }}</p>
                        <p class="mb-1 text-body-secondary">{{ data_get($warehouse, 'address') }}</p>
                        <p class="mb-1 text-body-secondary">{{ data_get($warehouse, 'city') }}, {{ data_get($warehouse, 'country', __('admin.tajikistan')) }}</p>
                        <p class="mb-0 text-body-secondary">{{ data_get($warehouse, 'contact_person') }} · {{ data_get($warehouse, 'contact_number') }}</p>
                    @else
                        <p class="mb-0 text-body-secondary">—</p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    @if ($order->shippingMethod)
        <div class="card mt-4">
            <div class="card-body">
                <strong>{{ __('admin.shipping_method') }}:</strong> {{ $order->shippingMethod->name }} ({{ $order->shippingMethod->code }})
            </div>
        </div>
    @endif

    @if ($order->receiver_address)
        <div class="card mt-4">
            <div class="card-header"><h5 class="mb-0">{{ __('admin.china_receiver_address') }}</h5></div>
            <div class="card-body">
                <p class="mb-1">{{ $order->receiver_address['name'] ?? '' }} · {{ $order->receiver_address['mobile'] ?? '' }}</p>
                <p class="mb-0">{{ $order->receiver_address['address'] ?? '' }}, {{ $order->receiver_address['city'] ?? '' }}</p>
            </div>
        </div>
    @endif

    <div class="card mt-4">
        <div class="card-header"><h5 class="mb-0">{{ __('admin.order_items') }}</h5></div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>{{ __('admin.product') }}</th>
                        <th>{{ __('admin.sku') }}</th>
                        <th>{{ __('admin.qty') }}</th>
                        <th>{{ __('admin.goods_price') }}</th>
                        <th>{{ __('admin.line_subtotal') }}</th>
                        <th>{{ __('admin.customer_paid') }}</th>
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
                            <td>{{ $item->sku_id ?: '—' }}</td>
                            <td>{{ $item->quantity }}</td>
                            <td>¥{{ number_format((float) $item->unit_price, 2) }}</td>
                            <td>¥{{ number_format((float) $item->line_subtotal, 2) }}</td>
                            <td class="fw-semibold">{{ $line ? number_format($line['sell_tjs'], 2).' TJS' : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    @if ($order->elim_order_id && ! $order->is_demo_order && in_array($order->platform, ['taobao', '1688'], true))
        <div class="card mt-4">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="mb-0">China Domestic Logistics (Elim)</h5>
                <div class="d-flex align-items-center gap-2">
                    @if ($order->platform === 'taobao')
                        <input type="text" class="form-control form-control-sm" style="width: 180px;" wire:model="logisticsPackageId" placeholder="Package ID (Taobao)">
                    @endif
                    <button type="button" class="btn btn-sm btn-label-primary" wire:click="fetchElimLogistics" wire:loading.attr="disabled" wire:target="fetchElimLogistics">
                        <i class="icon-base ti tabler-truck me-1"></i> Fetch Logistics
                    </button>
                </div>
            </div>
            @if ($elimLogistics !== null)
                <div class="card-body">
                    <pre class="mb-0 small bg-body-tertiary p-3 rounded" style="max-height: 280px; overflow: auto;">{{ json_encode($elimLogistics, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                </div>
            @endif
        </div>
    @endif

    @if ($order->refunds->isNotEmpty())
        <div class="card mt-4">
            <div class="card-header"><h5 class="mb-0">Order Refunds (Elim)</h5></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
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

    @if ($order->remark)
        <div class="card mt-4">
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
