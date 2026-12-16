<?php

namespace App\Models;

use App\Helpers\SettingHelper;
use App\Support\Elim\ElimWarehouseAddress;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ChinaWarehouse extends Model
{
    public const DEFAULT_LATITUDE = 29.3069;

    public const DEFAULT_LONGITUDE = 120.0750;

    protected $fillable = [
        'label',
        'name',
        'phone',
        'mobile',
        'province',
        'city',
        'area',
        'town',
        'address',
        'latitude',
        'longitude',
        'is_default',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return array{lat: float, lng: float}
     */
    public function coordinates(): array
    {
        return [
            'lat' => $this->latitude !== null ? (float) $this->latitude : self::DEFAULT_LATITUDE,
            'lng' => $this->longitude !== null ? (float) $this->longitude : self::DEFAULT_LONGITUDE,
        ];
    }

    public static function defaultActive(): ?self
    {
        $default = self::query()
            ->where('is_active', true)
            ->where('is_default', true)
            ->first();

        if ($default !== null) {
            return $default;
        }

        return self::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->first();
    }

    /**
     * @return array<string, string>
     */
    public function toElimReceiverAddress(): array
    {
        return ElimWarehouseAddress::normalize([
            'name' => $this->name,
            'phone' => $this->phone,
            'mobile' => $this->mobile,
            'province' => $this->province,
            'city' => $this->city,
            'area' => $this->area,
            'town' => $this->town ?? '',
            'address' => $this->address,
        ]);
    }

    public function fullAddress(): string
    {
        return collect([$this->province, $this->city, $this->area, $this->town, $this->address])
            ->filter(fn ($v) => is_string($v) && trim($v) !== '')
            ->implode(' ');
    }

    public function markAsDefault(): void
    {
        DB::transaction(function (): void {
            self::query()->where('id', '!=', $this->id)->update(['is_default' => false]);
            $this->forceFill(['is_default' => true, 'is_active' => true])->save();

            Setting::updateOrCreate(
                ['key' => ElimWarehouseAddress::SETTING_KEY],
                ['value' => json_encode($this->toElimReceiverAddress(), JSON_UNESCAPED_UNICODE)]
            );
        });

        SettingHelper::clearCache();
    }
}
