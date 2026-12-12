<?php

namespace App\Http\Controllers\Administrator;

use App\Exports\AbusoXlsxStreamWriter;
use App\Http\Controllers\Controller;
use App\Models\Mapel;
use App\Models\SchoolClass;
use App\Models\SchoolPartner;
use App\Services\LMS\Abuso\AbusoAnswerReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;
use ZipArchive;

/**
 * ABUSO (BETA) — site-administrator-only answer report.
 *
 * Reads answers from the DB and exports answers + answer key + per-answer
 * status. Question text is never read or emitted. Admin Sekolah is not a site
 * administrator and must get 403.
 */
class AbusoController extends Controller
{
    private const MODES = ['school', 'subject', 'class', 'teacher'];

    public function __construct(
        private AbusoAnswerReportService $service,
        private AbusoXlsxStreamWriter $writer
    ) {}

    /**
     * Otorisasi ketat: hanya Administrator situs (bukan Admin Sekolah).
     */
    private function authorizeAdmin(): void
    {
        if (! Auth::check() || ! in_array(strtolower(trim((string) Auth::user()->role)), ['administrator', 'admin'], true)) {
            abort(403, 'Akses ditolak. Halaman ABUSO hanya dapat diakses oleh Administrator situs.');
        }
    }

    public function index(Request $request, string $role): View
    {
        $this->authorizeAdmin();

        return view('features.lms.administrator.abuso.abuso-management', compact('role'));
    }

    /**
     * Filter options for the frontend. The JS filters teachers/classes/mapel by
     * school_partner_id client-side, so no per-school server filtering here.
     */
    public function options(Request $request): JsonResponse
    {
        $this->authorizeAdmin();

        $schools = SchoolPartner::query()
            ->orderBy('nama_sekolah')
            ->get(['id', 'nama_sekolah', 'npsn', 'jenjang_sekolah'])
            ->map(fn ($school) => [
                'id' => (int) $school->id,
                'nama_sekolah' => (string) $school->nama_sekolah,
                'npsn' => (string) ($school->npsn ?? ''),
                'jenjang_sekolah' => (string) ($school->jenjang_sekolah ?? ''),
            ])
            ->values();

        $mapel = Mapel::query()
            ->orderBy('mata_pelajaran')
            ->get(['id', 'school_partner_id', 'mata_pelajaran'])
            ->map(fn ($subject) => [
                'id' => (int) $subject->id,
                'school_partner_id' => $subject->school_partner_id !== null ? (int) $subject->school_partner_id : null,
                'name' => (string) $subject->mata_pelajaran,
            ])
            ->values();

        $classes = SchoolClass::query()
            ->orderBy('class_name')
            ->get(['id', 'school_partner_id', 'class_name', 'tahun_ajaran'])
            ->map(fn ($class) => [
                'id' => (int) $class->id,
                'school_partner_id' => $class->school_partner_id !== null ? (int) $class->school_partner_id : null,
                'name' => (string) $class->class_name,
                'tahun_ajaran' => (string) ($class->tahun_ajaran ?? ''),
            ])
            ->values();

        $teachers = $this->teacherOptions();

        return response()->json([
            'schools' => $schools,
            'mapel' => $mapel,
            'classes' => $classes,
            'teachers' => $teachers,
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAdmin();

        $mode = $this->resolveMode($request);
        $page = max(1, (int) $request->query('page', 1));
        $perPage = (int) $request->query('per_page', 15);
        $perPage = max(1, min(100, $perPage));

        $groups = $this->service->groups([
            'mode' => $mode,
            'school_id' => $request->query('school_id'),
            'group_id' => $request->query('group_id'),
            'assessment_id' => $request->query('assessment_id'),
            'search' => $request->query('search'),
        ]);

        $total = count($groups);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $pagedGroups = array_slice($groups, ($page - 1) * $perPage, $perPage);

        $summary = [
            'group_count' => $total,
            'assessment_count' => 0,
            'student_count' => 0,
            'answer_count' => 0,
        ];

        foreach ($groups as $group) {
            $summary['assessment_count'] += (int) $group['assessment_count'];
            $summary['student_count'] += (int) $group['student_count'];
            $summary['answer_count'] += (int) $group['answer_count'];
        }

        return response()->json([
            'mode' => $mode,
            'groups' => array_values($pagedGroups),
            'summary' => $summary,
            'pagination' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'total' => $total,
                'per_page' => $perPage,
            ],
        ]);
    }

    public function export(Request $request)
    {
        $this->authorizeAdmin();

        // Streaming keeps peak memory flat, but the office FPM pool defaults to
        // 256M and the proxy terminates at 180s: give the stream some headroom
        // and lift the PHP time limit (the FPM cap still applies).
        ini_set('memory_limit', '512M');
        set_time_limit(0);

        $this->pruneStaleExports();

        $mode = $this->resolveMode($request);
        $format = strtolower(trim((string) $request->query('format', 'combined')));
        if (! in_array($format, ['combined', 'individual'], true)) {
            $format = 'combined';
        }

        $search = trim((string) $request->query('search', ''));

        $scope = [
            'mode' => $mode,
            'school_id' => $request->query('school_id'),
            'group_id' => $request->query('group_id'),
            'assessment_id' => $request->query('assessment_id'),
            'search' => $search,
        ];

        $groups = $this->service->groups($scope);

        if (empty($groups)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak ada data jawaban untuk filter yang dipilih.',
            ], 422);
        }

