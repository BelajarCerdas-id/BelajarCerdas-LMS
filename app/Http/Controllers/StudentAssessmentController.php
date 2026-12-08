<?php

namespace App\Http\Controllers;

use App\Helpers\ExamStateHeaders;
use App\Helpers\TimezoneHelper;
use App\Models\SchoolAssessment;
use App\Models\SchoolAssessmentQuestion;
use App\Models\SchoolAssessmentType;
use App\Models\SchoolPartner;
use App\Models\StudentAssessmentAnswer;
use App\Models\StudentAssessmentAttempt;
use App\Models\StudentAssessmentSummary;
use App\Models\StudentProjectSubmission;
use App\Models\StudentSchoolClass;
use App\Models\SubjectPassingGradeCriteria;
use Illuminate\Support\Facades\Auth;

class StudentAssessmentController extends Controller
{
    public function studentPreviewAssessment($role, $schoolName, $schoolId, $curriculumId, $mapelId, $assessmentTypeId, $mode = null, $parentAssessmentId = null)
    {
        $getAssessmentType = SchoolAssessmentType::where('id', $assessmentTypeId)->first();

        $getAssessment = SchoolAssessment::where('assessment_type_id', $assessmentTypeId)->first();

        return view('features.lms.student.assessment.student-preview-assessment-schedule', compact('role', 'schoolName', 'schoolId', 'curriculumId', 
            'mapelId', 'assessmentTypeId', 'mode', 'parentAssessmentId', 'getAssessmentType', 'getAssessment'));
    }
    
