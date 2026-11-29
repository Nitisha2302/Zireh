<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\CustomerOrder;
use App\Models\Shipment;
use App\Services\Warehouse\ShipmentService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ChinaShipmentExportController extends Controller
{
    public function __invoke(Shipment $shipment, ShipmentService $shipmentService): StreamedResponse
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin')->user();
        $shipmentService->ensureChinaShipmentAccessible($admin, $shipment);

        $shipment->load([
            'orderStatus',
            'orders' => fn ($query) => $query
                ->with(['items', 'orderStatus', 'user', 'warehouse'])
                ->orderBy('id'),
        ]);

        $safeCode = Str::of((string) $shipment->shipment_code)
            ->replaceMatches('/[^A-Za-z0-9\-_]+/', '-')
            ->trim('-')
            ->value() ?: (string) $shipment->id;

        $filename = sprintf('shipment-%s-%s.csv', $safeCode, now()->format('Ymd'));

        return response()->streamDownload(function () use ($shipment): void {
            $handle = fopen('php://output', 'wb');
            if ($handle === false) {
                return;
            }

            // UTF-8 BOM so Microsoft Excel displays Chinese, Russian, and Tajik characters cleanly.
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'Shipment Code',
                'Shipment Status',
                'Order ID',
                'Elim Order ID',
                'Parcel Tracking ID',
                'Order Status',
                'Platform',
                'Product ID',
                'Product Title',
                'SKU ID',
                'Quantity',
                'Customer Name',
                'Customer Phone',
                'Destination Warehouse',
                'Created Date',
            ]);

            $shipmentStatus = $shipment->orderStatus?->name ?? (string) $shipment->status;

            /** @var CustomerOrder $order */
            foreach ($shipment->orders as $order) {
                $orderStatus = $order->orderStatus?->name ?? (string) $order->status;
                $warehouseName = $order->warehouse?->warehouse_name
                    ?? (string) data_get($order->warehouse_snapshot, 'warehouse_name', '');
                $createdAt = $order->created_at?->format('Y-m-d H:i:s') ?? '';

                if ($order->items->isEmpty()) {
                    fputcsv($handle, [
                        $shipment->shipment_code,
                        $shipmentStatus,
                        '#'.$order->id,
                        (string) ($order->elim_order_id ?? ''),
                        (string) ($order->parcel_tracking_id ?? ''),
                        $orderStatus,
                        strtoupper((string) $order->platform),
                        '',
                        '',
                        '',
                        0,
                        (string) ($order->user?->name ?? ''),
                        (string) ($order->user?->phone ?? ''),
                        $warehouseName,
                        $createdAt,
                    ]);

                    continue;
                }

                foreach ($order->items as $item) {
                    fputcsv($handle, [
                        $shipment->shipment_code,
                        $shipmentStatus,
                        '#'.$order->id,
                        (string) ($order->elim_order_id ?? ''),
                        (string) ($order->parcel_tracking_id ?? ''),
                        $orderStatus,
                        strtoupper((string) $order->platform),
                        (string) ($item->product_id ?? ''),
                        $item->resolvedTitle(),
                        (string) ($item->sku_id ?? ''),
                        (int) $item->quantity,
                        (string) ($order->user?->name ?? ''),
                        (string) ($order->user?->phone ?? ''),
                        $warehouseName,
                        $createdAt,
                    ]);
                }
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
