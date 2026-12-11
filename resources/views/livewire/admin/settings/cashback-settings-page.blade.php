<div class="container-xxl flex-grow-1 container-p-y">
    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card">
                <div class="card-header">
                    <h4 class="mb-1">{{ __('admin.cashback_settings') }}</h4>
                    <p class="mb-0 text-body-secondary">{{ __('admin.cashback_settings_description') }}</p>
                </div>
                <div class="card-body">
                    <form wire:submit="save">
                        <div class="row g-4">
                            <div class="col-12">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="cashback_enabled" wire:model.live="cashback_enabled">
                                    <label class="form-check-label fw-medium" for="cashback_enabled">
                                        {{ __('admin.cashback_enable_label') }}
                                    </label>
                                </div>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label" for="cashback_percentage">{{ __('admin.cashback_percentage_label') }}</label>
                                <div class="input-group">
                                    <input
                                        id="cashback_percentage"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        max="100"
                                        class="form-control @error('cashback_percentage') is-invalid @enderror"
                                        wire:model.live="cashback_percentage"
                                    >
                                    <span class="input-group-text">%</span>
                                </div>
                                @error('cashback_percentage')
                                    <div class="invalid-feedback d-block">{{ $message }}</div>
                                @enderror
                                <small class="text-body-secondary">{{ __('admin.cashback_percentage_hint') }}</small>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label" for="cashback_min_delivery_tjs">{{ __('admin.cashback_min_delivery_label') }}</label>
                                <div class="input-group">
                                    <input
                                        id="cashback_min_delivery_tjs"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        class="form-control @error('cashback_min_delivery_tjs') is-invalid @enderror"
                                        wire:model.live="cashback_min_delivery_tjs"
                                    >
                                    <span class="input-group-text">TJS</span>
                                </div>
                                @error('cashback_min_delivery_tjs')
                                    <div class="invalid-feedback d-block">{{ $message }}</div>
                                @enderror
                                <small class="text-body-secondary">{{ __('admin.cashback_min_delivery_hint') }}</small>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label" for="cashback_max_per_order_tjs">{{ __('admin.cashback_max_per_order_label') }}</label>
                                <div class="input-group">
                                    <input
                                        id="cashback_max_per_order_tjs"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        class="form-control @error('cashback_max_per_order_tjs') is-invalid @enderror"
                                        wire:model.live="cashback_max_per_order_tjs"
                                    >
                                    <span class="input-group-text">TJS</span>
                                </div>
                                @error('cashback_max_per_order_tjs')
                                    <div class="invalid-feedback d-block">{{ $message }}</div>
                                @enderror
                                <small class="text-body-secondary">{{ __('admin.cashback_max_per_order_hint') }}</small>
                            </div>

                            <div class="col-12">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="cashback_apply_on_cash" wire:model.live="cashback_apply_on_cash">
                                    <label class="form-check-label" for="cashback_apply_on_cash">
                                        {{ __('admin.cashback_apply_on_cash_label') }}
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex flex-wrap gap-2 mt-4">
                            <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save">
                                <span wire:loading.remove wire:target="save">
                                    <i class="icon-base ti tabler-device-floppy me-1"></i>{{ __('admin.save_cashback_settings') }}
                                </span>
                                <span wire:loading wire:target="save">
                                    <span class="spinner-border spinner-border-sm me-1"></span>{{ __('admin.saving') }}...
                                </span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-header"><h5 class="mb-0">{{ __('admin.cashback_preview_title') }}</h5></div>
                <div class="card-body">
                    <div class="p-3 rounded bg-body-tertiary mb-3">
                        <div class="text-body-secondary small">{{ __('admin.cashback_example_heading') }}</div>
                        <div class="fs-5 fw-bold mt-1">
                            100.00 TJS → <span class="text-success">+{{ number_format($exampleCashbackTjs, 2) }} TJS</span>
                        </div>
                    </div>
                    <ul class="mb-0 ps-3 text-body-secondary small">
                        <li class="mb-2">{{ __('admin.cashback_info_credit') }}</li>
                        <li class="mb-2">{{ __('admin.cashback_info_once') }}</li>
                        <li>{{ __('admin.cashback_info_toggle') }}</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</div>
