<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckSchoolContract;
use App\Http\Middleware\EnsureSchoolFeatureAccess;
use App\Models\SchoolFeatureAccess;
use App\Models\SchoolPartner;
use App\Models\StudentProfile;
use App\Models\UserAccount;
use App\Services\SchoolFeature\SchoolFeatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SchoolFeatureAccessTest extends TestCase
{
    use RefreshDatabase;

    private int $counter = 0;

    private function makeUser(string $role): UserAccount
    {
        $this->counter++;

        return UserAccount::create([
            'email' => "feature-test-{$this->counter}@test.id",
            'password' => 'x',
            'no_hp' => '08120000'.$this->counter,
            'role' => $role,
        ]);
    }

    private function makeSchool(string $nama = 'SMA Fitur Test'): SchoolPartner
    {
        $headmaster = $this->makeUser('Kepala Sekolah');

        return SchoolPartner::create([
            'nama_sekolah' => $nama,
            'npsn' => '9999000'.$this->counter,
            'kepsek_id' => $headmaster->id,
            'jenjang_sekolah' => 'SMA',
        ]);
    }

    private function makeStudent(SchoolPartner $school): UserAccount
    {
        $student = $this->makeUser('Siswa');

        StudentProfile::create([
            'user_id' => $student->id,
            'nama_lengkap' => 'Siswa Fitur',
            'personal_email' => $student->email,
            'enrollment_type' => 'B2B',
            'school_partner_id' => $school->id,
        ]);

        return $student;
    }

    private function tempRoute(string $uri, ?string $name = null): void
    {
        $route = Route::middleware(['web', EnsureSchoolFeatureAccess::class])->get($uri, fn () => 'ok');

        if ($name !== null) {
            $route->name($name);
        }
    }

    private function setFeature(SchoolPartner $school, string $key, bool $enabled): void
    {
        SchoolFeatureAccess::create([
            'school_partner_id' => $school->id,
            'feature_key' => $key,
            'enabled' => $enabled,
            'updated_by' => null,
        ]);
    }

    public function test_default_is_enabled_without_row(): void
    {
        $school = $this->makeSchool();

        $matrix = app(SchoolFeatureService::class)->matrixFor($school->id);

        $this->assertTrue($matrix['library']);
        $this->assertTrue($matrix['library.books']);
        $this->assertTrue($matrix['library.videos']);
        $this->assertSame(0, SchoolFeatureAccess::count());
    }

    public function test_parent_off_forces_child_off_even_with_child_row_on(): void
    {
        $school = $this->makeSchool();

        $this->setFeature($school, 'library', false);
        $this->setFeature($school, 'library.videos', true);

        $matrix = app(SchoolFeatureService::class)->matrixFor($school->id);

        $this->assertFalse($matrix['library']);
        $this->assertFalse($matrix['library.videos']);
    }

    public function test_child_row_off_with_parent_default_on(): void
    {
        $school = $this->makeSchool();

        $this->setFeature($school, 'library.videos', false);

        $matrix = app(SchoolFeatureService::class)->matrixFor($school->id);

        $this->assertTrue($matrix['library']);
        $this->assertFalse($matrix['library.videos']);
        $this->assertTrue($matrix['library.books']);
    }

    public function test_disabled_feature_blocks_route(): void
    {
        $school = $this->makeSchool();
        $student = $this->makeStudent($school);

        $this->tempRoute('/__test/feature/{schoolId}', 'student.library.index');

        $this->setFeature($school, 'library', false);
        Auth::login($student);

        $this->get("/__test/feature/{$school->id}")->assertForbidden();

        SchoolFeatureAccess::where('school_partner_id', $school->id)
            ->where('feature_key', 'library')
            ->update(['enabled' => true]);

        $this->get("/__test/feature/{$school->id}")->assertOk();
    }

    public function test_global_admin_bypasses_disabled_feature(): void
    {
        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $this->tempRoute('/__test/admin-feature/{schoolId}', 'student.library.index');
        $this->setFeature($school, 'library', false);

        Auth::login($admin);

        $this->get("/__test/admin-feature/{$school->id}")->assertOk();
    }

    public function test_unmapped_route_is_allowed(): void
    {
        $school = $this->makeSchool();
        $student = $this->makeStudent($school);

        $this->tempRoute('/__test/unmapped', 'lms.student.dashboard');

        Auth::login($student);

        $this->get('/__test/unmapped')->assertOk();
    }

    public function test_school_resolved_from_student_profile(): void
    {
        $school = $this->makeSchool();
        $student = $this->makeStudent($school);

        $this->tempRoute('/__test/no-school-param', 'student.library.index');
        $this->setFeature($school, 'library', false);

        Auth::login($student);

        $this->get('/__test/no-school-param')->assertForbidden();
    }

    public function test_sub_feature_disabled_blocks_route(): void
    {
        $school = $this->makeSchool();
        $student = $this->makeStudent($school);

        $this->tempRoute('/__test/sub-feature/{schoolId}', 'student.library.video.index');

        $this->setFeature($school, 'library.videos', false);
        Auth::login($student);

        $this->get("/__test/sub-feature/{$school->id}")->assertForbidden();

        SchoolFeatureAccess::where('school_partner_id', $school->id)
            ->where('feature_key', 'library.videos')
            ->update(['enabled' => true]);

        $this->get("/__test/sub-feature/{$school->id}")->assertOk();
    }

    public function test_parent_off_blocks_sub_route_even_with_child_row_on(): void
    {
        $school = $this->makeSchool();
        $student = $this->makeStudent($school);

        $this->tempRoute('/__test/sub-parent-off/{schoolId}', 'student.library.video.index');

        $this->setFeature($school, 'library', false);
        $this->setFeature($school, 'library.videos', true);

        Auth::login($student);

        $this->get("/__test/sub-parent-off/{$school->id}")->assertForbidden();
    }

    public function test_parent_and_child_on_allows_sub_route(): void
    {
        $school = $this->makeSchool();
        $student = $this->makeStudent($school);

        $this->tempRoute('/__test/sub-parent-on/{schoolId}', 'student.library.video.index');

        $this->setFeature($school, 'library', true);
        $this->setFeature($school, 'library.videos', true);

        Auth::login($student);

        $this->get("/__test/sub-parent-on/{$school->id}")->assertOk();
    }

    public function test_console_forbidden_for_school_admin(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $schoolAdmin = $this->makeUser('Admin Sekolah');

        $this->actingAs($schoolAdmin)
            ->get(route('lms.officeManagement.schoolFeatureAccess.view', ['role' => 'Admin Sekolah']))
            ->assertForbidden();
    }

    public function test_update_upserts_rows(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $response = $this->actingAs($admin)->put(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['features' => ['library' => false, 'tka_tryout' => true, 'unknown_feature' => false]]
        );

        $response->assertOk()->assertJson(['status' => 'success']);

        $this->assertFalse(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library')
                ->value('enabled')
        );

        // Disabling the module cascades to every sub row.
        foreach (['library.books', 'library.lks', 'library.ppt', 'library.videos'] as $subKey) {
            $this->assertFalse(
                (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                    ->where('feature_key', $subKey)
                    ->value('enabled'),
                "Sub-feature [{$subKey}] was not cascaded off."
            );
        }

        $this->assertTrue(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'tka_tryout')
                ->value('enabled')
        );

        $this->assertNull(
            SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'unknown_feature')
                ->first()
        );
    }

    public function test_update_accepts_sub_feature_key(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $this->actingAs($admin)->put(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['features' => ['library.videos' => false]]
        )->assertOk()->assertJson(['status' => 'success']);

        $this->assertFalse(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library.videos')
                ->value('enabled')
        );

        // The module row is untouched by a sub-feature write.
        $this->assertNull(
            SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library')
                ->first()
        );
    }

    public function test_update_parent_false_cascades_child_row_false(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $this->setFeature($school, 'library.videos', true);

        $this->actingAs($admin)->put(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['features' => ['library' => false]]
        )->assertOk();

        $this->assertFalse(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library.videos')
                ->value('enabled')
        );
        $this->assertFalse(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library')
                ->value('enabled')
        );
    }

    public function test_show_returns_modules_with_nested_sub_features(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $this->setFeature($school, 'library.videos', false);

        $response = $this->actingAs($admin)->get(
            route('lms.officeManagement.schoolFeatureAccess.show', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ])
        );

        $response->assertOk()->assertJsonStructure([
            'school' => ['id', 'nama_sekolah', 'npsn'],
            'groups',
            'modules' => [[
                'key', 'label', 'description', 'group', 'default', 'enabled',
                'is_override', 'parent_enabled',
                'sub_features' => [[
                    'key', 'label', 'description', 'default', 'enabled',
                    'is_override', 'parent_enabled',
                ]],
            ]],
            'features',
        ])->assertJsonCount(16, 'modules');

        $modules = collect($response->json('modules'));
        $library = $modules->firstWhere('key', 'library');

        $this->assertSame('pembelajaran', $library['group']);
        $this->assertTrue($library['enabled']);
        $this->assertFalse($library['is_override']);

        $videos = collect($library['sub_features'])->firstWhere('key', 'library.videos');

        $this->assertFalse($videos['enabled']);
        $this->assertTrue($videos['is_override']);
        $this->assertTrue($videos['parent_enabled']);

        $books = collect($library['sub_features'])->firstWhere('key', 'library.books');

        $this->assertTrue($books['enabled']);
        $this->assertFalse($books['is_override']);
    }
}
