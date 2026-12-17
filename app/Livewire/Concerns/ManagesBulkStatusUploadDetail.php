<?php

namespace App\Livewire\Concerns;

use App\Models\Admin;
use App\Models\BulkStatusUpload;
use App\Models\BulkStatusUploadItem;
use App\Services\Warehouse\BulkOrderStatusUploadService;
use App\Support\Auth\PanelAuth;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

trait ManagesBulkStatusUploadDetail
{
    use WithPagination;

    protected string $paginationTheme = 'bootstrap';

    public BulkStatusUpload $upload;

    public string $outcomeFilter = '';

    public string $search = '';

    abstract protected function bulkUploadPanel(): string;

    abstract protected function uploadIndexRouteName(): string;

    abstract protected function orderDetailRouteName(): string;

    public function mountBulkStatusUploadDetail(BulkStatusUpload $upload, BulkOrderStatusUploadService $service): void
    {
        /** @var Admin $admin */
        $admin = PanelAuth::userForComponent($this);
        $service->ensureUploadAccessible($admin, $upload, $this->bulkUploadPanel());

        $this->upload = $upload->load(['admin', 'targetOrderStatus']);
    }

    public function updatingOutcomeFilter(): void
    {
        $this->resetPage();
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function exportCsv(BulkOrderStatusUploadService $service): StreamedResponse
    {
        /** @var Admin $admin */
        $admin = PanelAuth::userForComponent($this);
        $service->ensureUploadAccessible($admin, $this->upload, $this->bulkUploadPanel());

        $upload = $this->upload->load(['targetOrderStatus', 'items.order', 'items.fromOrderStatus', 'items.toOrderStatus']);
        $filename = sprintf('bulk-status-upload-%d-%s.csv', $upload->id, now()->format('Ymd'));

        return response()->streamDownload(function () use ($upload): void {
            $handle = fopen('php://output', 'wb');
            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, [
                'Row #',
                'Scanned Code',
                'Normalized Code',
                'Outcome',
                'Order ID',
                'Parcel Code',
                'Elim Order ID',
                'Matched By',
                'Previous Status',
                'New Status',
                'Push Sent',
                'Message',
            ]);

            foreach ($upload->items as $item) {
                /** @var BulkStatusUploadItem $item */
                fputcsv($handle, [
                    $item->row_number,
                    $item->raw_code,
                    (string) ($item->normalized_code ?? ''),
                    $item->outcome,
                    $item->customer_order_id ? '#'.$item->customer_order_id : '',
                    (string) ($item->order?->parcel_code ?? ''),
                    (string) ($item->order?->elim_order_id ?? ''),
                    (string) ($item->matched_by ?? ''),
                    (string) ($item->fromOrderStatus?->name ?? $item->from_status ?? ''),
                    (string) ($item->toOrderStatus?->name ?? $item->to_status ?? ''),
                    $item->push_sent ? 'Yes' : 'No',
                    (string) ($item->message ?? ''),
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    protected function detailViewData(): array
    {
        $items = BulkStatusUploadItem::query()
            ->with(['order.user', 'fromOrderStatus', 'toOrderStatus'])
            ->where('bulk_status_upload_id', $this->upload->id)
            ->when($this->outcomeFilter !== '', fn ($q) => $q->where('outcome', $this->outcomeFilter))
            ->when(trim($this->search) !== '', function ($q): void {
                $term = trim($this->search);
                $q->where(function ($inner) use ($term): void {
                    $inner->where('raw_code', 'like', '%'.$term.'%')
                        ->orWhere('normalized_code', 'like', '%'.$term.'%')
                        ->orWhere('message', 'like', '%'.$term.'%')
                        ->orWhereHas('order', function ($oq) use ($term): void {
                            $oq->where('parcel_code', 'like', '%'.$term.'%')
                                ->orWhere('elim_order_id', 'like', '%'.$term.'%')
                                ->orWhere('parcel_tracking_id', 'like', '%'.$term.'%');
                        });
                });
            })
            ->orderBy('row_number')
            ->paginate(25);

        return [
            'items' => $items,
            'backRouteName' => $this->uploadIndexRouteName(),
            'orderDetailRouteName' => $this->orderDetailRouteName(),
        ];
    }
}
