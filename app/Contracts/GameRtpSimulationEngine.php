<?php

namespace App\Contracts;

interface GameRtpSimulationEngine
{
    /**
     * Run the real, version-pinned Dragon Fortune math in isolation.
     *
     * Return completed_spins, total_bet, total_gross_payout and optional
     * statistical metrics. This contract must never call the live wallet.
     */
    public function simulate(array $mathConfig, int $spins, string $engineVersion): array;
}
