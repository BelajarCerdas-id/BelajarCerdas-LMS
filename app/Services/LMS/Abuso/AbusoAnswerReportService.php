<?php

namespace App\Services\LMS\Abuso;

use App\Models\LmsQuestionBank;
use App\Models\Mapel;
use App\Models\SchoolAssessment;
use App\Models\SchoolAssessmentComposition;
use App\Models\SchoolAssessmentQuestion;
use App\Models\SchoolClass;
use App\Models\SchoolPartner;
use App\Models\SchoolStaffProfile;
use App\Models\StudentAssessmentComposition;
use App\Models\StudentProfile;
use App\Models\UserAccount;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Iterator;

/**
 * ABUSO (BETA) answer report.
 *
 * Reads student answers only — question text (LmsQuestionBank.questions,
 * header_item, explanation) and option text (LmsQuestionOption.options_value)
 * are never selected nor emitted. Groups are built from school_assessments so
 * the counts and the exported rows share exactly the same assessment scope.
 */
class AbusoAnswerReportService
{
    /** Exact export columns, in order. No question/option text column exists here. */
    public const COLUMNS = [
        'Sekolah',
        'NPSN',
        'Assessment',
        'Kategori',
        'Mapel',
        'Kelas',
        'Tahun Ajaran',
        'Guru',
        'Nama Siswa',
        'NISN',
        'No Soal',
        'Tipe Soal',
        'Jawaban Siswa',
        'Kunci Jawaban',
        'Skor',
        'Bobot',
        'Status',
        'Status Jawaban',
        'Status Penilaian',
        'Diperbarui',
    ];

    private const MODES = ['school', 'subject', 'class', 'teacher'];

