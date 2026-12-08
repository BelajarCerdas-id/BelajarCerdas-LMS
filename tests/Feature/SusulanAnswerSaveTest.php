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
use App\Models\SchoolAssessment;
use App\Models\SchoolAssessmentQuestion;
use App\Models\SchoolAssessmentType;
use App\Models\SchoolClass;
use App\Models\SchoolPartner;
use App\Models\StudentAssessmentAttempt;
use App\Models\SubBab;
use App\Models\UserAccount;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Tests\TestCase;

class SusulanAnswerSaveTest extends TestCase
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

        // school_classes diperlukan sebagai FK
        $class = SchoolClass::create([
            'school_partner_id' => $partner->id,
            'class_name' => '10-A',
            'kelas_id' => $kelas->id,
            'wali_kelas_id' => $creator->id,
            'tahun_ajaran' => '2026/2027',
        ]);

        $makeAssessment = function (string $category, ?int $parentId = null, string $title = 'Ujian') use ($creator, $partner, $class, $mapel, $type) {
            return SchoolAssessment::create([
                'user_id' => $creator->id,
                'school_partner_id' => $partner->id,
                'school_class_id' => $class->id,
                'mapel_id' => $mapel->id,
                'assessment_type_id' => $type->id,
                'assessment_category' => $category,
                'parent_assessment_id' => $parentId,
                'title' => $title,
                'semester' => 1,
                'start_date' => now()->subDays(2),
                'end_date' => now()->addDays(2),
            ]);
        };

        // Ujian utama memegang seluruh soal; susulan tidak menyalin baris soal sama sekali.
        $parent = $makeAssessment('main', null, 'Ujian Utama');

        $parentQuestion = SchoolAssessmentQuestion::create([
            'school_assessment_id' => $parent->id,
            'question_bank_id' => $bank->id,
            'question_weight' => 100,
        ]);

        $child = $makeAssessment('susulan', $parent->id, 'Ujian Susulan');

        // Assessment ketiga yang tidak berhubungan, untuk guard cross-assessment.
        $other = $makeAssessment('main', null, 'Ujian Lain');
        $otherQuestion = SchoolAssessmentQuestion::create([
            'school_assessment_id' => $other->id,
            'question_bank_id' => $bank->id,
            'question_weight' => 100,
        ]);

        return compact(
            'student',
            'partner',
            'kurikulum',
            'mapel',
            'type',
            'parent',
            'parentQuestion',
            'child',
            'other',
            'otherQuestion'
        );
    }

    private function callAnswer(array $seed, int $questionId, string $statusAnswer): JsonResponse
    {
        $this->actingAs($seed['student']);

        // the answer endpoint requires a started attempt (anti-cheat guard)
        StudentAssessmentAttempt::create([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['child']->id,
            'start_time' => now()->subMinutes(5),
            'expire_time' => now()->addMinutes(115),
            'status' => 'in_progress',
        ]);

        $request = Request::create('/answer', 'POST', [
            'school_assessment_question_id' => $questionId,
            'answer_value' => 'A',
            'status_answer' => $statusAnswer,
        ]);

        return app(StudentAssessmentExamController::class)
            ->studentAssessmentExamAnswer(
                $request,
                'student',
                'sekolah-test',
                $seed['partner']->id,
                $seed['kurikulum']->id,
                $seed['mapel']->id,
                $seed['type']->id,
                1,
                $seed['child']->id
            );
    }

    public function test_susulan_accepts_submitted_answer_for_parent_question(): void
    {
        $seed = $this->seedData();

        $response = $this->callAnswer($seed, $seed['parentQuestion']->id, 'submitted');

        $this->assertSame('success', $response->getData(true)['status']);

        $this->assertDatabaseHas('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['child']->id,
            'school_assessment_question_id' => $seed['parentQuestion']->id,
            'status_answer' => 'submitted',
        ]);
    }

    public function test_susulan_accepts_draft_for_parent_question(): void
    {
        $seed = $this->seedData();

        $response = $this->callAnswer($seed, $seed['parentQuestion']->id, 'draft');

        $this->assertSame('success', $response->getData(true)['status']);

        $this->assertDatabaseHas('student_assessment_answers', [
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['child']->id,
            'school_assessment_question_id' => $seed['parentQuestion']->id,
            'status_answer' => 'draft',
        ]);
    }

    public function test_susulan_rejects_question_from_unrelated_assessment(): void
    {
        $seed = $this->seedData();

        $this->expectException(ModelNotFoundException::class);

        $this->callAnswer($seed, $seed['otherQuestion']->id, 'submitted');
    }
}
