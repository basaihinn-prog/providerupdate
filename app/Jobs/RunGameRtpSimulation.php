<?php

namespace App\Jobs;

use App\Contracts\GameRtpSimulationEngine;
use App\Services\GameRtpGovernanceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class RunGameRtpSimulation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 3600;
    public bool $failOnTimeout = true;
    public bool $afterCommit = true;

    public function __construct(public readonly string $runUuid)
    {
    }

    public function handle(GameRtpSimulationEngine $engine, GameRtpGovernanceService $governance): void
    {
        $run = DB::table('game_rtp_simulations')->where('run_uuid', $this->runUuid)->first();
        if (!$run || $run->status !== 'queued') {
            return;
        }

        $claimed = DB::table('game_rtp_simulations')->where('id', $run->id)->where('status', 'queued')->update([
            'status' => 'running',
            'started_at' => now(),
            'updated_at' => now(),
        ]);
        if ($claimed !== 1) {
            return;
        }

        try {
            $version = DB::table('game_rtp_versions')->where('id', $run->version_id)->first();
            if (!$version || !hash_equals((string) $version->config_hash, (string) $run->config_hash)) {
                throw new \RuntimeException('Simulation configuration hash mismatch.');
            }

            $mathConfig = json_decode($version->math_config, true, 512, JSON_THROW_ON_ERROR);
            $metrics = $engine->simulate($mathConfig, (int) $run->requested_spins, (string) $run->engine_version);
            $governance->completeSimulation($this->runUuid, $metrics);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($run, $exception, $governance) {
                DB::table('game_rtp_simulations')->where('id', $run->id)->whereIn('status', ['queued', 'running'])->update([
                    'status' => 'failed',
                    'failure_reason' => mb_substr($exception->getMessage(), 0, 4000),
                    'updated_at' => now(),
                ]);
                $governance->appendAudit(
                    GameRtpGovernanceService::GAME_KEY,
                    (int) $run->version_id,
                    null,
                    'RTP_SIMULATION_FAILED',
                    ['simulation_id' => (int) $run->id, 'run_uuid' => $this->runUuid, 'reason' => mb_substr($exception->getMessage(), 0, 1000)]
                );
            }, 3);

            throw $exception;
        }
    }
}
