@extends('layouts.master')

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h3>Dragon Fortune 1024 — RTP Governance</h3>
            <p class="text-muted mb-0">Target RTP configuration, immutable versions and independent review.</p>
        </div>
        <a class="btn btn-outline-primary" href="{{ route('admin.rtp.audit') }}">Audit history</a>
    </div>

    @if(session('success')) <div class="alert alert-success">{{ session('success') }}</div> @endif
    @if($errors->any())
        <div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif

    <div class="alert alert-warning">
        <strong>Simulation only.</strong> This repository has a fish-game settlement endpoint and RTP monitoring tables,
        but no Dragon Fortune 1024 reel/paytable math engine. Simulation and approval remain blocked until that engine is integrated.
        This setting never changes an individual spin result.
    </div>

    <div class="card mb-4">
        <div class="card-header">Create a new immutable draft</div>
        <div class="card-body">
            <form method="POST" action="{{ route('admin.rtp.store') }}" class="row g-3">
                @csrf
                <div class="col-md-3">
                    <label class="form-label" for="target_rtp_percent">Target RTP (%)</label>
                    <input class="form-control" id="target_rtp_percent" name="target_rtp_percent" type="number"
                           min="90" max="98" step="0.01" value="96.00" required>
                </div>
                <div class="col-md-7">
                    <label class="form-label" for="reason">Change reason</label>
                    <input class="form-control" id="reason" name="reason" minlength="10" maxlength="500" required>
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <button class="btn btn-primary w-100" type="submit">Create draft</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header">Configuration versions</div>
        <div class="table-responsive">
            <table class="table table-striped mb-0">
                <thead><tr><th>Version</th><th>Target</th><th>Mode</th><th>Status</th><th>Created</th><th>Actions</th></tr></thead>
                <tbody>
                @forelse($versions as $version)
                    <tr>
                        <td>v{{ $version->version_no }}</td>
                        <td>{{ number_format($version->target_rtp_bps / 100, 2) }}%</td>
                        <td><span class="badge bg-info">Simulation</span></td>
                        <td>{{ ucfirst($version->status) }}</td>
                        <td>{{ $version->created_at }}</td>
                        <td class="d-flex gap-2">
                            @if($version->status === 'draft')
                                <form method="POST" action="{{ route('admin.rtp.submit', $version->id) }}">@csrf
                                    <button class="btn btn-sm btn-outline-primary">Submit</button>
                                </form>
                            @endif
                            @if(in_array($version->status, ['draft','submitted']))
                                <form method="POST" action="{{ route('admin.rtp.simulate', $version->id) }}">@csrf
                                    <button class="btn btn-sm btn-outline-secondary">Run simulation</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted">No RTP versions created.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer">{{ $versions->links() }}</div>
    </div>
</div>
@endsection
