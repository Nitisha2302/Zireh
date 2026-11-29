<?php

namespace App\Support\Elim;

use App\Helpers\SettingHelper;
use App\Models\ChinaWarehouse;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ElimWarehouseAddress
{
    public const SETTING_KEY = 'elim_receiver_address';

    /**
     * Default China receiver address (Yiwu warehouse) used for Elim order preview/create.
     *
     * @var array<string, string>
     */
    public const DEFAULT_RECEIVER_ADDRESS = [
        'name' => 'Shamshod',
        'phone' => '19558476800',
        'mobile' => '15214704944',
        'province' => '浙江省',
        'city' => '金华市',
        'area' => '义乌市',
        'town' => '后宅街道',
        'address' => '群英路4号多乐玩具厂内3号楼1楼',
    ];

    /**
     * Key order expected by Elim `receiver_address`.
     *
     * @var list<string>
     */
    public const FIELD_ORDER = ['name', 'phone', 'mobile', 'province', 'city', 'area', 'town', 'address'];

    public static function get(): array
    {
        if (Schema::hasTable('china_warehouses')) {
            $defaultWarehouse = ChinaWarehouse::defaultActive();

            if ($defaultWarehouse !== null) {
                return $defaultWarehouse->toElimReceiverAddress();
            }
        }

        $raw = SettingHelper::get(self::SETTING_KEY);

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);

            if (is_array($decoded)) {
                return self::normalize($decoded);
            }
        }

        if (is_array($raw)) {
            return self::normalize($raw);
        }

        throw ValidationException::withMessages([
            'receiver_address' => [__('api.elim_warehouse_address_missing')],
        ]);
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array<string, string>
     */
    public static function normalize(array $address): array
    {
        $normalized = [];

        foreach (self::FIELD_ORDER as $field) {
            $value = isset($address[$field]) ? trim((string) $address[$field]) : '';

            if ($field === 'town' && $value === '') {
                continue;
            }

            $normalized[$field] = $value;
        }

        return $normalized;
    }

    public static function requiredFields(): array
    {
        return ['name', 'phone', 'mobile', 'address', 'province', 'city', 'area'];
    }

    public static function isConfigured(): bool
    {
        try {
            $address = self::get();

            foreach (self::requiredFields() as $field) {
                if (empty($address[$field])) {
                    return false;
                }
            }

            return true;
        } catch (ValidationException) {
            return false;
        }
    }
}
