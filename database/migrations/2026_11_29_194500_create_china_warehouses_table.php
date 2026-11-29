<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('china_warehouses', function (Blueprint $table): void {
            $table->id();
            $table->string('label', 150);
            $table->string('name', 255);
            $table->string('phone', 30);
            $table->string('mobile', 30);
            $table->string('province', 120);
            $table->string('city', 120);
            $table->string('area', 120);
            $table->string('town', 120)->nullable();
            $table->string('address', 500);
            $table->boolean('is_default')->default(false)->index();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        // Migrate any existing Elim receiver address from settings into the first default China warehouse.
        if (Schema::hasTable('settings')) {
            $raw = DB::table('settings')->where('key', 'elim_receiver_address')->value('value');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;

            if (is_array($decoded) && ! empty($decoded['name']) && ! empty($decoded['address'])) {
                DB::table('china_warehouses')->insert([
                    'label' => 'Default China Warehouse',
                    'name' => (string) ($decoded['name'] ?? ''),
                    'phone' => (string) ($decoded['phone'] ?? ''),
                    'mobile' => (string) ($decoded['mobile'] ?? ''),
                    'province' => (string) ($decoded['province'] ?? ''),
                    'city' => (string) ($decoded['city'] ?? ''),
                    'area' => (string) ($decoded['area'] ?? ''),
                    'town' => isset($decoded['town']) && trim((string) $decoded['town']) !== '' ? trim((string) $decoded['town']) : null,
                    'address' => (string) ($decoded['address'] ?? ''),
                    'is_default' => true,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('china_warehouses');
    }
};
