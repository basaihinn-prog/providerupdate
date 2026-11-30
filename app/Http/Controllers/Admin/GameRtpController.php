<?php

namespace App\Http\Controllers\Admin;

use App\Contracts\GameRtpSimulationEngine;
use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Jobs\RunGameRtpSimulation;
use App\Services\GameRtpGovernanceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class GameRtpController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizeOwner($request);
        $versions = DB::table('game_rtp_versions as v')
            ->join('game_rtp_profiles as p', 'p.id', '=', 'v.profile_id')
            ->select('v.*', 'p.game_key', 'p.game_name', 'p.currency')
            ->where('p.game_key', GameRtpGovernanceService::GAME_KEY)
            ->orderByDesc('v.version_no')
            ->paginate(20);

        $versionIds = $versions->getCollection()->pluck('id')->all();
        $simulations = empty($versionIds) ? collect() : DB::table('game_rtp_simulations')->whereIn('version_id', $versionIds)->orderByDesc('id')->get()->groupBy('version_id');

        return view('admin.rtp.index', compact('versions', 'simulations'));
    }

    public function store(Request $request, GameRtpGovernanceService $service)
    {
        $this->authorizeOwner($request);
        $data = $request->validate([
            'target_rtp_percent' => ['required', 'numeric', 'between:90,98', 'regex:/^\\d{2}(?:\\.\\d{1,2})?$/'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        $version = $service->createDraft(
            (int) $request->user()->id,
            (int) round(((float) $data['target_rtp_percent']) * 100),
            $data['reason'],
            [
                'math_profile' => 'dragon-fortune-1024',
                'math_config_source' => 'not-yet-bound',
                'simulation_only' => true,
                'engine_version' => config('game_rtp.dragon_fortune_engine_version', 'unbound'),
            ]
        );

        return redirect()->route('admin.rtp.index')->with('success', 'RTP draft v'.$version->version_no.' created. Simulation is not yet available until the game math adapter is connected.');
    }

    public function submit(Request $request, int $version, GameRtpGovernanceService $service)
    {
        $this->authorizeOwner($request);
        try {
            $service->submit($version, (int) $request->user()->id);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['version' => $e->getMessage()]);
        }

        return back()->with('success', 'Version submitted for independent review.');
    }

    public function decide(Request $request, int $version, GameRtpGovernanceService $service)
    {
        $this->authorizeOwner($request);
        $data = $request->validate([
            'simulation_id' => ['required', 'integer', 'min:1'],
            'decision' => ['required', 'in:approved,rejected'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        try {
            $service->decide($version, (int) $data['simulation_id'], (int) $request->user()->id, $data['decision'], $data['reason']);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['approval' => $e->getMessage()]);
        }

        return back()->with('success', 'Review decision recorded.');
    }

    public function simulate(Request $request, int $version, GameRtpGovernanceService $service)
    {
        $this->authorizeOwner($request);
        $exists = DB::table('game_rtp_versions')->where('id', $version)->where('mode', 'simulation')->exists();
        abort_unless($exists, 404);

        $engineVersion = (string) config('game_rtp.dragon_fortune_engine_version', 'unbound');
        if ($engineVersion === 'unbound' || !app()->bound(GameRtpSimulationEngine::class)) {
            return back()->withErrors([
                'simulation' => 'Simulation unavailable: register a verified Dragon Fortune 1024 math engine adapter and set DRAGON_FORTUNE_MATH_ENGINE_VERSION first.',
            ]);
        }
        if (config('queue.default') === 'sync') {
            return back()->withErrors([
                'simulation' => 'Simulation requires an asynchronous queue worker. Configure QUEUE_CONNECTION=redis and a supervised queue worker before starting large simulation runs.',
            ]);
        }

        try {
            $spins = (int) config('game_rtp.dragon_fortune_simulation_spins', 1000000);
            $run = $service->createSimulationRun($version, $spins, $engineVersion);
            RunGameRtpSimulation::dispatch($run->run_uuid);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['simulation' => $e->getMessage()]);
        }

        return back()->with('success', 'Simulation queued: '.$run->run_uuid);
    }

    public function audit(Request $request, GameRtpGovernanceService $service)
    {
        $this->authorizeOwner($request);
        $events = DB::table('game_rtp_audit_events')
            ->where('game_key', GameRtpGovernanceService::GAME_KEY)
            ->orderByDesc('id')->paginate(50);
        $verification = $service->verifyAuditChain(GameRtpGovernanceService::GAME_KEY);

        return view('admin.rtp.audit', compact('events', 'verification'));
    }

    private function authorizeOwner(Request $request): void
    {
        abort_unless($request->user() && (int) $request->user()->type === UserType::Owner->value, 403);
    }
}
