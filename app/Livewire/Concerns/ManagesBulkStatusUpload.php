<?php

namespace App\Livewire\Concerns;

use App\Models\Admin;
use App\Models\BulkStatusUpload;
use App\Models\BulkStatusUploadItem;
use App\Models\OrderStatus;
use App\Services\Warehouse\BulkOrderStatusUploadService;
use App\Services\Warehouse\SpreadsheetOrderCodeReader;
use App\Support\Auth\PanelAuth;
use Illuminate\Validation\ValidationException;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

trait ManagesBulkStatusUpload
{
    use WithFileUploads;
    use WithPagination;

    protected string $paginationTheme = 'bootstrap';

    public string $targetStatusCode = '';

    /** @var mixed */
    public $spreadsheetFile = null;

    public string $selectedColumn = '';

    public bool $hasHeader = true;

    public string $notes = '';

    /** @var array<string, mixed>|null */
    public ?array $previewData = null;

    public string $activeTab = 'ready';

    public ?int $lastUploadId = null;

    public string $historySearch = '';

    abstract protected function bulkUploadPanel(): string;

    abstract protected function uploadDetailRouteName(): string;

    public function mountBulkStatusUpload(BulkOrderStatusUploadService $service): void
    {
        $statuses = $service->allowedTargetStatuses($this->bulkUploadPanel());

        $preferred = match ($this->bulkUploadPanel()) {
            BulkStatusUpload::PANEL_CHINA => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
            BulkStatusUpload::PANEL_TAJIKISTAN => OrderStatus::CODE_ARRIVED_IN_TAJIKISTAN,
            default => OrderStatus::CODE_RECEIVED_AT_CHINA_WAREHOUSE,
        };

        $match = $statuses->firstWhere('code', $preferred) ?? $statuses->first();
        $this->targetStatusCode = $match ? $match->code : '';
    }

    public function updatedSpreadsheetFile(BulkOrderStatusUploadService $service): void
    {
        $this->lastUploadId = null;
        $this->selectedColumn = '';
        $this->hasHeader = true;
        $this->activeTab = 'ready';

        $this->runPreview($service, useOverrides: false);
    }

    public function updatedTargetStatusCode(BulkOrderStatusUploadService $service): void
    {
        if ($this->spreadsheetFile !== null) {
            $this->runPreview($service, useOverrides: true);
        }
    }

    public function updatedSelectedColumn(BulkOrderStatusUploadService $service): void
    {
        if ($this->spreadsheetFile !== null) {
            $this->runPreview($service, useOverrides: true);
        }
    }

    public function updatedHasHeader(BulkOrderStatusUploadService $service): void
    {
        if ($this->spreadsheetFile !== null) {
            $this->runPreview($service, useOverrides: true);
        }
    }

    public function updatingHistorySearch(): void
    {
        $this->resetPage();
    }

    public function previewFile(BulkOrderStatusUploadService $service): void
    {
        $this->runPreview($service, useOverrides: $this->selectedColumn !== '');
    }

