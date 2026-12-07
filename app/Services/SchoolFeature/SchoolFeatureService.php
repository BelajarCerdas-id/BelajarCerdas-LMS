<?php

namespace App\Services\SchoolFeature;

use App\Models\SchoolFeatureAccess;
use App\Models\TeacherMapel;
use App\Models\UserAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Per-school feature access control (module + sub-feature, role scoped).
 *
 * Everything here is request-scoped on purpose: Octane keeps workers alive, so
 * no static or singleton memoization of per-school/feature data is allowed.
 */
class SchoolFeatureService
{
    /** DB role string (normalized) => canonical role key. */
    private const ROLE_MAP = [
        'siswa' => 'siswa',
        'guru' => 'guru',
        'orang tua' => 'orang_tua',
        'kepala sekolah' => 'kepala_sekolah',
        'wakil kepala sekolah' => 'wakil_kepala_sekolah',
        'wakil kesiswaan' => 'wakil_kesiswaan',
        'admin sekolah' => 'admin_sekolah',
        'yayasan' => 'yayasan',
    ];

    /**
     * Role tabs shown in the console (canonical key => label).
     */
    public function roles(): array
    {
        return (array) config('school-features.roles', []);
    }

    /**
     * Map a DB role string to its canonical role key.
     */
    public function canonicalRole(?string $role): string
    {
        $normalized = strtolower(trim((string) $role));

        return self::ROLE_MAP[$normalized] ?? $normalized;
    }

    /**
     * Flattened catalog of modules and sub-features.
     *
     * key => [
     *     'key' => string,
     *     'parent' => ?string (null for modules),
     *     'label' => string,
     *     'group' => string,
     *     'description' => string,
     *     'roles' => array (canonical role keys),
     *     'default' => bool,
     *     'route_prefixes' => array,
     *     'path_prefixes' => array,
     * ]
     */
    public function definitions(): array
    {
        $fallback = (bool) config('school-features.default', true);
        $allRoles = array_keys($this->roles());
        $definitions = [];

        foreach ((array) config('school-features.features', []) as $key => $feature) {
            $moduleDefault = (bool) ($feature['default'] ?? $fallback);
            $moduleRoles = (array) ($feature['roles'] ?? $allRoles);

            $definitions[$key] = [
                'key' => $key,
                'parent' => null,
                'label' => $feature['label'] ?? $key,
                'group' => $feature['group'] ?? 'lainnya',
                'description' => $feature['description'] ?? '',
                'roles' => $moduleRoles,
                'default' => $moduleDefault,
                'route_prefixes' => (array) ($feature['route_prefixes'] ?? []),
                'path_prefixes' => (array) ($feature['path_prefixes'] ?? []),
            ];

            foreach ((array) ($feature['sub_features'] ?? []) as $subKey => $sub) {
                $definitions[$subKey] = [
                    'key' => $subKey,
                    'parent' => $key,
                    'label' => $sub['label'] ?? $subKey,
                    'group' => $feature['group'] ?? 'lainnya',
                    'description' => $sub['description'] ?? '',
                    'roles' => (array) ($sub['roles'] ?? $moduleRoles),
                    'default' => (bool) ($sub['default'] ?? $moduleDefault),
                    'route_prefixes' => (array) ($sub['route_prefixes'] ?? []),
                    'path_prefixes' => (array) ($sub['path_prefixes'] ?? []),
                ];
            }
        }

        return $definitions;
    }

    /**
     * Parent module key for a sub-feature key (null for modules and unknowns).
     */
    public function parentKeyFor(string $key): ?string
    {
        return $this->definitions()[$key]['parent'] ?? null;
    }

