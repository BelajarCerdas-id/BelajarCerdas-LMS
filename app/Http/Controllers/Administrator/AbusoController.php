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
use Illuminate\Support\Facades\DB;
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
        // 256M and the proxy terminates at 100s: give the stream some headroom
        // and lift the PHP time limit (the FPM cap still applies).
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
            $rows = $search === ''
                ? $this->service->rows($scope)
                : $this->rowsForGroups($groups);

            $path = $this->tempDirectory().DIRECTORY_SEPARATOR.'abuso-'.uniqid('', true).'.xlsx';

            try {
                $this->writer->write($rows, $path);
            } catch (Throwable $exception) {
                @unlink($path);

                throw $exception;
            }

            return response()->download($path, $baseName.'.xlsx')->deleteFileAfterSend(true);
        }

        return $this->downloadIndividualZip($groups, $mode, $baseName);
    }

    private function tempDirectory(): string
    {
        $dir = storage_path('app/tmp');

        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            $dir = sys_get_temp_dir();
        }

        return $dir;
    }

    /**
     * A searched combined export must contain only the matching groups, so its
     * rows are chained group by group.
     *
     * @param  array<int, array<string, mixed>>  $groups
     */
    private function rowsForGroups(array $groups): \Iterator
    {
        foreach ($groups as $group) {
            yield from $this->service->rows($group['scope']);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     */
    private function downloadIndividualZip(array $groups, string $mode, string $baseName)
    {
        $dir = $this->tempDirectory();
        $zipPath = $dir.DIRECTORY_SEPARATOR.'abuso-'.uniqid('', true).'.zip';

        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            abort(500, 'Gagal membuat file ZIP.');
        }

        $opened = true;
        $tempFiles = [];

        try {
            $usedNames = [];

            foreach ($groups as $group) {
                $entryName = $this->zipEntryName($mode, $group, $usedNames);

                $xlsxPath = $dir.DIRECTORY_SEPARATOR.'abuso-'.uniqid('', true).'.xlsx';
                $tempFiles[] = $xlsxPath;

                $this->writer->write(
                    $this->service->rows($group['scope']),
                    $xlsxPath,
                    (string) $group['name']
                );

                if (! $zip->addFile($xlsxPath, $entryName)) {
                    throw new \RuntimeException('Gagal menambahkan file ke ZIP ABUSO: '.$entryName);
                }
            }

            $zip->close();
            $opened = false;
        } catch (Throwable $exception) {
            if ($opened) {
                @$zip->close();
            }

            @unlink($zipPath);

            foreach ($tempFiles as $tempFile) {
                @unlink($tempFile);
            }

            throw $exception;
        }

        foreach ($tempFiles as $tempFile) {
            @unlink($tempFile);
        }

        return response()
            ->download($zipPath, $baseName.'.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true);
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
