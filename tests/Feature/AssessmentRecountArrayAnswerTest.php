<?php

namespace Tests\Feature;

use App\Http\Controllers\Administrator\AssessmentDebugController;
use App\Http\Controllers\StudentAssessmentExamController;
use App\Models\AssessmentMode;
use App\Models\Bab;
use App\Models\Fase;
use App\Models\Kelas;
use App\Models\Kurikulum;
use App\Models\LmsQuestionBank;
use App\Models\LmsQuestionOption;
use App\Models\Mapel;
use App\Models\SchoolAssessment;
use App\Models\SchoolAssessmentQuestion;
use App\Models\SchoolAssessmentType;
use App\Models\SchoolClass;
use App\Models\SchoolPartner;
use App\Models\StudentAssessmentAnswer;
use App\Models\StudentAssessmentAttempt;
use App\Models\SubjectPassingGradeCriteria;
use App\Models\SubBab;
use App\Models\UserAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Regression: an MCQ answer stored as a JSON array (e.g. ["OPTION2"]) crashed
 * the exam debugger recount with "Array to string conversion" and aborted the
 * whole student recount (production student_id=697 / assessment_id=394).
 */
class AssessmentRecountArrayAnswerTest extends TestCase
{
    use RefreshDatabase;

    private function seedData(): array
    {
        $admin = UserAccount::create([
            'email' => 'admin@test.id',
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
            'kepsek_id' => $admin->id,
            'jenjang_sekolah' => 'SMA',
        ]);

        $kurikulum = Kurikulum::create([
            'user_id' => $admin->id,
            'nama_kurikulum' => 'Kurikulum Merdeka',
            'kode' => 'KM',
        ]);

        $fase = Fase::create([
            'user_id' => $admin->id,
            'nama_fase' => 'Fase E',
            'kode' => 'E',
            'kurikulum_id' => $kurikulum->id,
        ]);

        $kelas = Kelas::create([
            'user_id' => $admin->id,
            'kelas' => 'Kelas 10',
            'kode' => 'X',
            'fase_id' => $fase->id,
            'kurikulum_id' => $kurikulum->id,
        ]);

        $mapel = Mapel::create([
            'user_id' => $admin->id,
            'mata_pelajaran' => 'Matematika',
            'kode' => 'MAT',
            'kelas_id' => $kelas->id,
            'kurikulum_id' => $kurikulum->id,
        ]);

        $bab = Bab::create([
            'user_id' => $admin->id,
            'nama_bab' => 'Bab 1',
            'kode' => 'B1',
            'mapel_id' => $mapel->id,
            'kelas_id' => $kelas->id,
            'kurikulum_id' => $kurikulum->id,
        ]);

        $subBab = SubBab::create([
            'user_id' => $admin->id,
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
            'user_id' => $admin->id,
            'school_partner_id' => $partner->id,
            'name' => 'Ulangan Harian',
            'assessment_mode_id' => $mode->id,
        ]);

        $class = SchoolClass::create([
            'school_partner_id' => $partner->id,
            'class_name' => '10-A',
            'kelas_id' => $kelas->id,
            'wali_kelas_id' => $admin->id,
            'tahun_ajaran' => '2026/2027',
        ]);

        SubjectPassingGradeCriteria::create([
            'user_id' => $admin->id,
            'school_partner_id' => $partner->id,
            'kelas_id' => $kelas->id,
            'mapel_id' => $mapel->id,
            'school_year' => '2026/2027',
            'kkm_value' => 70,
        ]);

        $assessment = SchoolAssessment::create([
            'user_id' => $admin->id,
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

        return compact(
            'admin', 'student', 'partner', 'kurikulum', 'fase', 'kelas', 'mapel',
            'bab', 'subBab', 'mode', 'type', 'class', 'assessment'
        );
    }

    private function addMcqQuestion(array $seed, int $weight = 100): SchoolAssessmentQuestion
    {
        $bank = LmsQuestionBank::create([
            'user_id' => $seed['admin']->id,
            'kurikulum_id' => $seed['kurikulum']->id,
            'kelas_id' => $seed['kelas']->id,
            'mapel_id' => $seed['mapel']->id,
            'bab_id' => $seed['bab']->id,
            'sub_bab_id' => $seed['subBab']->id,
            'questions' => 'Ibu kota Indonesia?',
            'difficulty' => 'Mudah',
            'bloom' => 'C1',
            'tipe_soal' => 'MCQ',
            'question_source' => 'manual',
        ]);

        foreach (['OPTION1', 'OPTION2', 'OPTION3'] as $key) {
            LmsQuestionOption::create([
                'question_id' => $bank->id,
                'options_key' => $key,
                'options_value' => 'Pilihan ' . $key,
                'is_correct' => $key === 'OPTION2',
            ]);
        }

        return SchoolAssessmentQuestion::create([
            'school_assessment_id' => $seed['assessment']->id,
            'question_bank_id' => $bank->id,
            'question_weight' => $weight,
        ]);
    }

    private function addAnswer(array $seed, SchoolAssessmentQuestion $question, $answerValue, string $statusAnswer = 'submitted'): StudentAssessmentAnswer
    {
        return StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'school_assessment_question_id' => $question->id,
            'answer_value' => $answerValue,
            'question_score' => 0,
            'status_answer' => $statusAnswer,
        ]);
    }

