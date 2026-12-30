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
     * Reminder emails (Phase 11): the switch of the organization, what each person wants to receive, and
     * which emails were handled. The items themselves are calculated, never stored. Additive and
     * fork-owned: no core table is changed.
     */
    public function up(): void
    {
        Schema::create('reminder_settings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('organization_id')->unique();
            $table->foreign('organization_id')
                ->references('id')
                ->on('organizations')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            // Null while no email is sent (R-07)
            $table->timestamp('emails_enabled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('reminder_preferences', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->unique();
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->boolean('weekly_email')->default(true);
            $table->boolean('closing_email')->default(true);
            $table->timestamps();
        });

        Schema::create('reminder_emails', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('member_id');
            $table->foreign('member_id')
                ->references('id')
                ->on('members')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->string('kind', 16);
            $table->date('day');
            $table->timestamps();
            // One email per person, kind and day (R-08)
            $table->unique(['member_id', 'kind', 'day']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reminder_emails');
        Schema::dropIfExists('reminder_preferences');
        Schema::dropIfExists('reminder_settings');
    }
};
