<?php

namespace App\Services\Elim;

use App\Exceptions\Elim\ElimRequestException;

class ElimOrderApiService
{
    public function __construct(
        private readonly ElimApiClient $client,
    ) {}

    public function previewOrder(array $payload): array
    {
        return $this->client->post('/v1/orders/preview', $payload);
    }

    public function createOrder(array $payload): array
    {
        return $this->client->post('/v1/orders', $payload);
    }

    /** Documented GET /v1/orders query parameters. */
    public const LIST_QUERY_KEYS = [
        'created_from', 'created_to', 'client_order_id', 'order_id', 'platform_order_id',
        'internal_order_id', 'payment_status', 'status', 'platform', 'size', 'page',
    ];

    /** Documented GET /v1/orders/stats query parameters. */
    public const STATS_QUERY_KEYS = ['payment_status', 'status', 'from', 'to', 'size', 'page'];

    public function listOrders(array $query = []): array
    {
        return $this->client->get('/v1/orders', $this->onlyDocumented($query, self::LIST_QUERY_KEYS));
    }

    public function orderStats(array $query = []): array
    {
        return $this->client->get('/v1/orders/stats', $this->onlyDocumented($query, self::STATS_QUERY_KEYS));
    }

    /**
     * The list response is documented only as "Paginated order list"; accept the common envelopes.
     *
     * @return list<array<string, mixed>>
     */
    public function extractOrderItems(array $response): array
    {
        $candidates = [
            $response['items'] ?? null,
            $response['orders'] ?? null,
            is_array($response['data'] ?? null) ? ($response['data']['items'] ?? $response['data']['orders'] ?? null) : null,
            is_array($response['data'] ?? null) && array_is_list($response['data']) ? $response['data'] : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_array($candidate)) {
                return array_values(array_filter($candidate, 'is_array'));
            }
        }

