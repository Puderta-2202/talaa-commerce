<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('recipient_name', 150);
            $table->string('phone', 30);
            $table->string('label', 50);
            $table->string('province', 100);
            $table->string('city', 100);
            $table->string('district', 100);
            $table->string('village', 100);
            $table->string('postal_code', 5);
            $table->text('address_detail');
            $table->text('notes')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'is_default']);
        });

        DB::statement('
            CREATE UNIQUE INDEX addresses_one_default_per_user
            ON addresses (user_id)
            WHERE is_default = true
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('addresses');
    }
};
