<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->unsignedInteger('reserved_quantity_before')
                ->default(0)
                ->after('quantity_after');

            $table->unsignedInteger('reserved_quantity_after')
                ->default(0)
                ->after('reserved_quantity_before');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->dropColumn([
                'reserved_quantity_before',
                'reserved_quantity_after',
            ]);
        });
    }
};
