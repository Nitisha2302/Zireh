<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shipments')) {
            Schema::table('shipments', function (Blueprint $table): void {
                if (! Schema::hasColumn('shipments', 'en_route_to_dushanbe_at')) {
                    $table->timestamp('en_route_to_dushanbe_at')
                        ->nullable()
                        ->after('border_crossed_at');
                }

                if (! Schema::hasColumn('shipments', 'sorting_at')) {
                    $table->timestamp('sorting_at')
                        ->nullable()
                        ->after('en_route_to_dushanbe_at');
                }
            });
        }

        if (Schema::hasTable('china_warehouses')) {
            Schema::table('china_warehouses', function (Blueprint $table): void {
                if (! Schema::hasColumn('china_warehouses', 'latitude')) {
                    $table->decimal('latitude', 10, 7)->nullable()->after('address');
                }

                if (! Schema::hasColumn('china_warehouses', 'longitude')) {
                    $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('shipments')) {
            Schema::table('shipments', function (Blueprint $table): void {
                $columns = array_filter([
                    Schema::hasColumn('shipments', 'en_route_to_dushanbe_at') ? 'en_route_to_dushanbe_at' : null,
                    Schema::hasColumn('shipments', 'sorting_at') ? 'sorting_at' : null,
                ]);

                if ($columns !== []) {
                    $table->dropColumn(array_values($columns));
                }
            });
        }

        if (Schema::hasTable('china_warehouses')) {
            Schema::table('china_warehouses', function (Blueprint $table): void {
                $columns = array_filter([
                    Schema::hasColumn('china_warehouses', 'latitude') ? 'latitude' : null,
                    Schema::hasColumn('china_warehouses', 'longitude') ? 'longitude' : null,
                ]);

                if ($columns !== []) {
                    $table->dropColumn(array_values($columns));
                }
            });
        }
    }
};
