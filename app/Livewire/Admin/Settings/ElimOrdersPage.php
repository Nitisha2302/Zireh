<?php

namespace App\Livewire\Admin\Settings;

use App\Exceptions\Elim\ElimException;
use App\Models\CustomerOrder;
use App\Models\UserCartItem;
use App\Services\Elim\ElimOrderApiService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Reconciles orders stored at Elim (GET /v1/orders, GET /v1/orders/stats) with local customer orders.
 * Data is fetched on demand (mount / Apply / paging) to avoid spending API requests on every re-render.
 */
#[Layout('layouts::admin', ['title' => 'Elim Orders'])]
class ElimOrdersPage extends Component
{
    public const PAGE_SIZE = 50;

    public string $status = '';

    public string $paymentStatus = '';

    public string $platform = '';

    public string $clientOrderId = '';

    public string $internalOrderId = '';

    public string $platformOrderId = '';

    public string $createdFrom = '';

    public string $createdTo = '';

    public int $page = 1;

    /** @var list<array<string, mixed>> */
    public array $orders = [];

    /** @var array<string, int|float|string> */
    public array $stats = [];

    /** @var array{total: ?int, page: int, size: int} */
    public array $pagination = ['total' => null, 'page' => 1, 'size' => self::PAGE_SIZE];

    /** @var list<array<string, mixed>> */
    public array $missingAtElim = [];

    public ?string $loadError = null;

    public function mount(ElimOrderApiService $api): void
    {
        $this->createdFrom = now()->subDays(30)->toDateString();
        $this->createdTo = now()->toDateString();

        $this->load($api);
    }

    public function applyFilters(ElimOrderApiService $api): void
    {
        $this->validate([
            'status' => ['nullable', 'string', 'max:60'],
            'paymentStatus' => ['nullable', 'string', 'max:60'],
            'platform' => ['nullable', 'in:taobao,alibaba'],
            'clientOrderId' => ['nullable', 'string', 'max:255'],
            'internalOrderId' => ['nullable', 'string', 'max:100'],
            'platformOrderId' => ['nullable', 'string', 'max:100'],
            'createdFrom' => ['nullable', 'date'],
            'createdTo' => ['nullable', 'date', 'after_or_equal:createdFrom'],
        ]);

        $this->page = 1;
        $this->load($api);
    }

    public function goToPage(int $page, ElimOrderApiService $api): void
    {
        $this->page = max(1, $page);
        $this->load($api);
    }

    public function load(ElimOrderApiService $api): void
    {
        $this->loadError = null;
        [$from, $to] = $this->range();

        try {
            $listResponse = $api->listOrders([
                'status' => $this->status,
                'payment_status' => $this->paymentStatus,
                'platform' => $this->platform,
                'client_order_id' => $this->clientOrderId,
                'internal_order_id' => $this->internalOrderId,
                'platform_order_id' => $this->platformOrderId,
                'created_from' => $from?->toISOString(),
                'created_to' => $to?->toISOString(),
                'page' => $this->page,
                'size' => self::PAGE_SIZE,
            ]);

            $statsResponse = $api->orderStats([
                'status' => $this->status,
                'payment_status' => $this->paymentStatus,
                'from' => $from?->toISOString(),
                'to' => $to?->toISOString(),
                'page' => 1,
                'size' => 1,
            ]);
        } catch (ElimException $exception) {
            $this->orders = [];
            $this->stats = [];
            $this->missingAtElim = [];
            $this->loadError = __('admin.elim_orders_load_failed', ['message' => $exception->getMessage()]);

            return;
        }

        $this->pagination = $api->extractPagination($listResponse, $this->page, self::PAGE_SIZE);
        $this->stats = $this->flattenStats($statsResponse);
        $this->orders = $this->withLocalMatches(array_map(
            fn (array $item): array => $this->normalizeOrder($item),
            $api->extractOrderItems($listResponse)
        ));
        $this->missingAtElim = $this->localOrdersMissingAtElim($from, $to);
    }

    public function render()
    {
        return view('livewire.admin.settings.elim-orders-page')
            ->title(__('admin.elim_orders'));
    }

