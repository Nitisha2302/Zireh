<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shipments')) {
            return;
        }

        Schema::table('shipments', function (Blueprint $table): void {
            if (! Schema::hasColumn('shipments', 'current_latitude')) {
                $table->decimal('current_latitude', 10, 7)->nullable()->after('tajikistan_arrived_at');
            }

            if (! Schema::hasColumn('shipments', 'current_longitude')) {
                $table->decimal('current_longitude', 10, 7)->nullable()->after('current_latitude');
            }

            if (! Schema::hasColumn('shipments', 'current_location_name')) {
                $table->string('current_location_name', 120)->nullable()->after('current_longitude');
            }

            if (! Schema::hasColumn('shipments', 'stage_locations')) {
                $table->json('stage_locations')->nullable()->after('current_location_name');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('shipments')) {
            return;
        }

        Schema::table('shipments', function (Blueprint $table): void {
            $columns = array_filter([
                Schema::hasColumn('shipments', 'current_latitude') ? 'current_latitude' : null,
                Schema::hasColumn('shipments', 'current_longitude') ? 'current_longitude' : null,
                Schema::hasColumn('shipments', 'current_location_name') ? 'current_location_name' : null,
                Schema::hasColumn('shipments', 'stage_locations') ? 'stage_locations' : null,
            ]);

            if ($columns !== []) {
                $table->dropColumn(array_values($columns));
            }
        });
    }
};