        $stamp = now()->format('Ymd-His');
        $baseName = 'ABUSO-beta-'.$mode.'-'.$stamp;

        if ($format === 'combined') {
            $path = $this->tempDirectory().DIRECTORY_SEPARATOR.'abuso-'.uniqid('', true).'.xlsx';

            try {
                $this->generateCombined($path, $scope, $groups, $search);
            } catch (Throwable $exception) {
                @unlink($path);

                throw $exception;
            }

            return response()->download($path, $baseName.'.xlsx')->deleteFileAfterSend(true);
        }

        return $this->downloadIndividualZip($groups, $mode, $baseName);
    }

    /**
     * SSE export progress. The actual file is generated by the same helpers as
     * the direct export, then handed to downloadExport() by an opaque token.
     */
    public function exportStream(Request $request, string $role)
    {
        $this->authorizeAdmin();

        ini_set('memory_limit', '512M');
        set_time_limit(0);

        $mode = $this->resolveMode($request);
        $format = strtolower(trim((string) $request->query('format', 'combined')));
        if (! in_array($format, ['combined', 'individual'], true)) {
            $format = 'combined';
        }

        $search = trim((string) $request->query('search', ''));

        $scope = [
            'mode' => $mode,
            'school_id' => $request->query('school_id'),
            'group_id' => $request->query('group_id'),
            'assessment_id' => $request->query('assessment_id'),
            'search' => $search,
        ];

        return response()->stream(function () use ($role, $mode, $format, $search, $scope) {
            @ini_set('zlib.output_compression', '0');
            @ini_set('output_buffering', '0');
            ob_implicit_flush(true);

            $this->pruneStaleExports();

            $aborted = false;
            $path = null;
            $token = null;

            $onProgress = function (int $processed, int $total) use (&$aborted): void {
                if (connection_aborted()) {
                    $aborted = true;

                    throw new \RuntimeException('ABUSO export stream aborted by client.');
                }

                $percent = $total > 0
                    ? (int) floor(min($processed, $total) / $total * 100)
                    : 0;

                $this->emitSse([
                    'stage' => 'exporting',
                    'processed' => $processed,
                    'total' => $total,
                    'percent' => max(0, min(99, $percent)),
                ]);
            };

            try {
                $groups = $this->service->groups($scope);

                if (empty($groups)) {
                    $this->emitSse([
                        'stage' => 'error',
                        'message' => 'Tidak ada data jawaban untuk filter yang dipilih.',
                    ]);

                    return;
                }

                // rows() iterates every assessment in scope for an unsearched
                // combined export, while groups() drops answer-less groups.
                // Match the total to the path actually being generated.
                $totalAssessments = $format === 'combined' && $search === ''
                    ? $this->service->countAssessments($scope)
                    : $this->sumAssessmentCounts($groups);

                $token = bin2hex(random_bytes(16));
                $extension = $format === 'combined' ? '.xlsx' : '.zip';
                $name = 'ABUSO-beta-'.$mode.'-'.now()->format('Ymd-His').$extension;
                $path = $this->tempDirectory().DIRECTORY_SEPARATOR.'abuso-'.$token.$extension;

                $this->emitSse([
                    'stage' => 'preparing',
                    'processed' => 0,
                    'total' => $totalAssessments,
                    'percent' => 0,
                ]);

                if ($format === 'combined') {
                    $this->generateCombined($path, $scope, $groups, $search, $onProgress, $totalAssessments);
                } else {
                    $this->generateIndividualZip($path, $groups, $mode, $onProgress, $totalAssessments);
                }

                Cache::put('abuso_export:'.$token, [
                    'path' => $path,
                    'name' => $name,
                    'user_id' => Auth::id(),
                ], now()->addMinutes(30));

                $this->emitSse([
                    'stage' => 'done',
                    'percent' => 100,
                    'download' => route('lms.office.abuso.download', ['role' => $role, 'token' => $token]),
                    'name' => $name,
                ]);
            } catch (Throwable $exception) {
                if ($path !== null) {
                    @unlink($path);
                }

                if ($aborted) {
                    return;
                }

                Log::error('ABUSO export stream failed', [
                    'mode' => $mode,
                    'format' => $format,
                    'message' => $exception->getMessage(),
                ]);

                $this->emitSse([
                    'stage' => 'error',
                    'message' => 'Gagal membuat file export. Silakan coba lagi.',
                ]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    public function downloadExport(Request $request, string $role, string $token)
    {
        $this->authorizeAdmin();

        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            abort(404);
        }

        $key = 'abuso_export:'.$token;
        $entry = Cache::get($key);

        if (! is_array($entry)
            || (int) ($entry['user_id'] ?? 0) !== (int) Auth::id()
            || empty($entry['path'])
            || ! is_file($entry['path'])) {
            abort(404);
        }

        Cache::forget($key);

        return response()
            ->download($entry['path'], (string) ($entry['name'] ?? 'ABUSO-beta.xlsx'))
            ->deleteFileAfterSend(true);
    }

    private function emitSse(array $payload): void
    {
        echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";

        if (ob_get_level() > 0) {
            @ob_flush();
        }

        flush();
    }

    /**
     * Token downloads live for 30 minutes, so files older than two hours are
     * stale (crashed requests, abandoned downloads). Failure-tolerant and cheap.
     */
    private function pruneStaleExports(): void
    {
        $dir = storage_path('app/tmp');

        if (! is_dir($dir)) {
            return;
        }

        $cutoff = now()->subHours(2)->getTimestamp();

        foreach (['abuso-*.xlsx', 'abuso-*.zip'] as $pattern) {
            $files = glob($dir.DIRECTORY_SEPARATOR.$pattern);

            if ($files === false) {
                continue;
            }

            foreach ($files as $file) {
                $modifiedAt = @filemtime($file);

                if ($modifiedAt !== false && $modifiedAt < $cutoff) {
                    @unlink($file);
                }
            }
        }
    }

    private function tempDirectory(): string
    {
        $dir = storage_path('app/tmp');

        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        // A dir created by another user/umask can exist but not be writable.
        @chmod($dir, 0775);

        if (is_dir($dir) && is_writable($dir)) {
            return $dir;
        }

        $fallback = sys_get_temp_dir();

        if (! is_dir($fallback) || ! is_writable($fallback)) {
            throw new \RuntimeException('Direktori sementara export ABUSO tidak dapat ditulis.');
        }

        return $fallback;
    }

    /**
     * A searched combined export must contain only the matching groups, so its
     * rows are chained group by group. Progress is rebased to the global total.
     *
     * @param  array<int, array<string, mixed>>  $groups
     */
    private function rowsForGroups(array $groups, ?callable $onProgress = null, ?int $total = null): \Iterator
    {
        $total ??= $this->sumAssessmentCounts($groups);
        $base = 0;

        foreach ($groups as $group) {
            $groupTotal = (int) $group['assessment_count'];
            $groupBase = $base;

            yield from $this->service->rows(
                $group['scope'],
                $onProgress === null
                    ? null
                    : function (int $processed) use ($onProgress, $groupBase, $total): void {
                        $onProgress($groupBase + $processed, $total);
                    },
                $groupTotal
            );

            $base += $groupTotal;
        }
    }

    private function generateCombined(
        string $path,
        array $scope,
        array $groups,
        string $search,
        ?callable $onProgress = null,
        ?int $total = null
    ): void {
        $rows = $search === ''
            ? $this->service->rows($scope, $onProgress, $total)
            : $this->rowsForGroups($groups, $onProgress, $total);

        $this->writer->write($rows, $path);
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     */
    private function sumAssessmentCounts(array $groups): int
    {
        $total = 0;

        foreach ($groups as $group) {
            $total += (int) $group['assessment_count'];
        }

        return $total;
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     */
    private function downloadIndividualZip(array $groups, string $mode, string $baseName)
    {
        $path = $this->tempDirectory().DIRECTORY_SEPARATOR.'abuso-'.uniqid('', true).'.zip';

        try {
            $this->generateIndividualZip($path, $groups, $mode);
        } catch (Throwable $exception) {
            @unlink($path);

            throw $exception;
        }

        return response()
            ->download($path, $baseName.'.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true);
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     */
    private function generateIndividualZip(
        string $path,
        array $groups,
        string $mode,
        ?callable $onProgress = null,
        ?int $total = null
    ): void {
        $total ??= $this->sumAssessmentCounts($groups);
        $dir = $this->tempDirectory();

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Tidak dapat membuat file ZIP ABUSO.');
        }

        $opened = true;
        $tempFiles = [];
        $base = 0;

        try {
            $usedNames = [];

            foreach ($groups as $group) {
                $entryName = $this->zipEntryName($mode, $group, $usedNames);

                $xlsxPath = $dir.DIRECTORY_SEPARATOR.'abuso-'.uniqid('', true).'.xlsx';
                $tempFiles[] = $xlsxPath;

                $groupTotal = (int) $group['assessment_count'];
                $groupBase = $base;

                $rows = $this->service->rows(
                    $group['scope'],
                    $onProgress === null
                        ? null
                        : function (int $processed) use ($onProgress, $groupBase, $total): void {
                            $onProgress($groupBase + $processed, $total);
                        },
                    $groupTotal
                );

                $this->writer->write($rows, $xlsxPath, (string) $group['name']);

                if (! $zip->addFile($xlsxPath, $entryName)) {
                    throw new \RuntimeException('Gagal menambahkan file ke ZIP ABUSO: '.$entryName);
                }

                $base += $groupTotal;
            }

            $zip->close();
            $opened = false;
        } catch (Throwable $exception) {
            if ($opened) {
                try {
                    $zip->close();
                } catch (Throwable) {
                    // Never let a close failure mask the original exception.
                }
            }

            @unlink($path);

            foreach ($tempFiles as $tempFile) {
                @unlink($tempFile);
            }

            throw $exception;
        }

        foreach ($tempFiles as $tempFile) {
            @unlink($tempFile);
        }
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  array<string, bool>  $usedNames
     */
    private function zipEntryName(string $mode, array $group, array &$usedNames): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($group['name'] ?? ''));
        $name = trim((string) $name, '-_.');

        if ($name === '') {
            $name = (string) ($group['group_id'] ?? $group['school_id'] ?? 'group');
        }

        $name = substr($name, 0, 80);
        $entryName = 'ABUSO-'.$mode.'-'.$name.'.xlsx';

        if (isset($usedNames[$entryName])) {
            $suffix = (string) ($group['group_id'] ?? $group['school_id'] ?? 'x');
            $entryName = 'ABUSO-'.$mode.'-'.$name.'-'.$suffix.'.xlsx';
            $counter = 2;

            while (isset($usedNames[$entryName])) {
                $entryName = 'ABUSO-'.$mode.'-'.$name.'-'.$suffix.'-'.$counter.'.xlsx';
                $counter++;
            }
        }

        $usedNames[$entryName] = true;

        return $entryName;
    }

    /**
     * Teachers that own at least one assessment. One entry per (teacher, school)
     * pair so the frontend school filter can resolve them.
     *
     * @return array<int, array<string, mixed>>
     */
    private function teacherOptions(): array
    {
        $rows = DB::table('school_assessments as sa')
            ->join('user_accounts as u', 'u.id', '=', 'sa.user_id')
            ->leftJoin('school_staff_profiles as ssp', 'ssp.user_id', '=', 'u.id')
            ->whereRaw('LOWER(u.role) = ?', ['guru'])
            ->select('u.id as id', 'sa.school_partner_id as school_partner_id', 'u.email as email', 'ssp.nama_lengkap as nama_lengkap')
            ->distinct()
            ->get();

        $teachers = [];

        foreach ($rows as $row) {
            $userId = (int) $row->id;
            $schoolId = $row->school_partner_id !== null ? (int) $row->school_partner_id : null;
            $key = $userId.':'.($schoolId ?? 0);

            $staffName = trim((string) ($row->nama_lengkap ?? ''));
            $name = $staffName !== '' ? $staffName : (string) ($row->email ?? '');

            if (isset($teachers[$key])) {
                continue;
            }

            $teachers[$key] = [
                'id' => $userId,
                'school_partner_id' => $schoolId,
                'name' => $name,
                'email' => (string) ($row->email ?? ''),
            ];
        }

        $teachers = array_values($teachers);

        usort($teachers, function (array $a, array $b): int {
            return strcasecmp($a['name'], $b['name'])
                ?: ($a['school_partner_id'] <=> $b['school_partner_id']);
        });

        return $teachers;
    }

    private function resolveMode(Request $request): string
    {
        $mode = strtolower(trim((string) $request->query('mode', 'school')));

        return in_array($mode, self::MODES, true) ? $mode : 'school';
    }
}
