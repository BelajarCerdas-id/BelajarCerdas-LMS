<?php

namespace App\Http\Controllers;

use App\Models\ProctorEntryRequest;
use App\Models\ProctorUnlockRequest;
use App\Models\SchoolAssessment;
use App\Models\SchoolClass;
use App\Models\SchoolPartner;
use App\Models\StudentAssessmentAttempt;
use App\Models\StudentProfile;
use App\Models\StudentSchoolClass;
use App\Models\UserAccount;
use App\Services\Proctor\ProctorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ProctorController extends Controller
{
    private const SNAPSHOT_LIMIT = 2000;

    public function __construct(private ProctorService $proctor) {}

    public function index($role, $schoolName, $schoolId): View|JsonResponse
    {
        if (!$this->canView() || !$this->canCrossSchool((int) $schoolId)) {
            abort(403);
        }

        return view('features.lms.teacher.proctor.proctor', [
            'role' => $role,
            'schoolName' => $schoolName,
            'schoolId' => $schoolId,
            'canApprove' => (bool) Auth::user()->can_approve_unlock,
            'isAdmin' => ProctorService::hasRole(Auth::user(), ProctorService::APPROVER_ADMIN_ROLES),
        ]);
    }

    /**
     * One row per student per exam: the class roster, plus anyone who has an attempt or an entry request.
     * Live changes arrive over WebSocket; this is the resync source.
     *
     * schoolId 0 = every school (platform admins only): each card carries its
     * own school_partner_id and school_name, so per-card actions can target
     * the exam's real school. ?date=YYYY-MM-DD reviews another day.
     */
    public function snapshot(Request $request, $role, $schoolName, $schoolId): JsonResponse
    {
        if (!$this->canView() || !$this->canCrossSchool((int) $schoolId)) {
            abort(403);
        }

        $crossSchool = (int) $schoolId === 0;
        $day = ProctorService::reviewDayFrom($request);

        $ids = $crossSchool
            ? $this->proctor->heldAssessmentIdsAllSchools($day)
            : $this->proctor->heldTodayAssessmentIds((int) $schoolId, $day);

        $assessments = SchoolAssessment::whereIn('id', $ids)
            ->orderBy('start_date')
            ->get(['id', 'title', 'school_class_id', 'school_partner_id', 'start_date', 'end_date', 'status', 'proctor_started_at', 'proctor_paused_at', 'proctor_stopped_at']);
        $ids = $assessments->pluck('id');
        $school = SchoolPartner::find((int) $schoolId);

        // one query for the whole cross-school view: each assessment is
        // evaluated in its own school's context (auto-start, timezone)
        $schoolById = $crossSchool
            ? SchoolPartner::whereIn('id', $assessments->pluck('school_partner_id')->filter()->unique())->get()->keyBy('id')
            : collect();

        $roster = StudentSchoolClass::whereIn('school_class_id', $assessments->pluck('school_class_id')->filter())
            ->where('student_class_status', 'active')
            ->get(['student_id', 'school_class_id']);

        $attempts = StudentAssessmentAttempt::whereIn('school_assessment_id', $ids)
            ->limit(self::SNAPSHOT_LIMIT)
            ->get(['id', 'student_id', 'school_assessment_id', 'status', 'tab_switch_count', 'strike_limit', 'last_heartbeat_at', 'proctor_paused_at'])
            ->keyBy(fn ($t) => $t->school_assessment_id.':'.$t->student_id);

        $entries = ProctorEntryRequest::whereIn('school_assessment_id', $ids)
            ->whereIn('status', ['pending', 'denied'])
            ->get(['id', 'school_assessment_id', 'student_id', 'status', 'revoke_status'])
            ->keyBy(fn ($e) => $e->school_assessment_id.':'.$e->student_id);

        $unlocks = ProctorUnlockRequest::whereIn('student_assessment_attempt_id', $attempts->pluck('id'))
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->get()
            ->keyBy('student_assessment_attempt_id');

        $names = StudentProfile::whereIn('user_id', $roster->pluck('student_id')->merge($attempts->pluck('student_id'))->merge($entries->pluck('student_id'))->unique())
            ->pluck('nama_lengkap', 'user_id');

        $students = collect();
        foreach ($assessments as $assessment) {
            $studentIds = $roster->where('school_class_id', $assessment->school_class_id)->pluck('student_id')
                ->merge($attempts->where('school_assessment_id', $assessment->id)->pluck('student_id'))
                ->merge($entries->where('school_assessment_id', $assessment->id)->pluck('student_id'))
                ->unique();

            foreach ($studentIds as $studentId) {
                $key = $assessment->id.':'.$studentId;
                $attempt = $attempts->get($key);
                $entry = $entries->get($key);
                $unlock = $attempt ? $unlocks->get($attempt->id) : null;

                $students->push([
                    'key' => $key,
                    'assessment_id' => $assessment->id,
                    'assessment_title' => $assessment->title,
                    'user_id' => $studentId,
                    'student_name' => $names[$studentId] ?? 'Siswa',
                    'status' => $attempt?->status ?? match ($entry?->status) {
                        'pending' => 'waiting',
                        'denied' => 'denied',
                        default => 'not_joined',
                    },
                    'attempt_id' => $attempt?->id,
                    'entry_request_id' => $entry?->status === 'pending' ? $entry->id : null,
                    'denied_entry_id' => $entry?->status === 'denied' ? $entry->id : null,
                    'revocation_pending' => $entry?->status === 'denied' && $entry?->revoke_status === 'pending',
                    'unlock_request_id' => $unlock?->id,
                    'unlock_expires_at' => $unlock?->expires_at?->toIso8601String(),
                    'count' => (int) ($attempt?->tab_switch_count ?? 0),
                    'limit' => AssessmentAntiCheatController::strikeLimitFor($attempt),
                    'attempt_paused' => (bool) $attempt?->proctor_paused_at,
                    'last_heartbeat_at' => $attempt?->last_heartbeat_at?->toIso8601String(),
                ]);
            }
        }

        $assessmentCards = $assessments->map(function (SchoolAssessment $a) use ($school, $schoolById, $crossSchool) {
            // the cross-school view evaluates each exam in its own school's
            // context; the single-school view keeps the URL's school
            $aSchool = $crossSchool ? ($schoolById[$a->school_partner_id] ?? null) : $school;

            $card = [
                'assessment_id' => $a->id,
                'assessment_title' => $a->title,
                'time' => $a->start_date->timezone('Asia/Jakarta')->format('H:i').'–'.$a->end_date->timezone('Asia/Jakarta')->format('H:i'),
                // effective state: a proctor_auto_start school is 'running' while the
                // schedule window is open, even with no teacher 'Mulai'
                'state' => ProctorService::effectiveSessionState($a, $aSchool),
                // true when the running state came from the schedule, not the
                // teacher; the dashboard badges it so the two are never confused
                'virtual_running' => ProctorService::virtualRunning($a, $aSchool),
            ];

            if ($crossSchool) {
                // the frontend passes this id on every per-card action URL;
                // the name labels which school each row belongs to
                $card['school_partner_id'] = (int) $a->school_partner_id;
                $card['school_name'] = $schoolById[$a->school_partner_id]?->nama_sekolah ?? '-';
            }

            return $card;
        })->values();

        return response()->json([
            'assessments' => $assessmentCards,
            'students' => $students->take(5000)->values(),
            'canApprove' => (bool) Auth::user()->can_approve_unlock,
            // per-school auto-admit is active: the dashboard may show an
            // 'auto-admit' badge instead of the per-student admit buttons
            'auto_admit' => (bool) $school?->proctor_auto_admit,
            // per-school auto-start is active: the dashboard may show the
            // schedule banner instead of the 'Mulai' button
            'auto_start' => (bool) $school?->proctor_auto_start,
        ]);
    }

    /**
     * PIC page: exam overview with pending unlock requests, approves/denies them.
     * The per-class detail (student table, suspend/terminate) stays on the proctor dashboard.
     */
    public function picView($role, $schoolName, $schoolId): View
    {
        if (!$this->canView() || (!Auth::user()->can_approve_unlock && !ProctorService::hasRole(Auth::user(), ProctorService::APPROVER_ADMIN_ROLES))) {
            abort(403);
        }

        return view('features.lms.teacher.proctor.proctor-pic', [
            'role' => $role,
            'schoolName' => $schoolName,
            'schoolId' => $schoolId,
        ]);
    }

    public function picData($role, $schoolName, $schoolId): JsonResponse
    {
        if (!$this->canView() || (!Auth::user()->can_approve_unlock && !ProctorService::hasRole(Auth::user(), ProctorService::APPROVER_ADMIN_ROLES))) {
            abort(403);
        }

        $assessments = SchoolAssessment::whereIn('id', $this->proctor->heldTodayAssessmentIds((int) $schoolId))
            ->orderBy('start_date')
            ->get(['id', 'title', 'school_class_id', 'start_date', 'end_date', 'status', 'proctor_started_at', 'proctor_paused_at', 'proctor_stopped_at'])
            ->keyBy('id');
        $ids = $assessments->keys();
        $school = SchoolPartner::find((int) $schoolId);

        $classNames = SchoolClass::whereIn('id', $assessments->pluck('school_class_id')->filter())
            ->pluck('class_name', 'id');

        $attempts = StudentAssessmentAttempt::whereIn('school_assessment_id', $ids)
            ->get(['id', 'student_id', 'school_assessment_id', 'status', 'tab_switch_count', 'strike_limit'])
            ->keyBy('id');

        $requests = ProctorUnlockRequest::whereIn('student_assessment_attempt_id', $attempts->pluck('id'))
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->orderBy('expires_at')
            ->get();

        $names = StudentProfile::whereIn('user_id', $attempts->pluck('student_id')->unique())
            ->pluck('nama_lengkap', 'user_id');

        $requestsPayload = $requests->map(fn (ProctorUnlockRequest $r) => [
            'type' => 'unlock',
            'request_id' => $r->id,
            'attempt_id' => $r->student_assessment_attempt_id,
            'assessment_id' => $attempts[$r->student_assessment_attempt_id]?->school_assessment_id,
            'student_name' => $names[$attempts[$r->student_assessment_attempt_id]?->student_id] ?? 'Siswa',
            'exam_title' => $assessments[$attempts[$r->student_assessment_attempt_id]?->school_assessment_id]?->title,
            'class_name' => $classNames[$assessments[$attempts[$r->student_assessment_attempt_id]?->school_assessment_id]?->school_class_id] ?? '-',
            'count' => (int) ($attempts[$r->student_assessment_attempt_id]?->tab_switch_count ?? 0),
            'limit' => AssessmentAntiCheatController::strikeLimitFor($attempts[$r->student_assessment_attempt_id] ?? null),
            'expires_in' => $r->expires_at->diffInSeconds(now()),
            'expires_at' => $r->expires_at->toIso8601String(),
        ])->values();

        // pending entry-denial revocations (guru asked, PIC decides)
        $revocations = ProctorEntryRequest::whereIn('school_assessment_id', $ids)
            ->where('status', 'denied')
            ->where('revoke_status', 'pending')
            ->get()
            ->map(fn (ProctorEntryRequest $e) => [
                'type' => 'entry_revocation',
                'request_id' => $e->id,
                'attempt_id' => null,
                'assessment_id' => $e->school_assessment_id,
                'student_name' => $names[$e->student_id] ?? 'Siswa',
                'exam_title' => $assessments[$e->school_assessment_id]?->title,
                'class_name' => $classNames[$assessments[$e->school_assessment_id]?->school_class_id] ?? '-',
                'count' => 0,
                'limit' => 0,
                'expires_in' => $e->revoke_expires_at?->diffInSeconds(now()) ?? 0,
                'expires_at' => $e->revoke_expires_at?->toIso8601String(),
            ])->values();

        $requestsPayload = $requestsPayload->merge($revocations)->sortBy('expires_at')->values();

        $exams = $assessments->map(fn (SchoolAssessment $a) => [
            'assessment_id' => $a->id,
            'assessment_title' => $a->title,
            'class_name' => $classNames[$a->school_class_id] ?? '-',
            'time' => $a->start_date->timezone('Asia/Jakarta')->format('H:i').'–'.$a->end_date->timezone('Asia/Jakarta')->format('H:i'),
            // effective state: a proctor_auto_start school is 'running' while the
            // schedule window is open, so the PIC page no longer shows 'Belum
            // dimulai' while students are already flowing on a virtual session
            'state' => ProctorService::effectiveSessionState($a, $school),
            // true when the running state came from the schedule, not the
            // teacher's Mulai; the PIC UI can badge it like the dashboard does
            'virtual_running' => ProctorService::virtualRunning($a, $school),
            'pending_unlocks' => $requestsPayload->where('assessment_id', $a->id)->count(),
        ])->values();

        return response()->json([
            'exams' => $exams,
            'requests' => $requestsPayload,
            // unlock approval is granted to administrators too, entry-revocation approval is not
            'can_approve_unlock' => (bool) Auth::user()->can_approve_unlock,
        ]);
    }

    /**
     * Short-lived WebSocket token scoped to today's exams of this school.
     */
    public function token($role, $schoolName, $schoolId): JsonResponse
    {
        if (!$this->canView() || !$this->canCrossSchool((int) $schoolId)) {
            abort(403);
        }

        $schoolId = (int) $schoolId;
        $assessmentIds = $schoolId === 0
            ? $this->proctor->heldAssessmentIdsAllSchools()->all()
            : $this->proctor->heldTodayAssessmentIds($schoolId)->all();

        // The Rust service routes by the asm claim (assessment ids), not by sch: the
        // all-schools token therefore carries every held assessment id and receives
        // live events instead of polling. sch=0 is inert.
        return response()->json([
            'url' => config('proctor.ws_url'),
            'token' => $this->proctor->token(Auth::id(), null, $assessmentIds, schoolId: $schoolId),
        ]);
    }

    /**
     * Student token scoped to their own attempt (unlocks) or to their user id (entry decisions while waiting).
     */
    public function studentToken(Request $request): JsonResponse
    {
        $attempt = StudentAssessmentAttempt::where('student_id', Auth::id())
            ->where('school_assessment_id', $request->integer('assessment_id'))
            ->first();

        $examId = $request->integer('assessment_id');
        $waiting = ProctorEntryRequest::where('student_id', Auth::id())->where('school_assessment_id', $examId)->exists();
        if (!$attempt && !$waiting) {
            abort(403);
        }

        // no attempt yet: a waiting student gets a user-only token, which receives just their own entry decision
        return response()->json([
            'url' => config('proctor.ws_url'),
            'token' => $this->proctor->token(Auth::id(), $attempt?->id, [], $examId),
        ]);
    }

    /**
     * Admin page: assign the unlock-approver flag (PIC).
     */
    public function approversPage(): View
    {
        $this->ensureAdmin();

        return view('features.lms.administrator.proctor-approvers');
    }

    public function approversData(Request $request): JsonResponse
    {
        $this->ensureAdmin();

        $query = UserAccount::whereIn('role', ProctorService::VIEW_ROLES);
        $term = trim((string) $request->query('q'));
        if ($term !== '') {
            $query->where('email', 'like', "%{$term}%");
        }

        return response()->json([
            'users' => $query->orderByDesc('can_approve_unlock')->orderBy('email')
                ->limit(50)
                ->get(['id', 'email', 'role', 'can_approve_unlock']),
        ]);
    }

    public function approversToggle(Request $request, int $userId): JsonResponse
    {
        $this->ensureAdmin();

        $validated = $request->validate(['enabled' => 'required|boolean']);

        $user = UserAccount::whereIn('role', ProctorService::VIEW_ROLES)->findOrFail($userId);
        $user->update(['can_approve_unlock' => $validated['enabled']]);
        $this->proctor->audit($user->can_approve_unlock ? 'pic_granted' : 'pic_revoked', [
            'school_partner_id' => $user->SchoolStaffProfile?->school_partner_id,
            'student_id' => null,
            'detail' => ['target_user_id' => $user->id, 'target_email' => $user->email],
        ]);

        return response()->json(['status' => 'ok', 'can_approve_unlock' => $user->can_approve_unlock]);
    }

    public function approverSearch(Request $request): JsonResponse
    {
        $this->ensureAdmin();

        $term = trim((string) $request->query('q'));
        if (mb_strlen($term) < 3) {
            return response()->json(['users' => []]);
        }

        return $this->approversData($request);
    }

    public function approverToggle(Request $request, $role, $schoolName, $schoolId, int $userId): JsonResponse
    {
        return $this->approversToggle($request, $userId);
    }

    private function ensureAdmin(): void
    {
        if (!ProctorService::hasRole(Auth::user(), ProctorService::APPROVER_ADMIN_ROLES)) {
            abort(403);
        }
    }

    private function canView(): bool
    {
        return ProctorService::hasRole(Auth::user(), ProctorService::VIEW_ROLES);
    }

    /** schoolId=0 (all schools) is a platform-admin-only view. */
    private function canCrossSchool(int $schoolId): bool
    {
        return ProctorService::canCrossSchool(Auth::user(), $schoolId);
    }
}