        return [];
    }

    /**
     * @return array{total: ?int, page: int, size: int}
     */
    public function extractPagination(array $response, int $page, int $size): array
    {
        $data = is_array($response['data'] ?? null) && ! array_is_list($response['data']) ? $response['data'] : $response;
        $paginate = is_array($data['paginate'] ?? null) ? $data['paginate'] : (is_array($data['meta'] ?? null) ? $data['meta'] : $data);

        $total = $paginate['total'] ?? null;

        return [
            'total' => is_numeric($total) ? (int) $total : null,
            'page' => (int) ($paginate['current'] ?? $paginate['page'] ?? $page),
            'size' => (int) ($paginate['size'] ?? $paginate['per_page'] ?? $size),
        ];
    }

    protected function onlyDocumented(array $query, array $allowed): array
    {
        return array_filter(
            array_intersect_key($query, array_flip($allowed)),
            fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []
        );
    }

    public function detail(string $elimOrderId): array
    {
        return $this->client->get('/v1/orders/'.urlencode($elimOrderId));
    }

    public function refreshOrder(string $elimOrderId): array
    {
        return $this->client->post('/v1/orders/'.urlencode($elimOrderId).'/refresh');
    }

    public function cancel(string $elimOrderId): array
    {
        return $this->client->post('/v1/orders/'.urlencode($elimOrderId).'/cancel');
    }

    /**
     * GET /v1/orders/{ORD id}/logistic-detail.
     * Taobao: package_id required. 1688: package_id optional (omit for every package). lang: vi|en only.
     */
    public function logisticDetail(string $elimOrderId, int|string|null $packageId = null, ?string $lang = null): array
    {
        $query = array_filter([
            'package_id' => $packageId !== null && $packageId !== '' ? (string) $packageId : null,
            'lang' => in_array($lang, ['vi', 'en'], true) ? $lang : null,
        ], fn (mixed $value): bool => $value !== null);

        return $this->client->get('/v1/orders/'.urlencode($elimOrderId).'/logistic-detail', $query);
    }

    public function purchasingWallet(): array
    {
        return $this->client->get('/v1/purchasing/wallet');
    }

    public function requestPayment(string $elimOrderId): array
    {
        return $this->client->post('/v1/purchasing/orders/'.urlencode($elimOrderId).'/request-payment');
    }

    /**
     * @deprecated Not in the official Elim OpenAPI spec (v1.1). Callers must tolerate 404/405.
     */
    public function cancelPaymentRequest(string $elimOrderId): array
    {
        return $this->client->post('/v1/purchasing/orders/'.urlencode($elimOrderId).'/cancel-payment-request');
    }

    /**
     * @deprecated Not in the official Elim OpenAPI spec (v1.1). Only used when payment mode is "confirm".
     */
    public function confirmPayment(string $elimOrderId): array
    {
        return $this->client->post('/v1/purchasing/orders/'.urlencode($elimOrderId).'/confirm');
    }

    /**
     * @deprecated Not in the official Elim OpenAPI spec (v1.1). Callers must tolerate 404/405.
     */
    public function paymentDetail(string $elimOrderId): array
    {
        return $this->client->get('/v1/purchasing/orders/'.urlencode($elimOrderId).'/payment');
    }

    public function purchasingTransactions(array $query = []): array
    {
        return $this->client->get('/v1/purchasing/wallet/transactions', $query);
    }

    /**
     * @deprecated Not in the official Elim OpenAPI spec (v1.1). Callers must tolerate 404/405.
     */
    public function exchangeRates(): array
    {
        return $this->client->get('/v1/purchasing/exchange-rates');
    }

    /**
     * True when Elim answered that the endpoint does not exist (undocumented endpoints).
     */
    public function isUnsupportedEndpointError(ElimRequestException $exception): bool
    {
        return in_array($exception->getCode(), [404, 405, 501], true);
    }

    public function isUnderReviewError(ElimRequestException $exception): bool
    {
        return $exception->getCode() === 409;
    }

    /**
     * @return array{
     *     status: ?string,
     *     payment_status: ?string,
     *     platform_payment_status: ?string,
     *     rejection_reason: ?string,
     *     updated_at: ?string,
     *     data: array
     * }
     */
    public function parseDetailResponse(array $response): array
    {
        $data = $response['data'] ?? $response;

        return [
            'status' => isset($response['status'])
                ? (string) $response['status']
                : (isset($data['status']) ? (string) $data['status'] : null),
            'payment_status' => isset($data['payment_status'])
                ? (string) $data['payment_status']
                : (isset($response['payment_status']) ? (string) $response['payment_status'] : null),
            'platform_payment_status' => isset($data['platform_payment_status'])
                ? (string) $data['platform_payment_status']
                : (isset($response['platform_payment_status']) ? (string) $response['platform_payment_status'] : null),
            'rejection_reason' => isset($data['rejection_reason'])
                ? (string) $data['rejection_reason']
                : (isset($response['rejection_reason']) ? (string) $response['rejection_reason'] : null),
            'updated_at' => isset($data['updated_at'])
                ? (string) $data['updated_at']
                : (isset($response['updated_at']) ? (string) $response['updated_at'] : null),
            'data' => is_array($data) ? $data : [],
        ];
    }

    public function isInsufficientBalanceError(ElimRequestException $exception): bool
    {
        $body = $exception->context()['body'] ?? [];

        return is_array($body) && ($body['error'] ?? '') === 'insufficient_balance';
    }

    /**
     * @return array{deficit: float, current_balance: float, frozen_balance: float, available_balance: float, required: float}
     */
    public function insufficientBalancePayload(ElimRequestException $exception): array
    {
        $body = $exception->context()['body'] ?? [];

        return [
            'deficit' => (float) ($body['deficit'] ?? 0),
            'current_balance' => (float) ($body['current_balance'] ?? 0),
            'frozen_balance' => (float) ($body['frozen_balance'] ?? 0),
            'available_balance' => (float) ($body['available_balance'] ?? 0),
            'required' => (float) ($body['required'] ?? 0),
        ];
    }
}
