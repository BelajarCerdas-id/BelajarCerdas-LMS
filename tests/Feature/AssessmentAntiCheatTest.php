<?php

namespace Tests\Feature;

use App\Models\AssessmentMode;
use App\Models\Bab;
use App\Models\Fase;
use App\Models\Kelas;
use App\Models\Kurikulum;
use App\Models\LmsQuestionBank;
use App\Models\Mapel;
use App\Models\SchoolAssessment;
use App\Models\SchoolAssessmentQuestion;
use App\Models\SchoolAssessmentType;
use App\Models\SchoolPartner;
use App\Models\StudentAssessmentAnswer;
use App\Models\StudentAssessmentAttempt;
use App\Models\StudentAssessmentSummary;
use App\Models\SubBab;
use App\Models\UserAccount;
use App\Services\Proctor\ProctorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AssessmentAntiCheatTest extends TestCase
{
    use RefreshDatabase;

    private function seedData(): array
    {
        $creator = UserAccount::create([
            'email' => 'creator@test.id',
            'password' => 'secret',
            'no_hp' => '0811111111',
            'role' => 'administrator',
        ]);

        $student = UserAccount::create([
            'email' => 'student@test.id',
            'password' => 'secret',
            'no_hp' => '0811111112',
            'role' => 'Siswa',
        ]);

        $otherStudent = UserAccount::create([
            'email' => 'other-student@test.id',
            'password' => 'secret',
            'no_hp' => '0811111113',
            'role' => 'Siswa',
        ]);

        $partner = SchoolPartner::create([
            'nama_sekolah' => 'SMA Test',
            'npsn' => '12345678',
            'kepsek_id' => $creator->id,
            'jenjang_sekolah' => 'SMA',
        ]);

        $kurikulum = Kurikulum::create([
            'user_id' => $creator->id,
            'nama_kurikulum' => 'Kurikulum Merdeka',
            'kode' => 'KM',
        ]);

        $fase = Fase::create([
            'user_id' => $creator->id,
            'nama_fase' => 'Fase E',
            'kode' => 'E',
            'kurikulum_id' => $kurikulum->id,
        ]);

        $kelas = Kelas::create([
            'user_id' => $creator->id,
            'kelas' => 'Kelas 10',
            'kode' => 'X',
            'fase_id' => $fase->id,
            'kurikulum_id' => $kurikulum->id,
        ]);

        $mapel = Mapel::create([
            'user_id' => $creator->id,
            'mata_pelajaran' => 'Matematika',
            'kode' => 'MAT',
            'kelas_id' => $kelas->id,
            'kurikulum_id' => $kurikulum->id,
        ]);

        $bab = Bab::create([
            'user_id' => $creator->id,
            'nama_bab' => 'Bab 1',
            'kode' => 'B1',
            'mapel_id' => $mapel->id,
            'kelas_id' => $kelas->id,
            'kurikulum_id' => $kurikulum->id,
        ]);

        $subBab = SubBab::create([
            'user_id' => $creator->id,
            'sub_bab' => 'Sub 1',
            'kode' => 'S1',
            'bab_id' => $bab->id,
            'mapel_id' => $mapel->id,
            'kelas_id' => $kelas->id,
            'kurikulum_id' => $kurikulum->id,
        ]);

        $bank = LmsQuestionBank::create([
            'user_id' => $creator->id,
            'kurikulum_id' => $kurikulum->id,
            'kelas_id' => $kelas->id,
            'mapel_id' => $mapel->id,
            'bab_id' => $bab->id,
            'sub_bab_id' => $subBab->id,
            'questions' => 'Soal?',
            'difficulty' => 'Mudah',
            'bloom' => 'C1',
            'tipe_soal' => 'MCQ',
            'question_source' => 'manual',
        ]);

        $mode = AssessmentMode::create([
            'name' => 'Test',
            'code' => 'test',
        ]);

        $type = SchoolAssessmentType::create([
            'user_id' => $creator->id,
            'school_partner_id' => $partner->id,
            'name' => 'Ulangan Harian',
            'assessment_mode_id' => $mode->id,
        ]);

        $class = \App\Models\SchoolClass::create([
            'school_partner_id' => $partner->id,
            'class_name' => '10-A',
            'kelas_id' => $kelas->id,
            'wali_kelas_id' => $creator->id,
            'tahun_ajaran' => '2026/2027',
        ]);

        $assessment = SchoolAssessment::create([
            'user_id' => $creator->id,
            'school_partner_id' => $partner->id,
            'school_class_id' => $class->id,
            'mapel_id' => $mapel->id,
            'assessment_type_id' => $type->id,
            'assessment_category' => 'main',
            'title' => 'Ujian',
            'semester' => 1,
            'duration' => 120,
            'start_date' => now()->subDays(2),
            'end_date' => now()->addDays(2),
        ]);

        $question = SchoolAssessmentQuestion::create([
            'school_assessment_id' => $assessment->id,
            'question_bank_id' => $bank->id,
            'question_weight' => 100,
        ]);

        return compact('student', 'otherStudent', 'partner', 'kurikulum', 'mapel', 'type', 'assessment', 'question');
    }

    private function startAttempt(array $seed, $user = null, array $overrides = []): StudentAssessmentAttempt
    {
        return StudentAssessmentAttempt::create(array_merge([
            'student_id' => ($user ?? $seed['student'])->id,
            'school_assessment_id' => $seed['assessment']->id,
            'start_time' => now()->subMinutes(5),
            'expire_time' => now()->addMinutes(115),
            'last_heartbeat_at' => now()->subSeconds(5),
            'status' => 'in_progress',
            'tab_switch_count' => 0,
        ], $overrides));
    }

    private function callReport(array $seed, string $reason = 'visibility_hidden', bool $force = false, bool $warning = false)
    {
        return app(\App\Http\Controllers\AssessmentAntiCheatController::class)
            ->reportTabSwitch(
                Request::create('/report', 'POST', ['reason' => $reason, 'force' => $force, 'warning' => $warning], [], [], [
                    'REMOTE_ADDR' => '172.70.143.163',
                    'HTTP_CF_CONNECTING_IP' => '203.0.113.9',
                    'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                ]),
                'student', 'sekolah-test', $seed['partner']->id, $seed['kurikulum']->id,
                $seed['mapel']->id, $seed['type']->id, 1, $seed['assessment']->id
            );
    }

    private function callHeartbeat(array $seed, bool $isSelectingFile = false)
    {
        return app(\App\Http\Controllers\AssessmentAntiCheatController::class)
            ->heartbeat(
                Request::create('/heartbeat', 'POST', [
                    'timestamp' => now()->timestamp,
                    'is_selecting_file' => $isSelectingFile,
                ], [], [], [
                    'REMOTE_ADDR' => '203.0.113.9',
                    'HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 13; SM-G991B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36',
                ]),
                'student', 'sekolah-test', $seed['partner']->id, $seed['kurikulum']->id,
                $seed['mapel']->id, $seed['type']->id, 1, $seed['assessment']->id
            );
    }

    private function callStatus(array $seed)
    {
        return app(\App\Http\Controllers\AssessmentAntiCheatController::class)
            ->checkAttemptStatus(
                'student', 'sekolah-test', $seed['partner']->id, $seed['kurikulum']->id,
                $seed['mapel']->id, $seed['type']->id, 1, $seed['assessment']->id
            );
    }

    private function callAnswer(array $seed, array $extra = [])
    {
        $payload = array_merge([
            'school_assessment_question_id' => $seed['question']->id,
            'answer_value' => 'A',
            'status_answer' => 'draft',
        ], $extra);

        return app(\App\Http\Controllers\StudentAssessmentExamController::class)
            ->studentAssessmentExamAnswer(
                Request::create('/answer', 'POST', $payload),
                'student', 'sekolah-test', $seed['partner']->id, $seed['kurikulum']->id,
                $seed['mapel']->id, $seed['type']->id, 1, $seed['assessment']->id
            );
    }

    private function callEnd(array $seed, array $payload = [])
    {
        return app(\App\Http\Controllers\StudentAssessmentExamController::class)
            ->studentAssessmentExamEnd(
                Request::create('/end', 'POST', array_merge([
                    'status_attempt' => 'submitted',
                ], $payload)),
                'student', 'sekolah-test', $seed['partner']->id, $seed['kurikulum']->id,
                $seed['mapel']->id, $seed['type']->id, 1, $seed['assessment']->id
            );
    }

    private function clearCooldown(array $seed): void
    {
        $attempt = StudentAssessmentAttempt::where('school_assessment_id', $seed['assessment']->id)->first();
        Cache::forget("tab_switch_cooldown_{$attempt->id}");
    }

    public function test_bogus_client_timeout_is_refused_while_server_time_remains(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed, overrides: ['expire_time' => now()->addMinutes(30)]);

        // 2026-11-25 incident: a client whose countdown was wrong claimed timeout
        // with half the exam left; the server downgraded it to 'submitted' and
        // FINALIZED anyway, destroying a live exam. Now it must refuse and leave
        // the attempt untouched so the student can resync and continue.
        $res = $this->callEnd($seed, ['status_attempt' => 'timeout']);
        $body = $res->getData(true);
        $this->assertEquals(422, $res->getStatusCode());
        $this->assertEquals('still_running', $body['status']);
        $this->assertGreaterThan(0, $body['remaining_seconds']);
        $this->assertNotNull($body['expire_time']);

        $fresh = $attempt->fresh();
        $this->assertEquals('in_progress', $fresh->status, 'a bogus timeout must not finalize the attempt');
        $this->assertNull($fresh->finalized_at);
    }

    public function test_timeout_claim_inside_the_skew_grace_band_is_honored(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        // expired 30s ago: inside the 1-minute grace (auto-submit jitter is 0-45s)
        $attempt = $this->startAttempt($seed, overrides: ['expire_time' => now()->subSeconds(30)]);

        $res = $this->callEnd($seed, ['status_attempt' => 'timeout']);
        $this->assertEquals(200, $res->getStatusCode());
        $this->assertEquals('timeout', $res->getData(true)['status_attempt']);
        $this->assertEquals('timeout', $attempt->fresh()->status);
    }

    public function test_real_expiry_still_records_timeout(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed, overrides: ['expire_time' => now()->subMinutes(5)]);

        $res = $this->callEnd($seed, ['status_attempt' => 'timeout']);
        $this->assertEquals(200, $res->getStatusCode());
        $this->assertEquals('timeout', $res->getData(true)['status_attempt']);
        $this->assertEquals('timeout', $attempt->fresh()->status);
    }

    public function test_voluntary_submit_is_still_honored_before_time_is_up(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed, overrides: ['expire_time' => now()->addMinutes(30)]);

        $res = $this->callEnd($seed, ['status_attempt' => 'submitted']);
        $this->assertEquals(200, $res->getStatusCode());
        $this->assertEquals('submitted', $attempt->fresh()->status);
        $this->assertNotNull($attempt->fresh()->finalized_at);
    }

    public function test_tab_switch_counts_strike_and_cooldowns_duplicates(): void
    {
        $seed = $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        $res1 = $this->callReport($seed);
        $this->assertEquals('warning', $res1->getData(true)['status']);
        $this->assertEquals(1, $res1->getData(true)['count']);

        // duplicate within the 2s cascade cooldown must not increment (and must not re-show a warning)
        $res2 = $this->callReport($seed);
        $this->assertEquals('ok', $res2->getData(true)['status']);
        $this->assertEquals(1, $attempt->fresh()->tab_switch_count);

        // after the cooldown window a new strike counts (2.5s > 2s, well under the 5s fullscreen window)
        $this->travel(2500)->milliseconds();
        $res3 = $this->callReport($seed);
        $this->assertEquals(2, $res3->getData(true)['count']);

        $this->assertEquals(2, $attempt->fresh()->tab_switch_count);
        $this->assertEquals('in_progress', $attempt->fresh()->status);
    }

    public function test_two_distinct_peeks_three_seconds_apart_are_both_counted(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        $res1 = $this->callReport($seed, 'visibility_hidden');
        $this->assertEquals(1, $res1->getData(true)['count']);

        // the client debounces strikes at 2s, so peeks 2.5s apart are actually
        // sent; the server window must not be any wider or they are dropped silently
        $this->travel(2500)->milliseconds();
        $res2 = $this->callReport($seed, 'visibility_hidden');
        $this->assertEquals(2, $res2->getData(true)['count']);

        // and a third peek at the same spacing still counts
        $this->travel(2500)->milliseconds();
        $res3 = $this->callReport($seed, 'visibility_hidden');
        $this->assertEquals(3, $res3->getData(true)['count']);

        $this->assertEquals(3, $attempt->fresh()->tab_switch_count);
        $this->assertDatabaseCount('student_assessment_anticheat_violations', 3);
    }

    public function test_a_cascade_within_one_second_still_counts_once(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        // visibilitychange + blur + pagehide land within ~1s of each other
        $res1 = $this->callReport($seed, 'visibility_hidden');
        $this->assertEquals(1, $res1->getData(true)['count']);

        $this->travel(900)->milliseconds();
        $res2 = $this->callReport($seed, 'window_blur');
        $this->assertEquals('ok', $res2->getData(true)['status']);

        $this->assertEquals(1, $attempt->fresh()->tab_switch_count);
        $this->assertDatabaseCount('student_assessment_anticheat_violations', 1);
    }

    public function test_fifth_strike_blocks_attempt_and_flags_cheating(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        $lastResponse = null;
        for ($i = 0; $i < 5; $i++) {
            $this->clearCooldown($seed);
            $lastResponse = $this->callReport($seed);
        }

        $this->assertEquals('blocked', $lastResponse->getData(true)['status']);
        $this->assertEquals(5, $attempt->fresh()->tab_switch_count);
        $this->assertEquals('cheating', $attempt->fresh()->status);

        // every strike is recorded as a violation with client context
        $this->assertDatabaseCount('student_assessment_anticheat_violations', 5);

        // status endpoint reports blocked
        $this->assertEquals('blocked', $this->callStatus($seed)->getData(true)['status']);
    }

    public function test_forced_fullscreen_reports_bypass_cooldown(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        // rapid fullscreen exits (well within the 2s cooldown) each count
        $res1 = $this->callReport($seed, 'fullscreen_exit', true);
        $this->assertEquals(1, $res1->getData(true)['count']);

        // event-storm guard: a burst of duplicate exit events within 5s counts once
        $res2 = $this->callReport($seed, 'fullscreen_exit', true);
        $this->assertEquals('ok', $res2->getData(true)['status']);
        $this->assertEquals(1, $attempt->fresh()->tab_switch_count);

        // but a genuinely new exit (after the 5s window) counts again
        $attemptForceKey = "anticheat_forced_{$attempt->id}_fullscreen_exit";
        Cache::forget($attemptForceKey);
        $res3 = $this->callReport($seed, 'fullscreen_exit', true);
        $this->assertEquals(2, $res3->getData(true)['count']);
        $this->assertEquals(2, $attempt->fresh()->tab_switch_count);
    }

    public function test_violation_stores_ip_browser_and_device(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        $this->callReport($seed, 'visibility_hidden');

        $violation = \App\Models\StudentAssessmentAnticheatViolation::first();
        $this->assertNotNull($violation);
        $this->assertEquals($attempt->id, $violation->student_assessment_attempt_id);
        // behind Cloudflare the real client IP comes from CF-Connecting-IP, not the edge
        $this->assertEquals('203.0.113.9', $violation->ip);
        $this->assertEquals('Chrome', $violation->browser);
        $this->assertMatchesRegularExpression('/^120\./', (string) $violation->browser_version);
        $this->assertEquals('desktop', $violation->device_type);
        $this->assertEquals('Windows', $violation->platform);
        $this->assertEquals('visibility_hidden', $violation->reason);
    }

    public function test_heartbeat_gap_violation_stores_mobile_device(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed, overrides: [
            'last_heartbeat_at' => now()->subSeconds(60),
        ]);

        $res = $this->callHeartbeat($seed);
        $this->assertEquals('ok', $res->getData(true)['status']);

        $violation = \App\Models\StudentAssessmentAnticheatViolation::first();
        $this->assertNotNull($violation);
        $this->assertEquals('heartbeat_gap', $violation->reason);
        $this->assertEquals('warning', $violation->severity);
        $this->assertEquals('203.0.113.9', $violation->ip);
        $this->assertEquals('mobile', $violation->device_type);
        $this->assertEquals('Android', $violation->platform);
    }

    public function test_heartbeat_gap_logs_warning_but_normal_ping_does_not(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        // normal beat within the 45s window: ok
        $res = $this->callHeartbeat($seed);
        $this->assertEquals('ok', $res->getData(true)['status']);
        $this->assertEquals(0, $attempt->fresh()->tab_switch_count);

        // gap over 45s (phone backgrounded): warning only, never a strike
        $attempt->update(['last_heartbeat_at' => now()->subSeconds(60)]);
        $res = $this->callHeartbeat($seed);
        $this->assertEquals('ok', $res->getData(true)['status']);
        $this->assertEquals(0, $attempt->fresh()->tab_switch_count);
        $this->assertDatabaseHas('student_assessment_anticheat_violations', [
            'student_assessment_attempt_id' => $attempt->id,
            'reason' => 'heartbeat_gap',
            'severity' => 'warning',
        ]);
        $this->assertNotEquals('blocked', $res->getData(true)['status']);
    }

    public function test_heartbeat_gap_of_sixty_seconds_logs_a_warning_without_a_strike(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed, overrides: ['last_heartbeat_at' => now()->subSeconds(60)]);

        $res = $this->callHeartbeat($seed);
        $this->assertEquals('ok', $res->getData(true)['status']);
        $this->assertEquals(0, $attempt->fresh()->tab_switch_count);
        $this->assertDatabaseHas('student_assessment_anticheat_violations', [
            'student_assessment_attempt_id' => $attempt->id,
            'reason' => 'heartbeat_gap',
            'severity' => 'warning',
        ]);
    }

    public function test_heartbeat_gap_of_thirty_seconds_does_not_strike_or_warn(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed, overrides: ['last_heartbeat_at' => now()->subSeconds(30)]);

        $res = $this->callHeartbeat($seed);
        $this->assertEquals('ok', $res->getData(true)['status']);
        $this->assertEquals(0, $attempt->fresh()->tab_switch_count);
        $this->assertDatabaseCount('student_assessment_anticheat_violations', 0);
    }

    public function test_heartbeat_gap_of_five_seconds_does_not_count_a_strike(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed, overrides: ['last_heartbeat_at' => now()->subSeconds(5)]);

        $res = $this->callHeartbeat($seed);
        $this->assertEquals('ok', $res->getData(true)['status']);
        $this->assertEquals(0, $attempt->fresh()->tab_switch_count);
        $this->assertDatabaseCount('student_assessment_anticheat_violations', 0);
    }

    public function test_a_normal_heartbeat_records_the_timestamp_between_publishes(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed, overrides: ['last_heartbeat_at' => now()->subSeconds(2)]);

        $published = [];
        $this->mock(ProctorService::class, function ($mock) use (&$published) {
            $mock->shouldReceive('publish')->andReturnUsing(function (array $event) use (&$published) {
                $published[] = $event;
            });
        });

        $res = $this->callHeartbeat($seed);
        $this->assertEquals('ok', $res->getData(true)['status']);

        $fresh = $attempt->fresh();
        $this->assertLessThanOrEqual(1, abs(now()->diffInSeconds($fresh->last_heartbeat_at)));
        $this->assertTrue(
            $fresh->last_heartbeat_at->greaterThan(now()->subSeconds(2)),
            'every beat persists the timestamp, not only every 15s'
        );

        // second beat inside the 10s window: timestamp still moves, publish is throttled
        $res = $this->callHeartbeat($seed);
        $this->assertEquals('ok', $res->getData(true)['status']);

        $heartbeats = array_values(array_filter($published, fn ($e) => ($e['type'] ?? null) === 'heartbeat'));
        $this->assertCount(1, $heartbeats, 'the dashboard heartbeat publish is throttled to once per 10s');
    }

    public function test_file_picker_grace_requires_server_sided_upload(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        // client claims to be selecting a file, but no upload happened:
        // the extended 180s window must NOT apply
        $attempt->update(['last_heartbeat_at' => now()->subSeconds(100)]);
        $res = $this->callHeartbeat($seed, isSelectingFile: true);
        $this->assertEquals('ok', $res->getData(true)['status']);

        // with a server-verified recent upload the extended window applies
        Cache::put(\App\Http\Controllers\AssessmentAntiCheatController::fileGraceKey(), true, 180);
        $this->clearCooldown($seed);
        $attempt->update(['status' => 'in_progress', 'last_heartbeat_at' => now()->subSeconds(100)]);
        $res = $this->callHeartbeat($seed, isSelectingFile: true);
        $this->assertEquals('ok', $res->getData(true)['status']);

        // but beyond even the grace window it still counts (the earlier strike belongs to an earlier absence)
        $this->clearCooldown($seed);
        \App\Models\StudentAssessmentAnticheatViolation::query()->update(['created_at' => now()->subMinutes(10)]);
        $attempt->update(['last_heartbeat_at' => now()->subSeconds(200)]);
        $res = $this->callHeartbeat($seed, isSelectingFile: true);
        $this->assertEquals('ok', $res->getData(true)['status']);
    }

    public function test_heartbeat_for_someone_elses_attempt_is_ignored(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['otherStudent']); // no attempt for this user
        $attempt = $this->startAttempt($seed, $seed['student']);

        $res = $this->callHeartbeat($seed);
        $this->assertEquals('ignored', $res->getData(true)['status']);
        $this->assertEquals(0, $attempt->fresh()->tab_switch_count);
    }

    public function test_answer_requires_started_attempt(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);

        $res = $this->callAnswer($seed);

        $this->assertEquals(422, $res->getStatusCode());
        $this->assertEquals('not_started', $res->getData(true)['status']);
        $this->assertDatabaseMissing('student_assessment_answers', [
            'student_id' => $seed['student']->id,
        ]);
    }

    public function test_draft_answer_save_does_not_end_the_exam(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        // per-question draft saves carry a hidden status_attempt=submitted field;
        // they must NOT flip the attempt (that would disable the anti-cheat)
        $res = $this->callAnswer($seed, ['status_attempt' => 'submitted']);
        $this->assertEquals(200, $res->getStatusCode());
        $this->assertEquals('in_progress', $attempt->fresh()->status);
    }

    public function test_cheating_answer_rejected_even_with_auto_submit(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $this->startAttempt($seed, overrides: ['status' => 'cheating']);

        // no per-question writes are allowed after the attempt is flagged
        $res = $this->callAnswer($seed, [
            'auto_submit' => true,
            'status_attempt' => 'cheating',
        ]);
        $this->assertEquals(422, $res->getStatusCode());
        $this->assertDatabaseMissing('student_assessment_answers', [
            'student_id' => $seed['student']->id,
        ]);
        $this->assertEquals('cheating', StudentAssessmentAttempt::first()->status);
    }

    public function test_answer_rejected_after_submit_or_timeout(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        foreach (['submitted', 'timeout'] as $status) {
            $attempt->update(['status' => $status]);

            $res = $this->callAnswer($seed);
            $this->assertEquals(422, $res->getStatusCode());
        }

        $this->assertDatabaseMissing('student_assessment_answers', [
            'student_id' => $seed['student']->id,
        ]);
    }

    public function test_answer_rejected_after_expiry_without_writing(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $this->startAttempt($seed, overrides: ['expire_time' => now()->subMinute()]);

        $res = $this->callAnswer($seed);

        $this->assertEquals(422, $res->getStatusCode());
        $this->assertEquals('expired', $res->getData(true)['status']);
        $this->assertDatabaseMissing('student_assessment_answers', [
            'student_id' => $seed['student']->id,
        ]);
    }

    public function test_end_is_one_shot_and_blocks_later_answer_writes(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        $res = $this->callEnd($seed, [
            'current_question_id' => $seed['question']->id,
            'current_answer_value' => 'A',
        ]);
        $this->assertEquals(200, $res->getStatusCode());

        $attempt->refresh();
        $this->assertEquals('submitted', $attempt->status);
        $this->assertNotNull($attempt->finalized_at);
        $this->assertDatabaseHas('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'answer_value' => '"A"',
        ]);

        // per-question writes are closed
        $this->assertEquals(422, $this->callAnswer($seed)->getStatusCode());

        // replaying the final submit must not rewrite the answer
        $res = $this->callEnd($seed, [
            'current_question_id' => $seed['question']->id,
            'current_answer_value' => 'B',
        ]);
        $this->assertEquals(200, $res->getStatusCode());
        $this->assertDatabaseHas('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'answer_value' => '"A"',
        ]);
    }

    public function test_cheating_final_submit_saves_answers_once(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed, overrides: ['status' => 'cheating']);

        $res = $this->callEnd($seed, [
            'current_question_id' => $seed['question']->id,
            'current_answer_value' => 'A',
        ]);
        $this->assertEquals(200, $res->getStatusCode());

        $attempt->refresh();
        $this->assertEquals('cheating', $attempt->status);
        $this->assertNotNull($attempt->finalized_at);
        $this->assertDatabaseHas('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'answer_value' => '"A"',
        ]);

        // a replay cannot change the saved answer
        $res = $this->callEnd($seed, [
            'current_question_id' => $seed['question']->id,
            'current_answer_value' => 'B',
        ]);
        $this->assertEquals(200, $res->getStatusCode());
        $this->assertDatabaseHas('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'answer_value' => '"A"',
        ]);
    }

    public function test_cheating_attempt_gets_zero_score_in_summary(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed, overrides: ['status' => 'cheating']);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'school_assessment_question_id' => $seed['question']->id,
            'answer_value' => 'A',
            'question_score' => 100,
            'status_answer' => 'submitted',
        ]);

        app(\App\Services\LMS\AssessmentSummaryService\AssessmentSummaryService::class)
            ->updateStudentAssessmentSummary($seed['student']->id, $seed['assessment']);

        $summary = StudentAssessmentSummary::where('student_id', $seed['student']->id)->first();
        $this->assertNotNull($summary);
        $this->assertEquals(0, $summary->main_score);
        $this->assertEquals(0, $summary->final_score);
    }

    public function test_honest_attempt_keeps_its_score_in_summary(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $this->startAttempt($seed);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'school_assessment_question_id' => $seed['question']->id,
            'answer_value' => 'A',
            'question_score' => 100,
            'status_answer' => 'submitted',
        ]);

        app(\App\Services\LMS\AssessmentSummaryService\AssessmentSummaryService::class)
            ->updateStudentAssessmentSummary($seed['student']->id, $seed['assessment']);

        $summary = StudentAssessmentSummary::where('student_id', $seed['student']->id)->first();
        $this->assertEquals(100, $summary->main_score);
        $this->assertEquals(100, $summary->final_score);
    }

    public function test_absence_already_struck_by_client_report_is_not_struck_again(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        $this->callReport($seed, 'visibility_hidden');
        $this->travel(60)->seconds();

        $res = $this->callHeartbeat($seed);
        $this->assertEquals('ok', $res->getData(true)['status']);
        $this->assertEquals(1, $attempt->fresh()->tab_switch_count);
        $this->assertDatabaseCount('student_assessment_anticheat_violations', 1);
    }

    public function test_gap_after_a_newer_ping_still_logs_a_warning_despite_an_older_strike(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        $this->callReport($seed, 'visibility_hidden');
        $this->travel(20)->seconds();
        $this->assertEquals('ok', $this->callHeartbeat($seed)->getData(true)['status']);

        $this->travel(60)->seconds();
        $res = $this->callHeartbeat($seed);
        $this->assertEquals('ok', $res->getData(true)['status']);
        $this->assertEquals(1, $attempt->fresh()->tab_switch_count);
        $this->assertDatabaseHas('student_assessment_anticheat_violations', [
            'student_assessment_attempt_id' => $attempt->id,
            'reason' => 'heartbeat_gap',
            'severity' => 'warning',
        ]);
    }

    public function test_warnings_are_logged_separately_and_never_count_as_strikes(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        // reload and alt-tab-while-typing: logged as warnings
        $this->assertEquals('ok', $this->callReport($seed, 'reload_shortcut', false, true)->getData(true)['status']);
        $this->assertEquals('ok', $this->callReport($seed, 'window_blur', false, true)->getData(true)['status']);
        $this->assertEquals(0, $attempt->fresh()->tab_switch_count);
        $this->assertDatabaseCount('student_assessment_anticheat_violations', 2);
        $this->assertDatabaseHas('student_assessment_anticheat_violations', ['reason' => 'reload_shortcut', 'severity' => 'warning']);

        // a warning does not use up the cooldown: the next real strike still counts at once
        $res = $this->callReport($seed, 'window_blur');
        $this->assertEquals('warning', $res->getData(true)['status']);
        $this->assertEquals(1, $attempt->fresh()->tab_switch_count);
        $this->assertDatabaseHas('student_assessment_anticheat_violations', ['reason' => 'window_blur', 'severity' => 'strike']);
    }

    public function test_warning_does_not_suppress_a_heartbeat_warning(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        $this->callReport($seed, 'window_blur', false, true);
        $this->travel(60)->seconds();

        $res = $this->callHeartbeat($seed);
        $this->assertEquals('ok', $res->getData(true)['status']);
        $this->assertEquals(0, $attempt->fresh()->tab_switch_count);
        $this->assertDatabaseHas('student_assessment_anticheat_violations', [
            'student_assessment_attempt_id' => $attempt->id,
            'reason' => 'heartbeat_gap',
            'severity' => 'warning',
        ]);
    }

    public function test_attempt_deadline_is_not_shifted_for_non_jakarta_school(): void
    {
        $seed = $this->seedData();
        $seed['partner']->update(['timezone' => 'Asia/Makassar']);
        $this->actingAs($seed['student']);
        $this->startAttempt($seed, overrides: ['expire_time' => now()->addMinutes(10)]);

        // the student's timer still has 10 minutes; the server must not cut off 1h early
        $res = $this->callAnswer($seed);
        $this->assertEquals(200, $res->getStatusCode());
    }

    public function test_remedial_end_does_not_auto_fill_unanswered_questions(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $main = $seed['assessment'];
        $bankA = $seed['question']->lmsQuestionBank;
        $bankB = $bankA->replicate();
        $bankB->save();
        SchoolAssessmentQuestion::create([
            'school_assessment_id' => $main->id,
            'question_bank_id' => $bankB->id,
            'question_weight' => 100,
        ]);

        $makeRemedial = fn (string $title, $start) => SchoolAssessment::create([
            'user_id' => $main->user_id,
            'school_partner_id' => $main->school_partner_id,
            'school_class_id' => $main->school_class_id,
            'mapel_id' => $main->mapel_id,
            'assessment_type_id' => $main->assessment_type_id,
            'assessment_category' => 'remedial',
            'parent_assessment_id' => $main->id,
            'title' => $title,
            'semester' => 1,
            'duration' => 60,
            'start_date' => $start,
            'end_date' => now()->addDays(2),
        ]);
        $remedial1 = $makeRemedial('Remedial 1', now()->subDays(3));
        $remedial2 = $makeRemedial('Remedial 2', now()->subDay());

        // student answered remedial 1 and got question A wrong; the target list is now
        // derived by AssessmentSummaryService::remedialTargetBankIds() from the answers,
        // not from the retired assessment-remedial-wrong-* cache key
        $q1 = SchoolAssessmentQuestion::create([
            'school_assessment_id' => $remedial1->id,
            'question_bank_id' => $bankA->id,
            'question_weight' => 100,
        ]);
        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $remedial1->id,
            'school_assessment_question_id' => $q1->id,
            'answer_value' => 'B',
            'question_score' => 0,
            'status_answer' => 'submitted',
        ]);

        $seedRemedial2 = array_merge($seed, ['assessment' => $remedial2]);
        $this->startAttempt($seedRemedial2);

        $res = $this->callEnd($seedRemedial2);
        $this->assertEquals(200, $res->getStatusCode());

        // /end no longer bulk-inserts blank rows: only what the student actually
        // answered exists, so "not answered" stays visibly unanswered
        $filled = StudentAssessmentAnswer::where('student_id', $seed['student']->id)
            ->where('school_assessment_id', $remedial2->id)
            ->pluck('school_assessment_question_id')
            ->all();
        $this->assertEquals([], $filled);
    }

    public function test_answering_counts_as_activity(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed, null, ['last_heartbeat_at' => now()->subSeconds(30)]);

        $this->assertEquals(200, $this->callAnswer($seed)->getStatusCode());

        $this->assertTrue(
            $attempt->fresh()->last_heartbeat_at->greaterThan(now()->subSeconds(5)),
            'an answer save refreshes the attempt activity'
        );
    }

    public function test_malformed_pg_kompleks_answer_does_not_break_final_submit(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);
        LmsQuestionBank::whereKey($seed['question']->question_bank_id)->update(['tipe_soal' => 'PG_KOMPLEKS']);

        $this->assertEquals(200, $this->callAnswer($seed, ['answer_value' => 'hello'])->getStatusCode());

        $res = $this->callEnd($seed, [
            'current_question_id' => $seed['question']->id,
            'current_answer_value' => 'hello',
        ]);
        $this->assertEquals(200, $res->getStatusCode());
        $this->assertNotNull($attempt->fresh()->finalized_at);
        $this->assertEquals('submitted', $attempt->fresh()->status);
    }

    public function test_school_strike_limit_is_respected(): void
    {
        $seed = $this->seedData();
        $seed['partner']->update(['anticheat_max_strikes' => 2]);
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        $res = null;
        for ($i = 0; $i < 2; $i++) {
            $this->clearCooldown($seed);
            $res = $this->callReport($seed);
        }

        $this->assertEquals('blocked', $res->getData(true)['status']);
        $this->assertEquals(2, $attempt->fresh()->tab_switch_count);
    }

    public function test_auto_lock_disabled_never_flags_cheating(): void
    {
        $seed = $this->seedData();
        $seed['partner']->update(['anticheat_auto_lock' => false, 'anticheat_max_strikes' => 2]);
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed);

        $lastResponse = null;
        for ($i = 0; $i < 5; $i++) {
            $this->clearCooldown($seed);
            $lastResponse = $this->callReport($seed);
        }

        // over the limit, but the exam keeps running
        $this->assertEquals('warning', $lastResponse->getData(true)['status']);
        $this->assertEquals(5, $attempt->fresh()->tab_switch_count);
        $this->assertEquals('in_progress', $attempt->fresh()->status);
        $this->assertEquals('ok', $this->callStatus($seed)->getData(true)['status']);
    }

    public function test_attempt_status_reports_expired_clock_and_is_never_cacheable(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        $attempt = $this->startAttempt($seed, overrides: ['expire_time' => now()->subMinute()]);

        $res = $this->callStatus($seed);
        $body = $res->getData(true);

        // a dead attempt clock must not read as a healthy running exam
        $this->assertEquals('ok', $body['status'], 'the anticheat contract keeps its ok/blocked statuses');
        $this->assertTrue($body['expired']);
        $this->assertEquals(0, $body['remaining_seconds']);
        $this->assertEquals('in_progress', $body['attempt_status']);

        // exam state must never be servable from a shared cache
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));

        // and a running attempt reports its real remaining time
        $attempt->update(['expire_time' => now()->addMinutes(45)]);
        $body = $this->callStatus($seed)->getData(true);
        $this->assertFalse($body['expired']);
        $this->assertGreaterThan(40 * 60, $body['remaining_seconds']);
    }

    public function test_assessment_status_follows_the_attempt_clock_not_the_school_window(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['student']);
        // the school window is open for another hour, but this student's own
        // 90 minutes are up: the status poll must say expired, not active
        $this->startAttempt($seed, overrides: ['expire_time' => now()->subMinute()]);
        $seed['assessment']->update(['end_date' => now()->addHour()]);

        $res = app(\App\Http\Controllers\StudentAssessmentController::class)->checkAssessmentStatus($seed['assessment']->id);

        $this->assertEquals('expired', $res->getData(true)['status']);
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
    }

    public function test_warning_modal_disabled_returns_ok_status(): void
    {
        $seed = $this->seedData();
        $seed['partner']->update(['anticheat_warning_modal' => false]);
        $this->actingAs($seed['student']);
        $this->startAttempt($seed);

        $this->clearCooldown($seed);
        $res = $this->callReport($seed);

        // no modal client-side, but the strike is still recorded
        $this->assertEquals('ok', $res->getData(true)['status']);
        $this->assertEquals(1, $res->getData(true)['count']);
        $this->assertDatabaseCount('student_assessment_anticheat_violations', 1);
    }
}
