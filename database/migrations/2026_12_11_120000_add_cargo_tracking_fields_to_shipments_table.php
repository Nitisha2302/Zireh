<?php

use App\Models\OrderStatus;
use App\Models\Shipment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shipments')) {
            return;
        }

        Schema::table('shipments', function (Blueprint $table): void {
            if (! Schema::hasColumn('shipments', 'tracking_stage')) {
                $table->string('tracking_stage', 40)
                    ->default(Shipment::STAGE_AT_CHINA_WAREHOUSE)
                    ->after('status')
                    ->index();
            }

            if (! Schema::hasColumn('shipments', 'china_to_border_days')) {
                $table->unsignedSmallInteger('china_to_border_days')
                    ->default(Shipment::DEFAULT_CHINA_TO_BORDER_DAYS)
                    ->after('tracking_stage');
            }

            if (! Schema::hasColumn('shipments', 'border_to_warehouse_days')) {
                $table->unsignedSmallInteger('border_to_warehouse_days')
                    ->default(Shipment::DEFAULT_BORDER_TO_WAREHOUSE_DAYS)
                    ->after('china_to_border_days');
            }

            if (! Schema::hasColumn('shipments', 'china_departed_at')) {
                $table->timestamp('china_departed_at')->nullable()->after('border_to_warehouse_days');
            }

            if (! Schema::hasColumn('shipments', 'border_arrived_at')) {
                $table->timestamp('border_arrived_at')->nullable()->after('china_departed_at');
            }

            if (! Schema::hasColumn('shipments', 'border_crossed_at')) {
                $table->timestamp('border_crossed_at')->nullable()->after('border_arrived_at');
            }

            if (! Schema::hasColumn('shipments', 'tajikistan_arrived_at')) {
                $table->timestamp('tajikistan_arrived_at')->nullable()->after('border_crossed_at');
            }
        });

        // Backfill existing shipments cleanly based on their current status.
        DB::table('shipments')
            ->orderBy('id')
            ->chunkById(200, function ($shipments): void {
                foreach ($shipments as $shipment) {
                    $status = (string) $shipment->status;

                    if (in_array($status, Shipment::TAJIKISTAN_RECEIVED_STATUSES, true) || $shipment->received_in_tajikistan_at !== null) {
                        DB::table('shipments')
                            ->where('id', $shipment->id)
                            ->update([
                                'tracking_stage' => Shipment::STAGE_ARRIVED_AT_TAJIKISTAN_WAREHOUSE,
                                'tajikistan_arrived_at' => $shipment->received_in_tajikistan_at ?? $shipment->updated_at,
                            ]);
                    } elseif ($status === OrderStatus::CODE_SHIPPED_TO_TAJIKISTAN) {
                        DB::table('shipments')
                            ->where('id', $shipment->id)
                            ->update([
                                'tracking_stage' => Shipment::STAGE_DEPARTED_CHINA,
                                'china_departed_at' => $shipment->updated_at ?? $shipment->created_at,
                            ]);
                    }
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
                Schema::hasColumn('shipments', 'tracking_stage') ? 'tracking_stage' : null,
                Schema::hasColumn('shipments', 'china_to_border_days') ? 'china_to_border_days' : null,
                Schema::hasColumn('shipments', 'border_to_warehouse_days') ? 'border_to_warehouse_days' : null,
                Schema::hasColumn('shipments', 'china_departed_at') ? 'china_departed_at' : null,
                Schema::hasColumn('shipments', 'border_arrived_at') ? 'border_arrived_at' : null,
                Schema::hasColumn('shipments', 'border_crossed_at') ? 'border_crossed_at' : null,
                Schema::hasColumn('shipments', 'tajikistan_arrived_at') ? 'tajikistan_arrived_at' : null,
            ]);

            if ($columns !== []) {
                $table->dropColumn(array_values($columns));
            }
        });
    }
};
