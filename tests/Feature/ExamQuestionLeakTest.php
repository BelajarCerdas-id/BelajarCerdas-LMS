<?php

namespace Tests\Feature;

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
use App\Models\StudentSchoolClass;
use App\Models\SubBab;
use App\Models\UserAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The form endpoint used to return the full question payload before the
 * student had opened an attempt, which let them read the exam early.
 * Question delivery is now gated on the existence of an attempt row.
 */
class ExamQuestionLeakTest extends TestCase
{
    use RefreshDatabase;

    private function seedBase(): array
    {
        $user = UserAccount::create([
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
            'kepsek_id' => $user->id,
            'jenjang_sekolah' => 'SMA',
        ]);

        $kurikulum = Kurikulum::create([
            'user_id' => $user->id,
            'nama_kurikulum' => 'Kurikulum Merdeka',
            'kode' => 'KM',
        ]);

        $fase = Fase::create([
            'user_id' => $user->id,
            'nama_fase' => 'Fase E',
            'kode' => 'E',
            'kurikulum_id' => $kurikulum->id,
        ]);

        $kelas = Kelas::create([
            'user_id' => $user->id,
            'kelas' => 'Kelas 10',
            'kode' => 'X',
            'fase_id' => $fase->id,
            'kurikulum_id' => $kurikulum->id,
        ]);

        $mapel = Mapel::create([
            'user_id' => $user->id,
            'mata_pelajaran' => 'Matematika',
            'kode' => 'MAT',
            'kelas_id' => $kelas->id,
            'kurikulum_id' => $kurikulum->id,
        ]);

        $mode = AssessmentMode::create([
            'name' => 'Test',
            'code' => 'test',
        ]);

        $type = SchoolAssessmentType::create([
            'user_id' => $user->id,
            'school_partner_id' => $partner->id,
            'name' => 'Ulangan Harian',
            'assessment_mode_id' => $mode->id,
        ]);

        $class = SchoolClass::create([
            'school_partner_id' => $partner->id,
            'class_name' => '10-A',
            'kelas_id' => $kelas->id,
            'wali_kelas_id' => $user->id,
            'tahun_ajaran' => '2026/2027',
        ]);

        StudentSchoolClass::create([
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'student_class_status' => 'active',
        ]);

        return compact('user', 'student', 'partner', 'kurikulum', 'kelas', 'mapel', 'type', 'class');
    }

    private function seedQuestion(array $seed): void
    {
        $bab = Bab::create([
            'user_id' => $seed['user']->id,
            'nama_bab' => 'Bab 1',
            'kode' => 'B1',
            'mapel_id' => $seed['mapel']->id,
            'kelas_id' => $seed['kelas']->id,
            'kurikulum_id' => $seed['kurikulum']->id,
        ]);

        $subBab = SubBab::create([
            'user_id' => $seed['user']->id,
            'sub_bab' => 'Sub 1',
            'kode' => 'S1',
            'bab_id' => $bab->id,
            'mapel_id' => $seed['mapel']->id,
            'kelas_id' => $seed['kelas']->id,
            'kurikulum_id' => $seed['kurikulum']->id,
        ]);

        $bank = LmsQuestionBank::create([
            'user_id' => $seed['user']->id,
            'kurikulum_id' => $seed['kurikulum']->id,
            'kelas_id' => $seed['kelas']->id,
            'mapel_id' => $seed['mapel']->id,
            'bab_id' => $bab->id,
            'sub_bab_id' => $subBab->id,
            'questions' => 'Ibu kota Indonesia adalah?',
            'difficulty' => 'Mudah',
            'bloom' => 'C1',
            'tipe_soal' => 'MCQ',
            'question_source' => 'manual',
            'status_bank_soal' => 'Publish',
            'explanation' => 'Jakarta adalah ibu kota Indonesia.',
        ]);

        LmsQuestionOption::create([
            'question_id' => $bank->id,
            'options_key' => 'A',
            'options_value' => 'Jakarta',
            'is_correct' => 1,
            'extra_data' => ['answer' => 'A', 'pair_with' => 'L1'],
        ]);

        LmsQuestionOption::create([
            'question_id' => $bank->id,
            'options_key' => 'B',
            'options_value' => 'Bandung',
            'is_correct' => 0,
            'extra_data' => ['answer' => 'B', 'pair_with' => 'L2'],
        ]);

        $this->bankId = $bank->id;
    }

    private ?int $bankId = null;

    private function seedAssessment(array $seed, array $dates): SchoolAssessment
    {
        if ($this->bankId === null) {
            $this->seedQuestion($seed);
        }

        $assessment = SchoolAssessment::create(array_merge([
            'user_id' => $seed['user']->id,
            'school_partner_id' => $seed['partner']->id,
            'school_class_id' => $seed['class']->id,
            'mapel_id' => $seed['mapel']->id,
            'assessment_type_id' => $seed['type']->id,
            'assessment_category' => 'main',
            'title' => 'Ulangan Harian',
            'semester' => 1,
        ], $dates));

        // Legacy assessment: no composition, so the question is pooled by sac_id null.
        SchoolAssessmentQuestion::create([
            'school_assessment_id' => $assessment->id,
            'question_bank_id' => $this->bankId,
            'question_weight' => 100,
        ]);

        return $assessment;
    }

