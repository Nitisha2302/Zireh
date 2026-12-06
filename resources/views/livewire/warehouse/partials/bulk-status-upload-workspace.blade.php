<div>
    {{-- Step 1: Select Status & Upload Excel --}}
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h5 class="mb-1">
                    <i class="icon-base ti tabler-file-spreadsheet me-1"></i>
                    {{ __('admin.bulk_upload_step_1_title') }}
                </h5>
                <small class="text-body-secondary">{{ __('admin.bulk_upload_step_1_hint') }}</small>
            </div>
            <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="downloadTemplate">
                <i class="icon-base ti tabler-download me-1"></i> {{ __('admin.bulk_upload_download_template') }}
            </button>
        </div>

        <div class="card-body">
            @if ($errors->any())
                <div class="alert alert-danger mb-3">
                    <ul class="mb-0 ps-3">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label fw-semibold" for="bulk-target-status">
                        1. {{ __('admin.select_order_status') }} <span class="text-danger">*</span>
                    </label>
                    <select id="bulk-target-status" class="form-select @error('targetStatusCode') is-invalid @enderror" wire:model.live="targetStatusCode">
                        @foreach ($statusOptions as $status)
                            <option value="{{ $status->code }}">{{ $status->name }}</option>
                        @endforeach
                    </select>
                    @error('targetStatusCode') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-5">
                    <label class="form-label fw-semibold" for="bulk-spreadsheet-file">
                        2. {{ __('admin.upload_excel_file') }} <span class="text-danger">*</span>
                    </label>
                    <input
                        id="bulk-spreadsheet-file"
                        type="file"
                        accept=".xlsx,.xls,.csv,.tsv,.txt"
                        class="form-control @error('spreadsheetFile') is-invalid @enderror"
                        wire:model="spreadsheetFile"
                    >
                    <div class="form-text">{{ __('admin.bulk_upload_file_formats_hint') }}</div>
                    <div wire:loading wire:target="spreadsheetFile" class="text-primary small mt-1">
                        <span class="spinner-border spinner-border-sm me-1"></span> {{ __('admin.bulk_upload_reading_file') }}
                    </div>
                    @error('spreadsheetFile') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-3">
                    <label class="form-label fw-semibold" for="bulk-upload-notes">
                        3. {{ __('admin.notes') }} <span class="text-body-secondary fw-normal">({{ __('admin.optional') }})</span>
                    </label>
                    <input
                        id="bulk-upload-notes"
                        type="text"
                        class="form-control @error('notes') is-invalid @enderror"
                        wire:model="notes"
                        maxlength="500"
                        placeholder="{{ __('admin.bulk_upload_notes_placeholder') }}"
                    >
                    @error('notes') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                </div>
            </div>
        </div>
    </div>

    {{-- Step 2: Preview & Confirm Before Applying --}}
    @if ($previewData)
        @php
            $summary = $previewData['summary'];
            $fileInfo = $previewData['file_info'];
        @endphp
        <div class="card mb-4 border-primary">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <h5 class="mb-1">
                        <i class="icon-base ti tabler-eye-check me-1"></i>
                        {{ __('admin.bulk_upload_preview_title') }}: <code>{{ $fileInfo['filename'] }}</code>
                    </h5>
                    <div class="d-flex align-items-center gap-2 flex-wrap small text-body-secondary">
                        <span>{{ __('admin.target_status') }}:</span>
                        <span class="badge {{ $previewData['target_status_badge'] }}">{{ $previewData['target_status_name'] }}</span>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <button type="button" class="btn btn-label-secondary" wire:click="resetUpload">
                        {{ __('admin.cancel') }}
                    </button>
                    <button
                        type="button"
                        class="btn btn-primary"
                        wire:click="applyBulkUpdate"
                        wire:loading.attr="disabled"
                        wire:target="applyBulkUpdate"
                        @disabled($summary['ready_to_update_count'] === 0)
                    >
                        <span wire:loading.remove wire:target="applyBulkUpdate">
                            <i class="icon-base ti tabler-check me-1"></i>
                            {{ __('admin.bulk_upload_apply_button', ['count' => $summary['ready_to_update_count']]) }}
                        </span>
                        <span wire:loading wire:target="applyBulkUpdate">
                            <span class="spinner-border spinner-border-sm me-1"></span>
                            {{ __('admin.bulk_upload_applying') }}
                        </span>
                    </button>
                </div>
            </div>

            {{-- Column & Header Auto-Detection Controls --}}
            <div class="card-body border-top border-bottom bg-lighter py-3">
                <div class="row align-items-center g-3">
                    <div class="col-md-5">
                        <label class="form-label small fw-semibold mb-1" for="detected-column-select">
                            {{ __('admin.bulk_upload_order_code_column') }}
                        </label>
                        <select id="detected-column-select" class="form-select form-select-sm" wire:model.live="selectedColumn">
                            @foreach ($fileInfo['columns'] as $colKey => $colLabel)
                                <option value="{{ $colKey }}">{{ $colLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <div class="form-check mt-3">
                            <input
                                id="bulk-has-header"
                                type="checkbox"
                                class="form-check-input"
                                wire:model.live="hasHeader"
                            >
                            <label class="form-check-label small" for="bulk-has-header">
                                {{ __('admin.bulk_upload_first_row_is_header') }}
                            </label>
                        </div>
                    </div>
                    <div class="col-md-3 text-md-end">
                        <button type="button" class="btn btn-sm btn-outline-primary" wire:click="previewFile">
                            <i class="icon-base ti tabler-refresh me-1"></i> {{ __('admin.refresh') }}
                        </button>
                    </div>
                </div>
            </div>

            {{-- KPI Summary Tiles --}}
            <div class="card-body pb-3">
                <div class="row g-3 mb-3">
                    <div class="col-6 col-md-2">
                        <div class="border rounded p-2 text-center">
                            <div class="small text-body-secondary">{{ __('admin.bulk_upload_total_codes') }}</div>
                            <div class="fs-5 fw-bold">{{ $summary['total_codes_found'] }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-2">
                        <div class="border rounded p-2 text-center">
                            <div class="small text-body-secondary">{{ __('admin.bulk_upload_matched') }}</div>
                            <div class="fs-5 fw-bold text-primary">{{ $summary['matched_count'] }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-2">
                        <div class="border rounded p-2 text-center border-success">
                            <div class="small text-body-secondary">{{ __('admin.bulk_upload_ready_to_update') }}</div>
                            <div class="fs-5 fw-bold text-success">{{ $summary['ready_to_update_count'] }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-2">
                        <div class="border rounded p-2 text-center">
                            <div class="small text-body-secondary">{{ __('admin.bulk_upload_not_found') }}</div>
                            <div class="fs-5 fw-bold text-secondary">{{ $summary['not_found_count'] }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-2">
                        <div class="border rounded p-2 text-center">
                            <div class="small text-body-secondary">{{ __('admin.bulk_upload_duplicates') }}</div>
                            <div class="fs-5 fw-bold text-warning">{{ $summary['duplicate_count'] }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-2">
                        <div class="border rounded p-2 text-center">
                            <div class="small text-body-secondary">{{ __('admin.bulk_upload_errors_skipped') }}</div>
                            <div class="fs-5 fw-bold text-danger">{{ $summary['error_count'] + $summary['already_at_status_count'] }}</div>
                        </div>
                    </div>
                </div>

                @if ($summary['ready_to_update_count'] === 0)
                    <div class="alert alert-warning mb-3">
                        {{ __('admin.bulk_upload_nothing_to_update') }}
                    </div>
                @endif

                {{-- Filter Tabs --}}
                <ul class="nav nav-pills mb-3 gap-1">
                    <li class="nav-item">
                        <button type="button" class="nav-link {{ $activeTab === 'ready' ? 'active' : '' }}" wire:click="$set('activeTab', 'ready')">
                            {{ __('admin.bulk_upload_tab_ready') }} ({{ $summary['ready_to_update_count'] }})
                        </button>
                    </li>
                    <li class="nav-item">
                        <button type="button" class="nav-link {{ $activeTab === 'not_found' ? 'active' : '' }}" wire:click="$set('activeTab', 'not_found')">
                            {{ __('admin.bulk_upload_not_found') }} ({{ $summary['not_found_count'] }})
                        </button>
                    </li>
                    <li class="nav-item">
                        <button type="button" class="nav-link {{ $activeTab === 'duplicates' ? 'active' : '' }}" wire:click="$set('activeTab', 'duplicates')">
                            {{ __('admin.bulk_upload_duplicates') }} ({{ $summary['duplicate_count'] }})
                        </button>
                    </li>
                    <li class="nav-item">
                        <button type="button" class="nav-link {{ $activeTab === 'skipped_errors' ? 'active' : '' }}" wire:click="$set('activeTab', 'skipped_errors')">
                            {{ __('admin.bulk_upload_errors_skipped') }} ({{ $summary['error_count'] + $summary['already_at_status_count'] }})
                        </button>
                    </li>
                </ul>

                <div class="table-responsive border rounded" style="max-height: 420px; overflow-y: auto;">
                    @if ($activeTab === 'ready')
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th>{{ __('admin.row_number') }}</th>
                                    <th>{{ __('admin.scanned_code') }}</th>
                                    <th>{{ __('admin.orders') }}</th>
                                    <th>{{ __('admin.customer') }}</th>
                                    <th>{{ __('admin.bulk_upload_matched_by') }}</th>
                                    <th>{{ __('admin.status') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse (array_slice($previewData['ready'], 0, 500) as $row)
                                    <tr>
                                        <td class="text-body-secondary">#{{ $row['row_number'] }}</td>
                                        <td><code>{{ $row['normalized_code'] }}</code></td>
                                        <td>
                                            <span class="fw-semibold">#{{ $row['order_id'] }}</span>
                                            @if ($row['parcel_code'])
                                                <div class="small text-body-secondary">{{ $row['parcel_code'] }}</div>
                                            @endif
                                            @if ($row['elim_order_id'])
                                                <div class="small text-body-secondary">{{ $row['elim_order_id'] }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            <div>{{ $row['customer_name'] }}</div>
                                            <small class="text-body-secondary">{{ $row['customer_phone'] }}</small>
                                        </td>
                                        <td><span class="badge bg-label-secondary">{{ $row['matched_by'] }}</span></td>
                                        <td>
                                            <span class="badge {{ $row['from_status_badge'] }}">{{ $row['from_status_name'] }}</span>
                                            <i class="icon-base ti tabler-arrow-right mx-1 small"></i>
                                            <span class="badge {{ $previewData['target_status_badge'] }}">{{ $previewData['target_status_name'] }}</span>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="text-center py-4 text-body-secondary">{{ __('admin.no_orders_found') }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                        @if (count($previewData['ready']) > 500)
                            <div class="p-2 small text-body-secondary border-top bg-lighter">
                                {{ __('admin.bulk_upload_preview_limit_note', ['shown' => 500, 'total' => count($previewData['ready'])]) }}
                            </div>
                        @endif
                    @elseif ($activeTab === 'not_found')
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th>{{ __('admin.row_number') }}</th>
                                    <th>{{ __('admin.scanned_code') }}</th>
                                    <th>{{ __('admin.details') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse (array_slice($previewData['not_found'], 0, 500) as $row)
                                    <tr>
                                        <td class="text-body-secondary">#{{ $row['row_number'] }}</td>
                                        <td><code>{{ $row['normalized_code'] ?: $row['raw_code'] }}</code></td>
                                        <td class="text-body-secondary small">{{ $row['message'] }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="3" class="text-center py-4 text-body-secondary">{{ __('admin.bulk_upload_no_not_found') }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                        @if (count($previewData['not_found']) > 500)
                            <div class="p-2 small text-body-secondary border-top bg-lighter">
                                {{ __('admin.bulk_upload_preview_limit_note', ['shown' => 500, 'total' => count($previewData['not_found'])]) }}
                            </div>
                        @endif
                    @elseif ($activeTab === 'duplicates')
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th>{{ __('admin.row_number') }}</th>
                                    <th>{{ __('admin.scanned_code') }}</th>
                                    <th>{{ __('admin.details') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse (array_slice($previewData['duplicates'], 0, 500) as $row)
                                    <tr>
                                        <td class="text-body-secondary">#{{ $row['row_number'] }}</td>
                                        <td><code>{{ $row['normalized_code'] }}</code></td>
                                        <td class="text-warning small">{{ $row['message'] }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="3" class="text-center py-4 text-body-secondary">{{ __('admin.bulk_upload_no_duplicates') }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                        @if (count($previewData['duplicates']) > 500)
                            <div class="p-2 small text-body-secondary border-top bg-lighter">
                                {{ __('admin.bulk_upload_preview_limit_note', ['shown' => 500, 'total' => count($previewData['duplicates'])]) }}
                            </div>
                        @endif
                    @else
                        @php
                            $combinedIssues = array_merge($previewData['errors'], $previewData['skipped']);
                        @endphp
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th>{{ __('admin.row_number') }}</th>
                                    <th>{{ __('admin.scanned_code') }}</th>
                                    <th>{{ __('admin.orders') }}</th>
                                    <th>{{ __('admin.status') }}</th>
                                    <th>{{ __('admin.details') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse (array_slice($combinedIssues, 0, 500) as $row)
                                    <tr>
                                        <td class="text-body-secondary">#{{ $row['row_number'] }}</td>
                                        <td><code>{{ $row['normalized_code'] ?: $row['raw_code'] }}</code></td>
                                        <td>
                                            @if ($row['order_id'])
                                                #{{ $row['order_id'] }} · {{ $row['parcel_code'] }}
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td>
                                            @if ($row['outcome'] === 'skipped')
                                                <span class="badge bg-label-info">{{ __('admin.bulk_upload_outcome_skipped') }}</span>
                                            @else
                                                <span class="badge bg-label-danger">{{ __('admin.bulk_upload_outcome_error') }}</span>
                                            @endif
                                        </td>
                                        <td class="small">{{ $row['message'] }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="text-center py-4 text-body-secondary">{{ __('admin.bulk_upload_no_errors') }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- Step 3: Post-Upload Summary Banner --}}
    @if ($lastUpload)
        <div class="card mb-4 border-success">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <h5 class="mb-1 text-success">
                        <i class="icon-base ti tabler-circle-check me-1"></i>
                        {{ __('admin.bulk_upload_summary_title', ['id' => $lastUpload->id]) }}
                    </h5>
                    <small class="text-body-secondary">
                        {{ $lastUpload->original_filename }} ·
                        <span class="badge {{ $lastUpload->targetOrderStatus?->badgeClass() ?? 'bg-label-primary' }}">
                            {{ $lastUpload->targetOrderStatus?->name ?? $lastUpload->target_status_code }}
                        </span>
                    </small>
                </div>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-sm btn-outline-primary" wire:click="exportUploadCsv({{ $lastUpload->id }})">
                        <i class="icon-base ti tabler-download me-1"></i> {{ __('admin.export_csv') }}
                    </button>
                    <a href="{{ route($detailRouteName, $lastUpload) }}" class="btn btn-sm btn-primary">
                        <i class="icon-base ti tabler-eye me-1"></i> {{ __('admin.bulk_upload_view_full_report') }}
                    </a>
                </div>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-6 col-md-2">
                        <div class="border rounded p-2 text-center">
                            <div class="small text-body-secondary">{{ __('admin.bulk_upload_total_codes') }}</div>
                            <div class="fs-5 fw-bold">{{ $lastUpload->total_rows_count }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-2">
                        <div class="border rounded p-2 text-center">
                            <div class="small text-body-secondary">{{ __('admin.bulk_upload_matched') }}</div>
                            <div class="fs-5 fw-bold text-primary">{{ $lastUpload->matched_count }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-2">
                        <div class="border rounded p-2 text-center border-success">
                            <div class="small text-body-secondary">{{ __('admin.bulk_upload_updated') }}</div>
                            <div class="fs-5 fw-bold text-success">{{ $lastUpload->updated_count }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-2">
                        <div class="border rounded p-2 text-center">
                            <div class="small text-body-secondary">{{ __('admin.bulk_upload_not_found') }}</div>
                            <div class="fs-5 fw-bold text-secondary">{{ $lastUpload->not_found_count }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-2">
                        <div class="border rounded p-2 text-center">
                            <div class="small text-body-secondary">{{ __('admin.bulk_upload_duplicates') }}</div>
                            <div class="fs-5 fw-bold text-warning">{{ $lastUpload->duplicate_count }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-2">
                        <div class="border rounded p-2 text-center">
                            <div class="small text-body-secondary">{{ __('admin.bulk_upload_push_sent') }}</div>
                            <div class="fs-5 fw-bold text-info">{{ $lastUpload->push_sent_count }}</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- Upload History --}}
    <div class="card">
        <div class="card-header border-bottom">
            <div class="row g-3 align-items-center">
                <div class="col-md-7">
                    <h5 class="mb-1">{{ __('admin.bulk_upload_history_title') }}</h5>
                    <small class="text-body-secondary">{{ __('admin.bulk_upload_history_hint') }}</small>
                </div>
                <div class="col-md-5">
                    <div class="input-group">
                        <span class="input-group-text"><i class="icon-base ti tabler-search"></i></span>
                        <input
                            type="text"
                            class="form-control"
                            wire:model.live.debounce.300ms="historySearch"
                            placeholder="{{ __('admin.bulk_upload_history_search') }}"
                        >
                    </div>
                </div>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>{{ __('admin.created_date') }}</th>
                        <th>{{ __('admin.employee_id') }}</th>
                        <th>{{ __('admin.bulk_upload_file_column') }}</th>
                        <th>{{ __('admin.target_status') }}</th>
                        <th>{{ __('admin.summary') }}</th>
                        <th class="text-end">{{ __('admin.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($historyUploads as $history)
                        <tr>
                            <td class="fw-semibold">#{{ $history->id }}</td>
                            <td class="text-nowrap small text-body-secondary">
                                {{ $history->created_at?->translatedFormat('d M Y H:i') }}
                            </td>
                            <td>
                                @if ($history->admin)
                                    <div class="fw-medium">{{ $history->admin->name }}</div>
                                    <small class="text-body-secondary">{{ $history->panelLabel() }}</small>
                                @else
                                    —
                                @endif
                            </td>
                            <td>
                                <div class="fw-medium">{{ $history->original_filename }}</div>
                                @if ($history->notes)
                                    <small class="text-body-secondary">{{ mb_strimwidth($history->notes, 0, 50, '…') }}</small>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $history->targetOrderStatus?->badgeClass() ?? 'bg-label-primary' }}">
                                    {{ $history->targetOrderStatus?->name ?? $history->target_status_code }}
                                </span>
                            </td>
                            <td>
                                <div class="d-flex flex-wrap gap-1">
                                    <span class="badge bg-label-success">{{ __('admin.bulk_upload_updated') }}: {{ $history->updated_count }}</span>
                                    @if ($history->not_found_count > 0)
                                        <span class="badge bg-label-secondary">{{ __('admin.bulk_upload_not_found') }}: {{ $history->not_found_count }}</span>
                                    @endif
                                    @if ($history->duplicate_count > 0)
                                        <span class="badge bg-label-warning">{{ __('admin.bulk_upload_duplicates') }}: {{ $history->duplicate_count }}</span>
                                    @endif
                                    @if ($history->error_count > 0)
                                        <span class="badge bg-label-danger">{{ __('admin.bulk_upload_outcome_error') }}: {{ $history->error_count }}</span>
                                    @endif
                                </div>
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-1">
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-icon btn-text-primary"
                                        wire:click="exportUploadCsv({{ $history->id }})"
                                        title="{{ __('admin.export_csv') }}"
                                    >
                                        <i class="icon-base ti tabler-download"></i>
                                    </button>
                                    <a
                                        href="{{ route($detailRouteName, $history) }}"
                                        class="btn btn-sm btn-icon btn-text-secondary"
                                        title="{{ __('admin.view') }}"
                                    >
                                        <i class="icon-base ti tabler-eye"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center py-4 text-body-secondary">{{ __('admin.bulk_upload_no_history') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($historyUploads->hasPages())
            <div class="card-footer">
                {{ $historyUploads->links('livewire::bootstrap') }}
            </div>
        @endif
    </div>
</div>
