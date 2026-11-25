<?php

namespace App\Services\Order;

use App\Exceptions\Elim\ElimRequestException;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderRefund;
use App\Models\User;
use App\Models\UserCartItem;
use App\Services\Elim\ElimRefundApiService;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Customer-facing wrapper around the Elim Refunds API.
 *
 * Every call is scoped to an order the customer owns; `order_id` is always the order's Elim ORD id,
 * injected server-side so the app can never target another customer's order.
 */
class OrderRefundService
{
    public function __construct(
        private readonly ElimRefundApiService $refunds,
    ) {}

    public function options(User $user, CustomerOrder $order, array $query): array
    {
        $this->assertEligible($user, $order);

        $query = array_merge($query, ['order_id' => $order->elim_order_id]);

        return $this->call(fn (): array => $this->refunds->options($query));
    }

    public function uploadEvidence(User $user, CustomerOrder $order, UploadedFile $file): array
    {
        $this->assertEligible($user, $order);

        return $this->call(fn (): array => $this->refunds->uploadEvidence($order->elim_order_id, $file));
    }

    public function create(User $user, CustomerOrder $order, array $payload): CustomerOrderRefund
    {
        $this->assertEligible($user, $order);

        $payload = array_merge($payload, ['order_id' => $order->elim_order_id]);
        $response = $this->call(fn (): array => $this->refunds->create($payload));
        $data = $this->unwrap($response);

        return CustomerOrderRefund::query()->create([
            'customer_order_id' => $order->id,
            'user_id' => $user->id,
            'elim_refund_id' => $this->extractRefundId($data),
            'status' => $this->extractStatus($data),
            'request_payload' => $payload,
            'last_payload' => $data,
        ]);
    }

    /**
     * Local refund records for the order, refreshed from Elim when possible.
     *
     * @return list<array<string, mixed>>
     */
    public function listForOrder(User $user, CustomerOrder $order): array
    {
        $this->assertOwnership($user, $order);

        return $order->refunds()
            ->latest()
            ->get()
            ->map(fn (CustomerOrderRefund $refund): array => $this->syncSilently($refund)->toApiArray())
            ->values()
            ->all();
    }

    public function show(User $user, CustomerOrderRefund $refund): CustomerOrderRefund
    {
        $this->assertRefundOwnership($user, $refund);
        $elimId = $this->requireElimRefundId($refund);

        $data = $this->unwrap($this->call(fn (): array => $this->refunds->find($elimId)));

        return $this->storeLatest($refund, $data);
    }

    public function cancel(User $user, CustomerOrderRefund $refund): CustomerOrderRefund
    {
        $this->assertRefundOwnership($user, $refund);
        $elimId = $this->requireElimRefundId($refund);

        $data = $this->unwrap($this->call(fn (): array => $this->refunds->cancel($elimId), conflictMessage: __('api.refund_cannot_cancel')));

        return $this->storeLatest($refund, $data, fallbackStatus: 'cancelled');
    }

    public function returnOptions(User $user, CustomerOrderRefund $refund): array
    {
        $this->assertRefundOwnership($user, $refund);
        $elimId = $this->requireElimRefundId($refund);

        return $this->unwrap($this->call(fn (): array => $this->refunds->returnOptions($elimId)));
    }

    public function returnShipment(User $user, CustomerOrderRefund $refund, array $payload): CustomerOrderRefund
    {
        $this->assertRefundOwnership($user, $refund);
        $elimId = $this->requireElimRefundId($refund);

        $data = $this->unwrap($this->call(fn (): array => $this->refunds->returnShipment($elimId, $payload)));

        return $this->storeLatest($refund, $data);
    }

    /**
     * Map Elim refund errors (spec: 409 already open / can no longer be cancelled, 422 not available / not allowed).
     */
    protected function call(callable $callback, ?string $conflictMessage = null): array
    {
        try {
            return $callback();
        } catch (ElimRequestException $exception) {
            $elimMessage = $exception->getMessage() !== 'ELIM API request failed.' ? $exception->getMessage() : null;

            $message = match ($exception->getCode()) {
                409 => $conflictMessage ?? __('api.refund_already_open'),
                404 => __('api.refund_not_found'),
                422 => $elimMessage ?? __('api.refund_not_allowed'),
                default => $elimMessage ?? $exception->getMessage(),
            };

            throw ValidationException::withMessages(['refund' => [$message]]);
        }
    }

    protected function syncSilently(CustomerOrderRefund $refund): CustomerOrderRefund
    {
        if (! $refund->elim_refund_id) {
            return $refund;
        }

        try {
            return $this->storeLatest($refund, $this->unwrap($this->refunds->find($refund->elim_refund_id)));
        } catch (ElimRequestException) {
            return $refund;
        }
    }

    protected function storeLatest(CustomerOrderRefund $refund, array $data, ?string $fallbackStatus = null): CustomerOrderRefund
    {
        $refund->update([
            'elim_refund_id' => $refund->elim_refund_id ?: $this->extractRefundId($data),
            'status' => $this->extractStatus($data) ?? $fallbackStatus ?? $refund->status,
            'last_payload' => $data !== [] ? $data : $refund->last_payload,
        ]);

        return $refund->fresh();
    }

    protected function unwrap(array $response): array
    {
        return is_array($response['data'] ?? null) ? $response['data'] : $response;
    }

    protected function extractRefundId(array $data): ?string
    {
        $id = $data['id'] ?? $data['refund_id'] ?? $data['refundId'] ?? null;

        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }

    protected function extractStatus(array $data): ?string
    {
        $status = $data['status'] ?? $data['refund_status'] ?? null;

        return is_string($status) && $status !== '' ? $status : null;
    }

    protected function requireElimRefundId(CustomerOrderRefund $refund): string
    {
        if (! $refund->elim_refund_id) {
            throw ValidationException::withMessages(['refund' => [__('api.refund_not_found')]]);
        }

        return $refund->elim_refund_id;
    }

    protected function assertEligible(User $user, CustomerOrder $order): void
    {
        $this->assertOwnership($user, $order);

        if (
            $order->platform === UserCartItem::PLATFORM_JD
            || $order->is_demo_order
            || empty($order->elim_order_id)
        ) {
            throw ValidationException::withMessages(['refund' => [__('api.refund_order_not_eligible')]]);
        }
    }

    protected function assertOwnership(User $user, CustomerOrder $order): void
    {
        if ((int) $order->user_id !== (int) $user->id) {
            throw ValidationException::withMessages(['order' => [__('api.order_not_found')]]);
        }
    }

    protected function assertRefundOwnership(User $user, CustomerOrderRefund $refund): void
    {
        if ((int) $refund->user_id !== (int) $user->id) {
            throw ValidationException::withMessages(['refund' => [__('api.refund_not_found')]]);
        }
    }
}
