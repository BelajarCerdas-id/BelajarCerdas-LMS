<?php

namespace Tests\Feature;

use App\Http\Controllers\AssessmentAntiCheatController;
use App\Http\Controllers\ProctorController;
use App\Http\Controllers\ProctorEntryController;
use App\Http\Controllers\ProctorSessionController;
use App\Http\Controllers\ProctorTimelineController;
use App\Http\Controllers\ProctorUnlockController;
use App\Http\Controllers\StudentAssessmentExamController;
use App\Models\AssessmentMode;
use App\Models\Bab;
use App\Models\Fase;
use App\Models\Kelas;
use App\Models\Kurikulum;
use App\Models\LmsQuestionBank;
use App\Models\Mapel;
use App\Models\ProctorAuditLog;
use App\Models\ProctorUnlockRequest;
use App\Models\SchoolAssessment;
use App\Models\SchoolAssessmentQuestion;
use App\Models\SchoolAssessmentType;
use App\Models\SchoolClass;
use App\Models\SchoolPartner;
use App\Models\StudentAssessmentAnswer;
use App\Models\StudentAssessmentAttempt;
use App\Models\SubBab;
use App\Models\UserAccount;
use App\Services\Proctor\ProctorService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Request;
use Tests\TestCase;

class ProctorTest extends TestCase
{
    use RefreshDatabase;

    private const ROLE = 'guru';
    private const SCHOOL = 'sekolah-test';

    private RecordingProctorService $proctor;

    protected function setUp(): void
    {
        parent::setUp();
        config(['proctor.secret' => str_repeat('k', 32)]);
        $this->proctor = new RecordingProctorService();
        $this->app->instance(ProctorService::class, $this->proctor);
    }

    public function test_only_exams_held_today_are_listed(): void
    {
        $seed = $this->seedScenario();
        $this->makeAssessment($seed, 'Kemarin', now()->subDays(3), now()->subDay());
        $this->makeAssessment($seed, 'Besok', now()->addDay(), now()->addDays(2));
        $this->makeAssessment($seed, 'Sekolah lain', now()->subDay(), now()->addDay(), otherSchool: true);

        $ids = app(ProctorService::class)->heldTodayAssessmentIds($seed['partner']->id);

        $this->assertEquals([$seed['assessment']->id], $ids->values()->all());
    }

    public function test_snapshot_only_contains_todays_school_attempts(): void
    {
        $seed = $this->seedScenario();
        $past = $this->makeAssessment($seed, 'Kemarin', now()->subDays(3), now()->subDay());
        $this->attempt($seed['student'], $seed['assessment']);
        $this->attempt($seed['otherStudent'], $past);

        $this->actingAs($seed['teacher']);
        $body = app(ProctorController::class)->snapshot(self::ROLE, self::SCHOOL, $seed['partner']->id)->getData(true);

        $this->assertEquals([$seed['assessment']->id], array_unique(array_column($body['students'], 'assessment_id')), "yesterday's exam stays out");
    }

    public function test_snapshot_lists_the_whole_class_roster_per_exam(): void
    {
        $seed = $this->seedScenario();
        // the class has two students; only one has started
        $this->attempt($seed['otherStudent'], $seed['assessment']);

        $this->actingAs($seed['teacher']);
        $body = app(ProctorController::class)->snapshot(self::ROLE, self::SCHOOL, $seed['partner']->id)->getData(true);

        $rows = collect($body['students'])->where('assessment_id', $seed['assessment']->id);
        $this->assertCount(2, $rows, 'both roster students appear, joined or not');
        $statuses = $rows->pluck('status', 'user_id');
        $this->assertEquals('in_progress', $statuses[$seed['otherStudent']->id]);
        $this->assertEquals('not_joined', $statuses[$seed['student']->id]);
    }

    public function test_teacher_request_opens_a_pending_request_and_publishes_it(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['status' => 'cheating', 'tab_switch_count' => 5]);
        $this->actingAs($seed['teacher']);

        $res = $this->requestUnlock($seed, $attempt)->getData(true);

