<?php

namespace App\Models;

use App\Helpers\SettingHelper;
use App\Support\Elim\ElimWarehouseAddress;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ChinaWarehouse extends Model
{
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
        'is_default',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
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
