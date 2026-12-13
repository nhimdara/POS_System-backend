<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('bill_number', 64)->unique();
            $table->string('payment_method', 24)->default('khqr');
            $table->string('provider', 24)->default('sandbox'); // 'bakong' | 'sandbox'
            $table->string('currency', 3)->default('USD'); // 'USD' | 'KHR'
            $table->decimal('amount', 12, 2);
            $table->unsignedBigInteger('amount_khr')->default(0);
            $table->text('qr_string');
            $table->string('md5_hash', 64)->unique();
            $table->string('transaction_hash', 128)->nullable()->unique();
            $table->string('external_ref', 128)->nullable();
            $table->string('status', 24)->default('pending'); // pending|processing|paid|failed|expired|cancelled|refunded
            $table->timestamp('expires_at');
            $table->timestamp('paid_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
