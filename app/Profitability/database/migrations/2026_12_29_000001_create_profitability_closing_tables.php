<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * The first month that can ever lock: December 2026 must not close days after the release (P-09).
     */
    private const string EARLIEST_LOCKED_MONTH = '2027-01-01';

    /**
     * Run the migrations.
     *
     * The closing family of the profitability module (Phase 9.1): from which month an organization's
     * months lock, how long closing and review take, who closed a month early, and which hours were moved
     * to another project after closing. Month states are derived from dates and never stored. Additive and
     * fork-owned: no core table is changed. The foreign keys cascade or null in the database because core
     * deletes members, projects, users and organizations in bulk without Eloquent events.
     *
     * Every organization that exists at release starts locking from January 2027, or from the month of the
     * release if that is later (P-09). An organization without a settings row has no locks.
     */
    public function up(): void
    {
        Schema::create('profitability_closing_settings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->unique();
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->date('first_locked_month');
            $table->timestamps();
        });

        Schema::create('profitability_closing_lengths', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            // Applies from this month until the next row (O-07)
            $table->date('from_month');
            $table->unsignedSmallInteger('close_days');
            $table->unsignedSmallInteger('review_days');
            $table->timestamps();
            $table->unique(['organization_id', 'from_month']);
        });

        Schema::create('member_month_closures', function (Blueprint $table): void {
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
            // Only early closes are stored: reopening deletes the row, the automatic close writes nothing
            $table->date('month');
            $table->timestamp('closed_at');
            $table->uuid('closed_by_user_id')->nullable();
            $table->foreign('closed_by_user_id')
                ->references('id')
                ->on('users')
                ->nullOnDelete()
                ->cascadeOnUpdate();
            $table->timestamps();
            $table->unique(['member_id', 'month']);
        });

        Schema::create('time_entry_project_moves', function (Blueprint $table): void {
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
            $table->date('month');
            // No foreign key: the record of a move outlives the entry
            $table->uuid('time_entry_id')->nullable();
            $table->uuid('from_project_id')->nullable();
            $table->foreign('from_project_id')
                ->references('id')
                ->on('projects')
                ->nullOnDelete()
                ->cascadeOnUpdate();
            $table->uuid('to_project_id')->nullable();
            $table->foreign('to_project_id')
                ->references('id')
                ->on('projects')
                ->nullOnDelete()
                ->cascadeOnUpdate();
            $table->unsignedInteger('seconds');
            $table->uuid('moved_by_user_id')->nullable();
            $table->foreign('moved_by_user_id')
                ->references('id')
                ->on('users')
                ->nullOnDelete()
                ->cascadeOnUpdate();
            $table->timestamps();
            $table->index(['organization_id', 'month']);
        });

        $this->seedSettings();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('time_entry_project_moves');
        Schema::dropIfExists('member_month_closures');
        Schema::dropIfExists('profitability_closing_lengths');
        Schema::dropIfExists('profitability_closing_settings');
    }

    private function seedSettings(): void
    {
        $releaseMonth = CarbonImmutable::now('Europe/Madrid')->format('Y-m-01');
        $firstLockedMonth = max(self::EARLIEST_LOCKED_MONTH, $releaseMonth);
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');

        DB::table('organizations')->select('id')->orderBy('id')->chunk(500, function (Collection $organizations) use ($firstLockedMonth, $now): void {
            DB::table('profitability_closing_settings')->insert($organizations->map(
                static fn (object $organization): array => [
                    'id' => (string) Str::uuid(),
                    'organization_id' => $organization->id,
                    'first_locked_month' => $firstLockedMonth,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            )->all());
        });
    }
};