    public function loadStudentPreviewAssessment($role, $schoolName, $schoolId, $curriculumId, $mapelId, $assessmentTypeId, $semester, $mode = null, $parentAssessmentId = null) 
    {
        $user = Auth::user();
    
        $schoolPartner = SchoolPartner::findOrFail($schoolId);
    
        $timezone = TimezoneHelper::getSchoolTimezone($schoolPartner);
        $timezoneLabel = TimezoneHelper::getTimezoneLabel($timezone);
    
        $assessment = null;
        $rootAssessmentId = null;
    
        if ($parentAssessmentId) {
            $assessment = SchoolAssessment::find($parentAssessmentId);
    
            $rootAssessmentId = $assessment->parent_assessment_id ?? $assessment->id;
        }
        
        $assessments = SchoolAssessment::with(['SchoolAssessmentType', 'SchoolClass', 'Mapel'])->whereHas('SchoolClass.StudentSchoolClass', function ($query) use ($user) {
            $query->where('student_id', $user->id)->where('student_class_status', 'active');
        })->where('assessment_type_id', $assessmentTypeId)->where('semester', $semester)->where('mapel_id', $mapelId)->when(!$mode || $mode === 'main', function ($query) {
                $query->whereNull('parent_assessment_id');
            })
            ->when($mode && $mode !== 'main' && $parentAssessmentId, function ($query) use ($mode, $rootAssessmentId) {
                $query->where('assessment_category', $mode)->where('parent_assessment_id', $rootAssessmentId);
            })
        ->orderBy('created_at', 'desc')->get();
    
        if (!$assessments) {
            return response()->json(['data' => null]);
        }
    
        $schoolYear = $assessments->first()?->SchoolClass?->tahun_ajaran;
    
        $studentClass = StudentSchoolClass::where('student_id', $user->id)->where('student_class_status', 'active')->where(function ($q) {
            $q->whereNull('academic_action')->orWhere('academic_action', '');
        })->first();
    
        $kkm = SubjectPassingGradeCriteria::where('mapel_id', $mapelId)->where('kelas_id', $studentClass?->SchoolClass->kelas_id)->where('school_year', $schoolYear)->latest()->value('kkm_value');
    
        if (!$rootAssessmentId) {
            $rootAssessmentId = $assessments->first()?->id;
        }
    
        $summary = StudentAssessmentSummary::where('student_id', $user->id)->where('root_assessment_id', $rootAssessmentId ?? null)->first();

        $finalScore = null;
    
        $hasPassed = false;
    
        if ($summary) {
    
            $mainScore = $summary->main_score;
            $susulanScore = $summary->susulan_score;
            $remedialScore = $summary->last_remedial_score;
    
            // ambil nilai terbaik (bukan urutan fallback)
            $finalScore = max($mainScore ?? 0, $susulanScore ?? 0, $remedialScore ?? 0
            );
    
            // FLAG PERNAH LULUS ATAU TIDAK
            $hasPassed = ($mainScore !== null && $mainScore >= $kkm) || ($susulanScore !== null && $susulanScore >= $kkm) || ($remedialScore !== null && $remedialScore >= $kkm);
        }
    
        $data = $assessments->filter(function ($assessment) use ($summary, $finalScore, $kkm, $hasPassed, $user) {
    
            $category = strtolower($assessment->assessment_category ?? 'main');
    
            // MAIN -> selalu tampil
            if ($category === 'main') return true;
    
            // SUSULAN -> hanya jika belum ada nilai main DAN belum mengerjakan ujian
            // utama (attempt final/in_progress atau jawaban submitted menutup susulan)
            if ($category === 'susulan') {
                if ($summary && !is_null($summary->main_score)) {
                    return false;
                }

                return $this->susulanBlockedReason($assessment, (int) $user->id) === null;
            }

            if (!$summary) {
                return false;
            }
    
            // REMEDIAL
            if ($category === 'remedial') {
    
                $lastRemedialId = $summary->last_remedial_assessment_id;
    
                // SUDAH PERNAH LULUS -> LOCK (tidak boleh remedial lagi)
                if ($hasPassed) {
                    return $assessment->id <= $lastRemedialId; // hanya history
                }
    
                // BELUM LULUS -> lanjut chain
                if (!$lastRemedialId) return true;
    
                return $assessment->id > $lastRemedialId;
            }
    
            // PENGAYAAN -> kalau lulus
            if ($category === 'pengayaan') {
                return $hasPassed;
            }
    
            return true;
    
        })->values()->map(function ($assessment) use ($user, $timezone, $timezoneLabel) {
    
            $totalQuestions = SchoolAssessmentQuestion::where('school_assessment_id', $assessment->id)->count();
    
            $totalAnswers = StudentAssessmentAnswer::where('student_id', $user->id)->where('school_assessment_id', $assessment->id)->where('status_answer', 'submitted')->count();
    
            $submission = StudentProjectSubmission::where('student_id', $user->id)->where('school_assessment_id', $assessment->id)->first();

            $attempt = StudentAssessmentAttempt::where('student_id', $user->id)->where('school_assessment_id', $assessment->id)->first();

            $examEndDate = TimezoneHelper::parse($assessment->end_date, $timezone);
            if ($attempt && $attempt->expire_time) {
                $attemptExpire = TimezoneHelper::parse($attempt->expire_time, $timezone);
                if ($attemptExpire && (!$examEndDate || $attemptExpire->gt($examEndDate))) {
                    $examEndDate = $attemptExpire->copy()->addMinute();
                }
            }
    
            return [
                'id' => $assessment->id,
                'title' => $assessment->title,
                'timezone' => $timezone,
                'timezone_label' => $timezoneLabel,
                'start_date' => TimezoneHelper::format($assessment->start_date, $timezone),
                'end_date' => $examEndDate ? $examEndDate->format('Y-m-d H:i') : TimezoneHelper::format($assessment->end_date, $timezone),
                'start_date_iso' => TimezoneHelper::formatIso($assessment->start_date, $timezone),
                'end_date_iso' => $examEndDate ? $examEndDate->format('Y-m-d\TH:i:sP') : TimezoneHelper::formatIso($assessment->end_date, $timezone),
                'school_assessment_type' => $assessment->SchoolAssessmentType,
                'assessment_mode' => $assessment->SchoolAssessmentType->assessmentMode->code ?? 'exam',
                'mapel' => $assessment->Mapel->mata_pelajaran ?? '-',
                'assessment_instruction' => $assessment->assessment_instruction ?? '-',
                'assessment_value_file' => $assessment->assessment_value_file,
                'assessment_original_filename' => $assessment->assessment_original_filename,
                'school_class' => $assessment->SchoolClass,
                'total_questions' => $totalQuestions,
                'total_answers' => $totalAnswers,
                'show_score' => $assessment->show_score,
                'attempt_status' => $attempt?->status,
                'attempt_tab_switch_count' => $attempt?->tab_switch_count ?? 0,
                'attempt_expire_time' => $attempt?->expire_time ? $attempt->expire_time->toIso8601String() : null,
                'has_attempt' => (bool) $attempt,
    
                'student_submitted' => $submission ? true : false,
                'student_submission_file' => $submission->file_path ?? null,
                'student_submission_filename' => $submission->original_filename ?? null,
                'student_submission_text' => $submission->text_answer ?? null,
                'student_grading_status_submission' => $submission->grading_status ?? null,
                'student_score_submission' => $submission->score ?? null,
                'teacher_feedback_submission' => $submission->teacher_feedback ?? null,
    
                'resultTestHref' => '/lms/:role/:schoolName/:schoolId/curriculum/:curriculumId/subject/:mapelId/learning/assessment/:assessmentTypeId/semester/:semester/assessment/:assessmentId/result-test',
                'projectResultTestHref' => '/lms/:role/:schoolName/:schoolId/curriculum/:curriculumId/subject/:mapelId/learning/assessment/:assessmentTypeId/semester/:semester/assessment/:assessmentId/project-result'
            ];
        });
    
        return response()->json([
            'data' => $data,
        ]);
    }

