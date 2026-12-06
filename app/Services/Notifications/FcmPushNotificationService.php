<?php

namespace App\Services\Notifications;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FcmPushNotificationService
{
    private const FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const OAUTH_TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public function isConfigured(): bool
    {
        if (! (bool) config('services.firebase.enabled', true)) {
            return false;
        }

        $credentials = $this->resolveCredentials();

        return $credentials !== null
            && $credentials['project_id'] !== ''
            && $credentials['client_email'] !== ''
            && $credentials['private_key'] !== '';
    }

    /**
     * Send multiple FCM HTTP v1 notifications concurrently in batches.
     *
     * @param  list<array{
     *     key: int|string,
     *     token: string,
     *     title: string,
     *     body: string,
     *     data?: array<string, string>
     * }>  $messages
     * @return array<int|string, bool> Map of message key => delivery success
     */
    public function sendBatch(array $messages): array
    {
        if ($messages === []) {
            return [];
        }

        $outcomes = [];
        foreach ($messages as $msg) {
            $outcomes[$msg['key']] = false;
        }

        if (! $this->isConfigured()) {
            return $outcomes;
        }

        $credentials = $this->resolveCredentials();
        if ($credentials === null) {
            return $outcomes;
        }

        $accessToken = $this->fetchAccessToken($credentials);
        if ($accessToken === null) {
            return $outcomes;
        }

        $endpoint = sprintf(
            'https://fcm.googleapis.com/v1/projects/%s/messages:send',
            $credentials['project_id']
        );

        foreach (array_chunk($messages, 50) as $chunk) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($chunk, $endpoint, $accessToken): void {
                    foreach ($chunk as $msg) {
                        $stringData = [];
                        foreach (($msg['data'] ?? []) as $k => $v) {
                            $stringData[(string) $k] = (string) $v;
                        }

                        $payload = [
                            'message' => [
                                'token' => $msg['token'],
                                'notification' => [
                                    'title' => $msg['title'],
                                    'body' => $msg['body'],
                                ],
                                'data' => $stringData,
                            ],
                        ];

                        $pool->as((string) $msg['key'])
                            ->withToken($accessToken)
                            ->acceptJson()
                            ->timeout(10)
                            ->post($endpoint, $payload);
                    }
                });

                foreach ($chunk as $msg) {
                    $poolKey = (string) $msg['key'];
                    $response = $responses[$poolKey] ?? null;

                    if ($response instanceof Response && $response->successful()) {
                        $outcomes[$msg['key']] = true;

                        continue;
                    }

                    $errorSummary = $response instanceof Response
                        ? sprintf('HTTP %d: %s', $response->status(), mb_strimwidth($response->body(), 0, 200, '…'))
                        : ($response instanceof \Throwable ? $response->getMessage() : 'Unknown response');

                    Log::warning('FCM push notification delivery failed.', [
                        'key' => $msg['key'],
                        'error' => $errorSummary,
                    ]);
                }
            } catch (\Throwable $exception) {
                Log::warning('FCM push batch failed.', [
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return $outcomes;
    }

    /**
     * @return array{project_id: string, client_email: string, private_key: string}|null
     */
    protected function resolveCredentials(): ?array
    {
        $projectId = trim((string) config('services.firebase.project_id', ''));
        $clientEmail = trim((string) config('services.firebase.client_email', ''));
        $privateKey = (string) config('services.firebase.private_key', '');

        if ($clientEmail !== '' && $privateKey !== '' && $projectId !== '') {
            return [
                'project_id' => $projectId,
                'client_email' => $clientEmail,
                'private_key' => str_replace('\n', "\n", $privateKey),
            ];
        }

        $path = trim((string) config('services.firebase.credentials_path', ''));
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded)) {
            return null;
        }

        $resolvedProject = trim((string) ($decoded['project_id'] ?? $projectId));
        $resolvedEmail = trim((string) ($decoded['client_email'] ?? ''));
        $resolvedKey = str_replace('\n', "\n", (string) ($decoded['private_key'] ?? ''));

        if ($resolvedProject === '' || $resolvedEmail === '' || $resolvedKey === '') {
            return null;
        }

        return [
            'project_id' => $resolvedProject,
            'client_email' => $resolvedEmail,
            'private_key' => $resolvedKey,
        ];
    }

    /**
     * @param  array{project_id: string, client_email: string, private_key: string}  $credentials
     */
    protected function fetchAccessToken(array $credentials): ?string
    {
        $cacheKey = 'firebase:fcm:access_token:'.md5($credentials['project_id'].'|'.$credentials['client_email']);

        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $jwt = $this->createSignedJwt($credentials['client_email'], $credentials['private_key']);
        if ($jwt === null) {
            return null;
        }

        try {
            $response = Http::asForm()
                ->timeout(10)
                ->post(self::OAUTH_TOKEN_URL, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ]);

            if (! $response->successful()) {
                Log::warning('Failed to obtain Google OAuth token for FCM.', [
                    'status' => $response->status(),
                    'body' => mb_strimwidth($response->body(), 0, 200, '…'),
                ]);

                return null;
            }

            $token = (string) ($response->json('access_token') ?? '');
            if ($token === '') {
                return null;
            }

            $expiresIn = max(120, (int) ($response->json('expires_in') ?? 3600) - 300);
            Cache::put($cacheKey, $token, $expiresIn);

            return $token;
        } catch (\Throwable $exception) {
            Log::warning('FCM OAuth token request threw an exception.', [
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    protected function createSignedJwt(string $clientEmail, string $privateKey): ?string
    {
        if (! function_exists('openssl_sign')) {
            Log::warning('PHP OpenSSL extension is required for FCM OAuth2 JWT signing.');

            return null;
        }

        $now = time();
        $header = $this->base64UrlEncode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $this->base64UrlEncode((string) json_encode([
            'iss' => $clientEmail,
            'scope' => self::FCM_SCOPE,
            'aud' => self::OAUTH_TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        $unsignedToken = $header.'.'.$claims;
        $signature = '';

        $signed = @openssl_sign($unsignedToken, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        if (! $signed) {
            Log::warning('Failed to sign FCM service account JWT.');

            return null;
        }

        return $unsignedToken.'.'.$this->base64UrlEncode($signature);
    }

    protected function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
