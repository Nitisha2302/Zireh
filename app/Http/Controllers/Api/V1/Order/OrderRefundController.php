<?php

namespace App\Http\Controllers\Api\V1\Order;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Api\V1\Order\RefundEvidenceRequest;
use App\Http\Requests\Api\V1\Order\RefundOptionsRequest;
use App\Http\Requests\Api\V1\Order\RefundPayloadRequest;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderRefund;
use App\Services\Order\OrderRefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Customer refund flow backed by the Elim Refunds API (Taobao / 1688 orders only).
 */
class OrderRefundController extends ApiController
{
    public function __construct(
        protected OrderRefundService $refundService,
    ) {}

    public function options(RefundOptionsRequest $request, CustomerOrder $order): JsonResponse
    {
        $options = $this->refundService->options($request->user(), $order, $request->passthroughQuery());

        return $this->successResponse($options['data'] ?? $options, __('api.refund_options_fetched'));
    }

    public function evidence(RefundEvidenceRequest $request, CustomerOrder $order): JsonResponse
    {
        $result = $this->refundService->uploadEvidence($request->user(), $order, $request->file('file'));

        return $this->successResponse($result['data'] ?? $result, __('api.refund_evidence_uploaded'), 201);
    }

    public function store(RefundPayloadRequest $request, CustomerOrder $order): JsonResponse
    {
        $refund = $this->refundService->create($request->user(), $order, $request->passthroughPayload());

        return $this->successResponse($refund->toApiArray(), __('api.refund_created'), 201);
    }

    public function index(Request $request, CustomerOrder $order): JsonResponse
    {
        return $this->successResponse(
            ['refunds' => $this->refundService->listForOrder($request->user(), $order)],
            __('api.refunds_listed')
        );
    }

    public function show(Request $request, CustomerOrderRefund $refund): JsonResponse
    {
        $refund = $this->refundService->show($request->user(), $refund);

        return $this->successResponse($refund->toApiArray(), __('api.refund_fetched'));
    }

    public function cancel(Request $request, CustomerOrderRefund $refund): JsonResponse
    {
        $refund = $this->refundService->cancel($request->user(), $refund);

        return $this->successResponse($refund->toApiArray(), __('api.refund_cancelled'));
    }

    public function returnOptions(Request $request, CustomerOrderRefund $refund): JsonResponse
    {
        return $this->successResponse(
            $this->refundService->returnOptions($request->user(), $refund),
            __('api.refund_return_options_fetched')
        );
    }

    public function returnShipment(RefundPayloadRequest $request, CustomerOrderRefund $refund): JsonResponse
    {
        $refund = $this->refundService->returnShipment($request->user(), $refund, $request->passthroughPayload());

        return $this->successResponse($refund->toApiArray(), __('api.refund_return_shipment_declared'));
    }
}
