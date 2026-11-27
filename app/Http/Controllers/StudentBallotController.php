<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\BallotSession;
use App\Models\Student;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StudentBallotController extends Controller
{
    // Levels the ballot rules know about
    private const LEVELS = [100, 200, 300, 400, 500, 600];

    // The ballot, the student's own application and bed, and whether they can apply
    public function show(Request $request)
    {
        $student = $request->user()->student;

        if (!$student) {
            return response()->json(['message' => 'No student record for this account.'], 403);
        }

        $session     = $this->currentSession();
        $application = $this->applicationOf($session, $student);
        $bed         = $this->bedOf($student->student_id);

        $blocker = $application ? null : $this->blocker($session, $student, $bed);

        return response()->json([
            'ballot'       => $session ? $this->presentSession($session) : null,
            'application'  => $application ? [
                'status'     => $application->status,
                'applied_at' => $application->applied_at?->toIso8601String(),
            ] : null,
            'bed'          => $bed,
            'can_apply'    => $application === null && $blocker === null,
            'reason'       => $blocker[0] ?? null,
            'can_withdraw' => $session !== null
                && $session->isOpen()
                && $application !== null
                && $application->status === 'Pending',
        ]);
    }

    public function apply(Request $request)
    {
        $student = $request->user()->student;

        if (!$student) {
            return response()->json(['message' => 'No student record for this account.'], 403);
        }

        $session = $this->currentSession();
        $blocker = $this->blocker($session, $student, $this->bedOf($student->student_id));

        if ($blocker !== null) {
            return response()->json(['message' => $blocker[0]], $blocker[1]);
        }

        try {
            Application::create([
                'session_id' => $session->session_id,
                'student_id' => $student->student_id,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            return response()->json(['message' => 'You have already applied to this ballot.'], 409);
        }

        return response()->json(['message' => 'Your application has been received.'], 201);
    }

    public function withdraw(Request $request)
    {
        $student = $request->user()->student;

        if (!$student) {
            return response()->json(['message' => 'No student record for this account.'], 403);
        }

        $session = $this->currentSession();

        if (!$session || !$session->isOpen()) {
            return response()->json(['message' => 'You can only withdraw while the ballot is open.'], 409);
        }

        $deleted = Application::where('session_id', $session->session_id)
            ->where('student_id', $student->student_id)
            ->where('status', 'Pending')
            ->delete();

        if ($deleted === 0) {
            return response()->json(['message' => 'You have no application to withdraw.'], 404);
        }

        return response()->json(['message' => 'Your application has been withdrawn.']);
    }

    // The ballot students see: the one not yet allocated, otherwise the latest
    private function currentSession(): ?BallotSession
    {
        return BallotSession::whereNull('allocated_at')->orderByDesc('session_id')->first()
            ?? BallotSession::orderByDesc('session_id')->first();
    }

    private function applicationOf(?BallotSession $session, Student $student): ?Application
    {
        if (!$session) {
            return null;
        }

        return Application::where('session_id', $session->session_id)
            ->where('student_id', $student->student_id)
            ->first();
    }

    // The student's bedspace, if they have one
    private function bedOf(string $studentId): ?array
    {
        $bed = DB::table('beds')
            ->join('rooms', 'rooms.room_id', '=', 'beds.room_id')
            ->join('blocks', 'blocks.block_id', '=', 'rooms.block_id')
            ->where('beds.student_id', $studentId)
            ->first([
                'beds.bed_label',
                'rooms.room_number',
                'rooms.floor_number',
                'rooms.room_type',
                'blocks.block_number',
            ]);

        return $bed ? [
            'bed_label'    => $bed->bed_label,
            'room_number'  => (int) $bed->room_number,
            'floor_number' => (int) $bed->floor_number,
            'room_type'    => $bed->room_type,
            'block_number' => (int) $bed->block_number,
        ] : null;
    }

    // Why this student cannot apply right now: [message, http status], or null if they can
    private function blocker(?BallotSession $session, Student $student, ?array $bed): ?array
    {
        if (!$session) {
            return ['There is no ballot at the moment.', 404];
        }

        $status = $session->status();

        if ($status === 'Scheduled') {
            return ['The ballot has not started yet.', 409];
        }

        if ($status !== 'Open') {
            return ['The ballot has ended.', 409];
        }

        if ($bed !== null) {
            return ['You already have a bedspace.', 409];
        }

        if (!$student->gender || !in_array((int) $student->level, self::LEVELS, true)) {
            return ['Your gender or level is missing from your record. Please contact the hostel office.', 422];
        }

        return null;
    }

    // Students see the name, the dates and the status, but never the number of applicants
    private function presentSession(BallotSession $s): array
    {
        return [
            'name'         => $s->name,
            'starts_at'    => $s->starts_at->toIso8601String(),
            'ends_at'      => $s->ends_at->toIso8601String(),
            'allocated_at' => $s->allocated_at?->toIso8601String(),
            'status'       => $s->status(),
        ];
    }
}
