<?php

namespace App\Livewire\Admin\Settings;

use App\Models\Setting;
use App\Services\Wallet\DeliveryCashbackService;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts::admin', ['title' => 'Cashback Settings'])]
class CashbackSettingsPage extends Component
{
    public bool $cashback_enabled = true;

    public string $cashback_percentage = '1';

    public string $cashback_min_delivery_tjs = '0';

    public string $cashback_max_per_order_tjs = '0';

    public bool $cashback_apply_on_cash = true;

    public function mount(DeliveryCashbackService $cashbackService): void
    {
        $settings = $cashbackService->settings();

        $this->cashback_enabled = $settings['enabled'];
        $this->cashback_percentage = (string) $settings['percentage'];
        $this->cashback_min_delivery_tjs = (string) $settings['min_delivery_tjs'];
        $this->cashback_max_per_order_tjs = (string) $settings['max_per_order_tjs'];
        $this->cashback_apply_on_cash = $settings['apply_on_cash'];
    }

    public function save(DeliveryCashbackService $cashbackService): void
    {
        $this->validate([
            'cashback_enabled' => ['boolean'],
            'cashback_percentage' => ['required', 'numeric', 'min:0', 'max:100'],
            'cashback_min_delivery_tjs' => ['required', 'numeric', 'min:0'],
            'cashback_max_per_order_tjs' => ['required', 'numeric', 'min:0'],
            'cashback_apply_on_cash' => ['boolean'],
        ]);

        Setting::setValue(DeliveryCashbackService::SETTING_ENABLED, $this->cashback_enabled ? '1' : '0');
        Setting::setValue(
            DeliveryCashbackService::SETTING_PERCENTAGE,
            number_format((float) $this->cashback_percentage, 2, '.', '')
        );
        Setting::setValue(
            DeliveryCashbackService::SETTING_MIN_DELIVERY_TJS,
            number_format((float) $this->cashback_min_delivery_tjs, 2, '.', '')
        );
        Setting::setValue(
            DeliveryCashbackService::SETTING_MAX_PER_ORDER_TJS,
            number_format((float) $this->cashback_max_per_order_tjs, 2, '.', '')
        );
        Setting::setValue(DeliveryCashbackService::SETTING_APPLY_ON_CASH, $this->cashback_apply_on_cash ? '1' : '0');

        $settings = $cashbackService->settings();
        $this->cashback_enabled = $settings['enabled'];
        $this->cashback_percentage = (string) $settings['percentage'];
        $this->cashback_min_delivery_tjs = (string) $settings['min_delivery_tjs'];
        $this->cashback_max_per_order_tjs = (string) $settings['max_per_order_tjs'];
        $this->cashback_apply_on_cash = $settings['apply_on_cash'];

        flash()->success(__('admin.cashback_settings_saved'));
    }

    public function render()
    {
        $pct = max(0.0, (float) $this->cashback_percentage);
        $max = max(0.0, (float) $this->cashback_max_per_order_tjs);
        $example = $this->cashback_enabled ? round(100 * ($pct / 100), 2) : 0.0;

        if ($this->cashback_enabled && $max > 0) {
            $example = min($example, $max);
        }

        return view('livewire.admin.settings.cashback-settings-page', [
            'exampleCashbackTjs' => round($example, 2),
        ])->title(__('admin.cashback_settings'));
    }
}