    private function recount(SchoolAssessment $assessment, int $studentId, bool $markDraftAsSubmitted = false): array
    {
        $controller = app(AssessmentDebugController::class);

        $method = new ReflectionMethod($controller, 'recalculateStudentAnswers');
        $method->setAccessible(true);

        return $method->invoke($controller, $assessment, $studentId, $markDraftAsSubmitted);
    }

    public function test_recount_scores_single_element_array_multi_select_zero_and_scalar_mcq(): void
    {
        $seed = $this->seedData();

        // Production shape: raw JSON ["OPTION2"] while OPTION2 is correct.
        $singleArrayQuestion = $this->addMcqQuestion($seed);
        $singleArrayAnswer = $this->addAnswer($seed, $singleArrayQuestion, ['OPTION2']);
        DB::table('student_assessment_answers')
            ->where('id', $singleArrayAnswer->id)
            ->update(['answer_value' => '["OPTION2"]']);
        $this->assertSame('["OPTION2"]', DB::table('student_assessment_answers')->where('id', $singleArrayAnswer->id)->value('answer_value'));

        // Ambiguous multi-select MCQ must score 0, never guess.
        $multiArrayQuestion = $this->addMcqQuestion($seed);
        $multiArrayAnswer = $this->addAnswer($seed, $multiArrayQuestion, ['OPTION1', 'OPTION2']);

        // Plain scalar MCQ keeps scoring exactly as before.
        $scalarQuestion = $this->addMcqQuestion($seed);
        $scalarAnswer = $this->addAnswer($seed, $scalarQuestion, 'OPTION2');

        // Real recount code path (protected method on the real controller).
        $result = $this->recount($seed['assessment'], $seed['student']->id);

        $this->assertSame(3, $result['answers_count']);
        $this->assertSame(3, $result['updated_count']);

        $this->assertEquals(100, $singleArrayAnswer->fresh()->question_score, '["OPTION2"] must score like "OPTION2"');
        $this->assertEquals(0, $multiArrayAnswer->fresh()->question_score, 'multi-select MCQ must not guess');
        $this->assertEquals(100, $scalarAnswer->fresh()->question_score, 'scalar MCQ must still score');
        $this->assertEquals(200, $result['new_total_score']);
    }

