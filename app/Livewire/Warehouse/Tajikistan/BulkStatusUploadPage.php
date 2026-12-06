<?php

namespace App\Livewire\Warehouse\Tajikistan;

use App\Livewire\Concerns\ManagesBulkStatusUpload;
use App\Models\BulkStatusUpload;
use App\Services\Warehouse\BulkOrderStatusUploadService;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts::tajikistan-warehouse', ['title' => 'Bulk Order Status Upload'])]
class BulkStatusUploadPage extends Component
{
    use ManagesBulkStatusUpload;

    public function mount(BulkOrderStatusUploadService $service): void
    {
        $this->mountBulkStatusUpload($service);
    }

    protected function bulkUploadPanel(): string
    {
        return BulkStatusUpload::PANEL_TAJIKISTAN;
    }

    protected function uploadDetailRouteName(): string
    {
        return 'tajikistan.orders.bulk-uploads.show';
    }

    public function render(BulkOrderStatusUploadService $service)
    {
        return view('livewire.warehouse.tajikistan.bulk-status-upload-page', $this->viewDataForBulkUpload($service))
            ->title(__('admin.bulk_status_upload'));
    }
}