    /**
     * Elim's list item shape is not documented; read the common field names defensively.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function normalizeOrder(array $item): array
    {
        $amount = $item['total_amount'] ?? $item['total_amount_cny'] ?? $item['amount'] ?? $item['goods_amount'] ?? null;

        return [
            'elim_order_id' => (string) ($item['id'] ?? $item['order_id'] ?? $item['internal_order_id'] ?? ''),
            'platform' => (string) ($item['platform'] ?? ''),
            'status' => (string) ($item['status'] ?? ''),
            'payment_status' => (string) ($item['payment_status'] ?? ''),
            'amount' => is_numeric($amount) ? (float) $amount : null,
            'client_order_id' => isset($item['client_order_id']) ? (string) $item['client_order_id'] : null,
            'platform_order_id' => isset($item['platform_order_id']) ? (string) $item['platform_order_id'] : null,
            'created_at' => isset($item['created_at']) ? (string) $item['created_at'] : null,
            'local_order_id' => null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     * @return list<array<string, mixed>>
     */
    protected function withLocalMatches(array $orders): array
    {
        $ids = array_values(array_filter(array_column($orders, 'elim_order_id')));

        $local = $ids === []
            ? collect()
            : CustomerOrder::query()->whereIn('elim_order_id', $ids)->pluck('id', 'elim_order_id');

        return array_map(function (array $order) use ($local): array {
            $order['local_order_id'] = $local[$order['elim_order_id']] ?? null;

            return $order;
        }, $orders);
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function localOrdersMissingAtElim(?Carbon $from, ?Carbon $to): array
    {
        // Only meaningful when the whole range fits on the current page and no narrowing filter is active.
        if ($this->status !== '' || $this->paymentStatus !== '' || $this->clientOrderId !== ''
            || $this->internalOrderId !== '' || $this->platformOrderId !== '' || $this->page !== 1
            || ($this->pagination['total'] !== null && $this->pagination['total'] > self::PAGE_SIZE)) {
            return [];
        }

        $returned = array_column($this->orders, 'elim_order_id');
        $platforms = match ($this->platform) {
            'taobao' => [UserCartItem::PLATFORM_TAOBAO],
            'alibaba' => [UserCartItem::PLATFORM_1688],
            default => [UserCartItem::PLATFORM_TAOBAO, UserCartItem::PLATFORM_1688],
        };

        return CustomerOrder::query()
            ->whereNotNull('elim_order_id')
            ->where('elim_order_id', '!=', '')
            ->where('is_demo_order', false)
            ->whereIn('platform', $platforms)
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to))
            ->whereNotIn('elim_order_id', $returned)
            ->latest()
            ->limit(50)
            ->get(['id', 'elim_order_id', 'platform', 'status', 'payment_status', 'created_at'])
            ->map(fn (CustomerOrder $order): array => [
                'id' => $order->id,
                'elim_order_id' => $order->elim_order_id,
                'platform' => $order->platform,
                'status' => $order->status,
                'payment_status' => $order->payment_status,
                'created_at' => $order->created_at?->toDateTimeString(),
            ])
            ->all();
    }

    /**
     * The stats response shape is not documented; show every top-level (or `data.*`) scalar number/string.
     *
     * @return array<string, int|float|string>
     */
    protected function flattenStats(array $response): array
    {
        $source = is_array($response['data'] ?? null) && ! array_is_list($response['data'])
            ? array_merge($response, $response['data'])
            : $response;

        $stats = [];

        foreach ($source as $key => $value) {
            if (in_array($key, ['data', 'items', 'orders', 'success', 'message', 'code', 'page', 'size'], true)) {
                continue;
            }

            if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
                $stats[Str::headline((string) $key)] = $value;
            } elseif (is_array($value) && ! array_is_list($value)) {
                foreach ($value as $subKey => $subValue) {
                    if (is_int($subValue) || is_float($subValue) || (is_string($subValue) && is_numeric($subValue))) {
                        $stats[Str::headline($key.' '.$subKey)] = $subValue;
                    }
                }
            }
        }

        return $stats;
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    protected function range(): array
    {
        return [
            $this->createdFrom !== '' ? Carbon::parse($this->createdFrom)->startOfDay() : null,
            $this->createdTo !== '' ? Carbon::parse($this->createdTo)->endOfDay() : null,
        ];
    }
}