    public function test_submitting_single_element_mcq_array_persists_scalar_not_array(): void
    {
        $seed = $this->seedData();
        $question = $this->addMcqQuestion($seed);

        StudentAssessmentAttempt::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'start_time' => now()->subMinutes(5),
            'expire_time' => now()->addMinutes(115),
            'last_heartbeat_at' => now()->subSeconds(5),
            'status' => 'in_progress',
            'tab_switch_count' => 0,
        ]);

        $this->actingAs($seed['student']);

        $response = app(StudentAssessmentExamController::class)->studentAssessmentExamAnswer(
            Request::create('/answer', 'POST', [
                'school_assessment_question_id' => $question->id,
                'answer_value' => ['OPTION2'],
                'status_answer' => 'draft',
            ]),
            'student', 'sekolah-test', $seed['partner']->id, $seed['kurikulum']->id,
            $seed['mapel']->id, $seed['type']->id, 1, $seed['assessment']->id
        );

        $this->assertEquals(200, $response->getStatusCode());

        $answer = StudentAssessmentAnswer::where('student_id', $seed['student']->id)
            ->where('school_assessment_question_id', $question->id)
            ->firstOrFail();

        // Array cast writes a JSON scalar, i.e. DB text "OPTION2" (not ["OPTION2"]).
        $this->assertSame('"OPTION2"', DB::table('student_assessment_answers')->where('id', $answer->id)->value('answer_value'));
        $this->assertSame('OPTION2', $answer->answer_value);
        $this->assertEquals(100, $answer->question_score);
    }

    public function test_recount_with_flag_promotes_draft_answers_to_submitted(): void
    {
        $seed = $this->seedData();

        $question = $this->addMcqQuestion($seed);
        $draftAnswer = $this->addAnswer($seed, $question, 'OPTION2', 'draft');
        $this->addMcqQuestion($seed);
        $submittedAnswer = $this->addAnswer($seed, $question, 'OPTION2', 'submitted');

        $result = $this->recount($seed['assessment'], $seed['student']->id, true);

        $this->assertSame(1, $result['draft_promoted'], 'only drafts are promoted');
        $this->assertSame('submitted', $draftAnswer->fresh()->status_answer, 'draft must become submitted');
        $this->assertSame('submitted', $submittedAnswer->fresh()->status_answer, 'submitted stays submitted');
        $this->assertEquals(100, $draftAnswer->fresh()->question_score, 'draft still gets scored');
        $this->assertEquals(200, $result['new_total_score']);
    }

    public function test_recount_without_flag_leaves_draft_answers_draft(): void
    {
        $seed = $this->seedData();

        $question = $this->addMcqQuestion($seed);
        $draftAnswer = $this->addAnswer($seed, $question, 'OPTION2', 'draft');

        $result = $this->recount($seed['assessment'], $seed['student']->id, false);

        $this->assertSame(0, $result['draft_promoted']);
        $this->assertSame('draft', $draftAnswer->fresh()->status_answer, 'default recount must not change status');
        $this->assertEquals(100, $draftAnswer->fresh()->question_score, 'draft is still scored');
    }

    public function test_recount_user_endpoint_promotes_drafts_when_flagged(): void
    {
        $seed = $this->seedData();

        $question = $this->addMcqQuestion($seed);
        $draftAnswer = $this->addAnswer($seed, $question, 'OPTION2', 'draft');

        $this->actingAs($seed['admin']);

        $request = Request::create('/recount-user', 'POST', [
            'assessment_id' => $seed['assessment']->id,
            'student_id' => $seed['student']->id,
            'mark_draft_as_submitted' => '1',
        ]);

        $response = app(AssessmentDebugController::class)->recountUser($request);
        $payload = $response->getData(true);

        $this->assertSame('success', $payload['status']);
        $this->assertSame(1, $payload['data']['draft_promoted']);
        $this->assertStringContainsString('jawaban draft diubah menjadi submitted', $payload['message']);
        $this->assertSame('submitted', $draftAnswer->fresh()->status_answer);
        $this->assertEquals(100, $draftAnswer->fresh()->question_score);
    }
}
