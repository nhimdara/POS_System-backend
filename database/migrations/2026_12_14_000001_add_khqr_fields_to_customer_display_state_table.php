<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('customer_display_state', function (Blueprint $table) {
            $table->string('payment_method', 20)->nullable()->after('queue_number');
            $table->text('qr_string')->nullable()->after('payment_method');
            $table->string('bill_number', 64)->nullable()->after('qr_string');
            $table->timestamp('expires_at')->nullable()->after('bill_number');
            $table->string('currency', 10)->nullable()->default('USD')->after('expires_at');
            $table->boolean('is_sandbox')->default(false)->after('currency');
            $table->string('payment_status', 25)->nullable()->after('is_sandbox');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customer_display_state', function (Blueprint $table) {
            $table->dropColumn([
                'payment_method',
                'qr_string',
                'bill_number',
                'expires_at',
                'currency',
                'is_sandbox',
                'payment_status',
            ]);
        });
    }
};
