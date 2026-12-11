<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_orders', function (Blueprint $table): void {
            $table->decimal('cashback_percentage', 5, 2)->nullable()->after('pickup_wallet_transaction_id');
            $table->decimal('cashback_amount_tjs', 12, 2)->default(0)->after('cashback_percentage');
            $table->foreignId('cashback_wallet_transaction_id')
                ->nullable()
                ->after('cashback_amount_tjs')
                ->constrained('wallet_transactions')
                ->nullOnDelete();
            $table->timestamp('cashback_awarded_at')->nullable()->after('cashback_wallet_transaction_id');
        });
    }

    public function down(): void
    {
        Schema::table('customer_orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('cashback_wallet_transaction_id');
            $table->dropColumn([
                'cashback_percentage',
                'cashback_amount_tjs',
                'cashback_awarded_at',
            ]);
        });
    }
};