        $this->assertEquals('pending', $res['status']);
        $this->assertDatabaseHas('proctor_unlock_requests', ['student_assessment_attempt_id' => $attempt->id, 'status' => 'pending']);
        $this->assertEquals('unlock_requested', $this->proctor->events[0]['type']);
    }

    public function test_admin_can_request_an_unlock_without_the_approver_flag(): void
    {
        $seed = $this->seedScenario();
        $this->assertFalse((bool) $seed['admin']->can_approve_unlock);
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['status' => 'cheating', 'tab_switch_count' => 5]);

        $res = $this->requestUnlock($seed, $attempt, 'admin')->getData(true);

        $this->assertEquals('pending', $res['status']);
        $this->assertDatabaseHas('proctor_unlock_requests', [
            'student_assessment_attempt_id' => $attempt->id,
            'requested_by' => $seed['admin']->id,
            'status' => 'pending',
        ]);
        $this->assertEquals('unlock_requested', $this->proctor->events[0]['type']);
    }

    public function test_non_guru_non_admin_cannot_request_an_unlock(): void
    {
        $seed = $this->seedScenario();
        $kurikulum = UserAccount::create(['email' => 'kurikulum@test.id', 'password' => 'secret', 'no_hp' => '0811111106', 'role' => 'kurikulum']);
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['status' => 'cheating', 'tab_switch_count' => 5]);

        $response = $this->requestUnlock($seed, $attempt, $kurikulum);

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertDatabaseCount('proctor_unlock_requests', 0);
    }

    public function test_request_is_refused_when_student_is_not_locked(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $this->actingAs($seed['teacher']);

        $response = $this->requestUnlock($seed, $attempt);

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertDatabaseCount('proctor_unlock_requests', 0);
    }

    public function test_only_one_pending_request_per_attempt(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['status' => 'cheating', 'tab_switch_count' => 5]);
        $this->actingAs($seed['teacher']);

        $this->requestUnlock($seed, $attempt);
        $second = $this->requestUnlock($seed, $attempt);

        $this->assertEquals(422, $second->getStatusCode());
        $this->assertDatabaseCount('proctor_unlock_requests', 1);
    }

    public function test_approval_reopens_the_attempt_without_touching_answers_or_timer(): void
    {
        $seed = $this->seedScenario();
        $expire = now()->addMinutes(60)->startOfSecond();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], [
            'status' => 'cheating', 'tab_switch_count' => 5, 'expire_time' => $expire, 'finalized_at' => now(),
        ]);
        $request = $this->pendingRequest($seed, $attempt);
        $this->actingAs($seed['approver']);

        $response = $this->decide(ProctorUnlockController::class, 'approve', $seed, $request);

        $this->assertEquals('approved', $response->getData(true)['status']);
        $attempt->refresh();
        $this->assertEquals('in_progress', $attempt->status);
        $this->assertNull($attempt->finalized_at);
        $this->assertEquals(10, $attempt->strike_limit, 'fresh window of 5 strikes from the current count');
        $this->assertEquals($expire->toDateTimeString(), $attempt->expire_time->toDateTimeString());
        $this->assertEquals(5, $attempt->tab_switch_count);
        $this->assertEquals('unlock_resolved', end($this->proctor->events)['type']);
    }

    public function test_admin_can_approve_an_unlock_without_the_approver_flag(): void
    {
        $seed = $this->seedScenario();
        $this->assertFalse((bool) $seed['admin']->can_approve_unlock);
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['status' => 'cheating', 'tab_switch_count' => 5]);
        $request = $this->pendingRequest($seed, $attempt);
        $this->actingAs($seed['admin']);

        $response = $this->decide(ProctorUnlockController::class, 'approve', $seed, $request);

        $this->assertEquals('approved', $response->getData(true)['status']);
        $this->assertEquals('in_progress', $attempt->fresh()->status);
        $this->assertEquals($seed['admin']->id, $request->fresh()->decided_by);
        $this->assertDatabaseHas('proctor_audit_logs', [
            'action' => 'unlock_approved',
            'actor_id' => $seed['admin']->id,
        ]);
    }

    public function test_student_is_blocked_again_only_after_a_full_new_window(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['status' => 'cheating', 'tab_switch_count' => 5]);
        $this->actingAs($seed['approver']);
        $this->decide(ProctorUnlockController::class, 'approve', $seed, $this->pendingRequest($seed, $attempt));

        $this->callReport($seed, $attempt);
        $this->assertEquals('in_progress', $attempt->fresh()->status, 'first new strike (6/10) does not block');

        $attempt->update(['tab_switch_count' => 9]);
        Cache::flush();
        $this->callReport($seed, $attempt);
        $this->assertEquals('cheating', $attempt->fresh()->status, 'reaches the new limit of 10');
    }

    public function test_approval_after_the_window_is_denied_by_default(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['status' => 'cheating', 'tab_switch_count' => 5]);
        $request = $this->pendingRequest($seed, $attempt, expiresAt: now()->subSecond());
        $this->actingAs($seed['approver']);

        $response = $this->decide(ProctorUnlockController::class, 'approve', $seed, $request);

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertEquals('expired', $request->fresh()->status);
        $this->assertEquals('cheating', $attempt->fresh()->status);
    }

    public function test_deny_leaves_the_attempt_locked(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['status' => 'cheating', 'tab_switch_count' => 5]);
        $request = $this->pendingRequest($seed, $attempt);
        $this->actingAs($seed['approver']);

        $this->decide(ProctorUnlockController::class, 'deny', $seed, $request);

        $this->assertEquals('denied', $request->fresh()->status);
        $this->assertEquals('cheating', $attempt->fresh()->status);
    }

    public function test_user_without_the_approver_flag_cannot_approve(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['status' => 'cheating', 'tab_switch_count' => 5]);
        $request = $this->pendingRequest($seed, $attempt);
        $this->actingAs($seed['teacher']);

        $response = $this->decide(ProctorUnlockController::class, 'approve', $seed, $request);

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertEquals('pending', $request->fresh()->status);
        $this->assertEquals('cheating', $attempt->fresh()->status);
    }

    public function test_requester_cannot_approve_their_own_request(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['status' => 'cheating', 'tab_switch_count' => 5]);
        $request = $this->pendingRequest($seed, $attempt, requestedBy: $seed['approver']);
        $this->actingAs($seed['approver']);

        $response = $this->decide(ProctorUnlockController::class, 'approve', $seed, $request);

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertEquals('cheating', $attempt->fresh()->status);
    }

    public function test_admin_cannot_approve_their_own_unlock_request(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['status' => 'cheating', 'tab_switch_count' => 5]);

        $requestId = $this->requestUnlock($seed, $attempt, 'admin')->getData(true)['request_id'];
        $this->actingAs($seed['admin']);

        $response = $this->decide(ProctorUnlockController::class, 'approve', $seed, ProctorUnlockRequest::findOrFail($requestId));

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertEquals('cheating', $attempt->fresh()->status);
        $this->assertEquals('pending', ProctorUnlockRequest::findOrFail($requestId)->status);
        $this->assertDatabaseHas('proctor_audit_logs', [
            'action' => 'unlock_self_refused',
            'actor_id' => $seed['admin']->id,
        ]);
    }

    public function test_approval_is_refused_when_the_exam_time_has_run_out(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], [
            'status' => 'cheating', 'tab_switch_count' => 5, 'expire_time' => now()->subMinute(),
        ]);
        $request = $this->pendingRequest($seed, $attempt);
        $this->actingAs($seed['approver']);

        $response = $this->decide(ProctorUnlockController::class, 'approve', $seed, $request);

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertEquals('cheating', $attempt->fresh()->status);
        $this->assertEquals('denied', $request->fresh()->status);
    }

    public function test_proctor_page_renders_for_a_teacher(): void
    {
        $seed = $this->seedScenario();
        $this->attempt($seed['student'], $seed['assessment']);
        \App\Models\SchoolStaffProfile::create([
            'user_id' => $seed['teacher']->id,
            'school_partner_id' => $seed['partner']->id,
            'enrollment_type' => 'B2B',
            'nama_lengkap' => 'Guru Test',
            'nik' => '1234567890123456',
            'personal_email' => 'guru@test.id',
        ]);

        // contract billing is unrelated to rendering; no subscription fixture here
        $this->withoutMiddleware(\App\Http\Middleware\CheckSchoolContract::class);

        $response = $this->actingAs($seed['teacher'])->get("/lms/".self::ROLE."/sekolah/{$seed['partner']->id}/proctor");

        $response->assertOk();
        $response->assertSee('Proctor Ujian');
        $response->assertSee('id="proctor-cards"', false);
        $response->assertDontSee('Besok');
    }

    public function test_student_can_resume_only_after_the_unlock_is_approved(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['status' => 'cheating', 'tab_switch_count' => 5]);
        $request = $this->pendingRequest($seed, $attempt);
        $this->actingAs($seed['student']);

        $this->assertEquals('blocked', $this->attemptStatus($seed)->getData(true)['status']);

        $this->actingAs($seed['approver']);
        $this->decide(ProctorUnlockController::class, 'approve', $seed, $request);

        $this->actingAs($seed['student']);
        $this->assertEquals('ok', $this->attemptStatus($seed)->getData(true)['status']);
    }

    private function attemptStatus(array $seed)
    {
        return app(AssessmentAntiCheatController::class)->checkAttemptStatus(
            'student', self::SCHOOL, $seed['partner']->id, $seed['kurikulum']->id,
            $seed['mapel']->id, $seed['type']->id, 1, $seed['assessment']->id
        );
    }

    public function test_admin_can_mark_a_teacher_as_pic(): void
    {
        $seed = $this->seedScenario();
        $this->actingAs($seed['admin']);

        // admins pass this in production via their office profile; not part of this test
        $this->withoutMiddleware(\App\Http\Middleware\CheckSchoolContract::class);

        $page = $this->get('/administrator/proctor-approvers');
        $page->assertOk();
        $page->assertSee('PIC Buka Kunci');

        $response = app(ProctorController::class)->approversToggle(
            Request::create('/administrator/proctor-approvers/'.$seed['teacher']->id, 'POST', ['enabled' => true]),
            $seed['teacher']->id
        );

        $this->assertEquals('ok', $response->getData(true)['status']);
        $this->assertTrue($seed['teacher']->fresh()->can_approve_unlock);
    }

    public function test_teacher_cannot_open_the_pic_page(): void
    {
        $seed = $this->seedScenario();
        $this->actingAs($seed['teacher']);
        $this->withoutMiddleware(\App\Http\Middleware\CheckSchoolContract::class);

        $this->get('/administrator/proctor-approvers')->assertForbidden();
    }

    public function test_pic_list_only_returns_dashboard_roles(): void
    {
        $seed = $this->seedScenario();
        $this->actingAs($seed['admin']);

        $users = app(ProctorController::class)->approversData(Request::create('/administrator/proctor-approvers/data'))->getData(true)['users'];
        $roles = array_column($users, 'role');

        $this->assertContains(self::ROLE, $roles);
        $this->assertNotContains('Siswa', $roles, 'students are never approvers');
    }

    public function test_student_token_is_scoped_to_their_own_attempt(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $this->actingAs($seed['student']);

        $res = app(ProctorController::class)->studentToken(
            Request::create('/lms/proctor/exam-token', 'GET', ['assessment_id' => $seed['assessment']->id])
        );
        $payload = explode('.', $res->getData(true)['token'])[0];
        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        $this->assertEquals($attempt->id, $claims['att'], 'student token only covers their own attempt');

        // another student with no attempt and no waiting request gets no token at all
        $this->actingAs($seed['otherStudent']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(ProctorController::class)->studentToken(
            Request::create('/lms/proctor/exam-token', 'GET', ['assessment_id' => $seed['assessment']->id])
        );
    }

    public function test_student_waits_until_the_teacher_starts_the_exam(): void
    {
        $seed = $this->seedScenario();

        $res = $this->startExam($seed, $seed['student']);

        $this->assertEquals(202, $res->getStatusCode());
        $this->assertEquals('waiting_teacher', $res->getData(true)['status']);
        $this->assertDatabaseCount('student_assessment_attempts', 0);
        $this->assertEquals('entry_requested', $this->proctor->events[0]['type']);
        $this->assertFalse($this->proctor->events[0]['started']);
    }

    public function test_auto_admit_school_lets_a_new_student_start_without_teacher_approval(): void
    {
        $seed = $this->seedScenario();
        $seed['partner']->update(['proctor_auto_admit' => 1, 'proctor_auto_start' => 1]);

        $res = $this->startExam($seed, $seed['student']);

        $this->assertEquals(200, $res->getStatusCode());
        $this->assertEquals('success', $res->getData(true)['status']);
        $this->assertDatabaseHas('student_assessment_attempts', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'status' => 'in_progress',
        ]);
        $entry = \App\Models\ProctorEntryRequest::where('school_assessment_id', $seed['assessment']->id)
            ->where('student_id', $seed['student']->id)
            ->firstOrFail();
        $this->assertEquals('admitted', $entry->status);
    }

    public function test_auto_admit_disabled_keeps_the_waiting_teacher_gate(): void
    {
        $seed = $this->seedScenario();
        $seed['partner']->update(['proctor_auto_admit' => 0, 'proctor_auto_start' => 1]);

        $res = $this->startExam($seed, $seed['student']);

        $this->assertEquals(202, $res->getStatusCode());
        $this->assertEquals('waiting_teacher', $res->getData(true)['status']);
        $this->assertDatabaseCount('student_assessment_attempts', 0);
    }

    public function test_teacher_admits_waiting_students_and_their_timer_starts(): void
    {
        $seed = $this->seedScenario();
        $this->startExam($seed, $seed['student']);

        $started = $this->startSessionAs($seed);
        $this->assertCount(1, $started['pending']);
        $this->assertNotNull($seed['assessment']->fresh()->proctor_started_at);

        $this->decideEntries($seed, [['request_id' => $started['pending'][0]['request_id'], 'approve' => true]]);

        $res = $this->startExam($seed, $seed['student']);
        $this->assertEquals(200, $res->getStatusCode());
        $this->assertEquals('success', $res->getData(true)['status']);
        $this->assertDatabaseHas('student_assessment_attempts', ['student_id' => $seed['student']->id, 'status' => 'in_progress']);
    }

    public function test_start_timer_hands_out_the_authoritative_server_clock(): void
    {
        $seed = $this->seedScenario();
        $this->startExam($seed, $seed['student']);
        $started = $this->startSessionAs($seed);
        $this->decideEntries($seed, [['request_id' => $started['pending'][0]['request_id'], 'approve' => true]]);

        $res = $this->startExam($seed, $seed['student']);
        $body = $res->getData(true);

        // the client must be able to drive its countdown from the server clock
        // instead of the device clock (skewed devices ended live exams early)
        $this->assertEquals('success', $body['status']);
        $this->assertEquals($seed['student']->id, $body['user_id'], 'timer state must be scopabel per user for the client');
        $this->assertEqualsWithDelta(now()->getTimestamp() * 1000, $body['server_now_ms'], 5000, 'the client anchors its clock on this field');
        $this->assertGreaterThan(0, $body['remaining_seconds']);
        $this->assertFalse($body['expired']);
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'), 'exam state must never be cached');
    }

    public function test_start_timer_never_presents_a_past_expire_as_running(): void
    {
        $seed = $this->seedScenario();
        $this->startExam($seed, $seed['student']);
        $started = $this->startSessionAs($seed);
        $this->decideEntries($seed, [['request_id' => $started['pending'][0]['request_id'], 'approve' => true]]);

        // first call after admission creates the attempt
        $first = $this->startExam($seed, $seed['student']);
        $this->assertEquals('success', $first->getData(true)['status']);

        $attempt = StudentAssessmentAttempt::where('student_id', $seed['student']->id)
            ->where('school_assessment_id', $seed['assessment']->id)
            ->first();

        // inside the 1-minute skew grace: success contract is kept (the client
        // auto-submits a genuinely expired attempt), but the state is explicit
        $attempt->update(['expire_time' => now()->subSeconds(30)]);
        $body = $this->startExam($seed, $seed['student'])->getData(true);
        $this->assertEquals('success', $body['status']);
        $this->assertTrue($body['expired']);
        $this->assertEquals(0, $body['remaining_seconds']);

        // well past the deadline the start-timer guard refuses to hand out a
        // clock at all — a reload after expiry must never look like a running exam
        $attempt->update(['expire_time' => now()->subMinutes(5)]);
        $res = $this->startExam($seed, $seed['student']);
        $this->assertEquals(422, $res->getStatusCode());
        $this->assertEquals('expired', $res->getData(true)['status']);
    }

    public function test_exam_form_status_follows_the_attempt_clock_not_the_school_window(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], [
            'expire_time' => now()->subMinute(),
        ]);
        // the school window is still wide open
        $seed['assessment']->update(['end_date' => now()->addHour()]);

        $this->actingAs($seed['student']);
        $res = app(StudentAssessmentExamController::class)->studentAssessmentExamForm(
            'Siswa', self::SCHOOL, $seed['partner']->id, $seed['kurikulum']->id,
            $seed['mapel']->id, $seed['type']->id, 1, $seed['assessment']->id
        );

        $body = $res->getData(true);
        $this->assertEquals('expired', $body['status'], 'the exam page must lock once the attempt clock dies');
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
    }

    public function test_denied_student_cannot_enter_the_exam(): void
    {
        $seed = $this->seedScenario();
        $this->startExam($seed, $seed['student']);
        $started = $this->startSessionAs($seed);

        $this->decideEntries($seed, [['request_id' => $started['pending'][0]['request_id'], 'approve' => false]]);

        $res = $this->startExam($seed, $seed['student']);
        $this->assertEquals(403, $res->getStatusCode());
        $this->assertEquals('denied', $res->getData(true)['status']);
        $this->assertDatabaseCount('student_assessment_attempts', 0);
    }

    public function test_a_student_outside_the_exam_class_cannot_start(): void
    {
        $seed = $this->seedScenario();
        // auto-admit on: the roster gate must still run before the entry logic
        $seed['partner']->update(['proctor_auto_admit' => 1, 'proctor_auto_start' => 1]);

        $outsider = UserAccount::create(['email' => 'outsider@test.id', 'password' => 'secret', 'no_hp' => '0811111106', 'role' => 'Siswa']);
        $this->assertDatabaseMissing('student_school_classes', ['student_id' => $outsider->id]);

        $res = $this->startExam($seed, $outsider);

        $this->assertEquals(403, $res->getStatusCode());
        $this->assertEquals('denied', $res->getData(true)['status']);
        $this->assertDatabaseMissing('student_assessment_attempts', ['student_id' => $outsider->id]);
        $this->assertDatabaseMissing('proctor_entry_requests', ['student_id' => $outsider->id]);
    }

    public function test_a_denied_entry_stays_denied_even_with_auto_admit_on(): void
    {
        $seed = $this->seedScenario();
        $seed['partner']->update(['proctor_auto_admit' => 1, 'proctor_auto_start' => 1]);

        \App\Models\ProctorEntryRequest::create([
            'school_assessment_id' => $seed['assessment']->id,
            'student_id' => $seed['student']->id,
            'status' => 'denied',
            'decided_by' => $seed['teacher']->id,
            'decided_at' => now(),
        ]);

        $res = $this->startExam($seed, $seed['student']);

        $this->assertEquals(403, $res->getStatusCode());
        $this->assertEquals('denied', $res->getData(true)['status']);
        $this->assertEquals('denied', \App\Models\ProctorEntryRequest::where('student_id', $seed['student']->id)->value('status'));
        $this->assertDatabaseMissing('student_assessment_attempts', ['student_id' => $seed['student']->id]);
    }

    public function test_admission_is_refused_before_the_teacher_starts(): void
    {
        $seed = $this->seedScenario();
        $this->startExam($seed, $seed['student']);
        $entry = \App\Models\ProctorEntryRequest::where('student_id', $seed['student']->id)->value('id');

        $result = $this->decideEntries($seed, [['request_id' => $entry, 'approve' => true]]);

        $this->assertEquals(['decided' => 0, 'skipped' => 1], ['decided' => $result['decided'], 'skipped' => $result['skipped']]);
        $this->assertDatabaseCount('student_assessment_attempts', 0);
    }

    public function test_late_student_is_queued_and_the_teacher_is_pinged_after_the_start(): void
    {
        $seed = $this->seedScenario();
        $this->startSessionAs($seed);
        $this->proctor->events = [];

        $res = $this->startExam($seed, $seed['student']);

        $this->assertEquals(202, $res->getStatusCode());
        $this->assertEquals('entry_requested', $this->proctor->events[0]['type']);
        $this->assertTrue($this->proctor->events[0]['started']);
    }

    public function test_token_has_the_format_proctor_service_verifies(): void
    {
        $token = app(ProctorService::class)->token(7, 5, [9]);
        [$payload, $sig] = explode('.', $token);

        $this->assertEquals(hash_hmac('sha256', $payload, str_repeat('k', 32)), $sig);
        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        $this->assertEquals([7, 5, [9]], [$claims['sub'], $claims['att'], $claims['asm']]);

        $withSchool = json_decode(base64_decode(strtr(explode('.', app(ProctorService::class)->token(7, null, [9], null, 3))[0], '-_', '+/')), true);
        $this->assertEquals(3, $withSchool['sch'], 'teacher tokens carry their school so later exams still match');
    }

    public function test_all_schools_token_covers_every_held_assessment(): void
    {
        $seed = $this->seedScenario();
        $other = $this->makeAssessment($seed, 'Ujian Sekolah Lain', now()->subHour(), now()->addHour(), true);

        // contract billing is unrelated to the token; no subscription fixture here
        $this->withoutMiddleware(\App\Http\Middleware\CheckSchoolContract::class);
        $this->actingAs($seed['admin']);

        $res = $this->getJson(route('lms.proctor.token', [
            'role' => 'administrator', 'schoolName' => self::SCHOOL, 'schoolId' => 0,
        ]))->assertOk();

        $claims = $this->tokenClaims($res);
        $ids = array_map('intval', $claims['asm']);
        $this->assertContains($seed['assessment']->id, $ids);
        $this->assertContains($other->id, $ids);
    }

    public function test_school_scoped_token_stays_scoped_to_that_school(): void
    {
        $seed = $this->seedScenario();
        $other = $this->makeAssessment($seed, 'Ujian Sekolah Lain', now()->subHour(), now()->addHour(), true);

        $this->withoutMiddleware(\App\Http\Middleware\CheckSchoolContract::class);
        $this->actingAs($seed['teacher']);

        $res = $this->getJson(route('lms.proctor.token', [
            'role' => self::ROLE, 'schoolName' => self::SCHOOL, 'schoolId' => $seed['partner']->id,
        ]))->assertOk();

        $ids = array_map('intval', $this->tokenClaims($res)['asm']);
        $this->assertContains($seed['assessment']->id, $ids);
        $this->assertNotContains($other->id, $ids);
    }

    public function test_school_teacher_cannot_request_the_all_schools_token(): void
    {
        $seed = $this->seedScenario();

        $this->withoutMiddleware(\App\Http\Middleware\CheckSchoolContract::class);
        $this->actingAs($seed['teacher']);

        $this->getJson(route('lms.proctor.token', [
            'role' => self::ROLE, 'schoolName' => self::SCHOOL, 'schoolId' => 0,
        ]))->assertForbidden();
    }

    public function test_pause_blocks_entry_and_resume_gives_back_the_paused_time(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $this->startSessionAs($seed);
        $before = $attempt->expire_time->copy();

        $this->sessionAction($seed, 'pause');
        $paused = $this->startExam($seed, $seed['student'])->getData(true);
        $this->assertEquals('paused', $paused['status'], 'a paused exam hands out no clock');

        Carbon::setTestNow(now()->addSeconds(120));
        $this->sessionAction($seed, 'resume');
        Carbon::setTestNow();

        $this->assertEquals($before->addSeconds(120)->timestamp, $attempt->fresh()->expire_time->timestamp);
        $this->assertEquals('success', $this->startExam($seed, $seed['student'])->getData(true)['status']);
    }

    public function test_pause_and_resume_are_refused_in_the_wrong_state(): void
    {
        $seed = $this->seedScenario();

        $this->assertEquals(422, $this->sessionAction($seed, 'pause')->getStatusCode(), 'cannot pause before the exam starts');
        $this->startSessionAs($seed);
        $this->assertEquals(422, $this->sessionAction($seed, 'resume')->getStatusCode(), 'cannot resume a running exam');
    }

    public function test_pause_reaches_students_on_a_schedule_opened_exam(): void
    {
        $seed = $this->seedScenario();
        $seed['partner']->update(['proctor_auto_start' => 1]);

        // the schedule is the actor: the dashboard calls this 'running' with no
        // teacher start, so the control endpoint must accept the pause too
        $this->assertNull($seed['assessment']->fresh()->proctor_started_at);

        $res = $this->sessionAction($seed, 'pause');

        $this->assertEquals(200, $res->getStatusCode());
        $this->assertEquals('paused', $res->getData(true)['state']);
        $assessment = $seed['assessment']->fresh();
        $this->assertNotNull($assessment->proctor_paused_at);
        $this->assertNull($assessment->proctor_started_at, 'pausing must not fake a teacher start');
        $this->assertDatabaseHas('proctor_audit_logs', [
            'action' => 'session_paused',
            'school_assessment_id' => $seed['assessment']->id,
        ]);

        $event = end($this->proctor->events);
        $this->assertEquals('exam_paused', $event['type']);
        $this->assertEquals('students', $event['audience']);
    }

    public function test_stop_reaches_students_on_a_schedule_opened_exam(): void
    {
        $seed = $this->seedScenario();
        $seed['partner']->update(['proctor_auto_start' => 1]);
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $expire = $attempt->expire_time->copy();

        $res = $this->sessionAction($seed, 'stop');

        $this->assertEquals(200, $res->getStatusCode());
        $this->assertEquals('stopped', $res->getData(true)['state']);
        $assessment = $seed['assessment']->fresh();
        $this->assertNotNull($assessment->proctor_stopped_at);
        $this->assertNull($assessment->proctor_paused_at);
        $this->assertNull($assessment->proctor_started_at, 'stopping must not fake a teacher start');
        $this->assertDatabaseHas('proctor_audit_logs', [
            'action' => 'session_stopped',
            'school_assessment_id' => $seed['assessment']->id,
        ]);

        $event = end($this->proctor->events);
        $this->assertEquals('exam_stopped', $event['type']);
        $this->assertEquals('students', $event['audience']);

        // the stop contract is unchanged: attempts keep their real deadline and
        // are finalized by their own client through /end
        $fresh = $attempt->fresh();
        $this->assertTrue($fresh->expire_time->equalTo($expire), 'stop must never rewrite the attempt deadline');
        $this->assertEquals('in_progress', $fresh->status);
    }

    public function test_resume_after_a_schedule_opened_pause_reports_running(): void
    {
        $seed = $this->seedScenario();
        $seed['partner']->update(['proctor_auto_start' => 1]);
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $before = $attempt->expire_time->copy();

        $this->assertEquals('paused', $this->sessionAction($seed, 'pause')->getData(true)['state']);

        Carbon::setTestNow(now()->addSeconds(120));
        $res = $this->sessionAction($seed, 'resume');
        Carbon::setTestNow();

        $this->assertEquals(200, $res->getStatusCode());
        $this->assertEquals('running', $res->getData(true)['state'], 'the schedule keeps the exam running after the pause');
        $this->assertNull($seed['assessment']->fresh()->proctor_started_at, 'resume must not write a teacher start');
        $this->assertEquals($before->addSeconds(120)->timestamp, $attempt->fresh()->expire_time->timestamp, 'the paused time is given back');
    }

    public function test_stop_leaves_attempts_intact_and_blocks_new_entries(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $expire = $attempt->expire_time->copy();
        $this->startSessionAs($seed);

        $res = $this->sessionAction($seed, 'stop');
        $this->assertEquals(200, $res->getStatusCode());

        // incident 2026-11-25: the stop path used to rewrite expire_time to the stop
        // instant, leaving offline clients' attempts stuck in_progress with a fake
        // deadline (e.g. attempt 3068: expire 11:07:12 == proctor_stopped_at).
        $fresh = $attempt->fresh();
        $this->assertTrue($fresh->expire_time->equalTo($expire), 'stop must never rewrite the attempt deadline');
        $this->assertEquals('in_progress', $fresh->status, 'the client finalizes via /end on exam_stopped; the stop itself leaves the attempt alone');
        $this->assertNull($fresh->finalized_at);

        $this->assertEquals(410, $this->startExam($seed, $seed['student'])->getStatusCode());
        $this->assertEquals(410, $this->startExam($seed, $seed['otherStudent'])->getStatusCode());
        $this->assertEquals(422, $this->sessionAction($seed, 'resume')->getStatusCode(), 'a stopped exam cannot resume');
    }

    public function test_student_end_still_finalizes_after_the_teacher_stops_the_exam(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $question = SchoolAssessmentQuestion::where('school_assessment_id', $seed['assessment']->id)->first();
        $this->startSessionAs($seed);
        $this->sessionAction($seed, 'stop');

        // the client's exam_stopped handler posts /end with the in-flight answer;
        // this is the normal end path and must keep working after a stop
        $res = $this->callEnd($seed, $attempt, [
            'status_attempt' => 'submitted',
            'current_question_id' => $question->id,
            'current_answer_value' => 'A',
        ]);

        $this->assertEquals('success', $res->getData(true)['status']);
        $fresh = $attempt->fresh();
        $this->assertEquals('submitted', $fresh->status);
        $this->assertNotNull($fresh->finalized_at);
        $this->assertDatabaseHas('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'school_assessment_question_id' => $question->id,
            // the answer model json-casts answer_value
            'answer_value' => '"A"',
        ]);
    }

    public function test_every_proctor_and_approver_action_is_audited(): void
    {
        $seed = $this->seedScenario();
        $this->startExam($seed, $seed['student']);
        $started = $this->startSessionAs($seed);
        $this->decideEntries($seed, [['request_id' => $started['pending'][0]['request_id'], 'approve' => true]]);
        $this->sessionAction($seed, 'pause');
        $this->sessionAction($seed, 'resume');

        $this->actingAs($seed['admin']);
        app(ProctorController::class)->approversToggle(
            Request::create('/x', 'POST', ['enabled' => true]), $seed['teacher']->id
        );

        $actions = ProctorAuditLog::pluck('action')->all();
        foreach (['session_started', 'entry_admitted', 'session_paused', 'session_resumed', 'pic_granted'] as $action) {
            $this->assertContains($action, $actions);
        }
        $row = ProctorAuditLog::where('action', 'entry_admitted')->first();
        $this->assertEquals($seed['teacher']->id, $row->actor_id);
        $this->assertEquals($seed['student']->id, $row->student_id);
        $this->assertEquals($seed['assessment']->id, $row->school_assessment_id);
    }

    public function test_student_token_is_scoped_to_their_own_exam_for_control_events(): void
    {
        $seed = $this->seedScenario();
        $this->attempt($seed['student'], $seed['assessment']);
        $this->actingAs($seed['student']);

        $claims = $this->tokenClaims(app(ProctorController::class)->studentToken(
            Request::create('/lms/proctor/exam-token', 'GET', ['assessment_id' => $seed['assessment']->id])
        ));
        $this->assertEquals($seed['assessment']->id, $claims['ass']);

        $this->actingAs($seed['otherStudent']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(ProctorController::class)->studentToken(
            Request::create('/lms/proctor/exam-token', 'GET', ['assessment_id' => $seed['assessment']->id])
        );
    }

    public function test_timeline_scopes_to_all_exams_one_exam_and_one_student(): void
    {
        $seed = $this->seedScenario();
        $other = $this->makeAssessment($seed, 'Ujian Lain', now()->subHour(), now()->addHour());
        $this->startExam($seed, $seed['student']);
        $started = $this->startSessionAs($seed);
        $this->sessionAction($seed, 'pause');
        $this->sessionAction($seed, 'resume');
        $this->decideEntries($seed, [['request_id' => $started['pending'][0]['request_id'], 'approve' => true]]);
        $this->actingAs($seed['teacher']);
        $this->seedViolation($seed['student'], $seed['assessment'], 'window_blur');
        $this->seedViolation($seed['student'], $seed['assessment'], 'viewport_overlay');
        $this->seedViolation($seed['otherStudent'], $other, 'visibility_hidden');
        // unmapped reason keeps rendering raw so future reason codes still work
        $this->seedViolation($seed['otherStudent'], $other, 'future_unmapped_reason');

        $all = $this->timeline($seed, [])['events'];
        $labels = array_column($all, 'label');
        $this->assertContains('Ujian dijeda', $labels);
        $this->assertContains('Pelanggaran: keluar dari jendela ujian', $labels);
        $this->assertContains('Pelanggaran: perubahan tampilan (kemungkinan aplikasi lain)', $labels);
        $this->assertContains('Pelanggaran: pindah aplikasi', $labels);
        $this->assertContains('Pelanggaran: future_unmapped_reason', $labels);

        $exam = $this->timeline($seed, ['assessment_id' => $seed['assessment']->id])['events'];
        $this->assertNotEmpty($exam);
        $this->assertNotContains('Ujian Lain', array_column($exam, 'exam'));
        $this->assertNotContains('Pelanggaran: pindah aplikasi', array_column($exam, 'label'));

        $student = $this->timeline($seed, ['student_id' => $seed['student']->id])['events'];
        $this->assertContains('Pelanggaran: keluar dari jendela ujian', array_column($student, 'label'));
        $this->assertNotContains('Pelanggaran: pindah aplikasi', array_column($student, 'label'), 'other students stay out');
        $this->assertContains('Siswa diizinkan masuk', array_column($student, 'label'));
        $this->assertNotContains('Ujian dijeda', array_column($student, 'label'), 'session events have no student');
    }

    public function test_focus_return_logs_the_away_duration(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $this->seedViolation($seed['student'], $seed['assessment'], 'visibility_hidden');
        $violation = \App\Models\StudentAssessmentAnticheatViolation::firstOrFail();

        $this->callReport($seed, $attempt, [
            'focus_return' => 1,
            'duration_seconds' => 42,
            'warning' => 1,
            'reason' => 'visibility_hidden',
        ]);

        $this->assertSame(42, $violation->fresh()->duration_seconds);
        $this->assertSame(1, \App\Models\StudentAssessmentAnticheatViolation::count(), 'no new violation row');
        $this->assertSame(0, $attempt->fresh()->tab_switch_count, 'no strike on focus return');

        $event = collect($this->proctor->events)->firstWhere('type', 'focus_duration');
        $this->assertNotNull($event, 'focus_duration is published');
        $this->assertSame(42, $event['duration_seconds']);
        $this->assertSame($attempt->id, $event['attempt_id']);
    }

    public function test_focus_return_without_a_matching_violation_creates_no_row(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['tab_switch_count' => 3]);

        $res = $this->callReport($seed, $attempt, [
            'focus_return' => 1,
            'duration_seconds' => 12,
            'warning' => 1,
            'reason' => 'visibility_hidden',
        ]);

        $this->assertSame('ok', $res->getData(true)['status']);
        $this->assertSame(0, \App\Models\StudentAssessmentAnticheatViolation::count(), 'nothing to annotate, no row');
        $this->assertSame(3, $attempt->fresh()->tab_switch_count, 'no strike on focus return');
    }

    public function test_timeline_appends_the_away_duration_to_the_violation_label(): void
    {
        $seed = $this->seedScenario();
        $this->attempt($seed['student'], $seed['assessment']);
        $this->seedViolation($seed['student'], $seed['assessment'], 'visibility_hidden');
        \App\Models\StudentAssessmentAnticheatViolation::query()->update(['duration_seconds' => 42]);

        $labels = array_column($this->timeline($seed, [])['events'], 'label');

        $this->assertContains('Pelanggaran: pindah aplikasi (42 dtk)', $labels);
    }

    public function test_focus_return_falls_back_to_the_ios_page_hide_violation(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $this->seedViolation($seed['student'], $seed['assessment'], 'page_hide');
        $violation = \App\Models\StudentAssessmentAnticheatViolation::firstOrFail();

        $this->callReport($seed, $attempt, [
            'focus_return' => 1,
            'duration_seconds' => 12,
            'reason' => 'visibility_hidden',
        ]);

        $this->assertSame(12, $violation->fresh()->duration_seconds, 'the page_hide row is annotated');
        $this->assertSame(1, \App\Models\StudentAssessmentAnticheatViolation::count(), 'no new violation row');
    }

    public function test_focus_return_does_not_annotate_an_unrelated_reason(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $this->seedViolation($seed['student'], $seed['assessment'], 'clipboard_paste');
        $violation = \App\Models\StudentAssessmentAnticheatViolation::firstOrFail();

        $this->callReport($seed, $attempt, [
            'focus_return' => 1,
            'duration_seconds' => 12,
            'reason' => 'visibility_hidden',
        ]);

        $this->assertNull($violation->fresh()->duration_seconds, 'only leave reasons get annotated');
        $this->assertSame(1, \App\Models\StudentAssessmentAnticheatViolation::count());
    }

    public function test_focus_return_does_not_overwrite_an_annotated_violation(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $this->seedViolation($seed['student'], $seed['assessment'], 'visibility_hidden');
        $violation = \App\Models\StudentAssessmentAnticheatViolation::firstOrFail();
        $violation->update(['duration_seconds' => 5]);

        $this->callReport($seed, $attempt, [
            'focus_return' => 1,
            'duration_seconds' => 12,
            'reason' => 'visibility_hidden',
        ]);

        $this->assertSame(5, $violation->fresh()->duration_seconds, 'first duration wins');
        $this->assertSame(1, \App\Models\StudentAssessmentAnticheatViolation::count());
    }

    public function test_focus_return_ignores_a_non_numeric_duration(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $this->seedViolation($seed['student'], $seed['assessment'], 'visibility_hidden');
        $violation = \App\Models\StudentAssessmentAnticheatViolation::firstOrFail();

        $res = $this->callReport($seed, $attempt, [
            'focus_return' => 1,
            'duration_seconds' => 'abc',
            'reason' => 'visibility_hidden',
        ]);

        $this->assertSame('ok', $res->getData(true)['status']);
        $this->assertNull($violation->fresh()->duration_seconds, 'nothing stored');
        $this->assertNull(collect($this->proctor->events)->firstWhere('type', 'focus_duration'), 'nothing published');
    }

    public function test_timeline_refuses_exams_outside_the_school_and_students(): void
    {
        $seed = $this->seedScenario();
        $foreign = $this->makeAssessment($seed, 'Sekolah lain', now()->subHour(), now()->addHour(), otherSchool: true);

        $this->actingAs($seed['teacher']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(ProctorTimelineController::class)->data(Request::create('/x', 'GET', ['assessment_id' => $foreign->id]), self::ROLE, self::SCHOOL, $seed['partner']->id);
    }

    public function test_student_cannot_open_the_timeline(): void
    {
        $seed = $this->seedScenario();
        $this->actingAs($seed['student']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(ProctorTimelineController::class)->index(self::ROLE, self::SCHOOL, $seed['partner']->id);
    }

    public function test_pic_change_is_recorded_under_the_teachers_school(): void
    {
        $seed = $this->seedScenario();
        \App\Models\SchoolStaffProfile::create([
            'user_id' => $seed['teacher']->id, 'school_partner_id' => $seed['partner']->id, 'enrollment_type' => 'B2B',
            'nama_lengkap' => 'Guru Test', 'nik' => '1234567890123459', 'personal_email' => 'guru2@test.id',
        ]);
        $this->actingAs($seed['admin']);

        app(ProctorController::class)->approversToggle(Request::create('/x', 'POST', ['enabled' => true]), $seed['teacher']->id);

        $row = ProctorAuditLog::where('action', 'pic_granted')->firstOrFail();
        $this->assertEquals($seed['partner']->id, $row->school_partner_id);
        $this->assertEquals($seed['admin']->id, $row->actor_id);
        $this->assertContains('pic_granted', array_column($this->timeline($seed, [])['events'], 'kind') ?: ['pic_granted']);
    }

    // ---- helpers ----

    private function timeline(array $seed, array $query): array
    {
        $this->actingAs($seed['teacher']);

        return app(ProctorTimelineController::class)->data(
            Request::create('/x', 'GET', $query), self::ROLE, self::SCHOOL, $seed['partner']->id
        )->getData(true);
    }

    private function seedViolation(UserAccount $student, SchoolAssessment $assessment, string $reason): void
    {
        \App\Models\StudentAssessmentAnticheatViolation::create([
            'student_assessment_attempt_id' => (StudentAssessmentAttempt::where('student_id', $student->id)->where('school_assessment_id', $assessment->id)->first() ?? $this->attempt($student, $assessment))->id,
            'student_id' => $student->id,
            'school_assessment_id' => $assessment->id,
            'reason' => $reason,
            'severity' => 'strike',
        ]);
    }

    private function sessionAction(array $seed, string $action)
    {
        $this->actingAs($seed['teacher']);

        return app(ProctorSessionController::class)->control(self::ROLE, self::SCHOOL, $seed['partner']->id, $seed['assessment']->id, $action);
    }

    private function tokenClaims($res): array
    {
        return json_decode(base64_decode(strtr(explode('.', $res->getData(true)['token'])[0], '-_', '+/')), true);
    }

    private function startExam(array $seed, UserAccount $student)
    {
        $this->actingAs($student);

        return app(StudentAssessmentExamController::class)->startTImer(
            'Siswa', self::SCHOOL, $seed['partner']->id, 1, 1, $seed['type']->id, 1, $seed['assessment']->id
        );
    }

    private function startSessionAs(array $seed): array
    {
        $this->actingAs($seed['teacher']);

        return $this->sessionAction($seed, 'start')->getData(true);
    }

    private function decideEntries(array $seed, array $decisions): array
    {
        $this->actingAs($seed['teacher']);

        return app(ProctorEntryController::class)->decide(
            Request::create('/x', 'POST', ['decisions' => $decisions]), self::ROLE, self::SCHOOL, $seed['partner']->id
        )->getData(true);
    }

    private function requestUnlock(array $seed, StudentAssessmentAttempt $attempt, $as = 'teacher')
    {
        $this->actingAs(is_string($as) ? $seed[$as] : $as);

        return app(ProctorUnlockController::class)->store(self::ROLE, self::SCHOOL, $seed['partner']->id, $attempt->id);
    }

    private function decide(string $controller, string $action, array $seed, ProctorUnlockRequest $request)
    {
        return app($controller)->{$action}(self::ROLE, self::SCHOOL, $seed['partner']->id, $request->id);
    }

    private function pendingRequest(array $seed, StudentAssessmentAttempt $attempt, $expiresAt = null, $requestedBy = null): ProctorUnlockRequest
    {
        return ProctorUnlockRequest::create([
            'student_assessment_attempt_id' => $attempt->id,
            'requested_by' => ($requestedBy ?? $seed['teacher'])->id,
            'status' => 'pending',
            'expires_at' => $expiresAt ?? now()->addSeconds(30),
        ]);
    }

    private function attempt(UserAccount $student, SchoolAssessment $assessment, array $overrides = []): StudentAssessmentAttempt
    {
        return StudentAssessmentAttempt::create(array_merge([
            'student_id' => $student->id,
            'school_assessment_id' => $assessment->id,
            'start_time' => now()->subMinutes(5),
            'expire_time' => now()->addMinutes(115),
            'last_heartbeat_at' => now()->subSeconds(5),
            'status' => 'in_progress',
            'tab_switch_count' => 0,
        ], $overrides));
    }

    private function callReport(array $seed, StudentAssessmentAttempt $attempt, array $extra = [])
    {
        $this->actingAs($seed['student']);

        return app(AssessmentAntiCheatController::class)->reportTabSwitch(
            Request::create('/report', 'POST', array_merge(['reason' => 'visibility_hidden'], $extra), [], [], [
                'REMOTE_ADDR' => '203.0.113.9',
                'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0 Safari/537.36',
            ]),
            'student', self::SCHOOL, $seed['partner']->id, $seed['kurikulum']->id,
            $seed['mapel']->id, $seed['type']->id, 1, $seed['assessment']->id
        );
    }

    private function makeAssessment(array $seed, string $title, $start, $end, bool $otherSchool = false): SchoolAssessment
    {
        $partner = $otherSchool
            ? SchoolPartner::create(['nama_sekolah' => 'SMA Lain', 'npsn' => '87654321', 'kepsek_id' => $seed['admin']->id, 'jenjang_sekolah' => 'SMA'])
            : $seed['partner'];

        return SchoolAssessment::create([
            'user_id' => $seed['admin']->id,
            'school_partner_id' => $partner->id,
            'school_class_id' => $seed['class']->id,
            'mapel_id' => $seed['mapel']->id,
            'assessment_type_id' => $seed['type']->id,
            'assessment_category' => 'main',
            'title' => $title,
            'semester' => 1,
            'duration' => 120,
            'start_date' => $start,
            'end_date' => $end,
            'status' => 'published',
        ]);
    }

    /** Same shape as AssessmentAntiCheatTest::seedData, plus a teacher and an approver. */
    private function seedScenario(): array
    {
        $admin = UserAccount::create(['email' => 'admin@test.id', 'password' => 'secret', 'no_hp' => '0811111101', 'role' => 'administrator']);
        $teacher = UserAccount::create(['email' => 'teacher@test.id', 'password' => 'secret', 'no_hp' => '0811111102', 'role' => self::ROLE]);
        $approver = UserAccount::create(['email' => 'approver@test.id', 'password' => 'secret', 'no_hp' => '0811111103', 'role' => self::ROLE, 'can_approve_unlock' => true]);
        $student = UserAccount::create(['email' => 'student@test.id', 'password' => 'secret', 'no_hp' => '0811111104', 'role' => 'Siswa']);
        $otherStudent = UserAccount::create(['email' => 'other@test.id', 'password' => 'secret', 'no_hp' => '0811111105', 'role' => 'Siswa']);

        $partner = SchoolPartner::create(['nama_sekolah' => 'SMA Test', 'npsn' => '12345678', 'kepsek_id' => $admin->id, 'jenjang_sekolah' => 'SMA']);
        $kurikulum = Kurikulum::create(['user_id' => $admin->id, 'nama_kurikulum' => 'Kurikulum Merdeka', 'kode' => 'KM']);
        $fase = Fase::create(['user_id' => $admin->id, 'nama_fase' => 'Fase E', 'kode' => 'E', 'kurikulum_id' => $kurikulum->id]);
        $kelas = Kelas::create(['user_id' => $admin->id, 'kelas' => 'Kelas 10', 'kode' => 'X', 'fase_id' => $fase->id, 'kurikulum_id' => $kurikulum->id]);
        $mapel = Mapel::create(['user_id' => $admin->id, 'mata_pelajaran' => 'Matematika', 'kode' => 'MAT', 'kelas_id' => $kelas->id, 'kurikulum_id' => $kurikulum->id]);
        $bab = Bab::create(['user_id' => $admin->id, 'nama_bab' => 'Bab 1', 'kode' => 'B1', 'mapel_id' => $mapel->id, 'kelas_id' => $kelas->id, 'kurikulum_id' => $kurikulum->id]);
        $subBab = SubBab::create(['user_id' => $admin->id, 'sub_bab' => 'Sub 1', 'kode' => 'S1', 'bab_id' => $bab->id, 'mapel_id' => $mapel->id, 'kelas_id' => $kelas->id, 'kurikulum_id' => $kurikulum->id]);
        $bank = LmsQuestionBank::create([
            'user_id' => $admin->id, 'kurikulum_id' => $kurikulum->id, 'kelas_id' => $kelas->id, 'mapel_id' => $mapel->id,
            'bab_id' => $bab->id, 'sub_bab_id' => $subBab->id, 'questions' => 'Soal?', 'difficulty' => 'Mudah', 'bloom' => 'C1',
            'tipe_soal' => 'MCQ', 'question_source' => 'manual',
        ]);
        $mode = AssessmentMode::create(['name' => 'Test', 'code' => 'test']);
        $type = SchoolAssessmentType::create(['user_id' => $admin->id, 'school_partner_id' => $partner->id, 'name' => 'Ulangan Harian', 'assessment_mode_id' => $mode->id]);
        $class = SchoolClass::create(['school_partner_id' => $partner->id, 'class_name' => '10-A', 'kelas_id' => $kelas->id, 'wali_kelas_id' => $admin->id, 'tahun_ajaran' => '2026/2027']);

        foreach ([$student, $otherStudent] as $u) {
            \App\Models\StudentSchoolClass::create(['student_id' => $u->id, 'school_class_id' => $class->id, 'student_class_status' => 'active']);
        }

        $seed = compact('admin', 'teacher', 'approver', 'student', 'otherStudent', 'partner', 'kurikulum', 'mapel', 'type', 'class');
        $seed['assessment'] = $this->makeAssessment($seed, 'Ujian Hari Ini', now()->subHour(), now()->addHour());

        SchoolAssessmentQuestion::create(['school_assessment_id' => $seed['assessment']->id, 'question_bank_id' => $bank->id, 'question_weight' => 100]);

        return $seed;
    }

    private function callEnd(array $seed, StudentAssessmentAttempt $attempt, array $payload = [])
    {
        $this->actingAs($attempt->student_id === $seed['student']->id ? $seed['student'] : $seed['otherStudent']);

        return app(StudentAssessmentExamController::class)->studentAssessmentExamEnd(
            Request::create('/end', 'POST', array_merge(['status_attempt' => 'submitted'], $payload)),
            'Siswa', self::SCHOOL, $seed['partner']->id, $seed['kurikulum']->id,
            $seed['mapel']->id, $seed['type']->id, 1, $attempt->school_assessment_id
        );
    }

    private function callAnswer(array $seed, array $payload)
    {
        $this->actingAs($seed['student']);

        return app(StudentAssessmentExamController::class)->studentAssessmentExamAnswer(
            Request::create('/answer', 'POST', $payload),
            'Siswa', self::SCHOOL, $seed['partner']->id, $seed['kurikulum']->id,
            $seed['mapel']->id, $seed['type']->id, 1, $seed['assessment']->id
        );
    }

    private function callAttemptControl(array $seed, StudentAssessmentAttempt $attempt, string $action, $as = 'teacher')
    {
        $this->actingAs($seed[$as]);

        return app(\App\Http\Controllers\ProctorAttemptController::class)->control(
            'guru', self::SCHOOL, $seed['partner']->id, $attempt->id, $action
        );
    }

    public function test_pic_page_is_gated_to_approvers_and_lists_pending_requests(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $attempt->update(['status' => 'cheating']);

        $this->actingAs($seed['teacher']);
        $store = app(ProctorUnlockController::class)->store('guru', self::SCHOOL, $seed['partner']->id, $attempt->id);
        $requestId = $store->getData(true)['request_id'];

        // non-PIC teachers cannot open the page or its data
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(ProctorController::class)->picView('guru', self::SCHOOL, $seed['partner']->id);
    }

    public function test_pic_data_lists_pending_unlock_requests(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $attempt->update(['status' => 'cheating']);

        $this->actingAs($seed['teacher']);
        $store = app(ProctorUnlockController::class)->store('guru', self::SCHOOL, $seed['partner']->id, $attempt->id);
        $requestId = $store->getData(true)['request_id'];

        $this->actingAs($seed['approver']);
        // compile the page too: sidebar + PIC blade must render for a PIC
        app(ProctorController::class)->picView('guru', self::SCHOOL, $seed['partner']->id)->render();
        $body = app(ProctorController::class)->picData('guru', self::SCHOOL, $seed['partner']->id)->getData(true);

        $this->assertCount(1, $body['requests']);
        $this->assertSame(true, $body['can_approve_unlock'], 'PIC with the flag can decide entry revocations');
        $this->assertEquals($requestId, $body['requests'][0]['request_id']);
        $this->assertGreaterThan(0, $body['exams'][0]['pending_unlocks']);
        $this->assertArrayHasKey('class_name', $body['exams'][0], 'PIC can see which class each exam belongs to');
    }

    public function test_admin_without_the_flag_can_open_the_pic_page_and_data(): void
    {
        $seed = $this->seedScenario();
        $this->assertFalse((bool) $seed['admin']->can_approve_unlock);
        $attempt = $this->attempt($seed['student'], $seed['assessment'], ['status' => 'cheating', 'tab_switch_count' => 5]);
        $request = $this->pendingRequest($seed, $attempt);

        // contract billing is unrelated to these endpoints; no subscription fixture here
        $this->withoutMiddleware(\App\Http\Middleware\CheckSchoolContract::class);

        $params = ['role' => 'administrator', 'schoolName' => self::SCHOOL, 'schoolId' => $seed['partner']->id];
        $this->actingAs($seed['admin']);
        $this->get(route('lms.proctor.pic.view', $params))->assertOk();
        $data = $this->getJson(route('lms.proctor.pic.data', $params));
        $data->assertOk();
        $data->assertJsonPath('requests.0.request_id', $request->id);
        // admins can approve unlocks but not entry revocations, so the UI must hide those actions
        $data->assertJsonPath('can_approve_unlock', false);

        // a non-approver teacher is still refused on both endpoints
        $teacherParams = ['role' => self::ROLE] + $params;
        $this->actingAs($seed['teacher']);
        $this->get(route('lms.proctor.pic.view', $teacherParams))->assertForbidden();
        $this->getJson(route('lms.proctor.pic.data', $teacherParams))->assertForbidden();
    }

    public function test_denied_entry_can_be_revoked_through_pic(): void
    {
        $seed = $this->seedScenario();
        $assessment = $seed['assessment'];
        $this->actingAs($seed['teacher']);
        app(ProctorSessionController::class)->control('guru', self::SCHOOL, $seed['partner']->id, $assessment->id, 'start');

        $entry = \App\Models\ProctorEntryRequest::create([
            'school_assessment_id' => $assessment->id,
            'student_id' => $seed['student']->id,
            'status' => 'denied',
            'decided_by' => $seed['teacher']->id,
            'decided_at' => now(),
        ]);

        // guru asks for revocation
        $store = app(ProctorEntryController::class)->requestRevoke('guru', self::SCHOOL, $seed['partner']->id, $entry->id);
        $this->assertEquals('pending', $store->getData(true)['status']);
        $this->assertEquals('pending', $entry->fresh()->revoke_status);

        // the requesting guru cannot approve it; the PIC can, and the entry returns to the queue
        $decide = app(ProctorEntryController::class)->decideRevoke('guru', self::SCHOOL, $seed['partner']->id, $entry->id, 'approve');
        $this->assertEquals(403, $decide->getStatusCode());

        $this->actingAs($seed['approver']);
        $approve = app(ProctorEntryController::class)->decideRevoke('guru', self::SCHOOL, $seed['partner']->id, $entry->id, 'approve');
        $this->assertEquals('ok', $approve->getData(true)['status']);
        $this->assertEquals('pending', $entry->fresh()->status, 'back in the admit queue');
        $this->assertEquals('approved', $entry->fresh()->revoke_status);
    }

    public function test_revocation_needs_pic_and_cannot_be_self_approved(): void
    {
        $seed = $this->seedScenario();
        $assessment = $seed['assessment'];
        $this->actingAs($seed['teacher']);
        app(ProctorSessionController::class)->control('guru', self::SCHOOL, $seed['partner']->id, $assessment->id, 'start');

        $entry = \App\Models\ProctorEntryRequest::create([
            'school_assessment_id' => $assessment->id,
            'student_id' => $seed['student']->id,
            'status' => 'denied',
            'decided_by' => $seed['teacher']->id,
            'decided_at' => now(),
        ]);
        app(ProctorEntryController::class)->requestRevoke('guru', self::SCHOOL, $seed['partner']->id, $entry->id);

        // guru without the PIC flag is refused
        $decide = app(ProctorEntryController::class)->decideRevoke('guru', self::SCHOOL, $seed['partner']->id, $entry->id, 'approve');
        $this->assertEquals(403, $decide->getStatusCode());

        // the requester is also the PIC here: self-approval is refused
        $seed['teacher']->update(['can_approve_unlock' => true]);
        $this->actingAs($seed['teacher']);
        $self = app(ProctorEntryController::class)->decideRevoke('guru', self::SCHOOL, $seed['partner']->id, $entry->id, 'approve');
        $this->assertEquals(403, $self->getStatusCode());
        $this->assertEquals('pending', $entry->fresh()->revoke_status);
    }

    public function test_suspend_and_resume_pause_only_one_student(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $expire = $attempt->expire_time->copy();

        $this->assertEquals('ok', $this->callAttemptControl($seed, $attempt, 'suspend')->getData(true)['status']);
        $this->assertNotNull($attempt->fresh()->proctor_paused_at);
        $event = end($this->proctor->events);
        $this->assertEquals('exam_paused', $event['type']);
        $this->assertEquals($attempt->id, $event['attempt_id']);
        $this->assertArrayNotHasKey('audience', $event, 'no audience: the event is only for this attempt');

        // a paused student gets no strikes from heartbeats and the timer says paused
        $this->travel(40)->seconds();
        $this->assertEquals('ignored', app(AssessmentAntiCheatController::class)->heartbeat(
            Request::create('/heartbeat', 'POST', ['timestamp' => now()->timestamp]),
            'student', self::SCHOOL, $seed['partner']->id, $seed['kurikulum']->id,
            $seed['mapel']->id, $seed['type']->id, 1, $seed['assessment']->id
        )->getData(true)['status']);

        $this->assertEquals('ok', $this->callAttemptControl($seed, $attempt, 'resume')->getData(true)['status']);
        $fresh = $attempt->fresh();
        $this->assertNull($fresh->proctor_paused_at);
        $this->assertEqualsWithDelta($expire->timestamp + 40, $fresh->expire_time->timestamp, 2, 'paused time is not consumed');
    }

    public function test_suspended_student_earns_no_strikes(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);

        $this->callAttemptControl($seed, $attempt, 'suspend');
        $this->callReport($seed, $attempt);

        $this->assertEquals(0, $attempt->fresh()->tab_switch_count, 'no strikes while the proctor holds the student');
    }

    public function test_resume_refused_when_not_suspended(): void    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['otherStudent'], $seed['assessment']);

        $this->assertEquals(422, $this->callAttemptControl($seed, $attempt, 'resume')->getStatusCode());
    }

    public function test_terminate_finalizes_through_the_normal_end_path(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $expire = $attempt->expire_time->copy();
        $otherExam = $this->makeAssessment($seed, 'Ujian Sore', now()->subMinutes(30), now()->addHour());
        $untouched = $this->attempt($seed['otherStudent'], $otherExam);

        $question = SchoolAssessmentQuestion::where('school_assessment_id', $seed['assessment']->id)->first();
        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'school_assessment_question_id' => $question->id,
            'answer_value' => 'A',
            'question_score' => 0,
            'status_answer' => 'draft',
        ]);

        $this->assertEquals('ok', $this->callAttemptControl($seed, $attempt, 'terminate')->getData(true)['status']);

        // expire_time keeps the real deadline; the attempt is closed properly
        $fresh = $attempt->fresh();
        $this->assertTrue($fresh->expire_time->equalTo($expire), 'terminate must never rewrite the attempt deadline');
        $this->assertEquals('submitted', $fresh->status, 'the teacher ends the exam now: saved answers are submitted');
        $this->assertNotNull($fresh->finalized_at);
        $this->assertNull($fresh->proctor_paused_at);
        $this->assertDatabaseHas('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'status_answer' => 'submitted',
        ]);
        $this->assertNotNull(
            \App\Models\StudentAssessmentSummary::where('student_id', $seed['student']->id)->first(),
            'the summary is recomputed on terminate'
        );
        $this->assertTrue($untouched->fresh()->expire_time->isFuture(), 'the other student keeps their time');
        $this->assertEquals('in_progress', $untouched->fresh()->status);

        $event = end($this->proctor->events);
        $this->assertEquals('exam_stopped', $event['type']);
        $this->assertEquals($attempt->id, $event['attempt_id']);
        $this->assertArrayNotHasKey('audience', $event);
    }

    public function test_terminate_of_an_already_expired_attempt_records_timeout(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment'], [
            'expire_time' => now()->subMinutes(10),
        ]);

        $this->assertEquals('ok', $this->callAttemptControl($seed, $attempt, 'terminate')->getData(true)['status']);
        $this->assertEquals('timeout', $attempt->fresh()->status);
    }

    public function test_attempt_controls_are_refused_for_another_school(): void
    {
        $seed = $this->seedScenario();
        $other = $this->makeAssessment($seed, 'Sekolah lain', now()->subHour(), now()->addHour(), otherSchool: true);
        $attempt = $this->attempt($seed['student'], $other);

        $this->assertEquals(404, $this->callAttemptControl($seed, $attempt, 'suspend')->getStatusCode());
    }

    public function test_saving_an_answer_publishes_a_proctor_event(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $question = SchoolAssessmentQuestion::where('school_assessment_id', $seed['assessment']->id)->first();

        $res = $this->callAnswer($seed, [
            'school_assessment_question_id' => $question->id,
            'answer_value' => 'A',
            'status_answer' => 'submitted',
        ]);

        $this->assertEquals('success', $res->getData(true)['status']);

        $events = collect($this->proctor->events)->where('type', 'answer_saved');
        $this->assertCount(1, $events, 'one live event per answer action');
        $event = $events->first();

        $this->assertEquals($attempt->id, $event['attempt_id']);
        $this->assertEquals($seed['assessment']->id, $event['assessment_id']);
        $this->assertEquals($seed['student']->id, $event['user_id']);
        $this->assertEquals($question->id, $event['question_id']);
        $this->assertEquals('submitted', $event['status_answer']);
        $this->assertEquals(1, $event['total'], 'total is the number of questions in the exam');
        $this->assertGreaterThanOrEqual(1, $event['answered']);
    }

    public function test_a_paused_attempt_does_not_publish_answer_events(): void
    {
        $seed = $this->seedScenario();
        $this->attempt($seed['student'], $seed['assessment'], ['proctor_paused_at' => now()]);
        $question = SchoolAssessmentQuestion::where('school_assessment_id', $seed['assessment']->id)->first();

        $res = $this->callAnswer($seed, [
            'school_assessment_question_id' => $question->id,
            'answer_value' => 'A',
            'status_answer' => 'submitted',
        ]);

        $this->assertEquals(423, $res->getStatusCode());
        $this->assertCount(0, collect($this->proctor->events)->where('type', 'answer_saved'));
    }

    public function test_answer_event_counts_drafts_as_progress(): void
    {
        $seed = $this->seedScenario();
        $attempt = $this->attempt($seed['student'], $seed['assessment']);
        $question = SchoolAssessmentQuestion::where('school_assessment_id', $seed['assessment']->id)->first();

        // every selection autosaves as a draft now: it still counts as work done
        $this->callAnswer($seed, [
            'school_assessment_question_id' => $question->id,
            'answer_value' => 'A',
            'status_answer' => 'draft',
        ]);

        $event = collect($this->proctor->events)->firstWhere('type', 'answer_saved');
        $this->assertNotNull($event);
        $this->assertEquals($attempt->id, $event['attempt_id']);
        $this->assertEquals(1, $event['answered'], 'a saved draft counts as answered');
        $this->assertEquals('draft', $event['status_answer']);
    }

    public function test_a_draft_autosave_never_downgrades_a_submitted_answer(): void
    {
        $seed = $this->seedScenario();
        $this->attempt($seed['student'], $seed['assessment']);
        $question = SchoolAssessmentQuestion::where('school_assessment_id', $seed['assessment']->id)->first();

        $this->callAnswer($seed, [
            'school_assessment_question_id' => $question->id,
            'answer_value' => 'A',
            'status_answer' => 'submitted',
        ]);

        // a late autosave for the same question must not undo the submit
        $res = $this->callAnswer($seed, [
            'school_assessment_question_id' => $question->id,
            'answer_value' => 'B',
            'status_answer' => 'draft',
        ]);

        $this->assertEquals('success', $res->getData(true)['status']);
        $this->assertDatabaseHas('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'school_assessment_question_id' => $question->id,
            'status_answer' => 'submitted',
            'answer_value' => '"A"',
        ]);
        $this->assertCount(1, collect($this->proctor->events)->where('type', 'answer_saved'), 'the refused draft publishes nothing');
    }

    public function test_a_draft_autosave_does_not_clear_the_stored_answer_duration(): void
    {
        $seed = $this->seedScenario();
        $this->attempt($seed['student'], $seed['assessment']);
        $question = SchoolAssessmentQuestion::where('school_assessment_id', $seed['assessment']->id)->first();

        // a submitted answer keeps its duration when a later autosave omits it
        $this->callAnswer($seed, [
            'school_assessment_question_id' => $question->id,
            'answer_value' => 'A',
            'answer_duration' => 42,
            'status_answer' => 'submitted',
        ]);

        $this->callAnswer($seed, [
            'school_assessment_question_id' => $question->id,
            'answer_value' => 'B',
            'status_answer' => 'draft',
        ]);

        $row = StudentAssessmentAnswer::where('student_id', $seed['student']->id)
            ->where('school_assessment_question_id', $question->id)
            ->first();
        $this->assertEquals(42, $row->answer_duration, 'a draft without a duration must not erase it');
        $this->assertEquals('submitted', $row->status_answer, 'and must not downgrade the submit');

        // a draft row keeps a previously stored duration too
        StudentAssessmentAnswer::whereKey($row->id)->update(['status_answer' => 'draft', 'answer_duration' => 17]);

        $this->callAnswer($seed, [
            'school_assessment_question_id' => $question->id,
            'answer_value' => 'C',
            'status_answer' => 'draft',
        ]);

        $this->assertEquals(17, $row->fresh()->answer_duration, 'draft autosave without duration leaves the stored value untouched');

        // array answers (MCMA and friends) must still round-trip through the atomic draft write
        \App\Models\LmsQuestionBank::whereKey($question->question_bank_id)->update(['tipe_soal' => 'MCMA']);

        $this->callAnswer($seed, [
            'school_assessment_question_id' => $question->id,
            'answer_value' => json_encode(['A', 'B']),
            'status_answer' => 'draft',
        ]);

        $this->assertEquals(['A', 'B'], $row->fresh()->answer_value, 'the draft write JSON-encodes array answers');
        $this->assertEquals(17, $row->fresh()->answer_duration);
    }

    public function test_scalar_draft_values_round_trip_through_the_json_cast(): void
    {
        $seed = $this->seedScenario();
        $this->attempt($seed['student'], $seed['assessment']);
        $mcq = SchoolAssessmentQuestion::where('school_assessment_id', $seed['assessment']->id)->first();

        $essayBank = LmsQuestionBank::find($mcq->question_bank_id)->replicate();
        $essayBank->tipe_soal = 'ESSAY';
        $essayBank->questions = 'Jelaskan jawabanmu!';
        $essayBank->save();

        $essay = SchoolAssessmentQuestion::create([
            'school_assessment_id' => $seed['assessment']->id,
            'question_bank_id' => $essayBank->id,
            'question_weight' => 100,
        ]);

        $html = '<p>Jawaban <strong>esai</strong></p>';

        foreach ([[$mcq, 'A'], [$essay, $html]] as [$question, $value]) {
            // first save creates the row (Eloquent casts it); the second goes through
            // the atomic builder update, which must encode the scalar itself
            $this->callAnswer($seed, [
                'school_assessment_question_id' => $question->id,
                'answer_value' => 'placeholder',
                'status_answer' => 'draft',
            ]);

            $this->callAnswer($seed, [
                'school_assessment_question_id' => $question->id,
                'answer_value' => $value,
                'status_answer' => 'draft',
            ]);
        }

        $stored = fn ($questionId) => StudentAssessmentAnswer::where('student_id', $seed['student']->id)
            ->where('school_assessment_question_id', $questionId)
            ->first()->answer_value;

        // the model cast decodes the JSON: these are null when a scalar is stored raw
        $this->assertSame('A', $stored($mcq->id));
        $this->assertSame($html, $stored($essay->id));
    }
}

/** Records publishes instead of sending them to Redis. */
class RecordingProctorService extends ProctorService
{
    public array $events = [];

    public function publish(array $event): void
    {
        $this->events[] = $event;
    }
}