    private function seedSubmittedAttemptWithAnswer(array $seed, SchoolAssessment $assessment): void
    {
        StudentAssessmentAttempt::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $assessment->id,
            'start_time' => now()->subHours(3),
            'expire_time' => now()->subHours(2),
            'status' => 'submitted',
            'finalized_at' => now()->subHours(2),
        ]);

        $question = SchoolAssessmentQuestion::where('school_assessment_id', $assessment->id)->firstOrFail();

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $assessment->id,
            'school_assessment_question_id' => $question->id,
            'answer_value' => 'A',
            'question_score' => 100,
            'status_answer' => 'submitted',
            'teacher_feedback' => 'bagus',
        ]);
    }

    private function callForm(array $seed, SchoolAssessment $assessment): array
    {
        $this->actingAs($seed['student']);

        $controller = app(StudentAssessmentExamController::class);

        $response = $controller->studentAssessmentExamForm(
            'siswa',
            'sma-test',
            $seed['partner']->id,
            $seed['kurikulum']->id,
            $seed['mapel']->id,
            $seed['type']->id,
            $assessment->semester,
            $assessment->id
        );

        return $response->getData(true);
    }

    public function test_no_attempt_with_active_window_withholds_questions_and_requires_start(): void
    {
        $seed = $this->seedBase();
        $assessment = $this->seedAssessment($seed, [
            'start_date' => now()->subHour(),
            'end_date' => now()->addHour(),
        ]);

        $payload = $this->callForm($seed, $assessment);

        $this->assertSame('active', $payload['status']);
        $this->assertSame([], $payload['data']);
        $this->assertSame([], $payload['questionsAnswer']);
        $this->assertTrue($payload['requires_start']);
        // Metadata the page needs is still present.
        $this->assertSame('Ulangan Harian', $payload['assessment_title']);
        $this->assertArrayHasKey('start_date', $payload);
    }

    public function test_no_attempt_before_start_never_releases_questions(): void
    {
        $seed = $this->seedBase();
        $assessment = $this->seedAssessment($seed, [
            'start_date' => now()->addHour(),
            'end_date' => now()->addHours(2),
        ]);

        $payload = $this->callForm($seed, $assessment);

        $this->assertSame('not_started', $payload['status']);
        $this->assertSame([], $payload['data']);
        $this->assertSame([], $payload['questionsAnswer']);
        $this->assertFalse($payload['requires_start']);
    }

    public function test_in_progress_attempt_receives_questions_without_answer_keys(): void
    {
        $seed = $this->seedBase();
        $assessment = $this->seedAssessment($seed, [
            'start_date' => now()->subHour(),
            'end_date' => now()->addHour(),
            'show_answer' => true,
            'show_score' => true,
        ]);

        StudentAssessmentAttempt::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $assessment->id,
            'start_time' => now()->subMinutes(10),
            'expire_time' => now()->addMinutes(50),
            'status' => 'in_progress',
        ]);

        $question = SchoolAssessmentQuestion::where('school_assessment_id', $assessment->id)->firstOrFail();

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $assessment->id,
            'school_assessment_question_id' => $question->id,
            'answer_value' => 'A',
            'question_score' => 100,
            'status_answer' => 'draft',
            'teacher_feedback' => 'revisi',
        ]);

        $payload = $this->callForm($seed, $assessment);

        $this->assertSame('active', $payload['status']);
        $this->assertFalse($payload['requires_start']);
        $this->assertFalse($payload['answers_released']);
        $this->assertNotEmpty($payload['data']);
        $this->assertSame('Ibu kota Indonesia adalah?', $payload['data'][0]['lms_question_bank']['questions']);

        $options = $payload['data'][0]['lms_question_bank']['lms_question_option'];
        $this->assertArrayNotHasKey('is_correct', $options[0]);
        $this->assertArrayNotHasKey('is_correct', $options[1]);
        // Live attempt: option keys stay hidden even with show_answer on.
        $this->assertArrayNotHasKey('answer', $options[0]['extra_data']);
        $this->assertArrayNotHasKey('pair_with', $options[0]['extra_data']);
        $this->assertArrayNotHasKey('answer', $options[1]['extra_data']);
        $this->assertArrayNotHasKey('pair_with', $options[1]['extra_data']);

        // The answer oracle must not leak during a live attempt.
        $this->assertArrayNotHasKey('explanation', $payload['data'][0]['lms_question_bank']);

        $answer = array_values($payload['questionsAnswer'])[0];
        $this->assertArrayNotHasKey('is_correct', $answer);
        $this->assertArrayNotHasKey('question_score', $answer);
        $this->assertSame('draft', $answer['status_answer']);
        $this->assertArrayNotHasKey('teacher_feedback', $answer);
    }

    public function test_finalized_attempt_still_receives_questions_for_result_rendering(): void
    {
        $seed = $this->seedBase();
        $assessment = $this->seedAssessment($seed, [
            'start_date' => now()->subHours(3),
            'end_date' => now()->subHour(),
            'show_answer' => true,
            'show_score' => true,
        ]);

        StudentAssessmentAttempt::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $assessment->id,
            'start_time' => now()->subHours(3),
            'expire_time' => now()->subHours(2),
            'status' => 'submitted',
            'finalized_at' => now()->subHours(2),
        ]);

        $question = SchoolAssessmentQuestion::where('school_assessment_id', $assessment->id)->firstOrFail();

        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $assessment->id,
            'school_assessment_question_id' => $question->id,
            'answer_value' => 'A',
            'question_score' => 100,
            'status_answer' => 'submitted',
            'teacher_feedback' => 'bagus',
        ]);

        $payload = $this->callForm($seed, $assessment);

        $this->assertSame('expired', $payload['status']);
        $this->assertTrue($payload['answers_released']);
        $this->assertNotEmpty($payload['data']);
        $this->assertNotEmpty($payload['questionsAnswer']);

        // After finalization the review UI is allowed the answer oracle again.
        $answer = array_values($payload['questionsAnswer'])[0];
        $this->assertArrayHasKey('is_correct', $answer);
        $this->assertArrayHasKey('question_score', $answer);
        $this->assertTrue($answer['is_correct']);
        $this->assertSame(100, $answer['question_score']);
        $this->assertSame('bagus', $answer['teacher_feedback']);

        $this->assertArrayHasKey('explanation', $payload['data'][0]['lms_question_bank']);
        $this->assertSame(
            'Jakarta adalah ibu kota Indonesia.',
            $payload['data'][0]['lms_question_bank']['explanation']
        );

        // Published answers restore the PG Kompleks / matching per-cell keys.
        $options = $payload['data'][0]['lms_question_bank']['lms_question_option'];
        $this->assertArrayNotHasKey('is_correct', $options[0]);
        $this->assertArrayNotHasKey('is_correct', $options[1]);
        $this->assertSame('A', $options[0]['extra_data']['answer']);
        $this->assertSame('L1', $options[0]['extra_data']['pair_with']);
        $this->assertSame('B', $options[1]['extra_data']['answer']);
        $this->assertSame('L2', $options[1]['extra_data']['pair_with']);
    }

    public function test_finalized_attempt_without_published_results_withholds_oracle(): void
    {
        $seed = $this->seedBase();
        $assessment = $this->seedAssessment($seed, [
            'start_date' => now()->subHours(3),
            'end_date' => now()->subHour(),
            'show_answer' => false,
            'show_score' => false,
        ]);

        $this->seedSubmittedAttemptWithAnswer($seed, $assessment);

        $payload = $this->callForm($seed, $assessment);

        // Finalized but the teacher has not published results yet: no oracle.
        $this->assertSame('expired', $payload['status']);
        $this->assertFalse($payload['answers_released']);
        $this->assertArrayNotHasKey('explanation', $payload['data'][0]['lms_question_bank']);

        $options = $payload['data'][0]['lms_question_bank']['lms_question_option'];
        $this->assertArrayNotHasKey('is_correct', $options[0]);
        $this->assertArrayNotHasKey('is_correct', $options[1]);
        $this->assertArrayNotHasKey('answer', $options[0]['extra_data']);
        $this->assertArrayNotHasKey('pair_with', $options[0]['extra_data']);

        $answer = array_values($payload['questionsAnswer'])[0];
        $this->assertArrayNotHasKey('is_correct', $answer);
        $this->assertArrayNotHasKey('question_score', $answer);
        $this->assertArrayNotHasKey('teacher_feedback', $answer);
        $this->assertSame('submitted', $answer['status_answer']);
    }

    public function test_finalized_attempt_with_only_show_answer_releases_key_but_not_score(): void
    {
        $seed = $this->seedBase();
        $assessment = $this->seedAssessment($seed, [
            'start_date' => now()->subHours(3),
            'end_date' => now()->subHour(),
            'show_answer' => true,
            'show_score' => false,
        ]);

        $this->seedSubmittedAttemptWithAnswer($seed, $assessment);

        $payload = $this->callForm($seed, $assessment);

        $this->assertSame('expired', $payload['status']);
        $this->assertTrue($payload['answers_released']);
        $this->assertArrayHasKey('explanation', $payload['data'][0]['lms_question_bank']);

        $answer = array_values($payload['questionsAnswer'])[0];
        $this->assertArrayHasKey('is_correct', $answer);
        $this->assertTrue($answer['is_correct']);
        $this->assertArrayHasKey('teacher_feedback', $answer);
        $this->assertSame('bagus', $answer['teacher_feedback']);
        $this->assertArrayNotHasKey('question_score', $answer);

        // $releaseAnswerKey is independent of show_score: option keys still release.
        $options = $payload['data'][0]['lms_question_bank']['lms_question_option'];
        $this->assertSame('A', $options[0]['extra_data']['answer']);
        $this->assertSame('L1', $options[0]['extra_data']['pair_with']);
        $this->assertArrayNotHasKey('is_correct', $options[0]);
    }
}
