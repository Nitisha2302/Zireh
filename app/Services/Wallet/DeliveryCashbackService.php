<?php

namespace App\Services\Wallet;

use App\Helpers\SettingHelper;
use App\Models\CustomerOrder;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;

class DeliveryCashbackService
{
    public const SETTING_ENABLED = 'cashback_enabled';

    public const SETTING_PERCENTAGE = 'cashback_percentage';

    public const SETTING_MIN_DELIVERY_TJS = 'cashback_min_delivery_tjs';

    public const SETTING_MAX_PER_ORDER_TJS = 'cashback_max_per_order_tjs';

    public const SETTING_APPLY_ON_CASH = 'cashback_apply_on_cash';

    public const DEFAULT_PERCENTAGE = 1.0;

    public function __construct(
        protected WalletService $walletService,
    ) {}

    /**
     * @return array{
     *     enabled: bool,
     *     percentage: float,
     *     min_delivery_tjs: float,
     *     max_per_order_tjs: float,
     *     apply_on_cash: bool
     * }
     */
    public function settings(): array
    {
        $enabledRaw = SettingHelper::get(self::SETTING_ENABLED, '1');
        $percentageRaw = SettingHelper::get(self::SETTING_PERCENTAGE, (string) self::DEFAULT_PERCENTAGE);
        $minRaw = SettingHelper::get(self::SETTING_MIN_DELIVERY_TJS, '0');
        $maxRaw = SettingHelper::get(self::SETTING_MAX_PER_ORDER_TJS, '0');
        $applyOnCashRaw = SettingHelper::get(self::SETTING_APPLY_ON_CASH, '1');

        return [
            'enabled' => filter_var($enabledRaw, FILTER_VALIDATE_BOOLEAN),
            'percentage' => max(0.0, round((float) $percentageRaw, 2)),
            'min_delivery_tjs' => max(0.0, round((float) $minRaw, 2)),
            'max_per_order_tjs' => max(0.0, round((float) $maxRaw, 2)),
            'apply_on_cash' => filter_var($applyOnCashRaw, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * Calculate expected cashback for a delivery fee amount in TJS.
     *
     * @return array{
     *     enabled: bool,
     *     eligible: bool,
     *     percentage: float,
     *     amount_tjs: float
     * }
     */
    public function calculateForAmount(float $deliveryAmountTjs, ?string $paymentMethod = null): array
    {
        $config = $this->settings();
        $percentage = $config['percentage'];

        if (! $config['enabled'] || $percentage <= 0 || $deliveryAmountTjs <= 0) {
            return [
                'enabled' => $config['enabled'],
                'eligible' => false,
                'percentage' => $percentage,
                'amount_tjs' => 0.0,
            ];
        }

        if ($paymentMethod === 'cash' && ! $config['apply_on_cash']) {
            return [
                'enabled' => $config['enabled'],
                'eligible' => false,
                'percentage' => $percentage,
                'amount_tjs' => 0.0,
            ];
        }

        if ($config['min_delivery_tjs'] > 0 && $deliveryAmountTjs < $config['min_delivery_tjs']) {
            return [
                'enabled' => $config['enabled'],
                'eligible' => false,
                'percentage' => $percentage,
                'amount_tjs' => 0.0,
            ];
        }

        $cashback = round($deliveryAmountTjs * ($percentage / 100), 2);

        if ($config['max_per_order_tjs'] > 0) {
            $cashback = min($cashback, $config['max_per_order_tjs']);
        }

        $cashback = round($cashback, 2);

        return [
            'enabled' => $config['enabled'],
            'eligible' => $cashback > 0,
            'percentage' => $percentage,
            'amount_tjs' => $cashback,
        ];
    }

    /**
     * @return array{
     *     enabled: bool,
     *     percentage: float,
     *     estimated_amount_tjs: float,
     *     awarded_amount_tjs: float,
     *     awarded: bool,
     *     awarded_at: mixed,
     *     wallet_transaction_id: ?int
     * }
     */
    public function previewForOrder(CustomerOrder $order, ?string $paymentMethod = null): array
    {
        $config = $this->settings();
        $awarded = $order->hasReceivedCashback();

        if ($awarded) {
            return [
                'enabled' => $config['enabled'],
                'percentage' => (float) ($order->cashback_percentage ?? $config['percentage']),
                'estimated_amount_tjs' => (float) ($order->cashback_amount_tjs ?? 0),
                'awarded_amount_tjs' => (float) ($order->cashback_amount_tjs ?? 0),
                'awarded' => true,
                'awarded_at' => $order->cashback_awarded_at,
                'wallet_transaction_id' => $order->cashback_wallet_transaction_id,
            ];
        }

        $deliveryFee = (float) ($order->pickup_shipping_fee_tjs ?? 0);
        $calculation = $this->calculateForAmount($deliveryFee, $paymentMethod);

        return [
            'enabled' => $calculation['enabled'],
            'percentage' => $calculation['percentage'],
            'estimated_amount_tjs' => $calculation['amount_tjs'],
            'awarded_amount_tjs' => 0.0,
            'awarded' => false,
            'awarded_at' => null,
            'wallet_transaction_id' => null,
        ];
    }

    /**
     * Credit delivery cashback once per order inside a pessimistic lock.
     */
    public function awardForDeliveryPayment(
        CustomerOrder $order,
        ?float $paidAmountTjs = null,
        ?string $paymentMethod = null
    ): ?WalletTransaction {
        return DB::transaction(function () use ($order, $paidAmountTjs, $paymentMethod): ?WalletTransaction {
            $lockedOrder = CustomerOrder::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder || $lockedOrder->hasReceivedCashback() || ! $lockedOrder->user_id) {
                return null;
            }

            $deliveryAmount = $paidAmountTjs !== null
                ? round($paidAmountTjs, 2)
                : $lockedOrder->pickupPaymentAmountTjs();

            $resolvedMethod = $paymentMethod ?? $lockedOrder->pickup_payment_method;
            $calculation = $this->calculateForAmount($deliveryAmount, $resolvedMethod);

            if (! $calculation['eligible'] || $calculation['amount_tjs'] <= 0) {
                return null;
            }

            $cashbackAmount = $calculation['amount_tjs'];
            $percentage = $calculation['percentage'];

            $description = sprintf(
                'Delivery cashback (%.2f%%) for order #%d (%.2f TJS)',
                $percentage,
                $lockedOrder->id,
                $deliveryAmount
            );

            $transaction = $this->walletService->creditDeliveryCashback(
                $lockedOrder,
                $cashbackAmount,
                $description
            );

            $lockedOrder->update([
                'cashback_percentage' => $percentage,
                'cashback_amount_tjs' => $cashbackAmount,
                'cashback_wallet_transaction_id' => $transaction->id,
                'cashback_awarded_at' => now(),
            ]);

            $order->setRawAttributes($lockedOrder->getAttributes(), true);

            return $transaction;
        });
    }
}
