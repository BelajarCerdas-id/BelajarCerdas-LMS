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
use App\Models\StudentAssessmentAnswer;
use App\Models\StudentAssessmentComposition;
use App\Models\StudentProfile;
use App\Models\UserAccount;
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
     * @return Iterator<int, array<string, mixed>>
     */
    public function rows(array $scope): Iterator
    {
        $assessments = $this->assessmentQuery($scope)->lazy(100);

        foreach ($assessments as $assessment) {
            yield from $this->rowsForAssessment($assessment);
        }
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    private function rowsForAssessment(SchoolAssessment $assessment): \Generator
    {
        $realAssessmentId = $this->resolveQuestionPoolAssessmentId($assessment);

        $questionMap = $realAssessmentId !== null
            ? $this->loadQuestionMap($realAssessmentId)
            : [];

        $hasComposition = $realAssessmentId !== null
            && SchoolAssessmentComposition::where('school_assessment_id', $realAssessmentId)->exists();

        $offeredByStudent = [];
        $legacyOffered = [];

        if ($hasComposition) {
            $questionsBySac = [];
            foreach ($questionMap as $questionId => $question) {
                if ($question->sac_id !== null) {
                    $questionsBySac[(int) $question->sac_id][] = (int) $questionId;
                }
            }

            $compositions = StudentAssessmentComposition::query()
                ->where('school_assessment_id', $realAssessmentId)
                ->get(['user_id', 'sac_id']);

            foreach ($compositions as $composition) {
                $offeredByStudent[(int) $composition->user_id] = $questionsBySac[(int) $composition->sac_id] ?? [];
            }
        } else {
            $legacyQuestions = [];
            $allQuestions = [];

            foreach ($questionMap as $questionId => $question) {
                $allQuestions[] = (int) $questionId;
                if ($question->sac_id === null) {
                    $legacyQuestions[] = (int) $questionId;
                }
            }

            $legacyOffered = ! empty($legacyQuestions) ? $legacyQuestions : $allQuestions;
        }

        $answers = StudentAssessmentAnswer::query()
            ->where('school_assessment_id', $assessment->id)
            ->orderBy('student_id')
            ->orderBy('id')
            ->get([
                'id',
                'student_id',
                'school_assessment_question_id',
                'answer_value',
                'question_score',
                'status_answer',
                'grading_status',
                'updated_at',
            ]);

        if ($answers->isEmpty()) {
            return;
        }

        /** @var array<int, array<int, StudentAssessmentAnswer>> $answersByStudent */
        $answersByStudent = [];

        foreach ($answers as $answer) {
            // Duplicate (student, question) rows: the last id wins.
            $answersByStudent[(int) $answer->student_id][(int) $answer->school_assessment_question_id] = $answer;
        }

        $this->hydrateMissingQuestions($questionMap, $answersByStudent);

        $studentIds = array_keys($answersByStudent);
        $profiles = StudentProfile::query()
            ->whereIn('user_id', $studentIds)
            ->get(['user_id', 'nama_lengkap', 'nisn'])
            ->keyBy('user_id');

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
                $rawAnswer = $answer?->getRawOriginal('answer_value');
                $score = $answer?->question_score;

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
                        ? $answer->updated_at->format('Y-m-d H:i')
                        : '',
                ];
            }
        }
    }

    /**
     * Remedial/susulan children have no own questions; they use the parent pool.
     */
    private function resolveQuestionPoolAssessmentId(SchoolAssessment $assessment): ?int
    {
        $hasOwnQuestions = SchoolAssessmentQuestion::where('school_assessment_id', $assessment->id)->exists();

        if ($hasOwnQuestions) {
            return (int) $assessment->id;
        }

        return $assessment->parent_assessment_id !== null
            ? (int) $assessment->parent_assessment_id
            : null;
    }

    /**
     * Options are loaded once per assessment, and only key/weight/correctness
     * columns — never option text.
     *
     * @return array<int, SchoolAssessmentQuestion>
     */
    private function loadQuestionMap(int $assessmentId): array
    {
        $questions = SchoolAssessmentQuestion::query()
            ->with($this->questionRelations())
            ->where('school_assessment_id', $assessmentId)
            ->get();

        $map = [];

        foreach ($questions as $question) {
            $map[(int) $question->id] = $question;
        }

        return $map;
    }

    /**
     * @param  array<int, SchoolAssessmentQuestion>  $questionMap
     * @param  array<int, array<int, StudentAssessmentAnswer>>  $answersByStudent
     */
    private function hydrateMissingQuestions(array &$questionMap, array $answersByStudent): void
    {
        $missing = [];

        foreach ($answersByStudent as $studentAnswers) {
            foreach (array_keys($studentAnswers) as $questionId) {
                if (! isset($questionMap[$questionId])) {
                    $missing[$questionId] = true;
                }
            }
        }

        if (empty($missing)) {
            return;
        }

        $questions = SchoolAssessmentQuestion::query()
            ->with($this->questionRelations())
            ->whereIn('id', array_keys($missing))
            ->get();

        foreach ($questions as $question) {
            $questionMap[(int) $question->id] = $question;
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
        ?StudentAssessmentAnswer $answer,
        SchoolAssessmentQuestion $question,
        string $tipeSoal
    ): string {
        $raw = $answer?->getRawOriginal('answer_value');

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
