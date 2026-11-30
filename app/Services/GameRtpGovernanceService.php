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
            $profile = DB::table('game_rtp_profiles')->where('game_key', self::GAME_KEY)->lockForUpdate()->first();
            if (!$profile) {
                $profileId = DB::table('game_rtp_profiles')->insertGetId([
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
                $profile = DB::table('game_rtp_profiles')->where('id', $profileId)->lockForUpdate()->first();
            }

            $versionNo = ((int) DB::table('game_rtp_versions')->where('profile_id', $profile->id)->max('version_no')) + 1;
            $snapshot = [
                'game_key' => self::GAME_KEY,
                'target_rtp_bps' => $targetBps,
                'mode' => 'simulation',
                'math_config' => $mathConfig,
                'engine_version' => 'unbound',
            ];
            $versionId = DB::table('game_rtp_versions')->insertGetId([
                'profile_id' => $profile->id,
                'version_no' => $versionNo,
                'target_rtp_bps' => $targetBps,
                'mode' => 'simulation',
                'status' => 'draft',
                'math_config' => json_encode($mathConfig, JSON_THROW_ON_ERROR),
                'engine_version' => 'unbound',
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

            $mathConfig = json_decode($version->math_config, true, 512, JSON_THROW_ON_ERROR);
            $snapshot = [
                'profile_id' => (int) $version->profile_id,
                'version_no' => (int) $version->version_no,
                'target_rtp_bps' => (int) $version->target_rtp_bps,
                'mode' => $version->mode,
                'math_config' => $mathConfig,
                'engine_version' => $version->engine_version,
            ];
            $configHash = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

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

            if (!$simulation || !hash_equals((string) $version->config_hash, (string) $simulation->config_hash)) {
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

    public function appendAudit(string $gameKey, ?int $versionId, ?int $actorId, string $eventType, array $payload): void
    {
        // Serialize writes for this game before reading the previous chain hash.
        DB::table('game_rtp_profiles')->where('game_key', $gameKey)->lockForUpdate()->first();
        $previous = DB::table('game_rtp_audit_events')->where('game_key', $gameKey)->orderByDesc('id')->lockForUpdate()->first();
        $previousHash = $previous?->event_hash;
        $eventUuid = (string) Str::uuid();
        $canonical = json_encode([
            'event_uuid' => $eventUuid,
            'game_key' => $gameKey,
            'version_id' => $versionId,
            'actor_id' => $actorId,
            'event_type' => $eventType,
            'event_payload' => $payload,
            'previous_hash' => $previousHash,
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
            'created_at' => now(),
        ]);
    }

    public function verifyAuditChain(string $gameKey): array
    {
        $previousHash = null;
        $checked = 0;
        foreach (DB::table('game_rtp_audit_events')->where('game_key', $gameKey)->orderBy('id')->cursor() as $event) {
            $payload = json_decode($event->event_payload, true, 512, JSON_THROW_ON_ERROR);
            $canonical = json_encode([
                'event_uuid' => $event->event_uuid,
                'game_key' => $event->game_key,
                'version_id' => $event->version_id === null ? null : (int) $event->version_id,
                'actor_id' => $event->actor_id === null ? null : (int) $event->actor_id,
                'event_type' => $event->event_type,
                'event_payload' => $payload,
                'previous_hash' => $previousHash,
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
