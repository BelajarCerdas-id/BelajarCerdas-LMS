<?php

namespace App\Services\SchoolFeature;

use App\Models\SchoolFeatureAccess;
use App\Models\TeacherMapel;
use App\Models\UserAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Per-school feature access control.
 *
 * Everything here is request-scoped on purpose: Octane keeps workers alive, so
 * no static or singleton memoization of per-school/feature data is allowed.
 */
class SchoolFeatureService
{
    /**
     * Resolve a feature key from the route name and path.
     *
     * Admin tooling is checked first so an admin-only tool can never be claimed
     * by a school-facing feature that happens to share a prefix.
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

        $features = (array) config('school-features.features', []);

        if ($routeName !== null && $routeName !== '') {
            $match = $this->longestMatch($features, 'route_prefixes', $routeName);

            if ($match !== null) {
                return $match;
            }
        }

        return $this->longestMatch($features, 'path_prefixes', $path);
    }

    /**
     * Longest-prefix match: the most specific feature wins.
     */
    private function longestMatch(array $features, string $prefixKey, string $value): ?string
    {
        $bestKey = null;
        $bestLength = -1;

        foreach ($features as $key => $feature) {
            foreach ((array) ($feature[$prefixKey] ?? []) as $prefix) {
                if ($prefix === '' || ! str_starts_with($value, $prefix)) {
                    continue;
                }

                $length = strlen($prefix);

                if ($length > $bestLength) {
                    $bestLength = $length;
                    $bestKey = $key;
                }
            }
        }

        return $bestKey;
    }

    /**
     * Feature matrix for a school: feature_key => enabled.
     *
     * Defaults come from config, then explicit school rows override them.
     */
    public function matrixFor(?int $schoolId): array
    {
        $fallback = (bool) config('school-features.default', true);
        $features = (array) config('school-features.features', []);

        $matrix = [];

        foreach ($features as $key => $feature) {
            $matrix[$key] = (bool) ($feature['default'] ?? $fallback);
        }

        $schoolId = (int) $schoolId;

        if ($schoolId <= 0) {
            return $matrix;
        }

        $rows = SchoolFeatureAccess::query()
            ->where('school_partner_id', $schoolId)
            ->pluck('enabled', 'feature_key');

        foreach ($rows as $featureKey => $enabled) {
            $matrix[$featureKey] = (bool) $enabled;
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
     * Whether the feature is enabled for the user of the current request.
     */
    public function enabledForCurrentUser(string $key): bool
    {
        if ($this->isGlobalAdmin(Auth::user())) {
            return true;
        }

        $fallback = (bool) (config("school-features.features.{$key}.default") ?? config('school-features.default', true));

        $matrix = request()->attributes->get('school_feature_matrix');

        if ($matrix === null) {
            return $fallback;
        }

        return (bool) ($matrix[$key] ?? $fallback);
    }
}
