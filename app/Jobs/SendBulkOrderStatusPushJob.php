<?php

namespace App\Jobs;

use App\Models\BulkStatusUpload;
use App\Services\Notifications\OrderStatusPushNotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendBulkOrderStatusPushJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public readonly int $bulkStatusUploadId,
    ) {}

    public function handle(OrderStatusPushNotificationService $pushService): void
    {
        $upload = BulkStatusUpload::query()->find($this->bulkStatusUploadId);
        if ($upload === null) {
            return;
        }

        $pushService->sendForBulkUpload($upload);
    }
}
