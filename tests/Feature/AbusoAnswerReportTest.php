<?php

namespace Tests\Feature;

use App\Exports\AbusoXlsxStreamWriter;
use App\Http\Middleware\CheckSchoolContract;
use App\Models\AssessmentMode;
use App\Models\Bab;
use App\Models\Fase;
use App\Models\Kelas;
use App\Models\Kurikulum;
use App\Models\LmsQuestionBank;
use App\Models\LmsQuestionOption;
use App\Models\Mapel;
use App\Models\OfficeProfile;
use App\Models\SchoolAssessment;
use App\Models\SchoolAssessmentQuestion;
use App\Models\SchoolAssessmentType;
use App\Models\SchoolClass;
use App\Models\SchoolPartner;
use App\Models\SchoolStaffProfile;
use App\Models\StudentAssessmentAnswer;
use App\Models\StudentProfile;
use App\Models\SubBab;
use App\Models\UserAccount;
use App\Services\LMS\Abuso\AbusoAnswerReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;
use ZipArchive;

/**
 * ABUSO (BETA) is a site-admin answer report: answers + answer key + per-answer
 * status, never the question text. These tests pin the status semantics (which
 * mirror the live scoring paths), the answer-only shape of the rows, the group
 * counts, the role gate and both export formats.
 */
class AbusoAnswerReportTest extends TestCase
{
    use RefreshDatabase;

    private const SENTINEL_QUESTION_TEXT = 'SENTINEL_QUESTION_TEXT_MUST_NOT_BE_EXPORTED';

    private function seedData(): array
    {
        $admin = UserAccount::create([
            'email' => 'abuso-admin@test.id',
            'password' => 'secret',
            'no_hp' => '0811111101',
            'role' => 'Administrator',
        ]);

        OfficeProfile::create([
            'user_id' => $admin->id,
            'nama_lengkap' => 'Site Administrator',
        ]);

        $teacher = UserAccount::create([
            'email' => 'abuso-teacher@test.id',
            'password' => 'secret',
            'no_hp' => '0811111102',
            'role' => 'Guru',
        ]);

        $student = UserAccount::create([
            'email' => 'abuso-student@test.id',
            'password' => 'secret',
            'no_hp' => '0811111103',
            'role' => 'Siswa',
        ]);

        $partner = SchoolPartner::create([
            'nama_sekolah' => 'SMA Abuso Test',
            'npsn' => '12345678',
            'kepsek_id' => $admin->id,
            'jenjang_sekolah' => 'SMA',
        ]);

        SchoolStaffProfile::create([
            'user_id' => $teacher->id,
            'school_partner_id' => $partner->id,
            'enrollment_type' => 'B2B',
            'nama_lengkap' => 'Guru Abuso',
            'nik' => '7777777777',
            'personal_email' => 'abuso-teacher@test.id',
        ]);

        StudentProfile::create([
            'user_id' => $student->id,
            'nama_lengkap' => 'Siswa Abuso',
            'personal_email' => 'abuso-student@test.id',
            'enrollment_type' => 'B2B',
            'school_partner_id' => $partner->id,
            'nisn' => '99887766',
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
            'school_partner_id' => $partner->id,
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
            'wali_kelas_id' => $teacher->id,
            'tahun_ajaran' => '2026/2027',
        ]);

        $assessment = SchoolAssessment::create([
            'user_id' => $teacher->id,
            'school_partner_id' => $partner->id,
            'school_class_id' => $class->id,
            'mapel_id' => $mapel->id,
            'assessment_type_id' => $type->id,
            'assessment_category' => 'main',
            'title' => 'UTS Abuso',
            'semester' => 1,
            'duration' => 90,
            'start_date' => now()->subDays(2),
            'end_date' => now()->addDays(2),
        ]);

        return compact(
            'admin', 'teacher', 'student', 'partner', 'kurikulum', 'fase', 'kelas',
            'mapel', 'bab', 'subBab', 'mode', 'type', 'class', 'assessment'
        );
    }

