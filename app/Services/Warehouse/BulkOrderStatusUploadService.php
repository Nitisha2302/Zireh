<?php

namespace App\Services\Warehouse;

use App\Models\Admin;
use App\Models\BulkStatusUpload;
use App\Models\BulkStatusUploadItem;
use App\Models\CustomerOrder;
use App\Models\OrderStatus;
use App\Models\OrderStatusHistory;
use App\Services\Notifications\OrderStatusPushNotificationService;
use App\Services\Order\OrderAuditLogger;
use App\Services\Order\OrderStatusService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BulkOrderStatusUploadService
{
    private const LOOKUP_CHUNK_SIZE = 500;

    public function __construct(
        private readonly SpreadsheetOrderCodeReader $reader,
        private readonly ParcelScannerService $scannerService,
        private readonly OrderStatusService $orderStatusService,
        private readonly OrderAuditLogger $auditLogger,
        private readonly OrderStatusPushNotificationService $pushNotificationService,
    ) {}

    public function allowedTargetStatuses(string $panel): Collection
    {
        if ($panel === BulkStatusUpload::PANEL_ADMIN) {
            return $this->orderStatusService->listActiveForManualUpdate();
        }

        return $this->orderStatusService->listActiveForWarehouseUpdate();
    }

    public function resolveValidTargetStatus(string $panel, string $statusCode): OrderStatus
    {
        $status = $this->allowedTargetStatuses($panel)
            ->firstWhere('code', trim($statusCode));

        if (! $status instanceof OrderStatus) {
            throw ValidationException::withMessages([
                'targetStatusCode' => [__('admin.order_status_not_available')],
            ]);
        }

        return $status;
    }

    /**
     * Parse the uploaded file, match order codes in bulk, and build a non-mutating preview report.
     *
     * @return array{
     *     target_status: OrderStatus,
     *     file_info: array{
     *         filename: string,
     *         columns: array<string, string>,
     *         selected_column: string,
     *         detected_column: string,
     *         has_header: bool,
     *         detected_has_header: bool,
     *         sample_rows: list<array<string, string>>
     *     },
     *     summary: array{
     *         total_codes_found: int,
     *         unique_codes: int,
     *         matched_count: int,
     *         ready_to_update_count: int,
     *         already_at_status_count: int,
     *         not_found_count: int,
     *         duplicate_count: int,
     *         error_count: int
     *     },
     *     ready: list<array<string, mixed>>,
     *     skipped: list<array<string, mixed>>,
     *     not_found: list<array<string, mixed>>,
     *     duplicates: list<array<string, mixed>>,
     *     errors: list<array<string, mixed>>,
     *     all_items: list<array<string, mixed>>
     * }
     */
    public function analyze(
        Admin $admin,
        string $panel,
        string $filePath,
        string $extension,
        string $originalFilename,
        string $targetStatusCode,
        ?string $columnOverride = null,
        ?bool $hasHeaderOverride = null,
    ): array {
        $this->assertPanelAccess($admin, $panel);
        $targetStatus = $this->resolveValidTargetStatus($panel, $targetStatusCode);

        $parsed = $this->reader->inspect($filePath, $extension, $columnOverride, $hasHeaderOverride);
        $rawRows = $parsed['rows'];

        if ($rawRows === []) {
            throw ValidationException::withMessages([
                'spreadsheetFile' => [__('admin.bulk_upload_no_codes_in_column', ['column' => $parsed['selected_column']])],
            ]);
        }

        $seenKeys = [];
        $uniqueEntries = [];
        $duplicates = [];
        $allItemsByRow = [];

        foreach ($rawRows as $entry) {
            $rowNumber = (int) $entry['row_number'];
            $rawCode = (string) $entry['raw_code'];
            $normalized = $this->scannerService->normalizePayload($rawCode);

            if ($normalized === '') {
                $item = [
                    'row_number' => $rowNumber,
                    'raw_code' => $rawCode,
                    'normalized_code' => '',
                    'order_id' => null,
                    'parcel_code' => null,
                    'elim_order_id' => null,
                    'customer_name' => null,
                    'customer_phone' => null,
                    'matched_by' => null,
                    'from_status' => null,
                    'from_status_name' => null,
                    'from_status_badge' => 'bg-label-secondary',
                    'to_status' => $targetStatus->code,
                    'outcome' => BulkStatusUploadItem::OUTCOME_ERROR,
                    'message' => __('admin.parcel_scan_code_required'),
                ];
                $allItemsByRow[] = $item;

                continue;
            }

            $dedupeKey = strtoupper($normalized);
            if (isset($seenKeys[$dedupeKey])) {
                $dupItem = [
                    'row_number' => $rowNumber,
                    'raw_code' => $rawCode,
                    'normalized_code' => $normalized,
                    'first_row' => $seenKeys[$dedupeKey],
                    'order_id' => null,
                    'parcel_code' => null,
                    'elim_order_id' => null,
                    'customer_name' => null,
                    'customer_phone' => null,
                    'matched_by' => null,
                    'from_status' => null,
                    'from_status_name' => null,
                    'from_status_badge' => 'bg-label-secondary',
                    'to_status' => $targetStatus->code,
                    'outcome' => BulkStatusUploadItem::OUTCOME_DUPLICATE,
                    'message' => __('admin.bulk_upload_duplicate_of_row', ['row' => $seenKeys[$dedupeKey]]),
                ];
                $duplicates[] = $dupItem;
                $allItemsByRow[] = $dupItem;

                continue;
            }

            $seenKeys[$dedupeKey] = $rowNumber;
            $uniqueEntries[] = [
                'row_number' => $rowNumber,
                'raw_code' => $rawCode,
                'normalized_code' => $normalized,
            ];
        }

        $matchedLookup = $this->batchMatchOrders($uniqueEntries);

        $ready = [];
        $skipped = [];
        $notFound = [];
        $errors = [];
        $seenOrderIds = [];
        $matchedCount = 0;

        foreach ($uniqueEntries as $entry) {
            $rowNumber = $entry['row_number'];
            $rawCode = $entry['raw_code'];
            $normalized = $entry['normalized_code'];
            $match = $matchedLookup[strtoupper($normalized)] ?? null;

            if ($match === null) {
                $notFoundItem = [
                    'row_number' => $rowNumber,
                    'raw_code' => $rawCode,
                    'normalized_code' => $normalized,
                    'order_id' => null,
                    'parcel_code' => null,
                    'elim_order_id' => null,
                    'customer_name' => null,
                    'customer_phone' => null,
                    'matched_by' => null,
                    'from_status' => null,
                    'from_status_name' => null,
                    'from_status_badge' => 'bg-label-secondary',
                    'to_status' => $targetStatus->code,
                    'outcome' => BulkStatusUploadItem::OUTCOME_NOT_FOUND,
                    'message' => __('admin.parcel_scan_order_not_found', ['code' => $normalized]),
                ];
                $notFound[] = $notFoundItem;
                $allItemsByRow[] = $notFoundItem;

                continue;
            }

            if (isset($match['error'])) {
                $errorItem = [
                    'row_number' => $rowNumber,
                    'raw_code' => $rawCode,
                    'normalized_code' => $normalized,
                    'order_id' => null,
                    'parcel_code' => null,
                    'elim_order_id' => null,
                    'customer_name' => null,
                    'customer_phone' => null,
                    'matched_by' => $match['matched_by'],
                    'from_status' => null,
                    'from_status_name' => null,
                    'from_status_badge' => 'bg-label-secondary',
                    'to_status' => $targetStatus->code,
                    'outcome' => BulkStatusUploadItem::OUTCOME_ERROR,
                    'message' => $match['error'],
                ];
                $errors[] = $errorItem;
                $allItemsByRow[] = $errorItem;

                continue;
            }

            /** @var CustomerOrder $order */
            $order = $match['order'];
            $matchedBy = (string) $match['matched_by'];

            // Guard against two different code types in the same file pointing to the same order.
            if (isset($seenOrderIds[$order->id])) {
                $dupOrderItem = [
                    'row_number' => $rowNumber,
                    'raw_code' => $rawCode,
                    'normalized_code' => $normalized,
                    'first_row' => $seenOrderIds[$order->id],
                    'order_id' => $order->id,
                    'parcel_code' => $order->parcel_code,
                    'elim_order_id' => $order->elim_order_id,
                    'customer_name' => $order->user?->name ?? '—',
                    'customer_phone' => $order->user?->phone ?? '—',
                    'matched_by' => $matchedBy,
                    'from_status' => $order->status,
                    'from_status_name' => $order->orderStatus?->name ?? $order->status,
                    'from_status_badge' => $order->orderStatus?->badgeClass() ?? 'bg-label-secondary',
                    'to_status' => $targetStatus->code,
                    'outcome' => BulkStatusUploadItem::OUTCOME_DUPLICATE,
                    'message' => __('admin.bulk_upload_duplicate_same_order', ['id' => $order->id, 'row' => $seenOrderIds[$order->id]]),
                ];
                $duplicates[] = $dupOrderItem;
                $allItemsByRow[] = $dupOrderItem;

                continue;
            }

            $seenOrderIds[$order->id] = $rowNumber;
            $matchedCount++;

            $eligibilityError = $this->checkOrderEligibility($order, $admin, $panel);
            $baseItem = [
                'row_number' => $rowNumber,
                'raw_code' => $rawCode,
                'normalized_code' => $normalized,
                'order_id' => $order->id,
                'parcel_code' => $order->parcel_code,
                'elim_order_id' => $order->elim_order_id,
                'parcel_tracking_id' => $order->parcel_tracking_id,
                'customer_name' => $order->user?->name ?? '—',
                'customer_phone' => $order->user?->phone ?? '—',
                'matched_by' => $matchedBy,
                'from_status' => $order->status,
                'from_status_name' => $order->orderStatus?->name ?? $order->status,
                'from_status_badge' => $order->orderStatus?->badgeClass() ?? 'bg-label-secondary',
                'to_status' => $targetStatus->code,
            ];

            if ($eligibilityError !== null) {
                $errorItem = $baseItem + [
                    'outcome' => BulkStatusUploadItem::OUTCOME_ERROR,
                    'message' => $eligibilityError,
                ];
                $errors[] = $errorItem;
                $allItemsByRow[] = $errorItem;

                continue;
            }

            if ($order->status === $targetStatus->code) {
                $skippedItem = $baseItem + [
                    'outcome' => BulkStatusUploadItem::OUTCOME_SKIPPED,
                    'message' => __('admin.bulk_upload_already_at_status'),
                ];
                $skipped[] = $skippedItem;
                $allItemsByRow[] = $skippedItem;

                continue;
            }

            $readyItem = $baseItem + [
                'outcome' => BulkStatusUploadItem::OUTCOME_UPDATED,
                'message' => null,
            ];
            $ready[] = $readyItem;
            $allItemsByRow[] = $readyItem;
        }

        // Preserve original file row order for error items detected before lookup too.
        foreach ($allItemsByRow as $item) {
            if ($item['outcome'] === BulkStatusUploadItem::OUTCOME_ERROR && $item['normalized_code'] === '') {
                $errors[] = $item;
            }
        }

        usort($allItemsByRow, static fn (array $a, array $b): int => $a['row_number'] <=> $b['row_number']);
        usort($errors, static fn (array $a, array $b): int => $a['row_number'] <=> $b['row_number']);

        return [
            'target_status' => $targetStatus,
            'file_info' => [
                'filename' => $originalFilename,
                'columns' => $parsed['columns'],
                'selected_column' => $parsed['selected_column'],
                'detected_column' => $parsed['detected_column'],
                'has_header' => $parsed['has_header'],
                'detected_has_header' => $parsed['detected_has_header'],
                'sample_rows' => $parsed['sample_rows'],
            ],
            'summary' => [
                'total_codes_found' => count($rawRows),
                'unique_codes' => count($uniqueEntries),
                'matched_count' => $matchedCount,
                'ready_to_update_count' => count($ready),
                'already_at_status_count' => count($skipped),
                'not_found_count' => count($notFound),
                'duplicate_count' => count($duplicates),
                'error_count' => count($errors),
            ],
            'ready' => $ready,
            'skipped' => $skipped,
            'not_found' => $notFound,
            'duplicates' => $duplicates,
            'errors' => $errors,
            'all_items' => $allItemsByRow,
        ];
    }

    /**
     * Apply the bulk status update from the uploaded Excel/CSV file, record upload history + audit log,
     * and dispatch customer push notifications for all updated orders.
     */
    public function apply(
        Admin $admin,
        string $panel,
        string $filePath,
        string $extension,
        string $originalFilename,
        string $targetStatusCode,
        ?string $columnOverride = null,
        ?bool $hasHeaderOverride = null,
        ?string $notes = null,
    ): BulkStatusUpload {
        $analysis = $this->analyze(
            $admin,
            $panel,
            $filePath,
            $extension,
            $originalFilename,
            $targetStatusCode,
            $columnOverride,
            $hasHeaderOverride
        );

        /** @var OrderStatus $targetStatus */
        $targetStatus = $analysis['target_status'];
        $summary = $analysis['summary'];
        $cleanNotes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;

        /** @var BulkStatusUpload $upload */
        $upload = DB::transaction(function () use ($admin, $panel, $analysis, $targetStatus, $summary, $cleanNotes): BulkStatusUpload {
            $upload = BulkStatusUpload::query()->create([
                'admin_id' => $admin->id,
                'panel' => $panel,
                'target_status_code' => $targetStatus->code,
                'original_filename' => $analysis['file_info']['filename'],
                'selected_column' => $analysis['file_info']['selected_column'],
                'has_header' => $analysis['file_info']['has_header'],
                'notes' => $cleanNotes,
                'total_rows_count' => $summary['total_codes_found'],
                'unique_codes_count' => $summary['unique_codes'],
                'matched_count' => $summary['matched_count'],
                'updated_count' => $summary['ready_to_update_count'],
                'skipped_count' => $summary['already_at_status_count'],
                'duplicate_count' => $summary['duplicate_count'],
                'not_found_count' => $summary['not_found_count'],
                'error_count' => $summary['error_count'],
                'push_sent_count' => 0,
            ]);

            $readyOrderIds = array_values(array_unique(array_filter(array_column($analysis['ready'], 'order_id'))));

            if ($readyOrderIds !== []) {
                $auditNote = $cleanNotes
                    ? sprintf('Bulk Excel upload #%d (%s): %s', $upload->id, $upload->original_filename, $cleanNotes)
                    : sprintf('Bulk Excel upload #%d (%s)', $upload->id, $upload->original_filename);

                $this->auditLogger->withContext(
                    OrderStatusHistory::SOURCE_EXCEL_UPLOAD,
                    $admin,
                    mb_strimwidth($auditNote, 0, 500, ''),
                    [
                        'bulk_upload_id' => $upload->id,
                        'filename' => $upload->original_filename,
                        'panel' => $panel,
                    ],
                    function () use ($readyOrderIds, $targetStatus): void {
                        foreach (array_chunk($readyOrderIds, self::LOOKUP_CHUNK_SIZE) as $idChunk) {
                            $orders = CustomerOrder::query()
                                ->whereIn('id', $idChunk)
                                ->lockForUpdate()
                                ->get();

                            foreach ($orders as $order) {
                                $order->update(['status' => $targetStatus->code]);
                            }
                        }
                    }
                );
            }

            $now = now();
            $itemRows = array_map(static function (array $item) use ($upload, $now): array {
                return [
                    'bulk_status_upload_id' => $upload->id,
                    'row_number' => $item['row_number'],
                    'raw_code' => mb_strimwidth((string) $item['raw_code'], 0, 255, ''),
                    'normalized_code' => $item['normalized_code'] !== ''
                        ? mb_strimwidth((string) $item['normalized_code'], 0, 255, '')
                        : null,
                    'customer_order_id' => $item['order_id'],
                    'matched_by' => $item['matched_by'],
                    'from_status' => $item['from_status'],
                    'to_status' => $item['outcome'] === BulkStatusUploadItem::OUTCOME_UPDATED
                        ? $item['to_status']
                        : $item['from_status'],
                    'outcome' => $item['outcome'],
                    'message' => $item['message'] !== null
                        ? mb_strimwidth((string) $item['message'], 0, 500, '')
                        : null,
                    'push_sent' => false,
                    'created_at' => $now,
                ];
            }, $analysis['all_items']);

            foreach (array_chunk($itemRows, self::LOOKUP_CHUNK_SIZE) as $chunk) {
                BulkStatusUploadItem::query()->insert($chunk);
            }

            return $upload;
        });

        if ($upload->updated_count > 0) {
            $this->pushNotificationService->dispatchForBulkUpload($upload);
        }

        return $upload->fresh(['admin', 'targetOrderStatus', 'items.order.user', 'items.fromOrderStatus', 'items.toOrderStatus']);
    }

    public function paginateHistory(string $panel, ?string $search = null, int $perPage = 10): LengthAwarePaginator
    {
        return BulkStatusUpload::query()
            ->with(['admin', 'targetOrderStatus'])
            ->when($panel !== BulkStatusUpload::PANEL_ADMIN, fn ($query) => $query->where('panel', $panel))
            ->when($search !== null && trim($search) !== '', function ($query) use ($search): void {
                $term = trim($search);
                $query->where(function ($inner) use ($term): void {
                    $inner->where('original_filename', 'like', '%'.$term.'%')
                        ->orWhere('notes', 'like', '%'.$term.'%')
                        ->orWhere('target_status_code', 'like', '%'.$term.'%')
                        ->orWhereHas('admin', fn ($adminQuery) => $adminQuery->where('name', 'like', '%'.$term.'%'));
                });
            })
            ->latest('id')
            ->paginate($perPage);
    }

    public function ensureUploadAccessible(Admin $admin, BulkStatusUpload $upload, string $panel): void
    {
        $this->assertPanelAccess($admin, $panel);

        if ($panel !== BulkStatusUpload::PANEL_ADMIN && $upload->panel !== $panel) {
            abort(403);
        }
    }

    protected function assertPanelAccess(Admin $admin, string $panel): void
    {
        $allowed = match ($panel) {
            BulkStatusUpload::PANEL_ADMIN => $admin->isSuperAdmin(),
            BulkStatusUpload::PANEL_CHINA => $admin->canAccessChinaWarehousePanel(),
            BulkStatusUpload::PANEL_TAJIKISTAN => $admin->canAccessTajikistanWarehousePanel(),
            default => false,
        };

        if (! $allowed) {
            abort(403);
        }
    }

    /**
     * Batch-resolve unique scanned codes against CustomerOrder in chunks of 500
     * using parcel_code, elim_order_id, parcel_tracking_id, pickup_token, and explicit #id.
     *
     * @param  list<array{row_number: int, raw_code: string, normalized_code: string}>  $uniqueEntries
     * @return array<string, array{order?: CustomerOrder, matched_by: string, error?: string}>
     */
    protected function batchMatchOrders(array $uniqueEntries): array
    {
        if ($uniqueEntries === []) {
            return [];
        }

        $relations = ['user', 'orderStatus', 'warehouse', 'shipment'];
        $results = [];

        foreach (array_chunk($uniqueEntries, self::LOOKUP_CHUNK_SIZE) as $chunk) {
            $upperCodes = [];
            $exactCodes = [];
            $explicitIds = [];

            foreach ($chunk as $entry) {
                $code = $entry['normalized_code'];
                $upperCodes[] = strtoupper($code);
                $exactCodes[] = $code;
                if (preg_match('/^#(\d+)$/', $code, $idMatch) === 1) {
                    $explicitIds[] = (int) $idMatch[1];
                }
            }

            $upperCodes = array_values(array_unique($upperCodes));
            $exactAndUpperCodes = array_values(array_unique(array_merge($exactCodes, $upperCodes)));
            $explicitIds = array_values(array_unique($explicitIds));

            /** @var Collection<string, CustomerOrder> $byParcelCode */
            $byParcelCode = CustomerOrder::query()
                ->with($relations)
                ->whereIn('parcel_code', $upperCodes)
                ->get()
                ->keyBy(fn (CustomerOrder $o): string => strtoupper((string) $o->parcel_code));

            /** @var Collection<string, CustomerOrder> $byElimId */
            $byElimId = CustomerOrder::query()
                ->with($relations)
                ->whereIn('elim_order_id', $exactAndUpperCodes)
                ->get()
                ->keyBy(fn (CustomerOrder $o): string => strtoupper((string) $o->elim_order_id));

            /** @var Collection<string, Collection<int, CustomerOrder>> $byTrackingId */
            $byTrackingId = CustomerOrder::query()
                ->with($relations)
                ->whereIn('parcel_tracking_id', $exactAndUpperCodes)
                ->get()
                ->groupBy(fn (CustomerOrder $o): string => strtoupper((string) $o->parcel_tracking_id));

            /** @var Collection<string, CustomerOrder> $byPickupToken */
            $byPickupToken = CustomerOrder::query()
                ->with($relations)
                ->whereIn('pickup_token', $exactAndUpperCodes)
                ->get()
                ->keyBy(fn (CustomerOrder $o): string => strtoupper((string) $o->pickup_token));

            /** @var Collection<int, CustomerOrder> $byExplicitId */
            $byExplicitId = $explicitIds !== []
                ? CustomerOrder::query()->with($relations)->whereIn('id', $explicitIds)->get()->keyBy('id')
                : collect();

            foreach ($chunk as $entry) {
                $code = $entry['normalized_code'];
                $key = strtoupper($code);

                if ($byParcelCode->has($key)) {
                    $results[$key] = ['order' => $byParcelCode->get($key), 'matched_by' => 'parcel_code'];

                    continue;
                }

                if ($byElimId->has($key)) {
                    $results[$key] = ['order' => $byElimId->get($key), 'matched_by' => 'elim_order_id'];

                    continue;
                }

                if ($byTrackingId->has($key)) {
                    /** @var Collection<int, CustomerOrder> $trackingMatches */
                    $trackingMatches = $byTrackingId->get($key);
                    if ($trackingMatches->count() === 1) {
                        $results[$key] = ['order' => $trackingMatches->first(), 'matched_by' => 'parcel_tracking_id'];
                    } else {
                        $results[$key] = [
                            'matched_by' => 'parcel_tracking_id',
                            'error' => __('admin.bulk_upload_ambiguous_tracking', [
                                'code' => $code,
                                'count' => $trackingMatches->count(),
                            ]),
                        ];
                    }

                    continue;
                }

                if ($byPickupToken->has($key)) {
                    $results[$key] = ['order' => $byPickupToken->get($key), 'matched_by' => 'pickup_token'];

                    continue;
                }

                if (preg_match('/^#(\d+)$/', $code, $idMatch) === 1) {
                    $orderId = (int) $idMatch[1];
                    if ($byExplicitId->has($orderId)) {
                        $results[$key] = ['order' => $byExplicitId->get($orderId), 'matched_by' => 'order_id'];

                        continue;
                    }
                }
            }
        }

        // Secondary fallback: check tracking numbers embedded in Elim snapshots or multi-tracking strings
        $unmatchedKeys = [];
        foreach ($uniqueEntries as $entry) {
            $key = strtoupper($entry['normalized_code']);
            if (! isset($results[$key])) {
                $unmatchedKeys[$key] = true;
            }
        }

        if ($unmatchedKeys !== []) {
            $snapshotMatchedOrderIdsByCode = [];

            CustomerOrder::query()
                ->select(['id', 'parcel_tracking_id', 'elim_detail_snapshot', 'elim_create_snapshot'])
                ->where(function ($q): void {
                    $q->whereNotNull('elim_detail_snapshot')
                        ->orWhereNotNull('elim_create_snapshot')
                        ->orWhere('parcel_tracking_id', 'like', '%,%')
                        ->orWhere('parcel_tracking_id', 'like', '% %');
                })
                ->orderBy('id')
                ->chunkById(500, function (Collection $orders) use ($unmatchedKeys, &$snapshotMatchedOrderIdsByCode): void {
                    foreach ($orders as $candidate) {
                        foreach ($this->extractAllTrackingStringsFromOrder($candidate) as $trackingKey) {
                            if (isset($unmatchedKeys[$trackingKey])) {
                                $snapshotMatchedOrderIdsByCode[$trackingKey][$candidate->id] = true;
                            }
                        }
                    }
                });

            $neededOrderIds = [];
            foreach ($snapshotMatchedOrderIdsByCode as $orderIdMap) {
                if (count($orderIdMap) === 1) {
                    $neededOrderIds[] = (int) array_key_first($orderIdMap);
                }
            }

            $loadedOrders = $neededOrderIds !== []
                ? CustomerOrder::query()->with($relations)->whereIn('id', array_values(array_unique($neededOrderIds)))->get()->keyBy('id')
                : collect();

            foreach ($snapshotMatchedOrderIdsByCode as $trackingKey => $orderIdMap) {
                if (count($orderIdMap) === 1) {
                    $orderId = (int) array_key_first($orderIdMap);
                    if ($loadedOrders->has($orderId)) {
                        $results[$trackingKey] = [
                            'order' => $loadedOrders->get($orderId),
                            'matched_by' => 'elim_tracking_number',
                        ];
                    }
                } elseif (count($orderIdMap) > 1) {
                    $results[$trackingKey] = [
                        'matched_by' => 'elim_tracking_number',
                        'error' => __('admin.bulk_upload_ambiguous_tracking', [
                            'code' => $trackingKey,
                            'count' => count($orderIdMap),
                        ]),
                    ];
                }
            }
        }

        return $results;
    }

    /**
     * Extract all normalized tracking/waybill numbers from parcel_tracking_id and Elim JSON snapshots.
     *
     * @return list<string>
     */
    protected function extractAllTrackingStringsFromOrder(CustomerOrder $order): array
    {
        $codes = [];

        $rawTracking = is_string($order->parcel_tracking_id) ? trim($order->parcel_tracking_id) : '';
        if ($rawTracking !== '') {
            foreach (preg_split('/[\s,;]+/', $rawTracking) ?: [] as $part) {
                $clean = strtoupper(trim($part));
                if ($clean !== '') {
                    $codes[$clean] = true;
                }
            }
        }

        $trackingKeys = [
            'tracking_numbers',
            'tracking_number',
            'tracking_no',
            'trackingno',
            'logistics_bill_no',
            'mail_no',
            'mailno',
            'waybill_no',
            'waybill',
            'express_no',
            'cp_code_bill',
        ];

        $walk = function (mixed $node) use (&$walk, &$codes, $trackingKeys): void {
            if (! is_array($node)) {
                return;
            }

            foreach ($node as $key => $value) {
                $keyLower = is_string($key) ? strtolower($key) : '';

                if (in_array($keyLower, $trackingKeys, true)) {
                    if (is_scalar($value)) {
                        $clean = strtoupper(trim((string) $value));
                        if ($clean !== '' && strlen($clean) >= 5) {
                            $codes[$clean] = true;
                        }
                    } elseif (is_array($value)) {
                        foreach ($value as $item) {
                            if (is_scalar($item)) {
                                $clean = strtoupper(trim((string) $item));
                                if ($clean !== '' && strlen($clean) >= 5) {
                                    $codes[$clean] = true;
                                }
                            } else {
                                $walk($item);
                            }
                        }
                    }

                    continue;
                }

                if (is_array($value)) {
                    $walk($value);
                }
            }
        };

        if (is_array($order->elim_detail_snapshot)) {
            $walk($order->elim_detail_snapshot);
        }
        if (is_array($order->elim_create_snapshot)) {
            $walk($order->elim_create_snapshot);
        }

        return array_keys($codes);
    }

    protected function checkOrderEligibility(CustomerOrder $order, Admin $admin, string $panel): ?string
    {
        if ($order->status === OrderStatus::CODE_CANCELLED) {
            return __('admin.order_status_cancelled_locked');
        }

        if ($panel === BulkStatusUpload::PANEL_CHINA) {
            if (! $order->isVisibleInChinaWarehousePanel()) {
                return __('admin.warehouse_order_not_available');
            }

            if ($order->isManagedByShipment()) {
                return __('admin.order_status_managed_by_shipment', [
                    'shipment' => $order->shipment?->shipment_code ?? '#'.$order->shipment_id,
                ]);
            }
        } elseif ($panel === BulkStatusUpload::PANEL_TAJIKISTAN) {
            if ($order->warehouse_id === null) {
                return __('admin.warehouse_order_not_available');
            }

            if ($admin->isTajikistanWarehouseStaff() && (int) $order->warehouse_id !== (int) $admin->warehouse_id) {
                return __('admin.warehouse_order_not_available');
            }

            if ($order->isManagedByShipment()) {
                return __('admin.order_status_managed_by_shipment', [
                    'shipment' => $order->shipment?->shipment_code ?? '#'.$order->shipment_id,
                ]);
            }
        }

        return null;
    }
}
