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
use ReflectionMethod;
use Tests\TestCase;

/**
 * Product rule "setiap jawaban benar mendapat skor": MCMA and PG_KOMPLEKS award
 * proportional partial credit (correct picks / total correct * question_weight).
 * Wrong MCMA picks cost nothing; unanswered PG_KOMPLEKS items count as wrong.
 *
 * The three scoring paths must agree:
 *  - StudentAssessmentExamController::studentAssessmentExamAnswer() (live save)
 *  - StudentAssessmentExamController::calculateSingleQuestionScore() (/end in-flight)
 *  - AssessmentDebugController::recalculateStudentAnswers() (admin recount)
 */
class AssessmentPartialCreditScoringTest extends TestCase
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

    /**
     * @param  array<int, array{key: string, correct?: bool, extra?: array|null}>  $options
     */
    private function addQuestion(array $seed, string $type, array $options, $weight): SchoolAssessmentQuestion
    {
        $bank = LmsQuestionBank::create([
            'user_id' => $seed['admin']->id,
            'kurikulum_id' => $seed['kurikulum']->id,
            'kelas_id' => $seed['kelas']->id,
            'mapel_id' => $seed['mapel']->id,
            'bab_id' => $seed['bab']->id,
            'sub_bab_id' => $seed['subBab']->id,
            'questions' => 'Soal uji?',
            'difficulty' => 'Mudah',
            'bloom' => 'C1',
            'tipe_soal' => $type,
            'question_source' => 'manual',
        ]);

        foreach ($options as $option) {
            LmsQuestionOption::create([
                'question_id' => $bank->id,
                'options_key' => $option['key'],
                'options_value' => 'Pilihan ' . $option['key'],
                'is_correct' => $option['correct'] ?? false,
                'extra_data' => $option['extra'] ?? null,
            ]);
        }

        return SchoolAssessmentQuestion::create([
            'school_assessment_id' => $seed['assessment']->id,
            'question_bank_id' => $bank->id,
            'question_weight' => $weight,
        ]);
    }

    private function startAttempt(array $seed): void
    {
        StudentAssessmentAttempt::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'start_time' => now()->subMinutes(5),
            'expire_time' => now()->addMinutes(115),
            'last_heartbeat_at' => now()->subSeconds(5),
            'status' => 'in_progress',
            'tab_switch_count' => 0,
        ]);
    }

    /**
     * Save an answer through the live answer endpoint and return the stored score.
     */
    private function submitThroughEndpoint(array $seed, SchoolAssessmentQuestion $question, $answerValue): float
    {
        if (!StudentAssessmentAttempt::where('student_id', $seed['student']->id)
            ->where('school_assessment_id', $seed['assessment']->id)->exists()) {
            $this->startAttempt($seed);
        }

        $this->actingAs($seed['student']);

        $response = app(StudentAssessmentExamController::class)->studentAssessmentExamAnswer(
            Request::create('/answer', 'POST', [
                'school_assessment_question_id' => $question->id,
                'answer_value' => $answerValue,
                'status_answer' => 'submitted',
            ]),
            'student', 'sekolah-test', $seed['partner']->id, $seed['kurikulum']->id,
            $seed['mapel']->id, $seed['type']->id, 1, $seed['assessment']->id
        );

        $this->assertEquals(200, $response->getStatusCode(), 'answer endpoint must accept the answer');

        $answer = StudentAssessmentAnswer::where('student_id', $seed['student']->id)
            ->where('school_assessment_id', $seed['assessment']->id)
            ->where('school_assessment_question_id', $question->id)
            ->firstOrFail();

        return (float) $answer->question_score;
    }

    /**
     * Score the same input through the /end in-flight resolver (private method).
     */
    private function scoreThroughInFlightResolver(array $seed, SchoolAssessmentQuestion $question, $answerData): float
    {
        $controller = app(StudentAssessmentExamController::class);

        $method = new ReflectionMethod($controller, 'calculateSingleQuestionScore');
        $method->setAccessible(true);

        $schoolQuestion = SchoolAssessmentQuestion::with('lmsQuestionBank')->findOrFail($question->id);

        return (float) $method->invoke(
            $controller,
            $seed['assessment']->fresh(),
            $schoolQuestion,
            $schoolQuestion->lmsQuestionBank,
            $answerData,
            $seed['student']->id
        );
    }

    private function scoreThroughAdminRecount(array $seed, SchoolAssessmentQuestion $question): float
    {
        $controller = app(AssessmentDebugController::class);

        $method = new ReflectionMethod($controller, 'recalculateStudentAnswers');
        $method->setAccessible(true);

        $method->invoke($controller, $seed['assessment']->fresh(), $seed['student']->id);

        return (float) StudentAssessmentAnswer::where('student_id', $seed['student']->id)
            ->where('school_assessment_id', $seed['assessment']->id)
            ->where('school_assessment_question_id', $question->id)
            ->firstOrFail()
            ->question_score;
    }

    private function mcmaQuestion(array $seed, array $correctKeys, array $allKeys, $weight): SchoolAssessmentQuestion
    {
        $options = array_map(fn($key) => [
            'key' => $key,
            'correct' => in_array($key, $correctKeys, true),
        ], $allKeys);

        return $this->addQuestion($seed, 'MCMA', $options, $weight);
    }

    private function pgKompleksQuestion(array $seed, array $pairs, $weight): SchoolAssessmentQuestion
    {
        // $pairs = [LEFT1 => RIGHT1, LEFT2 => RIGHT1, LEFT3 => RIGHT2]
        $options = [];
        foreach ($pairs as $leftKey => $answer) {
            $options[] = [
                'key' => $leftKey,
                'extra' => ['side' => 'item', 'answer' => $answer],
            ];
        }

        foreach (array_values(array_unique($pairs)) as $rightKey) {
            $options[] = [
                'key' => $rightKey,
                'extra' => ['side' => 'category'],
            ];
        }

        return $this->addQuestion($seed, 'PG_KOMPLEKS', $options, $weight);
    }

    // ---------------------------------------------------------------------
    // MCMA
    // ---------------------------------------------------------------------

    public function test_mcma_partial_credit_ignores_wrong_selection(): void
    {
        $seed = $this->seedData();

        // Rayyan's real case: correct OPTION1/3/5, answered OPTION3/4/5 (one wrong pick).
        $question = $this->mcmaQuestion($seed, ['OPTION1', 'OPTION3', 'OPTION5'], ['OPTION1', 'OPTION2', 'OPTION3', 'OPTION4', 'OPTION5'], 2);

        $this->assertSame(1.33, $this->submitThroughEndpoint($seed, $question, ['OPTION3', 'OPTION4', 'OPTION5']));
    }

    public function test_mcma_all_correct_earns_full_weight(): void
    {
        $seed = $this->seedData();

        $question = $this->mcmaQuestion($seed, ['OPTION1', 'OPTION3'], ['OPTION1', 'OPTION2', 'OPTION3'], 2);

        $this->assertSame(2.0, $this->submitThroughEndpoint($seed, $question, ['OPTION1', 'OPTION3']));
    }

    public function test_mcma_only_wrong_keys_scores_zero(): void
    {
        $seed = $this->seedData();

        $question = $this->mcmaQuestion($seed, ['OPTION1', 'OPTION3'], ['OPTION1', 'OPTION2', 'OPTION3'], 2);

        $this->assertSame(0.0, $this->submitThroughEndpoint($seed, $question, ['OPTION2']));
    }

    public function test_mcma_without_correct_options_scores_zero(): void
    {
        $seed = $this->seedData();

        $question = $this->mcmaQuestion($seed, [], ['OPTION1', 'OPTION2'], 2);

        $this->assertSame(0.0, $this->submitThroughEndpoint($seed, $question, ['OPTION1']));
    }

    // ---------------------------------------------------------------------
    // PG_KOMPLEKS
    // ---------------------------------------------------------------------

    public function test_pg_kompleks_partial_credit_per_item(): void
    {
        $seed = $this->seedData();

        // Real case: LEFT1=>RIGHT1, LEFT2=>RIGHT1, LEFT3=>RIGHT2; student got 2 of 3.
        $question = $this->pgKompleksQuestion($seed, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT1',
            'LEFT3' => 'RIGHT2',
        ], 3);

        $score = $this->submitThroughEndpoint($seed, $question, [
            'LEFT1' => 'RIGHT2',
            'LEFT2' => 'RIGHT1',
            'LEFT3' => 'RIGHT2',
        ]);

        $this->assertSame(2.0, $score);
    }

    public function test_pg_kompleks_all_items_correct_earns_full_weight(): void
    {
        $seed = $this->seedData();

        $question = $this->pgKompleksQuestion($seed, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT1',
            'LEFT3' => 'RIGHT2',
        ], 3);

        $this->assertSame(3.0, $this->submitThroughEndpoint($seed, $question, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT1',
            'LEFT3' => 'RIGHT2',
        ]));
    }

    public function test_pg_kompleks_unanswered_item_counts_as_wrong(): void
    {
        $seed = $this->seedData();

        $question = $this->pgKompleksQuestion($seed, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT1',
            'LEFT3' => 'RIGHT2',
        ], 3);

        // LEFT2 omitted (student left that item blank) => 2 of 3 correct.
        $this->assertSame(2.0, $this->submitThroughEndpoint($seed, $question, [
            'LEFT1' => 'RIGHT1',
            'LEFT3' => 'RIGHT2',
        ]));
    }

    public function test_pg_kompleks_extra_student_keys_are_ignored(): void
    {
        $seed = $this->seedData();

        $question = $this->pgKompleksQuestion($seed, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT2',
        ], 2);

        $this->assertSame(2.0, $this->submitThroughEndpoint($seed, $question, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT2',
            'LEFT99' => 'RIGHT99',
        ]));
    }

    // ---------------------------------------------------------------------
    // Cross-path agreement
    // ---------------------------------------------------------------------

    public function test_live_answer_end_in_flight_and_admin_recount_agree(): void
    {
        $seed = $this->seedData();

        $mcma = $this->mcmaQuestion($seed, ['OPTION1', 'OPTION3', 'OPTION5'], ['OPTION1', 'OPTION2', 'OPTION3', 'OPTION4', 'OPTION5'], 2);
        $pgKompleks = $this->pgKompleksQuestion($seed, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT1',
            'LEFT3' => 'RIGHT2',
        ], 3);

        $mcmaAnswer = ['OPTION3', 'OPTION4', 'OPTION5'];
        $pgAnswer = ['LEFT1' => 'RIGHT2', 'LEFT2' => 'RIGHT1', 'LEFT3' => 'RIGHT2'];

        $liveMcma = $this->submitThroughEndpoint($seed, $mcma, $mcmaAnswer);
        $livePg = $this->submitThroughEndpoint($seed, $pgKompleks, $pgAnswer);

        $this->assertSame(1.33, $liveMcma);
        $this->assertSame(2.0, $livePg);

        // /end in-flight resolver on the same payloads.
        $this->assertSame($liveMcma, $this->scoreThroughInFlightResolver($seed, $mcma, $mcmaAnswer));
        $this->assertSame($livePg, $this->scoreThroughInFlightResolver($seed, $pgKompleks, $pgAnswer));

        // Admin recount must not rewrite the values the live path stored.
        $this->assertSame($liveMcma, $this->scoreThroughAdminRecount($seed, $mcma));
        $this->assertSame($livePg, $this->scoreThroughAdminRecount($seed, $pgKompleks));
    }

    public function test_recount_restores_partial_credit_for_legacy_zero_score(): void
    {
        $seed = $this->seedData();

        $question = $this->mcmaQuestion($seed, ['OPTION1', 'OPTION3', 'OPTION5'], ['OPTION1', 'OPTION2', 'OPTION3', 'OPTION4', 'OPTION5'], 2);

        // Row written by the old all-or-nothing rule: wrong pick => 0.
        StudentAssessmentAnswer::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'school_assessment_question_id' => $question->id,
            'answer_value' => ['OPTION3', 'OPTION4', 'OPTION5'],
            'question_score' => 0,
            'status_answer' => 'submitted',
        ]);

        $this->assertSame(1.33, $this->scoreThroughAdminRecount($seed, $question));
    }

    // ---------------------------------------------------------------------
    // Integrity guards (QA follow-up)
    // ---------------------------------------------------------------------

    public function test_mcma_duplicate_selections_cannot_exceed_question_weight(): void
    {
        $seed = $this->seedData();

        // ["OPTION1","OPTION1"] with 3 correct keys => one option counted once => 1/3 * 3.
        $weightThree = $this->mcmaQuestion($seed, ['OPTION1', 'OPTION2', 'OPTION3'], ['OPTION1', 'OPTION2', 'OPTION3'], 3);
        $twoDuplicates = $this->submitThroughEndpoint($seed, $weightThree, ['OPTION1', 'OPTION1']);

        $this->assertSame(1.0, $twoDuplicates, 'a duplicated key is one selected option');
        $this->assertLessThanOrEqual(3.0, $twoDuplicates);

        // ["OPTION1","OPTION1","OPTION1"] must never earn more than the weight.
        $weightTwo = $this->mcmaQuestion($seed, ['OPTION1', 'OPTION2', 'OPTION3'], ['OPTION1', 'OPTION2', 'OPTION3'], 2);
        $threeDuplicates = $this->submitThroughEndpoint($seed, $weightTwo, ['OPTION1', 'OPTION1', 'OPTION1']);

        $this->assertSame(0.67, $threeDuplicates, '1 of 3 correct keys * weight 2');
        $this->assertLessThanOrEqual(2.0, $threeDuplicates, 'duplicate exploit must not exceed question_weight');
    }

    public function test_mcma_non_array_answer_scores_zero_on_all_paths(): void
    {
        $seed = $this->seedData();

        $question = $this->mcmaQuestion($seed, ['OPTION1', 'OPTION2', 'OPTION3'], ['OPTION1', 'OPTION2', 'OPTION3'], 3);

        // A scalar MCMA payload is not a selection list: 0 on every path.
        $this->assertSame(0.0, $this->submitThroughEndpoint($seed, $question, 'OPTION1'), 'live endpoint');
        $this->assertSame(0.0, $this->scoreThroughInFlightResolver($seed, $question, 'OPTION1'), '/end resolver');
        $this->assertSame(0.0, $this->scoreThroughAdminRecount($seed, $question), 'admin recount');
    }

    public function test_pg_kompleks_single_unanswered_item_stays_partial_not_full(): void
    {
        $seed = $this->seedData();

        $question = $this->pgKompleksQuestion($seed, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT2',
        ], 1);

        // 1 of 2 items => 0.5, i.e. not 'fully correct' but a visible partial score.
        $score = $this->submitThroughEndpoint($seed, $question, ['LEFT1' => 'RIGHT1']);

        $this->assertSame(0.5, $score);
        $this->assertSame(0.5, $this->scoreThroughAdminRecount($seed, $question), 'recount keeps the partial value');

        // Admin exam-detail JSON must show 0.50 as partial, never inflate it to the
        // full weight (QA: 0.5 of weight 1 was displayed as 1.00).
        $this->actingAs($seed['admin']);

        $detail = app(AssessmentDebugController::class)->getStudentExamDetail(
            Request::create('/exam-detail', 'GET'),
            $seed['assessment']->id,
            $seed['student']->id
        );

        $payload = $detail->getData(true);
        $this->assertSame('success', $payload['status']);

        $item = collect($payload['data']['questions'])->firstWhere('question_id', $question->id);

        $this->assertNotNull($item, 'the PG_KOMPLEKS item must be listed');
        $this->assertSame('partial', $item['eval_status'], 'half-correct item is not "correct"');
        $this->assertEquals(0.5, $item['score'], 'displayed score keeps the partial value');
        $this->assertEquals(0.5, $payload['data']['summary']['total_score']);
    }
}

