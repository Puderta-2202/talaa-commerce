<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pricing_policies', function (Blueprint $table): void {
            $table->renameColumn('fixed_fee_per_unit_idr', 'fixed_fee_idr');
        });

        Schema::table('pricing_policies', function (Blueprint $table): void {
            $table->string('fixed_fee_basis', 20)->nullable();
        });

        DB::table('pricing_policies')
            ->whereNotNull('fixed_fee_idr')
            ->whereNull('fixed_fee_basis')
            ->update(['fixed_fee_basis' => 'per_unit']);

        DB::table('pricing_policies')
            ->where('scope', 'platform')
            ->whereNull('fixed_fee_basis')
            ->update(['fixed_fee_basis' => 'per_order']);
    }

    public function down(): void
    {
        Schema::table('pricing_policies', function (Blueprint $table): void {
            $table->dropColumn('fixed_fee_basis');
            $table->renameColumn('fixed_fee_idr', 'fixed_fee_per_unit_idr');
        });
    }
};
