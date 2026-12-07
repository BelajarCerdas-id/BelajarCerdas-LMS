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
        $this->assertSame(0, SchoolFeatureAccess::count());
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

        $this->assertSame(2, SchoolFeatureAccess::where('school_partner_id', $school->id)->count());
        $this->assertFalse(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library')
                ->value('enabled')
        );
        $this->assertNull(
            SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'unknown_feature')
                ->first()
        );
    }
}