    /**
     * @param  array<int, array{key: string, correct?: bool, extra?: array|null}>  $options
     */
    private function addQuestion(array $seed, string $type, array $options, float $weight): SchoolAssessmentQuestion
    {
        $bank = LmsQuestionBank::create([
            'user_id' => $seed['admin']->id,
            'kurikulum_id' => $seed['kurikulum']->id,
            'kelas_id' => $seed['kelas']->id,
            'mapel_id' => $seed['mapel']->id,
            'bab_id' => $seed['bab']->id,
            'sub_bab_id' => $seed['subBab']->id,
            'questions' => self::SENTINEL_QUESTION_TEXT,
            'header_item' => self::SENTINEL_QUESTION_TEXT,
            'explanation' => self::SENTINEL_QUESTION_TEXT,
            'difficulty' => 'Mudah',
            'bloom' => 'C1',
            'tipe_soal' => $type,
            'question_source' => 'manual',
        ]);

        foreach ($options as $option) {
            LmsQuestionOption::create([
                'question_id' => $bank->id,
                'options_key' => $option['key'],
                'options_value' => self::SENTINEL_QUESTION_TEXT.' '.$option['key'],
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

    private function addAnswer(array $seed, SchoolAssessmentQuestion $question, $answerValue, float $score, array $extra = []): StudentAssessmentAnswer
    {
        return StudentAssessmentAnswer::create(array_merge([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => $seed['assessment']->id,
            'school_assessment_question_id' => $question->id,
            'answer_value' => $answerValue,
            'question_score' => $score,
            'status_answer' => 'submitted',
        ], $extra));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function reportRows(array $seed): array
    {
        $iterator = app(AbusoAnswerReportService::class)->rows([
            'mode' => 'school',
            'school_id' => $seed['partner']->id,
        ]);

        return iterator_to_array($iterator, false);
    }

    /**
     * Concatenate every XML part of an xlsx payload so tests can assert what
     * the real spreadsheet writer produced.
     */
    private function xlsxPayload(string $path): string
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);

        $blob = '';
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $blob .= (string) $zip->getFromIndex($index);
        }

        $zip->close();

        return $blob;
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function loadedSheet(string $path): array
    {
        return IOFactory::load($path)->getActiveSheet()->toArray(null, false, false, false);
    }

    private function reportXlsxPath(array $seed): string
    {
        $path = tempnam(sys_get_temp_dir(), 'abuso-xlsx-');

        app(AbusoXlsxStreamWriter::class)->write(
            app(AbusoAnswerReportService::class)->rows([
                'mode' => 'school',
                'school_id' => $seed['partner']->id,
            ]),
            $path
        );

        return $path;
    }

    private function seedAnsweredAssessment(): array
    {
        $seed = $this->seedData();

        // 1. MCQ correct: weight 2, score 2 -> Benar.
        $mcqCorrect = $this->addQuestion($seed, 'MCQ', [
            ['key' => 'A', 'correct' => true],
            ['key' => 'B', 'correct' => false],
        ], 2);
        $this->addAnswer($seed, $mcqCorrect, 'A', 2);

        // 2. MCMA partial: 2 correct keys, 1 selected, weight 2, score 1 -> Parsial.
        $mcmaPartial = $this->addQuestion($seed, 'MCMA', [
            ['key' => 'O1', 'correct' => true],
            ['key' => 'O2', 'correct' => true],
            ['key' => 'O3', 'correct' => false],
        ], 2);
        $this->addAnswer($seed, $mcmaPartial, ['O1'], 1);

        // 3. MCQ wrong: weight 2, score 0 -> Salah.
        $mcqWrong = $this->addQuestion($seed, 'MCQ', [
            ['key' => 'A', 'correct' => true],
            ['key' => 'B', 'correct' => false],
        ], 2);
        $this->addAnswer($seed, $mcqWrong, 'B', 0);

        // 4. Empty answer row: null value, score 0 -> Kosong.
        $empty = $this->addQuestion($seed, 'MCQ', [
            ['key' => 'A', 'correct' => true],
            ['key' => 'B', 'correct' => false],
        ], 2);
        $this->addAnswer($seed, $empty, null, 0);

        // 5. ESSAY answered but not graded -> Belum Dinilai.
        $essay = $this->addQuestion($seed, 'ESSAY', [], 5);
        $this->addAnswer($seed, $essay, 'Jawaban esai siswa', 0, [
            'grading_status' => 'pending',
        ]);

        return $seed;
    }

    public function test_rows_have_answer_only_columns_and_exact_statuses(): void
    {
        $seed = $this->seedAnsweredAssessment();

        $rows = $this->reportRows($seed);

        $this->assertCount(5, $rows);
        $this->assertSame(AbusoAnswerReportService::COLUMNS, array_keys($rows[0]));

        $byOrdinal = [];
        foreach ($rows as $row) {
            $byOrdinal[(int) $row['No Soal']] = $row;
        }

        $this->assertSame('Benar', $byOrdinal[1]['Status']);
        $this->assertSame('Parsial', $byOrdinal[2]['Status']);
        $this->assertSame('Salah', $byOrdinal[3]['Status']);
        $this->assertSame('Kosong', $byOrdinal[4]['Status']);
        $this->assertSame('Belum Dinilai', $byOrdinal[5]['Status']);

        $this->assertSame('A', $byOrdinal[1]['Kunci Jawaban']);
        $this->assertSame('A', $byOrdinal[1]['Jawaban Siswa']);
        $this->assertSame('O1', $byOrdinal[2]['Jawaban Siswa']);
        $this->assertSame('O1, O2', $byOrdinal[2]['Kunci Jawaban']);
        $this->assertSame('', $byOrdinal[4]['Jawaban Siswa']);
        $this->assertSame('', $byOrdinal[5]['Kunci Jawaban']);

        $this->assertSame('SMA Abuso Test', $byOrdinal[1]['Sekolah']);
        $this->assertSame('12345678', $byOrdinal[1]['NPSN']);
        $this->assertSame('Matematika', $byOrdinal[1]['Mapel']);
        $this->assertSame('10-A', $byOrdinal[1]['Kelas']);
        $this->assertSame('2026/2027', $byOrdinal[1]['Tahun Ajaran']);
        $this->assertSame('Guru Abuso', $byOrdinal[1]['Guru']);
        $this->assertSame('Siswa Abuso', $byOrdinal[1]['Nama Siswa']);
        $this->assertSame('99887766', $byOrdinal[1]['NISN']);
        $this->assertNotSame('', $byOrdinal[1]['Diperbarui']);

        $serialized = json_encode($rows);
        $this->assertStringNotContainsString(self::SENTINEL_QUESTION_TEXT, $serialized);
    }

    public function test_groups_report_counts_for_every_mode(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $service = app(AbusoAnswerReportService::class);

        $schoolGroups = $service->groups(['mode' => 'school']);
        $this->assertCount(1, $schoolGroups);
        $this->assertSame('school:'.$seed['partner']->id, $schoolGroups[0]['key']);
        $this->assertSame('SMA Abuso Test', $schoolGroups[0]['name']);
        $this->assertSame('NPSN 12345678', $schoolGroups[0]['subtitle']);
        $this->assertNull($schoolGroups[0]['group_id']);
        $this->assertSame(1, $schoolGroups[0]['assessment_count']);
        $this->assertSame(1, $schoolGroups[0]['student_count']);
        $this->assertSame(5, $schoolGroups[0]['answer_count']);

        $subjectGroups = $service->groups(['mode' => 'subject', 'school_id' => $seed['partner']->id]);
        $this->assertCount(1, $subjectGroups);
        $this->assertSame('subject:'.$seed['partner']->id.':'.$seed['mapel']->id, $subjectGroups[0]['key']);
        $this->assertSame('Matematika', $subjectGroups[0]['name']);
        $this->assertSame($seed['mapel']->id, $subjectGroups[0]['group_id']);

        $classGroups = $service->groups(['mode' => 'class', 'school_id' => $seed['partner']->id]);
        $this->assertCount(1, $classGroups);
        $this->assertSame('10-A', $classGroups[0]['name']);
        $this->assertSame('SMA Abuso Test • 2026/2027', $classGroups[0]['subtitle']);
        $this->assertSame($seed['class']->id, $classGroups[0]['group_id']);

        $teacherGroups = $service->groups(['mode' => 'teacher', 'school_id' => $seed['partner']->id]);
        $this->assertCount(1, $teacherGroups);
        $this->assertSame('Guru Abuso', $teacherGroups[0]['name']);
        $this->assertSame($seed['teacher']->id, $teacherGroups[0]['group_id']);

        // The per-group scope must resolve exactly the same rows.
        $scoped = iterator_to_array($service->rows($subjectGroups[0]['scope']), false);
        $this->assertCount(5, $scoped);

        // Search filters by group display name only.
        $this->assertCount(0, $service->groups(['mode' => 'subject', 'search' => 'Biologi']));
        $this->assertCount(1, $service->groups(['mode' => 'subject', 'search' => 'Matem']));
    }

    public function test_options_endpoint_lists_school_mapel_class_and_guru_teacher(): void
    {
        $seed = $this->seedAnsweredAssessment();

        $this->actingAs($seed['admin']);

        $response = $this->getJson('/lms/administrator/abuso/options');

        $response->assertOk();
        $response->assertJsonPath('schools.0.id', $seed['partner']->id);
        $response->assertJsonPath('schools.0.nama_sekolah', 'SMA Abuso Test');
        $response->assertJsonPath('mapel.0.name', 'Matematika');
        $response->assertJsonPath('classes.0.name', '10-A');
        $response->assertJsonPath('teachers.0.id', $seed['teacher']->id);
        $response->assertJsonPath('teachers.0.name', 'Guru Abuso');
    }

    public function test_admin_gets_200_but_guru_and_admin_sekolah_get_403(): void
    {
        $seed = $this->seedAnsweredAssessment();

        $this->actingAs($seed['admin']);
        $this->getJson('/lms/administrator/abuso/data')
            ->assertOk()
            ->assertJsonPath('mode', 'school')
            ->assertJsonPath('summary.group_count', 1)
            ->assertJsonPath('summary.answer_count', 5)
            ->assertJsonPath('pagination.total', 1);

        $this->actingAs($seed['teacher']);
        $this->getJson('/lms/administrator/abuso/data')->assertForbidden();

        $adminSekolah = UserAccount::create([
            'email' => 'abuso-admin-sekolah@test.id',
            'password' => 'secret',
            'no_hp' => '0811111104',
            'role' => 'Admin Sekolah',
        ]);

        $this->withoutMiddleware(CheckSchoolContract::class);
        $this->actingAs($adminSekolah);
        $this->getJson('/lms/administrator/abuso/data')->assertForbidden();
    }

    public function test_export_combined_xlsx_and_individual_zip(): void
    {
        $seed = $this->seedAnsweredAssessment();

        $this->actingAs($seed['admin']);

        $combined = $this->get('/lms/administrator/abuso/export?mode=school&format=combined');
        $combined->assertOk();
        $this->assertStringContainsString('ABUSO', (string) $combined->headers->get('content-disposition'));
        $combinedPath = $combined->baseResponse->getFile()->getPathname();
        $this->assertFileExists($combinedPath);
        $this->assertNotEmpty(IOFactory::load($combinedPath)->getActiveSheet()->toArray(null, false, false, false));

        $individual = $this->get('/lms/administrator/abuso/export?mode=school&format=individual');
        $individual->assertOk();
        $individual->assertHeader('content-type', 'application/zip');
        $this->assertStringContainsString('ABUSO', (string) $individual->headers->get('content-disposition'));

        $zipPath = $individual->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);

        $entryName = 'ABUSO-school-SMA-Abuso-Test.xlsx';
        $inner = $zip->getFromName($entryName);
        $zip->close();

        $this->assertNotFalse($inner, 'the zip must contain the per-group xlsx');

        $innerPath = tempnam(sys_get_temp_dir(), 'abuso-inner-');
        file_put_contents($innerPath, $inner);
        $innerZip = new ZipArchive;
        $this->assertTrue($innerZip->open($innerPath) === true);
        $this->assertNotFalse($innerZip->locateName('xl/workbook.xml'));
        $innerZip->close();

        @unlink($innerPath);
        @unlink($zipPath);
        @unlink($combinedPath);

        // The frontend sends the active search term on the top export buttons.
        $searched = $this->get('/lms/administrator/abuso/export?mode=subject&search=Matem&format=combined');
        $searched->assertOk();
        @unlink($searched->baseResponse->getFile()->getPathname());

        $this->getJson('/lms/administrator/abuso/export?mode=subject&search=Biologi&format=combined')->assertStatus(422);
    }

    public function test_xlsx_payload_contains_answers_but_no_question_text(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $path = $this->reportXlsxPath($seed);

        // PhpSpreadsheet reads the hand-built package: Excel-compatible.
        $sheet = $this->loadedSheet($path);
        $this->assertSame(AbusoAnswerReportService::COLUMNS, $sheet[0]);
        $this->assertCount(6, $sheet);

        $serialized = json_encode($sheet);
        $this->assertStringContainsString('Siswa Abuso', $serialized);
        $this->assertStringContainsString('Parsial', $serialized);
        $this->assertStringNotContainsString(self::SENTINEL_QUESTION_TEXT, $serialized);

        // And the raw package does not carry the question text either.
        $blob = $this->xlsxPayload($path);
        $this->assertStringNotContainsString(self::SENTINEL_QUESTION_TEXT, $blob);

        @unlink($path);
    }

    public function test_formula_leading_strings_are_written_as_literal_text(): void
    {
        $seed = $this->seedData();

        StudentProfile::where('user_id', $seed['student']->id)->update(['nama_lengkap' => '=1+1']);

        $question = $this->addQuestion($seed, 'MCQ', [
            ['key' => 'A', 'correct' => true],
            ['key' => 'B', 'correct' => false],
        ], 2);

        $this->addAnswer($seed, $question, '=HYPERLINK("http://evil.example","klik")', 0);

        $path = $this->reportXlsxPath($seed);
        $blob = $this->xlsxPayload($path);

        $this->assertStringNotContainsString('<f>', $blob);
        $this->assertStringNotContainsString('<hyperlink', $blob);
        $this->assertStringContainsString('=1+1', $blob);
        $this->assertStringContainsString('=HYPERLINK(', $blob);

        $serialized = json_encode($this->loadedSheet($path));
        $this->assertStringContainsString('=1+1', $serialized);
        $this->assertStringContainsString('=HYPERLINK(', $serialized);

        @unlink($path);
    }

    public function test_sheet_has_bold_header_frozen_top_row_and_autofilter(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $path = $this->reportXlsxPath($seed);

        $blob = $this->xlsxPayload($path);

        $this->assertStringContainsString('<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>', $blob);
        $this->assertStringContainsString('<autoFilter ref="A1:T6"/>', $blob);
        $this->assertStringContainsString('<c r="A1" s="1" t="inlineStr">', $blob);
        $this->assertStringContainsString('<font><b/>', $blob);

        $worksheet = IOFactory::load($path)->getActiveSheet();
        $this->assertSame('A2', $worksheet->getFreezePane());
        $this->assertSame('A1:T6', $worksheet->getAutoFilter()->getRange());

        @unlink($path);
    }

    public function test_streaming_writer_keeps_memory_bounded_for_large_row_sets(): void
    {
        $columns = AbusoAnswerReportService::COLUMNS;
        $numericColumns = ['No Soal', 'Skor', 'Bobot'];

        $rows = (function () use ($columns, $numericColumns) {
            for ($index = 1; $index <= 20000; $index++) {
                $row = [];

                foreach ($columns as $position => $column) {
                    if (in_array($column, $numericColumns, true)) {
                        $row[$column] = $index;
                    } elseif ($position === 0) {
                        $row[$column] = 'SMA Streaming '.($index % 50);
                    } else {
                        $row[$column] = 'nilai-'.$index.'-'.$column;
                    }
                }

                yield $row;
            }
        })();

        $path = tempnam(sys_get_temp_dir(), 'abuso-memory-');

        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }

        $before = memory_get_peak_usage(true);

        app(AbusoXlsxStreamWriter::class)->write($rows, $path);

        $increase = memory_get_peak_usage(true) - $before;

        $this->assertLessThan(64 * 1024 * 1024, $increase, 'streaming writer must not retain rows');
        $this->assertGreaterThan(0, (int) filesize($path));

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $this->assertNotFalse($zip->locateName('xl/workbook.xml'));
        $this->assertNotFalse($zip->locateName('xl/worksheets/sheet1.xml'));
        $zip->close();

        @unlink($path);
    }

    public function test_groups_with_zero_answers_are_excluded_and_cannot_be_exported(): void
    {
        $seed = $this->seedAnsweredAssessment();

        $emptySchool = SchoolPartner::create([
            'nama_sekolah' => 'SMA Tanpa Jawaban',
            'npsn' => '87654321',
            'kepsek_id' => $seed['admin']->id,
            'jenjang_sekolah' => 'SMA',
        ]);

        SchoolAssessment::create([
            'user_id' => $seed['teacher']->id,
            'school_partner_id' => $emptySchool->id,
            'school_class_id' => $seed['class']->id,
            'mapel_id' => $seed['mapel']->id,
            'assessment_type_id' => $seed['type']->id,
            'assessment_category' => 'main',
            'title' => 'Assessment Tanpa Jawaban',
            'semester' => 1,
            'duration' => 60,
            'start_date' => now()->subDay(),
            'end_date' => now()->addDay(),
        ]);

        $groups = app(AbusoAnswerReportService::class)->groups(['mode' => 'school']);

        $this->assertCount(1, $groups);
        $this->assertSame('school:'.$seed['partner']->id, $groups[0]['key']);
        $this->assertNotSame((int) $emptySchool->id, $groups[0]['school_id']);

        // Same guarantee in every sub-mode.
        $this->assertCount(1, app(AbusoAnswerReportService::class)->groups(['mode' => 'subject']));
        $this->assertCount(1, app(AbusoAnswerReportService::class)->groups(['mode' => 'class']));
        $this->assertCount(1, app(AbusoAnswerReportService::class)->groups(['mode' => 'teacher']));

        $this->actingAs($seed['admin']);

        $this->getJson('/lms/administrator/abuso/export?mode=school&school_id='.$emptySchool->id)
            ->assertStatus(422);

        $this->getJson('/lms/administrator/abuso/data?mode=school&school_id='.$emptySchool->id)
            ->assertOk()
            ->assertJsonPath('summary.group_count', 0)
            ->assertJsonCount(0, 'groups');
    }

    public function test_essay_status_follows_the_admin_classifier_order(): void
    {
        $seed = $this->seedData();

        // Legacy ESSAY: score 0, grading_status NULL -> pending review.
        $legacy = $this->addQuestion($seed, 'ESSAY', [], 5);
        $this->addAnswer($seed, $legacy, 'Jawaban esai legacy', 0);

        // Stale 'pending' but a numeric partial score -> Parsial.
        $partial = $this->addQuestion($seed, 'ESSAY', [], 5);
        $this->addAnswer($seed, $partial, 'Jawaban esai parsial', 4, ['grading_status' => 'pending']);

        // Stale 'pending' but a full numeric score -> Benar.
        $full = $this->addQuestion($seed, 'ESSAY', [], 5);
        $this->addAnswer($seed, $full, 'Jawaban esai penuh', 5, ['grading_status' => 'pending']);

        $byOrdinal = [];
        foreach ($this->reportRows($seed) as $row) {
            $byOrdinal[(int) $row['No Soal']] = $row;
        }

        $this->assertSame('Belum Dinilai', $byOrdinal[1]['Status']);
        $this->assertSame('Parsial', $byOrdinal[2]['Status']);
        $this->assertSame('Benar', $byOrdinal[3]['Status']);
    }

    public function test_export_with_empty_scope_returns_422(): void
    {
        $seed = $this->seedAnsweredAssessment();

        $this->actingAs($seed['admin']);

        $this->getJson('/lms/administrator/abuso/export?mode=school&school_id=999999')
            ->assertStatus(422);
    }
}
