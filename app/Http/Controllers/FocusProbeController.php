<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Demo-only sink for batched focus probe samples. Appends one JSON line per
 * request to storage/logs/focus-probe.log for manual inspection.
 */
class FocusProbeController extends Controller
{
    public function store(Request $request)
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        abort_unless(Auth::check(), 403);

        $data = $request->validate([
            'session' => 'required|string|max:64',
        ]);

        // fetch sends a JSON array; sendBeacon sends FormData where events is a JSON string.
        $raw = $request->input('events');
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        $events = is_array($raw) ? array_slice($raw, 0, 200) : null;
        abort_if($events === null, 422, 'events must be an array');

        foreach ($events as $event) {
            abort_unless(
                is_array($event)
                    && strlen((string) json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) < 4096,
                422,
                'Each event must be a small JSON object.'
            );
        }

        $line = json_encode([
            'at' => now()->toIso8601String(),
            'user_id' => Auth::id(),
            'ip' => $request->ip(),
            'ua' => substr((string) $request->userAgent(), 0, 300),
            'session' => $data['session'],
            'events' => $events,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        file_put_contents(storage_path('logs/focus-probe.log'), $line."\n", FILE_APPEND | LOCK_EX);

        return response()->noContent();
    }
}
