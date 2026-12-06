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
use App\Models\SchoolClass;
use App\Models\SchoolPartner;
use App\Models\StudentAssessmentAnswer;
use App\Models\StudentAssessmentAttempt;
use App\Models\StudentAssessmentSummary;
use App\Models\SubBab;
use App\Models\SubjectPassingGradeCriteria;
use App\Models\UserAccount;
use App\Services\LMS\ExamAttemptFinalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinalizeExpiredAttemptsTest extends TestCase
{
    use RefreshDatabase;

    private int $bankId;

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

        SubjectPassingGradeCriteria::create([
            'user_id' => $user->id,
            'school_partner_id' => $partner->id,
            'kelas_id' => $kelas->id,
            'mapel_id' => $mapel->id,
            'school_year' => '2026/2027',
            'kkm_value' => 70,
        ]);

        return compact('user', 'student', 'partner', 'kelas', 'mapel', 'type', 'class');
    }

    private function student(array $seed): UserAccount
    {
        return UserAccount::create([
            'email' => 'student'.UserAccount::count().'@test.id',
            'password' => 'secret',
            'no_hp' => '081111111'.UserAccount::count(),
            'role' => 'Siswa',
        ]);
    }

    private function bankId(array $seed): int
    {
        if (isset($this->bankId)) {
            return $this->bankId;
        }

        $bab = Bab::create([
            'user_id' => $seed['user']->id,
            'nama_bab' => 'Bab 1',
            'kode' => 'B1',
            'mapel_id' => $seed['mapel']->id,
            'kelas_id' => $seed['kelas']->id,
            'kurikulum_id' => Kurikulum::first()->id,
        ]);

        $subBab = SubBab::create([
            'user_id' => $seed['user']->id,
            'sub_bab' => 'Sub 1',
            'kode' => 'S1',
            'bab_id' => $bab->id,
            'mapel_id' => $seed['mapel']->id,
            'kelas_id' => $seed['kelas']->id,
            'kurikulum_id' => Kurikulum::first()->id,
        ]);

        $bank = LmsQuestionBank::create([
            'user_id' => $seed['user']->id,
            'kurikulum_id' => Kurikulum::first()->id,
            'kelas_id' => $seed['kelas']->id,
            'mapel_id' => $seed['mapel']->id,
            'bab_id' => $bab->id,
            'sub_bab_id' => $subBab->id,
            'questions' => 'Soal?',
            'difficulty' => 'Mudah',
            'bloom' => 'C1',
            'tipe_soal' => 'MCQ',
            'question_source' => 'manual',
        ]);

        return $this->bankId = $bank->id;
    }

    /**
     * One assessment with one 100-weight question, returning [assessment, question].
     */
    private function seedAssessment(array $seed, string $title): array
    {
        $assessment = SchoolAssessment::create([
            'user_id' => $seed['user']->id,
            'school_partner_id' => $seed['partner']->id,
            'school_class_id' => $seed['class']->id,
            'mapel_id' => $seed['mapel']->id,
            'assessment_type_id' => $seed['type']->id,
            'assessment_category' => 'main',
            'title' => $title,
            'semester' => 1,
            'start_date' => now()->subDays(2),
            'end_date' => now()->subDay(),
        ]);

        $question = SchoolAssessmentQuestion::create([
            'school_assessment_id' => $assessment->id,
            'question_bank_id' => $this->bankId($seed),
            'question_weight' => 100,
        ]);

        return [$assessment, $question];
    }

    private function seedAttempt(
        UserAccount $student,
        SchoolAssessment $assessment,
        \DateTimeInterface $expireTime,
        ?\DateTimeInterface $pausedAt = null,
        string $status = 'in_progress'
    ): StudentAssessmentAttempt {
        return StudentAssessmentAttempt::create([
            'student_id' => $student->id,
            'school_assessment_id' => $assessment->id,
            'start_time' => now()->subHours(3),
            'expire_time' => $expireTime,
            'status' => $status,
            'proctor_paused_at' => $pausedAt,
        ]);
    }

    private function seedAnswer(UserAccount $student, SchoolAssessment $assessment, SchoolAssessmentQuestion $question, string $status, int $score): StudentAssessmentAnswer
    {
        return StudentAssessmentAnswer::create([
            'student_id' => $student->id,
            'school_assessment_id' => $assessment->id,
            'school_assessment_question_id' => $question->id,
            'answer_value' => 'A',
            'question_score' => $score,
            'status_answer' => $status,
        ]);
    }

    private function finalizer(): ExamAttemptFinalizer
    {
        return app(ExamAttemptFinalizer::class);
    }

    public function test_expired_attempt_with_draft_answer_is_finalized_and_summarized(): void
    {
        $seed = $this->seedBase();
        [$assessment, $question] = $this->seedAssessment($seed, 'UH 1');

        // Second offered question, already answered and graded before expiry.
        $submittedQuestion = SchoolAssessmentQuestion::create([
            'school_assessment_id' => $assessment->id,
            'question_bank_id' => $this->bankId($seed),
            'question_weight' => 100,
        ]);

        $attempt = $this->seedAttempt($seed['student'], $assessment, now()->subMinutes(30));
        $answer = $this->seedAnswer($seed['student'], $assessment, $question, 'draft', 100);
        $submittedAnswer = $this->seedAnswer($seed['student'], $assessment, $submittedQuestion, 'submitted', 40);

        $startTimeBefore = DB::table('student_assessment_attempts')->where('id', $attempt->id)->value('start_time');
        $expireTimeBefore = DB::table('student_assessment_attempts')->where('id', $attempt->id)->value('expire_time');

        $this->assertSame(1, $this->finalizer()->countExpired());
        $this->assertSame(1, $this->finalizer()->finalizeExpired());

        $attempt->refresh();
        $this->assertSame('timeout', $attempt->status);
        $this->assertNotNull($attempt->finalized_at);

        // The expire_time invariant: finalization never rewrites the schedule.
        $this->assertSame($startTimeBefore, DB::table('student_assessment_attempts')->where('id', $attempt->id)->value('start_time'));
        $this->assertSame($expireTimeBefore, DB::table('student_assessment_attempts')->where('id', $attempt->id)->value('expire_time'));

        $this->assertSame('submitted', $answer->refresh()->status_answer);

        // A pre-existing submitted answer is never downgraded or rescored.
        $submittedAnswer->refresh();
        $this->assertSame('submitted', $submittedAnswer->status_answer);
        $this->assertEquals(40, $submittedAnswer->question_score);

        $summary = StudentAssessmentSummary::where('student_id', $seed['student']->id)
            ->where('root_assessment_id', $assessment->id)
            ->first();

        $this->assertNotNull($summary);
        // 140 earned weight / 200 offered = 70.
        $this->assertEquals(70, $summary->final_score);
    }

    public function test_paused_expired_attempt_is_not_finalized(): void
    {
        $seed = $this->seedBase();
        [$assessment, $question] = $this->seedAssessment($seed, 'UH 1');
        $attempt = $this->seedAttempt($seed['student'], $assessment, now()->subMinutes(30), now()->subMinutes(10));
        $answer = $this->seedAnswer($seed['student'], $assessment, $question, 'draft', 100);

        $this->assertSame(0, $this->finalizer()->finalizeExpired());

        $attempt->refresh();
        $this->assertSame('in_progress', $attempt->status);
        $this->assertNull($attempt->finalized_at);
        $this->assertSame('draft', $answer->refresh()->status_answer);
        $this->assertSame(0, StudentAssessmentSummary::count());
    }

    public function test_globally_paused_assessment_is_not_finalized(): void
    {
        $seed = $this->seedBase();
        [$assessment, $question] = $this->seedAssessment($seed, 'UH 1');

        // The proctor pause lives on the assessment, not the attempt: the
        // per-attempt deadline is only shifted on resume, so it still looks
        // expired here and must not be finalized.
        $assessment->update(['proctor_paused_at' => now()]);

        $attempt = $this->seedAttempt($seed['student'], $assessment, now()->subMinutes(30));
        $answer = $this->seedAnswer($seed['student'], $assessment, $question, 'draft', 100);

        $this->assertSame(0, $this->finalizer()->countExpired());
        $this->assertSame(0, $this->finalizer()->finalizeExpired());
        // Direct finalize also refuses: the lockForUpdate re-select carries the
        // same assessment-level pause guard.
        $this->assertFalse($this->finalizer()->finalizeOne($attempt->id));

        $attempt->refresh();
        $this->assertSame('in_progress', $attempt->status);
        $this->assertNull($attempt->finalized_at);
        $this->assertSame('draft', $answer->refresh()->status_answer);
        $this->assertSame(0, StudentAssessmentSummary::count());
    }

    public function test_not_yet_expired_attempt_is_not_finalized(): void
    {
        $seed = $this->seedBase();
        [$assessment] = $this->seedAssessment($seed, 'UH 1');
        // Still inside the +60s grace band: not expired yet.
        $attempt = $this->seedAttempt($seed['student'], $assessment, now()->addMinutes(5));

        $this->assertSame(0, $this->finalizer()->finalizeExpired());

        $attempt->refresh();
        $this->assertSame('in_progress', $attempt->status);
        $this->assertNull($attempt->finalized_at);
    }

    public function test_scoped_run_only_finalizes_attempts_of_the_given_assessment(): void
    {
        $seed = $this->seedBase();
        [$assessmentA] = $this->seedAssessment($seed, 'UH A');
        [$assessmentB] = $this->seedAssessment($seed, 'UH B');

        $studentA = $this->student($seed);
        $studentB = $this->student($seed);

        $attemptA = $this->seedAttempt($studentA, $assessmentA, now()->subMinutes(30));
        $attemptB = $this->seedAttempt($studentB, $assessmentB, now()->subMinutes(30));

        $this->assertSame(2, $this->finalizer()->countExpired());
        $this->assertSame(1, $this->finalizer()->finalizeExpired([$assessmentA->id]));

        $this->assertSame('timeout', $attemptA->refresh()->status);
        $this->assertSame('in_progress', $attemptB->refresh()->status);
    }

    public function test_second_run_is_idempotent(): void
    {
        $seed = $this->seedBase();
        [$assessment, $question] = $this->seedAssessment($seed, 'UH 1');
        $this->seedAttempt($seed['student'], $assessment, now()->subMinutes(30));
        $this->seedAnswer($seed['student'], $assessment, $question, 'draft', 100);

        $this->assertSame(1, $this->finalizer()->finalizeExpired());
        $this->assertSame(0, $this->finalizer()->finalizeExpired());
        $this->assertSame(0, $this->finalizer()->countExpired());
    }

    public function test_backfill_creates_summary_for_submitted_answer_without_summary(): void
    {
        $seed = $this->seedBase();
        [$assessment, $question] = $this->seedAssessment($seed, 'UH 1');
        $this->seedAnswer($seed['student'], $assessment, $question, 'submitted', 80);
        $this->seedAttempt($seed['student'], $assessment, now()->subDays(3), null, 'submitted');

        $this->assertSame(0, StudentAssessmentSummary::count());
        $this->assertSame(1, $this->finalizer()->countMissingSummaryBackfill());
        $this->assertSame(1, $this->finalizer()->backfillMissingSummaries());

        $summary = StudentAssessmentSummary::where('student_id', $seed['student']->id)
            ->where('root_assessment_id', $assessment->id)
            ->first();

        $this->assertNotNull($summary);
        $this->assertEquals(80, $summary->final_score);

        // A second pass finds nothing left to backfill.
        $this->assertSame(0, $this->finalizer()->countMissingSummaryBackfill());
        $this->assertSame(0, $this->finalizer()->backfillMissingSummaries());
    }
}
