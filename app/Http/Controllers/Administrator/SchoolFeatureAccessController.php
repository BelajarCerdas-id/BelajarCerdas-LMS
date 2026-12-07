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

        // One request returns every scope so the table never refetches per role.
        $states = $this->features->matricesFor($school->id);
        $definitions = $this->features->definitions();

        $overrideRows = SchoolFeatureAccess::query()
            ->where('school_partner_id', $school->id)
            ->get(['feature_key', 'role']);

        $overrides = array_fill_keys(array_keys($roles), []);

        foreach ($overrideRows as $row) {
            if (! array_key_exists($row->role, $overrides)) {
                $overrides[$row->role] = [];
            }

            if (! in_array($row->feature_key, $overrides[$row->role], true)) {
                $overrides[$row->role][] = $row->feature_key;
            }
        }

        foreach ($overrides as $scope => $keys) {
            sort($overrides[$scope]);
        }

        $selectedOverrides = $overrides[$selectedRole] ?? [];

        $modules = [];

        foreach ($definitions as $key => $definition) {
            if ($definition['parent'] !== null) {
                continue;
            }

            $modules[$key] = [
                'key' => $key,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'group' => $definition['group'],
                'roles' => $definition['roles'],
                'default' => $definition['default'],
                'enabled' => (bool) ($states[$selectedRole][$key] ?? false),
                'is_override' => in_array($key, $selectedOverrides, true),
                'parent_enabled' => true,
                'sub_features' => [],
            ];
        }

        foreach ($definitions as $key => $definition) {
            if ($definition['parent'] === null) {
                continue;
            }

            $parent = $definition['parent'];

            $modules[$parent]['sub_features'][] = [
                'key' => $key,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'roles' => $definition['roles'],
                'default' => $definition['default'],
                'enabled' => (bool) ($states[$selectedRole][$key] ?? false),
                'is_override' => in_array($key, $selectedOverrides, true),
                'parent_enabled' => (bool) ($modules[$parent]['enabled'] ?? false),
            ];
        }

        $modules = array_values($modules);

        // Flat, effective view for the selected scope (backward compatibility).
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
            'states' => $states,
            'overrides' => $overrides,
            'features' => $flat,
        ]);
    }

    public function update(Request $request, $role, $schoolId)
    {
        $this->authorizeSiteAdmin();

        $school = SchoolPartner::findOrFail($schoolId);

        $scopes = array_keys($this->roleOptions());

        if ($request->has('changes')) {
            $data = $request->validate([
                'changes' => 'required|array|min:1',
                'changes.*.feature_key' => 'required|string',
                'changes.*.role' => ['required', Rule::in($scopes)],
                'changes.*.enabled' => 'required|boolean',
            ]);

            $changes = $data['changes'];
        } else {
            // Legacy single-scope payload: {"role": "...", "features": {"key": bool}}.
            $data = $request->validate([
                'role' => ['required', Rule::in($scopes)],
                'features' => 'required|array',
            ]);

            $changes = [];

            foreach ($data['features'] as $key => $enabled) {
                $changes[] = [
                    'feature_key' => $key,
                    'role' => $data['role'],
                    'enabled' => (bool) $enabled,
                ];
            }
        }

        $definitions = $this->features->definitions();
        $prior = $this->features->matricesFor($school->id);

        // key|scope => change. Later entries overwrite earlier ones.
        $pending = [];

        foreach ($changes as $change) {
            $key = (string) $change['feature_key'];

            if (! isset($definitions[$key])) {
                continue;
            }

            $definition = $definitions[$key];
            $enabled = (bool) $change['enabled'];

            // '*' only targets the feature's applicable roles; writing roles
            // outside its list would create meaningless overrides.
            $changeScopes = $change['role'] === SchoolFeatureAccess::ALL_ROLES
                ? array_values(array_unique(array_merge([SchoolFeatureAccess::ALL_ROLES], $definition['roles'])))
                : [$change['role']];

            foreach ($changeScopes as $scope) {
                // Explicit changes outside the feature's role list are inert:
                // skip them rather than writing meaningless overrides.
                if ($scope !== SchoolFeatureAccess::ALL_ROLES && ! in_array($scope, $definition['roles'], true)) {
                    continue;
                }

                $from = (bool) ($prior[$scope][$key] ?? $definition['default']);

                $pending[$key.'|'.$scope] = [
                    'feature_key' => $key,
                    'role' => $scope,
                    'enabled' => $enabled,
                    'from' => $from,
                ];
            }
        }

        // Parent-off cascade: only children that were effectively on before
        // this request become real changes; already-off children emit nothing.
        $cascade = [];

        foreach ($pending as $entry) {
            $definition = $definitions[$entry['feature_key']];

            if ($definition['parent'] !== null || $entry['enabled']) {
                continue;
            }

            foreach ($definitions as $subKey => $subDefinition) {
                if ($subDefinition['parent'] !== $entry['feature_key']) {
                    continue;
                }

                $scope = $entry['role'];
                $priorValue = (bool) ($prior[$scope][$subKey] ?? $subDefinition['default']);

                if (! $priorValue) {
                    continue;
                }

                $mapKey = $subKey.'|'.$scope;

                $cascade[$mapKey] = [
                    'feature_key' => $subKey,
                    'role' => $scope,
                    'enabled' => false,
                    // Keep the prior from when an explicit child change exists.
                    'from' => $pending[$mapKey]['from'] ?? $priorValue,
                ];
            }
        }

        $pending = array_merge($pending, $cascade);

        foreach ($pending as $entry) {
            SchoolFeatureAccess::updateOrCreate(
                [
                    'school_partner_id' => $school->id,
                    'feature_key' => $entry['feature_key'],
                    'role' => $entry['role'],
                ],
                [
                    'enabled' => $entry['enabled'],
                    'updated_by' => Auth::id(),
                ]
            );
        }

        $applied = array_values($pending);

        return response()->json([
            'status' => 'success',
            'message' => 'Akses fitur sekolah berhasil diperbarui.',
            'count' => count($applied),
            'applied' => $applied,
        ]);
    }
}
