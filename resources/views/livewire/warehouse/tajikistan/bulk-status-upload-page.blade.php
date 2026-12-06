<div class="container-xxl flex-grow-1 container-p-y">
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <h4 class="mb-1">{{ __('admin.bulk_status_upload') }}</h4>
            <p class="mb-0 text-body-secondary">{{ __('admin.bulk_status_upload_description') }}</p>
        </div>
        <a href="{{ route('tajikistan.orders.index') }}" class="btn btn-label-secondary">
            <i class="icon-base ti tabler-arrow-left me-1"></i> {{ __('admin.back_to_orders') }}
        </a>
    </div>

    @include('livewire.warehouse.partials.bulk-status-upload-workspace')
</div>
