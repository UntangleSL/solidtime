<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The HR app connection (Phase 10): who is who, when the last read worked or why it did not, and
     * which working weeks, calendars and days off came from there. Additive and fork-owned: no core table
     * is changed.
     */
    public function up(): void
    {
        Schema::create('hr_people', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->string('hr_id', 191);
            // Null once the member was removed in solidtime: the row stays, so the person is not created again
            $table->uuid('member_id')->nullable()->unique();
            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->nullOnDelete()
                ->cascadeOnUpdate();
            $table->string('contract_type', 16);
            // The day a change between "with" and "without" minimum hours was first seen (N-03)
            $table->date('type_changed_on')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'hr_id']);
        });

        Schema::create('hr_syncs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->unique();
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            // Null until Owner or Admin applies the first preview: the hourly run does nothing before (N-08)
            $table->timestamp('enabled_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->string('last_failure_reason', 16)->nullable();
            $table->timestamps();
        });

        Schema::table('member_work_weeks', function (Blueprint $table): void {
            $table->boolean('from_hr')->default(false);
        });
        Schema::table('member_days_off', function (Blueprint $table): void {
            $table->boolean('from_hr')->default(false);
        });
        Schema::table('holiday_calendars', function (Blueprint $table): void {
            $table->string('hr_id', 191)->nullable();
            $table->unique(['organization_id', 'hr_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('holiday_calendars', function (Blueprint $table): void {
            $table->dropUnique(['organization_id', 'hr_id']);
            $table->dropColumn('hr_id');
        });
        Schema::table('member_days_off', function (Blueprint $table): void {
            $table->dropColumn('from_hr');
        });
        Schema::table('member_work_weeks', function (Blueprint $table): void {
            $table->dropColumn('from_hr');
        });
        Schema::dropIfExists('hr_syncs');
        Schema::dropIfExists('hr_people');
    }
};
