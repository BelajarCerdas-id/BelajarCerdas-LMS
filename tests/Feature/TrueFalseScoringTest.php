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
 * The app has no dedicated true/false question type: a "Benar/Salah" question is
 * PG_KOMPLEKS whose categories are RIGHT1 = "Benar" and RIGHT2 = "Salah", and
 * whose items carry extra_data['answer'] = RIGHT1|RIGHT2. So "Salah" is the
 * ordinary answer value RIGHT2 and must score exactly like any other match.
 *
 * These tests pin that semantics on all three scoring paths:
 *  - StudentAssessmentExamController::studentAssessmentExamAnswer() (live save)
 *  - StudentAssessmentExamController::calculateSingleQuestionScore() (/end in-flight)
 *  - AssessmentDebugController::recalculateStudentAnswers() (admin recount)
 *
 * They also pin the hardening rule: an item whose expected answer is empty is
 * not scoreable, and an empty student value can never match.
 */
class TrueFalseScoringTest extends TestCase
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
     * @param  array<int, array{key: string, value?: string, extra?: array|null}>  $options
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
            'questions' => 'Pernyataan benar atau salah?',
            'difficulty' => 'Mudah',
            'bloom' => 'C1',
            'tipe_soal' => $type,
            'question_source' => 'manual',
        ]);

        foreach ($options as $option) {
            LmsQuestionOption::create([
                'question_id' => $bank->id,
                'options_key' => $option['key'],
                'options_value' => $option['value'] ?? ('Pilihan ' . $option['key']),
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

    /**
     * Benar/Salah bank: items expect RIGHT1 ("Benar") or RIGHT2 ("Salah"),
     * categories are RIGHT1 = Benar and RIGHT2 = Salah.
     *
     * @param  array<string, string>  $pairs  [LEFT1 => RIGHT1, LEFT2 => RIGHT2]
     * @param  array<string, string>  $categoryOverrides  extra raw item rows: [LEFT9 => '']
     */
    private function trueFalseQuestion(array $seed, array $pairs, $weight, array $categoryOverrides = []): SchoolAssessmentQuestion
    {
        $options = [];
        foreach ($pairs as $leftKey => $answer) {
            $options[] = [
                'key' => $leftKey,
                'value' => 'Pernyataan ' . $leftKey,
                'extra' => ['side' => 'item', 'answer' => $answer],
            ];
        }

        // Extra item rows whose expected answer is empty/missing: not scoreable.
        foreach ($categoryOverrides as $leftKey => $answer) {
            $options[] = [
                'key' => $leftKey,
                'value' => 'Pernyataan tanpa kunci ' . $leftKey,
                'extra' => $answer === null
                    ? ['side' => 'item']
                    : ['side' => 'item', 'answer' => $answer],
            ];
        }

        $options[] = [
            'key' => 'RIGHT1',
            'value' => 'Benar',
            'extra' => ['side' => 'category'],
        ];
        $options[] = [
            'key' => 'RIGHT2',
            'value' => 'Salah',
            'extra' => ['side' => 'category'],
        ];

        return $this->addQuestion($seed, 'PG_KOMPLEKS', $options, $weight);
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

    private function examDetailItem(array $seed, SchoolAssessmentQuestion $question): array
    {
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

        return $item;
    }

    // ---------------------------------------------------------------------
    // "Salah" (RIGHT2) is an ordinary answer value
    // ---------------------------------------------------------------------

    public function test_salah_answer_value_scores_full_weight(): void
    {
        $seed = $this->seedData();

        // LEFT1 Benar, LEFT2 Benar, LEFT3 Salah. The student answers all three
        // exactly, including RIGHT2 ("Salah") for the third item.
        $question = $this->trueFalseQuestion($seed, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT1',
            'LEFT3' => 'RIGHT2',
        ], 3);

        $score = $this->submitThroughEndpoint($seed, $question, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT1',
            'LEFT3' => 'RIGHT2',
        ]);

        $this->assertSame(3.0, $score, 'RIGHT2 ("Salah") must be scored as a correct answer');
    }

    public function test_partial_credit_counts_matched_salah_item(): void
    {
        $seed = $this->seedData();

        $question = $this->trueFalseQuestion($seed, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT1',
            'LEFT3' => 'RIGHT2',
        ], 2);

        // 2 of 3 match, one of them being the RIGHT2 ("Salah") item.
        $score = $this->submitThroughEndpoint($seed, $question, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT2',
            'LEFT3' => 'RIGHT2',
        ]);

        $this->assertSame(1.33, $score, 'round(2/3 * 2, 2)');
    }

    public function test_all_salah_answer_is_never_treated_as_blank(): void
    {
        $seed = $this->seedData();

        // Every item expects "Salah"; the whole payload is RIGHT2 values.
        $question = $this->trueFalseQuestion($seed, [
            'LEFT1' => 'RIGHT2',
            'LEFT2' => 'RIGHT2',
            'LEFT3' => 'RIGHT2',
        ], 3);

        $allSalah = [
            'LEFT1' => 'RIGHT2',
            'LEFT2' => 'RIGHT2',
            'LEFT3' => 'RIGHT2',
        ];

        $liveScore = $this->submitThroughEndpoint($seed, $question, $allSalah);
        $this->assertSame(3.0, $liveScore, 'a payload made only of "Salah" values is a full correct answer');

        $stored = StudentAssessmentAnswer::where('student_id', $seed['student']->id)
            ->where('school_assessment_question_id', $question->id)
            ->firstOrFail();

        $this->assertNotNull($stored->answer_value, 'the all-Salah answer must be stored, not nulled');
        $this->assertNotSame('', $stored->answer_value);
        $this->assertNotSame([], $stored->answer_value);

        $this->assertSame($liveScore, $this->scoreThroughInFlightResolver($seed, $question, $allSalah), '/end resolver');
        $this->assertSame($liveScore, $this->scoreThroughAdminRecount($seed, $question), 'admin recount');

        $item = $this->examDetailItem($seed, $question);
        $this->assertSame('correct', $item['eval_status'], 'all-Salah full marks are displayed as correct, not empty');
        $this->assertEquals(3.0, $item['score']);
    }

    public function test_one_salah_item_answered_among_blanks_earns_its_share(): void
    {
        $seed = $this->seedData();

        $question = $this->trueFalseQuestion($seed, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT2',
            'LEFT3' => 'RIGHT1',
        ], 2);

        // Only the RIGHT2 ("Salah") item is answered; the blanks count as wrong.
        $score = $this->submitThroughEndpoint($seed, $question, [
            'LEFT2' => 'RIGHT2',
        ]);

        $this->assertSame(0.67, $score, 'round(1/3 * 2, 2)');
    }

    public function test_true_false_live_in_flight_and_recount_agree(): void
    {
        $seed = $this->seedData();

        $question = $this->trueFalseQuestion($seed, [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT1',
            'LEFT3' => 'RIGHT2',
            'LEFT4' => 'RIGHT2',
        ], 3);

        $answer = [
            'LEFT1' => 'RIGHT1',
            'LEFT2' => 'RIGHT2',
            'LEFT3' => 'RIGHT2',
            'LEFT4' => 'RIGHT2',
        ];

        $live = $this->submitThroughEndpoint($seed, $question, $answer);
        $this->assertSame(2.25, $live, 'round(3/4 * 3, 2)');

        $this->assertSame($live, $this->scoreThroughInFlightResolver($seed, $question, $answer), '/end resolver');
        $this->assertSame($live, $this->scoreThroughAdminRecount($seed, $question), 'admin recount');
        $this->assertEquals(2.25, $this->examDetailItem($seed, $question)['score']);
    }

    // ---------------------------------------------------------------------
    // Hardening: empty expected answer / empty student value never matches
    // ---------------------------------------------------------------------

    public function test_item_with_blank_expected_answer_is_not_scoreable(): void
    {
        $seed = $this->seedData();

        // LEFT1 is a real item; LEFT2 has an empty expected answer and must be
        // skipped entirely (not counted as scoreable and never credited).
        $question = $this->trueFalseQuestion($seed, [
            'LEFT1' => 'RIGHT1',
        ], 3, ['LEFT2' => '']);

        // The student only fills the bogus row with an empty value.
        $score = $this->submitThroughEndpoint($seed, $question, [
            'LEFT2' => '',
        ]);

        $this->assertSame(0.0, $score, 'an empty expected answer can never be matched');
    }

    public function test_boolean_false_value_cannot_match_blank_expected_answer(): void
    {
        $seed = $this->seedData();

        $question = $this->trueFalseQuestion($seed, [
            'LEFT1' => 'RIGHT1',
        ], 3, ['LEFT2' => '']);

        // false (bool) stringifies to '' — previously that matched the empty key.
        $score = $this->submitThroughEndpoint($seed, $question, [
            'LEFT2' => false,
        ]);

        $this->assertSame(0.0, $score, 'false must not match an empty expected answer');

        // Same payloads on the in-flight resolver.
        $this->assertSame(0.0, $this->scoreThroughInFlightResolver($seed, $question, ['LEFT2' => false]));
        $this->assertSame(0.0, $this->scoreThroughInFlightResolver($seed, $question, ['LEFT2' => '']));
    }

    public function test_missing_answer_key_row_is_not_scoreable(): void
    {
        $seed = $this->seedData();

        // Row has side=item but no 'answer' at all.
        $question = $this->trueFalseQuestion($seed, [
            'LEFT1' => 'RIGHT2',
        ], 2, ['LEFT9' => null]);

        // 1 of 1 scoreable item correct => full weight (the keyless row is ignored).
        // LEFT9 is deliberately NOT submitted: with the keyless row still in the
        // denominator the old rule scored 1/2 * 2 = 1.0, so this assertion fails
        // unless the row is excluded from $totalItems.
        $this->assertSame(2.0, $this->submitThroughEndpoint($seed, $question, [
            'LEFT1' => 'RIGHT2',
        ]));

        $this->assertSame(2.0, $this->scoreThroughAdminRecount($seed, $question));
    }
}
