<?php

namespace Tests\Unit;

use App\Services\GameRtpGovernanceService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class GameRtpGovernanceServiceTest extends TestCase
{
    public function test_target_rtp_below_supported_range_is_rejected_before_database_access(): void
    {
        $this->expectException(RuntimeException::class);
        (new GameRtpGovernanceService())->createDraft(1, 8999, 'invalid target test');
    }

    public function test_target_rtp_above_supported_range_is_rejected_before_database_access(): void
    {
        $this->expectException(RuntimeException::class);
        (new GameRtpGovernanceService())->createDraft(1, 9801, 'invalid target test');
    }

    public function test_simulation_spin_count_is_bounded_before_database_access(): void
    {
        $this->expectException(RuntimeException::class);
        (new GameRtpGovernanceService())->createSimulationRun(1, 999, 'engine-v1');
    }

    public function test_configuration_hash_is_stable_across_json_object_key_order(): void
    {
        $service = new GameRtpGovernanceService();
        $method = new \ReflectionMethod($service, 'calculateVersionHash');
        $method->setAccessible(true);

        $first = (object) [
            'profile_id' => 1,
            'version_no' => 1,
            'target_rtp_bps' => 9600,
            'mode' => 'simulation',
            'math_config' => '{"reels":{"b":[2,3],"a":[1]},"paytable":{"dragon":100}}',
            'engine_version' => 'dragon-math-v1',
        ];
        $second = (object) [
            'profile_id' => 1,
            'version_no' => 1,
            'target_rtp_bps' => 9600,
            'mode' => 'simulation',
            'math_config' => '{"paytable":{"dragon":100},"reels":{"a":[1],"b":[2,3]}}',
            'engine_version' => 'dragon-math-v1',
        ];

        $firstHash = $method->invoke($service, $first);
        $secondHash = $method->invoke($service, $second);

        $this->assertSame(64, strlen($firstHash));
        $this->assertSame($firstHash, $secondHash);
    }
}
