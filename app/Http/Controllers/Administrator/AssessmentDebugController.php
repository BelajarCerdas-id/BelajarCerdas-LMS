<?php

namespace App\Http\Controllers\Administrator;

use App\Http\Controllers\Controller;
use App\Models\SchoolAssessment;
use App\Models\SchoolPartner;
use App\Models\StudentAssessmentAnswer;
use App\Models\StudentAssessmentAttempt;
use App\Models\StudentAssessmentSummary;
use App\Models\UserAccount;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use App\Helpers\TimezoneHelper;
use App\Services\LMS\AssessmentSummaryService\AssessmentSummaryService;
use App\Services\LMS\ExamAttemptFinalizer;
use App\Models\SchoolAssessmentQuestion;
use App\Models\LmsQuestionBank;
use App\Models\StudentAssessmentAnticheatViolation;
use App\Models\LmsQuestionOption;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class AssessmentDebugController extends Controller
{
    protected AssessmentSummaryService $summaryService;
    protected ExamAttemptFinalizer $finalizer;

    public function __construct(AssessmentSummaryService $summaryService, ExamAttemptFinalizer $finalizer)
    {
        $this->summaryService = $summaryService;
        $this->finalizer = $finalizer;
    }
    /**
     * Otorisasi ketat: Hanya Administrator utama yang dapat mengakses
     */
    protected function authorizeAdmin(): void
    {
        if (!Auth::check() || !in_array(strtolower((string) Auth::user()->role), ['administrator', 'admin', 'office', 'superadmin', 'super admin', 'kepala sekolah', 'kurikulum'])) {
            abort(403, 'Akses ditolak. Halaman debug ini hanya dapat diakses oleh Administrator.');
        }
    }

    /**
     * Halaman Utama Assessment Debugger
     */
    public function index(Request $request, string $role): View
    {
        $this->authorizeAdmin();

        $schools = SchoolPartner::select('id', 'nama_sekolah', 'npsn', 'jenjang_sekolah')
            ->orderBy('nama_sekolah', 'asc')
            ->get();

        $assessmentsList = SchoolAssessment::select('id', 'title', 'school_partner_id', 'assessment_category')
            ->latest('id')
            ->limit(300)
            ->get();

        return view('features.lms.administrator.assessment-debug', compact('role', 'schools', 'assessmentsList'));
    }

    /**
     * Data List Attempt Siswa (AJAX)
     */
    public function getAttempts(Request $request): JsonResponse
    {
        $this->authorizeAdmin();

        // Attempts stuck 'in_progress' past their deadline hide the student's
        // real status from the debugger: finalize a bounded batch lazily.
        $this->finalizer->finalizeExpiredThrottled(100);

        try {
            $search = $request->input('search');
            $schoolId = $request->input('school_id');
            $status = $request->input('status');
            $dateStart = $request->input('date_start') ?: $request->input('date');
            $dateEnd = $request->input('date_end') ?: $dateStart;
            $hasDateFilter = !empty($dateStart);
            $sortBy = $request->input('sort_by', 'latest');
            $cheatingFilter = $request->input('cheating_filter');
            $assessmentId = $request->input('assessment_id');
            $perPageParam = $request->input('per_page');

            $query = StudentAssessmentAttempt::with([
                'UserAccount.StudentProfile.SchoolPartner',
                'UserAccount.StudentSchoolClass.SchoolClass',
                'SchoolAssessment.SchoolAssessmentType',
                'SchoolAssessment.Mapel',
                'SchoolAssessment.SchoolClass',
                'SchoolAssessment.SchoolPartner'
            ]);

            // Status Filter
            if (!empty($status) && $status !== 'all') {
                $query->where('status', $status);
            }

            // School Filter (Always strictly respected)
            if (!empty($schoolId) && $schoolId !== 'all') {
                $query->where(function ($q) use ($schoolId) {
                    $q->whereHas('SchoolAssessment', function ($sa) use ($schoolId) {
                        $sa->where('school_partner_id', $schoolId);
                    })->orWhereHas('UserAccount.StudentProfile', function ($sp) use ($schoolId) {
                        $sp->where('school_partner_id', $schoolId);
                    });
                });
            }

            // Date Filter (start_time or created_at)
            if ($hasDateFilter) {
                $query->where(function ($q) use ($dateStart, $dateEnd) {
                    $q->where(function ($sub) use ($dateStart, $dateEnd) {
                        $sub->whereNotNull('student_assessment_attempts.start_time')
                            ->whereDate('student_assessment_attempts.start_time', '>=', $dateStart)
                            ->whereDate('student_assessment_attempts.start_time', '<=', $dateEnd);
                    })->orWhere(function ($sub) use ($dateStart, $dateEnd) {
                        $sub->whereNull('student_assessment_attempts.start_time')
                            ->whereDate('student_assessment_attempts.created_at', '>=', $dateStart)
                            ->whereDate('student_assessment_attempts.created_at', '<=', $dateEnd);
                    });
                });
            }

            // Assessment Filter
            if (!empty($assessmentId) && $assessmentId !== 'all') {
                $query->where('student_assessment_attempts.school_assessment_id', $assessmentId);
            }

            // Cheating / Tab Switch Filter
            if ($cheatingFilter === 'with_cheating') {
                $query->where('student_assessment_attempts.tab_switch_count', '>', 0);
            } elseif ($cheatingFilter === 'clean') {
                $query->where('student_assessment_attempts.tab_switch_count', '<=', 0);
            }

            // Search
            if (!empty($search)) {
                $query->where(function ($q) use ($search) {
                    $q->whereHas('UserAccount.StudentProfile', function ($sp) use ($search) {
                        $sp->where('nama_lengkap', 'like', "%{$search}%")
                            ->orWhere('nisn', 'like', "%{$search}%")
                            ->orWhere('personal_email', 'like', "%{$search}%");
                    })->orWhereHas('UserAccount', function ($u) use ($search) {
                        $u->where('email', 'like', "%{$search}%");
                    })->orWhereHas('SchoolAssessment', function ($sa) use ($search) {
                        $sa->where('title', 'like', "%{$search}%");
                    })->orWhereHas('SchoolAssessment.SchoolAssessmentType', function ($st) use ($search) {
                        $st->where('name', 'like', "%{$search}%");
                    })->orWhereHas('SchoolAssessment.Mapel', function ($m) use ($search) {
                        $m->where('mata_pelajaran', 'like', "%{$search}%");
                    });
                });
            }

            // Sorting
            switch ($sortBy) {
                case 'oldest':
                    $query->oldest('student_assessment_attempts.updated_at');
                    break;
                case 'cheating':
                    $query->orderByDesc('student_assessment_attempts.tab_switch_count')
                          ->latest('student_assessment_attempts.updated_at');
                    break;
                case 'start_desc':
                    $query->orderByDesc('student_assessment_attempts.start_time')
                          ->latest('student_assessment_attempts.id');
                    break;
                case 'start_asc':
                    $query->orderBy('student_assessment_attempts.start_time')
                          ->oldest('student_assessment_attempts.id');
                    break;
                case 'latest':
                default:
                    $query->latest('student_assessment_attempts.updated_at');
                    break;
            }

            // Summary Counts respecting school filter & date filter
            $baseSummaryQuery = StudentAssessmentAttempt::query();
            if (!empty($schoolId) && $schoolId !== 'all') {
                $baseSummaryQuery->where(function ($q) use ($schoolId) {
                    $q->whereHas('SchoolAssessment', fn($sa) => $sa->where('school_partner_id', $schoolId))
                      ->orWhereHas('UserAccount.StudentProfile', fn($sp) => $sp->where('school_partner_id', $schoolId));
                });
            }
            if ($hasDateFilter) {
                $baseSummaryQuery->where(function ($q) use ($dateStart, $dateEnd) {
                    $q->where(function ($sub) use ($dateStart, $dateEnd) {
                        $sub->whereNotNull('student_assessment_attempts.start_time')
                            ->whereDate('student_assessment_attempts.start_time', '>=', $dateStart)
                            ->whereDate('student_assessment_attempts.start_time', '<=', $dateEnd);
                    })->orWhere(function ($sub) use ($dateStart, $dateEnd) {
                        $sub->whereNull('student_assessment_attempts.start_time')
                            ->whereDate('student_assessment_attempts.created_at', '>=', $dateStart)
                            ->whereDate('student_assessment_attempts.created_at', '<=', $dateEnd);
                    });
                });
            }

            $summaryCounts = [
                'total' => (clone $baseSummaryQuery)->count(),
                'cheating' => (clone $baseSummaryQuery)->where('status', 'cheating')->count(),
                'in_progress' => (clone $baseSummaryQuery)->where('status', 'in_progress')->count(),
                'submitted' => (clone $baseSummaryQuery)->where('status', 'submitted')->count(),
                'timeout' => (clone $baseSummaryQuery)->where('status', 'timeout')->count(),
                'total_assessments' => (!empty($schoolId) && $schoolId !== 'all') 
                    ? SchoolAssessment::where('school_partner_id', $schoolId)->count()
                    : SchoolAssessment::count(),
            ];

            // Determine per_page:
            // "if date filter is chosen throw all data"
            $isThrowAll = false;
            if ($hasDateFilter && (empty($perPageParam) || $perPageParam === 'all' || $request->boolean('throw_all'))) {
                $isThrowAll = true;
                $perPage = 999999;
            } elseif ($perPageParam === 'all' || (int)$perPageParam === -1) {
                $isThrowAll = true;
                $perPage = 999999;
            } else {
                $perPage = max(5, min(1000, (int) ($perPageParam ?: 20)));
            }

            $attempts = $query->paginate($perPage);

            // Ambil skor & butir terjawab untuk attempts ini secara efisien (1 query batch)
            $studentIds = $attempts->getCollection()->pluck('student_id')->unique()->filter()->values();
            $assessmentIds = $attempts->getCollection()->pluck('school_assessment_id')->unique()->filter()->values();

            $scoreMap = collect();
            if ($studentIds->isNotEmpty() && $assessmentIds->isNotEmpty()) {
                $scoreMap = StudentAssessmentAnswer::whereIn('student_id', $studentIds)
                    ->whereIn('school_assessment_id', $assessmentIds)
                    ->groupBy('student_id', 'school_assessment_id')
                    ->select(
                        'student_id',
                        'school_assessment_id',
                        DB::raw('SUM(question_score) as total_score'),
                        DB::raw("COUNT(CASE WHEN answer_value IS NOT NULL AND answer_value != '' AND answer_value != '[]' THEN 1 END) as answered_count"),
                        DB::raw("COUNT(CASE WHEN answer_value IS NOT NULL AND answer_value != '' AND answer_value != '[]' AND question_score > 0 THEN 1 END) as correct_count"),
                        DB::raw("COUNT(CASE WHEN answer_value IS NOT NULL AND answer_value != '' AND answer_value != '[]' AND (question_score <= 0 OR question_score IS NULL) THEN 1 END) as wrong_count"),
                        DB::raw('COUNT(*) as total_answers')
                    )
                    ->get()
                    ->keyBy(fn($r) => "{$r->student_id}_{$r->school_assessment_id}");
            }

            $items = $attempts->getCollection()->map(function ($item) use ($scoreMap) {
                $key = "{$item->student_id}_{$item->school_assessment_id}";
                $scoreData = $scoreMap->get($key);
                $answered = $scoreData ? (int) $scoreData->answered_count : 0;
                $total = $scoreData ? (int) $scoreData->total_answers : 0;
                $item->current_score = $scoreData ? round((float) $scoreData->total_score, 2) : 0;
                $item->answered_count = $answered;
                $item->total_answers = $total;
                $item->correct_count = $scoreData ? (int) $scoreData->correct_count : 0;
                $item->wrong_count = $scoreData ? (int) $scoreData->wrong_count : 0;
                $item->empty_count = max(0, $total - $answered);
                return $item;
            });

            return response()->json([
                'status' => 'success',
                'data' => $items,
                'pagination' => [
                    'current_page' => $attempts->currentPage(),
                    'last_page' => $attempts->lastPage(),
                    'per_page' => $isThrowAll ? 'all' : $attempts->perPage(),
                    'total' => $attempts->total(),
                    'is_all' => $isThrowAll,
                ],
                'summary' => $summaryCounts
            ]);
        } catch (\Throwable $e) {
            \Log::error('AssessmentDebugController@getAttempts error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memuat data: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Buka Kunci Ujian Siswa (Unlock Test)
     * Mengembalikan status ke 'in_progress', reset tab_switch_count ke 0, perpanjang waktu jika habis,
     * dan bersihkan jawaban kosong hasil auto-submit agar siswa dapat melanjutkan ujian.
     */
    public function unlock(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin();

        $attempt = StudentAssessmentAttempt::with('SchoolAssessment')->findOrFail($id);
        $duration = $attempt->SchoolAssessment->duration ?? 60;
        $extraMinutes = (int) $request->input('extra_minutes', $duration);

        if ($extraMinutes <= 0) {
            $extraMinutes = $duration;
        }

        $now = Carbon::now();
        $expireTime = $now->copy()->addMinutes($extraMinutes);

        $attempt->update([
            'status' => 'in_progress',
            'tab_switch_count' => 0,
            'expire_time' => $expireTime,
            'finalized_at' => null
        ]);

        // Bersihkan jawaban yang kosong (null) akibat auto-submit saat timeout/cheating,
        // sehingga soal-soal tersebut kembali berstatus belum dikerjakan / dapat dijawab siswa
        StudentAssessmentAnswer::where('student_id', $attempt->student_id)
            ->where('school_assessment_id', $attempt->school_assessment_id)
            ->whereNull('answer_value')
            ->delete();

        // Opsi: Jika admin mencentang opsi kembalikan semua jawaban ke draft
        if ($request->boolean('reset_to_draft')) {
            StudentAssessmentAnswer::where('student_id', $attempt->student_id)
                ->where('school_assessment_id', $attempt->school_assessment_id)
                ->update(['status_answer' => 'draft']);
        }

        // Opsi: Jika admin memilih hapus seluruh jawaban untuk mulai bersih
        if ($request->boolean('delete_all_answers')) {
            StudentAssessmentAnswer::where('student_id', $attempt->student_id)
                ->where('school_assessment_id', $attempt->school_assessment_id)
                ->delete();
        }

        return response()->json([
            'status' => 'success',
            'message' => "Ujian berhasil dibuka kunci (status: in_progress, pelanggaran: 0, sisa waktu: {$extraMinutes} menit). Soal yang belum terjawab telah dibuka kembali untuk siswa.",
            'data' => $attempt
        ]);
    }

    /**
     * Ubah Status Attempt (in_progress, submitted, cheating, timeout)
     */
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin();

        $request->validate([
            'status' => 'required|in:in_progress,submitted,cheating,timeout'
        ]);

        $attempt = StudentAssessmentAttempt::with('SchoolAssessment')->findOrFail($id);
        $attempt->update([
            'status' => $request->status,
            'finalized_at' => $request->status === 'in_progress' ? null : $attempt->finalized_at,
        ]);

        if ($request->status === 'in_progress') {
            // Bersihkan jawaban kosong agar siswa dapat melanjutkan soal yang belum diisi
            StudentAssessmentAnswer::where('student_id', $attempt->student_id)
                ->where('school_assessment_id', $attempt->school_assessment_id)
                ->whereNull('answer_value')
                ->delete();

            // Jika expire_time sudah lewat, beri perpanjangan durasi dari sekarang
            if (!$attempt->expire_time || $attempt->expire_time->isPast()) {
                $duration = $attempt->SchoolAssessment->duration ?? 60;
                $attempt->update([
                    'expire_time' => Carbon::now()->addMinutes($duration)
                ]);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => "Status attempt berhasil diperbarui menjadi '{$request->status}'.",
            'data' => $attempt
        ]);
    }

    /**
     * Ubah Jumlah Pelanggaran / Tab Switch Count
     */
    public function updateTabSwitchCount(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin();

        $request->validate([
            'tab_switch_count' => 'required|integer|min:0'
        ]);

        $attempt = StudentAssessmentAttempt::findOrFail($id);
        $attempt->update([
            'tab_switch_count' => (int) $request->tab_switch_count
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Jumlah pelanggaran berhasil diperbarui menjadi {$request->tab_switch_count}.",
            'data' => $attempt
        ]);
    }

    /**
     * Update Seluruh Atribut Attempt Sekaligus
     */
    public function updateAttempt(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin();

        $request->validate([
            'status' => 'required|in:in_progress,submitted,cheating,timeout',
            'tab_switch_count' => 'required|integer|min:0',
            'add_minutes' => 'nullable|integer|min:0'
        ]);

        $attempt = StudentAssessmentAttempt::with('SchoolAssessment')->findOrFail($id);

        $updateData = [
            'status' => $request->status,
            'tab_switch_count' => (int) $request->tab_switch_count,
        ];

        if ($request->status === 'in_progress') {
            $updateData['finalized_at'] = null;
        }

        // Jika menambah durasi menit
        if ($request->filled('add_minutes') && (int) $request->add_minutes > 0) {
            $baseTime = ($attempt->expire_time && $attempt->expire_time->isFuture()) 
                ? $attempt->expire_time 
                : Carbon::now();
            $updateData['expire_time'] = $baseTime->copy()->addMinutes((int) $request->add_minutes);
        } elseif ($request->status === 'in_progress' && (!$attempt->expire_time || $attempt->expire_time->isPast())) {
            // Pastikan jika status in_progress, batas waktu tidak dalam kondisi kadaluarsa
            $duration = $attempt->SchoolAssessment->duration ?? 60;
            $updateData['expire_time'] = Carbon::now()->addMinutes($duration);
        }

        $attempt->update($updateData);

        if ($request->status === 'in_progress') {
            // Bersihkan jawaban kosong auto-submit
            StudentAssessmentAnswer::where('student_id', $attempt->student_id)
                ->where('school_assessment_id', $attempt->school_assessment_id)
                ->whereNull('answer_value')
                ->delete();

            if ($request->boolean('reset_to_draft')) {
                StudentAssessmentAnswer::where('student_id', $attempt->student_id)
                    ->where('school_assessment_id', $attempt->school_assessment_id)
                    ->update(['status_answer' => 'draft']);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => "Data attempt berhasil diperbarui.",
            'data' => $attempt
        ]);
    }

    /**
     * Reset Jawaban Siswa untuk Assessment Ini
     */
    public function resetAnswers(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin();

        $attempt = StudentAssessmentAttempt::findOrFail($id);
        $type = $request->input('reset_type', 'empty'); // 'empty', 'all_draft', 'delete_all'

        if ($type === 'delete_all') {
            StudentAssessmentAnswer::where('student_id', $attempt->student_id)
                ->where('school_assessment_id', $attempt->school_assessment_id)
                ->delete();
            $msg = "Seluruh butir jawaban siswa berhasil dihapus bersih.";
        } elseif ($type === 'all_draft') {
            StudentAssessmentAnswer::where('student_id', $attempt->student_id)
                ->where('school_assessment_id', $attempt->school_assessment_id)
                ->update(['status_answer' => 'draft']);
            $msg = "Seluruh jawaban siswa telah diubah statusnya menjadi 'draft'. Siswa dapat mengubah jawaban kembali.";
        } else {
            StudentAssessmentAnswer::where('student_id', $attempt->student_id)
                ->where('school_assessment_id', $attempt->school_assessment_id)
                ->whereNull('answer_value')
                ->delete();
            $msg = "Jawaban kosong / auto-submit berhasil dibersihkan. Siswa dapat melanjutkan soal yang belum dijawab.";
        }

        return response()->json([
            'status' => 'success',
            'message' => $msg
        ]);
    }

    /**
     * Hapus Attempt (Reset Ujian dari Awal termasuk Jawaban)
     */
    public function deleteAttempt(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin();

        $attempt = StudentAssessmentAttempt::findOrFail($id);
        $studentId = $attempt->student_id;
        $assessmentId = $attempt->school_assessment_id;

        // Hapus juga jawaban siswa jika ada
        StudentAssessmentAnswer::where('student_id', $studentId)
            ->where('school_assessment_id', $assessmentId)
            ->delete();

        $attempt->delete();

        return response()->json([
            'status' => 'success',
            'message' => "Attempt dan data jawaban berhasil dihapus. Siswa dapat memulai sesi ujian baru dari awal."
        ]);
    }

    /**
     * Ambil Status RAM Cache Soal Ujian (List Assessment Aktif & Cache State)
     */
    public function getCacheStatus(Request $request): JsonResponse
    {
        $this->authorizeAdmin();

        $search = $request->input('search');
        $schoolId = $request->input('school_id');

        $query = SchoolAssessment::with([
            'SchoolPartner',
            'SchoolClass',
            'Mapel',
            'SchoolAssessmentType'
        ])
        ->withCount('SchoolAssessmentQuestion')
        ->whereHas('SchoolAssessmentQuestion')
        ->latest('start_date');

        if (!empty($schoolId) && $schoolId !== 'all') {
            $query->where('school_partner_id', $schoolId);
        }

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhereHas('Mapel', fn($m) => $m->where('mata_pelajaran', 'like', "%{$search}%"))
                  ->orWhereHas('SchoolClass', fn($c) => $c->where('class_name', 'like', "%{$search}%"));
            });
        }

        $assessments = $query->take(60)->get();

        $cachedCount = 0;
        $uncachedCount = 0;

        $items = $assessments->map(function ($assessment) use (&$cachedCount, &$uncachedCount) {
            $sourceId = ($assessment->parent_assessment_id && in_array(strtolower($assessment->assessment_category ?? ''), ['remedial', 'susulan']))
                ? $assessment->parent_assessment_id
                : $assessment->id;

            $cacheKey = "assessment_questions_pool_{$sourceId}";
            $isCached = Cache::has($cacheKey);
            $questionCount = null;

            if ($isCached) {
                $cachedPool = Cache::get($cacheKey);
                $questionCount = is_countable($cachedPool) ? count($cachedPool) : null;
                $cachedCount++;
            } else {
                $uncachedCount++;
            }

            $startDateStr = '-';
            $endDateStr = '-';
            $statusExam = 'active';

            try {
                $timezone = $assessment->SchoolPartner?->timezone ?: config('app.timezone', 'Asia/Jakarta');
                $schoolNow = Carbon::now($timezone);

                $startDate = $assessment->start_date ? Carbon::parse($assessment->start_date)->setTimezone($timezone) : null;
                $endDate = $assessment->end_date ? Carbon::parse($assessment->end_date)->setTimezone($timezone) : null;

                if ($startDate) {
                    $startDateStr = $startDate->format('d M Y H:i');
                }
                if ($endDate) {
                    $endDateStr = $endDate->format('d M Y H:i');
                }

                if ($startDate && $schoolNow->lt($startDate)) {
                    $statusExam = 'upcoming';
                } elseif ($endDate && $schoolNow->gt($endDate)) {
                    $statusExam = 'expired';
                }
            } catch (\Throwable $e) {
                $statusExam = 'active';
            }

            return [
                'id' => $assessment->id,
                'source_id' => $sourceId,
                'title' => (string) ($assessment->title ?: ($assessment->SchoolAssessmentType->name ?? 'Assessment')),
                'type' => (string) ($assessment->SchoolAssessmentType->name ?? '-'),
                'mapel' => (string) ($assessment->Mapel->mata_pelajaran ?? '-'),
                'class_name' => (string) ($assessment->SchoolClass->class_name ?? '-'),
                'school_name' => (string) ($assessment->SchoolPartner->nama_sekolah ?? '-'),
                'start_date' => $startDateStr,
                'end_date' => $endDateStr,
                'status_exam' => $statusExam,
                'is_cached' => $isCached,
                'cache_key' => $cacheKey,
                'cached_questions_count' => $questionCount,
                'total_questions' => (int) ($assessment->school_assessment_question_count ?? 0),
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $items,
            'summary' => [
                'total' => $items->count(),
                'cached' => $cachedCount,
                'uncached' => $uncachedCount,
                'cache_driver' => config('cache.default', 'file'),
            ]
        ]);
    }

    /**
     * Muat Soal Assessment ke RAM Cache (Pre-load / Warm-up)
     */
    public function warmCache(Request $request, string $id): JsonResponse
    {
        $this->authorizeAdmin();

        if ($id === 'all') {
            $assessments = SchoolAssessment::where('end_date', '>=', now()->subHours(2))
                ->whereHas('SchoolAssessmentQuestion')
                ->get();

            $warmed = 0;
            foreach ($assessments as $assessment) {
                $sourceId = ($assessment->parent_assessment_id && in_array(strtolower($assessment->assessment_category ?? ''), ['remedial', 'susulan']))
                    ? $assessment->parent_assessment_id
                    : $assessment->id;

                $this->executeWarmAssessmentCache($sourceId);
                $warmed++;
            }

            return response()->json([
                'status' => 'success',
                'message' => "Berhasil memuat {$warmed} assessment ke dalam RAM Cache."
            ]);
        }

        $assessment = SchoolAssessment::findOrFail((int) $id);
        $sourceId = ($assessment->parent_assessment_id && in_array(strtolower($assessment->assessment_category ?? ''), ['remedial', 'susulan']))
            ? $assessment->parent_assessment_id
            : $assessment->id;

        $count = $this->executeWarmAssessmentCache($sourceId);

        return response()->json([
            'status' => 'success',
            'message' => "Berhasil memuat {$count} butir soal ke dalam RAM Cache untuk '{$assessment->title}'. Siswa akan memuat soal secara instan (< 1ms)."
        ]);
    }

    /**
     * Bersihkan RAM Cache Soal Assessment (Invalidate / Evict)
     */
    public function clearCache(Request $request, string $id): JsonResponse
    {
        $this->authorizeAdmin();

        if ($id === 'all') {
            $assessments = SchoolAssessment::whereHas('SchoolAssessmentQuestion')->get();
            $cleared = 0;
            foreach ($assessments as $assessment) {
                $sourceId = ($assessment->parent_assessment_id && in_array(strtolower($assessment->assessment_category ?? ''), ['remedial', 'susulan']))
                    ? $assessment->parent_assessment_id
                    : $assessment->id;

                Cache::forget("assessment_questions_pool_{$sourceId}");
                $cleared++;
            }

            return response()->json([
                'status' => 'success',
                'message' => "Seluruh cache RAM soal ({$cleared} assessment) berhasil dibersihkan."
            ]);
        }

        $assessment = SchoolAssessment::findOrFail((int) $id);
        $sourceId = ($assessment->parent_assessment_id && in_array(strtolower($assessment->assessment_category ?? ''), ['remedial', 'susulan']))
            ? $assessment->parent_assessment_id
            : $assessment->id;

        $cacheKey = "assessment_questions_pool_{$sourceId}";
        Cache::forget($cacheKey);

        return response()->json([
            'status' => 'success',
            'message' => "RAM Cache untuk '{$assessment->title}' berhasil dibersihkan. Request berikutnya akan memuat ulang data terbaru dari database."
        ]);
    }

    /**
     * Bersihkan Khusus Cache Tabel Database (MySQL: cache & cache_locks)
     */
    public function clearDatabaseCache(Request $request): JsonResponse
    {
        $this->authorizeAdmin();

        try {
            $deletedCacheCount = 0;
            $deletedLocksCount = 0;

            // 1. Flush via Laravel Database Store driver
            try {
                Cache::store('database')->flush();
            } catch (\Throwable $e) {}

            // 2. Kosongkan langsung baris di tabel `cache` dan `cache_locks`
            if (Schema::hasTable('cache')) {
                $deletedCacheCount = DB::table('cache')->count();
                DB::table('cache')->delete();
            }

            if (Schema::hasTable('cache_locks')) {
                $deletedLocksCount = DB::table('cache_locks')->count();
                DB::table('cache_locks')->delete();
            }

            return response()->json([
                'status' => 'success',
                'message' => "Cache tabel Database MySQL berhasil dikosongkan ({$deletedCacheCount} cache rows & {$deletedLocksCount} lock rows dihapus).",
                'deleted_cache' => $deletedCacheCount,
                'deleted_locks' => $deletedLocksCount,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal membersihkan cache database: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Purge all layers of cache:
     * 1. Application Server Cache (Redis / Database / File)
     * 2. Cloudflare CDN Edge Cache (via API)
     * 3. Client Browsers LocalStorage, SessionStorage & CacheStorage (via global version bump)
     */
    public function purgeGlobalCache(Request $request): JsonResponse
    {
        $this->authorizeAdmin();

        $results = [
            'server_cache' => false,
            'server_message' => '',
            'cloudflare' => null,
            'cloudflare_message' => '',
            'client_cache' => true,
            'client_message' => '',
            'new_version' => null,
        ];

        // 1. CLEAR SERVER APPLICATION CACHE
        try {
            Cache::flush();
            try {
                Artisan::call('view:clear');
            } catch (\Throwable $e) {}

            $results['server_cache'] = true;
            $results['server_message'] = 'Seluruh RAM & Server Application Cache (Redis/DB/Views) berhasil dibersihkan.';
        } catch (\Throwable $e) {
            $results['server_cache'] = false;
            $results['server_message'] = 'Gagal membersihkan cache server: ' . $e->getMessage();
        }

        // 2. BUMP CLIENT CACHE VERSION (Forces all students & users to wipe LocalStorage / ServiceWorker caches)
        $newEpoch = time();
        Cache::forever('global_client_cache_version', $newEpoch);
        $results['new_version'] = $newEpoch;
        $results['client_message'] = "Versi cache klien diperbarui ke epoch {$newEpoch}. Semua browser siswa & pengguna akan otomatis mengosongkan LocalStorage dan memuat ulang data terbaru saat request berikutnya.";

        // 3. PURGE CLOUDFLARE CDN CACHE (If configured)
        $cfZoneId = config('services.cloudflare.zone_id') ?: env('CLOUDFLARE_ZONE_ID');
        $cfToken = config('services.cloudflare.api_token') ?: env('CLOUDFLARE_API_TOKEN');
        $cfEmail = config('services.cloudflare.email') ?: env('CLOUDFLARE_EMAIL');
        $cfKey = config('services.cloudflare.api_key') ?: env('CLOUDFLARE_API_KEY');

        if ($cfZoneId && ($cfToken || ($cfEmail && $cfKey))) {
            try {
                $headers = ['Content-Type' => 'application/json'];
                if ($cfToken) {
                    $headers['Authorization'] = 'Bearer ' . $cfToken;
                } else {
                    $headers['X-Auth-Email'] = $cfEmail;
                    $headers['X-Auth-Key'] = $cfKey;
                }

                $cfResponse = Http::withHeaders($headers)
                    ->timeout(15)
                    ->post("https://api.cloudflare.com/client/v4/zones/{$cfZoneId}/purge_cache", [
                        'purge_everything' => true
                    ]);

                if ($cfResponse->successful() && $cfResponse->json('success')) {
                    $results['cloudflare'] = true;
                    $results['cloudflare_message'] = 'Cloudflare CDN Edge Cache berhasil dibersihkan (Purge Everything).';
                } else {
                    $results['cloudflare'] = false;
                    $errorMsg = $cfResponse->json('errors.0.message') ?? $cfResponse->body();
                    $results['cloudflare_message'] = 'Cloudflare gagal di-purge: ' . $errorMsg;
                }
            } catch (\Throwable $e) {
                $results['cloudflare'] = false;
                $results['cloudflare_message'] = 'Kendala koneksi ke Cloudflare: ' . $e->getMessage();
            }
        } else {
            $results['cloudflare'] = null; // not configured
            $results['cloudflare_message'] = 'Cloudflare dilewati (CLOUDFLARE_ZONE_ID atau API_TOKEN belum diset di .env).';
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Proses pembersihan cache multi-tier selesai.',
            'results' => $results
        ]);
    }

    /**
     * Helper eksekusi warm cache untuk 1 source assessment id
     */
    private function executeWarmAssessmentCache(int $sourceId): int
    {
        $pool = SchoolAssessmentQuestion::with([
            'LmsQuestionBank',
            'LmsQuestionBank.LmsQuestionOption',
            'LmsQuestionBank.Mapel'
        ])
        ->where('school_assessment_id', $sourceId)
        ->whereHas('LmsQuestionBank', function ($q) {
            $q->where('status_bank_soal', 'Publish');
        })
        ->orderBy('id')
        ->get();

        $cacheKey = "assessment_questions_pool_{$sourceId}";
        Cache::put($cacheKey, $pool, now()->addHours(6));

        // Warm up MariaDB InnoDB Buffer Pool disk pages
        try {
            DB::select("
                SELECT COUNT(*) as total_rows
                FROM school_assessment_questions saq
                JOIN lms_question_banks lqb ON saq.question_bank_id = lqb.id
                LEFT JOIN lms_question_options lqo ON lqb.id = lqo.question_bank_id
                WHERE saq.school_assessment_id = ?
            ", [$sourceId]);
        } catch (\Throwable $e) {}

        return $pool->count();
    }

    /**
     * Ambil Daftar Assessment untuk Assessment Views di Debugger (AJAX)
     */
    public function getAssessments(Request $request): JsonResponse
    {
        $this->authorizeAdmin();

        // Keep assessment/attempt counts converging without unbounded work.
        $this->finalizer->finalizeExpiredThrottled(100);

        try {
            $search = $request->input('search');
            $schoolId = $request->input('school_id');
            $category = $request->input('category');
            $statusExam = $request->input('status');
            $dateStart = $request->input('date_start') ?: $request->input('date');
            $dateEnd = $request->input('date_end') ?: $dateStart;
            $hasDateFilter = !empty($dateStart);
            $perPageParam = $request->input('per_page');

            $query = SchoolAssessment::with([
                'SchoolPartner',
                'SchoolClass',
                'Mapel',
                'SchoolAssessmentType'
            ])
            ->withCount('SchoolAssessmentQuestion')
            ->withSum('SchoolAssessmentQuestion as total_weight', 'question_weight')
            ->latest('id');

            if (!empty($schoolId) && $schoolId !== 'all') {
                $query->where('school_partner_id', $schoolId);
            }

            if (!empty($category) && $category !== 'all') {
                $query->where('assessment_category', $category);
            }

            if ($hasDateFilter) {
                $query->where(function ($q) use ($dateStart, $dateEnd) {
                    $q->where(function ($sub) use ($dateStart, $dateEnd) {
                        $sub->whereNotNull('start_date')
                            ->whereDate('start_date', '>=', $dateStart)
                            ->whereDate('start_date', '<=', $dateEnd);
                    })->orWhere(function ($sub) use ($dateStart, $dateEnd) {
                        $sub->whereNull('start_date')
                            ->whereDate('created_at', '>=', $dateStart)
                            ->whereDate('created_at', '<=', $dateEnd);
                    });
                });
            }

            if (!empty($search)) {
                $query->where(function ($q) use ($search) {
                    $q->where('title', 'like', "%{$search}%")
                      ->orWhereHas('Mapel', fn($m) => $m->where('mata_pelajaran', 'like', "%{$search}%"))
                      ->orWhereHas('SchoolClass', fn($c) => $c->where('class_name', 'like', "%{$search}%"))
                      ->orWhereHas('SchoolPartner', fn($p) => $p->where('nama_sekolah', 'like', "%{$search}%"))
                      ->orWhereHas('SchoolAssessmentType', fn($t) => $t->where('name', 'like', "%{$search}%"));
                });
            }

            // Summary counts respecting school & date
            $baseAsmSummary = SchoolAssessment::query();
            if (!empty($schoolId) && $schoolId !== 'all') {
                $baseAsmSummary->where('school_partner_id', $schoolId);
            }
            if ($hasDateFilter) {
                $baseAsmSummary->where(function ($q) use ($dateStart, $dateEnd) {
                    $q->where(function ($sub) use ($dateStart, $dateEnd) {
                        $sub->whereNotNull('start_date')
                            ->whereDate('start_date', '>=', $dateStart)
                            ->whereDate('start_date', '<=', $dateEnd);
                    })->orWhere(function ($sub) use ($dateStart, $dateEnd) {
                        $sub->whereNull('start_date')
                            ->whereDate('created_at', '>=', $dateStart)
                            ->whereDate('created_at', '<=', $dateEnd);
                    });
                });
            }

            $totalAssessments = (clone $baseAsmSummary)->count();
            $remedialCount = (clone $baseAsmSummary)->whereIn('assessment_category', ['remedial', 'susulan'])->count();

            // "if date filter is chosen throw all data"
            $isThrowAll = false;
            if ($hasDateFilter && (empty($perPageParam) || $perPageParam === 'all')) {
                $isThrowAll = true;
                $perPage = 999999;
            } elseif ($perPageParam === 'all' || (int)$perPageParam === -1) {
                $isThrowAll = true;
                $perPage = 999999;
            } else {
                $perPage = max(5, min(1000, (int) ($perPageParam ?: 15)));
            }

            $paginated = $query->paginate($perPage);
            $assessmentIds = $paginated->getCollection()->pluck('id')->toArray();

            // Aggregates for attempts & scores
            $attemptStats = StudentAssessmentAttempt::whereIn('school_assessment_id', $assessmentIds)
                ->select(
                    'school_assessment_id',
                    DB::raw('COUNT(*) as total_attempts'),
                    DB::raw('COUNT(CASE WHEN status = "submitted" THEN 1 END) as submitted_count'),
                    DB::raw('COUNT(CASE WHEN status = "cheating" THEN 1 END) as cheating_count'),
                    DB::raw('COUNT(CASE WHEN status = "in_progress" THEN 1 END) as in_progress_count'),
                    DB::raw('COUNT(CASE WHEN status = "timeout" THEN 1 END) as timeout_count')
                )
                ->groupBy('school_assessment_id')
                ->get()
                ->keyBy('school_assessment_id');

            // Answer scores stats per assessment
            $answerStats = StudentAssessmentAnswer::whereIn('school_assessment_id', $assessmentIds)
                ->select(
                    'school_assessment_id',
                    'student_id',
                    DB::raw('SUM(question_score) as student_total_score')
                )
                ->groupBy('school_assessment_id', 'student_id')
                ->get()
                ->groupBy('school_assessment_id')
                ->map(function ($rows) {
                    $scores = $rows->pluck('student_total_score');
                    return [
                        'participants_with_answers' => $scores->count(),
                        'avg_score' => $scores->count() > 0 ? round($scores->avg(), 2) : 0,
                        'max_score' => $scores->count() > 0 ? round($scores->max(), 2) : 0,
                        'min_score' => $scores->count() > 0 ? round($scores->min(), 2) : 0,
                    ];
                });

            $items = $paginated->getCollection()->map(function ($assessment) use ($attemptStats, $answerStats) {
                $timezone = $assessment->SchoolPartner?->timezone ?: config('app.timezone', 'Asia/Jakarta');
                $schoolNow = Carbon::now($timezone);
                $startDate = $assessment->start_date ? Carbon::parse($assessment->start_date)->setTimezone($timezone) : null;
                $endDate = $assessment->end_date ? Carbon::parse($assessment->end_date)->setTimezone($timezone) : null;

                $itemExamStatus = 'active';
                if ($startDate && $schoolNow->lt($startDate)) {
                    $itemExamStatus = 'upcoming';
                } elseif ($endDate && $schoolNow->gt($endDate)) {
                    $itemExamStatus = 'expired';
                }

                $sourceId = ($assessment->parent_assessment_id && in_array(strtolower($assessment->assessment_category ?? ''), ['remedial', 'susulan']))
                    ? $assessment->parent_assessment_id
                    : $assessment->id;
                $isCached = Cache::has("assessment_questions_pool_{$sourceId}");

                $totalQuestions = (int) ($assessment->school_assessment_question_count ?? 0);
                $totalWeight = (float) ($assessment->total_weight ?? 0);

                if ($totalQuestions === 0 && $assessment->parent_assessment_id) {
                    $totalQuestions = SchoolAssessmentQuestion::where('school_assessment_id', $sourceId)->count();
                    $totalWeight = (float) SchoolAssessmentQuestion::where('school_assessment_id', $sourceId)->sum('question_weight');
                }

                $att = $attemptStats->get($assessment->id);
                $ans = $answerStats->get($assessment->id);

                return [
                    'id' => $assessment->id,
                    'parent_assessment_id' => $assessment->parent_assessment_id,
                    'title' => (string) ($assessment->title ?: ($assessment->SchoolAssessmentType->name ?? 'Assessment')),
                    'type' => (string) ($assessment->SchoolAssessmentType->name ?? '-'),
                    'category' => (string) ($assessment->assessment_category ?: 'main'),
                    'mapel' => (string) ($assessment->Mapel->mata_pelajaran ?? '-'),
                    'class_name' => (string) ($assessment->SchoolClass->class_name ?? '-'),
                    'school_name' => (string) ($assessment->SchoolPartner->nama_sekolah ?? '-'),
                    'school_id' => $assessment->school_partner_id,
                    'duration' => (int) ($assessment->duration ?? 0),
                    'start_date' => $startDate ? $startDate->format('d M Y H:i') : '-',
                    'end_date' => $endDate ? $endDate->format('d M Y H:i') : '-',
                    'status_exam' => $itemExamStatus,
                    'is_cached' => $isCached,
                    'total_questions' => $totalQuestions,
                    'total_weight' => round($totalWeight, 2),
                    'total_attempts' => (int) ($att->total_attempts ?? 0),
                    'submitted_count' => (int) ($att->submitted_count ?? 0),
                    'in_progress_count' => (int) ($att->in_progress_count ?? 0),
                    'cheating_count' => (int) ($att->cheating_count ?? 0),
                    'timeout_count' => (int) ($att->timeout_count ?? 0),
                    'avg_score' => $ans['avg_score'] ?? 0,
                    'max_score' => $ans['max_score'] ?? 0,
                    'min_score' => $ans['min_score'] ?? 0,
                    'participants_count' => max((int)($att->total_attempts ?? 0), (int)($ans['participants_with_answers'] ?? 0)),
                ];
            });

            // Filter status_exam in collection if requested
            if (!empty($statusExam) && $statusExam !== 'all') {
                $items = $items->filter(fn($item) => $item['status_exam'] === $statusExam)->values();
            }

            return response()->json([
                'status' => 'success',
                'data' => $items,
                'pagination' => [
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'per_page' => $isThrowAll ? 'all' : $paginated->perPage(),
                    'total' => $paginated->total(),
                    'is_all' => $isThrowAll,
                ],
                'summary' => [
                    'total_assessments' => $totalAssessments,
                    'remedial_susulan' => $remedialCount,
                    'total_attempts' => StudentAssessmentAttempt::count(),
                ]
            ]);
        } catch (\Throwable $e) {
            \Log::error('AssessmentDebugController@getAssessments error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memuat daftar assessment: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Dapatkan ID assessment sumber butir soal (menangani remedial & susulan yang mewarisi butir soal dari parent)
     */
    protected function getQuestionSourceAssessmentId(SchoolAssessment $assessment): int
    {
        if (SchoolAssessmentQuestion::where('school_assessment_id', $assessment->id)->exists()) {
            return $assessment->id;
        }

        if ($assessment->parent_assessment_id) {
            $parent = SchoolAssessment::find($assessment->parent_assessment_id);
            if ($parent) {
                if (SchoolAssessmentQuestion::where('school_assessment_id', $parent->id)->exists()) {
                    return $parent->id;
                }
                if ($parent->parent_assessment_id) {
                    $root = SchoolAssessment::find($parent->parent_assessment_id);
                    if ($root && SchoolAssessmentQuestion::where('school_assessment_id', $root->id)->exists()) {
                        return $root->id;
                    }
                }
            }
            return $assessment->parent_assessment_id;
        }

        return $assessment->id;
    }

    /**
     * Ambil Detail Assessment Lengkap (Info, Daftar Soal & Kunci, Daftar Peserta & Nilai)
     */
    public function getAssessmentDetail(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin();

        try {
            $assessment = SchoolAssessment::with([
                'SchoolPartner',
                'SchoolClass',
                'Mapel',
                'SchoolAssessmentType',
                'UserAccount.studentProfile',
                'parentAssessment'
            ])
            ->findOrFail($id);

            $timezone = $assessment->SchoolPartner?->timezone ?: config('app.timezone', 'Asia/Jakarta');
            $startDate = $assessment->start_date ? Carbon::parse($assessment->start_date)->setTimezone($timezone) : null;
            $endDate = $assessment->end_date ? Carbon::parse($assessment->end_date)->setTimezone($timezone) : null;

            // Load Soal (Fallback ke parent jika child assessment remedial / susulan)
            $sourceAssessmentId = $this->getQuestionSourceAssessmentId($assessment);

            $questions = SchoolAssessmentQuestion::with([
                'LmsQuestionBank.LmsQuestionOption'
            ])
            ->where('school_assessment_id', $sourceAssessmentId)
            ->orderBy('id')
            ->get()
            ->map(function ($sq, $index) {
                $bank = $sq->LmsQuestionBank;
                $options = $bank?->LmsQuestionOption ? $bank->LmsQuestionOption->map(function ($opt) {
                    return [
                        'id' => $opt->id,
                        'key' => (string) $opt->options_key,
                        'value' => (string) strip_tags($opt->options_value ?? ''),
                        'is_correct' => (bool) $opt->is_correct,
                        'extra_data' => $opt->extra_data,
                    ];
                }) : [];

                return [
                    'number' => $index + 1,
                    'id' => $sq->id,
                    'question_bank_id' => $sq->question_bank_id,
                    'weight' => (float) $sq->question_weight,
                    'tipe_soal' => (string) ($bank?->tipe_soal ?? '-'),
                    'difficulty' => (string) ($bank?->difficulty ?? '-'),
                    'question_text' => (string) strip_tags($bank?->questions ?? ''),
                    'options' => $options,
                ];
            });

            // Load Peserta Ujian
            $attempts = StudentAssessmentAttempt::with([
                'UserAccount.studentProfile.SchoolPartner',
                'UserAccount.StudentSchoolClass.SchoolClass'
            ])
            ->where('school_assessment_id', $id)
            ->get()
            ->keyBy('student_id');

            $answersGrouped = StudentAssessmentAnswer::where('school_assessment_id', $id)
                ->select(
                    'student_id',
                    DB::raw('COUNT(*) as total_answers'),
                    DB::raw("COUNT(CASE WHEN answer_value IS NOT NULL AND answer_value != '' AND answer_value != '[]' THEN 1 END) as answered_count"),
                    DB::raw("COUNT(CASE WHEN answer_value IS NOT NULL AND answer_value != '' AND answer_value != '[]' AND question_score > 0 THEN 1 END) as correct_count"),
                    DB::raw("COUNT(CASE WHEN answer_value IS NOT NULL AND answer_value != '' AND answer_value != '[]' AND (question_score <= 0 OR question_score IS NULL) THEN 1 END) as wrong_count"),
                    DB::raw("COUNT(CASE WHEN answer_value IS NULL OR answer_value = '' OR answer_value = '[]' THEN 1 END) as unanswered_count"),
                    DB::raw('SUM(question_score) as total_score')
                )
                ->groupBy('student_id')
                ->get()
                ->keyBy('student_id');

            $allStudentIds = $attempts->keys()->merge($answersGrouped->keys())->unique()->values();

            $students = UserAccount::with([
                'studentProfile',
                'StudentSchoolClass.SchoolClass'
            ])
            ->whereIn('id', $allStudentIds)
            ->get();

            $totalQuestionsCount = $questions->count();

            $participants = $students->map(function ($student) use ($attempts, $answersGrouped, $timezone, $totalQuestionsCount) {
                $att = $attempts->get($student->id);
                $ans = $answersGrouped->get($student->id);

                $startTime = $att?->start_time ? Carbon::parse($att->start_time)->setTimezone($timezone)->format('d M Y H:i') : '-';
                $expireTime = $att?->expire_time ? Carbon::parse($att->expire_time)->setTimezone($timezone)->format('d M Y H:i') : '-';

                $answered = (int) ($ans?->answered_count ?? 0);
                $correct = (int) ($ans?->correct_count ?? 0);
                $wrong = (int) ($ans?->wrong_count ?? 0);
                $empty = $totalQuestionsCount > 0 ? max(0, $totalQuestionsCount - $answered) : (int) ($ans?->unanswered_count ?? 0);

                return [
                    'student_id' => $student->id,
                    'attempt_id' => $att?->id,
                    'name' => $student->studentProfile?->nama_lengkap ?? 'Tanpa Nama',
                    'nis' => $student->studentProfile?->nis ?? $student->studentProfile?->nisn ?? '-',
                    'class_name' => $student->StudentSchoolClass?->first()?->SchoolClass?->class_name ?? '-',
                    'status' => (string) ($att?->status ?? ($ans ? 'submitted' : 'not_started')),
                    'tab_switch_count' => (int) ($att?->tab_switch_count ?? 0),
                    'total_answers' => (int) ($ans?->total_answers ?? 0),
                    'answered_count' => $answered,
                    'correct_count' => $correct,
                    'wrong_count' => $wrong,
                    'empty_count' => $empty,
                    'total_score' => round((float) ($ans?->total_score ?? 0), 2),
                    'start_time' => $startTime,
                    'expire_time' => $expireTime,
                ];
            })->sortByDesc('total_score')->values();

            return response()->json([
                'status' => 'success',
                'data' => [
                    'assessment' => [
                        'id' => $assessment->id,
                        'title' => (string) ($assessment->title ?: ($assessment->SchoolAssessmentType->name ?? 'Assessment')),
                        'type' => (string) ($assessment->SchoolAssessmentType->name ?? '-'),
                        'category' => (string) ($assessment->assessment_category ?: 'main'),
                        'mapel' => (string) ($assessment->Mapel->mata_pelajaran ?? '-'),
                        'class_name' => (string) ($assessment->SchoolClass->class_name ?? '-'),
                        'school_name' => (string) ($assessment->SchoolPartner->nama_sekolah ?? '-'),
                        'duration' => (int) ($assessment->duration ?? 0),
                        'start_date' => $startDate ? $startDate->format('d M Y H:i') : '-',
                        'end_date' => $endDate ? $endDate->format('d M Y H:i') : '-',
                        'parent_title' => $assessment->parentAssessment?->title,
                        'instruction' => (string) strip_tags($assessment->assessment_instruction ?? ''),
                        'shuffle_questions' => (bool) $assessment->shuffle_questions,
                        'shuffle_options' => (bool) $assessment->shuffle_options,
                        'show_score' => (bool) $assessment->show_score,
                    ],
                    'questions' => $questions,
                    'participants' => $participants,
                    'summary' => [
                        'total_questions' => $questions->count(),
                        'total_weight' => round($questions->sum('weight'), 2),
                        'total_participants' => $participants->count(),
                        'avg_score' => $participants->count() > 0 ? round($participants->avg('total_score'), 2) : 0,
                        'highest_score' => $participants->count() > 0 ? round($participants->max('total_score'), 2) : 0,
                        'lowest_score' => $participants->count() > 0 ? round($participants->min('total_score'), 2) : 0,
                    ]
                ]
            ]);
        } catch (\Throwable $e) {
            \Log::error('AssessmentDebugController@getAssessmentDetail error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memuat detail assessment: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Helper Hitung Ulang Seluruh Jawaban Siswa pada Suatu Assessment
     */
    protected function recalculateStudentAnswers(SchoolAssessment $assessment, int $studentId, bool $markDraftAsSubmitted = false): array
    {
        $draftPromoted = 0;
        if ($markDraftAsSubmitted) {
            // Hanya jawaban draft milik siswa ini pada assessment ini yang difinalisasi.
            // Skor essay tidak disentuh dan question_score tidak diubah di sini.
            $draftPromoted = StudentAssessmentAnswer::where('student_id', $studentId)
                ->where('school_assessment_id', $assessment->id)
                ->where('status_answer', 'draft')
                ->update(['status_answer' => 'submitted']);
        }

        $sourceAssessmentId = $this->getQuestionSourceAssessmentId($assessment);

        $schoolQuestions = SchoolAssessmentQuestion::with([
            'LmsQuestionBank.LmsQuestionOption'
        ])
        ->where('school_assessment_id', $sourceAssessmentId)
        ->get()
        ->keyBy('id');

        $totalQuestions = $schoolQuestions->count();
        $assessmentCategory = strtolower($assessment->assessment_category ?? '');
        $isRemedial = $assessmentCategory === 'remedial';
        $scorePerQuestion = $totalQuestions > 0 ? (100 / $totalQuestions) : 0;

        if ($isRemedial && $assessment->parent_assessment_id) {
            // target remedial = soal salah/kosong pada exam sebelumnya; sumber yang sama
            // dengan form dan denominator summary (cache key lama sudah tidak dipakai).
            $wrongBankIds = $this->summaryService->remedialTargetBankIds($assessment, $studentId);

            if (empty($wrongBankIds)) {
                $totalRemedialQuestions = SchoolAssessmentQuestion::where('school_assessment_id', $sourceAssessmentId)->count();
            } else {
                $totalRemedialQuestions = count($wrongBankIds);
            }
            if ($totalRemedialQuestions > 0) {
                $scorePerQuestion = 100 / $totalRemedialQuestions;
            }
        }

        $answers = StudentAssessmentAnswer::where('student_id', $studentId)
            ->where('school_assessment_id', $assessment->id)
            ->get();

        $oldTotalScore = $answers->sum('question_score');
        $updatedCount = 0;

        foreach ($answers as $answer) {
            $schoolQuestion = $schoolQuestions->get($answer->school_assessment_question_id);
            if (!$schoolQuestion || !$schoolQuestion->LmsQuestionBank) {
                continue;
            }

            $question = $schoolQuestion->LmsQuestionBank;

            // Jangan pernah recount butir soal tipe ESSAY karena dinilai manual oleh guru
            if (strtoupper(trim($question->tipe_soal ?? '')) === 'ESSAY') {
                continue;
            }

            $answerData = $answer->answer_value;
            if (is_string($answerData)) {
                $decoded = json_decode($answerData, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $answerData = $decoded;
                }
            }
            if ($answerData === '' || $answerData === [] || $answerData === null) {
                $answerData = null;
            }

            $score = 0;
            if ($answerData !== null) {
                switch ($question->tipe_soal) {
                    case 'MCQ':
                        // Normalisasi: terima skalar atau array satu elemen. Array
                        // multi-elemen ambigu untuk MCQ tunggal, jadi skor 0.
                        $mcqAnswer = $answerData;
                        if (is_array($mcqAnswer)) {
                            $mcqAnswer = count($mcqAnswer) === 1 ? reset($mcqAnswer) : null;
                        }
                        $mcqAnswer = is_scalar($mcqAnswer) ? trim((string) $mcqAnswer) : null;

                        $correctOption = $question->LmsQuestionOption->firstWhere('is_correct', 1);
                        if ($mcqAnswer !== null && $mcqAnswer !== '' && $correctOption
                            && $mcqAnswer === trim((string) $correctOption->options_key)) {
                            $score = $isRemedial ? $scorePerQuestion : $schoolQuestion->question_weight;
                        }
                        break;

                    case 'MCMA':
                        // Non-array tidak dinilai — sama dengan resolver live
                        // (studentAssessmentExamAnswer / calculateSingleQuestionScore).
                        // Menilai skalar sebagai daftar satu elemen membuat recount
                        // menulis angka berbeda dari jalur live.
                        if (!is_array($answerData)) {
                            break;
                        }
                        if (is_array($answerData)) {
                            $correctOptions = $question->LmsQuestionOption
                                ->where('is_correct', 1)
                                ->pluck('options_key')
                                ->map(fn($val) => trim((string)$val))
                                ->toArray();

                            $totalCorrect = count($correctOptions);
                            if ($totalCorrect > 0) {
                                // Skor parsial proporsional: setiap opsi benar yang
                                // dipilih mendapat bagian bobot soal. Opsi salah
                                // diabaikan (tanpa penalti) — sama dengan resolver
                                // live, supaya recount tidak menulis angka berbeda.
                                // Bobot = question_weight, persis seperti jalur live.
                                $maxScore = (float) $schoolQuestion->question_weight;
                                $normalizedAnswers = array_unique(array_map(fn($val) => trim((string)$val), $answerData));
                                $correctSelected = count(array_intersect($normalizedAnswers, $correctOptions));
                                $score = round(($correctSelected / $totalCorrect) * $maxScore, 2);
                            }
                        }
                        break;

                    case 'MATCHING':
                        if (is_array($answerData)) {
                            $correctPairs = $question->LmsQuestionOption
                                ->filter(function ($opt) {
                                    return isset($opt->extra_data['side']) && $opt->extra_data['side'] === 'left';
                                })
                                ->mapWithKeys(function ($opt) {
                                    return [$opt->options_key => $opt->extra_data['pair_with'] ?? null];
                                })
                                ->toArray();

                            ksort($correctPairs);
                            ksort($answerData);

                            if ($correctPairs === $answerData) {
                                $score = $isRemedial ? $scorePerQuestion : $schoolQuestion->question_weight;
                            }
                        }
                        break;

                    case 'PG_KOMPLEKS':
                        // Hanya array yang bisa dibandingkan; jangan ksort() non-array.
                        if (!is_array($answerData)) {
                            break;
                        }

                        $correctAnswers = $question->LmsQuestionOption
                            ->filter(function ($opt) {
                                return isset($opt->extra_data['side']) && $opt->extra_data['side'] === 'item';
                            })
                            ->mapWithKeys(function ($opt) {
                                return [trim((string) $opt->options_key) => trim((string) ($opt->extra_data['answer'] ?? ''))];
                            })
                            ->filter(function ($expected) {
                                // Item tanpa kunci jawaban bukan butir yang bisa dinilai.
                                return $expected !== '';
                            })
                            ->toArray();

                        $totalItems = count($correctAnswers);

                        if ($totalItems > 0) {
                            // Skor parsial per pasangan kiri->kanan; item kosong
                            // dihitung salah, key ekstra diabaikan. Bobot =
                            // question_weight, sama dengan resolver live.
                            $maxScore = (float) $schoolQuestion->question_weight;
                            $normalizedAnswers = [];
                            foreach ($answerData as $leftKey => $value) {
                                $normalizedAnswers[trim((string) $leftKey)] = is_scalar($value)
                                    ? trim((string) $value)
                                    : null;
                            }

                            $correctCount = 0;
                            foreach ($correctAnswers as $leftKey => $expected) {
                                // Hanya nilai siswa yang benar-benar terisi (string
                                // non-kosong) yang boleh cocok; false/''/null tidak.
                                $studentValue = $normalizedAnswers[$leftKey] ?? null;
                                if (is_string($studentValue)
                                    && $studentValue !== ''
                                    && $studentValue === $expected) {
                                    $correctCount++;
                                }
                            }

                            $score = round(($correctCount / $totalItems) * $maxScore, 2);
                        }
                        break;
                }
            }

            $roundedScore = round($score, 2);
            $answer->update(['question_score' => $roundedScore]);
            $updatedCount++;
        }

        // Sinkronkan ke StudentAssessmentSummary
        $this->summaryService->updateStudentAssessmentSummary($studentId, $assessment);

        $newTotalScore = StudentAssessmentAnswer::where('student_id', $studentId)
            ->where('school_assessment_id', $assessment->id)
            ->sum('question_score');

        $rootAssessmentId = $assessment->parent_assessment_id ?: $assessment->id;
        $summary = StudentAssessmentSummary::where('student_id', $studentId)
            ->where('root_assessment_id', $rootAssessmentId)
            ->first();

        return [
            'answers_count' => $answers->count(),
            'updated_count' => $updatedCount,
            'old_total_score' => round($oldTotalScore, 2),
            'new_total_score' => round($newTotalScore, 2),
            'draft_promoted' => $draftPromoted,
            'summary' => $summary,
        ];
    }

    /**
     * Kalimat tambahan pada pesan recount saat ada jawaban draft yang difinalisasi.
     */
    protected function draftPromotionMessageSuffix(int $count): string
    {
        return $count > 0 ? " {$count} jawaban draft diubah menjadi submitted." : '';
    }

    /**
     * Hitung Ulang Nilai Siswa Berdasarkan Attempt ID (Recount Attempt)
     */
    public function recountAttempt(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin();

        $attempt = StudentAssessmentAttempt::with('SchoolAssessment', 'UserAccount.studentProfile')->findOrFail($id);
        $assessment = $attempt->SchoolAssessment;

        if (!$assessment) {
            return response()->json([
                'status' => 'error',
                'message' => 'Assessment tidak ditemukan untuk attempt ini.'
            ], 404);
        }

        $studentName = $attempt->UserAccount?->studentProfile?->nama_lengkap ?? 'Siswa';
        $result = $this->recalculateStudentAnswers(
            $assessment,
            $attempt->student_id,
            $request->boolean('mark_draft_as_submitted')
        );

        return response()->json([
            'status' => 'success',
            'message' => "Nilai untuk {$studentName} berhasil dihitung ulang. Skor sebelumnya: {$result['old_total_score']} -> Skor baru: {$result['new_total_score']}." . $this->draftPromotionMessageSuffix($result['draft_promoted']),
            'data' => [
                'attempt_id' => $attempt->id,
                'student_id' => $attempt->student_id,
                'student_name' => $studentName,
                'assessment_id' => $assessment->id,
                'old_total_score' => $result['old_total_score'],
                'new_total_score' => $result['new_total_score'],
                'answers_count' => $result['answers_count'],
                'draft_promoted' => $result['draft_promoted'],
                'summary' => $result['summary'],
            ]
        ]);
    }

    /**
     * Hitung Ulang Sekaligus Sejumlah Sesi Ujian (Batch Recount Selected Attempts)
     */
    public function recountSelectedAttempts(Request $request): JsonResponse
    {
        $this->authorizeAdmin();

        $request->validate([
            'attempt_ids' => 'required|array|min:1',
            'attempt_ids.*' => 'integer|exists:student_assessment_attempts,id',
            'mark_draft_as_submitted' => 'sometimes|boolean',
        ]);

        $markDraftAsSubmitted = $request->boolean('mark_draft_as_submitted');
        $attemptIds = $request->input('attempt_ids', []);
        $attempts = StudentAssessmentAttempt::with('SchoolAssessment', 'UserAccount.studentProfile')
            ->whereIn('id', $attemptIds)
            ->get();

        if ($attempts->isEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak ada sesi ujian yang valid ditemukan untuk dihitung ulang.'
            ], 404);
        }

        $results = [];
        $successCount = 0;
        $failedCount = 0;
        $draftPromotedTotal = 0;

        foreach ($attempts as $attempt) {
            $assessment = $attempt->SchoolAssessment;
            $studentName = $attempt->UserAccount?->studentProfile?->nama_lengkap ?? "Siswa #{$attempt->student_id}";

            if (!$assessment) {
                $failedCount++;
                $results[] = [
                    'attempt_id' => $attempt->id,
                    'student_name' => $studentName,
                    'status' => 'failed',
                    'message' => 'Assessment tidak ditemukan.'
                ];
                continue;
            }

            try {
                $res = $this->recalculateStudentAnswers($assessment, $attempt->student_id, $markDraftAsSubmitted);
                $successCount++;
                $draftPromotedTotal += $res['draft_promoted'];
                $results[] = [
                    'attempt_id' => $attempt->id,
                    'student_name' => $studentName,
                    'assessment_title' => $assessment->title,
                    'status' => 'success',
                    'old_total_score' => $res['old_total_score'],
                    'new_total_score' => $res['new_total_score'],
                    'draft_promoted' => $res['draft_promoted'],
                ];
            } catch (\Throwable $e) {
                $failedCount++;
                $results[] = [
                    'attempt_id' => $attempt->id,
                    'student_name' => $studentName,
                    'status' => 'failed',
                    'message' => $e->getMessage()
                ];
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => "Selesai memproses recount untuk {$successCount} sesi ujian" . ($failedCount > 0 ? " ({$failedCount} gagal)." : ".") . $this->draftPromotionMessageSuffix($draftPromotedTotal),
            'data' => [
                'total_selected' => count($attemptIds),
                'success_count' => $successCount,
                'failed_count' => $failedCount,
                'draft_promoted_total' => $draftPromotedTotal,
                'items' => $results,
            ]
        ]);
    }

    /**
     * Hitung Ulang Nilai Siswa Tertentu pada Suatu Assessment (Recount Per User)
     */
    public function recountUser(Request $request): JsonResponse
    {
        $this->authorizeAdmin();

        $request->validate([
            'assessment_id' => 'required|integer|exists:school_assessments,id',
            'student_id' => 'required|integer|exists:user_accounts,id',
            'mark_draft_as_submitted' => 'sometimes|boolean',
        ]);

        $assessment = SchoolAssessment::findOrFail($request->assessment_id);
        $student = UserAccount::with('studentProfile')->findOrFail($request->student_id);
        $studentName = $student->studentProfile?->nama_lengkap ?? 'Siswa';

        $result = $this->recalculateStudentAnswers(
            $assessment,
            $request->student_id,
            $request->boolean('mark_draft_as_submitted')
        );

        return response()->json([
            'status' => 'success',
            'message' => "Nilai untuk {$studentName} berhasil dihitung ulang. Skor sebelumnya: {$result['old_total_score']} -> Skor baru: {$result['new_total_score']}." . $this->draftPromotionMessageSuffix($result['draft_promoted']),
            'data' => [
                'student_id' => $request->student_id,
                'student_name' => $studentName,
                'assessment_id' => $assessment->id,
                'old_total_score' => $result['old_total_score'],
                'new_total_score' => $result['new_total_score'],
                'answers_count' => $result['answers_count'],
                'draft_promoted' => $result['draft_promoted'],
                'summary' => $result['summary'],
            ]
        ]);
    }

    /**
     * Hitung Ulang Seluruh Nilai Peserta pada Suatu Assessment (Recount Per Assessment)
     */
    public function recountAssessment(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin();

        $assessment = SchoolAssessment::findOrFail($id);

        // Ambil seluruh student_id yang memiliki attempt atau jawaban pada assessment ini
        $studentIdsAttempt = StudentAssessmentAttempt::where('school_assessment_id', $id)->pluck('student_id');
        $studentIdsAnswer = StudentAssessmentAnswer::where('school_assessment_id', $id)->pluck('student_id');
        $studentIds = $studentIdsAttempt->merge($studentIdsAnswer)->unique()->values();

        if ($studentIds->isEmpty()) {
            return response()->json([
                'status' => 'warning',
                'message' => "Tidak ada data peserta atau jawaban yang ditemukan untuk assessment '{$assessment->title}'.",
                'data' => ['recounted_students' => 0]
            ]);
        }

        $recountedStudents = 0;
        $totalAnswersCount = 0;
        $draftPromotedTotal = 0;
        $markDraftAsSubmitted = $request->boolean('mark_draft_as_submitted');

        foreach ($studentIds as $studentId) {
            $res = $this->recalculateStudentAnswers($assessment, $studentId, $markDraftAsSubmitted);
            $totalAnswersCount += $res['answers_count'];
            $draftPromotedTotal += $res['draft_promoted'];
            $recountedStudents++;
        }

        return response()->json([
            'status' => 'success',
            'message' => "Berhasil menghitung ulang nilai untuk seluruh peserta ({$recountedStudents} siswa, {$totalAnswersCount} butir jawaban) pada assessment '{$assessment->title}'." . $this->draftPromotionMessageSuffix($draftPromotedTotal),
            'data' => [
                'assessment_id' => $id,
                'assessment_title' => $assessment->title,
                'recounted_students' => $recountedStudents,
                'total_answers' => $totalAnswersCount,
                'draft_promoted_total' => $draftPromotedTotal,
            ]
        ]);
    }

    /**
     * Ambil Detail Lembar Jawaban Siswa Tertentu (Exam Sheet & Breakdown Butir Soal)
     */
    public function getStudentExamDetail(Request $request, int $assessmentId, int $studentId): JsonResponse
    {
        $this->authorizeAdmin();

        try {
            $assessment = SchoolAssessment::with([
                'SchoolPartner',
                'SchoolClass',
                'Mapel',
                'SchoolAssessmentType',
                'parentAssessment'
            ])->findOrFail($assessmentId);

            $student = UserAccount::with([
                'studentProfile',
                'StudentSchoolClass.SchoolClass'
            ])->findOrFail($studentId);

            $attempt = StudentAssessmentAttempt::where('school_assessment_id', $assessmentId)
                ->where('student_id', $studentId)
                ->first();

            // Fallback attempt: jika belum ada di child assessment, ambil dari parent assessment
            if (!$attempt && $assessment->parent_assessment_id) {
                $attempt = StudentAssessmentAttempt::where('school_assessment_id', $assessment->parent_assessment_id)
                    ->where('student_id', $studentId)
                    ->first();
            }

            $timezone = $assessment->SchoolPartner?->timezone ?: config('app.timezone', 'Asia/Jakarta');

            // Load Butir Soal Ujian (Fallback ke parent jika child assessment remedial / susulan)
            $sourceAssessmentId = $this->getQuestionSourceAssessmentId($assessment);

            $schoolQuestions = SchoolAssessmentQuestion::with([
                'LmsQuestionBank.LmsQuestionOption'
            ])
            ->where('school_assessment_id', $sourceAssessmentId)
            ->orderBy('id')
            ->get();

            // Load Jawaban Siswa pada Assessment ini
            $answers = StudentAssessmentAnswer::where('school_assessment_id', $assessmentId)
                ->where('student_id', $studentId)
                ->get()
                ->keyBy('school_assessment_question_id');

            // Fallback Jawaban: Jika ini child assessment (remedial / susulan), cek jawaban dari parent jika ada
            if ($assessment->parent_assessment_id) {
                $parentAnswers = StudentAssessmentAnswer::where('school_assessment_id', $assessment->parent_assessment_id)
                    ->where('student_id', $studentId)
                    ->get()
                    ->keyBy('school_assessment_question_id');

                if ($answers->isEmpty() && $parentAnswers->isNotEmpty()) {
                    $answers = $parentAnswers;
                } else {
                    // Gabungkan: jika pada remedial siswa hanya mengerjakan butir soal salah sebelumnya,
                    // butir soal yang benar dari parent tetap ditampilkan
                    foreach ($parentAnswers as $qId => $pAns) {
                        if (!$answers->has($qId)) {
                            $answers->put($qId, $pAns);
                        }
                    }
                }
            }

            $items = [];
            $correctCount = 0;
            $wrongCount = 0;
            $emptyCount = 0;
            $totalScore = 0;

            foreach ($schoolQuestions as $index => $sq) {
                $bank = $sq->LmsQuestionBank;
                $answer = $answers->get($sq->id);

                $rawAnswer = $answer?->answer_value;
                if (is_string($rawAnswer)) {
                    $decoded = json_decode($rawAnswer, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $rawAnswer = $decoded;
                    }
                }

                $isEmpty = ($rawAnswer === null || $rawAnswer === '' || $rawAnswer === [] || $rawAnswer === '[]');

                $options = $bank?->LmsQuestionOption ? $bank->LmsQuestionOption->map(function ($opt) {
                    return [
                        'id' => $opt->id,
                        'key' => (string) $opt->options_key,
                        'value' => (string) strip_tags($opt->options_value ?? ''),
                        'is_correct' => (bool) $opt->is_correct,
                        'extra_data' => $opt->extra_data,
                    ];
                })->values()->toArray() : [];

                $tipeSoal = strtoupper($bank?->tipe_soal ?? '');
                $weight = (float) $sq->question_weight;
                $score = (float) ($answer?->question_score ?? 0);

                $evalStatus = 'empty';
                if ($isEmpty) {
                    $emptyCount++;
                    $evalStatus = 'empty';
                } elseif ($tipeSoal === 'ESSAY' && ($answer?->grading_status === 'pending' || $answer?->grading_status === 'not_graded' || empty($answer?->grading_status)) && $score <= 0) {
                    $evalStatus = 'pending';
                } elseif ($score <= 0) {
                    $wrongCount++;
                    $evalStatus = 'wrong';
                } else {
                    // Skor > 0
                    if ($tipeSoal === 'MCQ' || $tipeSoal === 'MATCHING') {
                        // Tipe all-or-nothing: skor > 0 berarti jawaban benar penuh
                        $evalStatus = 'correct';
                    } elseif ($tipeSoal === 'PG_KOMPLEKS') {
                        // PG_KOMPLEKS berskor parsial: 'correct' hanya jika SEMUA
                        // item cocok, dihitung dari jawaban & kunci — bukan dari
                        // toleransi pembulatan, supaya skor parsial tetap terlihat
                        // parsial (mis. 0.5 dari bobot 1 tidak tampil 1.00).
                        $itemAnswers = [];
                        foreach ($options as $opt) {
                            if (($opt['extra_data']['side'] ?? null) === 'item') {
                                $expected = trim((string) ($opt['extra_data']['answer'] ?? ''));
                                // Item tanpa kunci jawaban tidak bisa dinilai:
                                // jangan sampai label admin menganggapnya cocok.
                                if ($expected !== '') {
                                    $itemAnswers[trim((string) $opt['key'])] = $expected;
                                }
                            }
                        }

                        $studentPairs = [];
                        if (is_array($rawAnswer)) {
                            foreach ($rawAnswer as $leftKey => $value) {
                                $studentPairs[trim((string) $leftKey)] = is_scalar($value) ? trim((string) $value) : null;
                            }
                        }

                        $matchedItems = 0;
                        foreach ($itemAnswers as $leftKey => $expected) {
                            $studentValue = $studentPairs[$leftKey] ?? null;
                            if (is_string($studentValue)
                                && $studentValue !== ''
                                && $studentValue === $expected) {
                                $matchedItems++;
                            }
                        }

                        $evalStatus = (count($itemAnswers) > 0 && $matchedItems === count($itemAnswers))
                            ? 'correct'
                            : 'partial';
                    } elseif ($tipeSoal === 'MCMA') {
                        $correctKeys = collect($options)->where('is_correct', true)->pluck('key')->map(fn($k) => strtolower(trim((string)$k)))->toArray();
                        $studentSelected = is_array($rawAnswer)
                            ? array_map(fn($v) => strtolower(trim((string)$v)), $rawAnswer)
                            : (is_string($rawAnswer) ? [strtolower(trim($rawAnswer))] : []);

                        $wrongSelected = count(array_diff($studentSelected, $correctKeys));
                        $correctSelected = count(array_intersect($studentSelected, $correctKeys));

                        if ($wrongSelected === 0 && count($correctKeys) > 0 && $correctSelected === count($correctKeys)) {
                            $evalStatus = 'correct';
                        } else {
                            $evalStatus = 'partial';
                        }
                    } elseif ($tipeSoal === 'ESSAY') {
                        // ESSAY dinilai manual oleh guru
                        $evalStatus = ($score >= $weight) ? 'correct' : 'partial';
                    } else {
                        // toleransi selisih pembulatan tipe kolom MySQL INT (misal 3 vs 3.33)
                        $isFull = ($score >= $weight) || ($weight > 0 && ($score / $weight) >= 0.85) || (abs($score - $weight) <= 0.5);
                        $evalStatus = $isFull ? 'correct' : 'partial';
                    }

                    $correctCount++;
                }

                // Jika status jawaban 'correct' penuh dan selisih score dengan weight disebabkan oleh pembulatan kolom integer MySQL (misal 3 vs 3.33)
                // Hanya untuk tipe soal non-ESSAY (soal objektif). Nilai ESSAY murni dari penilaian guru dan tidak boleh diubah otomatis.
                // 'correct' kini hanya diberikan bila jawaban memang cocok penuh
                // (MCMA: semua opsi benar; PG_KOMPLEKS: semua item cocok), jadi blok
                // ini tidak bisa menaikkan skor parsial menjadi penuh.
                if ($tipeSoal !== 'ESSAY' && $evalStatus === 'correct' && $weight > 0) {
                    if ($score <= 0 || abs($score - $weight) <= 0.5 || $score > $weight) {
                        $score = $weight;
                    }
                }

                $totalScore += $score;

                $items[] = [
                    'number' => $index + 1,
                    'question_id' => $sq->id,
                    'question_bank_id' => $sq->question_bank_id,
                    'tipe_soal' => (string) ($bank?->tipe_soal ?? '-'),
                    'difficulty' => (string) ($bank?->difficulty ?? '-'),
                    'question_text' => (string) strip_tags($bank?->questions ?? ''),
                    'weight' => (float) $sq->question_weight,
                    'student_answer' => $rawAnswer,
                    'score' => round($score, 2),
                    'status_answer' => (string) ($answer?->status_answer ?? 'not_answered'),
                    'grading_status' => (string) ($answer?->grading_status ?? 'not_graded'),
                    'teacher_feedback' => (string) ($answer?->teacher_feedback ?? ''),
                    'eval_status' => $evalStatus,
                    'options' => $options,
                ];
            }

            return response()->json([
                'status' => 'success',
                'data' => [
                    'student' => [
                        'id' => $student->id,
                        'name' => $student->studentProfile?->nama_lengkap ?? 'Tanpa Nama',
                        'nis' => $student->studentProfile?->nis ?? $student->studentProfile?->nisn ?? '-',
                        'class_name' => $student->StudentSchoolClass?->first()?->SchoolClass?->class_name ?? '-',
                        'school_name' => $assessment->SchoolPartner?->nama_sekolah ?? '-',
                    ],
                    'assessment' => [
                        'id' => $assessment->id,
                        'title' => (string) ($assessment->title ?: ($assessment->SchoolAssessmentType->name ?? 'Assessment')),
                        'mapel' => (string) ($assessment->Mapel->mata_pelajaran ?? '-'),
                        'category' => (string) ($assessment->assessment_category ?: 'main'),
                        'duration' => (int) ($assessment->duration ?? 0),
                    ],
                    'attempt' => [
                        'id' => $attempt?->id,
                        'status' => (string) ($attempt?->status ?? 'submitted'),
                        'tab_switch_count' => (int) ($attempt?->tab_switch_count ?? 0),
                        'start_time' => $attempt?->start_time ? Carbon::parse($attempt->start_time)->setTimezone($timezone)->format('d M Y H:i:s') : '-',
                        'expire_time' => $attempt?->expire_time ? Carbon::parse($attempt->expire_time)->setTimezone($timezone)->format('d M Y H:i:s') : '-',
                        'anticheat_violations' => $attempt?->id
                            ? StudentAssessmentAnticheatViolation::where('student_assessment_attempt_id', $attempt->id)
                                ->orderBy('created_at')
                                ->get()
                                ->map(fn ($v) => [
                                    'reason' => $v->reason,
                                    'ip' => $v->ip,
                                    'browser' => trim(($v->browser ?? '') . ' ' . ($v->browser_version ?? '')),
                                    'device_type' => $v->device_type,
                                    'platform' => $v->platform,
                                    'at' => $v->created_at?->setTimezone($timezone)->format('d M Y H:i:s'),
                                ])->values()
                            : [],
                    ],
                    'summary' => [
                        'total_questions' => count($items),
                        'correct_count' => $correctCount,
                        'wrong_count' => $wrongCount,
                        'empty_count' => $emptyCount,
                        'total_score' => round($totalScore, 2),
                        'max_score' => round($schoolQuestions->sum('question_weight'), 2),
                    ],
                    'questions' => $items,
                ]
            ]);
        } catch (\Throwable $e) {
            \Log::error('AssessmentDebugController@getStudentExamDetail error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memuat detail lembar jawaban siswa: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Ubah Nilai dan Jawaban Butir Soal Tertentu secara Manual (Per Question Basis)
     */
    public function updateQuestionGradeAndAnswer(Request $request, int $assessmentId, int $studentId, int $questionId): JsonResponse
    {
        $this->authorizeAdmin();

        $request->validate([
            'question_score' => 'required|numeric|min:0',
            'confirm_text' => 'required|string',
            'status_answer' => 'nullable|in:draft,submitted',
            'grading_status' => 'nullable|in:pending,graded',
            'teacher_feedback' => 'nullable|string',
        ]);

        if (strtoupper(trim($request->confirm_text)) !== 'UBAH') {
            return response()->json([
                'status' => 'error',
                'message' => 'Konfirmasi langkah 2 tidak valid. Kata kunci verifikasi harus "UBAH".'
            ], 422);
        }

        $assessment = SchoolAssessment::findOrFail($assessmentId);
        $student = UserAccount::with('studentProfile')->findOrFail($studentId);
        $studentName = $student->studentProfile?->nama_lengkap ?? "Siswa #{$studentId}";

        $sourceAssessmentId = $this->getQuestionSourceAssessmentId($assessment);

        $schoolQuestion = SchoolAssessmentQuestion::with('LmsQuestionBank.LmsQuestionOption')
            ->where('school_assessment_id', $sourceAssessmentId)
            ->where('id', $questionId)
            ->firstOrFail();

        $answer = StudentAssessmentAnswer::firstOrNew([
            'school_assessment_id' => $assessmentId,
            'student_id' => $studentId,
            'school_assessment_question_id' => $questionId,
        ]);

        $oldScore = $answer->question_score;
        $newScore = round((float) $request->input('question_score'), 2);

        // Update answer value jika dikirim
        if ($request->has('answer_value')) {
            $rawVal = $request->input('answer_value');
            if (is_string($rawVal) && (str_starts_with($rawVal, '[') || str_starts_with($rawVal, '{'))) {
                $decoded = json_decode($rawVal, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $rawVal = $decoded;
                }
            }
            $answer->answer_value = $rawVal;
        }

        $answer->question_score = $newScore;
        $answer->status_answer = $request->input('status_answer', 'submitted');
        $answer->grading_status = $request->input('grading_status', 'graded');
        if ($request->has('teacher_feedback')) {
            $answer->teacher_feedback = $request->input('teacher_feedback');
        }
        $answer->save();

        // Sinkronkan ke StudentAssessmentSummary
        $this->summaryService->updateStudentAssessmentSummary($studentId, $assessment);

        // Hitung total nilai baru untuk exam ini
        $newTotalScore = StudentAssessmentAnswer::where('school_assessment_id', $assessmentId)
            ->where('student_id', $studentId)
            ->sum('question_score');

        \Log::info("AssessmentDebug: Admin " . (Auth::user()->email ?? Auth::id()) . " updated question grade for Student #{$studentId} on Assessment #{$assessmentId}, Question #{$questionId}. Score: {$oldScore} -> {$newScore}");

        return response()->json([
            'status' => 'success',
            'message' => "Nilai dan jawaban soal berhasil diperbarui untuk {$studentName}.",
            'data' => [
                'assessment_id' => $assessmentId,
                'student_id' => $studentId,
                'question_id' => $questionId,
                'old_score' => $oldScore,
                'new_score' => $newScore,
                'new_total_score' => round($newTotalScore, 2),
                'grading_status' => $answer->grading_status,
                'status_answer' => $answer->status_answer,
            ]
        ]);
    }

    /**
     * Ubah Nilai dan Jawaban Ujian secara Menyeluruh (Per Exam Basis)
     */
    public function updateExamGradesAndAnswers(Request $request, int $assessmentId, int $studentId): JsonResponse
    {
        $this->authorizeAdmin();

        $request->validate([
            'mode' => 'required|in:target_total_score,batch_questions,preset_all_correct,preset_all_wrong',
            'confirm_text' => 'required|string',
            'target_total_score' => 'required_if:mode,target_total_score|nullable|numeric|min:0',
            'questions' => 'required_if:mode,batch_questions|nullable|array',
        ]);

        if (strtoupper(trim($request->confirm_text)) !== 'UBAH') {
            return response()->json([
                'status' => 'error',
                'message' => 'Konfirmasi langkah 2 tidak valid. Kata kunci verifikasi harus "UBAH".'
            ], 422);
        }

        $assessment = SchoolAssessment::findOrFail($assessmentId);
        $student = UserAccount::with('studentProfile')->findOrFail($studentId);
        $studentName = $student->studentProfile?->nama_lengkap ?? "Siswa #{$studentId}";

        $sourceAssessmentId = $this->getQuestionSourceAssessmentId($assessment);

        $schoolQuestions = SchoolAssessmentQuestion::with('LmsQuestionBank.LmsQuestionOption')
            ->where('school_assessment_id', $sourceAssessmentId)
            ->get();

        if ($schoolQuestions->isEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak ada butir soal pada assessment ini.'
            ], 404);
        }

        $existingAnswers = StudentAssessmentAnswer::where('school_assessment_id', $assessmentId)
            ->where('student_id', $studentId)
            ->get()
            ->keyBy('school_assessment_question_id');

        $oldTotalScore = $existingAnswers->sum('question_score');
        $mode = $request->input('mode');
        $updatedCount = 0;

        if ($mode === 'target_total_score') {
            $targetTotal = (float) $request->input('target_total_score', 0);
            $totalWeight = $schoolQuestions->sum('question_weight');
            if ($totalWeight <= 0) {
                $totalWeight = $schoolQuestions->count() * 10;
            }

            $runningSum = 0;
            $count = $schoolQuestions->count();

            foreach ($schoolQuestions as $idx => $sq) {
                $isLast = ($idx === $count - 1);
                $weight = (float) $sq->question_weight;
                if ($weight <= 0) $weight = 10;

                if ($isLast) {
                    $qScore = max(0, round($targetTotal - $runningSum, 2));
                } else {
                    $qScore = round(($weight / $totalWeight) * $targetTotal, 2);
                    $runningSum += $qScore;
                }

                $ans = $existingAnswers->get($sq->id) ?: new StudentAssessmentAnswer([
                    'school_assessment_id' => $assessmentId,
                    'student_id' => $studentId,
                    'school_assessment_question_id' => $sq->id,
                ]);

                $ans->question_score = $qScore;
                $ans->status_answer = 'submitted';
                $ans->grading_status = 'graded';
                $ans->save();
                $updatedCount++;
            }
        } elseif ($mode === 'preset_all_correct') {
            foreach ($schoolQuestions as $sq) {
                $bank = $sq->LmsQuestionBank;
                $tipeSoal = strtoupper($bank?->tipe_soal ?? '');
                $weight = (float) $sq->question_weight;

                $correctKeys = [];
                if ($bank && $bank->LmsQuestionOption) {
                    $correctKeys = $bank->LmsQuestionOption->where('is_correct', true)->pluck('options_key')->values()->toArray();
                }

                $ans = $existingAnswers->get($sq->id) ?: new StudentAssessmentAnswer([
                    'school_assessment_id' => $assessmentId,
                    'student_id' => $studentId,
                    'school_assessment_question_id' => $sq->id,
                ]);

                $ans->question_score = $weight;
                $ans->status_answer = 'submitted';
                $ans->grading_status = 'graded';
                if (!empty($correctKeys)) {
                    $ans->answer_value = count($correctKeys) === 1 ? [$correctKeys[0]] : $correctKeys;
                } elseif ($tipeSoal === 'ESSAY') {
                    $ans->answer_value = 'Jawaban terverifikasi otomatis (Full Score)';
                }
                $ans->save();
                $updatedCount++;
            }
        } elseif ($mode === 'preset_all_wrong') {
            foreach ($schoolQuestions as $sq) {
                $ans = $existingAnswers->get($sq->id) ?: new StudentAssessmentAnswer([
                    'school_assessment_id' => $assessmentId,
                    'student_id' => $studentId,
                    'school_assessment_question_id' => $sq->id,
                ]);

                $ans->question_score = 0;
                $ans->status_answer = 'submitted';
                $ans->grading_status = 'graded';
                $ans->save();
                $updatedCount++;
            }
        } elseif ($mode === 'batch_questions') {
            $batchItems = $request->input('questions', []);
            foreach ($batchItems as $item) {
                $qId = (int) ($item['question_id'] ?? 0);
                if (!$qId) continue;

                $sq = $schoolQuestions->firstWhere('id', $qId);
                if (!$sq) continue;

                $ans = $existingAnswers->get($qId) ?: new StudentAssessmentAnswer([
                    'school_assessment_id' => $assessmentId,
                    'student_id' => $studentId,
                    'school_assessment_question_id' => $qId,
                ]);

                if (isset($item['score'])) {
                    $ans->question_score = max(0, round((float) $item['score'], 2));
                }

                if (array_key_exists('answer_value', $item)) {
                    $raw = $item['answer_value'];
                    if (is_string($raw) && (str_starts_with($raw, '[') || str_starts_with($raw, '{'))) {
                        $dec = json_decode($raw, true);
                        if (json_last_error() === JSON_ERROR_NONE) $raw = $dec;
                    }
                    $ans->answer_value = $raw;
                }

                $ans->status_answer = $item['status_answer'] ?? 'submitted';
                $ans->grading_status = $item['grading_status'] ?? 'graded';
                if (!empty($item['teacher_feedback'])) {
                    $ans->teacher_feedback = $item['teacher_feedback'];
                }
                $ans->save();
                $updatedCount++;
            }
        }

        $newTotalScore = StudentAssessmentAnswer::where('school_assessment_id', $assessmentId)
            ->where('student_id', $studentId)
            ->sum('question_score');

        // Sinkronkan ke StudentAssessmentSummary
        $this->summaryService->updateStudentAssessmentSummary($studentId, $assessment);

        \Log::info("AssessmentDebug: Admin " . (Auth::user()->email ?? Auth::id()) . " updated exam grades per exam basis ({$mode}) for Student #{$studentId} on Assessment #{$assessmentId}. Total Score: {$oldTotalScore} -> {$newTotalScore}");

        return response()->json([
            'status' => 'success',
            'message' => "Nilai ujian (Per Exam) berhasil diperbarui untuk {$studentName}. Skor sebelumnya: {$oldTotalScore} -> Skor baru: " . round($newTotalScore, 2) . " ({$updatedCount} butir soal diproses).",
            'data' => [
                'assessment_id' => $assessmentId,
                'student_id' => $studentId,
                'mode' => $mode,
                'old_total_score' => round($oldTotalScore, 2),
                'new_total_score' => round($newTotalScore, 2),
                'updated_count' => $updatedCount,
            ]
        ]);
    }

    /**
     * Shortcut: Ubah Nilai Ujian (Per Exam Basis) Menggunakan Attempt ID
     */
    public function updateAttemptExamGrades(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin();

        $attempt = StudentAssessmentAttempt::findOrFail($id);
        return $this->updateExamGradesAndAnswers($request, $attempt->school_assessment_id, $attempt->student_id);
    }
}