    /**
     * Resolve a feature key from the route name and path.
     *
     * Admin tooling and always-allowed endpoints are checked first so they can
     * never be claimed by a school-facing feature. The most specific prefix
     * wins; on an equal-length tie the key with more dots (sub-feature) wins.
     */
    public function keyForNameAndPath(?string $routeName, string $path): ?string
    {
        $routeName = $routeName === null ? null : trim($routeName);
        $path = ltrim($path, '/');

        if ($routeName !== null && $routeName !== '') {
            foreach ((array) config('school-features.admin_prefixes', []) as $prefix) {
                if ($prefix !== '' && str_starts_with($routeName, $prefix)) {
                    return null;
                }
            }
        }

        foreach ((array) config('school-features.admin_path_prefixes', []) as $prefix) {
            if ($prefix !== '' && str_starts_with($path, $prefix)) {
                return null;
            }
        }

        if ($routeName !== null && $routeName !== '') {
            foreach ((array) config('school-features.always_allowed', []) as $prefix) {
                if ($prefix !== '' && str_starts_with($routeName, $prefix)) {
                    return null;
                }
            }
        }

        $definitions = $this->definitions();

        if ($routeName !== null && $routeName !== '') {
            $match = $this->longestMatch($definitions, 'route_prefixes', $routeName);

            if ($match !== null) {
                return $match;
            }
        }

        return $this->longestMatch($definitions, 'path_prefixes', $path);
    }

    /**
     * Longest-prefix match across modules and sub-features.
     */
    private function longestMatch(array $definitions, string $prefixKey, string $value): ?string
    {
        $bestKey = null;
        $bestLength = -1;

        foreach ($definitions as $key => $definition) {
            foreach ((array) ($definition[$prefixKey] ?? []) as $prefix) {
                if ($prefix === '' || ! str_starts_with($value, $prefix)) {
                    continue;
                }

                $length = strlen($prefix);

                if ($length > $bestLength) {
                    $bestLength = $length;
                    $bestKey = $key;

                    continue;
                }

                // Equal prefix length: the more specific (more dotted) key wins.
                if ($length === $bestLength
                    && $bestKey !== null
                    && substr_count($key, '.') > substr_count($bestKey, '.')) {
                    $bestKey = $key;
                }
            }
        }

        return $bestKey;
    }

    /**
     * Effective feature matrix for a school, optionally scoped to a role.
     *
     * Base scope ('*'): row(key,'*') ?? default; sub = parent && own.
     * Role scope: rows for that role fall back to the '*' row, and a key whose
     * roles do not include the role is always false.
     */
    public function matrixFor(?int $schoolId, ?string $role = null): array
    {
        return $this->matrixFromRows($this->rowsFor($schoolId), $role);
    }

    /**
     * Effective matrices for every scope: '*' plus each configured role.
     *
     * @return array<string, array<string, bool>>
     */
    public function matricesFor(?int $schoolId): array
    {
        $rows = $this->rowsFor($schoolId);

        $scopes = array_merge(
            [SchoolFeatureAccess::ALL_ROLES],
            array_keys($this->roles())
        );

        $matrices = [];

        foreach ($scopes as $scope) {
            $matrices[$scope] = $this->matrixFromRows($rows, $scope);
        }

        return $matrices;
    }

    /**
     * Raw rows for a school keyed "feature_key|role".
     */
    private function rowsFor(?int $schoolId): array
    {
        $schoolId = (int) $schoolId;

        if ($schoolId <= 0) {
            return [];
        }

        $rows = [];

        $records = SchoolFeatureAccess::query()
            ->where('school_partner_id', $schoolId)
            ->get(['feature_key', 'role', 'enabled']);

        foreach ($records as $record) {
            $rows[$record->feature_key.'|'.$record->role] = (bool) $record->enabled;
        }

        return $rows;
    }

