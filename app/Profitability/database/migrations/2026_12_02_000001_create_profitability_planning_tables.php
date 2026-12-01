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
     * The planning family of the profitability module (Phase 9, D-01, D-05, D-06, D-07, D-13): holiday
     * calendars made by an Admin with their holiday dates, the one calendar of each person (undated link),
     * whole days off, the overrides that make a day working or add an extra day off, and the hours planned
     * per person, per project and per calendar month. Additive and fork-owned: no core table is changed.
     *
     * Every foreign key cascades. The cascade lives in the database because core deletes members, projects
     * and organizations in bulk without Eloquent events (DeletionService::deleteOrganization): the fork
     * rows go with their member, project, calendar or organization wherever it is deleted.
     */
    public function up(): void
    {
        Schema::create('holiday_calendars', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->string('name', 120);
            $table->timestamps();
            $table->unique(['organization_id', 'name']);
        });

        Schema::create('calendar_holidays', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('calendar_id');
            $table->foreign('calendar_id')
                ->references('id')
                ->on('holiday_calendars')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            // A whole local day (D-06): no hours, no half days
            $table->date('date');
            $table->string('name', 120);
            $table->timestamps();
            $table->unique(['calendar_id', 'date']);
        });

        Schema::create('member_holiday_calendars', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            // One calendar per person, undated (D-13)
            $table->uuid('member_id')->unique();
            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            // Deleting a calendar removes the link: the person then has "No calendar"
            $table->uuid('calendar_id');
            $table->foreign('calendar_id')
                ->references('id')
                ->on('holiday_calendars')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->timestamps();
        });

        Schema::create('member_days_off', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('member_id');
            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            // Whole local days, both ends inclusive (D-06)
            $table->date('starts_on');
            $table->date('ends_on');
            $table->timestamps();
            $table->index(['member_id', 'starts_on']);
        });

        Schema::create('member_absence_overrides', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('member_id');
            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            // works | day_off (AbsenceOverrideKind, D-07, D-11)
            $table->string('kind', 16);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('note', 120)->nullable();
            $table->timestamps();
            $table->index(['member_id', 'starts_on']);
        });

        Schema::create('project_allocations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('project_id');
            $table->foreign('project_id')
                ->references('id')
                ->on('projects')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('member_id');
            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            // First day of the calendar month the hours are planned for (D-01)
            $table->date('month');
            $table->integer('planned_seconds');
            $table->timestamps();
            $table->unique(['project_id', 'member_id', 'month']);
            $table->index(['member_id', 'month']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('project_allocations');
        Schema::dropIfExists('member_absence_overrides');
        Schema::dropIfExists('member_days_off');
        Schema::dropIfExists('member_holiday_calendars');
        Schema::dropIfExists('calendar_holidays');
        Schema::dropIfExists('holiday_calendars');
    }
};
