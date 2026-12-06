<?php

namespace App\Services\LMS;

use App\Models\SchoolAssessment;
use App\Models\StudentAssessmentAnswer;
use App\Models\StudentAssessmentAttempt;
use App\Services\LMS\AssessmentSummaryService\AssessmentSummaryService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Server-side finalizer for attempts that expired while the student was
 * disconnected (never reached /end). Without it the attempt stays
 * 'in_progress' forever, its drafts are never promoted to 'submitted' and
 * updateStudentAssessmentSummary() never runs, so the grade is missing in
 * teacher grading.
 *
 * The expire_time invariant is untouched: this class only reads expire_time
 * to decide what already expired, and writes status/finalized_at. The
 * deadline itself is never rewritten (see ProctorService::openAttempt).
 */
class ExamAttemptFinalizer
{
    public function __construct(private AssessmentSummaryService $summaryService) {}

    /**
     * Attempts that already expired but were never finalized.
     *
     * Same +60s grace band as /end: expire_time <= now()->subMinute().
     * Paused attempts are skipped: per-attempt proctor_paused_at not null,
     * or the whole assessment paused (school_assessments.proctor_paused_at),
     * because the attempt deadline is only shifted on resume.
     */
    public function expiredQuery(?array $assessmentIds = null)
    {
        $query = StudentAssessmentAttempt::query()
            ->where('status', 'in_progress')
            ->whereNull('finalized_at')
            ->whereNull('proctor_paused_at')
            // A proctor pause is set on the assessment (ProctorSessionController),
            // not on each attempt: the per-attempt deadline is only shifted on
            // resume, so a globally paused exam would otherwise look expired.
            ->whereNotIn('school_assessment_id', SchoolAssessment::whereNotNull('proctor_paused_at')->select('id'))
            ->where('expire_time', '<=', now()->subMinute());

        if (! empty($assessmentIds)) {
            $query->whereIn('school_assessment_id', $assessmentIds);
        }

        return $query->orderBy('id');
    }

    public function countExpired(?array $assessmentIds = null): int
    {
        return $this->expiredQuery($assessmentIds)->count();
    }

    /**
     * @return int number of attempts successfully finalized
     */
    public function finalizeExpired(?array $assessmentIds = null, int $limit = 0): int
    {
        $query = $this->expiredQuery($assessmentIds);

        if ($limit > 0) {
            $query->limit($limit);
        }

        $ids = $query->pluck('id');
        $finalized = 0;

        foreach ($ids as $id) {
            try {
                if ($this->finalizeOne((int) $id)) {
                    $finalized++;
                }
            } catch (\Throwable $e) {
                \Log::warning('ExamAttemptFinalizer: failed to finalize attempt '.$id.': '.$e->getMessage());
            }
        }

        return $finalized;
    }

    /**
     * Lazy invocation guard for hot read paths (debugger / grading).
     * At most one run per TTL window, regardless of how many requests land.
     */
    public function finalizeExpiredThrottled(int $limit = 100, int $ttlSeconds = 60): int
    {
        try {
            if (! Cache::add('exam_attempt_finalizer_guard', 1, $ttlSeconds)) {
                return 0;
            }
        } catch (\Throwable $e) {
            // The guard must never take the read path down with it.
            \Log::warning('ExamAttemptFinalizer: cache guard unavailable: '.$e->getMessage());

            return 0;
        }

        try {
            return $this->finalizeExpired(null, $limit);
        } catch (\Throwable $e) {
            try {
                Cache::forget('exam_attempt_finalizer_guard');
            } catch (\Throwable) {
                // ignore - the guard expires on its own
            }

            \Log::warning('ExamAttemptFinalizer: throttled run failed: '.$e->getMessage());

            return 0;
        }
    }

    /**
     * Finalize a single attempt, re-checking every guard under a row lock so a
     * concurrent /end or proctor action can never be overwritten.
     */
    public function finalizeOne(int $attemptId): bool
    {
        return DB::transaction(function () use ($attemptId) {
            $attempt = StudentAssessmentAttempt::query()
                ->whereKey($attemptId)
                ->where('status', 'in_progress')
                ->whereNull('finalized_at')
                ->whereNull('proctor_paused_at')
                ->whereNotIn('school_assessment_id', SchoolAssessment::whereNotNull('proctor_paused_at')->select('id'))
                ->where('expire_time', '<=', now()->subMinute())
                ->lockForUpdate()
                ->first();

            if (! $attempt) {
                return false;
            }

            // Promote this student's drafts for this assessment in one query.
            StudentAssessmentAnswer::where('student_id', $attempt->student_id)
                ->where('school_assessment_id', $attempt->school_assessment_id)
                ->where('status_answer', 'draft')
                ->update(['status_answer' => 'submitted']);

            $attempt->update([
                'status' => 'timeout',
                'finalized_at' => now(),
                'proctor_paused_at' => null,
            ]);

            $assessment = SchoolAssessment::find($attempt->school_assessment_id);

            if ($assessment) {
                $this->summaryService->updateStudentAssessmentSummary($attempt->student_id, $assessment);
            }

            return true;
        });
    }

    /**
     * Distinct (student, root assessment) pairs that have submitted answers but
     * no summary row yet - legacy rows finalized before summaries were written.
     */
    private function missingSummaryQuery(?array $assessmentIds = null)
    {
        $query = DB::table('student_assessment_answers as a')
            ->join('school_assessments as sa', 'sa.id', '=', 'a.school_assessment_id')
            ->leftJoin('student_assessment_summaries as s', function ($join) {
                $join->on('s.student_id', '=', 'a.student_id')
                    ->whereRaw('s.root_assessment_id = COALESCE(sa.parent_assessment_id, sa.id)');
            })
            ->where('a.status_answer', 'submitted')
            ->whereNull('s.id')
            ->select('a.student_id')
            ->selectRaw('COALESCE(sa.parent_assessment_id, sa.id) as root_assessment_id')
            ->selectRaw('MIN(a.school_assessment_id) as school_assessment_id')
            ->groupBy('a.student_id')
            ->groupByRaw('COALESCE(sa.parent_assessment_id, sa.id)');

        if (! empty($assessmentIds)) {
            $placeholders = implode(',', array_fill(0, count($assessmentIds), '?'));
            $query->whereRaw(
                "(a.school_assessment_id IN ($placeholders) OR COALESCE(sa.parent_assessment_id, sa.id) IN ($placeholders))",
                array_merge(array_values($assessmentIds), array_values($assessmentIds))
            );
        }

        return $query;
    }

    public function countMissingSummaryBackfill(?array $assessmentIds = null): int
    {
        return (int) DB::query()
            ->fromSub($this->missingSummaryQuery($assessmentIds), 'missing_summaries')
            ->count();
    }

    /**
     * @return int number of summaries successfully written
     */
    public function backfillMissingSummaries(?array $assessmentIds = null, int $limit = 0): int
    {
        $query = $this->missingSummaryQuery($assessmentIds);

        if ($limit > 0) {
            $query->limit($limit);
        }

        $rows = $query->get();
        $backfilled = 0;

        foreach ($rows as $row) {
            try {
                $assessment = SchoolAssessment::find($row->school_assessment_id);

                if (! $assessment) {
                    continue;
                }

                $this->summaryService->updateStudentAssessmentSummary($row->student_id, $assessment);
                $backfilled++;
            } catch (\Throwable $e) {
                \Log::warning(
                    'ExamAttemptFinalizer: failed to backfill summary for student '.$row->student_id
                    .' assessment '.$row->school_assessment_id.': '.$e->getMessage()
                );
            }
        }

        return $backfilled;
    }
}
