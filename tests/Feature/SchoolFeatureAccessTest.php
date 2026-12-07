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

    private function setFeature(SchoolPartner $school, string $key, bool $enabled, string $role = SchoolFeatureAccess::ALL_ROLES): void
    {
        SchoolFeatureAccess::create([
            'school_partner_id' => $school->id,
            'feature_key' => $key,
            'role' => $role,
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

    public function test_role_row_overrides_base_row(): void
    {
        $school = $this->makeSchool();

        $this->setFeature($school, 'library', false);
        $this->setFeature($school, 'library', true, 'guru');

        $service = app(SchoolFeatureService::class);

        $this->assertFalse($service->matrixFor($school->id)['library']);
        $this->assertTrue($service->matrixFor($school->id, 'guru')['library']);
        $this->assertFalse($service->matrixFor($school->id, 'siswa')['library']);
    }

    public function test_role_row_can_disable_a_base_enabled_feature(): void
    {
        $school = $this->makeSchool();

        $this->setFeature($school, 'library', false, 'siswa');

        $matrix = app(SchoolFeatureService::class)->matrixFor($school->id, 'siswa');

        $this->assertFalse($matrix['library']);
        $this->assertFalse($matrix['library.books']);
    }

    public function test_feature_outside_role_scope_is_false(): void
    {
        $school = $this->makeSchool();

        // proctor is only for guru/admin_sekolah/kepala_sekolah/wakil_kepala_sekolah.
        $matrix = app(SchoolFeatureService::class)->matrixFor($school->id, 'siswa');

        $this->assertFalse($matrix['proctor']);
        $this->assertFalse($matrix['proctor.dashboard']);
        $this->assertTrue($matrix['library']);
    }

    public function test_unknown_role_falls_back_to_base_scope(): void
    {
        $school = $this->makeSchool();
        $service = app(SchoolFeatureService::class);

        $this->assertSame($service->matrixFor($school->id), $service->matrixFor($school->id, 'wakil_kurikulum'));
        $this->assertTrue($service->matrixFor($school->id, 'wakil_kurikulum')['library']);

        $this->setFeature($school, 'library', false);

        $this->assertFalse($service->matrixFor($school->id, 'wakil_kurikulum')['library']);

        SchoolFeatureAccess::where('school_partner_id', $school->id)
            ->where('feature_key', 'library')
            ->update(['enabled' => true]);

        $this->assertTrue($service->matrixFor($school->id, 'wakil_kurikulum')['library']);
    }

    public function test_known_role_outside_feature_roles_is_false(): void
    {
        $school = $this->makeSchool();

        // yayasan is a known role but library is scoped to siswa/guru.
        $this->assertFalse(app(SchoolFeatureService::class)->matrixFor($school->id, 'yayasan')['library']);
    }

    public function test_sub_feature_follows_parent_and_own_role_rows(): void
    {
        $school = $this->makeSchool();

        $this->setFeature($school, 'library', true, 'guru');
        $this->setFeature($school, 'library.videos', false, 'guru');

        $guru = app(SchoolFeatureService::class)->matrixFor($school->id, 'guru');

        $this->assertTrue($guru['library']);
        $this->assertFalse($guru['library.videos']);
        $this->assertTrue($guru['library.books']);
    }

    public function test_role_scoped_matrix_blocks_guru_but_not_siswa(): void
    {
        $school = $this->makeSchool();
        $guru = $this->makeUser('Guru');
        $siswa = $this->makeUser('Siswa');

        $this->tempRoute('/__test/role/{schoolId}', 'student.library.index');

        $this->setFeature($school, 'library', false, 'guru');
        $this->setFeature($school, 'library', true, 'siswa');

        $this->actingAs($guru)
            ->get("/__test/role/{$school->id}")
            ->assertForbidden();

        $this->actingAs($siswa)
            ->get("/__test/role/{$school->id}")
            ->assertOk();
    }

    public function test_migration_defaults_existing_rows_to_all_roles_scope(): void
    {
        $school = $this->makeSchool();

        $row = SchoolFeatureAccess::create([
            'school_partner_id' => $school->id,
            'feature_key' => 'library',
            'enabled' => true,
            'updated_by' => null,
        ]);

        $this->assertSame(SchoolFeatureAccess::ALL_ROLES, $row->fresh()->role);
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
            ['role' => SchoolFeatureAccess::ALL_ROLES, 'features' => ['library' => false, 'tka_tryout' => true, 'unknown_feature' => false]]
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
            ['role' => SchoolFeatureAccess::ALL_ROLES, 'features' => ['library.videos' => false]]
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
            ['role' => SchoolFeatureAccess::ALL_ROLES, 'features' => ['library' => false]]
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
            ]).'?role=*'
        );

        $response->assertOk()->assertJsonStructure([
            'school' => ['id', 'nama_sekolah', 'npsn'],
            'selected_role',
            'roles',
            'groups',
            'modules' => [[
                'key', 'label', 'description', 'group', 'roles', 'default', 'enabled',
                'is_override', 'parent_enabled',
                'sub_features' => [[
                    'key', 'label', 'description', 'roles', 'default', 'enabled',
                    'is_override', 'parent_enabled',
                ]],
            ]],
            'features',
        ])->assertJsonCount(16, 'modules')
            ->assertJsonPath('selected_role', '*');

        $this->assertSame('Semua Peran', $response->json('roles')['*']);

        $modules = collect($response->json('modules'));
        $library = $modules->firstWhere('key', 'library');

        $this->assertSame('pembelajaran', $library['group']);
        $this->assertSame(['siswa', 'guru'], $library['roles']);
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

    public function test_show_returns_states_for_every_scope_without_filtering_modules(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $this->setFeature($school, 'library', false, 'siswa');

        $response = $this->actingAs($admin)->get(
            route('lms.officeManagement.schoolFeatureAccess.show', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]).'?role=siswa'
        );

        $response->assertOk()
            ->assertJsonPath('selected_role', 'siswa')
            ->assertJsonCount(16, 'modules')
            ->assertJsonCount(9, 'states')
            ->assertJsonCount(9, 'overrides')
            ->assertJsonPath('states.siswa.library', false)
            ->assertJsonPath('states.guru.library', true);

        $this->assertTrue($response->json('states')['*']['library']);

        $modules = collect($response->json('modules'))->keyBy('key');

        // Full catalog is returned regardless of the selected role.
        $this->assertTrue($modules->has('proctor'));
        $this->assertTrue($modules->has('academic_management'));

        // Legacy selected-scope fields still reflect ?role=siswa.
        $this->assertFalse($modules['library']['enabled']);
        $this->assertTrue($modules['library']['is_override']);

        $this->assertSame(['library'], $response->json('overrides')['siswa']);
        $this->assertSame([], $response->json('overrides')['guru']);
        $this->assertSame([], $response->json('overrides')['*']);
    }

    public function test_update_writes_role_scope_and_cascades_only_that_role(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $this->setFeature($school, 'library', true, 'siswa');

        $this->actingAs($admin)->put(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['role' => 'guru', 'features' => ['library' => false]]
        )->assertOk()->assertJson(['status' => 'success']);

        $this->assertFalse(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library')
                ->where('role', 'guru')
                ->value('enabled')
        );

        // Cascade stays inside the guru scope.
        $this->assertFalse(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library.videos')
                ->where('role', 'guru')
                ->value('enabled')
        );

        // The siswa scope is untouched.
        $this->assertTrue(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library')
                ->where('role', 'siswa')
                ->value('enabled')
        );

        $this->assertNull(
            SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library.videos')
                ->where('role', 'siswa')
                ->first()
        );
    }

    public function test_update_rejects_unknown_role(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $this->actingAs($admin)->putJson(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['role' => 'not_a_role', 'features' => ['library' => false]]
        )->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->assertSame(0, SchoolFeatureAccess::count());
    }

    public function test_update_accepts_multiple_role_changes_in_one_request(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $this->setFeature($school, 'library', true, 'wakil_kepala_sekolah');
        $this->setFeature($school, 'library', true, 'yayasan');

        $response = $this->actingAs($admin)->putJson(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['changes' => [
                ['feature_key' => 'library', 'role' => 'guru', 'enabled' => false],
                ['feature_key' => 'library', 'role' => 'siswa', 'enabled' => true],
            ]]
        );

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('count', 6);

        $applied = collect($response->json('applied'))->keyBy(fn (array $item) => $item['feature_key'].'|'.$item['role']);

        $this->assertCount(6, $applied);
        $this->assertFalse($applied['library|guru']['enabled']);
        $this->assertTrue($applied['library|siswa']['enabled']);
        $this->assertFalse($applied['library.books|guru']['enabled']);
        $this->assertFalse($applied->has('library.books|siswa'), 'Cascade must stay inside the guru scope.');

        // Untouched scopes keep their rows.
        $this->assertTrue(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library')
                ->where('role', 'wakil_kepala_sekolah')
                ->value('enabled')
        );
        $this->assertTrue(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library')
                ->where('role', 'yayasan')
                ->value('enabled')
        );
    }

    public function test_update_star_scope_targets_only_feature_roles(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $response = $this->actingAs($admin)->putJson(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['changes' => [
                ['feature_key' => 'library', 'role' => '*', 'enabled' => false],
            ]]
        );

        // library applies to siswa/guru, so 3 module scopes + 4 children x 3.
        $response->assertOk()->assertJsonPath('count', 15);

        $applied = collect($response->json('applied'));

        $this->assertSame(
            ['*', 'guru', 'siswa'],
            $applied->where('feature_key', 'library')->pluck('role')->sort()->values()->all()
        );
        $this->assertSame(
            [],
            $applied->where('feature_key', 'library')->whereIn('role', ['yayasan', 'orang_tua', 'kepala_sekolah'])->values()->all()
        );

        $moduleRows = SchoolFeatureAccess::where('school_partner_id', $school->id)
            ->where('feature_key', 'library')
            ->get();

        $this->assertSame(['*', 'guru', 'siswa'], $moduleRows->pluck('role')->sort()->values()->all());
        $this->assertSame([], $moduleRows->where('enabled', true)->pluck('role')->values()->all());

        $this->assertSame(
            0,
            SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library')
                ->whereIn('role', ['yayasan', 'orang_tua', 'kepala_sekolah'])
                ->count()
        );
    }

    public function test_update_module_off_skips_children_already_false(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        foreach (['library.books', 'library.lks', 'library.ppt', 'library.videos'] as $subKey) {
            $this->setFeature($school, $subKey, false, 'guru');
        }

        $response = $this->actingAs($admin)->putJson(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['changes' => [
                ['feature_key' => 'library', 'role' => 'guru', 'enabled' => false],
            ]]
        );

        $response->assertOk()->assertJsonPath('count', 1);

        $applied = collect($response->json('applied'));

        $this->assertCount(1, $applied);
        $this->assertSame('library', $applied[0]['feature_key']);
        $this->assertTrue($applied[0]['from']);
        $this->assertFalse($applied[0]['enabled']);
    }

    public function test_update_module_off_cascades_only_children_previously_on(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        foreach (['library.books', 'library.lks', 'library.ppt'] as $subKey) {
            $this->setFeature($school, $subKey, false, 'guru');
        }

        $this->setFeature($school, 'library.videos', true, 'guru');

        $response = $this->actingAs($admin)->putJson(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['changes' => [
                ['feature_key' => 'library', 'role' => 'guru', 'enabled' => false],
            ]]
        );

        $response->assertOk()->assertJsonPath('count', 2);

        $applied = collect($response->json('applied'))->keyBy(fn (array $item) => $item['feature_key'].'|'.$item['role']);

        $this->assertCount(2, $applied);
        $this->assertTrue($applied->has('library|guru'));
        $this->assertTrue($applied->has('library.videos|guru'));
        $this->assertFalse($applied->has('library.books|guru'));

        $this->assertTrue($applied['library.videos|guru']['from']);
        $this->assertFalse($applied['library.videos|guru']['enabled']);
    }

    public function test_update_cascade_appears_in_applied_and_stays_in_scope(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $response = $this->actingAs($admin)->putJson(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['changes' => [
                ['feature_key' => 'library', 'role' => 'guru', 'enabled' => false],
                ['feature_key' => 'library.videos', 'role' => 'siswa', 'enabled' => true],
            ]]
        );

        $response->assertOk()->assertJsonPath('count', 6);

        $applied = collect($response->json('applied'))->keyBy(fn (array $item) => $item['feature_key'].'|'.$item['role']);

        $this->assertTrue($applied->has('library.books|guru'));
        $this->assertFalse($applied['library.videos|guru']['enabled']);
        $this->assertTrue($applied['library.videos|siswa']['enabled']);

        $this->assertTrue(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library.videos')
                ->where('role', 'siswa')
                ->value('enabled')
        );
        $this->assertNull(
            SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library')
                ->where('role', 'siswa')
                ->first()
        );
    }

    public function test_update_skips_unknown_feature_keys(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $this->actingAs($admin)->putJson(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['changes' => [
                ['feature_key' => 'not_a_feature', 'role' => 'guru', 'enabled' => false],
                ['feature_key' => 'library', 'role' => 'guru', 'enabled' => true],
            ]]
        )->assertOk()->assertJsonPath('count', 1);

        $this->assertNull(
            SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'not_a_feature')
                ->first()
        );
        $this->assertTrue(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library')
                ->where('role', 'guru')
                ->value('enabled')
        );
    }

    public function test_update_rejects_invalid_role_in_changes(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $this->actingAs($admin)->putJson(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['changes' => [
                ['feature_key' => 'library', 'role' => 'not_a_role', 'enabled' => false],
            ]]
        )->assertUnprocessable()->assertJsonValidationErrors('changes.0.role');

        $this->assertSame(0, SchoolFeatureAccess::count());
    }

    public function test_applied_entries_include_from_and_count_matches(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $response = $this->actingAs($admin)->putJson(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['changes' => [
                ['feature_key' => 'library', 'role' => 'guru', 'enabled' => false],
            ]]
        );

        $response->assertOk();

        $applied = $response->json('applied');

        $this->assertSame($response->json('count'), count($applied));
        $this->assertCount(5, $applied);

        foreach ($applied as $entry) {
            $this->assertArrayHasKey('from', $entry);
            $this->assertIsBool($entry['from']);
        }
    }

    public function test_update_ignores_explicit_role_outside_feature_roles(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $url = route('lms.officeManagement.schoolFeatureAccess.update', [
            'role' => 'administrator',
            'schoolId' => $school->id,
        ]);

        // yayasan is a known role but library does not apply to it.
        $this->actingAs($admin)->putJson($url, [
            'changes' => [
                ['feature_key' => 'library', 'role' => 'yayasan', 'enabled' => false],
            ],
        ])->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('applied', []);

        $this->assertSame(0, SchoolFeatureAccess::where('school_partner_id', $school->id)->count());

        // The applicable guru change still applies in the same payload shape.
        $this->actingAs($admin)->putJson($url, [
            'changes' => [
                ['feature_key' => 'library', 'role' => 'yayasan', 'enabled' => false],
                ['feature_key' => 'library', 'role' => 'guru', 'enabled' => true],
            ],
        ])->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('applied.0.feature_key', 'library')
            ->assertJsonPath('applied.0.role', 'guru');

        $this->assertSame(
            0,
            SchoolFeatureAccess::where('school_partner_id', $school->id)->where('role', 'yayasan')->count()
        );
        $this->assertTrue(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library')
                ->where('role', 'guru')
                ->value('enabled')
        );
    }

    public function test_legacy_update_payload_still_works(): void
    {
        $this->withoutMiddleware([CheckSchoolContract::class]);

        $school = $this->makeSchool();
        $admin = $this->makeUser('administrator');

        $this->actingAs($admin)->put(
            route('lms.officeManagement.schoolFeatureAccess.update', [
                'role' => 'administrator',
                'schoolId' => $school->id,
            ]),
            ['role' => 'guru', 'features' => ['library' => false]]
        )->assertOk()
            ->assertJsonPath('count', 5)
            ->assertJsonCount(5, 'applied');

        $this->assertFalse(
            (bool) SchoolFeatureAccess::where('school_partner_id', $school->id)
                ->where('feature_key', 'library.videos')
                ->where('role', 'guru')
                ->value('enabled')
        );
    }
}
