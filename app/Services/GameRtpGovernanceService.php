<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class GameRtpGovernanceService
{
    public const GAME_KEY = 'dragon-fortune-1024';

    public function createDraft(int $actorId, int $targetBps, string $reason, array $mathConfig = []): object
    {
        if ($targetBps < 9000 || $targetBps > 9800) {
            throw new RuntimeException('Target RTP must be between 90.00% and 98.00%.');
        }

        return DB::transaction(function () use ($actorId, $targetBps, $reason, $mathConfig) {
            DB::table('game_rtp_profiles')->insertOrIgnore([
                'game_key' => self::GAME_KEY,
                'game_name' => 'Dragon Fortune 1024',
                'currency' => 'USD',
                'reel_count' => 5,
                'row_count' => 4,
                'ways_count' => 1024,
                'management_mode' => 'simulation',
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $profile = DB::table('game_rtp_profiles')->where('game_key', self::GAME_KEY)->lockForUpdate()->first();

            $versionNo = ((int) DB::table('game_rtp_versions')->where('profile_id', $profile->id)->max('version_no')) + 1;
            $engineVersion = (string) ($mathConfig['engine_version'] ?? 'unbound');
            $snapshot = [
                'game_key' => self::GAME_KEY,
                'target_rtp_bps' => $targetBps,
                'mode' => 'simulation',
                'math_config' => $mathConfig,
                'engine_version' => $engineVersion,
            ];
            $versionId = DB::table('game_rtp_versions')->insertGetId([
                'profile_id' => $profile->id,
                'version_no' => $versionNo,
                'target_rtp_bps' => $targetBps,
                'mode' => 'simulation',
                'status' => 'draft',
                'math_config' => json_encode($mathConfig, JSON_THROW_ON_ERROR),
                'engine_version' => $engineVersion,
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->appendAudit(self::GAME_KEY, $versionId, $actorId, 'RTP_VERSION_CREATED', [
                'version_no' => $versionNo,
                'target_rtp_bps' => $targetBps,
                'mode' => 'simulation',
                'reason' => $reason,
            ]);

            return DB::table('game_rtp_versions')->where('id', $versionId)->first();
        }, 3);
    }

    public function submit(int $versionId, int $actorId): object
    {
        return DB::transaction(function () use ($versionId, $actorId) {
            $version = DB::table('game_rtp_versions')->where('id', $versionId)->lockForUpdate()->first();
            if (!$version || $version->status !== 'draft') {
                throw new RuntimeException('Only a draft version can be submitted.');
            }
            if ((int) $version->created_by !== $actorId) {
                throw new RuntimeException('Only the version creator can submit this draft.');
            }

            $configHash = $this->calculateVersionHash($version);

            DB::table('game_rtp_versions')->where('id', $versionId)->update([
                'status' => 'submitted',
                'config_hash' => $configHash,
                'submitted_at' => now(),
                'updated_at' => now(),
            ]);
            $this->appendAudit(self::GAME_KEY, $versionId, $actorId, 'RTP_VERSION_SUBMITTED', [
                'version_no' => (int) $version->version_no,
                'config_hash' => $configHash,
            ]);

            return DB::table('game_rtp_versions')->where('id', $versionId)->first();
        }, 3);
    }

    public function decide(int $versionId, int $simulationId, int $approverId, string $decision, string $reason): object
    {
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new RuntimeException('Invalid approval decision.');
        }

        return DB::transaction(function () use ($versionId, $simulationId, $approverId, $decision, $reason) {
            $version = DB::table('game_rtp_versions')->where('id', $versionId)->lockForUpdate()->first();
            if (!$version || $version->status !== 'submitted') {
                throw new RuntimeException('Only a submitted version can be reviewed.');
            }
            if ((int) $version->created_by === $approverId) {
                throw new RuntimeException('The creator cannot approve their own version.');
            }

            $simulation = DB::table('game_rtp_simulations')
                ->where('id', $simulationId)
                ->where('version_id', $versionId)
                ->where('status', 'completed')
                ->first();

            if (!$simulation || !$simulation->result_hash
                || !hash_equals((string) $version->config_hash, (string) $simulation->config_hash)
                || !hash_equals((string) $version->config_hash, $this->calculateVersionHash($version))) {
                throw new RuntimeException('A completed simulation for this exact configuration is required.');
            }

            if (DB::table('game_rtp_approvals')->where('version_id', $versionId)->exists()) {
                throw new RuntimeException('This version has already been reviewed.');
            }

            DB::table('game_rtp_approvals')->insert([
                'version_id' => $versionId,
                'simulation_id' => $simulationId,
                'approver_id' => $approverId,
                'decision' => $decision,
                'config_hash' => $version->config_hash,
                'reason' => $reason,
                'created_at' => now(),
            ]);

            DB::table('game_rtp_versions')->where('id', $versionId)->update([
                'status' => $decision,
                'approved_at' => $decision === 'approved' ? now() : null,
                'updated_at' => now(),
            ]);

            $this->appendAudit(self::GAME_KEY, $versionId, $approverId, 'RTP_VERSION_'.strtoupper($decision), [
                'simulation_id' => $simulationId,
                'config_hash' => $version->config_hash,
                'reason' => $reason,
            ]);

            return DB::table('game_rtp_versions')->where('id', $versionId)->first();
        }, 3);
    }

    /**
     * Create a simulation run record for a trusted math-engine worker.
     * This method does not execute gameplay or touch the player wallet.
     */
    public function createSimulationRun(int $versionId, int $requestedSpins, string $engineVersion): object
    {
        if ($requestedSpins < 1000 || $requestedSpins > 1000000000) {
            throw new RuntimeException('Simulation spins must be between 1,000 and 1,000,000,000.');
        }
        if ($engineVersion === '' || $engineVersion === 'unbound') {
            throw new RuntimeException('A concrete, versioned game math engine is required.');
        }

        return DB::transaction(function () use ($versionId, $requestedSpins, $engineVersion) {
            $version = DB::table('game_rtp_versions')->where('id', $versionId)->lockForUpdate()->first();
            if (!$version || $version->status !== 'submitted' || !$version->config_hash) {
                throw new RuntimeException('Only a submitted, hashed version can be simulated.');
            }
            if (!hash_equals((string) $version->config_hash, $this->calculateVersionHash($version))) {
                throw new RuntimeException('Version data changed after submission; create a new version.');
            }
            if (!hash_equals((string) $version->engine_version, $engineVersion)) {
                throw new RuntimeException('Requested engine version does not match the submitted version.');
            }

            $runUuid = (string) Str::uuid();
            $id = DB::table('game_rtp_simulations')->insertGetId([
                'version_id' => $versionId,
                'run_uuid' => $runUuid,
                'status' => 'queued',
                'requested_spins' => $requestedSpins,
                'completed_spins' => 0,
                'engine_version' => $engineVersion,
                'config_hash' => $version->config_hash,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->appendAudit(self::GAME_KEY, $versionId, null, 'RTP_SIMULATION_QUEUED', [
                'simulation_id' => $id,
                'run_uuid' => $runUuid,
                'requested_spins' => $requestedSpins,
                'engine_version' => $engineVersion,
                'config_hash' => $version->config_hash,
            ]);

            return DB::table('game_rtp_simulations')->where('id', $id)->first();
        }, 3);
    }

    /**
     * Trusted worker callback after the real math engine has completed all spins.
     * RTP is recomputed from totals; caller-supplied RTP is never trusted.
     */
    public function completeSimulation(string $runUuid, array $metrics): object
    {
        return DB::transaction(function () use ($runUuid, $metrics) {
            $run = DB::table('game_rtp_simulations')->where('run_uuid', $runUuid)->lockForUpdate()->first();
            if (!$run || !in_array($run->status, ['queued', 'running'], true)) {
                throw new RuntimeException('Simulation run not found or already finalized.');
            }
            $version = DB::table('game_rtp_versions')->where('id', $run->version_id)->first();
            if (!$version || !hash_equals((string) $version->config_hash, (string) $run->config_hash)
                || !hash_equals((string) $version->config_hash, $this->calculateVersionHash($version))
                || !hash_equals((string) $version->engine_version, (string) $run->engine_version)) {
                throw new RuntimeException('Simulation configuration or engine version mismatch.');
            }

            $completedSpins = (int) ($metrics['completed_spins'] ?? 0);
            $totalBet = (float) ($metrics['total_bet'] ?? 0);
            $totalPayout = (float) ($metrics['total_gross_payout'] ?? 0);
            $standardError = isset($metrics['standard_error_percent']) ? (float) $metrics['standard_error_percent'] : null;
            $confidenceLow = isset($metrics['confidence_low_percent']) ? (float) $metrics['confidence_low_percent'] : null;
            $confidenceHigh = isset($metrics['confidence_high_percent']) ? (float) $metrics['confidence_high_percent'] : null;

            if ($completedSpins !== (int) $run->requested_spins || !is_finite($totalBet) || !is_finite($totalPayout)
                || $totalBet <= 0 || $totalPayout < 0
                || ($standardError !== null && (!is_finite($standardError) || $standardError < 0))
                || ($confidenceLow !== null && !is_finite($confidenceLow))
                || ($confidenceHigh !== null && !is_finite($confidenceHigh))
                || ($confidenceLow !== null && $confidenceHigh !== null && $confidenceLow > $confidenceHigh)) {
                throw new RuntimeException('Simulation metrics are incomplete or invalid.');
            }

            $observedRtp = ($totalPayout / $totalBet) * 100;
            $report = [
                'run_uuid' => $runUuid,
                'version_id' => (int) $run->version_id,
                'completed_spins' => $completedSpins,
                'total_bet' => number_format($totalBet, 8, '.', ''),
                'total_gross_payout' => number_format($totalPayout, 8, '.', ''),
                'observed_rtp_percent' => number_format($observedRtp, 8, '.', ''),
                'standard_error_percent' => $standardError,
                'confidence_low_percent' => $confidenceLow,
                'confidence_high_percent' => $confidenceHigh,
                'engine_version' => $run->engine_version,
                'config_hash' => $run->config_hash,
            ];
            $resultHash = hash('sha256', json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            DB::table('game_rtp_simulations')->where('id', $run->id)->update([
                'status' => 'completed',
                'completed_spins' => $completedSpins,
                'total_bet' => $report['total_bet'],
                'total_gross_payout' => $report['total_gross_payout'],
                'observed_rtp_percent' => $report['observed_rtp_percent'],
                'standard_error_percent' => $metrics['standard_error_percent'] ?? null,
                'confidence_low_percent' => $metrics['confidence_low_percent'] ?? null,
                'confidence_high_percent' => $metrics['confidence_high_percent'] ?? null,
                'result_hash' => $resultHash,
                'started_at' => $run->started_at ?? now(),
                'completed_at' => now(),
                'updated_at' => now(),
            ]);

            $this->appendAudit(self::GAME_KEY, (int) $run->version_id, null, 'RTP_SIMULATION_COMPLETED', [
                'simulation_id' => (int) $run->id,
                'run_uuid' => $runUuid,
                'result_hash' => $resultHash,
                'observed_rtp_percent' => $report['observed_rtp_percent'],
                'completed_spins' => $completedSpins,
            ]);

            return DB::table('game_rtp_simulations')->where('id', $run->id)->first();
        }, 3);
    }

    private function canonicalize(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    private function calculateVersionHash(object $version): string
    {
        $snapshot = [
            'profile_id' => (int) $version->profile_id,
            'version_no' => (int) $version->version_no,
            'target_rtp_bps' => (int) $version->target_rtp_bps,
            'mode' => (string) $version->mode,
            'math_config' => $this->canonicalize(json_decode($version->math_config, true, 512, JSON_THROW_ON_ERROR)),
            'engine_version' => (string) $version->engine_version,
        ];

        return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function appendAudit(string $gameKey, ?int $versionId, ?int $actorId, string $eventType, array $payload): void
    {
        // Serialize writes for this game before reading the previous chain hash.
        DB::table('game_rtp_profiles')->where('game_key', $gameKey)->lockForUpdate()->first();
        $previous = DB::table('game_rtp_audit_events')->where('game_key', $gameKey)->orderByDesc('id')->lockForUpdate()->first();
        $previousHash = $previous?->event_hash;
        $eventUuid = (string) Str::uuid();
        $payload = $this->canonicalize($payload);
        $createdAt = now()->format('Y-m-d H:i:s');
        $canonical = json_encode([
            'event_uuid' => $eventUuid,
            'game_key' => $gameKey,
            'version_id' => $versionId,
            'actor_id' => $actorId,
            'event_type' => $eventType,
            'event_payload' => $payload,
            'previous_hash' => $previousHash,
            'created_at' => $createdAt,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $eventHash = hash('sha256', $canonical);

        DB::table('game_rtp_audit_events')->insert([
            'event_uuid' => $eventUuid,
            'game_key' => $gameKey,
            'version_id' => $versionId,
            'actor_id' => $actorId,
            'event_type' => $eventType,
            'event_payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'previous_hash' => $previousHash,
            'event_hash' => $eventHash,
            'created_at' => $createdAt,
        ]);
    }

    public function verifyAuditChain(string $gameKey): array
    {
        $previousHash = null;
        $checked = 0;
        foreach (DB::table('game_rtp_audit_events')->where('game_key', $gameKey)->orderBy('id')->cursor() as $event) {
            $payload = $this->canonicalize(json_decode($event->event_payload, true, 512, JSON_THROW_ON_ERROR));
            $canonical = json_encode([
                'event_uuid' => $event->event_uuid,
                'game_key' => $event->game_key,
                'version_id' => $event->version_id === null ? null : (int) $event->version_id,
                'actor_id' => $event->actor_id === null ? null : (int) $event->actor_id,
                'event_type' => $event->event_type,
                'event_payload' => $payload,
                'previous_hash' => $previousHash,
                'created_at' => \Illuminate\Support\Carbon::parse($event->created_at)->format('Y-m-d H:i:s'),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $expected = hash('sha256', $canonical);
            if ($event->previous_hash !== $previousHash || !hash_equals($expected, $event->event_hash)) {
                return ['valid' => false, 'checked' => $checked, 'broken_event_id' => (int) $event->id];
            }
            $previousHash = $event->event_hash;
            $checked++;
        }

        return ['valid' => true, 'checked' => $checked, 'head_hash' => $previousHash];
    }
}
