<?php

namespace App\Services\Notifications;

use App\Jobs\SendBulkOrderStatusPushJob;
use App\Models\BulkStatusUpload;
use App\Models\BulkStatusUploadItem;
use App\Models\CustomerOrder;
use App\Models\OrderStatus;

class OrderStatusPushNotificationService
{
    public function __construct(
        private readonly FcmPushNotificationService $fcmService,
    ) {}

    public function dispatchForBulkUpload(BulkStatusUpload $upload): void
    {
        if ((bool) config('services.firebase.queue_pushes', false)) {
            SendBulkOrderStatusPushJob::dispatch($upload->id);

            return;
        }

        $this->sendForBulkUpload($upload);
    }

    public function sendForBulkUpload(BulkStatusUpload $upload): int
    {
        if (! $this->fcmService->isConfigured()) {
            return 0;
        }

        $upload->loadMissing('targetOrderStatus');
        $targetStatus = $upload->targetOrderStatus;

        $items = BulkStatusUploadItem::query()
            ->with(['order.user'])
            ->where('bulk_status_upload_id', $upload->id)
            ->where('outcome', BulkStatusUploadItem::OUTCOME_UPDATED)
            ->where('push_sent', false)
            ->whereNotNull('customer_order_id')
            ->get();

        if ($items->isEmpty()) {
            return 0;
        }

        $messages = [];
        foreach ($items as $item) {
            $order = $item->order;
            $user = $order?->user;
            $token = is_string($user?->device_token) ? trim($user->device_token) : '';

            if (! $order instanceof CustomerOrder || $token === '') {
                continue;
            }

            $locale = in_array($user?->preferred_language, ['en', 'ru', 'tg'], true)
                ? (string) $user->preferred_language
                : 'en';

            $statusLabel = $targetStatus instanceof OrderStatus
                ? $targetStatus->label($locale)
                : (string) $upload->target_status_code;

            $orderRef = $order->parcel_code ?: ($order->elim_order_id ?: '#'.$order->id);

            $messages[] = [
                'key' => $item->id,
                'token' => $token,
                'title' => __('api.push_order_status_title', [], $locale),
                'body' => __('api.push_order_status_body', [
                    'order' => $orderRef,
                    'status' => $statusLabel,
                ], $locale),
                'data' => [
                    'type' => 'order_status_updated',
                    'order_id' => (string) $order->id,
                    'parcel_code' => (string) ($order->parcel_code ?? ''),
                    'elim_order_id' => (string) ($order->elim_order_id ?? ''),
                    'status' => (string) $upload->target_status_code,
                    'status_label' => $statusLabel,
                ],
            ];
        }

        if ($messages === []) {
            return 0;
        }

        $results = $this->fcmService->sendBatch($messages);
        $sentIds = array_keys(array_filter($results));

        if ($sentIds !== []) {
            BulkStatusUploadItem::query()
                ->whereIn('id', $sentIds)
                ->update(['push_sent' => true]);

            $totalSent = BulkStatusUploadItem::query()
                ->where('bulk_status_upload_id', $upload->id)
                ->where('push_sent', true)
                ->count();

            $upload->forceFill(['push_sent_count' => $totalSent])->save();
        }

        return count($sentIds);
    }
}
