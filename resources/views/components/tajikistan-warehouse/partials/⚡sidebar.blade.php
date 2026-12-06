<?php

use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component {
    public function mount(): void
    {
        $this->assignedWarehouse = Auth::guard('admin')->user()?->warehouse;
    }

    public $assignedWarehouse = null;
};
?>

<div>
    <aside id="layout-menu" class="layout-menu menu-vertical menu">
        <div class="app-brand demo ">
            <x-company-brand :href="route('tajikistan.orders.index')" />
            <a href="javascript:void(0);" class="layout-menu-toggle menu-link text-large ms-auto">
                <i class="icon-base ti menu-toggle-icon d-none d-xl-block"></i>
                <i class="icon-base ti tabler-x d-block d-xl-none"></i>
            </a>
        </div>

        <div class="menu-inner-shadow"></div>

        <ul class="menu-inner py-1">
            <li class="menu-item {{ request()->routeIs('tajikistan.orders.index') || request()->routeIs('tajikistan.orders.show') ? 'active' : '' }}">
                <a href="{{ route('tajikistan.orders.index') }}" class="menu-link">
                    <i class="menu-icon icon-base ti tabler-map-pin"></i>
                    <div>{{ __('admin.tajikistan_warehouse_orders') }}</div>
                </a>
            </li>
            <li class="menu-item {{ request()->routeIs('tajikistan.orders.bulk-upload*') || request()->routeIs('tajikistan.orders.bulk-uploads.*') ? 'active' : '' }}">
                <a href="{{ route('tajikistan.orders.bulk-upload') }}" class="menu-link">
                    <i class="menu-icon icon-base ti tabler-file-spreadsheet"></i>
                    <div>{{ __('admin.bulk_status_upload') }}</div>
                </a>
            </li>
            <li class="menu-item {{ request()->routeIs('tajikistan.shipments.*') ? 'active' : '' }}">
                <a href="{{ route('tajikistan.shipments.index') }}" class="menu-link">
                    <i class="menu-icon icon-base ti tabler-truck-delivery"></i>
                    <div>{{ __('admin.shipments') }}</div>
                </a>
            </li>
            <li class="menu-item {{ request()->routeIs('tajikistan.scanner') ? 'active' : '' }}">
                <a href="{{ route('tajikistan.scanner') }}" class="menu-link">
                    <i class="menu-icon icon-base ti tabler-barcode"></i>
                    <div>{{ __('admin.parcel_barcode_scanner') }}</div>
                </a>
            </li>
            <li class="menu-item {{ request()->routeIs('tajikistan.processing') ? 'active' : '' }}">
                <a href="{{ route('tajikistan.processing') }}" class="menu-link">
                    <i class="menu-icon icon-base ti tabler-scale"></i>
                    <div>{{ __('admin.tajikistan_warehouse_processing') }}</div>
                </a>
            </li>
            <li class="menu-item {{ request()->routeIs('tajikistan.exceptions.*') ? 'active' : '' }}">
                <a href="{{ route('tajikistan.exceptions.index') }}" class="menu-link">
                    <i class="menu-icon icon-base ti tabler-alert-triangle"></i>
                    <div>{{ __('admin.exception_management') }}</div>
                </a>
            </li>
            <li class="menu-item {{ request()->routeIs('tajikistan.pickup.*') ? 'active' : '' }}">
                <a href="{{ route('tajikistan.pickup.index') }}" class="menu-link">
                    <i class="menu-icon icon-base ti tabler-scan"></i>
                    <div>{{ __('admin.pickup_qr_scan') }}</div>
                </a>
            </li>
            <li class="menu-item {{ request()->routeIs('tajikistan.profile') ? 'active' : '' }}">
                <a href="{{ route('tajikistan.profile') }}" class="menu-link">
                    <i class="menu-icon icon-base ti tabler-user"></i>
                    <div>{{ __('admin.my_profile') }}</div>
                </a>
            </li>
        </ul>

        @if ($assignedWarehouse)
            <div class="px-4 py-3 mt-auto border-top">
                <small class="text-body-secondary d-block">{{ __('admin.assigned_warehouse') }}</small>
                <span class="fw-medium">{{ $assignedWarehouse->warehouse_name }}</span>
            </div>
        @endif
    </aside>
</div>
