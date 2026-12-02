<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();

            // Identitas metode pembayaran
            $table->string('code', 50)->unique();
            $table->string('name', 100);
            $table->string('type', 30);

            // Provider pembayaran
            $table->string('provider', 50)->nullable();

            // Informasi tambahan
            $table->text('instructions')->nullable();
            $table->jsonb('configuration')->nullable();

            // Pengaturan metode pembayaran
            $table->boolean('is_active')->default(false);
            $table->unsignedInteger('sort_order')->default(0);

            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
            $table->index('type');
            $table->index('provider');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');
    }
};