    public function applyBulkUpdate(BulkOrderStatusUploadService $service): void
    {
        $this->validate([
            'targetStatusCode' => ['required', 'string', 'max:50'],
            'spreadsheetFile' => ['required', 'file', 'extensions:xlsx,xls,csv,tsv,txt', 'max:10240'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var Admin $admin */
        $admin = PanelAuth::userForComponent($this);

        try {
            $upload = $service->apply(
                $admin,
                $this->bulkUploadPanel(),
                $this->spreadsheetFile->getRealPath(),
                $this->spreadsheetFile->getClientOriginalExtension() ?: 'xlsx',
                $this->spreadsheetFile->getClientOriginalName(),
                $this->targetStatusCode,
                $this->selectedColumn !== '' ? $this->selectedColumn : null,
                $this->hasHeader,
                $this->notes
            );
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $this->lastUploadId = $upload->id;
        $this->previewData = null;
        $this->spreadsheetFile = null;
        $this->selectedColumn = '';
        $this->notes = '';
        $this->resetPage();

        flash()->success(__('admin.bulk_upload_completed_toast', [
            'updated' => $upload->updated_count,
            'status' => $upload->targetOrderStatus?->name ?? $upload->target_status_code,
        ]));
    }

    public function resetUpload(): void
    {
        $this->resetValidation();
        $this->spreadsheetFile = null;
        $this->previewData = null;
        $this->selectedColumn = '';
        $this->hasHeader = true;
        $this->notes = '';
        $this->activeTab = 'ready';
        $this->lastUploadId = null;
    }

    public function downloadTemplate(): StreamedResponse
    {
        $binary = SpreadsheetOrderCodeReader::buildXlsxContent([
            ['Order Code'],
            ['PCL-2026-SAMPLE01'],
            ['ORD0000012345'],
            ['TRK-9823796835672'],
        ]);

        return response()->streamDownload(function () use ($binary): void {
            echo $binary;
        }, 'bulk-status-upload-template.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function exportUploadCsv(int $uploadId, BulkOrderStatusUploadService $service): StreamedResponse
    {
        /** @var Admin $admin */
        $admin = PanelAuth::userForComponent($this);
        $upload = BulkStatusUpload::query()
            ->with(['targetOrderStatus', 'items.order', 'items.fromOrderStatus', 'items.toOrderStatus'])
            ->findOrFail($uploadId);

        $service->ensureUploadAccessible($admin, $upload, $this->bulkUploadPanel());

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

    protected function runPreview(BulkOrderStatusUploadService $service, bool $useOverrides): void
    {
        $this->resetErrorBag();
        $this->previewData = null;

        if ($this->spreadsheetFile === null) {
            return;
        }

        $this->validate([
            'targetStatusCode' => ['required', 'string', 'max:50'],
            'spreadsheetFile' => ['required', 'file', 'extensions:xlsx,xls,csv,tsv,txt', 'max:10240'],
        ]);

        /** @var Admin $admin */
        $admin = PanelAuth::userForComponent($this);

        try {
            $analysis = $service->analyze(
                $admin,
                $this->bulkUploadPanel(),
                $this->spreadsheetFile->getRealPath(),
                $this->spreadsheetFile->getClientOriginalExtension() ?: 'xlsx',
                $this->spreadsheetFile->getClientOriginalName(),
                $this->targetStatusCode,
                $useOverrides && $this->selectedColumn !== '' ? $this->selectedColumn : null,
                $useOverrides ? $this->hasHeader : null,
            );
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $this->selectedColumn = $analysis['file_info']['selected_column'];
        $this->hasHeader = (bool) $analysis['file_info']['has_header'];
        $this->previewData = $this->serializePreviewForView($analysis);
    }

    /**
     * Convert Eloquent models inside preview output into plain arrays for Livewire serialization.
     *
     * @param  array<string, mixed>  $analysis
     * @return array<string, mixed>
     */
    protected function serializePreviewForView(array $analysis): array
    {
        /** @var OrderStatus $status */
        $status = $analysis['target_status'];

        return [
            'target_status_code' => $status->code,
            'target_status_name' => $status->name,
            'target_status_badge' => $status->badgeClass(),
            'file_info' => $analysis['file_info'],
            'summary' => $analysis['summary'],
            'ready' => $analysis['ready'],
            'skipped' => $analysis['skipped'],
            'not_found' => $analysis['not_found'],
            'duplicates' => $analysis['duplicates'],
            'errors' => $analysis['errors'],
        ];
    }

    protected function viewDataForBulkUpload(BulkOrderStatusUploadService $service): array
    {
        $lastUpload = $this->lastUploadId !== null
            ? BulkStatusUpload::query()
                ->with([
                    'admin',
                    'targetOrderStatus',
                    'items' => fn ($q) => $q->with(['order.user', 'fromOrderStatus', 'toOrderStatus'])->orderBy('row_number')->limit(200),
                ])
                ->find($this->lastUploadId)
            : null;

        return [
            'panel' => $this->bulkUploadPanel(),
            'detailRouteName' => $this->uploadDetailRouteName(),
            'statusOptions' => $service->allowedTargetStatuses($this->bulkUploadPanel()),
            'historyUploads' => $service->paginateHistory($this->bulkUploadPanel(), $this->historySearch, 10),
            'lastUpload' => $lastUpload,
        ];
    }
}
