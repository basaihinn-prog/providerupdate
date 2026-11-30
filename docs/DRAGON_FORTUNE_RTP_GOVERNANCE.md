# Dragon Fortune 1024 RTP Governance

## Scope
This module adds a versioned, auditable RTP configuration workflow to the existing Laravel application. It is deliberately simulation-only. It does not change spin outcomes, select outcomes to meet a target, reroll results, or alter wallet settlement.

## Repository findings
- Laravel 10 application; PHP >= 8.1.
- Existing provider wallet uses `CustomTransaction` and the `users.balance` column.
- Existing fish-game settlement records rounds in `fish_game_rounds` and maintains a separate fish RTP configuration/reporting path.
- No Dragon Fortune 1024 reel-strip/paytable math engine or game configuration was found in the repository at the time of implementation.
- Existing fish RTP config is a mutable single-row target plus a basic audit table; this module does not reuse it because Dragon Fortune requires immutable version snapshots, simulation binding and two-person review.

## Workflow
1. Owner creates a draft with target RTP 90.00–98.00%.
2. Draft is immutable by version number; corrections create a new version.
3. Creator submits the draft. Submission hashes the exact profile/version/target/mode/math-config/engine-version snapshot.
4. A separate Owner reviews the version. Self-approval is rejected.
5. A trusted math-engine worker creates a run through `GameRtpGovernanceService::createSimulationRun()` and records its completed metrics through `completeSimulation()`. The service recomputes observed RTP from total payout / total bet and binds the result to the submitted configuration hash.\n6. Approval requires a completed simulation whose configuration hash exactly matches the submitted version.
6. Audit events are append-only at application level and linked with SHA-256 previous/event hashes.
7. No live activation endpoint exists. The mode is fixed to simulation.

## Simulation safety
The current repository has no Dragon Fortune math implementation. The simulation action therefore fails closed and does not create a fabricated result. Before enabling simulation, implement a deterministic test harness around the actual reel strips, paytable, ways calculation, wild/scatter behavior, free-spin/retrigger rules and multiplier rules. The runner must use a cryptographically secure RNG for production gameplay; simulation should support reproducible seeds in isolated test runs and must never call the live wallet.

## Tables
- `game_rtp_profiles`
- `game_rtp_versions`
- `game_rtp_simulations`
- `game_rtp_approvals`
- `game_rtp_audit_events`

The existing `fish_rtp_configs`, `fish_rtp_config_audits`, `fish_game_rounds` and provider wallet tables are left unchanged.

## Audit integrity limitations
The hash chain detects accidental or unauthorized row edits when verified. Application DB credentials should have INSERT/SELECT but not UPDATE/DELETE on `game_rtp_audit_events`. A database owner can still bypass application permissions; production deployment must export events and chain heads to external immutable/WORM storage with independent retention and periodic verification.

## Deployment
1. Review the branch diff.
2. Back up the production database.
3. Confirm the configured production database driver supports JSON and required index lengths.
4. Run `php artisan migrate --pretend` in a staging clone first.
5. Run the migration in staging, execute tests, verify Owner-only routes and audit-chain verification.
6. Do not deploy live RTP or game outcome controls. No production migration or deployment is performed by this branch change.


## Admin entry point
- `/admin/rtp/dragon-fortune-1024`
- `/admin/rtp/dragon-fortune-1024/audit`
- Both pages and all write actions are restricted to `UserType::Owner` (type 10), independent of the broader agent permission middleware.

## Simulation worker contract
The governance service exposes internal methods for a trusted worker:
- `createSimulationRun(versionId, requestedSpins, engineVersion)`
- `completeSimulation(runUuid, metrics)`

The worker must call these only after executing the actual immutable math configuration. It must report the exact requested spin count, positive total bet, non-negative gross payout and the same engine/configuration version. The service derives observed RTP and hashes the result. No HTTP endpoint accepts arbitrary simulation metrics.


## Queue and environment
- `DRAGON_FORTUNE_MATH_ENGINE_VERSION` must identify the registered adapter's exact immutable math build. Keep it `unbound` until that adapter exists.
- `DRAGON_FORTUNE_SIMULATION_SPINS` defaults to 100,000,000 to match the requested validation run.
- Use an asynchronous queue (`QUEUE_CONNECTION=redis` recommended) and a supervised Laravel queue worker. The controller explicitly refuses the `sync` queue so a long simulation cannot block an HTTP worker.
- The queue job claims each run with a conditional status transition, uses one attempt, and fails closed on engine/configuration mismatch.
