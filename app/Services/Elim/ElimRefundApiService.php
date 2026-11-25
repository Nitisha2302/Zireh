<?php

namespace App\Services\Elim;

use Illuminate\Http\UploadedFile;

/**
 * Elim Refunds API (OpenAPI v1.1, tag "Refunds").
 *
 * The spec leaves CreateRefundDto / ReturnShipmentDto without documented fields, so bodies are passed through.
 */
class ElimRefundApiService
{
    public const LANGS = ['en', 'vi', 'zh-CN', 'ko', 'th', 'ru', 'ja'];

    public function __construct(
        private readonly ElimApiClient $client,
    ) {}

    /** GET /v1/refunds/options — refund options for an order line (422 = refund not available). */
    public function options(array $query): array
    {
        return $this->client->get('/v1/refunds/options', $query);
    }

    /** POST /v1/refunds/evidence — multipart order_id + file; returns the image URL for `image_urls`. */
    public function uploadEvidence(string $elimOrderId, UploadedFile $file): array
    {
        return $this->client->upload('/v1/refunds/evidence', $file, [
            'order_id' => $elimOrderId,
        ]);
    }

    /** POST /v1/refunds — 409 already open/unconfirmed, 422 not allowed. */
    public function create(array $payload): array
    {
        return $this->client->post('/v1/refunds', $payload);
    }

    /** GET /v1/refunds */
    public function list(array $query = []): array
    {
        return $this->client->get('/v1/refunds', $query);
    }

    /** GET /v1/refunds/{id} */
    public function find(string $refundId): array
    {
        return $this->client->get('/v1/refunds/'.urlencode($refundId));
    }

    /** POST /v1/refunds/{id}/cancel — 409 can no longer be cancelled. */
    public function cancel(string $refundId): array
    {
        return $this->client->post('/v1/refunds/'.urlencode($refundId).'/cancel');
    }

    /** GET /v1/refunds/{id}/return-options — return address and carriers. */
    public function returnOptions(string $refundId): array
    {
        return $this->client->get('/v1/refunds/'.urlencode($refundId).'/return-options');
    }

    /** POST /v1/refunds/{id}/return-shipment — 422 return shipment not accepted. */
    public function returnShipment(string $refundId, array $payload): array
    {
        return $this->client->post('/v1/refunds/'.urlencode($refundId).'/return-shipment', $payload);
    }
}
