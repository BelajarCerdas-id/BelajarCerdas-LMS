<?php

namespace Tests\Feature;

use App\Http\Controllers\StudentAssessmentExamController;
use App\Models\AssessmentMode;
use App\Models\Bab;
use App\Models\Fase;
use App\Models\Kelas;
use App\Models\Kurikulum;
use App\Models\LmsQuestionBank;
use App\Models\Mapel;
use App\Models\ProctorEntryRequest;
use App\Models\SchoolAssessment;
use App\Models\SchoolAssessmentComposition;
use App\Models\SchoolAssessmentQuestion;
use App\Models\SchoolAssessmentType;
use App\Models\SchoolClass;
use App\Models\SchoolPartner;
use App\Models\StudentAssessmentAnswer;
use App\Models\StudentAssessmentAttempt;
use App\Models\StudentAssessmentComposition;
use App\Models\StudentAssessmentSummary;
use App\Models\StudentSchoolClass;
use App\Models\SubBab;
use App\Models\SubjectPassingGradeCriteria;
use App\Models\UserAccount;
use App\Services\LMS\AssessmentSummaryService\AssessmentSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SusulanRemedialBehaviorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // array cache store hidup selama proses test: buang pool/target cache antar method
        Cache::flush();
    }

    private function seedBase(): array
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

        $class = SchoolClass::create([
            'school_partner_id' => $partner->id,
            'class_name' => '10-A',
            'kelas_id' => $kelas->id,
            'wali_kelas_id' => $creator->id,
            'tahun_ajaran' => '2026/2027',
        ]);

        StudentSchoolClass::create([
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'student_class_status' => 'active',
        ]);

        SubjectPassingGradeCriteria::create([
            'user_id' => $creator->id,
            'school_partner_id' => $partner->id,
            'kelas_id' => $kelas->id,
            'mapel_id' => $mapel->id,
            'school_year' => '2026/2027',
            'kkm_value' => 70,
        ]);

        return compact('creator', 'student', 'partner', 'kurikulum', 'kelas', 'mapel', 'bab', 'subBab', 'type', 'class');
    }

    private function makeAssessment(array $seed, string $category, ?int $parentId = null, $startDate = null, int $duration = 60): SchoolAssessment
    {
        return SchoolAssessment::create([
            'user_id' => $seed['creator']->id,
            'school_partner_id' => $seed['partner']->id,
            'school_class_id' => $seed['class']->id,
            'mapel_id' => $seed['mapel']->id,
            'assessment_type_id' => $seed['type']->id,
            'assessment_category' => $category,
            'parent_assessment_id' => $parentId,
            'title' => ucfirst($category),
            'semester' => 1,
            'duration' => $duration,
            'start_date' => $startDate ?? now()->subDays(2),
            'end_date' => now()->addDays(2),
        ]);
    }

    private function makeQuestion(array $seed, SchoolAssessment $assessment, int $weight, ?int $sacId = null, string $tipeSoal = 'MCQ'): SchoolAssessmentQuestion
    {
        $bank = LmsQuestionBank::create([
            'user_id' => $seed['creator']->id,
            'kurikulum_id' => $seed['kurikulum']->id,
            'kelas_id' => $seed['kelas']->id,
            'mapel_id' => $seed['mapel']->id,
            'bab_id' => $seed['bab']->id,
            'sub_bab_id' => $seed['subBab']->id,
            'questions' => 'Soal?',
            'difficulty' => 'Mudah',
            'bloom' => 'C1',
            'tipe_soal' => $tipeSoal,
            'question_source' => 'manual',
        ]);

        return SchoolAssessmentQuestion::create([
            'school_assessment_id' => $assessment->id,
            'sac_id' => $sacId,
            'question_bank_id' => $bank->id,
            'question_weight' => $weight,
        ]);
    }

    private function openChildAttempt(array $seed, SchoolAssessment $child): void
    {
        StudentAssessmentAttempt::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $child->id,
            'start_time' => now()->subMinutes(5),
            'expire_time' => now()->addMinutes(55),
            'status' => 'in_progress',
        ]);
    }

    private function callForm(array $seed, SchoolAssessment $assessment)
    {
        $this->actingAs($seed['student']);

        return app(StudentAssessmentExamController::class)->studentAssessmentExamForm(
            'student',
            'sekolah-test',
            $seed['partner']->id,
            $seed['kurikulum']->id,
            $seed['mapel']->id,
            $seed['type']->id,
            1,
            $assessment->id
        );
    }

    private function callStartTimer(array $seed, SchoolAssessment $assessment)
    {
        $this->actingAs($seed['student']);

        return app(StudentAssessmentExamController::class)->startTImer(
            'student',
            'sekolah-test',
            $seed['partner']->id,
            $seed['kurikulum']->id,
            $seed['mapel']->id,
            $seed['type']->id,
            1,
            $assessment->id
        );
    }

    private function callDashboard(array $seed, SchoolAssessment $parent)
    {
        $this->actingAs($seed['student']);

        return app(\App\Http\Controllers\StudentAssessmentController::class)->loadStudentPreviewAssessment(
            'student',
            'sekolah-test',
            $seed['partner']->id,
            $seed['kurikulum']->id,
            $seed['mapel']->id,
            $seed['type']->id,
            1,
            'susulan',
            $parent->id
        );
    }

    private function callAnswer(array $seed, SchoolAssessment $child, int $questionId)
    {
        $this->actingAs($seed['student']);

        $request = Request::create('/answer', 'POST', [
            'school_assessment_question_id' => $questionId,
            'answer_value' => 'A',
            'status_answer' => 'submitted',
        ]);

        return app(StudentAssessmentExamController::class)->studentAssessmentExamAnswer(
            $request,
            'student',
            'sekolah-test',
            $seed['partner']->id,
            $seed['kurikulum']->id,
            $seed['mapel']->id,
            $seed['type']->id,
            1,
            $child->id
        );
    }

    private function callEnd(array $seed, SchoolAssessment $assessment, array $payload = [])
    {
        $this->actingAs($seed['student']);

        return app(StudentAssessmentExamController::class)->studentAssessmentExamEnd(
            Request::create('/end', 'POST', array_merge([
                'status_attempt' => 'submitted',
            ], $payload)),
            'student',
            'sekolah-test',
            $seed['partner']->id,
            $seed['kurikulum']->id,
            $seed['mapel']->id,
            $seed['type']->id,
            1,
            $assessment->id
        );
    }

    public function test_susulan_form_returns_all_parent_questions_for_student_without_composition_row(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main');
        $composition = SchoolAssessmentComposition::create([
            'school_assessment_id' => $parent->id,
            'composition_name' => 'Komposisi Penuh',
        ]);

        for ($i = 0; $i < 30; $i++) {
            $this->makeQuestion($seed, $parent, 100 / 30, $composition->id);
        }

        // siswa sengaja TIDAK punya baris StudentAssessmentComposition
        $child = $this->makeAssessment($seed, 'susulan', $parent->id);
        $this->openChildAttempt($seed, $child);

        $response = $this->callForm($seed, $child);
        $payload = $response->getData(true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(30, $payload['data']);
    }

    public function test_susulan_form_returns_all_parent_questions_even_when_student_composition_points_at_subset(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main');

        $fullComposition = SchoolAssessmentComposition::create([
            'school_assessment_id' => $parent->id,
            'composition_name' => 'Penuh',
        ]);
        $subsetComposition = SchoolAssessmentComposition::create([
            'school_assessment_id' => $parent->id,
            'composition_name' => 'Subset',
        ]);

        $this->makeQuestion($seed, $parent, 100, $subsetComposition->id);

        for ($i = 0; $i < 29; $i++) {
            $this->makeQuestion($seed, $parent, 100, $fullComposition->id);
        }

        StudentAssessmentComposition::create([
            'school_assessment_id' => $parent->id,
            'sac_id' => $subsetComposition->id,
            'user_id' => $seed['student']->id,
        ]);

        $child = $this->makeAssessment($seed, 'susulan', $parent->id);
        $this->openChildAttempt($seed, $child);

        $response = $this->callForm($seed, $child);
        $payload = $response->getData(true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(30, $payload['data']);
    }

    public function test_start_timer_returns_not_eligible_when_parent_attempt_is_finalized(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main');
        $this->makeQuestion($seed, $parent, 100);

        $child = $this->makeAssessment($seed, 'susulan', $parent->id);

        StudentAssessmentAttempt::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'start_time' => now()->subHours(2),
            'expire_time' => now()->subHour(),
            'status' => 'submitted',
            'finalized_at' => now()->subHour(),
        ]);

        $response = $this->callStartTimer($seed, $child);
        $payload = $response->getData(true);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('not_eligible', $payload['status']);
        $this->assertSame('Kamu sudah mengerjakan ujian utama, susulan tidak tersedia.', $payload['message']);

        $this->assertDatabaseMissing('student_assessment_attempts', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $child->id,
        ]);
    }

    public function test_answer_returns_not_eligible_when_parent_has_submitted_answers(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main');
        $parentQuestion = $this->makeQuestion($seed, $parent, 100);

        $child = $this->makeAssessment($seed, 'susulan', $parent->id);
        $this->openChildAttempt($seed, $child);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $parentQuestion->id,
            'answer_value' => 'A',
            'question_score' => 100,
            'status_answer' => 'submitted',
        ]);

        $response = $this->callAnswer($seed, $child, $parentQuestion->id);
        $payload = $response->getData(true);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('not_eligible', $payload['status']);

        $this->assertDatabaseCount('student_assessment_answers', 1);
        $this->assertDatabaseMissing('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $child->id,
        ]);
    }

    public function test_susulan_is_allowed_when_parent_has_no_attempt_and_no_answers(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main');
        $this->makeQuestion($seed, $parent, 100);

        $child = $this->makeAssessment($seed, 'susulan', $parent->id);

        ProctorEntryRequest::create([
            'school_assessment_id' => $child->id,
            'student_id' => $seed['student']->id,
            'status' => 'admitted',
            'decided_at' => now(),
        ]);

        $response = $this->callStartTimer($seed, $child);
        $payload = $response->getData(true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('success', $payload['status']);

        $this->assertDatabaseHas('student_assessment_attempts', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $child->id,
            'status' => 'in_progress',
        ]);
    }

    public function test_dashboard_hides_susulan_card_when_parent_attempt_is_finalized(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main');
        $this->makeQuestion($seed, $parent, 100);
        $this->makeAssessment($seed, 'susulan', $parent->id);

        // belum mengerjakan ujian utama: kartu susulan tampil
        $visible = $this->callDashboard($seed, $parent)->getData(true);
        $this->assertCount(1, $visible['data']);

        StudentAssessmentAttempt::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'start_time' => now()->subHours(2),
            'expire_time' => now()->subHour(),
            'status' => 'submitted',
            'finalized_at' => now()->subHour(),
        ]);

        // sudah mengerjakan ujian utama: kartu susulan disembunyikan
        $hidden = $this->callDashboard($seed, $parent)->getData(true);
        $this->assertCount(0, $hidden['data']);
    }

    public function test_remedial_target_includes_unanswered_and_wrong_but_excludes_correct_and_ungraded_essay(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main', null, now()->subDays(4));
        $wrongQuestion = $this->makeQuestion($seed, $parent, 25);
        $correctQuestion = $this->makeQuestion($seed, $parent, 25);
        $essayQuestion = $this->makeQuestion($seed, $parent, 25, null, 'ESSAY');
        $unansweredQuestion = $this->makeQuestion($seed, $parent, 25);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $wrongQuestion->id,
            'answer_value' => 'B',
            'question_score' => 0,
            'status_answer' => 'submitted',
        ]);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $correctQuestion->id,
            'answer_value' => 'A',
            'question_score' => 25,
            'status_answer' => 'submitted',
        ]);

        // essay sudah dijawab tetapi belum dinilai: bukan salah DAN bukan kosong
        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $essayQuestion->id,
            'answer_value' => 'Jawaban essay siswa',
            'question_score' => null,
            'status_answer' => 'submitted',
            'grading_status' => 'pending',
        ]);

        $remedial = $this->makeAssessment($seed, 'remedial', $parent->id, now()->subDay());

        $targets = app(AssessmentSummaryService::class)->remedialTargetBankIds($remedial, $seed['student']->id);

        $this->assertContains($wrongQuestion->question_bank_id, $targets);
        $this->assertContains($unansweredQuestion->question_bank_id, $targets);
        $this->assertNotContains($correctQuestion->question_bank_id, $targets);
        $this->assertNotContains($essayQuestion->question_bank_id, $targets);
        $this->assertCount(2, $targets);
    }

    public function test_remedial_target_excludes_question_outside_student_composition_subset(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main', null, now()->subDays(4));

        $subsetComposition = SchoolAssessmentComposition::create([
            'school_assessment_id' => $parent->id,
            'composition_name' => 'Subset',
        ]);
        $otherComposition = SchoolAssessmentComposition::create([
            'school_assessment_id' => $parent->id,
            'composition_name' => 'Lain',
        ]);

        $wrongQuestion = $this->makeQuestion($seed, $parent, 25, $subsetComposition->id);
        $unansweredQuestion = $this->makeQuestion($seed, $parent, 25, $subsetComposition->id);
        // di luar komposisi siswa: tidak pernah ditawarkan, jadi tidak boleh jadi target
        $outsideQuestion = $this->makeQuestion($seed, $parent, 25, $otherComposition->id);

        StudentAssessmentComposition::create([
            'school_assessment_id' => $parent->id,
            'sac_id' => $subsetComposition->id,
            'user_id' => $seed['student']->id,
        ]);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $wrongQuestion->id,
            'answer_value' => 'B',
            'question_score' => 0,
            'status_answer' => 'submitted',
        ]);

        $remedial = $this->makeAssessment($seed, 'remedial', $parent->id, now()->subDay());

        $targets = app(AssessmentSummaryService::class)->remedialTargetBankIds($remedial, $seed['student']->id);

        $this->assertContains($wrongQuestion->question_bank_id, $targets);
        $this->assertContains($unansweredQuestion->question_bank_id, $targets);
        $this->assertNotContains($outsideQuestion->question_bank_id, $targets);
        $this->assertCount(2, $targets);
    }

    public function test_remedial_summary_divides_by_new_target_set(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main', null, now()->subDays(4));
        $wrongQuestion = $this->makeQuestion($seed, $parent, 25);
        $correctQuestion = $this->makeQuestion($seed, $parent, 25);
        $essayQuestion = $this->makeQuestion($seed, $parent, 25, null, 'ESSAY');
        $unansweredQuestion = $this->makeQuestion($seed, $parent, 25);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $wrongQuestion->id,
            'answer_value' => 'B',
            'question_score' => 0,
            'status_answer' => 'submitted',
        ]);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $correctQuestion->id,
            'answer_value' => 'A',
            'question_score' => 25,
            'status_answer' => 'submitted',
        ]);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $essayQuestion->id,
            'answer_value' => 'Jawaban essay siswa',
            'question_score' => null,
            'status_answer' => 'submitted',
            'grading_status' => 'pending',
        ]);

        $remedial = $this->makeAssessment($seed, 'remedial', $parent->id, now()->subDay());

        // target remedial = soal salah (25) + soal kosong (25) = bobot 50
        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $remedial->id,
            'school_assessment_question_id' => $wrongQuestion->id,
            'answer_value' => 'A',
            'question_score' => 25,
            'status_answer' => 'submitted',
        ]);

        app(AssessmentSummaryService::class)->updateStudentAssessmentSummary($seed['student']->id, $remedial);

        $summary = StudentAssessmentSummary::where('student_id', $seed['student']->id)->first();

        $this->assertNotNull($summary);
        // 25 / 50 * 100 = 50 (kalau pembagi masih 1 soal salah saja hasilnya 100)
        $this->assertEquals(50, $summary->last_remedial_score);
        $this->assertSame('remedial', $summary->score_source);
        $this->assertEquals(50, $summary->final_score);
    }

    public function test_blocked_susulan_form_keeps_school_assessment_payload(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main');
        $this->makeQuestion($seed, $parent, 100);

        $child = $this->makeAssessment($seed, 'susulan', $parent->id);

        StudentAssessmentAttempt::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'start_time' => now()->subHours(2),
            'expire_time' => now()->subHour(),
            'status' => 'submitted',
            'finalized_at' => now()->subHour(),
        ]);

        $response = $this->callForm($seed, $child);
        $payload = $response->getData(true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertIsArray($payload['data']);
        $this->assertCount(0, $payload['data']);
        $this->assertArrayHasKey('schoolAssessment', $payload);
        $this->assertArrayHasKey('show_score', $payload['schoolAssessment']);
        $this->assertArrayHasKey('show_answer', $payload['schoolAssessment']);
        $this->assertTrue($payload['locked']);
    }

    public function test_remedial_rejects_question_outside_target_set(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main', null, now()->subDays(4));
        $wrongQuestion = $this->makeQuestion($seed, $parent, 50);
        $correctQuestion = $this->makeQuestion($seed, $parent, 50);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $wrongQuestion->id,
            'answer_value' => 'B',
            'question_score' => 0,
            'status_answer' => 'submitted',
        ]);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $correctQuestion->id,
            'answer_value' => 'A',
            'question_score' => 50,
            'status_answer' => 'submitted',
        ]);

        $remedial = $this->makeAssessment($seed, 'remedial', $parent->id, now()->subDay());
        $this->openChildAttempt($seed, $remedial);

        // soal yang sudah benar bukan bagian dari target remedial
        $response = $this->callAnswer($seed, $remedial, $correctQuestion->id);
        $payload = $response->getData(true);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('error', $payload['status']);
        $this->assertSame('Soal ini bukan bagian dari remedial kamu.', $payload['message']);
        $this->assertDatabaseMissing('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $remedial->id,
        ]);
    }

    public function test_remedial_accepts_question_inside_target_set(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main', null, now()->subDays(4));
        $wrongQuestion = $this->makeQuestion($seed, $parent, 50);
        $correctQuestion = $this->makeQuestion($seed, $parent, 50);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $wrongQuestion->id,
            'answer_value' => 'B',
            'question_score' => 0,
            'status_answer' => 'submitted',
        ]);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $correctQuestion->id,
            'answer_value' => 'A',
            'question_score' => 50,
            'status_answer' => 'submitted',
        ]);

        $remedial = $this->makeAssessment($seed, 'remedial', $parent->id, now()->subDay());
        $this->openChildAttempt($seed, $remedial);

        $response = $this->callAnswer($seed, $remedial, $wrongQuestion->id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('success', $response->getData(true)['status']);
        $this->assertDatabaseHas('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $remedial->id,
            'school_assessment_question_id' => $wrongQuestion->id,
            'status_answer' => 'submitted',
        ]);
    }

    public function test_unpublished_parent_question_does_not_change_remedial_denominator(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main', null, now()->subDays(4));
        $wrongQuestion = $this->makeQuestion($seed, $parent, 25);
        $unpublishedQuestion = $this->makeQuestion($seed, $parent, 25);
        $unansweredQuestion = $this->makeQuestion($seed, $parent, 25);

        // soal Unpublish tidak pernah disajikan form, jadi tidak boleh menambah pembagi
        LmsQuestionBank::whereKey($unpublishedQuestion->question_bank_id)->update(['status_bank_soal' => 'Unpublish']);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $wrongQuestion->id,
            'answer_value' => 'B',
            'question_score' => 0,
            'status_answer' => 'submitted',
        ]);

        $remedial = $this->makeAssessment($seed, 'remedial', $parent->id, now()->subDay());

        $targets = app(AssessmentSummaryService::class)->remedialTargetBankIds($remedial, $seed['student']->id);

        $this->assertNotContains($unpublishedQuestion->question_bank_id, $targets);
        $this->assertCount(2, $targets);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $remedial->id,
            'school_assessment_question_id' => $wrongQuestion->id,
            'answer_value' => 'A',
            'question_score' => 25,
            'status_answer' => 'submitted',
        ]);

        app(AssessmentSummaryService::class)->updateStudentAssessmentSummary($seed['student']->id, $remedial);

        $summary = StudentAssessmentSummary::where('student_id', $seed['student']->id)->first();

        // pembagi = 25 + 25 = 50; 25/50*100 = 50 (kalau soal Unpublish ikut: 25/75*100 = 33.33)
        $this->assertEquals(50, $summary->last_remedial_score);
    }

    public function test_end_does_not_persist_out_of_target_remedial_answer_but_still_finalizes(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main', null, now()->subDays(4));
        $wrongQuestion = $this->makeQuestion($seed, $parent, 50);
        $correctQuestion = $this->makeQuestion($seed, $parent, 50);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $wrongQuestion->id,
            'answer_value' => 'B',
            'question_score' => 0,
            'status_answer' => 'submitted',
        ]);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $correctQuestion->id,
            'answer_value' => 'A',
            'question_score' => 50,
            'status_answer' => 'submitted',
        ]);

        $remedial = $this->makeAssessment($seed, 'remedial', $parent->id, now()->subDay());
        $this->openChildAttempt($seed, $remedial);

        // soal yang sudah benar bukan target remedial: /end tidak boleh menyimpannya
        $response = $this->callEnd($seed, $remedial, [
            'current_question_id' => $correctQuestion->id,
            'current_answer_value' => 'A',
        ]);
        $payload = $response->getData(true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('success', $payload['status']);
        $this->assertSame('submitted', $payload['status_attempt']);

        $this->assertNotNull(StudentAssessmentAttempt::where('student_id', $seed['student']->id)
            ->where('school_assessment_id', $remedial->id)
            ->first()->finalized_at);

        $this->assertDatabaseMissing('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $remedial->id,
            'school_assessment_question_id' => $correctQuestion->id,
        ]);
    }

    public function test_end_persists_in_target_remedial_answer(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main', null, now()->subDays(4));
        $wrongQuestion = $this->makeQuestion($seed, $parent, 50);
        $correctQuestion = $this->makeQuestion($seed, $parent, 50);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $wrongQuestion->id,
            'answer_value' => 'B',
            'question_score' => 0,
            'status_answer' => 'submitted',
        ]);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $correctQuestion->id,
            'answer_value' => 'A',
            'question_score' => 50,
            'status_answer' => 'submitted',
        ]);

        $remedial = $this->makeAssessment($seed, 'remedial', $parent->id, now()->subDay());
        $this->openChildAttempt($seed, $remedial);

        $response = $this->callEnd($seed, $remedial, [
            'current_question_id' => $wrongQuestion->id,
            'current_answer_value' => 'A',
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertDatabaseHas('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $remedial->id,
            'school_assessment_question_id' => $wrongQuestion->id,
            'status_answer' => 'submitted',
        ]);
    }

    public function test_remedial_answer_allowed_by_legacy_fallback_when_target_and_offered_sets_are_both_empty(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main', null, now()->subDays(4));
        $composition = SchoolAssessmentComposition::create([
            'school_assessment_id' => $parent->id,
            'composition_name' => 'Penuh',
        ]);
        $onlyQuestion = $this->makeQuestion($seed, $parent, 100, $composition->id);

        // siswa tidak punya baris komposisi -> target DAN offered sama-sama kosong
        $remedial = $this->makeAssessment($seed, 'remedial', $parent->id, now()->subDay());
        $this->openChildAttempt($seed, $remedial);

        $this->assertSame([], app(AssessmentSummaryService::class)->remedialTargetBankIds($remedial, $seed['student']->id));
        $this->assertSame([], app(AssessmentSummaryService::class)->remedialOfferedBankIds($remedial, $seed['student']->id));

        // legacy fallback: keduanya kosong -> soal tetap diterima (true)
        $response = $this->callAnswer($seed, $remedial, $onlyQuestion->id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('success', $response->getData(true)['status']);
        $this->assertDatabaseHas('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $remedial->id,
            'school_assessment_question_id' => $onlyQuestion->id,
        ]);
    }

    public function test_end_rejected_remedial_answer_does_not_inflate_summary_score(): void
    {
        $seed = $this->seedBase();

        $parent = $this->makeAssessment($seed, 'main', null, now()->subDays(4));
        $wrongQuestion = $this->makeQuestion($seed, $parent, 50);
        $correctQuestion = $this->makeQuestion($seed, $parent, 50);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $wrongQuestion->id,
            'answer_value' => 'B',
            'question_score' => 0,
            'status_answer' => 'submitted',
        ]);

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $parent->id,
            'school_assessment_question_id' => $correctQuestion->id,
            'answer_value' => 'A',
            'question_score' => 50,
            'status_answer' => 'submitted',
        ]);

        $remedial = $this->makeAssessment($seed, 'remedial', $parent->id, now()->subDay());
        $this->openChildAttempt($seed, $remedial);

        $this->callEnd($seed, $remedial, [
            'current_question_id' => $correctQuestion->id,
            'current_answer_value' => 'A',
        ]);

        $summary = StudentAssessmentSummary::where('student_id', $seed['student']->id)->first();

        $this->assertNotNull($summary);
        // tidak ada jawaban remedial yang tersimpan: numerator 0, pembagi tetap 50
        // (kalau soal benar ikut tersimpan: 50/50*100 = 100)
        $this->assertEquals(0, $summary->last_remedial_score);
        $this->assertEquals(50, $summary->main_score);
    }
}
