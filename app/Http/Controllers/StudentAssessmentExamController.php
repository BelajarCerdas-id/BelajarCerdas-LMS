<?php

namespace App\Http\Controllers;

use App\Helpers\ExamStateHeaders;
use App\Helpers\TimezoneHelper;
use App\Models\SchoolAssessment;
use App\Services\Proctor\ProctorService;
use App\Models\SchoolAssessmentComposition;
use App\Models\SchoolAssessmentQuestion;
use App\Models\SchoolPartner;
use App\Models\StudentAssessmentAnswer;
use App\Models\StudentAssessmentAttempt;
use App\Models\StudentAssessmentComposition;
use App\Models\StudentAssessmentSummary;
use App\Models\StudentProjectSubmission;
use App\Models\StudentSchoolClass;
use App\Models\SubjectPassingGradeCriteria;
use App\Models\UserAccount;
use App\Services\LMS\AssessmentSummaryService\AssessmentSummaryService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StudentAssessmentExamController extends Controller
{
    private $summaryService;

    public function __construct(AssessmentSummaryService $summaryService)
    {
        $this->summaryService = $summaryService;
    }
    
    public function studentAssessmentExam($role, $schoolName, $schoolId, $curriculumId, $mapelId, $assessmentTypeId, $semester, $assessmentId)
    {
        return view('features.lms.student.assessment.student-assessment-test', compact('role', 'schoolName', 'schoolId', 'curriculumId', 
            'mapelId', 'assessmentTypeId', 'semester', 'assessmentId'));
    }

    public function studentAssessmentExamForm($role, $schoolName, $schoolId, $curriculumId, $mapelId, $assessmentTypeId, $semester, $assessmentId) 
    {
        $user = UserAccount::with('StudentProfile')->find(Auth::id());

        $assessment = SchoolAssessment::with(['SchoolAssessmentType', 'SchoolClass'])->where('id', $assessmentId)
            ->whereHas('SchoolClass.StudentSchoolClass', function ($query) use ($user) {
                $query->where('student_id', $user->id)->where('student_class_status', 'active');
            })->where('assessment_type_id', $assessmentTypeId)->where('semester', $semester)->first();

        if (!$assessment) {
            return response()->json(['data' => null]);
        }

        // AMBIL ASSESSMENT
        $schoolAssessment = SchoolAssessment::where('id', $assessmentId)->first();

        // SUSULAN: hanya untuk siswa yang belum mengerjakan ujian utama (defense in depth,
        // kartu di dashboard juga disembunyikan oleh StudentAssessmentController).
        $susulanBlockedReason = $this->susulanBlockedReason($schoolAssessment, (int) $user->id);

        if ($susulanBlockedReason !== null) {
            return ExamStateHeaders::noStore(response()->json([
                'data' => [],
                'questionsAnswer' => [],
                // payload yang sama dengan respons normal: renderer klien membaca
                // response.schoolAssessment.show_score/show_answer sebelum cek data[].
                'schoolAssessment' => $this->examFormAssessmentPayload($schoolAssessment),
                'locked' => true,
                'message' => $susulanBlockedReason,
            ]));
        }

        // REMEDIAL LOGIC (AMBIL CATEGORY & PARENT)
        $assessmentCategory = strtolower($schoolAssessment->assessment_category ?? '');
        $parentAssessmentId = $schoolAssessment->parent_assessment_id;

        $sourceAssessmentId = $assessmentId;

        if (in_array($assessmentCategory, ['remedial', 'susulan']) && $parentAssessmentId) {
            $sourceAssessmentId = $parentAssessmentId;
        }

        $wrongBankIds = [];

        // KOMPOSISI SOAL SISWA
        $studentComposition = null;

        $hasCompositions = SchoolAssessmentComposition::where('school_assessment_id', $sourceAssessmentId)->exists();

        if ($hasCompositions) {
            $studentComposition = StudentAssessmentComposition::where('school_assessment_id', $sourceAssessmentId)->where('user_id', $user->id)->first();
        }

        if ($assessmentCategory === 'remedial' && $parentAssessmentId) {
            // remedil = soal yang salah ATAU kosong pada exam sebelumnya dalam rantai
            $wrongBankIds = $this->summaryService->remedialTargetBankIds($schoolAssessment, (int) $user->id);
        }

        $forceRefresh = request()->boolean('force_refresh') || request()->filled('force_refresh');
        $poolCacheKey = "assessment_questions_pool_{$sourceAssessmentId}";

        if ($forceRefresh) {
            Cache::forget($poolCacheKey);
        }

        // Ambil master pool seluruh soal assessment dari cache.
        $questionPool = Cache::remember($poolCacheKey, now()->addHours(6), function () use ($sourceAssessmentId) {
            return SchoolAssessmentQuestion::with([
                'LmsQuestionBank',
                'LmsQuestionBank.LmsQuestionOption',
                'LmsQuestionBank.Mapel'
            ])
            ->where('school_assessment_id', $sourceAssessmentId)
            ->whereHas('LmsQuestionBank', function ($q) {
                $q->where('status_bank_soal', 'Publish');
            })
            ->orderBy('id')
            ->get();
        });

        // FILTER BERDASARKAN KOMPOSISI SISWA.
        if ($assessmentCategory === 'susulan' && $parentAssessmentId) {
            // Susulan selalu memakai SELURUH pool soal parent: komposisi siswa tidak
            // berlaku (siswa tanpa baris komposisi tetap dapat semua soal) dan filter
            // legacy whereNull('sac_id') tidak dipakai karena baris soal parent
            // membawa sac_id sehingga pool akan kosong.
            $questionPool = $questionPool->values();
        } elseif ($hasCompositions) {

            if ($studentComposition) {
                // Siswa hanya mendapatkan soal dari komposisinya sendiri.
                $questionPool = $questionPool->where('sac_id', $studentComposition->sac_id)->values();
            } else {
                // Assessment sudah menggunakan komposisi, tetapi siswa tidak terdaftar pada komposisi mana pun.
                $questionPool = collect();
            }

        } else {
            // Assessment lama: gunakan soal tanpa komposisi.
            $questionPool = $questionPool->whereNull('sac_id')->values();
        }

        // ID soal dihitung setelah filter komposisi.
        $publishedQuestionIds = $questionPool->pluck('id')->implode(',');

        $shuffleQuestions = $schoolAssessment->shuffle_questions;
        $shuffleOptions = $schoolAssessment->shuffle_options;

        $cacheKey = "assessment-{$user->id}-{$sourceAssessmentId}-{$publishedQuestionIds}-{$semester}-{$shuffleQuestions}-test";

        if ($forceRefresh) {
            Cache::forget($cacheKey);
        }

        // 2. Filter remedial langsung di memori jika ada
        $filteredPool = $questionPool;
        if (!empty($wrongBankIds)) {
            $filteredPool = $filteredPool->whereIn('question_bank_id', $wrongBankIds);
        }

        // 3. Clone collection dan model agar transformasi opsi tiap siswa terisolasi
        $isolatedPool = $filteredPool->map(function ($item) {
            $cloned = clone $item;
            if ($cloned->relationLoaded('LmsQuestionBank')) {
                $qb = clone $cloned->LmsQuestionBank;
                if ($qb->relationLoaded('LmsQuestionOption')) {
                    $qb->setRelation('LmsQuestionOption', $qb->LmsQuestionOption->map(fn($opt) => clone $opt));
                }
                $cloned->setRelation('LmsQuestionBank', $qb);
            }
            return $cloned;
        });

        // 4. Urutan soal per siswa
        if (Cache::has($cacheKey)) {
            $cachedIds = Cache::get($cacheKey);
            $questions = $isolatedPool
                ->whereIn('id', $cachedIds)
                ->sortBy(function ($q) use ($cachedIds) {
                    return array_search($q->id, $cachedIds);
                })
                ->values();
        } else {
            if ($shuffleQuestions) {
                $questions = $isolatedPool->shuffle()->values();
            } else {
                $questions = $isolatedPool->values();
            }

            $cachePayload = $questions->pluck('id')->toArray();
            Cache::put($cacheKey, $cachePayload, now()->addHours(3));
        }

        // SHUFFLE OPTIONS
        $questions->transform(function ($question) use ($user, $assessmentId, $semester, $shuffleOptions, $forceRefresh) {

            $type = strtoupper($question->LmsQuestionBank->tipe_soal ?? '');

            $options = $question->LmsQuestionBank->LmsQuestionOption;

            if (!$options) {
                return $question;
            }

            $publishedOptionIds = $options->sortBy('id')->pluck('id')->implode(',');

            $optionCacheKey = "assessment-option-{$user->id}-{$assessmentId}-{$question->id}-{$publishedOptionIds}-{$semester}-{$shuffleOptions}";

            // MCQ / MCMA
            if (in_array($type, ['MCQ', 'MCMA'])) {

                if (Cache::has($optionCacheKey)) {

                    $cachedIds = Cache::get($optionCacheKey);

                    $sorted = $options
                        ->whereIn('id', $cachedIds)
                        ->sortBy(function ($opt) use ($cachedIds) {
                            return array_search($opt->id, $cachedIds);
                        })
                        ->values();

                } else {

                    if ($shuffleOptions) {
                        $sorted = $options->shuffle()->values();
                    } else {
                        $sorted = $options->sortBy('id')->values();
                    }

                    Cache::put(
                        $optionCacheKey,
                        $sorted->pluck('id')->toArray(),
                        now()->addHours(3)
                    );
                }

                // LABEL TAMPIL TETAP A, B, C, D, E. options_key asli tidak berubah
                $sorted = $sorted->values()->map(function ($option, $index) {
                    $option->setAttribute('display_key', chr(65 + $index));

                    return $option;
                });

                $question->LmsQuestionBank->setRelation('LmsQuestionOption', $sorted);
            }

            // MATCHING
            if ($type === 'MATCHING') {

                // AMBIL LEFT
                $left = $options->filter(function ($opt) {
                    return isset($opt->extra_data['side'])
                        && $opt->extra_data['side'] === 'left';
                })->values();

                // AMBIL RIGHT
                $right = $options->filter(function ($opt) {
                    return isset($opt->extra_data['side'])
                        && $opt->extra_data['side'] === 'right';
                })->values();

                // CACHE LEFT
                $publishedLeftIds = $left->sortBy('id')->pluck('id')->implode(',');
                $leftCacheKey = "assessment-match-left-{$user->id}-{$assessmentId}-{$question->id}-{$publishedLeftIds}-{$semester}-{$shuffleOptions}";

                // CACHE RIGHT
                $publishedRightIds = $right->sortBy('id')->pluck('id')->implode(',');
                $rightCacheKey = "assessment-match-right-{$user->id}-{$assessmentId}-{$question->id}-{$publishedRightIds}-{$semester}-{$shuffleOptions}";

                // FORCE REFRESH KEDUA CACHE
                if ($forceRefresh) {
                    Cache::forget($leftCacheKey);
                    Cache::forget($rightCacheKey);
                }

                // SHUFFLE LEFT
                if (Cache::has($leftCacheKey)) {

                    $cachedLeftIds = Cache::get($leftCacheKey);

                    $left = $left->whereIn('id', $cachedLeftIds)->sortBy(function ($opt) use ($cachedLeftIds) {
                        return array_search($opt->id, $cachedLeftIds);
                    })->values();

                } else {

                    if ($shuffleOptions) {
                        $left = $left->shuffle()->values();
                    }

                    Cache::put($leftCacheKey, $left->pluck('id')->toArray(), now()->addHours(3));
                }

                // SHUFFLE RIGHT
                if (Cache::has($rightCacheKey)) {

                    $cachedRightIds = Cache::get($rightCacheKey);

                    $right = $right->whereIn('id', $cachedRightIds)->sortBy(function ($opt) use ($cachedRightIds) {
                        return array_search($opt->id, $cachedRightIds);
                    })->values();

                } else {

                    if ($shuffleOptions) {
                        $right = $right->shuffle()->values();
                    }

                    Cache::put($rightCacheKey, $right->pluck('id')->toArray(), now()->addHours(3));
                }

                // GABUNGKAN LEFT + RIGHT
                $shuffled = collect();

                foreach ($left as $l) {
                    $shuffled->push($l);
                }

                foreach ($right as $r) {
                    $shuffled->push($r);
                }

                $question->LmsQuestionBank->setRelation(
                    'LmsQuestionOption',
                    $shuffled
                );
            }

            if ($type === 'PG_KOMPLEKS') {

                // AMBIL ITEMS (ROW)
                $items = $options->filter(function ($opt) {
                    return isset($opt->extra_data['side']) 
                        && $opt->extra_data['side'] === 'item';
                })->values();

                $publishedItemIds = $items->sortBy('id')->pluck('id')->implode(',');

                $itemCacheKey = "assessment-pgk-item-{$user->id}-{$assessmentId}-{$question->id}-{$publishedItemIds}-{$semester}-{$shuffleOptions}";

                if (Cache::has($itemCacheKey)) {

                    $cachedIds = Cache::get($itemCacheKey);

                    $items = $items->whereIn('id', $cachedIds)->sortBy(function ($opt) use ($cachedIds) {
                        return array_search($opt->id, $cachedIds);
                    })->values();

                } else {

                    if ($shuffleOptions) {
                        $items = $items->shuffle()->values();
                    } else {
                        $items = $items->values();
                    }

                    Cache::put($itemCacheKey, $items->pluck('id')->toArray(), now()->addHours(3));
                }

                // AMBIL CATEGORY (COLUMN)
                $right = $options->filter(function ($opt) {
                    return isset($opt->extra_data['side']) 
                        && $opt->extra_data['side'] === 'category';
                })->values();

                $publishedRightIds = $right->sortBy('id')->pluck('id')->implode(',');

                $matchingCacheKey = "assessment-pgk-category-{$user->id}-{$assessmentId}-{$question->id}-{$publishedRightIds}-{$semester}-{$shuffleOptions}";

                if (Cache::has($matchingCacheKey)) {

                    $cachedIds = Cache::get($matchingCacheKey);

                    $right = $right->whereIn('id', $cachedIds)->sortBy(function ($opt) use ($cachedIds) {
                        return array_search($opt->id, $cachedIds);
                    })->values();
                } else {

                    if ($shuffleOptions) {
                        $right = $right->shuffle()->values();
                    } else {
                        $right = $right->values();
                    }

                    Cache::put($matchingCacheKey, $right->pluck('id')->toArray(), now()->addHours(3));
                }

                // GABUNGKAN ITEMS + CATEGORY
                $shuffled = collect();

                foreach ($items as $item) {
                    $shuffled->push($item);
                }

                foreach ($right as $cat) {
                    $shuffled->push($cat);
                }

                $question->LmsQuestionBank->setRelation(
                    'LmsQuestionOption',
                    $shuffled
                );
            }

            return $question;
        });

        // STUDENT ANSWER
        $questionsAnswer = StudentAssessmentAnswer::where('student_id', $user->id)
            ->where('school_assessment_id', $assessmentId)
            ->get()
            ->mapWithKeys(function ($item) {

                $data = $item->attributesToArray();

                if (is_string($data['answer_value'])) {
                    $decoded = json_decode($data['answer_value'], true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $data['answer_value'] = $decoded;
                    }
                }

                $question = SchoolAssessmentQuestion::with('LmsQuestionBank.LmsQuestionOption')
                    ->find($item->school_assessment_question_id);

                $isCorrect = false;

                if ($question) {

                    $type = $question->LmsQuestionBank->tipe_soal;

                    $correctOptions = $question->LmsQuestionBank->LmsQuestionOption
                        ->where('is_correct', 1)
                        ->pluck('options_key')
                        ->values()
                        ->toArray();

                    $studentAnswer = $data['answer_value'];

                    if ($type === 'MCQ') {
                        $isCorrect = $studentAnswer === ($correctOptions[0] ?? null);
                    }

                    if ($type === 'MCMA') {

                        if (!is_array($studentAnswer)) {
                            $isCorrect = false;
                        } else {

                            sort($correctOptions);
                            sort($studentAnswer);

                            $isCorrect = $studentAnswer === $correctOptions;
                        }
                    }

                    if ($type === 'MATCHING') {

                        if (is_string($studentAnswer)) {
                            $studentAnswer = json_decode($studentAnswer, true);
                        }

                        if (!is_array($studentAnswer)) {
                            $isCorrect = false;
                        } else {

                            $correctPairs = $question->LmsQuestionBank->LmsQuestionOption
                                ->filter(function ($opt) {
                                    return isset($opt->extra_data['side']) 
                                        && $opt->extra_data['side'] === 'left';
                                })
                                ->mapWithKeys(function ($opt) {
                                    return [
                                        trim($opt->options_key) =>
                                        trim($opt->extra_data['pair_with'] ?? '')
                                    ];
                                })
                                ->toArray();

                            $normalizedStudentAnswer = collect($studentAnswer)
                                ->mapWithKeys(function ($value, $key) {
                                    return [trim($key) => trim($value)];
                                })
                                ->toArray();

                            ksort($correctPairs);
                            ksort($normalizedStudentAnswer);

                            $isCorrect = $correctPairs === $normalizedStudentAnswer;
                        }
                    }

                    if ($type === 'PG_KOMPLEKS') {

                        if (is_string($studentAnswer)) {
                            $studentAnswer = json_decode($studentAnswer, true);
                        }

                        if (!is_array($studentAnswer)) {
                            $isCorrect = false;
                        } else {

                            $correctPairs = $question->LmsQuestionBank->LmsQuestionOption
                                ->filter(function ($opt) {
                                    return isset($opt->extra_data['side']) 
                                        && $opt->extra_data['side'] === 'item';
                                })
                                ->mapWithKeys(function ($opt) {
                                    return [
                                        trim($opt->options_key) =>
                                        trim($opt->extra_data['answer'] ?? '')
                                    ];
                                })
                                ->toArray();

                            $normalizedStudentAnswer = collect($studentAnswer)
                                ->mapWithKeys(function ($value, $key) {
                                    return [trim($key) => trim($value)];
                                })
                                ->toArray();

                            ksort($correctPairs);
                            ksort($normalizedStudentAnswer);

                            $isCorrect = $correctPairs === $normalizedStudentAnswer;
                        }
                    }
                }

                $data['is_correct'] = $isCorrect;

                return [
                    $item->school_assessment_question_id => $data
                ];
            });

        $schoolPartner = SchoolPartner::findOrFail($assessment->school_partner_id);

        $timezone = TimezoneHelper::getSchoolTimezone($schoolPartner);
        $timezoneLabel = TimezoneHelper::getTimezoneLabel($timezone);

        $startDate = TimezoneHelper::parse($assessment->start_date, $timezone);
        $endDate = TimezoneHelper::parse($assessment->end_date, $timezone);
        $now = TimezoneHelper::now($timezone);

        $attempt = StudentAssessmentAttempt::where('student_id', $user->id)
            ->where('school_assessment_id', $assessmentId)
            ->first();

        if ($attempt && $attempt->expire_time) {
            $attemptExpire = $attempt->expire_time;
            // same deadline rule as /answer, /end and start-timer: the per-attempt
            // clock wins when it ends EARLIER than the school window. The old gt()
            // kept the page status 'active' (answers clickable) after the student's
            // own clock had died while answer saves were rejected as expired — the
            // mid-exam "Waktu Habis" loop reported on 2026-11-25.
            if ($attemptExpire && (!$endDate || $attemptExpire->lt($endDate))) {
                $endDate = $attemptExpire->copy()->addMinute();
            }
        }

        $status = 'active';

        if ($startDate && $now->lt($startDate)) {
            $status = 'not_started';
        } elseif ($endDate && $now->gt($endDate)) {
            $status = 'expired';
        }

        // Questions may only reach a student who has actually opened an attempt.
        // Before that (not_started / waiting_teacher) the payload would let them read
        // the exam and hand it to an AI. openAttempt() is the only legitimate creator
        // of an attempt, so its existence is the gate.
        $canSeeQuestions = $attempt !== null && $status !== 'not_started';
        $requiresStart = $status === 'active' && $attempt === null;

        // A live attempt must not carry the answer oracle (correct option flags,
        // per-answer scores or the bank explanation) or a student can read the
        // JSON mid-exam. Even after finalization the oracle is released only
        // when the teacher has published it via show_answer / show_score, so a
        // student who finishes early cannot read the answers before results are
        // enabled and share them. The review UI still works once published.
        $showAnswer = (bool) ($assessment->show_answer ?? false);
        $showScore  = (bool) ($assessment->show_score ?? false);
        $liveAttempt = $attempt !== null && $attempt->status === 'in_progress' && !$attempt->finalized_at;
        $answersReleased = $attempt !== null && !$liveAttempt && ($showAnswer || $showScore);
        $releaseAnswerKey = $attempt !== null && !$liveAttempt && $showAnswer;
        $releaseScore     = $attempt !== null && !$liveAttempt && $showScore;

        // kunci jawaban tidak boleh sampai ke browser; 'side' tetap dikirim untuk UI matching
        $questions->each(function ($question) use ($releaseAnswerKey) {
            $bank = $question->LmsQuestionBank;

            if ($bank) {
                if (!$releaseAnswerKey) {
                    unset($bank->explanation);
                }

                if ($bank->LmsQuestionOption) {
                    $bank->LmsQuestionOption->each(function ($opt) use ($releaseAnswerKey) {
                        unset($opt->is_correct);

                        if (!$releaseAnswerKey && is_array($opt->extra_data)) {
                            $extra = $opt->extra_data;
                            unset($extra['answer'], $extra['pair_with']);
                            $opt->extra_data = $extra;
                        }
                    });
                }
            }
        });

        // Strip the per-answer oracle unless the teacher published it. Kept:
        // status_answer / answer_value / grading_status / durations. Answer key
        // gates is_correct + teacher_feedback (feedback text can reveal the
        // answer); show_score gates question_score independently.
        if (!$releaseAnswerKey || !$releaseScore) {
            $questionsAnswer = $questionsAnswer->map(function ($data) use ($releaseAnswerKey, $releaseScore) {
                if (!$releaseAnswerKey) {
                    unset($data['is_correct'], $data['teacher_feedback']);
                }

                if (!$releaseScore) {
                    unset($data['question_score']);
                }

                return $data;
            });
        }

        return ExamStateHeaders::noStore(response()->json([
            'data' => $canSeeQuestions ? $questions : [],
            'questionsAnswer' => $canSeeQuestions ? $questionsAnswer : [],
            'schoolAssessment' => $this->examFormAssessmentPayload($schoolAssessment),
            'user' => $user,
            'attempt' => $attempt ? [
                'status' => $attempt->status,
                'tab_switch_count' => $attempt->tab_switch_count,
                'start_time' => $attempt->start_time ? $attempt->start_time->timestamp * 1000 : null,
                'expire_time' => $attempt->expire_time ? $attempt->expire_time->timestamp * 1000 : null,
            ] : null,
            'start_date' => $startDate?->format('Y-m-d H:i:s'),
            'end_date' => $endDate?->format('Y-m-d H:i:s'),
            'start_date_iso' => $startDate?->format('Y-m-d\TH:i:sP'),
            'end_date_iso' => $endDate?->format('Y-m-d\TH:i:sP'),
            'timezone' => $timezone,
            'timezone_label' => $timezoneLabel,
            'status' => $status,
            'server_now' => $now->format('Y-m-d H:i:s'),
            'server_now_iso' => $now->format('Y-m-d\TH:i:sP'),
            'assessment_title' => $assessment->SchoolAssessmentType->name,
            'semester' => $assessment->semester,
            'requires_start' => $requiresStart,
            'answers_released' => $answersReleased,
            'resultTestHref' => '/lms/:role/:schoolName/:schoolId/curriculum/:curriculumId/subject/:mapelId/learning/assessment/:assessmentTypeId/semester/:semester/assessment/:assessmentId/result-test'
        ]));
    }

    public function startTImer($role, $schoolName, $schoolId, $curriculumId, $mapelId, $assessmentTypeId, $semester, $assessmentId)
    {
        $userId = Auth::id();

        $assessment = SchoolAssessment::findOrFail($assessmentId);

        // SUSULAN: hanya siswa yang belum mengerjakan ujian utama yang boleh memulai.
        $susulanBlockedReason = $this->susulanBlockedReason($assessment, (int) $userId);

        if ($susulanBlockedReason !== null) {
            return ExamStateHeaders::noStore(response()->json([
                'status' => 'not_eligible',
                'message' => $susulanBlockedReason,
            ], 403));
        }

        $schoolPartner = SchoolPartner::findOrFail($assessment->school_partner_id);

        $timezone = TimezoneHelper::getSchoolTimezone($schoolPartner);

        $startDate = TimezoneHelper::parse($assessment->start_date, $timezone);
        $endDate = TimezoneHelper::parse($assessment->end_date, $timezone);
        $schoolNow = TimezoneHelper::now($timezone);

        $attempt = StudentAssessmentAttempt::where('student_id', $userId)
            ->where('school_assessment_id', $assessmentId)
            ->first();

        if ($attempt && $attempt->expire_time) {
            $attemptExpire = $attempt->expire_time;
            // same deadline rule as /end and answer-save: the per-attempt clock wins,
            // so a stale attempt expires instead of silently restarting the exam
            if ($attemptExpire && (!$endDate || $attemptExpire->copy()->addMinute()->lt($endDate))) {
                $endDate = $attemptExpire->copy()->addMinute();
            }
        }

        if ($startDate && $schoolNow->lt($startDate)) {
            return ExamStateHeaders::noStore(response()->json([
                'status' => 'not_started',
                'message' => 'Assessment belum dimulai.'
            ], 422));
        }

        if ($endDate && $schoolNow->gt($endDate)) {
            return ExamStateHeaders::noStore(response()->json([
                'status' => 'expired',
                'message' => 'Assessment sudah berakhir.'
            ], 422));
        }

        if ($assessment->proctor_stopped_at) {
            return ExamStateHeaders::noStore(response()->json(['status' => 'stopped', 'message' => 'Ujian dihentikan oleh guru.'], 410));
        }
        if ($assessment->proctor_paused_at || $attempt?->proctor_paused_at) {
            return ExamStateHeaders::noStore(response()->json(['status' => 'paused', 'message' => 'Ujian sedang dijeda guru.'], 202));
        }

        // nobody starts until the teacher admits them; an existing attempt (resume) is never gated
        if (!$attempt) {
            $enrolled = SchoolAssessment::whereKey($assessmentId)
                ->whereHas('SchoolClass.StudentSchoolClass', function ($q) use ($userId) {
                    $q->where('student_id', $userId)->where('student_class_status', 'active');
                })->exists();

            if (!$enrolled) {
                return response()->json([
                    'status' => 'denied',
                    'message' => 'Kamu tidak terdaftar di kelas ujian ini.',
                ], 403);
            }

            $entry = app(ProctorService::class)->entryFor($assessment, $userId);

            if ($entry->status === 'denied') {
                return ExamStateHeaders::noStore(response()->json(['status' => 'denied', 'message' => 'Guru tidak mengizinkan kamu mengikuti ujian ini.'], 403));
            }
            if ($entry->status !== 'admitted') {
                // per-school auto-admit (school_partners.proctor_auto_admit): some
                // schools let students in without the teacher admitting each one,
                // but only while the proctor session is RUNNING and never over a
                // teacher denial; disabled (default) keeps the waiting_teacher gate
                if (!app(ProctorService::class)->autoAdmitEntry($assessment, $entry, $schoolPartner)) {
                    return ExamStateHeaders::noStore(response()->json([
                        'status' => 'waiting_teacher',
                        'message' => 'Menunggu guru memulai ujian.',
                    ], 202));
                }
            }
        }

        $attempt = app(ProctorService::class)->openAttempt($assessment, $userId);

        // Authoritative clock for the client: the countdown must be driven from the
        // server's "now", not the device clock (skewed devices ended live exams with
        // a premature "Waktu Habis" on 2026-11-25). remaining_seconds is clamped at
        // 0 so a past expire can never present itself as a running exam; the client
        // keeps responsibility for the auto-submit on a genuinely expired attempt.
        $remaining = max(0, (int) ($attempt->expire_time->getTimestamp() - $schoolNow->getTimestamp()));

        return ExamStateHeaders::noStore(response()->json([
            'status' => 'success',
            // explicit user anchor: exam timer/answer state in the browser MUST be
            // scoped per user (the 2026-11-25 'switching ID breaks the next exam'
            // reports came from localStorage keys that only carry assessmentId and
            // therefore leak one student's timer to the next account on the same
            // device). Front-end should key its storage with this user_id.
            'user_id' => $userId,
            'start_time' => $attempt->start_time->timestamp * 1000,
            'expire_time' => $attempt->expire_time->timestamp * 1000,
            'duration' => $assessment->duration,
            'server_now' => $schoolNow->timestamp * 1000,
            // exact key the client's applyExamServerClock() consumes to anchor
            // its clock; keep server_now as an alias
            'server_now_ms' => $schoolNow->timestamp * 1000,
            'remaining_seconds' => $remaining,
            'expired' => $remaining === 0,
        ]));
    }

    
    public function studentAssessmentExamAnswer(Request $request, $role, $schoolName, $schoolId, $curriculumId, $mapelId, $assessmentTypeId, $semester, $assessmentId)
    {
        $userId = Auth::id();

        $assessment = SchoolAssessment::findOrFail($assessmentId);

        // SUSULAN: tolak sebelum ada penulisan jawaban apa pun.
        $susulanBlockedReason = $this->susulanBlockedReason($assessment, (int) $userId);

        if ($susulanBlockedReason !== null) {
            return ExamStateHeaders::noStore(response()->json([
                'status' => 'not_eligible',
                'message' => $susulanBlockedReason,
            ], 403));
        }

        $schoolPartner = SchoolPartner::findOrFail($assessment->school_partner_id);

        $timezone = TimezoneHelper::getSchoolTimezone($schoolPartner);

        $endDate = TimezoneHelper::parse($assessment->end_date, $timezone);
        $now = TimezoneHelper::now($timezone);

        $attempt = StudentAssessmentAttempt::where('student_id', $userId)
            ->where('school_assessment_id', $assessmentId)
            ->first();

        if ($attempt && $attempt->expire_time) {
            $attemptExpire = $attempt->expire_time;
            if ($attemptExpire && (!$endDate || $attemptExpire->lt($endDate))) {
                $endDate = $attemptExpire->copy()->addMinute();
            }
        }

        $isExpired = $endDate && $now->greaterThan($endDate);

        if ($assessment->proctor_stopped_at) {
            return response()->json(['status' => 'expired', 'message' => 'Ujian dihentikan oleh guru. Jawaban tidak dapat disimpan.'], 422);
        }
        if ($assessment->proctor_paused_at || $attempt?->proctor_paused_at) {
            return response()->json(['status' => 'paused', 'message' => 'Ujian sedang dijeda guru.'], 423);
        }

        // Anti-cheat guards: only a live, unfinalized attempt may write answers.
        // Final auto-submits go through studentAssessmentExamEnd(), which is
        // allowed once for a cheating/timeout attempt.
        if (!$attempt) {
            return response()->json([
                'status' => 'not_started',
                'message' => 'Assessment belum dimulai. Silakan mulai timer terlebih dahulu.',
            ], 422);
        }

        if ($attempt->finalized_at || $attempt->status !== 'in_progress') {
            return response()->json([
                'status' => 'error',
                'message' => $attempt->status === 'cheating'
                    ? 'Ujian telah dihentikan karena pelanggaran.'
                    : 'Ujian sudah selesai. Jawaban tidak dapat diubah.',
            ], 422);
        }

        if ($isExpired) {
            return response()->json([
                'status' => 'expired',
                'message' => 'Waktu ujian telah berakhir. Jawaban tidak dapat disimpan.',
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'school_assessment_question_id' => 'required|exists:school_assessment_questions,id',
            'answer_value' => [
                Rule::requiredIf(!$request->auto_submit)
            ],
            'status_answer' => 'required|in:draft,submitted',
        ], [
            'answer_value.required' => 'Jawaban tidak boleh kosong.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        // ambil soal
        // Remedial/susulan child assessments carry no SchoolAssessmentQuestion rows of
        // their own: the form serves the parent's pool, so the browser posts a parent
        // question id. Accept both ids but keep findOrFail so a question from an
        // unrelated assessment still raises ModelNotFoundException.
        $schoolQuestion = SchoolAssessmentQuestion::with('lmsQuestionBank')
            ->whereIn('school_assessment_id', $this->answerQuestionAssessmentIds($assessment))
            ->findOrFail($request->school_assessment_question_id);

        $question = $schoolQuestion->lmsQuestionBank;

        // REMEDIAL: hanya soal milik target remedial yang boleh dinilai. Aturannya
        // sama dengan /end lewat saveInFlightAnswer() (remedialQuestionAllowed()).
        if (!$this->remedialQuestionAllowed($assessment, (int) $userId, $schoolQuestion)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Soal ini bukan bagian dari remedial kamu.',
            ], 422);
        }

        // cari jawaban siswa
        $answer = StudentAssessmentAnswer::where('student_id', $userId)->where('school_assessment_question_id', $request->school_assessment_question_id)
        ->where('school_assessment_id', $assessmentId)->first();

        if ($request->status_answer === 'draft' && $answer && $answer->status_answer === 'submitted') {
            // A draft autosave must never downgrade a submitted answer.
            return response()->json(['status' => 'success', 'message' => 'Jawaban sudah disimpan']);
        }

        // normalisasi answer_value
        $answerData = $request->answer_value;

        // decode JSON jika string
        if (is_string($answerData)) {
            $decoded = json_decode($answerData, true);

            if (json_last_error() === JSON_ERROR_NONE) {
                $answerData = $decoded;
            }
        }

        // jika kosong -> simpan NULL
        if ($answerData === '' || $answerData === [] || $answerData === null) {
            $answerData = null;
        }

        // MCQ: buka array satu elemen menjadi skalar sebelum dibandingkan dan
        // disimpan, supaya baris MCQ baru tidak pernah menyimpan array.
        // Array multi-elemen ambigu untuk MCQ tunggal -> simpan NULL (skor 0).
        if (($question->tipe_soal ?? null) === 'MCQ' && is_array($answerData)) {
            $answerData = count($answerData) === 1 ? reset($answerData) : null;
            if (!is_scalar($answerData)) {
                $answerData = null;
            }
        }

        $schoolAssessment = $assessment;

        $assessmentCategory = strtolower($schoolAssessment->assessment_category ?? '');
        $isRemedial = $assessmentCategory === 'remedial';

        if ($isRemedial && $assessment->parent_assessment_id) {

            // target remedial = soal salah ATAU kosong pada exam sebelumnya
            $remedialTargetBankIds = $this->summaryService->remedialTargetBankIds($assessment, (int) $userId);

            if (!empty($remedialTargetBankIds)) {
                $totalQuestions = count($remedialTargetBankIds);
            } else {
                // target kosong: pakai soal yang benar-benar ditawarkan pada exam sebelumnya
                $offeredBankIds = $this->summaryService->remedialOfferedBankIds($assessment, (int) $userId);

                $totalQuestions = !empty($offeredBankIds)
                    ? count($offeredBankIds)
                    : SchoolAssessmentQuestion::where('school_assessment_id', $assessment->parent_assessment_id)->count();
            }

        } elseif ($assessmentCategory === 'susulan' && $assessment->parent_assessment_id) {

            // susulan memakai pool soal parent, jadi totalnya dari parent pula
            // (kalau dihitung dari id child hasilnya 0 dan summary/proctor kacau).
            $totalQuestions = SchoolAssessmentQuestion::where('school_assessment_id', $assessment->parent_assessment_id)->count();

        } else {

            $totalQuestions = SchoolAssessmentQuestion::where('school_assessment_id', $assessmentId)->count();
        }

        $scorePerQuestion = (float) $schoolQuestion->question_weight;

        // hitung score
        $score = 0;

        if ($answerData !== null) {

            switch ($question->tipe_soal) {

                // MCQ
                case 'MCQ':

                    $correctOption = $question->lmsQuestionOption()
                        ->where('is_correct', 1)
                        ->first();

                        if ($correctOption && $answerData === $correctOption->options_key) {
                            $score = $scorePerQuestion;
                        }

                break;

                // MCMA
                case 'MCMA':

                    // Skor parsial proporsional: setiap opsi benar yang dipilih
                    // mendapat bagian bobot soal (weight / total opsi benar).
                    // Opsi salah diabaikan: tidak mengurangi skor dan tidak
                    // menihilkan jawaban ("setiap jawaban benar mendapat skor").
                    if (is_array($answerData)) {

                        $correctOptions = $question->lmsQuestionOption()
                            ->where('is_correct', 1)
                            ->pluck('options_key')
                            ->map(fn($val) => trim((string)$val))
                            ->toArray();

                        $totalCorrect = count($correctOptions);

                        if ($totalCorrect > 0) {
                            // array_unique: payload duplikat (["A","A","A"]) tidak boleh
                            // digandakan — satu opsi benar hanya dihitung sekali, jadi
                            // skor per soal tidak pernah melebihi question_weight.
                            $normalizedAnswers = array_unique(array_map(fn($val) => trim((string)$val), $answerData));
                            $correctSelected = count(array_intersect($normalizedAnswers, $correctOptions));
                            $score = round(($correctSelected / $totalCorrect) * $scorePerQuestion, 2);
                        }

                    }

                break;

                // MATCHING
                case 'MATCHING':

                    if (is_array($answerData)) {

                        $correctPairs = $question->lmsQuestionOption()
                            ->get()
                            ->filter(function ($opt) {
                                return isset($opt->extra_data['side'])
                                    && $opt->extra_data['side'] === 'left';
                            })
                            ->mapWithKeys(function ($opt) {
                                return [
                                    $opt->options_key => $opt->extra_data['pair_with'] ?? null
                                ];
                            })
                            ->toArray();

                        ksort($correctPairs);
                        ksort($answerData);

                        if ($correctPairs === $answerData) {
                            $score = $scorePerQuestion;
                        }

                    }

                break;

                case 'PG_KOMPLEKS':

                    // Skor parsial proporsional per pasangan kiri->kanan: setiap
                    // item yang cocok mendapat bagian bobot soal (weight / total
                    // item). Item yang tidak dijawab dihitung salah; key ekstra
                    // dari siswa diabaikan; tidak perlu cocok semua.
                    if (is_array($answerData)) {

                        // Baris item tanpa kunci jawaban (answer kosong) bukan butir
                        // yang bisa dinilai: jangan dihitung di totalItems dan jangan
                        // pernah memberi skor.
                        $correctAnswers = $question->lmsQuestionOption()
                            ->get()
                            ->filter(function ($opt) {
                                return isset($opt->extra_data['side']) && $opt->extra_data['side'] === 'item';
                            })
                            ->mapWithKeys(function ($opt) {
                                return [
                                    trim((string) $opt->options_key) => trim((string) ($opt->extra_data['answer'] ?? ''))
                                ];
                            })
                            ->filter(function ($expected) {
                                return $expected !== '';
                            })
                            ->toArray();

                        $totalItems = count($correctAnswers);

                        if ($totalItems > 0) {
                            $normalizedAnswers = [];
                            foreach ($answerData as $leftKey => $value) {
                                $normalizedAnswers[trim((string) $leftKey)] = is_scalar($value)
                                    ? trim((string) $value)
                                    : null;
                            }

                            $correctCount = 0;
                            foreach ($correctAnswers as $leftKey => $expected) {
                                // Hanya nilai siswa yang benar-benar terisi (string
                                // non-kosong) yang boleh cocok; false/''/null tidak
                                // pernah dianggap jawaban.
                                $studentValue = $normalizedAnswers[$leftKey] ?? null;
                                if (is_string($studentValue)
                                    && $studentValue !== ''
                                    && $studentValue === $expected) {
                                    $correctCount++;
                                }
                            }

                            $score = round(($correctCount / $totalItems) * $scorePerQuestion, 2);
                        }

                    }
                break;

                // ESSSAY
                case 'ESSAY':

                    $score = 0;

                break;
            }
        }

        // simpan jawaban
        if ($answer) {

            $updateData = [
                'status_answer' => $request->status_answer,
            ];

            // hanya update jika dikirim
            if ($request->has('answer_value')) {
                $updateData['answer_value'] = $answerData;
                $updateData['question_score'] = $score;
            }

            if ($request->filled('answer_duration')) {
                $updateData['answer_duration'] = $request->answer_duration;
            }

            if ($request->filled('total_exam_duration')) {
                $updateData['total_exam_duration'] = $request->total_exam_duration;
            }

            if ($request->status_answer === 'draft') {
                // Atomic: a submitted row must never be downgraded (a race with an in-flight
                // draft autosave must not revert the submitted answer or its value).
                // A query-builder update bypasses Eloquent casts, so mirror the array cast here:
                // every value (scalar, HTML or array) is JSON-encoded, null stays null.
                $atomicData = $updateData;
                if (array_key_exists('answer_value', $atomicData)) {
                    $atomicData['answer_value'] = $atomicData['answer_value'] === null
                        ? null
                        : json_encode($atomicData['answer_value']);
                }

                $affected = StudentAssessmentAnswer::whereKey($answer->id)
                    ->where('status_answer', '!=', 'submitted')
                    ->update($atomicData);
                if ($affected === 0) {
                    return response()->json(['status' => 'success', 'message' => 'Jawaban sudah disimpan']);
                }
            } else {
                $answer->update($updateData);
            }

        } else {

            $data = [
                'student_id' => $userId,
                'school_assessment_id' => $assessmentId,
                'school_assessment_question_id' => $request->school_assessment_question_id,
                'answer_value' => $answerData,
                'question_score' => $score,
                'status_answer' => $request->status_answer,
                'grading_status' => $question->tipe_soal === 'ESSAY' ? 'pending' : null,
            ];

            if ($request->filled('answer_duration')) {
                $data['answer_duration'] = $request->answer_duration;
            }

            if ($request->filled('total_exam_duration')) {
                $data['total_exam_duration'] = $request->total_exam_duration;
            }

            StudentAssessmentAnswer::create($data);
        }

        if ($request->status_answer === 'submitted') {

            $totalSubmitted = StudentAssessmentAnswer::where('student_id', $userId)
                ->where('school_assessment_id', $assessmentId)
                ->where('status_answer', 'submitted')
                ->count();

            if ($totalSubmitted >= $totalQuestions) {
                Cache::lock("exam_summary_lock_{$assessmentId}_{$userId}", 10)->get(function () use ($request, $userId, $assessmentId, $assessment) {
                    if ($request->filled('total_exam_duration')) {
                        StudentAssessmentAnswer::where('student_id', $userId)
                            ->where('school_assessment_id', $assessmentId)
                            ->update([
                                'total_exam_duration' => $request->total_exam_duration
                            ]);
                    }

                    $this->summaryService->updateStudentAssessmentSummary($userId, $assessment);
                });
            }
        }

        $attempt = StudentAssessmentAttempt::where('student_id', Auth::id())->where('school_assessment_id', $assessmentId)->first();

        // answering counts as activity: keeps the proctor's "last active" fresh and
        // stops the heartbeat-gap rule from striking a student busy writing an answer
        if ($attempt && $attempt->status === 'in_progress' && !$attempt->proctor_paused_at) {
            $attempt->update(['last_heartbeat_at' => now()]);

            // Live proctor notification: one event per answer action (not per keystroke).
            // Progress counts saved answers (draft or submitted) so autosaved drafts
            // are not reported as unanswered.
            $answeredCount = StudentAssessmentAnswer::where('student_id', $userId)
                ->where('school_assessment_id', $assessmentId)
                ->whereNotNull('answer_value')
                ->count();

            app(ProctorService::class)->publish([
                'type' => 'answer_saved',
                'attempt_id' => $attempt->id,
                'assessment_id' => (int) $assessmentId,
                'user_id' => $userId,
                'question_id' => (int) $request->school_assessment_question_id,
                'status_answer' => $request->status_answer,
                'answered' => $answeredCount,
                'total' => $totalQuestions,
                'at' => now()->toIso8601String(),
                'student_name' => Auth::user()->StudentProfile?->nama_lengkap ?? Auth::user()->email,
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Jawaban berhasil disimpan',
        ]);
    }

    public function studentAssessmentExamEnd(Request $request, $role, $schoolName, $schoolId, $curriculumId, $mapelId, $assessmentTypeId, $semester, $assessmentId)
    {
        $userId = Auth::id();

        // Gunakan cache lock per student & assessment agar tidak terjadi double-commit bersamaan
        $lockKey = "exam_end_lock_{$assessmentId}_{$userId}";
        $lock = Cache::lock($lockKey, 15);

        if (!$lock->get()) {
            return response()->json([
                'status' => 'success',
                'message' => 'Proses pengakhiran ujian sedang berlangsung atau telah selesai.'
            ]);
        }

        try {
            $assessment = SchoolAssessment::findOrFail($assessmentId);
            $schoolPartner = SchoolPartner::findOrFail($assessment->school_partner_id);

            $timezone = TimezoneHelper::getSchoolTimezone($schoolPartner);
            $endDate = TimezoneHelper::parse($assessment->end_date, $timezone);
            $now = TimezoneHelper::now($timezone);

            $attempt = StudentAssessmentAttempt::where('student_id', $userId)
                ->where('school_assessment_id', $assessmentId)
                ->first();

            if ($attempt && $attempt->expire_time) {
                $attemptExpire = $attempt->expire_time;
                if ($attemptExpire && (!$endDate || $attemptExpire->lt($endDate))) {
                    $endDate = $attemptExpire->copy()->addMinute();
                }
            }

            // Finalization is one-shot: replaying /end must not re-finalize the
            // attempt. The in-flight answer it carries must not be lost either:
            // a teacher terminate finalizes server-side while the student's
            // client is still live, and that client's /end lands here holding
            // the last unsaved answer.
            if ($attempt && ($attempt->finalized_at || in_array($attempt->status, ['submitted', 'timeout'], true))) {
                $this->persistInFlightAnswer($userId, $assessmentId, $assessment, $request);

                return response()->json([
                    'status' => 'success',
                    'message' => 'Assessment sudah diselesaikan.',
                    'status_attempt' => $attempt->status,
                ]);
            }

            $isExpired = $endDate && $now->greaterThan($endDate);
            $statusAttempt = $request->input('status_attempt', ($isExpired ? 'timeout' : 'submitted'));
            if (!in_array($statusAttempt, ['timeout', 'submitted'], true)) {
                $statusAttempt = $isExpired ? 'timeout' : 'submitted';
            }
            // The server owns the clock. A client that claims its timer ran out while
            // the server still shows more than the 1-minute skew grace must NOT be
            // finalized: a wrong device clock (or a stale cached timer) then ends a
            // live exam silently, which is exactly what happened on 2026-11-25
            // (attempts 3062/3070/3074/3077/3085 finalized 42-52 minutes early and
            // downgraded to 'submitted' while the students were still answering).
            // Refuse, hand back the real remaining time, and let the client resync
            // and continue. Real timeouts stay accepted: the grace band covers the
            // client's auto-submit jitter (0-45s) and second-precision DB timestamps.
            // A voluntary early submit ('submitted') is always honored.
            if ($statusAttempt === 'timeout' && !$isExpired && $endDate && $now->lt($endDate->copy()->subMinute())) {
                $lock->release();

                // $endDate carries the +60s skew grace whenever the attempt's own
                // expire_time binds, so computing the remaining time from it
                // overstated the countdown by up to a minute. Report the time to
                // the student's real deadline instead.
                $bindingDeadline = ($attempt && $attempt->expire_time && $attempt->expire_time->lt($endDate))
                    ? $attempt->expire_time
                    : $endDate;

                return response()->json([
                    'status' => 'still_running',
                    'message' => 'Waktu ujian masih berjalan menurut jam server. Ujian dilanjutkan.',
                    'expire_time' => $attempt->expire_time ? $attempt->expire_time->timestamp * 1000 : null,
                    'remaining_seconds' => max(0, (int) abs($bindingDeadline->getTimestamp() - $now->getTimestamp())),
                ], 422);
            }

            $totalExamDuration = $request->input('total_exam_duration');

            DB::transaction(function () use ($userId, $assessmentId, $assessment, $request, $statusAttempt, $totalExamDuration) {
                // 1. Simpan jawaban aktif saat ini jika ada yang dikirim dan belum tersimpan
                $this->saveInFlightAnswer($userId, $assessmentId, $assessment, $request);

                // 2. Ubah semua jawaban 'draft' menjadi 'submitted' sekaligus dalam 1 query
                StudentAssessmentAnswer::where('student_id', $userId)
                    ->where('school_assessment_id', $assessmentId)
                    ->where('status_answer', 'draft')
                    ->update([
                        'status_answer' => 'submitted'
                    ]);

                // 3. Update total exam duration pada semua jawaban siswa sekaligus dalam 1 query
                if ($totalExamDuration !== null && $totalExamDuration !== '') {
                    StudentAssessmentAnswer::where('student_id', $userId)
                        ->where('school_assessment_id', $assessmentId)
                        ->update([
                            'total_exam_duration' => (int) $totalExamDuration
                        ]);
                }

                // 4. Update durasi per soal jika dikirim dari frontend
                $durations = $request->input('durations');
                if (is_array($durations)) {
                    foreach ($durations as $qId => $dur) {
                        if ($dur > 0) {
                            StudentAssessmentAnswer::where('student_id', $userId)
                                ->where('school_assessment_id', $assessmentId)
                                ->where('school_assessment_question_id', $qId)
                                ->where(function ($q) {
                                    $q->whereNull('answer_duration')->orWhere('answer_duration', '<=', 0);
                                })
                                ->update(['answer_duration' => (int) $dur]);
                        }
                    }
                }

                // 5. Soal yang tidak dijawab sengaja TIDAK diberi baris jawaban kosong:
                // baris otomatis menyamarkan "tidak dijawab" sebagai "terjawab" (nilai 0)
                // dan memicu auto-submit palsu saat attempt berakhir lebih awal.

                // 6. Update status attempt dalam 1 query
                $attempt = StudentAssessmentAttempt::where('student_id', $userId)
                    ->where('school_assessment_id', $assessmentId)
                    ->first();

                if ($attempt && in_array($attempt->status, ['in_progress', 'cheating'])) {
                    $updates = ['finalized_at' => now()];
                    if ($attempt->status !== 'cheating') {
                        $updates['status'] = $statusAttempt;
                    }
                    $attempt->update($updates);
                }

                // 7. Update summary nilai akhir siswa (cukup 1 kali)
                $this->summaryService->updateStudentAssessmentSummary($userId, $assessment);
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Assessment berhasil diselesaikan.',
                'status_attempt' => $statusAttempt,
            ]);

        } finally {
            $lock->release();
        }
    }

    /**
     * Persist the in-flight answer carried by a /end that arrives AFTER the
     * attempt was already finalized (teacher terminate, replayed submit).
     * Create-only: an answer row that already exists is left untouched (a
     * replayed submit must not rewrite saved answers), but an answer that was
     * never saved — the work in flight when a terminate landed — is stored,
     * scored and counted in the summary. Never re-finalizes the attempt.
     */
    private function persistInFlightAnswer(int $userId, int $assessmentId, SchoolAssessment $assessment, Request $request): void
    {
        if (!$request->input('current_question_id')) {
            return;
        }

        DB::transaction(function () use ($userId, $assessmentId, $assessment, $request) {
            $saved = $this->saveInFlightAnswer($userId, $assessmentId, $assessment, $request, createOnly: true);
            if ($saved) {
                $this->summaryService->updateStudentAssessmentSummary($userId, $assessment);
            }
        });
    }

    /**
     * Upsert the current_question_id / current_answer_value pair a /end payload
     * carries: decode the value, score the question, update the existing row
     * (value + score only when a real answer arrived) or create a submitted one.
     * With $createOnly the existing-row branch is skipped entirely so already
     * saved answers can never be rewritten. Returns whether a row was written.
     */
    private function saveInFlightAnswer(int $userId, int $assessmentId, SchoolAssessment $assessment, Request $request, bool $createOnly = false): bool
    {
        $currentQuestionId = $request->input('current_question_id');
        $currentAnswerValue = $request->input('current_answer_value');
        $currentAnswerDuration = $request->input('current_answer_duration', 0);

        if (!$currentQuestionId) {
            return false;
        }

        $schoolQuestion = SchoolAssessmentQuestion::with('lmsQuestionBank')->find($currentQuestionId);
        if (!($schoolQuestion && $schoolQuestion->lmsQuestionBank)) {
            return false;
        }

        // /end must not persist a remedial answer outside the target set: it is not
        // scored or counted. Finalization still proceeds (return false here only
        // skips this one answer row).
        if (!$this->remedialQuestionAllowed($assessment, $userId, $schoolQuestion)) {
            return false;
        }

        $existingCurrentAnswer = StudentAssessmentAnswer::where('student_id', $userId)
            ->where('school_assessment_id', $assessmentId)
            ->where('school_assessment_question_id', $currentQuestionId)
            ->first();

        if ($existingCurrentAnswer && $createOnly) {
            // already saved: a late /end must not rewrite it
            return false;
        }

        $question = $schoolQuestion->lmsQuestionBank;

        $answerData = $currentAnswerValue;
        if (is_string($answerData)) {
            $decoded = json_decode($answerData, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $answerData = $decoded;
            }
        }
        if ($answerData === '' || $answerData === [] || $answerData === null) {
            $answerData = null;
        }

        $score = $this->calculateSingleQuestionScore($assessment, $schoolQuestion, $question, $answerData, $userId);

        if ($existingCurrentAnswer) {
            $updateData = [
                'status_answer' => 'submitted',
                'answer_duration' => $currentAnswerDuration ?: $existingCurrentAnswer->answer_duration,
            ];
            if ($answerData !== null) {
                $updateData['answer_value'] = $answerData;
                $updateData['question_score'] = $score;
            }
            $existingCurrentAnswer->update($updateData);
        } else {
            StudentAssessmentAnswer::create([
                'student_id' => $userId,
                'school_assessment_id' => $assessmentId,
                'school_assessment_question_id' => $currentQuestionId,
                'answer_value' => $answerData,
                'question_score' => $score,
                'answer_duration' => $currentAnswerDuration,
                'status_answer' => 'submitted',
                'grading_status' => $question->tipe_soal === 'ESSAY' ? 'pending' : null,
            ]);
        }

        return true;
    }

    /**
     * Payload 'schoolAssessment' untuk respons form (normal maupun gate susulan)
     * supaya kedua respons tidak pernah berbeda bentuk.
     */
    private function examFormAssessmentPayload(SchoolAssessment $assessment): array
    {
        return $assessment->toArray();
    }

    /**
     * Alasan seorang siswa tidak boleh mengerjakan susulan (null = boleh).
     * Susulan hanya untuk siswa yang BELUM mengerjakan ujian utama: attempt yang
     * sudah difinalisasi/submitted/timeout/cheating, attempt yang masih berjalan,
     * atau jawaban submitted pada parent semuanya menutup susulan.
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

    /**
     * Satu-satunya aturan keanggotaan soal remedial, dipakai /answer dan /end
     * (saveInFlightAnswer). Bukan remedial -> selalu boleh.
     * - target remedial non-kosong: wajib ada di target (salah/kosong exam sebelumnya);
     * - target kosong: fallback ke bank soal yang ditawarkan exam sebelumnya
     *   (komposisi + Publish aware), supaya soal yang tak pernah disajikan tetap ditolak;
     * - keduanya kosong: data legacy/rusak -> pertahankan perilaku lama (boleh).
     */
    private function remedialQuestionAllowed(SchoolAssessment $assessment, int $userId, SchoolAssessmentQuestion $question): bool
    {
        if (strtolower($assessment->assessment_category ?? '') !== 'remedial' || !$assessment->parent_assessment_id) {
            return true;
        }

        $targetBankIds = $this->summaryService->remedialTargetBankIds($assessment, $userId);

        if (!empty($targetBankIds)) {
            return in_array((int) $question->question_bank_id, $targetBankIds, true);
        }

        $offeredBankIds = $this->summaryService->remedialOfferedBankIds($assessment, $userId);

        if (!empty($offeredBankIds)) {
            return in_array((int) $question->question_bank_id, $offeredBankIds, true);
        }

        // legacy fallback: tidak ada target dan tidak ada soal yang bisa direkonstruksi
        return true;
    }

    /**
     * Assessment ids whose question pool the answer endpoint accepts for $assessment.
     * Remedial/susulan children have no SchoolAssessmentQuestion rows (the form serves
     * the parent pool), so their parent id is included. Order/dedup keeps the lookup
     * list stable and int-typed.
     */
    private function answerQuestionAssessmentIds(SchoolAssessment $assessment): array
    {
        $ids = [(int) $assessment->id];

        if (in_array(strtolower($assessment->assessment_category ?? ''), ['remedial', 'susulan'], true)
            && $assessment->parent_assessment_id) {
            $ids[] = (int) $assessment->parent_assessment_id;
        }

        return array_values(array_unique($ids));
    }

    private function calculateSingleQuestionScore($assessment, $schoolQuestion, $question, $answerData, $userId)
    {
        if ($answerData === null) {
            return 0;
        }

        $assessmentCategory = strtolower($assessment->assessment_category ?? '');
        $isRemedial = $assessmentCategory === 'remedial';

        if ($isRemedial && $assessment->parent_assessment_id) {
            // target remedial = soal salah ATAU kosong pada exam sebelumnya
            $remedialTargetBankIds = $this->summaryService->remedialTargetBankIds($assessment, (int) $userId);

            if (empty($remedialTargetBankIds)) {
                $totalQuestions = SchoolAssessmentQuestion::where('school_assessment_id', $assessment->parent_assessment_id)->count();
            } else {
                $totalQuestions = count($remedialTargetBankIds);
            }
        } else {
            $totalQuestions = SchoolAssessmentQuestion::where('school_assessment_id', $assessment->id)->count();
        }

        $scorePerQuestion = (float) $schoolQuestion->question_weight;
        $score = 0;

        switch ($question->tipe_soal) {
            case 'MCQ':
                $correctOption = $question->lmsQuestionOption()
                    ->where('is_correct', 1)
                    ->first();
                    if ($correctOption && $answerData === $correctOption->options_key) {
                        $score = $scorePerQuestion;
                    }
                break;

            case 'MCMA':
                // Skor parsial proporsional: setiap opsi benar yang dipilih
                // mendapat bagian bobot soal; opsi salah diabaikan (tanpa penalti).
                if (is_array($answerData)) {
                    $correctOptions = $question->lmsQuestionOption()
                        ->where('is_correct', 1)
                        ->pluck('options_key')
                        ->map(fn($val) => trim((string)$val))
                        ->toArray();

                    $totalCorrect = count($correctOptions);

                    if ($totalCorrect > 0) {
                        // array_unique: opsi benar yang dipilih berulang dihitung
                        // sekali (cegah skor > question_weight).
                        $normalizedAnswers = array_unique(array_map(fn($val) => trim((string)$val), $answerData));
                        $correctSelected = count(array_intersect($normalizedAnswers, $correctOptions));
                        $score = round(($correctSelected / $totalCorrect) * $scorePerQuestion, 2);
                    }
                }
                break;

            case 'MATCHING':
                if (is_array($answerData)) {
                    $correctPairs = $question->lmsQuestionOption()
                        ->get()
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
                        $score = $scorePerQuestion;
                    }
                }
                break;

            case 'PG_KOMPLEKS':
                // Skor parsial proporsional per pasangan kiri->kanan; item kosong
                // dihitung salah, key ekstra diabaikan, tanpa syarat cocok semua.
                if (is_array($answerData)) {
                    $correctAnswers = $question->lmsQuestionOption()->get()->filter(function ($opt) {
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

                        $score = round(($correctCount / $totalItems) * $scorePerQuestion, 2);
                    }
                }
                break;

            case 'ESSAY':
                $score = 0;
                break;
        }

        return $score;
    }

    // function submit essay image (for ckeditor & direct image attachments)
    public function storeImageEssay(Request $request) {
        $file = $request->file('upload') ?? $request->file('image');

        if (!$file) {
            return response()->json([
                'uploaded' => 0,
                'error' => ['message' => 'Tidak ada file gambar yang diunggah.']
            ], 422);
        }

        $validator = Validator::make(['file' => $file], [
            'file' => 'required|file|mimes:jpeg,jpg,png,gif,webp,heic,heif|max:10240'
        ], [
            'file.mimes' => 'Format file harus berupa gambar (JPG, PNG, GIF, WEBP, HEIC).',
            'file.max' => 'Ukuran gambar maksimal adalah 10 MB.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'uploaded' => 0,
                'error' => ['message' => $validator->errors()->first('file')],
                'message' => $validator->errors()->first('file')
            ], 422);
        }

        $targetDir = public_path('lms-assessment-submission/assessment-test');
        if (!file_exists($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $originName = $file->getClientOriginalName();
        $rawFileName = pathinfo($originName, PATHINFO_FILENAME);
        $safeName = Str::slug(substr($rawFileName, 0, 50));
        if (empty($safeName)) {
            $safeName = 'answer_img';
        }
        $extension = $file->getClientOriginalExtension() ?: 'jpg';
        $finalName = $safeName . '_' . time() . '_' . Str::random(6) . '.' . $extension;

        $file->move($targetDir, $finalName);

        // Give the anti-cheat heartbeat an extended gap window: the native
        // camera/gallery picker suspends page JS for a while.
        AssessmentAntiCheatController::grantFileGrace();

        $url = "/lms-assessment-submission/assessment-test/$finalName";
        return response()->json([
            'fileName' => $finalName,
            'uploaded' => 1,
            'url' => $url,
            'status' => 'success'
        ]);
    }

    // function delete image essay (for ckeditor & attachment removal)
    public function deleteImageEssay(Request $request) {
        $request->validate([
            'imageUrl' => 'required|string',
        ]);

        $url = $request->imageUrl;
        $parsedPath = parse_url($url, PHP_URL_PATH) ?? $url;
        $relativePath = ltrim($parsedPath, '/\\');

        // Security check: restrict deletion only to the assessment-test upload directory
        $allowedPrefix = 'lms-assessment-submission/assessment-test/';
        if (!str_starts_with($relativePath, $allowedPrefix)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $fullImagePath = public_path($relativePath);

        if (file_exists($fullImagePath) && is_file($fullImagePath)) {
            // Security check: resolve symlinks/.. to block path traversal outside the upload directory
            $realpath = realpath($fullImagePath);
            $allowedRealBase = realpath(public_path('lms-assessment-submission/assessment-test')) . DIRECTORY_SEPARATOR;
            if ($realpath === false || !str_starts_with($realpath, $allowedRealBase)) {
                return response()->json(['message' => 'Akses ditolak.'], 403);
            }

            unlink($fullImagePath);
            return response()->json(['message' => 'Gambar berhasil dihapus']);
        }

        return response()->json(['message' => 'Gambar tidak ditemukan'], 404);
    }

    public function studentProjectSubmission(Request $request, $role, $schoolName, $schoolId, $curriculumId, $mapelId, $assessmentTypeId, $semester, $assessmentId)
    {
        $userId = Auth::id();
        $assessment = SchoolAssessment::findOrFail($assessmentId);

        $schoolPartner = SchoolPartner::findOrFail($assessment->school_partner_id);

        $timezone = TimezoneHelper::getSchoolTimezone($schoolPartner);

        $startDate = TimezoneHelper::parse($assessment->start_date, $timezone);
        $endDate = TimezoneHelper::parse($assessment->end_date, $timezone);
        $now = TimezoneHelper::now($timezone);

        $isExpired = $endDate && $now->greaterThan($endDate);
        $isBeforeStart = $startDate && $now->lessThan($startDate);

        if ($isBeforeStart) {
            return response()->json([
                'status' => 'not_started',
                'message' => 'Assessment belum dimulai.'
            ], 422);
        }

        if ($isExpired) {
            return response()->json([
                'status' => 'expired',
                'message' => 'Assessment sudah berakhir.'
            ], 422);
        }
    
        $validator = Validator::make($request->all(), [

            'submission_type' => [
                'required', 'in:file,text'
            ],

            'project_file' => [
                'nullable', 'required_if:submission_type,file', 'file', 'mimes:pdf', 'max:100000'
            ],

            'project_text' => [
                'nullable', 'required_if:submission_type,text'
            ]

        ], [
            'project_file.required_if' => 'Harap upload file assessment.',
            'project_file.mimes' => 'Format file tidak sesuai.',
            'project_file.max' => 'Ukuran file tidak boleh lebih dari 100 MB.',
            'project_text.required_if' => 'Harap isi deskripsi assessment.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $submissionType = $request->submission_type;

        $data = [
            'student_id' => Auth::id(),
            'school_assessment_id' => $assessmentId,
            'submission_type' => $submissionType
        ];

        if ($submissionType === 'file') {
            $file = $request->file("project_file");

            $filename = uniqid() . '.' . $file->getClientOriginalExtension();
            $file->move(public_path('assessment/assessment-file-submission'), $filename);

            $data['file_path'] = $filename;
            $data['original_filename'] = $file->getClientOriginalName();
        } else {
            $data['text_answer'] = $request->project_text;
        }

        StudentProjectSubmission::firstOrCreate(
            [
                'student_id' => Auth::id(),
                'school_assessment_id' => $assessmentId
            ],
            $data
        );

        $this->summaryService->updateStudentAssessmentSummary($userId, $assessment);

        return response()->json([
            'status' => 'success',
            'message' => 'Assessment berhasil disubmit.',
        ]);
    }

    public function studentResultAssessment($role, $schoolName, $schoolId, $curriculumId, $mapelId, $assessmentTypeId, $semester, $assessmentId) 
    {
        $user = UserAccount::with(['StudentProfile','StudentSchoolClass'])->findOrFail(Auth::id());
        $classId = $user->StudentSchoolClass[0]->school_class_id;

        // GET ASSESSMENT
        $schoolAssessment = SchoolAssessment::with('SchoolClass')->find($assessmentId);

        if (!$schoolAssessment) {
            abort(404, 'Assessment tidak ditemukan.');
        }

        // Cek jika siswa memiliki attempt yang masih aktif (in_progress) dan waktu belum kadaluarsa
        $attempt = StudentAssessmentAttempt::where('student_id', $user->id)
            ->where('school_assessment_id', $assessmentId)
            ->first();

        $schoolPartner = SchoolPartner::find($schoolAssessment->school_partner_id);
        $timezone = TimezoneHelper::getSchoolTimezone($schoolPartner);
        $endDate = TimezoneHelper::parse($schoolAssessment->end_date, $timezone);
        $now = TimezoneHelper::now($timezone);

        if ($attempt && $attempt->expire_time) {
            $attemptExpire = $attempt->expire_time;
            // same deadline rule as /answer, /end and start-timer: an attempt whose
            // own clock has died must not be bounced back into the exam while the
            // school window is technically still open.
            if ($attemptExpire && (!$endDate || $attemptExpire->lt($endDate))) {
                $endDate = $attemptExpire->copy()->addMinute();
            }
        }

        $isExpired = $endDate && $now->greaterThan($endDate);

        if ($attempt && $attempt->status === 'in_progress' && !$isExpired) {
            return redirect()->route('lms.studentAssessmentExam.view', [
                $role, $schoolName, $schoolId, $curriculumId, $mapelId, $assessmentTypeId, $semester, $assessmentId
            ]);
        }

        // ROOT (untuk summary)
        $rootAssessmentId = $schoolAssessment->parent_assessment_id ?? $schoolAssessment->id;

        // SUMMARY
        $summary = StudentAssessmentSummary::where('student_id', $user->id)->where('root_assessment_id', $rootAssessmentId)->first();

        // DATA JAWABAN USER
        $answers = StudentAssessmentAnswer::where('student_id',$user->id)->where('school_assessment_id', $assessmentId)->get();

        $totalQuestionsExam = $answers->count();

        $totalCorrect = $answers->whereNotNull('answer_value')->where('question_score', '>', 0)->count();
        $totalWrong = $answers->where('question_score', 0)->count();
        $totalUnanswered = $answers->whereNull('answer_value')->count();
        $totalAnswered = $answers->whereNotNull('answer_value')->count();
        $totalPendingEssay = $answers->where('status_answer', 'submitted')->where('grading_status', 'pending')->count();

        // SCORE
        $rawScore = $answers->whereNotNull('question_score')->sum('question_score');

        // FINAL SCORE
        $category = strtolower($schoolAssessment->assessment_category ?? 'main');

        if ($summary) {

            if ($category === 'main') {
                $finalScore = $summary->main_score ?? $rawScore;
            }

            elseif ($category === 'susulan') {
                $finalScore = $summary->susulan_score ?? $rawScore;
            }

            elseif ($category === 'remedial') {

                // kalau kamu pakai JSON remedial_score
                $remedials = $summary->remedial_score ?? [];

                $currentRemedial = collect($remedials)
                    ->firstWhere('assessment_id', $assessmentId);

                $finalScore = $currentRemedial['score'] ?? $rawScore;
            }

            elseif ($category === 'pengayaan') {
                $finalScore = $summary->pengayaan_score ?? $rawScore;
            }

            else {
                $finalScore = $rawScore;
            }

        } else {
            $finalScore = $rawScore;
        }

        $finalScore = round($finalScore, 2);

        // final global score (lulus / tidak)
        $finalScoreGlobal = null;

        if ($summary) {
            if ($category === 'main') {
                $finalScoreGlobal = $summary->main_score ?? $finalScore;
            }

            elseif ($category === 'susulan') {
                $finalScoreGlobal = $summary->susulan_score ?? $finalScore;
            }

            elseif ($category === 'remedial') {
                $finalScoreGlobal = $finalScore;
            }

            elseif ($category === 'pengayaan') {
                $finalScoreGlobal = $summary->pengayaan_score ?? $finalScore;
            }

            else {
                $finalScoreGlobal = $finalScore;
            }
        }

        // fallback kalau semua null
        $finalScoreGlobal = $finalScoreGlobal ?? $finalScore;

        $maxScore = 100;
        $percentage = $maxScore > 0 ? round(($finalScore / $maxScore) * 100, 2) : 0;

        // DURASI USER
        $durations = $answers->where('answer_duration','>',0)->pluck('answer_duration');
        $fastestRaw = $durations->min() ?? 0;
        $slowestRaw = $durations->max() ?? 0;
        $totalDurationRaw = $answers->where('answer_duration','>',0)->pluck('total_exam_duration')->first() ?? 0;

        $formatDuration = function($seconds){
            if($seconds <= 0) return '-';

            $hours = floor($seconds / 3600);
            $minutes = floor(($seconds % 3600) / 60);
            $secondsRemain = $seconds % 60;

            $parts = [];
            if($hours > 0) $parts[] = $hours.' jam';
            if($minutes > 0) $parts[] = $minutes.' menit';
            if($secondsRemain > 0) $parts[] = $secondsRemain.' detik';

            return implode(' ',$parts);
        };

        $fastest = $formatDuration($fastestRaw);
        $slowest = $formatDuration($slowestRaw);
        $totalDuration = $formatDuration($totalDurationRaw);

        // CONFIDENCE SCORE
        $answered = $totalCorrect + $totalWrong;
        $accuracy = $answered > 0 ? $totalCorrect / $answered : 0;
        $completion = $totalQuestionsExam > 0 ? $answered / $totalQuestionsExam : 0;
        $confidence = round(($accuracy * 0.8 + $completion * 0.2) * 100, 2);

        // TOTAL SISWA
        $totalStudents = StudentSchoolClass::where('school_class_id',$classId)->count();

        $participants = StudentAssessmentAnswer::where('school_assessment_id', $assessmentId)
        ->whereIn('student_id', function ($q) use ($classId) {
            $q->select('student_id')->from('student_school_classes')->where('school_class_id', $classId);
        })->distinct('student_id')->count('student_id');

        // RANKING DURASI
        $allDurations = StudentAssessmentAnswer::where('school_assessment_id',$assessmentId)->where('answer_duration','>', 0)->selectRaw('student_id, SUM(answer_duration) as total_duration')
        ->groupBy('student_id')->orderBy('total_duration')->get();

        $uniqueTotalDurations = $allDurations->pluck('total_duration')->unique()->sort()->values();
        $userTotalDuration = $allDurations->firstWhere('student_id',$user->id)->total_duration ?? null;
        $rankDuration = $userTotalDuration !== null ? $uniqueTotalDurations->search($userTotalDuration) + 1 : null;

        $percentileDuration = ($rankDuration !== null) ? ($participants == 1 ? 100 : round((($participants - $rankDuration) / ($participants - 1)) * 100, 2)) : 0;

        // FASTEST
        $fastestQuestion = StudentAssessmentAnswer::where('school_assessment_id',$assessmentId)->where('answer_duration','>', 0)->selectRaw('student_id, MIN(answer_duration) as duration')
        ->groupBy('student_id')->orderBy('duration')->get();

        $uniqueFastestDurations = $fastestQuestion->pluck('duration')->unique()->sort()->values();
        $userFastestDuration = $fastestQuestion->firstWhere('student_id',$user->id)->duration ?? null;
        $rankFastest = $userFastestDuration !== null ? $uniqueFastestDurations->search($userFastestDuration) + 1 : null;

        $percentileFastest = ($rankFastest !== null) ? ($participants == 1 ? 100 : round((($participants - $rankFastest) / ($participants - 1)) * 100, 2)) : 0;

        // SLOWEST
        $slowestQuestion = StudentAssessmentAnswer::where('school_assessment_id',$assessmentId)->where('answer_duration','>',0)->selectRaw('student_id, MAX(answer_duration) as duration')
        ->groupBy('student_id')->orderBy('duration')->get();

        $uniqueSlowestDuration = $slowestQuestion->pluck('duration')->unique()->sortDesc()->values();
        $userSlowestDuration = $slowestQuestion->firstWhere('student_id',$user->id)->duration ?? null;
        $rankSlowest = $userSlowestDuration !== null ? $uniqueSlowestDuration->search($userSlowestDuration) + 1 : null;

        $percentileSlowest = ($rankSlowest !== null) ? ($participants == 1 ? 100 : round((($participants - $rankSlowest) / ($participants - 1)) * 100, 2)) : 0;

        // CONFIDENCE RANK
        $totalQuestions = StudentAssessmentAnswer::where('school_assessment_id',$assessmentId)->distinct('school_assessment_question_id')->count('school_assessment_question_id');

        $allConfidence = StudentAssessmentAnswer::where('school_assessment_id', $assessmentId)->selectRaw('student_id,
            SUM(CASE WHEN question_score > 0 THEN 1 ELSE 0 END) as correct,
            SUM(CASE WHEN status_answer = "submitted" THEN 1 ELSE 0 END) as answered,
            SUM(answer_duration) as total_duration')
        ->groupBy('student_id')->get();

        $durations = $allConfidence->pluck('total_duration');
        $minDuration = $durations->min();
        $maxDuration = $durations->max();

        $allConfidence = $allConfidence->map(function($row) use ($totalQuestions,$minDuration,$maxDuration){

            $duration = $row->total_duration ?? 0;
            $accuracy = $row->answered > 0 ? $row->correct / $row->answered : 0;
            $completion = $totalQuestions > 0 ? min($row->answered / $totalQuestions, 1) : 0;

            $speed = ($maxDuration == $minDuration) ? 1 : ($maxDuration - $duration) / ($maxDuration - $minDuration);
            $speed = max(min($speed,1),0);

            $confidence = min(($accuracy * 0.7 + $completion * 0.2 + $speed * 0.1) * 100, 100);

            return [
                'student_id'=> $row->student_id,
                'confidence'=> round($confidence,2)
            ];
        })->sortByDesc('confidence')->values();

        $uniqueConfidence = $allConfidence->pluck('confidence')->unique()->sortDesc()->values();
        $userConfidenceRow = $allConfidence->firstWhere('student_id',$user->id);
        $confidence = $userConfidenceRow['confidence'] ?? null;

        $rankConfidence = $confidence !== null ? $uniqueConfidence->search($confidence) + 1 : null;

        $percentileConfidence = ($rankConfidence !== null) ? ($participants == 1 ? 100 : round((($participants - $rankConfidence) / ($participants - 1)) * 100, 2)) : 0;

        $isFullyGraded = $totalPendingEssay === 0;

        // KKM
        $kelasId = $schoolAssessment->SchoolClass?->kelas_id;
        $schoolYear = $schoolAssessment->SchoolClass?->tahun_ajaran;

        $kkm = SubjectPassingGradeCriteria::where('mapel_id', $schoolAssessment->mapel_id)->where('kelas_id', $kelasId)->where('school_year', $schoolYear)->latest()->value('kkm_value') ?? 75;

        $hasAttempt = $answers->count() > 0;

        return view('features.lms.student.assessment.student-assessment-result-test', compact('role', 'schoolName', 'schoolId', 'curriculumId', 'mapelId', 'assessmentTypeId', 'semester',
            'assessmentId', 'user', 'totalQuestions', 'totalCorrect', 'totalWrong', 'totalUnanswered', 'totalPendingEssay', 'finalScore', 'percentage', 'isFullyGraded', 'schoolAssessment',
            'fastest', 'slowest', 'totalDuration', 'confidence', 'percentileDuration', 'percentileFastest', 'percentileSlowest', 'percentileConfidence', 'participants','totalStudents','kkm',
            'hasAttempt', 'finalScoreGlobal', 'category'
        ));
    }

    public function studentProjectResult($role, $schoolName, $schoolId, $curriculumId, $mapelId, $assessmentTypeId, $semester, $assessmentId)
    {
        $user = Auth::user();

        $submission = StudentProjectSubmission::where('student_id', $user->id)
            ->where('school_assessment_id', $assessmentId)
            ->first();

        $score = $submission->score ?? 0;

        // cek apakah sudah dinilai
        $isFullyGraded = $submission && $submission->grading_status === 'graded';

        $schoolAssessment = SchoolAssessment::find($assessmentId);

        return view('features.lms.student.assessment.student-project-assessment-result', compact('role', 'schoolName', 'schoolId', 'curriculumId', 
            'mapelId', 'assessmentTypeId', 'semester', 'assessmentId', 'submission', 'score', 'isFullyGraded', 'schoolAssessment'));
    }
}
