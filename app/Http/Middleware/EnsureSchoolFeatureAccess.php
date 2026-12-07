<?php

namespace App\Http\Middleware;

use App\Services\SchoolFeature\SchoolFeatureService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureSchoolFeatureAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (! $user) {
            return $next($request);
        }

        $service = app(SchoolFeatureService::class);

        if ($service->isGlobalAdmin($user)) {
            return $next($request);
        }

        $schoolId = $service->resolveSchoolId($request, $user);

        if ($schoolId === null || $schoolId === 0) {
            return $next($request);
        }

        $role = $service->canonicalRole($user->role);
        $matrix = $service->matrixFor($schoolId, $role);

        // Set even for unmapped routes: the sidebar helper reads these attributes.
        $request->attributes->set('school_feature_matrix', $matrix);
        $request->attributes->set('school_feature_role', $role);

        $key = $service->keyForNameAndPath($request->route()?->getName(), $request->path());

        if ($key === null) {
            return $next($request);
        }

        if (empty($matrix[$key])) {
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Fitur ini tidak diaktifkan untuk sekolah Anda.',
                ], 403);
            }

            abort(403, 'Fitur ini tidak diaktifkan untuk sekolah Anda.');
        }

        return $next($request);
    }
}
