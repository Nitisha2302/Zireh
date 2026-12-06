<?php

namespace App\Livewire\Warehouse\China;

use App\Livewire\Concerns\ManagesBulkStatusUploadDetail;
use App\Models\BulkStatusUpload;
use App\Services\Warehouse\BulkOrderStatusUploadService;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts::china-warehouse', ['title' => 'Bulk Upload Report'])]
class BulkStatusUploadDetailPage extends Component
{
    use ManagesBulkStatusUploadDetail;

    public function mount(BulkStatusUpload $upload, BulkOrderStatusUploadService $service): void
    {
        $this->mountBulkStatusUploadDetail($upload, $service);
    }

    protected function bulkUploadPanel(): string
    {
        return BulkStatusUpload::PANEL_CHINA;
    }

    protected function uploadIndexRouteName(): string
    {
        return 'china.orders.bulk-upload';
    }

    protected function orderDetailRouteName(): string
    {
        return 'china.orders.show';
    }

    public function render()
    {
        return view('livewire.warehouse.china.bulk-status-upload-detail-page', $this->detailViewData())
            ->title(__('admin.bulk_upload_report_title', ['id' => $this->upload->id]));
    }
}
