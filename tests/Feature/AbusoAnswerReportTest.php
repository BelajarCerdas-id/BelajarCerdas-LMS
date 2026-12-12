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
use App\Models\SchoolAssessmentComposition;
use App\Models\SchoolAssessmentQuestion;
use App\Models\SchoolAssessmentType;
use App\Models\SchoolClass;
use App\Models\SchoolPartner;
use App\Models\SchoolStaffProfile;
use App\Models\StudentAssessmentAnswer;
use App\Models\StudentAssessmentComposition;
use App\Models\StudentProfile;
use App\Models\SubBab;
use App\Models\UserAccount;
use App\Services\LMS\Abuso\AbusoAnswerReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
    private function addQuestion(
        array $seed,
        string $type,
        array $options,
        float $weight,
        ?int $sacId = null,
        ?SchoolAssessment $assessment = null
    ): SchoolAssessmentQuestion {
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
            'school_assessment_id' => ($assessment ?? $seed['assessment'])->id,
            'question_bank_id' => $bank->id,
            'question_weight' => $weight,
            'sac_id' => $sacId,
        ]);
    }

    private function addAnswer(
        array $seed,
        SchoolAssessmentQuestion $question,
        $answerValue,
        float $score,
        array $extra = [],
        ?SchoolAssessment $assessment = null
    ): StudentAssessmentAnswer {
        return StudentAssessmentAnswer::create(array_merge([
            'student_id' => $seed['student']->id,
            'school_assessment_id' => ($assessment ?? $seed['assessment'])->id,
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
    private function loadedSheet(string $path, string $sheetName = 'Raw Data'): array
    {
        return IOFactory::load($path)->getSheetByName($sheetName)->toArray(null, false, false, false);
    }

    private function xlsxPart(string $path, string $part): string
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $contents = $zip->getFromName($part);
        $zip->close();

        $this->assertNotFalse($contents, 'missing xlsx part: '.$part);

        return (string) $contents;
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

        // Display columns and their order stay exact; the writer-only meta
        // keys follow them and are never part of the display contract.
        $displayKeys = array_values(array_filter(
            array_keys($rows[0]),
            fn ($key) => ! str_starts_with((string) $key, '__')
        ));

        $this->assertSame(AbusoAnswerReportService::COLUMNS, $displayKeys);
        $this->assertSame(
            ['__assessment_id', '__student_id', '__question_id'],
            array_values(array_filter(array_keys($rows[0]), fn ($key) => str_starts_with((string) $key, '__')))
        );
        $this->assertSame($seed['assessment']->id, $rows[0]['__assessment_id']);
        $this->assertSame($seed['student']->id, $rows[0]['__student_id']);
        $this->assertIsInt($rows[0]['__question_id']);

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

        $tmpDir = storage_path('app/tmp');
        if (! is_dir($tmpDir)) {
            @mkdir($tmpDir, 0775, true);
        }

        $staleFile = $tmpDir.DIRECTORY_SEPARATOR.'abuso-stale-'.uniqid().'.xlsx';
        $freshFile = $tmpDir.DIRECTORY_SEPARATOR.'abuso-fresh-'.uniqid().'.zip';

        file_put_contents($staleFile, 'stale');
        file_put_contents($freshFile, 'fresh');
        touch($staleFile, now()->subHours(3)->getTimestamp());
        touch($freshFile, now()->getTimestamp());

        $combined = $this->get('/lms/administrator/abuso/export?mode=school&format=combined');
        $combined->assertOk();

        // Opportunistic cleanup: >2h old files are stale, fresh ones stay.
        $this->assertFileDoesNotExist($staleFile);
        $this->assertFileExists($freshFile);
        @unlink($freshFile);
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
        $innerWorkbook = (string) $innerZip->getFromName('xl/workbook.xml');
        $this->assertStringContainsString('name="Dashboard"', $innerWorkbook);
        $this->assertStringContainsString('name="ABUSO"', $innerWorkbook);
        $this->assertStringContainsString('name="Raw Data"', $innerWorkbook);
        $this->assertStringContainsString('name="Lists"', $innerWorkbook);
        $this->assertStringContainsString('state="hidden"', $innerWorkbook);
        $this->assertNotFalse($innerZip->locateName('xl/worksheets/sheet4.xml'));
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
        $sheet = $this->loadedSheet($path, 'Raw Data');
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

        $rawPart = $this->xlsxPart($path, 'xl/worksheets/sheet3.xml');
        $abusoPart = $this->xlsxPart($path, 'xl/worksheets/sheet2.xml');
        $dashboardPart = $this->xlsxPart($path, 'xl/worksheets/sheet1.xml');

        // The dashboard is the only sheet allowed to carry formulas.
        $this->assertStringContainsString('<f>', $dashboardPart);
        $this->assertStringNotContainsString('<f>', $rawPart);
        $this->assertStringNotContainsString('<f>', $abusoPart);

        $this->assertStringNotContainsString('<hyperlink', $this->xlsxPayload($path));
        $this->assertStringContainsString('=1+1', $rawPart);
        $this->assertStringContainsString('=HYPERLINK(', $rawPart);

        $serialized = json_encode($this->loadedSheet($path, 'Raw Data'));
        $this->assertStringContainsString('=1+1', $serialized);
        $this->assertStringContainsString('=HYPERLINK(', $serialized);

        @unlink($path);
    }

    public function test_sheet_has_bold_header_frozen_top_row_and_autofilter(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $path = $this->reportXlsxPath($seed);

        $rawPart = $this->xlsxPart($path, 'xl/worksheets/sheet3.xml');

        $this->assertStringContainsString('<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>', $rawPart);
        $this->assertStringContainsString('<autoFilter ref="A1:T6"/>', $rawPart);
        $this->assertStringContainsString('<c r="A1" s="1" t="inlineStr">', $rawPart);
        $this->assertStringContainsString('<font><b/>', $this->xlsxPart($path, 'xl/styles.xml'));

        $worksheet = IOFactory::load($path)->getSheetByName('Raw Data');
        $this->assertSame('A2', $worksheet->getFreezePane());
        $this->assertSame('A1:T6', $worksheet->getAutoFilter()->getRange());

        @unlink($path);
    }

    public function test_workbook_has_three_visible_sheets_and_hidden_lists_in_order(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $path = $this->reportXlsxPath($seed);

        $spreadsheet = IOFactory::load($path);

        $this->assertSame(['Dashboard', 'ABUSO', 'Raw Data', 'Lists'], $spreadsheet->getSheetNames());
        $this->assertSame('Dashboard', $spreadsheet->getActiveSheet()->getTitle());
        $this->assertSame('visible', $spreadsheet->getSheetByName('Dashboard')->getSheetState());
        $this->assertSame('visible', $spreadsheet->getSheetByName('ABUSO')->getSheetState());
        $this->assertSame('visible', $spreadsheet->getSheetByName('Raw Data')->getSheetState());
        $this->assertSame('hidden', $spreadsheet->getSheetByName('Lists')->getSheetState());

        $workbook = $this->xlsxPart($path, 'xl/workbook.xml');
        $this->assertStringContainsString('<calcPr calcId="191029" fullCalcOnLoad="1"/>', $workbook);
        $this->assertStringContainsString('name="Lists" sheetId="4" r:id="rId4" state="hidden"', $workbook);

        $contentTypes = $this->xlsxPart($path, '[Content_Types].xml');
        foreach ([1, 2, 3, 4] as $sheetNumber) {
            $this->assertStringContainsString('/xl/worksheets/sheet'.$sheetNumber.'.xml', $contentTypes);
        }

        @unlink($path);
    }

    public function test_dashboard_has_filters_validations_formulas_and_data_bars(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $path = $this->reportXlsxPath($seed);
        $dashboard = $this->xlsxPart($path, 'xl/worksheets/sheet1.xml');

        // Filter area: labels A4:A8 and yellow dropdown cells B4:B8 defaulting to All.
        $labels = ['Sekolah', 'Mapel', 'Kelas', 'Guru', 'Assessment'];
        foreach ($labels as $index => $label) {
            $row = 4 + $index;
            $this->assertStringContainsString('<c r="A'.$row.'" s="4" t="inlineStr"><is><t xml:space="preserve">'.$label.'</t>', $dashboard);
            $this->assertStringContainsString('<c r="B'.$row.'" s="5" t="inlineStr"><is><t xml:space="preserve">All</t>', $dashboard);
        }

        // Five list validations sourced from workbook-level defined names: Excel
        // refuses a direct cross-sheet range here.
        $this->assertStringContainsString('<dataValidations count="5">', $dashboard);
        $this->assertStringContainsString('type="list"', $dashboard);
        $this->assertStringContainsString('sqref="B4"', $dashboard);
        $this->assertStringContainsString('sqref="B8"', $dashboard);
        $this->assertSame(5, substr_count($dashboard, 'showDropDown="0"'));

        preg_match('/<dataValidations count="5">(.*?)<\/dataValidations>/s', $dashboard, $validations);
        $this->assertNotEmpty($validations);

        foreach (['ABUSO_Sekolah', 'ABUSO_Mapel', 'ABUSO_Kelas', 'ABUSO_Guru', 'ABUSO_Assessment'] as $definedName) {
            $this->assertStringContainsString('<formula1>'.$definedName.'</formula1>', $validations[1]);
        }

        $this->assertStringNotContainsString('Lists!$', $validations[1]);

        // Workbook-level defined names (after <sheets>, before <calcPr>).
        $workbook = $this->xlsxPart($path, 'xl/workbook.xml');
        $expectedDefinedNames = [
            'ABUSO_Sekolah' => 'Lists!$A$2:$A$3',
            'ABUSO_Mapel' => 'Lists!$B$2:$B$3',
            'ABUSO_Kelas' => 'Lists!$C$2:$C$3',
            'ABUSO_Guru' => 'Lists!$D$2:$D$3',
            'ABUSO_Assessment' => 'Lists!$E$2:$E$3',
        ];

        foreach ($expectedDefinedNames as $name => $range) {
            $this->assertStringContainsString(
                '<definedName name="'.$name.'">'.$range.'</definedName>',
                $workbook
            );
        }

        $this->assertMatchesRegularExpression(
            '/<\/sheets><definedNames>.*<\/definedNames><calcPr calcId="191029" fullCalcOnLoad="1"\/>/',
            $workbook
        );

        // KPI formulas over Raw Data, filtered through B4:B8.
        $this->assertMatchesRegularExpression('/<c r="B11"[^>]*><f>COUNTIFS\(/', $dashboard);
        $this->assertStringContainsString("'Raw Data'!\$A\$2:\$A\$6", $dashboard);
        $this->assertStringContainsString('IF($B$4=&quot;All&quot;,&quot;*&quot;,$B$4)', $dashboard);

        foreach ([12, 13, 14, 15, 16] as $row) {
            $this->assertMatchesRegularExpression('/<c r="B'.$row.'"[^>]*><f>COUNTIFS\(/', $dashboard);
        }

        // Status is COLUMNS[16], i.e. Raw Data column Q.
        $this->assertStringContainsString("'Raw Data'!\$Q\$2:\$Q\$6", $dashboard);
        $this->assertStringContainsString('&quot;Benar&quot;)', $dashboard);
        $this->assertStringContainsString('&quot;Belum Dinilai&quot;)', $dashboard);

        $this->assertStringContainsString('<c r="B17" s="22"><f>IFERROR(B12/B11,0)</f></c>', $dashboard);

        foreach ([21, 22, 23, 24, 25] as $row) {
            $this->assertMatchesRegularExpression('/<c r="B'.$row.'"[^>]*><f>COUNTIFS\(/', $dashboard);
            $this->assertStringContainsString('<c r="C'.$row.'" s="8"><f>IFERROR(B'.$row.'/$B$11,0)</f></c>', $dashboard);
        }

        // Formula cells must not carry cached values.
        preg_match('/<c r="B11"[^>]*>.*?<\/c>/s', $dashboard, $match);
        $this->assertStringNotContainsString('<v>', $match[0]);

        $this->assertStringContainsString('type="dataBar"', $dashboard);
        $this->assertStringContainsString('sqref="B12:B16"', $dashboard);
        $this->assertStringContainsString('sqref="B21:B25"', $dashboard);
        $this->assertStringContainsString('<cfvo type="min"/>', $dashboard);
        $this->assertStringContainsString('<cfvo type="max"/>', $dashboard);
        $this->assertStringNotContainsString('<cfvo type="min" val=', $dashboard);
        $this->assertStringNotContainsString('<cfvo type="max" val=', $dashboard);

        // Yellow filter fill and the green/red/amber/gray/blue status fills.
        $styles = $this->xlsxPart($path, 'xl/styles.xml');
        foreach (['FFFFF2CC', 'FFC6EFCE', 'FFFFC7CE', 'FFFFEB9C', 'FFF2F2F2', 'FFDDEBF7'] as $colour) {
            $this->assertStringContainsString('<fgColor rgb="'.$colour.'"/>', $styles);
        }

        $sheet = IOFactory::load($path)->getSheetByName('Dashboard');
        $rows = $sheet->toArray(null, false, false, false);
        $this->assertSame(['Sekolah', 'All'], [$rows[3][0], $rows[3][1]]);
        $this->assertSame('Total Jawaban', $rows[10][0]);
        $this->assertStringStartsWith('=COUNTIFS(', (string) $sheet->getCell('B11')->getValue());
        $this->assertSame('=IFERROR(B12/B11,0)', $sheet->getCell('B17')->getValue());
        $this->assertStringContainsString("'Raw Data'!\$Q\$2", (string) $sheet->getCell('B12')->getValue());

        $this->assertSame('ABUSO_Sekolah', $sheet->getDataValidation('B4')->getFormula1());
        $this->assertSame('ABUSO_Mapel', $sheet->getDataValidation('B5')->getFormula1());
        $this->assertSame('ABUSO_Kelas', $sheet->getDataValidation('B6')->getFormula1());
        $this->assertSame('ABUSO_Guru', $sheet->getDataValidation('B7')->getFormula1());
        $this->assertSame('ABUSO_Assessment', $sheet->getDataValidation('B8')->getFormula1());

        $definedNameNames = array_map(
            fn ($definedName) => $definedName->getName(),
            $sheet->getParent()->getDefinedNames()
        );
        sort($definedNameNames);
        $this->assertSame(
            ['ABUSO_Assessment', 'ABUSO_Guru', 'ABUSO_Kelas', 'ABUSO_Mapel', 'ABUSO_Sekolah'],
            $definedNameNames
        );

        @unlink($path);
    }

    public function test_abuso_sheet_groups_by_assessment_with_icons_and_aligned_questions(): void
    {
        $seed = $this->seedData();
        $main = $seed['assessment'];

        $second = UserAccount::create([
            'email' => 'abuso-student-two@test.id',
            'password' => 'secret',
            'no_hp' => '0811111105',
            'role' => 'Siswa',
        ]);

        StudentProfile::create([
            'user_id' => $second->id,
            'nama_lengkap' => 'Siswa Dua',
            'personal_email' => 'abuso-student-two@test.id',
            'enrollment_type' => 'B2B',
            'school_partner_id' => $seed['partner']->id,
            'nisn' => '11223344',
        ]);

        $compositionA = SchoolAssessmentComposition::create([
            'school_assessment_id' => $main->id,
            'composition_name' => 'Paket A',
        ]);

        $compositionB = SchoolAssessmentComposition::create([
            'school_assessment_id' => $main->id,
            'composition_name' => 'Paket B',
        ]);

        $mcqCorrect = [['key' => 'A', 'correct' => true], ['key' => 'B', 'correct' => false]];

        // Student one is offered qA1/qA2 only.
        $qA1 = $this->addQuestion($seed, 'MCQ', $mcqCorrect, 2, $compositionA->id);
        $qA2 = $this->addQuestion($seed, 'MCQ', $mcqCorrect, 2, $compositionA->id);

        // Student two is offered a disjoint qB1/qB2 set from another paket.
        $qB1 = $this->addQuestion($seed, 'MCMA', [
            ['key' => 'O1', 'correct' => true],
            ['key' => 'O2', 'correct' => true],
            ['key' => 'O3', 'correct' => false],
        ], 2, $compositionB->id);
        $qB2 = $this->addQuestion($seed, 'MCQ', $mcqCorrect, 2, $compositionB->id);

        StudentAssessmentComposition::create([
            'school_assessment_id' => $main->id,
            'sac_id' => $compositionA->id,
            'user_id' => $seed['student']->id,
        ]);

        StudentAssessmentComposition::create([
            'school_assessment_id' => $main->id,
            'sac_id' => $compositionB->id,
            'user_id' => $second->id,
        ]);

        // Student one: Benar + Salah.
        $this->addAnswer($seed, $qA1, 'A', 2);
        $this->addAnswer($seed, $qA2, 'B', 0);

        // Student two: Parsial + Benar.
        $this->addAnswer($seed, $qB1, ['O1'], 1, ['student_id' => $second->id]);
        $this->addAnswer($seed, $qB2, 'A', 2, ['student_id' => $second->id]);

        $path = $this->reportXlsxPath($seed);

        $abuso = IOFactory::load($path)->getSheetByName('ABUSO');
        $rows = $abuso->toArray(null, false, false, false);

        $this->assertSame(
            'Assessment: UTS Abuso | Sekolah: SMA Abuso Test | Mapel: Matematika | Kelas: 10-A | Guru: Guru Abuso',
            $rows[3][0]
        );

        $this->assertSame(
            ['No', 'Nama Siswa', 'NISN', 'S1', 'S2', 'S3', 'S4', 'Benar', 'Salah', 'Parsial', 'Kosong', 'Belum', 'Skor', 'Bobot', '%'],
            $rows[4]
        );

        // Question columns are aligned by question id (union sorted ascending):
        // student one fills S1/S2, student two fills S3/S4 and leaves S1/S2 blank.
        // Values are numeric: Benar 1, Salah 0, Parsial 0.5.
        $this->assertSame(1, $rows[5][3]);
        $this->assertSame(0, $rows[5][4]);
        $this->assertNull($rows[5][5]);
        $this->assertNull($rows[5][6]);
        $this->assertSame(1, $rows[5][7]);
        $this->assertSame(1, $rows[5][8]);
        $this->assertEquals(2, $rows[5][12]);
        $this->assertEquals(4, $rows[5][13]);
        $this->assertEquals(0.5, $rows[5][14]);

        $this->assertNull($rows[6][3]);
        $this->assertNull($rows[6][4]);
        $this->assertEquals(0.5, $rows[6][5]);
        $this->assertSame(1, $rows[6][6]);
        $this->assertSame(1, $rows[6][7]);
        $this->assertSame(0, $rows[6][8]);
        $this->assertSame(1, $rows[6][9]);
        $this->assertEquals(3, $rows[6][12]);
        $this->assertEquals(0.75, $rows[6][14]);

        // Exam total row, then a blank separator row.
        $this->assertSame('TOTAL', $rows[7][1]);
        $this->assertSame(2, $rows[7][7]);
        $this->assertSame(1, $rows[7][8]);
        $this->assertSame(1, $rows[7][9]);
        $this->assertEquals(5, $rows[7][12]);
        $this->assertEquals(8, $rows[7][13]);
        $this->assertEquals(0.625, $rows[7][14]);

        $abusoPart = $this->xlsxPart($path, 'xl/worksheets/sheet2.xml');

        // Numeric cells keep the status fills: green benar, red salah, amber parsial.
        $this->assertStringContainsString('<c r="D6" s="9"><v>1</v></c>', $abusoPart);
        $this->assertStringContainsString('<c r="E6" s="10"><v>0</v></c>', $abusoPart);
        $this->assertStringContainsString('<c r="F7" s="11"><v>0.5</v></c>', $abusoPart);
        $this->assertStringNotContainsString('<c r="F6"', $abusoPart);
        $this->assertStringNotContainsString('<c r="D7"', $abusoPart);

        // The section row merges across the full block width and abuso has no formulas.
        $this->assertSame(['A4:O4'], array_values($abuso->getMergeCells()));
        $this->assertStringContainsString('<mergeCells count="1"><mergeCell ref="A4:O4"/></mergeCells>', $abusoPart);
        $this->assertStringNotContainsString('<f>', $abusoPart);
        $this->assertStringNotContainsString(self::SENTINEL_QUESTION_TEXT, $abusoPart);

        @unlink($path);
    }

    public function test_abuso_question_cells_use_numeric_values_with_colours(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $path = $this->reportXlsxPath($seed);

        $abuso = IOFactory::load($path)->getSheetByName('ABUSO');
        $rows = $abuso->toArray(null, false, false, false);

        // seedAnsweredAssessment creates Benar, Parsial, Salah, Kosong, Belum in id order.
        // Numeric mapping: 1, 0.5, 0, 0, and a blank cell for Belum Dinilai.
        $this->assertSame([1, 0.5, 0, 0, null], array_slice($rows[5], 3, 5));

        $expected = [
            'D6' => ['C6EFCE', '006100'], // Benar green
            'E6' => ['FFEB9C', '9C6500'], // Parsial amber
            'F6' => ['FFC7CE', '9C0006'], // Salah red
            'G6' => ['F2F2F2', '7F7F7F'], // Kosong gray
        ];

        foreach ($expected as $cell => [$fill, $font]) {
            $this->assertSame($fill, $abuso->getStyle($cell)->getFill()->getStartColor()->getRGB(), $cell.' fill');
            $this->assertSame($font, $abuso->getStyle($cell)->getFont()->getColor()->getRGB(), $cell.' font');
        }

        $abusoPart = $this->xlsxPart($path, 'xl/worksheets/sheet2.xml');

        // Belum Dinilai is a blank cell, never a symbol.
        $this->assertStringNotContainsString('<c r="H6"', $abusoPart);

        foreach (['✓', '✗', '½', '○', '…'] as $symbol) {
            $this->assertStringNotContainsString($symbol, $abusoPart, 'ABUSO sheet must not contain icon '.$symbol);
        }

        $this->assertStringContainsString('<c r="D6" s="9"><v>1</v></c>', $abusoPart);
        $this->assertStringContainsString('<c r="E6" s="11"><v>0.5</v></c>', $abusoPart);
        $this->assertStringContainsString('<c r="F6" s="10"><v>0</v></c>', $abusoPart);
        $this->assertStringContainsString('<c r="G6" s="12"><v>0</v></c>', $abusoPart);

        // Essay question (S5, column H) gets the purple header style; S1 keeps
        // the normal header style. Its TOTAL percentage is light purple too.
        $this->assertStringContainsString('<c r="D5" s="14" t="inlineStr">', $abusoPart);
        $this->assertStringContainsString('<c r="H5" s="23" t="inlineStr">', $abusoPart);
        $this->assertSame('E4DFEC', $abuso->getStyle('H5')->getFill()->getStartColor()->getRGB());
        $this->assertSame('5B2C6F', $abuso->getStyle('H5')->getFont()->getColor()->getRGB());
        $this->assertSame('DDEBF7', $abuso->getStyle('D5')->getFill()->getStartColor()->getRGB());
        $this->assertStringContainsString('<c r="H7" s="24"><v>0</v></c>', $abusoPart);
        $this->assertStringContainsString('<c r="D7" s="8"><v>1</v></c>', $abusoPart);

        // Legend keeps the numeric map and documents the purple essay marker.
        $this->assertStringContainsString('Ungu = soal essay', (string) $rows[1][0]);
        $this->assertStringContainsString('1=Benar', (string) $rows[1][0]);

        @unlink($path);
    }

    public function test_abuso_sheet_separates_assessment_blocks_with_blank_rows(): void
    {
        $seed = $this->seedData();

        $first = $seed['assessment'];
        $second = SchoolAssessment::create([
            'user_id' => $seed['teacher']->id,
            'school_partner_id' => $seed['partner']->id,
            'school_class_id' => $seed['class']->id,
            'mapel_id' => $seed['mapel']->id,
            'assessment_type_id' => $seed['type']->id,
            'assessment_category' => 'remedial',
            'title' => 'Remedial Abuso',
            'semester' => 1,
            'duration' => 60,
            'start_date' => now()->subDay(),
            'end_date' => now()->addDay(),
        ]);

        $mcq = [['key' => 'A', 'correct' => true], ['key' => 'B', 'correct' => false]];

        $q1 = $this->addQuestion($seed, 'MCQ', $mcq, 2, null, $first);
        $q2 = $this->addQuestion($seed, 'MCQ', $mcq, 2, null, $second);

        $this->addAnswer($seed, $q1, 'A', 2, [], $first);
        $this->addAnswer($seed, $q2, 'B', 0, [], $second);

        $path = $this->reportXlsxPath($seed);

        $abuso = IOFactory::load($path)->getSheetByName('ABUSO');
        $rows = $abuso->toArray(null, false, false, false);

        // Block one: section 4, header 5, student 6, total 7, blank 8.
        $this->assertSame('Assessment: UTS Abuso | Sekolah: SMA Abuso Test | Mapel: Matematika | Kelas: 10-A | Guru: Guru Abuso', $rows[3][0]);
        $this->assertSame('TOTAL', $rows[6][1]);

        // Blank separator row between exams.
        $this->assertNull($rows[7][0]);
        $this->assertNull($rows[7][1]);

        // Block two starts on the next row.
        $this->assertSame('Assessment: Remedial Abuso | Sekolah: SMA Abuso Test | Mapel: Matematika | Kelas: 10-A | Guru: Guru Abuso', $rows[8][0]);
        $this->assertSame('TOTAL', $rows[11][1]);

        $this->assertSame(['A4:L4', 'A9:L9'], array_values($abuso->getMergeCells()));

        $abusoPart = $this->xlsxPart($path, 'xl/worksheets/sheet2.xml');
        $this->assertStringContainsString('<mergeCells count="2">', $abusoPart);

        @unlink($path);
    }

    public function test_abuso_total_row_shows_per_question_percentages(): void
    {
        $seed = $this->seedData();
        $main = $seed['assessment'];

        $students = [$seed['student']];

        for ($index = 2; $index <= 5; $index++) {
            $student = UserAccount::create([
                'email' => 'abuso-total-'.$index.'@test.id',
                'password' => 'secret',
                'no_hp' => '08111112'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                'role' => 'Siswa',
            ]);

            StudentProfile::create([
                'user_id' => $student->id,
                'nama_lengkap' => 'Siswa Total '.$index,
                'personal_email' => 'abuso-total-'.$index.'@test.id',
                'enrollment_type' => 'B2B',
                'school_partner_id' => $seed['partner']->id,
                'nisn' => '5500000'.$index,
            ]);

            $students[] = $student;
        }

        $composition = SchoolAssessmentComposition::create([
            'school_assessment_id' => $main->id,
            'composition_name' => 'Paket Total',
        ]);

        $mcq = [['key' => 'A', 'correct' => true], ['key' => 'B', 'correct' => false]];

        $q1 = $this->addQuestion($seed, 'MCQ', $mcq, 2, $composition->id);
        $q2 = $this->addQuestion($seed, 'MCQ', $mcq, 2, $composition->id);

        // Students 1-4 are offered both questions. Student 5 has no composition
        // row, so only the question it actually answered becomes visible.
        foreach (array_slice($students, 0, 4) as $student) {
            StudentAssessmentComposition::create([
                'school_assessment_id' => $main->id,
                'sac_id' => $composition->id,
                'user_id' => $student->id,
            ]);
        }

        // Q1: Benar, Parsial, Salah, Kosong, Belum Dinilai -> 1.5 / 4.
        $this->addAnswer($seed, $q1, 'A', 2, ['student_id' => $students[0]->id]);
        $this->addAnswer($seed, $q1, 'A', 1, ['student_id' => $students[1]->id]);
        $this->addAnswer($seed, $q1, 'B', 0, ['student_id' => $students[2]->id]);
        $this->addAnswer($seed, $q1, null, 0, ['student_id' => $students[3]->id]);
        $this->addAnswer($seed, $q1, 'A', 0, [
            'student_id' => $students[4]->id,
            'status_answer' => 'draft',
            'question_score' => null,
        ]);

        // Q2: student 5 is not offered it, so its blank cell must not reach the
        // denominator. 2 / 4 = 0.5 (a blank would have produced 2 / 5).
        $this->addAnswer($seed, $q2, 'A', 2, ['student_id' => $students[0]->id]);
        $this->addAnswer($seed, $q2, 'A', 2, ['student_id' => $students[1]->id]);
        $this->addAnswer($seed, $q2, 'B', 0, ['student_id' => $students[2]->id]);
        $this->addAnswer($seed, $q2, null, 0, ['student_id' => $students[3]->id]);

        $path = $this->reportXlsxPath($seed);

        $abuso = IOFactory::load($path)->getSheetByName('ABUSO');
        $rows = $abuso->toArray(null, false, false, false);

        // Legend documents the score map and how Belum Dinilai is handled.
        $this->assertSame(
            '1=Benar · 0.5=Parsial · 0=Salah/Kosong · kosong=Belum Dinilai · TOTAL % = rata-rata nilai soal (Belum Dinilai tidak dihitung) · Ungu = soal essay',
            $rows[1][0]
        );

        // Total row: q1 = 1.5/4, q2 = 2/4 (blank excluded), status counts,
        // Skor, Bobot and the overall % stay unchanged.
        $this->assertNotNull($rows[10][3]);
        $this->assertNotNull($rows[10][4]);
        $this->assertEquals(0.375, $rows[10][3]);
        $this->assertEquals(0.5, $rows[10][4]);
        $this->assertSame(3, $rows[10][5]);  // Benar
        $this->assertSame(2, $rows[10][6]);  // Salah
        $this->assertSame(1, $rows[10][7]);  // Parsial
        $this->assertSame(2, $rows[10][8]);  // Kosong
        $this->assertSame(1, $rows[10][9]);  // Belum
        $this->assertEquals(7, $rows[10][10]);   // Skor
        $this->assertEquals(18, $rows[10][11]);  // Bobot
        $this->assertEqualsWithDelta(7 / 18, (float) $rows[10][12], 0.000001);

        $this->assertSame('0.00%', $abuso->getStyle('D11')->getNumberFormat()->getFormatCode());
        $this->assertSame('0.00%', $abuso->getStyle('E11')->getNumberFormat()->getFormatCode());

        // Static computed numbers, never formulas.
        $abusoPart = $this->xlsxPart($path, 'xl/worksheets/sheet2.xml');
        $this->assertStringNotContainsString('<f>', $abusoPart);
        $this->assertStringContainsString('<c r="D11" s="8"><v>0.375</v></c>', $abusoPart);
        $this->assertStringContainsString('<c r="E11" s="8"><v>0.5</v></c>', $abusoPart);

        @unlink($path);
    }

    public function test_raw_data_has_exactly_the_display_columns_and_no_meta_keys(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $path = $this->reportXlsxPath($seed);

        $raw = $this->loadedSheet($path, 'Raw Data');
        $this->assertSame(AbusoAnswerReportService::COLUMNS, $raw[0]);
        $this->assertSame(20, count($raw[0]));
        $this->assertCount(6, $raw);

        $rawPart = $this->xlsxPart($path, 'xl/worksheets/sheet3.xml');

        foreach (['__assessment_id', '__student_id', '__question_id'] as $metaKey) {
            $this->assertStringNotContainsString($metaKey, $rawPart);
        }

        $this->assertStringContainsString('<autoFilter ref="A1:T6"/>', $rawPart);

        @unlink($path);
    }

    public function test_lists_sheet_is_sorted_with_all_first_and_feeds_the_dropdowns(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $path = $this->reportXlsxPath($seed);

        $lists = $this->loadedSheet($path, 'Lists');

        $this->assertSame(['Sekolah', 'Mapel', 'Kelas', 'Guru', 'Assessment'], $lists[0]);
        $this->assertSame(['All', 'SMA Abuso Test'], [$lists[1][0], $lists[2][0]]);
        $this->assertSame(['All', 'Matematika'], [$lists[1][1], $lists[2][1]]);
        $this->assertSame(['All', '10-A'], [$lists[1][2], $lists[2][2]]);
        $this->assertSame(['All', 'Guru Abuso'], [$lists[1][3], $lists[2][3]]);
        $this->assertSame(['All', 'UTS Abuso'], [$lists[1][4], $lists[2][4]]);

        @unlink($path);
    }

    public function test_workbook_package_is_valid_and_reads_every_sheet(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $path = $this->reportXlsxPath($seed);

        if (function_exists('exec')) {
            $output = [];
            $exitCode = 0;
            @exec('unzip -t '.escapeshellarg($path).' 2>&1', $output, $exitCode);

            if ($output !== []) {
                $this->assertSame(0, $exitCode, implode("\n", $output));
            }
        }

        $spreadsheet = IOFactory::load($path);

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $this->assertGreaterThanOrEqual(1, $sheet->getHighestRow());
            $this->assertNotSame('', (string) $sheet->getTitle());
        }

        $this->assertSame(6, $spreadsheet->getSheetByName('Raw Data')->getHighestRow());
        $this->assertSame(27, $spreadsheet->getSheetByName('Dashboard')->getHighestRow());

        // LibreOffice conversion is optional: only assert when soffice exists.
        if (function_exists('exec') && trim((string) @shell_exec('command -v soffice 2>/dev/null')) !== '') {
            $outDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'abuso-lo-'.uniqid();
            @mkdir($outDir, 0775, true);

            $output = [];
            $exitCode = 0;
            @exec(
                'soffice --headless --convert-to xlsx --outdir '.escapeshellarg($outDir).' '.escapeshellarg($path).' 2>&1',
                $output,
                $exitCode
            );

            $this->assertSame(0, $exitCode, implode("\n", $output));

            $converted = glob($outDir.DIRECTORY_SEPARATOR.'*.xlsx') ?: [];
            $this->assertNotEmpty($converted);

            foreach ($converted as $file) {
                @unlink($file);
            }

            @rmdir($outDir);
        }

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

        foreach ([1, 2, 3, 4] as $sheetNumber) {
            $this->assertNotFalse($zip->locateName('xl/worksheets/sheet'.$sheetNumber.'.xml'));
        }

        $this->assertStringContainsString('state="hidden"', (string) $zip->getFromName('xl/workbook.xml'));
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

    private function expectedAbusoRow(array $overrides): array
    {
        $row = [
            'Sekolah' => 'SMA Abuso Test',
            'NPSN' => '12345678',
            'Assessment' => 'UTS Abuso',
            'Kategori' => 'main',
            'Mapel' => 'Matematika',
            'Kelas' => '10-A',
            'Tahun Ajaran' => '2026/2027',
            'Guru' => 'Guru Abuso',
            'Nama Siswa' => 'Siswa Abuso',
            'NISN' => '99887766',
            'No Soal' => 1,
            'Tipe Soal' => 'MCQ',
            'Jawaban Siswa' => 'A',
            'Kunci Jawaban' => 'A',
            'Skor' => 2.0,
            'Bobot' => 2.0,
            'Status' => 'Benar',
            'Status Jawaban' => 'submitted',
            'Status Penilaian' => '',
            'Diperbarui' => '2026-01-02 03:04',
        ];

        return array_merge($row, $overrides);
    }

    private function blankExpectedRow(array $overrides): array
    {
        return $this->expectedAbusoRow(array_merge([
            'Jawaban Siswa' => '',
            'Skor' => '',
            'Status' => 'Kosong',
            'Status Jawaban' => '',
            'Status Penilaian' => '',
            'Diperbarui' => '',
        ], $overrides));
    }

    public function test_batched_rows_match_composition_and_remedial_expectations(): void
    {
        $seed = $this->seedData();
        $main = $seed['assessment'];

        $composition = SchoolAssessmentComposition::create([
            'school_assessment_id' => $main->id,
            'composition_name' => 'Paket 1',
        ]);

        // q1 is offered through the composition; q2 is not offered but answered
        // by the remedial child from the parent pool.
        $q1 = $this->addQuestion($seed, 'MCQ', [
            ['key' => 'A', 'correct' => true],
            ['key' => 'B', 'correct' => false],
        ], 2, $composition->id);

        $q2 = $this->addQuestion($seed, 'MCQ', [
            ['key' => 'A', 'correct' => false],
            ['key' => 'B', 'correct' => true],
        ], 2);

        StudentAssessmentComposition::create([
            'school_assessment_id' => $main->id,
            'sac_id' => $composition->id,
            'user_id' => $seed['student']->id,
        ]);

        $mainAnswer = $this->addAnswer($seed, $q1, 'A', 2);

        $remedial = SchoolAssessment::create([
            'user_id' => $seed['teacher']->id,
            'school_partner_id' => $seed['partner']->id,
            'school_class_id' => $seed['class']->id,
            'mapel_id' => $seed['mapel']->id,
            'assessment_type_id' => $seed['type']->id,
            'assessment_category' => 'remedial',
            'parent_assessment_id' => $main->id,
            'title' => 'Remedial',
            'semester' => 1,
            'duration' => 60,
            'start_date' => now()->subDay(),
            'end_date' => now()->addDay(),
        ]);

        $remedialAnswer = $this->addAnswer($seed, $q2, 'B', 2, [], $remedial);

        DB::table('student_assessment_answers')->where('id', $mainAnswer->id)
            ->update(['updated_at' => '2026-01-02 03:04:00']);
        DB::table('student_assessment_answers')->where('id', $remedialAnswer->id)
            ->update(['updated_at' => '2026-01-02 03:04:00']);

        $progress = [];

        $rows = iterator_to_array(app(AbusoAnswerReportService::class)->rows(
            ['mode' => 'school', 'school_id' => $seed['partner']->id],
            function (int $processed, int $total) use (&$progress): void {
                $progress[] = [$processed, $total];
            },
            2
        ), false);

        $expected = [
            $this->expectedAbusoRow([]),
            $this->blankExpectedRow([
                'Assessment' => 'Remedial',
                'Kategori' => 'remedial',
            ]),
            $this->expectedAbusoRow([
                'Assessment' => 'Remedial',
                'Kategori' => 'remedial',
                'No Soal' => 2,
                'Jawaban Siswa' => 'B',
                'Kunci Jawaban' => 'B',
            ]),
        ];

        $stripMeta = function (array $row): array {
            return array_filter($row, fn ($key) => ! str_starts_with((string) $key, '__'), ARRAY_FILTER_USE_KEY);
        };

        $this->assertSame($expected, array_map($stripMeta, $rows));
        $this->assertSame($main->id, $rows[0]['__assessment_id']);
        $this->assertSame($remedial->id, $rows[1]['__assessment_id']);
        $this->assertSame([[1, 2], [2, 2]], $progress);
    }

    public function test_batched_rows_use_few_queries_for_many_assessments(): void
    {
        $seed = $this->seedData();
        $seed['assessment']->delete();

        for ($index = 1; $index <= 25; $index++) {
            $assessment = SchoolAssessment::create([
                'user_id' => $seed['teacher']->id,
                'school_partner_id' => $seed['partner']->id,
                'school_class_id' => $seed['class']->id,
                'mapel_id' => $seed['mapel']->id,
                'assessment_type_id' => $seed['type']->id,
                'assessment_category' => 'main',
                'title' => 'Batch '.$index,
                'semester' => 1,
                'duration' => 60,
                'start_date' => now()->subDay(),
                'end_date' => now()->addDay(),
            ]);

            $question = $this->addQuestion($seed, 'MCQ', [
                ['key' => 'A', 'correct' => true],
                ['key' => 'B', 'correct' => false],
            ], 2, null, $assessment);

            $this->addAnswer($seed, $question, 'A', 2, [], $assessment);
        }

        $queries = 0;

        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $rows = 0;

        foreach (app(AbusoAnswerReportService::class)->rows([
            'mode' => 'school',
            'school_id' => $seed['partner']->id,
        ], null, 25) as $row) {
            $rows++;
        }

        $this->assertSame(25, $rows);
        $this->assertGreaterThan(0, $queries);
        $this->assertLessThan(80, $queries, 'batched rows must not run per-assessment queries');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sseEvents(string $body): array
    {
        $events = [];

        foreach (preg_split('/\r?\n\r?\n/', trim($body)) as $block) {
            foreach (explode("\n", $block) as $line) {
                $line = trim($line);

                if (! str_starts_with($line, 'data:')) {
                    continue;
                }

                $decoded = json_decode(trim(substr($line, 5)), true);

                if (is_array($decoded)) {
                    $events[] = $decoded;
                }
            }
        }

        return $events;
    }

    private function tokenFromDownloadUrl(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        $this->assertMatchesRegularExpression('#/abuso/download/([a-f0-9]{32})$#', $path);

        preg_match('#/abuso/download/([a-f0-9]{32})$#', $path, $matches);

        return $matches[1];
    }

    public function test_sse_combined_stream_reports_progress_and_download(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $this->actingAs($seed['admin']);

        $response = $this->get('/lms/administrator/abuso/export/stream?mode=school&format=combined');

        $response->assertOk();
        $this->assertStringStartsWith('text/event-stream', (string) $response->headers->get('content-type'));
        $this->assertStringContainsString('no-transform', (string) $response->headers->get('cache-control'));
        $this->assertStringNotContainsString('no-store', (string) $response->headers->get('cache-control'));
        $response->assertHeader('x-accel-buffering', 'no');

        $events = $this->sseEvents($response->streamedContent());

        $this->assertSame('preparing', $events[0]['stage']);
        $this->assertSame(0, $events[0]['processed']);
        $this->assertSame(1, $events[0]['total']);
        $this->assertSame(0, $events[0]['percent']);

        $exporting = array_values(array_filter($events, fn ($event) => $event['stage'] === 'exporting'));
        $this->assertNotEmpty($exporting);

        $previousPercent = -1;

        foreach ($exporting as $event) {
            $this->assertGreaterThanOrEqual($previousPercent, $event['percent']);
            $this->assertGreaterThanOrEqual(0, $event['percent']);
            $this->assertLessThanOrEqual(99, $event['percent']);
            $this->assertGreaterThanOrEqual(1, $event['processed']);
            $previousPercent = $event['percent'];
        }

        $done = end($events);
        $this->assertSame('done', $done['stage']);
        $this->assertSame(100, $done['percent']);
        $this->assertStringEndsWith('.xlsx', $done['name']);
        $this->assertStringContainsString('/abuso/download/', $done['download']);

        $token = $this->tokenFromDownloadUrl($done['download']);
        $this->assertTrue(Cache::has('abuso_export:'.$token));

        $download = $this->get((string) parse_url($done['download'], PHP_URL_PATH));
        $download->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $download->headers->get('content-type'));
        $this->assertStringContainsString('.xlsx', (string) $download->headers->get('content-disposition'));

        $path = $download->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getSheetByName('Raw Data')->toArray(null, false, false, false);

        $this->assertSame(AbusoAnswerReportService::COLUMNS, $sheet[0]);
        $this->assertCount(6, $sheet);

        @unlink($path);
        $this->assertFalse(Cache::has('abuso_export:'.$token));
    }

    public function test_sse_individual_stream_downloads_valid_zip(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $this->actingAs($seed['admin']);

        $response = $this->get('/lms/administrator/abuso/export/stream?mode=school&format=individual');

        $response->assertOk();
        $this->assertStringStartsWith('text/event-stream', (string) $response->headers->get('content-type'));

        $events = $this->sseEvents($response->streamedContent());
        $done = end($events);

        $this->assertSame('done', $done['stage']);
        $this->assertStringEndsWith('.zip', $done['name']);

        $token = $this->tokenFromDownloadUrl($done['download']);
        $download = $this->get((string) parse_url($done['download'], PHP_URL_PATH));

        $download->assertOk();
        $download->assertHeader('content-type', 'application/zip');

        $zipPath = $download->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath) === true);

        $inner = $zip->getFromName('ABUSO-school-SMA-Abuso-Test.xlsx');
        $zip->close();
        $this->assertNotFalse($inner);

        $innerPath = tempnam(sys_get_temp_dir(), 'abuso-sse-inner-');
        file_put_contents($innerPath, $inner);

        $innerZip = new ZipArchive;
        $this->assertTrue($innerZip->open($innerPath) === true);
        $this->assertNotFalse($innerZip->locateName('xl/workbook.xml'));
        $innerWorkbook = (string) $innerZip->getFromName('xl/workbook.xml');
        $this->assertStringContainsString('name="Dashboard"', $innerWorkbook);
        $this->assertStringContainsString('name="ABUSO"', $innerWorkbook);
        $this->assertStringContainsString('name="Raw Data"', $innerWorkbook);
        $this->assertStringContainsString('name="Lists"', $innerWorkbook);
        $this->assertStringContainsString('state="hidden"', $innerWorkbook);
        $this->assertNotFalse($innerZip->locateName('xl/worksheets/sheet4.xml'));
        $innerZip->close();

        @unlink($innerPath);
        @unlink($zipPath);
        $this->assertFalse(Cache::has('abuso_export:'.$token));
    }

    public function test_sse_zero_groups_returns_single_error_event(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $this->actingAs($seed['admin']);

        $response = $this->get('/lms/administrator/abuso/export/stream?mode=school&school_id=999999');

        $response->assertOk();
        $this->assertStringStartsWith('text/event-stream', (string) $response->headers->get('content-type'));

        $events = $this->sseEvents($response->streamedContent());

        $this->assertCount(1, $events);
        $this->assertSame('error', $events[0]['stage']);
        $this->assertArrayHasKey('message', $events[0]);
        $this->assertStringContainsString('Tidak ada data', $events[0]['message']);
    }

    public function test_sse_endpoints_are_admin_only(): void
    {
        $seed = $this->seedData();
        $this->actingAs($seed['teacher']);

        $this->get('/lms/administrator/abuso/export/stream?mode=school')->assertForbidden();
        $this->get('/lms/administrator/abuso/download/'.str_repeat('a', 32))->assertForbidden();
    }

    public function test_download_rejects_invalid_foreign_or_missing_tokens(): void
    {
        $seed = $this->seedAnsweredAssessment();
        $this->actingAs($seed['admin']);

        $this->get('/lms/administrator/abuso/download/not-a-token')->assertNotFound();
        $this->get('/lms/administrator/abuso/download/'.str_repeat('a', 32))->assertNotFound();

        $foreignToken = 'b'.str_repeat('0', 31);

        Cache::put('abuso_export:'.$foreignToken, [
            'path' => __FILE__,
            'name' => 'x.xlsx',
            'user_id' => $seed['admin']->id + 1,
        ], now()->addMinute());

        $this->get('/lms/administrator/abuso/download/'.$foreignToken)->assertNotFound();
        $this->assertTrue(Cache::has('abuso_export:'.$foreignToken));

        $expiredToken = 'c'.str_repeat('0', 31);

        Cache::put('abuso_export:'.$expiredToken, [
            'path' => __FILE__,
            'name' => 'x.xlsx',
            'user_id' => $seed['admin']->id,
        ], now()->subMinute());

        $this->get('/lms/administrator/abuso/download/'.$expiredToken)->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $done
     */
    private function discardStreamedExport(array $done): void
    {
        if (! isset($done['download'])) {
            return;
        }

        $token = $this->tokenFromDownloadUrl($done['download']);

        Cache::forget('abuso_export:'.$token);
        @unlink(storage_path('app/tmp/abuso-'.$token.'.xlsx'));
        @unlink(storage_path('app/tmp/abuso-'.$token.'.zip'));
    }

    public function test_sse_combined_progress_counts_assessments_without_answers(): void
    {
        $seed = $this->seedAnsweredAssessment();

        // Beta has an assessment but zero answers: groups() drops it, rows()
        // still visits it. Progress must use the rows() count.
        $beta = SchoolPartner::create([
            'nama_sekolah' => 'SMA Beta Kosong',
            'npsn' => '11112222',
            'kepsek_id' => $seed['admin']->id,
            'jenjang_sekolah' => 'SMA',
        ]);

        SchoolAssessment::create([
            'user_id' => $seed['teacher']->id,
            'school_partner_id' => $beta->id,
            'school_class_id' => $seed['class']->id,
            'mapel_id' => $seed['mapel']->id,
            'assessment_type_id' => $seed['type']->id,
            'assessment_category' => 'main',
            'title' => 'Beta Tanpa Jawaban',
            'semester' => 1,
            'duration' => 60,
            'start_date' => now()->subDay(),
            'end_date' => now()->addDay(),
        ]);

        $this->actingAs($seed['admin']);

        $response = $this->get('/lms/administrator/abuso/export/stream?mode=school&format=combined');
        $response->assertOk();

        $events = $this->sseEvents($response->streamedContent());

        $this->assertSame('preparing', $events[0]['stage']);
        $this->assertSame(2, $events[0]['total']);

        $exporting = array_values(array_filter($events, fn ($event) => $event['stage'] === 'exporting'));
        $this->assertNotEmpty($exporting);

        $previousPercent = -1;

        foreach ($exporting as $event) {
            $this->assertLessThanOrEqual($event['total'], $event['processed']);
            $this->assertGreaterThanOrEqual($previousPercent, $event['percent']);
            $this->assertGreaterThanOrEqual(0, $event['percent']);
            $this->assertLessThanOrEqual(99, $event['percent']);
            $previousPercent = $event['percent'];
        }

        $lastExporting = end($exporting);
        $this->assertSame(2, $lastExporting['processed']);
        $this->assertSame(2, $lastExporting['total']);

        $done = end($events);
        $this->assertSame('done', $done['stage']);
        $this->assertSame(100, $done['percent']);
        $this->discardStreamedExport($done);

        // Searched combined walks only the matching groups: total stays 1.
        $searched = $this->get('/lms/administrator/abuso/export/stream?mode=school&format=combined&search=SMA%20Abuso%20Test');
        $searched->assertOk();
        $searchedEvents = $this->sseEvents($searched->streamedContent());
        $this->assertSame(1, $searchedEvents[0]['total']);

        $searchedExporting = array_values(array_filter($searchedEvents, fn ($event) => $event['stage'] === 'exporting'));
        $lastSearched = end($searchedExporting);
        $this->assertSame(1, $lastSearched['processed']);
        $this->assertSame(1, $lastSearched['total']);
        $this->assertSame('done', end($searchedEvents)['stage']);
        $this->discardStreamedExport(end($searchedEvents));

        // Individual ZIP accumulates group counts: one answered group, total 1.
        $individual = $this->get('/lms/administrator/abuso/export/stream?mode=school&format=individual');
        $individual->assertOk();
        $individualEvents = $this->sseEvents($individual->streamedContent());
        $this->assertSame(1, $individualEvents[0]['total']);

        $individualExporting = array_values(array_filter($individualEvents, fn ($event) => $event['stage'] === 'exporting'));
        $lastIndividual = end($individualExporting);
        $this->assertSame(1, $lastIndividual['processed']);
        $this->assertSame(1, $lastIndividual['total']);
        $this->assertSame('done', end($individualEvents)['stage']);
        $this->discardStreamedExport(end($individualEvents));
    }

    public function test_raw_json_answer_rows_follow_the_same_formatting(): void
    {
        $seed = $this->seedData();

        $mcq = $this->addQuestion($seed, 'MCQ', [
            ['key' => 'A', 'correct' => true],
            ['key' => 'B', 'correct' => false],
        ], 2);

        $mcma = $this->addQuestion($seed, 'MCMA', [
            ['key' => 'O1', 'correct' => true],
            ['key' => 'O2', 'correct' => true],
        ], 2);

        $empty = $this->addQuestion($seed, 'MCQ', [
            ['key' => 'A', 'correct' => true],
        ], 2);

        $timestamp = '2026-02-03 04:05:00';

        DB::table('student_assessment_answers')->insert([
            [
                'student_id' => $seed['student']->id,
                'school_assessment_id' => $seed['assessment']->id,
                'school_assessment_question_id' => $mcq->id,
                'answer_value' => json_encode('A'),
                'question_score' => 2,
                'status_answer' => 'submitted',
                'grading_status' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            [
                'student_id' => $seed['student']->id,
                'school_assessment_id' => $seed['assessment']->id,
                'school_assessment_question_id' => $mcma->id,
                'answer_value' => json_encode(['O1']),
                'question_score' => 1,
                'status_answer' => 'submitted',
                'grading_status' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            [
                'student_id' => $seed['student']->id,
                'school_assessment_id' => $seed['assessment']->id,
                'school_assessment_question_id' => $empty->id,
                'answer_value' => null,
                'question_score' => 0,
                'status_answer' => 'submitted',
                'grading_status' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
        ]);

        $byOrdinal = [];
        foreach ($this->reportRows($seed) as $row) {
            $byOrdinal[(int) $row['No Soal']] = $row;
        }

        // Scalar JSON string: decoded for display, still scored by the row.
        $this->assertSame('A', $byOrdinal[1]['Jawaban Siswa']);
        $this->assertSame('A', $byOrdinal[1]['Kunci Jawaban']);
        $this->assertSame(2.0, $byOrdinal[1]['Skor']);
        $this->assertSame('Benar', $byOrdinal[1]['Status']);
        $this->assertSame('2026-02-03 04:05', $byOrdinal[1]['Diperbarui']);

        // JSON array: joined without option text.
        $this->assertSame('O1', $byOrdinal[2]['Jawaban Siswa']);
        $this->assertSame('O1, O2', $byOrdinal[2]['Kunci Jawaban']);
        $this->assertSame(1.0, $byOrdinal[2]['Skor']);
        $this->assertSame('Parsial', $byOrdinal[2]['Status']);

        // NULL JSON: empty answer, still Kosong with the stored zero score.
        $this->assertSame('', $byOrdinal[3]['Jawaban Siswa']);
        $this->assertSame(0.0, $byOrdinal[3]['Skor']);
        $this->assertSame('Kosong', $byOrdinal[3]['Status']);
        $this->assertSame('2026-02-03 04:05', $byOrdinal[3]['Diperbarui']);
    }

    public function test_writer_failure_surfaces_original_exception_and_removes_partial_file(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'abuso-fail-');
        $columns = AbusoAnswerReportService::COLUMNS;

        $rows = (function () use ($columns) {
            yield array_fill_keys($columns, 'x');

            throw new \RuntimeException('original writer failure');
        })();

        try {
            app(AbusoXlsxStreamWriter::class)->write($rows, $path);
            $this->fail('the writer should have thrown');
        } catch (\RuntimeException $exception) {
            $this->assertSame('original writer failure', $exception->getMessage());
        }

        $this->assertFileDoesNotExist($path);
    }

    public function test_duplicate_answer_rows_keep_the_last_id_and_stay_in_order(): void
    {
        $seed = $this->seedData();

        $question = $this->addQuestion($seed, 'MCQ', [
            ['key' => 'A', 'correct' => true],
            ['key' => 'B', 'correct' => false],
        ], 2);

        $timestamp = '2026-02-03 04:05:00';

        DB::table('student_assessment_answers')->insert([
            [
                'student_id' => $seed['student']->id,
                'school_assessment_id' => $seed['assessment']->id,
                'school_assessment_question_id' => $question->id,
                'answer_value' => json_encode('B'),
                'question_score' => 0,
                'status_answer' => 'draft',
                'grading_status' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            [
                'student_id' => $seed['student']->id,
                'school_assessment_id' => $seed['assessment']->id,
                'school_assessment_question_id' => $question->id,
                'answer_value' => json_encode('A'),
                'question_score' => 2,
                'status_answer' => 'submitted',
                'grading_status' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
        ]);

        $rows = $this->reportRows($seed);

        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]['No Soal']);
        $this->assertSame('A', $rows[0]['Jawaban Siswa']);
        $this->assertSame(2.0, $rows[0]['Skor']);
        $this->assertSame('Benar', $rows[0]['Status']);
        $this->assertSame('submitted', $rows[0]['Status Jawaban']);
    }
}