    /**
     * Non-paginated group list. Every entry carries a 'scope' array that can be
     * fed straight back into rows() for a per-group export.
     *
     * @return array<int, array<string, mixed>>
     */
    public function groups(array $scope): array
    {
        $mode = $this->normalizeMode($scope['mode'] ?? 'school');
        $assessmentId = $this->filterInt($scope['assessment_id'] ?? null);

        $query = $this->groupsQuery($scope);

        $selects = ['sa.school_partner_id as school_partner_id'];

        $groupColumns = ['sa.school_partner_id'];

        if ($mode === 'subject') {
            $selects[] = 'sa.mapel_id as group_ref';
            $groupColumns[] = 'sa.mapel_id';
        } elseif ($mode === 'class') {
            $selects[] = 'sa.school_class_id as group_ref';
            $groupColumns[] = 'sa.school_class_id';
        } elseif ($mode === 'teacher') {
            $selects[] = 'sa.user_id as group_ref';
            $groupColumns[] = 'sa.user_id';
        }

        $rows = $query
            ->leftJoin('student_assessment_answers as a', 'a.school_assessment_id', '=', 'sa.id')
            ->selectRaw(implode(', ', $selects))
            ->selectRaw('COUNT(DISTINCT sa.id) as assessment_count')
            ->selectRaw('COUNT(DISTINCT a.student_id) as student_count')
            ->selectRaw('COUNT(a.id) as answer_count')
            ->groupBy($groupColumns)
            // A group with zero answers has nothing to report and must not
            // produce a header-only workbook.
            ->havingRaw('COUNT(a.id) > 0')
            ->get();

        $schoolIds = [];
        $subjectIds = [];
        $classIds = [];
        $teacherIds = [];

        foreach ($rows as $row) {
            $schoolId = $this->filterInt($row->school_partner_id);
            if ($schoolId !== null) {
                $schoolIds[$schoolId] = true;
            }

            $groupRef = $this->filterInt($row->group_ref ?? null);

            if ($mode === 'subject' && $groupRef !== null) {
                $subjectIds[$groupRef] = true;
            } elseif ($mode === 'class' && $groupRef !== null) {
                $classIds[$groupRef] = true;
            } elseif ($mode === 'teacher' && $groupRef !== null) {
                $teacherIds[$groupRef] = true;
            }
        }

        $schools = SchoolPartner::query()
            ->whereIn('id', array_keys($schoolIds))
            ->get(['id', 'nama_sekolah', 'npsn'])
            ->keyBy('id');

        $subjects = empty($subjectIds)
            ? collect()
            : Mapel::query()->whereIn('id', array_keys($subjectIds))->get(['id', 'mata_pelajaran'])->keyBy('id');

        $classes = empty($classIds)
            ? collect()
            : SchoolClass::query()->whereIn('id', array_keys($classIds))->get(['id', 'class_name', 'tahun_ajaran'])->keyBy('id');

        $teachers = empty($teacherIds)
            ? collect()
            : $this->teacherNames(array_keys($teacherIds));

        $groups = [];

        foreach ($rows as $row) {
            $schoolId = $this->filterInt($row->school_partner_id);
            $groupRef = $this->filterInt($row->group_ref ?? null);
            $school = $schoolId !== null ? $schools->get($schoolId) : null;
            $schoolName = (string) ($school?->nama_sekolah ?? '');
            $npsn = (string) ($school?->npsn ?? '');

            $groupId = null;
            $name = $schoolName;
            $subtitle = 'NPSN '.$npsn;
            $key = 'school:'.(int) $schoolId;

            if ($mode === 'subject') {
                $groupId = $groupRef;
                $name = (string) ($subjects->get($groupRef)?->mata_pelajaran ?? '');
                $subtitle = $schoolName;
                $key = 'subject:'.(int) $schoolId.':'.(int) $groupRef;
            } elseif ($mode === 'class') {
                $groupId = $groupRef;
                $class = $classes->get($groupRef);
                $name = (string) ($class?->class_name ?? '');
                $tahunAjaran = (string) ($class?->tahun_ajaran ?? '');
                $subtitle = $schoolName.($tahunAjaran !== '' ? ' • '.$tahunAjaran : '');
                $key = 'class:'.(int) $schoolId.':'.(int) $groupRef;
            } elseif ($mode === 'teacher') {
                $groupId = $groupRef;
                $name = (string) ($teachers->get($groupRef) ?? '');
                $subtitle = $schoolName;
                $key = 'teacher:'.(int) $schoolId.':'.(int) $groupRef;
            }

            $groups[] = [
                'key' => $key,
                'name' => $name,
                'subtitle' => $subtitle,
                'school_id' => $schoolId,
                'school_name' => $schoolName,
                'group_id' => $groupId,
                'assessment_count' => (int) $row->assessment_count,
                'student_count' => (int) $row->student_count,
                'answer_count' => (int) $row->answer_count,
                'scope' => [
                    'mode' => $mode,
                    'school_id' => $schoolId,
                    'group_id' => $groupId,
                    'assessment_id' => $assessmentId,
                ],
            ];
        }

        usort($groups, function (array $a, array $b): int {
            return strcasecmp($a['school_name'], $b['school_name'])
                ?: strcasecmp($a['name'], $b['name'])
                ?: strcmp($a['key'], $b['key']);
        });

        return $groups;
    }

    /**
     * One row per answered/offered student+question pair.
     *
     * Assessments are processed in id-ascending chunks so the per-assessment
     * N+1 queries collapse into a handful of set queries per chunk. Rows and
     * their order are identical to the old per-assessment implementation.
     *
     * @param  callable(int, int): void|null  $onAssessment  called after each assessment's rows are yielded
     * @return Iterator<int, array<string, mixed>>
     */
    public function rows(array $scope, ?callable $onAssessment = null, ?int $totalAssessments = null): Iterator
    {
        $total = $totalAssessments;

        if ($onAssessment !== null && $total === null) {
            $total = $this->assessmentQuery($scope)->count();
        }

        $total ??= 0;
        $query = $this->assessmentQuery($scope);
        $chunkSize = 20;
        $page = 1;
        $processed = 0;

        while (true) {
            $assessments = (clone $query)->forPage($page, $chunkSize)->get();

            if ($assessments->isEmpty()) {
                return;
            }

            $prepared = $this->prepareChunk($assessments);

            foreach ($assessments as $assessment) {
                yield from $this->appendRowsForAssessment($assessment, $prepared);

                $processed++;

                if ($onAssessment !== null) {
                    $onAssessment($processed, $total);
                }
            }

            $page++;
        }
    }

    /**
     * Number of assessments rows() will iterate for this scope (including
     * assessments whose answers are empty). One query.
     */
    public function countAssessments(array $scope): int
    {
        return (int) $this->assessmentQuery($scope)->count();
    }

