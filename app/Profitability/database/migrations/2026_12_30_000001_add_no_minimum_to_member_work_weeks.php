<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * People without minimum hours (Phase 10, O-01): a dated row of the working week history may say "no
     * minimum hours from this date". Its weekly_seconds are then a reference only and never available
     * hours. The chargeability target may be empty: null means nobody set one (N-04), not 0 %.
     */
    public function up(): void
    {
        Schema::table('member_work_weeks', function (Blueprint $table): void {
            $table->boolean('no_minimum')->default(false);
            $table->smallInteger('chargeability_target_percent')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('member_work_weeks', function (Blueprint $table): void {
            $table->dropColumn('no_minimum');
        });

        DB::table('member_work_weeks')
            ->whereNull('chargeability_target_percent')
            ->update(['chargeability_target_percent' => 0]);

        Schema::table('member_work_weeks', function (Blueprint $table): void {
            $table->smallInteger('chargeability_target_percent')->nullable(false)->change();
        });
    }
};