    /**
     * Build the effective matrix from raw feature rows keyed "key|role".
     */
    public function matrixFromRows(array $rows, ?string $role = null): array
    {
        $definitions = $this->definitions();
        $scope = ($role === null || $role === '' || $role === SchoolFeatureAccess::ALL_ROLES)
            ? SchoolFeatureAccess::ALL_ROLES
            : $role;

        // Unknown/custom roles fail open to the base scope instead of locking
        // every feature out (e.g. "Wakil Kurikulum"). Known roles still honour
        // each feature's roles list below.
        if ($scope !== SchoolFeatureAccess::ALL_ROLES && ! array_key_exists($scope, $this->roles())) {
            $scope = SchoolFeatureAccess::ALL_ROLES;
        }

        $matrix = [];

        foreach ($definitions as $key => $definition) {
            if ($definition['parent'] !== null) {
                continue;
            }

            if ($scope !== SchoolFeatureAccess::ALL_ROLES && ! in_array($scope, $definition['roles'], true)) {
                $matrix[$key] = false;

                continue;
            }

            $matrix[$key] = $this->rowValue($rows, $key, $scope, (bool) $definition['default']);
        }

        foreach ($definitions as $key => $definition) {
            if ($definition['parent'] === null) {
                continue;
            }

            if ($scope !== SchoolFeatureAccess::ALL_ROLES && ! in_array($scope, $definition['roles'], true)) {
                $matrix[$key] = false;

                continue;
            }

            $own = $this->rowValue($rows, $key, $scope, (bool) $definition['default']);

            $matrix[$key] = ($matrix[$definition['parent']] ?? false) && $own;
        }

        return $matrix;
    }

    /**
     * Role-scoped row lookup with fallback to the '*' (base) row.
     */
    private function rowValue(array $rows, string $key, string $scope, bool $default): bool
    {
        $scopedKey = $key.'|'.$scope;

        if (array_key_exists($scopedKey, $rows)) {
            return (bool) $rows[$scopedKey];
        }

        if ($scope !== SchoolFeatureAccess::ALL_ROLES) {
            $baseKey = $key.'|'.SchoolFeatureAccess::ALL_ROLES;

            if (array_key_exists($baseKey, $rows)) {
                return (bool) $rows[$baseKey];
            }
        }

        return $default;
    }

    /**
     * Resolve the school the current request belongs to.
     */
    public function resolveSchoolId(Request $request, ?UserAccount $user): ?int
    {
        $fromRoute = $request->route('schoolId') ?? $request->route('school_partner_id');

        if ($fromRoute !== null && $fromRoute !== '') {
            return (int) $fromRoute;
        }

        if (! $user) {
            return null;
        }

        $studentSchool = $user->StudentProfile?->school_partner_id;

        if ($studentSchool !== null) {
            return (int) $studentSchool;
        }

        $parentSchool = $user->ParentProfile?->school_partner_id;

        if ($parentSchool !== null) {
            return (int) $parentSchool;
        }

        $staffSchool = $user->SchoolStaffProfile?->school_partner_id;

        if ($staffSchool !== null) {
            return (int) $staffSchool;
        }

        $teacherMapel = TeacherMapel::query()
            ->where('user_id', $user->id)
            ->whereNotNull('school_class_id')
            ->orderBy('id')
            ->with('SchoolClass')
            ->first();

        $teacherSchool = $teacherMapel?->SchoolClass?->school_partner_id;

        if ($teacherSchool !== null) {
            return (int) $teacherSchool;
        }

        return null;
    }

    /**
     * Global (site-wide) admins and staff who manage schools centrally.
     */
    public function isGlobalAdmin(?UserAccount $user): bool
    {
        if (! $user) {
            return false;
        }

        return in_array(
            strtolower(trim((string) $user->role)),
            ['administrator', 'admin', 'superadmin', 'super admin', 'finance', 'office'],
            true
        );
    }

    /**
     * Whether the feature (module or sub-feature) is enabled for the current user.
     */
    public function enabledForCurrentUser(string $key): bool
    {
        if ($this->isGlobalAdmin(Auth::user())) {
            return true;
        }

        $definition = $this->definitions()[$key] ?? null;

        if ($definition === null) {
            return (bool) config('school-features.default', true);
        }

        $matrix = request()->attributes->get('school_feature_matrix');

        if ($matrix !== null) {
            return (bool) ($matrix[$key] ?? false);
        }

        $role = $this->canonicalRole(Auth::user()?->role);

        return (bool) $definition['default']
            && in_array($role, (array) $definition['roles'], true);
    }
}
