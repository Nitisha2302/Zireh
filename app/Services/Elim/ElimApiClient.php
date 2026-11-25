<?php

namespace App\Services\Elim;

use App\Exceptions\Elim\ElimRequestException;
use App\Models\ElimApiLog;
use App\Support\Elim\ElimApiConfig;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ElimApiClient
{
    public function __construct(
        private readonly ElimAuthService $authService,
        private readonly ElimApiConfig $config,
        private readonly ElimApiLogger $logger,
    ) {}

    public function get(string $uri, array $query = [], bool $authenticated = true): array
    {
        return $this->send('get', $uri, $query, $authenticated);
    }

    public function post(string $uri, array $payload = [], bool $authenticated = true): array
    {
        return $this->send('post', $uri, $payload, $authenticated);
    }

    public function patch(string $uri, array $payload = [], bool $authenticated = true): array
    {
        return $this->send('patch', $uri, $payload, $authenticated);
    }

    public function delete(string $uri, array $payload = [], bool $authenticated = true): array
    {
        return $this->send('delete', $uri, $payload, $authenticated);
    }

    public function upload(string $uri, UploadedFile $file, array $payload = []): array
    {
        $startedAt = microtime(true);
        $request = $this->request(true)
            ->asMultipart()
            ->attach('file', fopen($file->getRealPath(), 'r'), $file->getClientOriginalName());

        foreach ($payload as $key => $value) {
            $request = $request->attach($key, (string) $value);
        }

        $response = $request->post($uri);

        if ($response->status() === 401 && $this->canRefreshBearerToken()) {
            $this->authService->refreshAccessToken();

            $request = $this->request(true, forceBearer: true)
                ->asMultipart()
                ->attach('file', fopen($file->getRealPath(), 'r'), $file->getClientOriginalName());

            foreach ($payload as $key => $value) {
                $request = $request->attach($key, (string) $value);
            }

            $response = $request->post($uri);
        }

        $this->recordResponse(
            'post',
            $uri,
            array_merge($payload, ['file' => $file->getClientOriginalName()]),
            $response,
            $startedAt,
            ElimApiLog::SOURCE_UPLOAD
        );

        if (! $response->successful()) {
            $this->throwRequestException('post', $uri, $response->status(), $response->json());
        }

        return $response->json() ?? [];
    }

    private function send(string $method, string $uri, array $data = [], bool $authenticated = true): array
    {
        $startedAt = microtime(true);
        $response = $this->request($authenticated)->{$method}($uri, $data);

        if ($authenticated && $response->status() === 401 && $this->canRefreshBearerToken()) {
            $this->authService->refreshAccessToken();
            $response = $this->request(true, forceBearer: true)->{$method}($uri, $data);
        }

        $this->recordResponse($method, $uri, $data, $response, $startedAt);

        if (! $response->successful()) {
            $this->throwRequestException($method, $uri, $response->status(), $response->json());
        }

        return $response->json() ?? [];
    }

    private function canRefreshBearerToken(): bool
    {
        if ($this->config->apiKey() === null) {
            return true;
        }

        return $this->config->email() !== null && $this->config->password() !== null;
    }

    private function recordResponse(
        string $method,
        string $uri,
        ?array $requestPayload,
        Response $response,
        float $startedAt,
        string $source = ElimApiLog::SOURCE_API,
    ): void {
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        try {
            $this->logger->log(
                method: $method,
                endpoint: $uri,
                requestPayload: $requestPayload,
                responseBody: $response->json() ?? $response->body(),
                statusCode: $response->status(),
                isSuccessful: $response->successful(),
                durationMs: $durationMs,
                source: $source,
                errorMessage: $response->successful() ? null : $this->extractErrorMessage($response),
            );
        } catch (\Throwable $exception) {
            Log::warning('Failed to persist Elim API log.', [
                'endpoint' => $uri,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function extractErrorMessage(Response $response): ?string
    {
        $body = $response->json();

        if (! is_array($body)) {
            return $response->body() ?: null;
        }

        return self::messageFromBody($body);
    }

    private function request(bool $authenticated, bool $forceBearer = false): PendingRequest
    {
        $request = Http::baseUrl($this->baseUrl())
            ->acceptJson()
            ->timeout($this->config->timeout())
            ->retry(
                $this->config->retries(),
                $this->config->retrySleep(),
                fn (\Throwable $exception): bool => self::isRetryable($exception),
                throw: false
            );

        if ($authenticated) {
            $apiKey = $this->config->apiKey();

            if (! $forceBearer && $apiKey !== null) {
                $request = $request->withHeaders(['x-api-key' => $apiKey]);
            } else {
                $request = $request->withToken($this->authService->accessToken());
            }
        }

        return $request;
    }

    /**
     * Only transient failures are retried: connection errors, 429 rate limit and 5xx.
     * 4xx responses (invalid payload, 404, 409 under review, 422 rejected) are final.
     */
    public static function isRetryable(\Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if ($exception instanceof RequestException) {
            $status = $exception->response->status();

            return $status === 429 || $status >= 500;
        }

        return false;
    }

    private function throwRequestException(string $method, string $uri, int $status, mixed $body): never
    {
        Log::warning('ELIM API request failed.', [
            'method' => strtoupper($method),
            'uri' => $uri,
            'status' => $status,
            'body' => $body,
        ]);

        throw new ElimRequestException(self::messageFromBody($body) ?? 'ELIM API request failed.', $status, context: [
            'method' => strtoupper($method),
            'uri' => $uri,
            'status' => $status,
            'body' => $body,
        ]);
    }

    /**
     * Human-readable Elim error (`message` string/array or `error`), when the body has one.
     */
    public static function messageFromBody(mixed $body): ?string
    {
        if (! is_array($body)) {
            return null;
        }

        $message = $body['message'] ?? null;

        if (is_array($message)) {
            $message = implode(' ', array_filter(array_map(
                fn (mixed $item): string => is_scalar($item) ? (string) $item : '',
                $message
            )));
        }

        if (is_string($message) && trim($message) !== '') {
            return trim($message);
        }

        $error = $body['error'] ?? null;

        return is_string($error) && trim($error) !== '' ? trim($error) : null;
    }

    private function baseUrl(): string
    {
        return $this->config->baseUrl();
    }
}