    /**
     * Batch-load everything one chunk of assessments needs.
     *
     * @param  Collection<int, SchoolAssessment>  $assessments
     * @return array<string, mixed>
     */
    private function prepareChunk(Collection $assessments): array
    {
        $assessmentIds = [];

        foreach ($assessments as $assessment) {
            $assessmentIds[] = (int) $assessment->id;
        }

        $ownQuestionIds = SchoolAssessmentQuestion::query()
            ->whereIn('school_assessment_id', $assessmentIds)
            ->distinct()
            ->pluck('school_assessment_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $hasOwnQuestions = array_fill_keys($ownQuestionIds, true);

        /** @var array<int, int|null> $poolByAssessment */
        $poolByAssessment = [];
        $poolIds = [];

        foreach ($assessments as $assessment) {
            $assessmentId = (int) $assessment->id;

            if (isset($hasOwnQuestions[$assessmentId])) {
                $poolId = $assessmentId;
            } elseif ($assessment->parent_assessment_id !== null) {
                $poolId = (int) $assessment->parent_assessment_id;
            } else {
                $poolId = null;
            }

            $poolByAssessment[$assessmentId] = $poolId;

            if ($poolId !== null) {
                $poolIds[$poolId] = true;
            }
        }

        $poolIds = array_keys($poolIds);

        /** @var array<int, array<int, SchoolAssessmentQuestion>> $questionMaps */
        $questionMaps = [];

        if (! empty($poolIds)) {
            $questions = SchoolAssessmentQuestion::query()
                ->with($this->questionRelations())
                ->whereIn('school_assessment_id', $poolIds)
                ->get();

            foreach ($questions as $question) {
                $questionMaps[(int) $question->school_assessment_id][(int) $question->id] = $question;
            }
        }

        $hasComposition = [];
        $compositionByPool = [];

        if (! empty($poolIds)) {
            $compositionAssessmentIds = SchoolAssessmentComposition::query()
                ->whereIn('school_assessment_id', $poolIds)
                ->pluck('school_assessment_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->all();

            foreach ($compositionAssessmentIds as $poolId) {
                $hasComposition[$poolId] = true;
            }

            $compositionRows = StudentAssessmentComposition::query()
                ->whereIn('school_assessment_id', $poolIds)
                ->get(['school_assessment_id', 'user_id', 'sac_id']);

            foreach ($compositionRows as $composition) {
                $compositionByPool[(int) $composition->school_assessment_id][(int) $composition->user_id] = (int) $composition->sac_id;
            }
        }

        // Offered questions are precomputed once per pool, before any missing
        // question is hydrated, exactly like the per-assessment version.
        $offeredByStudent = [];
        $legacyOffered = [];

        foreach ($poolIds as $poolId) {
            $questionMap = $questionMaps[$poolId] ?? [];

            if (! empty($hasComposition[$poolId])) {
                $questionsBySac = [];

                foreach ($questionMap as $questionId => $question) {
                    if ($question->sac_id !== null) {
                        $questionsBySac[(int) $question->sac_id][] = (int) $questionId;
                    }
                }

                $offeredByStudent[$poolId] = [];

                foreach ($compositionByPool[$poolId] ?? [] as $userId => $sacId) {
                    $offeredByStudent[$poolId][$userId] = $questionsBySac[$sacId] ?? [];
                }

                continue;
            }

            $legacyQuestions = [];
            $allQuestions = [];

            foreach ($questionMap as $questionId => $question) {
                $allQuestions[] = (int) $questionId;

                if ($question->sac_id === null) {
                    $legacyQuestions[] = (int) $questionId;
                }
            }

            $legacyOffered[$poolId] = ! empty($legacyQuestions) ? $legacyQuestions : $allQuestions;
        }

        // Raw rows (not Eloquent models): ~92k answers per school made model
        // hydration the export bottleneck. No casts are needed because the
        // answer_value column already holds the JSON string.
        $answers = DB::table('student_assessment_answers')
            ->whereIn('school_assessment_id', $assessmentIds)
            ->orderBy('student_id')
            ->orderBy('id')
            ->get([
                'id',
                'student_id',
                'school_assessment_id',
                'school_assessment_question_id',
                'answer_value',
                'question_score',
                'status_answer',
                'grading_status',
                'updated_at',
            ]);

        /** @var array<int, array<int, array<int, object>>> $answersByAssessment */
        $answersByAssessment = [];
        $studentIds = [];

        foreach ($answers as $answer) {
            // Duplicate (student, question) rows: the last id wins.
            $answersByAssessment[(int) $answer->school_assessment_id][(int) $answer->student_id][(int) $answer->school_assessment_question_id] = $answer;
            $studentIds[(int) $answer->student_id] = true;
        }

        $this->hydrateMissingQuestionsForChunk(
            $assessments,
            $answersByAssessment,
            $poolByAssessment,
            $questionMaps
        );

        $profiles = StudentProfile::query()
            ->whereIn('user_id', array_keys($studentIds))
            ->get(['user_id', 'nama_lengkap', 'nisn'])
            ->keyBy('user_id');

        return [
            'poolByAssessment' => $poolByAssessment,
            'questionMaps' => $questionMaps,
            'hasComposition' => $hasComposition,
            'offeredByStudent' => $offeredByStudent,
            'legacyOffered' => $legacyOffered,
            'answersByAssessment' => $answersByAssessment,
            'profiles' => $profiles,
        ];
    }

    /**
     * @param  Collection<int, SchoolAssessment>  $assessments
     * @param  array<int, array<int, array<int, object>>>  $answersByAssessment
     * @param  array<int, int|null>  $poolByAssessment
     * @param  array<int, array<int, SchoolAssessmentQuestion>>  $questionMaps
     */
    private function hydrateMissingQuestionsForChunk(
        Collection $assessments,
        array $answersByAssessment,
        array $poolByAssessment,
        array &$questionMaps
    ): void {
        $missingByPool = [];

        foreach ($assessments as $assessment) {
            $assessmentId = (int) $assessment->id;

            if (empty($answersByAssessment[$assessmentId])) {
                continue;
            }

            $poolKey = $poolByAssessment[$assessmentId] ?? 0;
            $poolKey ??= 0;

            foreach ($answersByAssessment[$assessmentId] as $studentAnswers) {
                foreach (array_keys($studentAnswers) as $questionId) {
                    if (! isset($questionMaps[$poolKey][$questionId])) {
                        $missingByPool[$poolKey][$questionId] = true;
                    }
                }
            }
        }

        if (empty($missingByPool)) {
            return;
        }

        $missingIds = [];

        foreach ($missingByPool as $questionIds) {
            foreach ($questionIds as $questionId => $unused) {
                $missingIds[$questionId] = true;
            }
        }

        $questions = SchoolAssessmentQuestion::query()
            ->with($this->questionRelations())
            ->whereIn('id', array_keys($missingIds))
            ->get();

        foreach ($questions as $question) {
            $questionId = (int) $question->id;

            foreach ($missingByPool as $poolKey => $questionIds) {
                if (isset($questionIds[$questionId])) {
                    $questionMaps[$poolKey][$questionId] = $question;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $prepared
     * @return \Generator<int, array<string, mixed>>
     */
    private function appendRowsForAssessment(SchoolAssessment $assessment, array $prepared): \Generator
    {
        $assessmentId = (int) $assessment->id;
        $answersByStudent = $prepared['answersByAssessment'][$assessmentId] ?? [];

        if (empty($answersByStudent)) {
            return;
        }

        $poolId = $prepared['poolByAssessment'][$assessmentId] ?? null;
        $poolKey = $poolId ?? 0;
        $questionMap = $prepared['questionMaps'][$poolKey] ?? [];
        $hasComposition = $poolId !== null && ! empty($prepared['hasComposition'][$poolId]);
        $offeredByStudent = $hasComposition ? ($prepared['offeredByStudent'][$poolId] ?? []) : [];
        $legacyOffered = $hasComposition ? [] : ($prepared['legacyOffered'][$poolKey] ?? []);
        $profiles = $prepared['profiles'];

        $schoolName = (string) ($assessment->SchoolPartner?->nama_sekolah ?? '');
        $npsn = (string) ($assessment->SchoolPartner?->npsn ?? '');
        $mapelName = (string) ($assessment->Mapel?->mata_pelajaran ?? '');
        $className = (string) ($assessment->SchoolClass?->class_name ?? '');
        $tahunAjaran = (string) ($assessment->SchoolClass?->tahun_ajaran ?? '');
        $teacherName = $this->creatorName($assessment);

        foreach ($answersByStudent as $studentId => $studentAnswers) {
            $offered = $hasComposition
                ? ($offeredByStudent[$studentId] ?? [])
                : $legacyOffered;

            $questionIds = array_values(array_unique(array_merge(
                $offered,
                array_keys($studentAnswers)
            )));
            sort($questionIds, SORT_NUMERIC);

            $profile = $profiles->get($studentId);
            $studentName = (string) ($profile?->nama_lengkap ?? '');
            $nisn = (string) ($profile?->nisn ?? '');

            $ordinal = 0;

            foreach ($questionIds as $questionId) {
                $question = $questionMap[$questionId] ?? null;
                $answer = $studentAnswers[$questionId] ?? null;

                // Never emit an unknown question that was not answered.
                if ($question === null) {
                    continue;
                }

                $ordinal++;

                $bank = $question->LmsQuestionBank;
                $tipeSoal = (string) ($bank->tipe_soal ?? '');
                $weight = (float) ($question->question_weight ?? 0);
                $rawAnswer = $answer?->answer_value ?? null;
                $score = $answer?->question_score ?? null;

                yield [
                    'Sekolah' => $schoolName,
                    'NPSN' => $npsn,
                    'Assessment' => (string) ($assessment->title ?? ''),
                    'Kategori' => (string) ($assessment->assessment_category ?? ''),
                    'Mapel' => $mapelName,
                    'Kelas' => $className,
                    'Tahun Ajaran' => $tahunAjaran,
                    'Guru' => $teacherName,
                    'Nama Siswa' => $studentName,
                    'NISN' => $nisn,
                    'No Soal' => $ordinal,
                    'Tipe Soal' => $tipeSoal,
                    'Jawaban Siswa' => $this->formatStudentAnswer($rawAnswer, $tipeSoal),
                    'Kunci Jawaban' => $this->formatAnswerKey($bank, $tipeSoal),
                    'Skor' => $score === null ? '' : (float) $score,
                    'Bobot' => $weight,
                    'Status' => $this->answerStatus($answer, $question, $tipeSoal),
                    'Status Jawaban' => (string) ($answer?->status_answer ?? ''),
                    'Status Penilaian' => (string) ($answer?->grading_status ?? ''),
                    'Diperbarui' => $answer?->updated_at
                        ? Carbon::parse($answer->updated_at)->format('Y-m-d H:i')
                        : '',
                    // Internal grouping/alignment keys for the XLSX writer only.
                    // They follow the display columns and are never exported.
                    '__assessment_id' => $assessmentId,
                    '__student_id' => (int) $studentId,
                    '__question_id' => (int) $questionId,
                ];
            }
        }
    }

    /**
     * @return array<int|string, mixed>
     */
    private function questionRelations(): array
    {
        return [
            'LmsQuestionBank' => fn ($query) => $query->select('id', 'tipe_soal'),
            'LmsQuestionBank.LmsQuestionOption' => fn ($query) => $query->select(
                'id',
                'question_id',
                'options_key',
                'is_correct',
                'extra_data'
            ),
        ];
    }

    private function answerStatus(
        ?object $answer,
        SchoolAssessmentQuestion $question,
        string $tipeSoal
    ): string {
        $raw = $answer?->answer_value ?? null;

        if ($answer === null || $this->answerValueIsEmpty($raw)) {
            return 'Kosong';
        }

        $gradingStatus = strtolower((string) ($answer->grading_status ?? ''));
        $statusAnswer = strtolower((string) ($answer->status_answer ?? ''));
        $score = $answer->question_score;
        $tipeSoal = strtoupper($tipeSoal);
        $weight = (float) ($question->question_weight ?? 0);

        // 1) A numeric positive score is already graded, even when
        //    grading_status is stale (e.g. 'pending' after an admin grading).
        if (is_numeric($score) && (float) $score > 0) {
            return $this->classifyScore((float) $score, $weight);
        }

        // 2) ESSAY without a graded flag (NULL / '' / pending / not_graded)
        //    is pending review, matching AssessmentDebugController.
        if ($tipeSoal === 'ESSAY' && $gradingStatus !== 'graded') {
            return 'Belum Dinilai';
        }

        // 3) Remaining existing rules.
        if ($score === null && $statusAnswer !== 'submitted') {
            return 'Belum Dinilai';
        }

        return $this->classifyScore((float) $score, $weight);
    }

    private function classifyScore(float $score, float $weight): string
    {
        if ($weight > 0 && $score + 0.0001 >= $weight) {
            return 'Benar';
        }

        if ($weight <= 0 && $score > 0) {
            return 'Benar';
        }

        if ($weight > 0 && $score > 0 && $score < $weight) {
            return 'Parsial';
        }

        return 'Salah';
    }

    /**
     * Mirrors AssessmentSummaryService::answerValueIsEmpty().
     */
    private function answerValueIsEmpty($rawValue): bool
    {
        if ($rawValue === null) {
            return true;
        }

        if (is_array($rawValue)) {
            return count($rawValue) === 0;
        }

        $rawValue = trim((string) $rawValue);

        if ($rawValue === '' || $rawValue === '[]' || $rawValue === '{}') {
            return true;
        }

        $decoded = json_decode($rawValue, true);

        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded === null || $decoded === [] || $decoded === '';
        }

        return false;
    }

    private function formatStudentAnswer($rawValue, string $tipeSoal): string
    {
        if ($this->answerValueIsEmpty($rawValue)) {
            return '';
        }

        $value = $rawValue;

        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            }
        }

        if ($this->answerValueIsEmpty($value)) {
            return '';
        }

        $tipeSoal = strtoupper($tipeSoal);

        if (is_array($value)) {
            if ($tipeSoal === 'MCMA') {
                return implode(', ', array_map(fn ($item) => $this->scalarString($item), $value));
            }

            if ($tipeSoal === 'MATCHING' || $tipeSoal === 'PG_KOMPLEKS') {
                $pairs = [];
                foreach ($value as $leftKey => $rightValue) {
                    $pairs[] = trim((string) $leftKey).': '.$this->scalarString($rightValue);
                }

                return implode(', ', $pairs);
            }

            return implode(', ', array_map(fn ($item) => $this->scalarString($item), $value));
        }

        return $this->scalarString($value);
    }

    private function formatAnswerKey(?LmsQuestionBank $bank, string $tipeSoal): string
    {
        if ($bank === null) {
            return '';
        }

        $tipeSoal = strtoupper($tipeSoal !== '' ? $tipeSoal : (string) $bank->tipe_soal);
        $options = $bank->LmsQuestionOption;

        if ($options === null) {
            return '';
        }

        if ($tipeSoal === 'ESSAY') {
            return '';
        }

        if ($tipeSoal === 'MCQ' || $tipeSoal === 'MCMA') {
            return $options
                ->filter(fn ($option) => (int) $option->is_correct === 1)
                ->sortBy(fn ($option) => (string) $option->options_key)
                ->map(fn ($option) => trim((string) $option->options_key))
                ->filter(fn ($key) => $key !== '')
                ->implode(', ');
        }

        if ($tipeSoal === 'MATCHING') {
            return $options
                ->filter(fn ($option) => is_array($option->extra_data) && ($option->extra_data['side'] ?? null) === 'left')
                ->sortBy(fn ($option) => (string) $option->options_key)
                ->map(fn ($option) => trim((string) $option->options_key).': '.trim((string) ($option->extra_data['pair_with'] ?? '')))
                ->implode(', ');
        }

        if ($tipeSoal === 'PG_KOMPLEKS') {
            return $options
                ->filter(function ($option) {
                    return is_array($option->extra_data)
                        && ($option->extra_data['side'] ?? null) === 'item'
                        && trim((string) ($option->extra_data['answer'] ?? '')) !== '';
                })
                ->sortBy(fn ($option) => (string) $option->options_key)
                ->map(fn ($option) => trim((string) $option->options_key).': '.trim((string) $option->extra_data['answer']))
                ->implode(', ');
        }

        return '';
    }

    private function scalarString($value): string
    {
        if (is_scalar($value)) {
            return (string) $value;
        }

        if ($value === null) {
            return '';
        }

        return (string) json_encode($value);
    }

    private function creatorName(SchoolAssessment $assessment): string
    {
        $creator = $assessment->UserAccount;
        $staffName = trim((string) ($creator?->SchoolStaffProfile?->nama_lengkap ?? ''));

        if ($staffName !== '') {
            return $staffName;
        }

        return (string) ($creator?->email ?? '');
    }

    /**
     * @param  array<int, int>  $userIds
     * @return Collection<int, string>
     */
    private function teacherNames(array $userIds)
    {
        $users = UserAccount::query()->whereIn('id', $userIds)->get(['id', 'email'])->keyBy('id');
        $staff = SchoolStaffProfile::query()
            ->whereIn('user_id', $userIds)
            ->get(['user_id', 'nama_lengkap'])
            ->keyBy('user_id');

        $names = collect();

        foreach ($userIds as $userId) {
            $staffName = trim((string) ($staff->get($userId)?->nama_lengkap ?? ''));
            $names->put(
                $userId,
                $staffName !== '' ? $staffName : (string) ($users->get($userId)?->email ?? '')
            );
        }

        return $names;
    }

    private function groupsQuery(array $scope)
    {
        $mode = $this->normalizeMode($scope['mode'] ?? 'school');

        $query = DB::table('school_assessments as sa')
            ->leftJoin('school_partners as sp', 'sp.id', '=', 'sa.school_partner_id');

        if ($mode === 'subject') {
            $query->leftJoin('mapels as m', 'm.id', '=', 'sa.mapel_id');
        } elseif ($mode === 'class') {
            $query->leftJoin('school_classes as sc', 'sc.id', '=', 'sa.school_class_id');
        } elseif ($mode === 'teacher') {
            $query->leftJoin('user_accounts as tu', 'tu.id', '=', 'sa.user_id')
                ->leftJoin('school_staff_profiles as tsp', 'tsp.user_id', '=', 'sa.user_id');
        }

        $this->applyScopeFilters($query, $scope, 'sa.');

        $search = trim((string) ($scope['search'] ?? ''));

        if ($search !== '') {
            $like = '%'.$search.'%';

            $column = match ($mode) {
                'subject' => 'm.mata_pelajaran',
                'class' => 'sc.class_name',
                'teacher' => "COALESCE(NULLIF(tsp.nama_lengkap, ''), tu.email, '')",
                default => 'sp.nama_sekolah',
            };

            $query->whereRaw($column.' LIKE ?', [$like]);
        }

        return $query;
    }

    private function assessmentQuery(array $scope)
    {
        $query = SchoolAssessment::query()
            ->with([
                'Mapel',
                'SchoolClass',
                'SchoolPartner',
                'UserAccount.SchoolStaffProfile',
            ]);

        $this->applyScopeFilters($query, $scope, '');

        return $query->orderBy('id');
    }

    /**
     * @param  Builder|\Illuminate\Database\Eloquent\Builder  $query
     */
    private function applyScopeFilters($query, array $scope, string $prefix): void
    {
        $mode = $this->normalizeMode($scope['mode'] ?? 'school');

        $schoolId = $this->filterInt($scope['school_id'] ?? null);
        if ($schoolId !== null) {
            $query->where($prefix.'school_partner_id', $schoolId);
        }

        $assessmentId = $this->filterInt($scope['assessment_id'] ?? null);
        if ($assessmentId !== null) {
            $query->where($prefix.'id', $assessmentId);
        }

        $groupId = $this->filterInt($scope['group_id'] ?? null);

        if ($groupId !== null) {
            if ($mode === 'subject') {
                $query->where($prefix.'mapel_id', $groupId);
            } elseif ($mode === 'class') {
                $query->where($prefix.'school_class_id', $groupId);
            } elseif ($mode === 'teacher') {
                $query->where($prefix.'user_id', $groupId);
            }
        }
    }

    private function normalizeMode($mode): string
    {
        $mode = strtolower(trim((string) $mode));

        return in_array($mode, self::MODES, true) ? $mode : 'school';
    }

    /**
     * 'all', '', null and 0 mean "no filter".
     */
    private function filterInt($value): ?int
    {
        if ($value === null || $value === '' || $value === 'all') {
            return null;
        }

        if (! is_numeric($value)) {
            return null;
        }

        $value = (int) $value;

        return $value > 0 ? $value : null;
    }
}
