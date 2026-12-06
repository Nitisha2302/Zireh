<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bulk_status_uploads')) {
            Schema::create('bulk_status_uploads', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('admin_id')
                    ->nullable()
                    ->constrained('admins')
                    ->nullOnDelete();
                $table->string('panel', 24)->default('admin')->index();
                $table->string('target_status_code', 50)->index();
                $table->string('original_filename', 255);
                $table->string('selected_column', 16)->default('A');
                $table->boolean('has_header')->default(true);
                $table->string('notes', 500)->nullable();
                $table->unsignedInteger('total_rows_count')->default(0);
                $table->unsignedInteger('unique_codes_count')->default(0);
                $table->unsignedInteger('matched_count')->default(0);
                $table->unsignedInteger('updated_count')->default(0);
                $table->unsignedInteger('skipped_count')->default(0);
                $table->unsignedInteger('duplicate_count')->default(0);
                $table->unsignedInteger('not_found_count')->default(0);
                $table->unsignedInteger('error_count')->default(0);
                $table->unsignedInteger('push_sent_count')->default(0);
                $table->timestamps();

                $table->index('created_at');
            });
        }

        if (! Schema::hasTable('bulk_status_upload_items')) {
            Schema::create('bulk_status_upload_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('bulk_status_upload_id')
                    ->constrained('bulk_status_uploads')
                    ->cascadeOnDelete();
                $table->unsignedInteger('row_number');
                $table->string('raw_code', 255);
                $table->string('normalized_code', 255)->nullable();
                $table->foreignId('customer_order_id')
                    ->nullable()
                    ->constrained('customer_orders')
                    ->nullOnDelete();
                $table->string('matched_by', 32)->nullable();
                $table->string('from_status', 50)->nullable();
                $table->string('to_status', 50)->nullable();
                $table->string('outcome', 24)->index();
                $table->string('message', 500)->nullable();
                $table->boolean('push_sent')->default(false);
                $table->timestamp('created_at')->useCurrent();

                $table->index(['bulk_status_upload_id', 'outcome']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_status_upload_items');
        Schema::dropIfExists('bulk_status_uploads');
    }
};
