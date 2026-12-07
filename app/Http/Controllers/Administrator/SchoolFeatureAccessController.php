<?php

namespace App\Http\Controllers\Administrator;

use App\Http\Controllers\Controller;
use App\Models\SchoolFeatureAccess;
use App\Models\SchoolPartner;
use App\Services\SchoolFeature\SchoolFeatureService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class SchoolFeatureAccessController extends Controller
{
    public function __construct(private readonly SchoolFeatureService $features) {}

    /** All roles including the '*' base scope, key => label. */
    private function roleOptions(): array
    {
        return [SchoolFeatureAccess::ALL_ROLES => 'Semua Peran'] + $this->features->roles();
    }

    /**
     * EnsureRoleAccess also lets "admin sekolah" into office-management, so the
     * console is restricted to real site admins here.
     */
    private function authorizeSiteAdmin(): void
    {
        abort_unless(
            in_array(strtolower(trim((string) Auth::user()?->role)), ['administrator', 'superadmin', 'super admin'], true),
            403
        );
    }

    public function index($role)
    {
        $this->authorizeSiteAdmin();

        return view('features.lms.administrator.office-management.school-feature-access', [
            'role' => $role,
            'roles' => $this->roleOptions(),
            'groups' => config('school-features.groups'),
            'features' => config('school-features.features'),
        ]);
    }

    public function paginateSchools(Request $request, $role)
    {
        $this->authorizeSiteAdmin();

        $search = trim((string) $request->input('search_school', ''));

        $paginator = SchoolPartner::query()
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('nama_sekolah', 'like', "%{$search}%")
                        ->orWhere('npsn', 'like', "%{$search}%");
                });
            })
            ->orderBy('nama_sekolah')
            ->paginate(10);

        $definitions = $this->features->definitions();
        $modules = array_filter($definitions, fn (array $definition) => $definition['parent'] === null);

        // One query for the whole page; the list shows the base ('*') module count.
        $schoolIds = collect($paginator->items())->pluck('id')->all();

        $rowsBySchool = SchoolFeatureAccess::query()
            ->whereIn('school_partner_id', $schoolIds)
            ->where('role', SchoolFeatureAccess::ALL_ROLES)
            ->get(['school_partner_id', 'feature_key', 'enabled'])
            ->groupBy('school_partner_id');

        $data = collect($paginator->items())->map(function (SchoolPartner $school) use ($modules, $rowsBySchool) {
            $rows = $rowsBySchool->get($school->id, collect())->pluck('enabled', 'feature_key')->all();

            $enabledCount = 0;

            foreach ($modules as $key => $definition) {
                $enabled = array_key_exists($key, $rows)
                    ? (bool) $rows[$key]
                    : (bool) $definition['default'];

                if ($enabled) {
                    $enabledCount++;
                }
            }

            return [
                'id' => $school->id,
                'nama_sekolah' => $school->nama_sekolah,
                'npsn' => $school->npsn,
                'jenjang_sekolah' => $school->jenjang_sekolah,
                'enabled_count' => $enabledCount,
                'total_count' => count($modules),
            ];
        })->values()->all();

        return response()->json([
            'data' => $data,
            'links' => (string) $paginator->links(),
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'last_page' => $paginator->lastPage(),
        ]);
    }

    public function show(Request $request, $role, $schoolId)
    {
        $this->authorizeSiteAdmin();

        $school = SchoolPartner::findOrFail($schoolId);

        $roles = $this->roleOptions();

        $selectedRole = (string) $request->query('role', 'guru');

        if (! array_key_exists($selectedRole, $roles)) {
            $selectedRole = 'guru';
        }

        $matrix = $this->features->matrixFor($school->id, $selectedRole);

        $rows = SchoolFeatureAccess::query()
            ->where('school_partner_id', $school->id)
            ->where('role', $selectedRole)
            ->get()
            ->keyBy('feature_key');

        $definitions = $this->features->definitions();

        $isBase = $selectedRole === SchoolFeatureAccess::ALL_ROLES;

        $modules = [];

        foreach ($definitions as $key => $definition) {
            if ($definition['parent'] !== null) {
                continue;
            }

            if (! $isBase && ! in_array($selectedRole, $definition['roles'], true)) {
                continue;
            }

            $modules[$key] = [
                'key' => $key,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'group' => $definition['group'],
                'roles' => $definition['roles'],
                'default' => $definition['default'],
                'enabled' => (bool) ($matrix[$key] ?? false),
                'is_override' => $rows->has($key),
                'parent_enabled' => true,
                'sub_features' => [],
            ];
        }

        foreach ($definitions as $key => $definition) {
            if ($definition['parent'] === null) {
                continue;
            }

            $parent = $definition['parent'];

            if (! isset($modules[$parent])) {
                continue;
            }

            if (! $isBase && ! in_array($selectedRole, $definition['roles'], true)) {
                continue;
            }

            $modules[$parent]['sub_features'][] = [
                'key' => $key,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'roles' => $definition['roles'],
                'default' => $definition['default'],
                'enabled' => (bool) ($matrix[$key] ?? false),
                'is_override' => $rows->has($key),
                'parent_enabled' => (bool) ($modules[$parent]['enabled'] ?? false),
            ];
        }

        $modules = array_values($modules);

        // Flat, effective view for backward compatibility.
        $flat = [];

        foreach ($modules as $module) {
            $flat[] = [
                'key' => $module['key'],
                'label' => $module['label'],
                'description' => $module['description'],
                'group' => $module['group'],
                'roles' => $module['roles'],
                'default' => $module['default'],
                'enabled' => $module['enabled'],
                'is_override' => $module['is_override'],
            ];

            foreach ($module['sub_features'] as $sub) {
                $flat[] = [
                    'key' => $sub['key'],
                    'label' => $sub['label'],
                    'description' => $sub['description'],
                    'group' => $module['group'],
                    'roles' => $sub['roles'],
                    'default' => $sub['default'],
                    'enabled' => $sub['enabled'],
                    'is_override' => $sub['is_override'],
                ];
            }
        }

        return response()->json([
            'school' => [
                'id' => $school->id,
                'nama_sekolah' => $school->nama_sekolah,
                'npsn' => $school->npsn,
            ],
            'selected_role' => $selectedRole,
            'roles' => $roles,
            'groups' => config('school-features.groups'),
            'modules' => $modules,
            'features' => $flat,
        ]);
    }

    public function update(Request $request, $role, $schoolId)
    {
        $this->authorizeSiteAdmin();

        $school = SchoolPartner::findOrFail($schoolId);

        $data = $request->validate([
            'role' => ['required', Rule::in(array_keys($this->roleOptions()))],
            'features' => 'required|array',
        ]);

        $scope = (string) $data['role'];
        $definitions = $this->features->definitions();

        foreach ($data['features'] as $key => $value) {
            if (! isset($definitions[$key])) {
                continue;
            }

            SchoolFeatureAccess::updateOrCreate(
                [
                    'school_partner_id' => $school->id,
                    'feature_key' => $key,
                    'role' => $scope,
                ],
                [
                    'enabled' => (bool) $value,
                    'updated_by' => Auth::id(),
                ]
            );
        }

        // A disabled module forces every child row off in the same role scope,
        // so stale child rows cannot silently re-enable it later.
        foreach ($data['features'] as $key => $value) {
            if (! isset($definitions[$key]) || $definitions[$key]['parent'] !== null || (bool) $value) {
                continue;
            }

            foreach ($definitions as $subKey => $definition) {
                if ($definition['parent'] !== $key) {
                    continue;
                }

                SchoolFeatureAccess::updateOrCreate(
                    [
                        'school_partner_id' => $school->id,
                        'feature_key' => $subKey,
                        'role' => $scope,
                    ],
                    [
                        'enabled' => false,
                        'updated_by' => Auth::id(),
                    ]
                );
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Akses fitur sekolah berhasil diperbarui.',
        ]);
    }
}
