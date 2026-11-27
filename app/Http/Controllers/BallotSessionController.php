<?php

namespace App\Http\Controllers;

use App\Models\BallotSession;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class BallotSessionController extends Controller
{
    // The ballot the admin is working on: the one not yet allocated,
    // otherwise the most recent finished one
    public function current()
    {
        $session = BallotSession::whereNull('allocated_at')->orderByDesc('session_id')->first()
            ?? BallotSession::orderByDesc('session_id')->first();

        if (! $session) {
            return response('null', 200, ['Content-Type' => 'application/json']);
        }

        return response()->json($this->present($session));
    }

    // Creates a ballot. Start and end can be minutes or days apart
    public function store(Request $request)
    {
        $data = $request->validate([
            'name'      => 'required|string|min:3|max:100',
            'starts_at' => ['required', 'date', $this->withOffset()],
            'ends_at'   => ['required', 'date', $this->withOffset(), 'after:starts_at', 'after:now'],
        ], $this->messages());

        if (BallotSession::whereNull('allocated_at')->exists()) {
            return response()->json([
                'message' => 'There is already a ballot that has not been allocated yet. Finish or change that one first.',
            ], 409);
        }

        $session = BallotSession::create([
            'name'      => trim($data['name']),
            'starts_at' => Carbon::parse($data['starts_at'])->utc(),
            'ends_at'   => Carbon::parse($data['ends_at'])->utc(),
        ]);

        return response()->json($this->present($session), 201);
    }

    // Changes the name or the dates until the allocation has run.
    // Moving the end into the future re-opens a ballot that has already closed.
    public function update(Request $request, int $id)
    {
        $session = BallotSession::findOrFail($id);

        if ($session->allocated_at !== null) {
            return response()->json([
                'message' => 'The allocation has already run, so this ballot can no longer be changed.',
            ], 409);
        }

        $data = $request->validate([
            'name'      => 'sometimes|string|min:3|max:100',
            'starts_at' => ['sometimes', 'date', $this->withOffset()],
            'ends_at'   => ['sometimes', 'date', $this->withOffset(), 'after:now'],
        ], $this->messages());

        $starts = isset($data['starts_at']) ? Carbon::parse($data['starts_at'])->utc() : $session->starts_at;
        $ends   = isset($data['ends_at']) ? Carbon::parse($data['ends_at'])->utc() : $session->ends_at;

        if ($ends->lte($starts)) {
            return response()->json(['message' => 'The end must be after the start.'], 422);
        }

        $session->update([
            'name'      => isset($data['name']) ? trim($data['name']) : $session->name,
            'starts_at' => $starts,
            'ends_at'   => $ends,
        ]);

        return response()->json($this->present($session));
    }

    // Ends an open ballot right now, so the allocation can be run
    public function end(int $id)
    {
        $session = BallotSession::findOrFail($id);

        if ($session->status() !== 'Open') {
            return response()->json(['message' => 'Only an open ballot can be ended.'], 409);
        }

        $now = now();
        $end = $now->gt($session->starts_at) ? $now : $session->starts_at->copy()->addSecond();

        $session->update(['ends_at' => $end]);

        return response()->json($this->present($session));
    }

    private function present(BallotSession $s): array
    {
        $status = $s->status();

        return [
            'session_id'   => $s->session_id,
            'name'         => $s->name,
            'starts_at'    => $s->starts_at->toIso8601String(),
            'ends_at'      => $s->ends_at->toIso8601String(),
            'allocated_at' => $s->allocated_at?->toIso8601String(),
            'status'       => $status,
            'applications' => $s->applications()->count(),
            'can_allocate' => $status === 'Closed',
        ];
    }

    // The time must say which time zone it is in (Z or +01:00), because the
    // server works in UTC and a time without it would be read an hour off
    private function withOffset(): string
    {
        return 'regex:/(Z|[+-]\d{2}:?\d{2})$/';
    }

    private function messages(): array
    {
        return [
            'starts_at.regex' => 'The start time must include its time zone, for example 2026-11-20T08:00:00+01:00.',
            'ends_at.regex'   => 'The end time must include its time zone, for example 2026-11-20T18:00:00+01:00.',
            'ends_at.after'   => 'The end must be in the future and after the start.',
        ];
    }
}
