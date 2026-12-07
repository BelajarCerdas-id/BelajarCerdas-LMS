<?php

namespace App\Services\SchoolFeature;

use App\Models\SchoolFeatureAccess;
use App\Models\TeacherMapel;
use App\Models\UserAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Per-school feature access control (module + sub-feature granularity).
 *
 * Everything here is request-scoped on purpose: Octane keeps workers alive, so
 * no static or singleton memoization of per-school/feature data is allowed.
 */
class SchoolFeatureService
{
    /**
     * Flattened catalog of modules and sub-features.
     *
     * key => [
     *     'key' => string,
     *     'parent' => ?string (null for modules),
     *     'label' => string,
     *     'group' => string,
     *     'description' => string,
     *     'default' => bool,
     *     'route_prefixes' => array,
     *     'path_prefixes' => array,
     * ]
     */
    public function definitions(): array
    {
        $fallback = (bool) config('school-features.default', true);
        $definitions = [];

        foreach ((array) config('school-features.features', []) as $key => $feature) {
            $moduleDefault = (bool) ($feature['default'] ?? $fallback);

            $definitions[$key] = [
                'key' => $key,
                'parent' => null,
                'label' => $feature['label'] ?? $key,
                'group' => $feature['group'] ?? 'lainnya',
                'description' => $feature['description'] ?? '',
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
     * Effective feature matrix for a school: every module and sub key.
     *
     * module = row(module) ?? module.default
     * sub    = module && (row(sub) ?? sub.default ?? module.default)
     * A disabled module always forces its children off.
     */
    public function matrixFor(?int $schoolId): array
    {
        $schoolId = (int) $schoolId;
        $rows = [];

        if ($schoolId > 0) {
            $rows = SchoolFeatureAccess::query()
                ->where('school_partner_id', $schoolId)
                ->pluck('enabled', 'feature_key')
                ->all();
        }

        return $this->matrixFromRows($rows);
    }

    /**
     * Build the effective matrix from raw feature rows (key => enabled).
     */
    public function matrixFromRows(array $rows): array
    {
        $definitions = $this->definitions();
        $matrix = [];

        foreach ($definitions as $key => $definition) {
            if ($definition['parent'] !== null) {
                continue;
            }

            $matrix[$key] = array_key_exists($key, $rows)
                ? (bool) $rows[$key]
                : (bool) $definition['default'];
        }

        foreach ($definitions as $key => $definition) {
            if ($definition['parent'] === null) {
                continue;
            }

            $own = array_key_exists($key, $rows)
                ? (bool) $rows[$key]
                : (bool) $definition['default'];

            $matrix[$key] = ($matrix[$definition['parent']] ?? false) && $own;
        }

        return $matrix;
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

        $definitions = $this->definitions();

        $fallback = (bool) ($definitions[$key]['default'] ?? config('school-features.default', true));

        $matrix = request()->attributes->get('school_feature_matrix');

        if ($matrix === null) {
            return $fallback;
        }

        return (bool) ($matrix[$key] ?? $fallback);
    }
}
