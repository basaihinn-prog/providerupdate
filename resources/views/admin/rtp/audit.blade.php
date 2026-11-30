@extends('layouts.master')

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h3>Dragon Fortune 1024 — RTP Audit Trail</h3>
        <a class="btn btn-outline-secondary" href="{{ route('admin.rtp.index') }}">Back to RTP</a>
    </div>
    <div class="alert {{ $verification['valid'] ? 'alert-success' : 'alert-danger' }}">
        Hash-chain verification: <strong>{{ $verification['valid'] ? 'VALID' : 'FAILED' }}</strong>.
        Checked {{ $verification['checked'] }} events.
        @if(!$verification['valid']) Broken event ID: {{ $verification['broken_event_id'] }} @endif
    </div>
    <div class="table-responsive card">
        <table class="table table-striped mb-0">
            <thead><tr><th>ID</th><th>Event</th><th>Actor</th><th>Version</th><th>Payload</th><th>Hash</th><th>Time</th></tr></thead>
            <tbody>
            @forelse($events as $event)
                <tr>
                    <td>{{ $event->id }}</td><td>{{ $event->event_type }}</td>
                    <td>{{ $event->actor_id ?? 'system' }}</td><td>{{ $event->version_id ?? '—' }}</td>
                    <td><code>{{ Str::limit($event->event_payload, 180) }}</code></td>
                    <td><code>{{ substr($event->event_hash, 0, 16) }}…</code></td><td>{{ $event->created_at }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center text-muted">No audit events.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="card-footer">{{ $events->links() }}</div>
    </div>
    <p class="text-muted mt-2">Application-level append-only controls and hash chaining detect tampering. For privileged database compromise resistance, export this stream to external WORM storage.</p>
</div>
@endsection
