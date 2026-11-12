<?php

namespace Database\Seeders;

use App\Helpers\SettingHelper;
use App\Models\Setting;
use App\Support\Elim\ElimWarehouseAddress;
use Illuminate\Database\Seeder;

class CompanySettingsSeeder extends Seeder
{
    public function run(): void
    {
        Setting::updateOrCreate(
            ['key' => 'company_name'],
            ['value' => SettingHelper::DEFAULT_COMPANY_NAME]
        );

        Setting::updateOrCreate(
            ['key' => ElimWarehouseAddress::SETTING_KEY],
            ['value' => json_encode(ElimWarehouseAddress::DEFAULT_RECEIVER_ADDRESS, JSON_UNESCAPED_UNICODE)]
        );

        SettingHelper::clearCache();
    }
}
