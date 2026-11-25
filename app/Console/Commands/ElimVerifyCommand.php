<?php

namespace App\Console\Commands;

use App\Exceptions\Elim\ElimException;
use App\Services\Elim\ElimApiClient;
use Illuminate\Console\Command;

/**
 * Read-only live check of the Elim integration against the official OpenAPI spec (v1.1).
 *
 * Only GET endpoints the spec marks free / "does not incur API charges" are called. Never creates orders,
 * payments, refunds or webhooks. Every call goes through ElimApiClient, so it is also visible in Elim API Logs.
 */
class ElimVerifyCommand extends Command
{
    public const DEFAULT_UNSHORTEN_URL = 'https://item.taobao.com/item.htm?id=0&mi_id=00001FytFYNOB4J7gKoO3GJXat6dV1fVdYUmaC3fTn34vug';

    protected $signature = 'elim:verify {--url= : Link used for the free unshorten check (defaults to the spec example link)}';

    protected $description = 'Read-only live check of the Elim API (free / no-charge GET endpoints only)';

    public function handle(ElimApiClient $client): int
    {
        $checks = [
            [
                'name' => 'Auth + plan status',
                'uri' => '/v1/me/plan-status',
                'query' => [],
                'required' => ['subscription', 'usage', 'credit_balance', 'days_remaining'],
            ],
            [
                'name' => 'Purchasing wallet',
                'uri' => '/v1/purchasing/wallet',
                'query' => [],
                'required' => ['balance', 'frozen_balance', 'available_balance', 'total_deposited', 'total_spent', 'updated_at'],
            ],
            [
                'name' => 'Wallet transactions',
                'uri' => '/v1/purchasing/wallet/transactions',
                'query' => ['page' => 1, 'size' => 1],
                'required' => ['total', 'page', 'size', 'items'],
            ],
            [
                'name' => 'Webhooks',
                'uri' => '/v1/webhooks',
                'query' => [],
                'required' => [],
                'webhooks' => true,
            ],
            [
                'name' => 'Unshorten (free call)',
                'uri' => '/v1/utils/unshorten',
                'query' => ['url' => (string) ($this->option('url') ?: self::DEFAULT_UNSHORTEN_URL)],
                'required' => ['success', 'final_url', 'product_id'],
            ],
        ];

        $rows = [];
        $failed = 0;

        foreach ($checks as $check) {
            $started = microtime(true);
            $status = 200;
            $notes = [];

            try {
                $response = $client->get($check['uri'], $check['query']);
                $data = is_array($response['data'] ?? null) && ! array_is_list($response['data']) ? $response['data'] : $response;

                $missing = array_values(array_filter(
                    $check['required'],
                    fn (string $key): bool => ! array_key_exists($key, $data)
                ));

                $ok = $missing === [];

                if (! $ok) {
                    $notes[] = 'missing spec keys: '.implode(', ', $missing);
                }

                if ($check['webhooks'] ?? false) {
                    $notes[] = $this->webhookNote($response);
                }
            } catch (ElimException $exception) {
                $ok = false;
                $status = $exception->getCode() ?: 0;
                $notes[] = $exception->getMessage();
            }

            if (! $ok) {
                $failed++;
            }

            $rows[] = [
                $check['name'],
                'GET '.$check['uri'],
                (string) $status,
                (string) (int) round((microtime(true) - $started) * 1000),
                $ok ? 'PASS' : 'FAIL',
                implode(' | ', array_filter($notes)),
            ];
        }

        $this->table(['Check', 'Endpoint', 'HTTP', 'ms', 'Result', 'Notes'], $rows);

        if ($failed > 0) {
            $this->error("{$failed} of ".count($checks).' Elim checks failed.');

            return self::FAILURE;
        }

        $this->info('All '.count($checks).' Elim checks passed (read-only, no charges).');

        return self::SUCCESS;
    }

    protected function webhookNote(array $response): string
    {
        $expected = route('webhooks.elim');
        $items = $response['data'] ?? $response['items'] ?? $response;
        $items = is_array($items) && array_is_list($items) ? $items : (is_array($items['items'] ?? null) ? $items['items'] : []);

        $urls = array_values(array_filter(array_map(
            fn (mixed $item): ?string => is_array($item) && is_string($item['url'] ?? null) ? $item['url'] : null,
            $items
        )));

        if ($urls === []) {
            return 'WARNING: no webhook registered (payment.updated will not arrive). Register it in Admin → Elim API Settings.';
        }

        return in_array($expected, $urls, true)
            ? 'webhook registered: '.$expected
            : 'WARNING: registered URL(s) '.implode(', ', $urls).' do not match '.$expected;
    }
}