    /**
     * Alasan kartu susulan disembunyikan (null = boleh tampil). Sama dengan gate
     * server-side di StudentAssessmentExamController: susulan hanya untuk siswa
     * yang belum mengerjakan ujian utama.
     */
    private function susulanBlockedReason(SchoolAssessment $assessment, int $userId): ?string
    {
        if (strtolower($assessment->assessment_category ?? '') !== 'susulan' || !$assessment->parent_assessment_id) {
            return null;
        }

        $parentId = $assessment->parent_assessment_id;

        $parentAttempt = StudentAssessmentAttempt::where('student_id', $userId)
            ->where('school_assessment_id', $parentId);

        $alreadyDone = (clone $parentAttempt)
            ->where(function ($q) {
                $q->whereNotNull('finalized_at')
                    ->orWhereIn('status', ['submitted', 'timeout', 'cheating']);
            })
            ->exists();

        if ($alreadyDone) {
            return 'Kamu sudah mengerjakan ujian utama, susulan tidak tersedia.';
        }

        if ((clone $parentAttempt)->where('status', 'in_progress')->exists()) {
            return 'Selesaikan ujian utama terlebih dahulu.';
        }

        $hasSubmittedAnswers = StudentAssessmentAnswer::where('student_id', $userId)
            ->where('school_assessment_id', $parentId)
            ->where('status_answer', 'submitted')
            ->exists();

        if ($hasSubmittedAnswers) {
            return 'Kamu sudah mengerjakan ujian utama, susulan tidak tersedia.';
        }

        return null;
    }
    
    public function checkAssessmentStatus($assessmentId)
    {
        $assessment = SchoolAssessment::findOrFail($assessmentId);

        $schoolPartner = SchoolPartner::findOrFail($assessment->school_partner_id);

        $timezone = TimezoneHelper::getSchoolTimezone($schoolPartner);

        $startDate = TimezoneHelper::parse($assessment->start_date, $timezone);
        $endDate = TimezoneHelper::parse($assessment->end_date, $timezone);
        $now = TimezoneHelper::now($timezone);

        $userId = Auth::id();
        if ($userId) {
            $attempt = StudentAssessmentAttempt::where('student_id', $userId)
                ->where('school_assessment_id', $assessmentId)
                ->first();

            // same deadline rule as the exam page, /answer, /end and start-timer:
            // the per-attempt clock wins when it ends EARLIER than the school
            // window, so a reload after the student's own time ran out reports
            // 'expired' instead of 'active'.
            if ($attempt && $attempt->expire_time) {
                $attemptExpire = TimezoneHelper::parse($attempt->expire_time, $timezone);
                if ($attemptExpire && (!$endDate || $attemptExpire->lt($endDate))) {
                    $endDate = $attemptExpire->copy()->addMinute();
                }
            }
        }

        $status = 'active';

        if ($startDate && $now->lt($startDate)) {
            $status = 'not_started';
        } elseif ($endDate && $now->gt($endDate)) {
            $status = 'expired';
        }

        return ExamStateHeaders::noStore(response()->json([
            'status' => $status,
            'start_date' => $startDate?->format('Y-m-d H:i'),
            'end_date' => $endDate?->format('Y-m-d H:i'),
            'start_date_iso' => $startDate?->format('Y-m-d\TH:i:sP'),
            'end_date_iso' => $endDate?->format('Y-m-d\TH:i:sP'),
            'timezone' => $timezone,
            'timezone_label' => TimezoneHelper::getTimezoneLabel($timezone),
            'server_now' => $now->format('Y-m-d H:i:s'),
            'server_now_iso' => $now->format('Y-m-d\TH:i:sP'),
        ]));
    }
}