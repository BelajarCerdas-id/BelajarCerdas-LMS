<?php

namespace App\Http\Controllers\Administrator;

use App\Http\Controllers\Controller;
use App\Models\SchoolFeatureAccess;
use App\Models\SchoolPartner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SchoolFeatureAccessController extends Controller
{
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
            ->withCount(['SchoolFeatureAccess as enabled_count' => fn ($q) => $q->where('enabled', true)])
            ->orderBy('nama_sekolah')
            ->paginate(10);

        $totalCount = count((array) config('school-features.features', []));

        return response()->json([
            'data' => collect($paginator->items())->map(fn (SchoolPartner $school) => [
                'id' => $school->id,
                'nama_sekolah' => $school->nama_sekolah,
                'npsn' => $school->npsn,
                'jenjang_sekolah' => $school->jenjang_sekolah,
                'enabled_count' => (int) $school->enabled_count,
                'total_count' => $totalCount,
            ])->values()->all(),
            'links' => (string) $paginator->links(),
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'last_page' => $paginator->lastPage(),
        ]);
    }

    public function show($role, $schoolId)
    {
        $this->authorizeSiteAdmin();

        $school = SchoolPartner::findOrFail($schoolId);

        $rows = SchoolFeatureAccess::query()
            ->where('school_partner_id', $school->id)
            ->get()
            ->keyBy('feature_key');

        $default = (bool) config('school-features.default', true);

        $features = [];

        foreach ((array) config('school-features.features', []) as $key => $feature) {
            $row = $rows->get($key);
            $featureDefault = (bool) ($feature['default'] ?? $default);

            $features[] = [
                'key' => $key,
                'label' => $feature['label'] ?? $key,
                'description' => $feature['description'] ?? '',
                'group' => $feature['group'] ?? 'lainnya',
                'default' => $featureDefault,
                'enabled' => $row ? (bool) $row->enabled : $featureDefault,
                'is_override' => $row !== null,
            ];
        }

        return response()->json([
            'school' => [
                'id' => $school->id,
                'nama_sekolah' => $school->nama_sekolah,
                'npsn' => $school->npsn,
            ],
            'groups' => config('school-features.groups'),
            'features' => $features,
        ]);
    }

    public function update(Request $request, $role, $schoolId)
    {
        $this->authorizeSiteAdmin();

        $school = SchoolPartner::findOrFail($schoolId);

        $data = $request->validate([
            'features' => 'required|array',
        ]);

        $known = (array) config('school-features.features', []);

        foreach ($data['features'] as $key => $value) {
            if (! array_key_exists($key, $known)) {
                continue;
            }

            SchoolFeatureAccess::updateOrCreate(
                [
                    'school_partner_id' => $school->id,
                    'feature_key' => $key,
                ],
                [
                    'enabled' => (bool) $value,
                    'updated_by' => Auth::id(),
                ]
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Akses fitur sekolah berhasil diperbarui.',
        ]);
    }
}
