<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_rtp_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 100)->unique();
            $table->string('game_name', 150);
            $table->char('currency', 3)->default('USD');
            $table->unsignedSmallInteger('reel_count')->default(5);
            $table->unsignedSmallInteger('row_count')->default(4);
            $table->unsignedInteger('ways_count')->default(1024);
            $table->string('management_mode', 24)->default('simulation');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('game_rtp_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('game_rtp_profiles')->restrictOnDelete();
            $table->unsignedInteger('version_no');
            $table->unsignedSmallInteger('target_rtp_bps');
            $table->string('mode', 24)->default('simulation');
            $table->string('status', 24)->default('draft');
            $table->json('math_config');
            $table->string('engine_version', 80)->default('unbound');
            $table->char('config_hash', 64)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['profile_id', 'version_no'], 'game_rtp_profile_version_unique');
            $table->index(['profile_id', 'status'], 'game_rtp_version_status_idx');
        });

        Schema::create('game_rtp_simulations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_id')->constrained('game_rtp_versions')->restrictOnDelete();
            $table->uuid('run_uuid')->unique();
            $table->string('status', 24)->default('queued');
            $table->unsignedBigInteger('requested_spins');
            $table->unsignedBigInteger('completed_spins')->default(0);
            $table->decimal('total_bet', 30, 8)->default(0);
            $table->decimal('total_gross_payout', 30, 8)->default(0);
            $table->decimal('observed_rtp_percent', 12, 8)->nullable();
            $table->decimal('standard_error_percent', 12, 8)->nullable();
            $table->decimal('confidence_low_percent', 12, 8)->nullable();
            $table->decimal('confidence_high_percent', 12, 8)->nullable();
            $table->string('engine_version', 80)->nullable();
            $table->char('config_hash', 64);
            $table->char('result_hash', 64)->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['version_id', 'status'], 'game_rtp_sim_version_status_idx');
        });

        Schema::create('game_rtp_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_id')->constrained('game_rtp_versions')->restrictOnDelete();
            $table->foreignId('simulation_id')->constrained('game_rtp_simulations')->restrictOnDelete();
            $table->foreignId('approver_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 16);
            $table->char('config_hash', 64);
            $table->string('reason', 1000);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['version_id', 'approver_id'], 'game_rtp_version_approver_unique');
            $table->index(['version_id', 'decision'], 'game_rtp_approval_decision_idx');
        });

        Schema::create('game_rtp_audit_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('event_uuid')->unique();
            $table->string('game_key', 100)->index();
            $table->unsignedBigInteger('version_id')->nullable()->index();
            // Preserve the original actor ID even if the user account is later deleted.\n            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('event_type', 80);
            $table->json('event_payload');
            $table->char('previous_hash', 64)->nullable();
            $table->char('event_hash', 64)->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['game_key', 'created_at'], 'game_rtp_audit_game_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_rtp_audit_events');
        Schema::dropIfExists('game_rtp_approvals');
        Schema::dropIfExists('game_rtp_simulations');
        Schema::dropIfExists('game_rtp_versions');
        Schema::dropIfExists('game_rtp_profiles');
    }
};
