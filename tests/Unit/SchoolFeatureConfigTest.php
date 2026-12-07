<?php

namespace Tests\Unit;

use App\Services\SchoolFeature\SchoolFeatureService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SchoolFeatureConfigTest extends TestCase
{
    private function service(): SchoolFeatureService
    {
        return app(SchoolFeatureService::class);
    }

    public function test_admin_prefixes_are_never_mapped_to_school_features(): void
    {
        $adminRoutePrefixes = (array) config('school-features.admin_prefixes', []);
        $adminPathPrefixes = (array) config('school-features.admin_path_prefixes', []);

        foreach ((array) config('school-features.features', []) as $key => $feature) {
            foreach ((array) ($feature['route_prefixes'] ?? []) as $prefix) {
                foreach ($adminRoutePrefixes as $adminPrefix) {
                    $this->assertFalse(
                        str_starts_with($prefix, $adminPrefix),
                        "Feature [{$key}] route prefix [{$prefix}] collides with admin prefix [{$adminPrefix}]."
                    );
                }
            }

            foreach ((array) ($feature['path_prefixes'] ?? []) as $prefix) {
                foreach ($adminPathPrefixes as $adminPrefix) {
                    $this->assertFalse(
                        str_starts_with($prefix, $adminPrefix),
                        "Feature [{$key}] path prefix [{$prefix}] collides with admin path prefix [{$adminPrefix}]."
                    );
                }
            }
        }
    }

    /**
     * @return array<string, array{0: ?string, 1: string}>
     */
    public static function adminToolProvider(): array
    {
        return [
            'admin proctor approvers route' => ['admin.proctorApprovers.view', 'administrator/proctor-approvers'],
            'admin assessment debug route' => ['admin.assessmentDebug.data', 'administrator/assessment-debug/data'],
            'admin sudo route' => ['admin.sudo.start', 'lms/administrator/sudo/5'],
            'office assessment debug route' => ['lms.office.assessmentDebug.view', 'lms/administrator/assessment-debug'],
            'path only proctor approvers' => [null, 'administrator/proctor-approvers'],
            'path only assessment debug cache status' => [null, 'administrator/assessment-debug/cache/status'],
            'bulk upload add users store' => ['bulkUploadAddUsers.store', 'school-subscription/add-users/store'],
            'bulk upload add users validate' => ['bulkUploadAddUsers.validate', 'school-subscription/add-users/validate'],
            'foundation add school submit' => ['lms.addSchoolToFoundation.form.submit', 'lms/administrator/school-foundation/1/manage/school-to-foundation/submit-form'],
        ];
    }

    #[DataProvider('adminToolProvider')]
    public function test_admin_tools_resolve_to_no_feature(?string $routeName, string $path): void
    {
        $this->assertNull($this->service()->keyForNameAndPath($routeName, $path));
    }

    public function test_vice_principal_create_reflection_resolves_to_reflection(): void
    {
        $this->assertSame(
            'reflection',
            $this->service()->keyForNameAndPath(
                'lms.student-vice-principal.create.reflection.view',
                'lms/wakil-kesiswaan/sekolah/1/reflection-management/create'
            )
        );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: ?string}>
     */
    public static function routeResolutionProvider(): array
    {
        return [
            'attendance class list' => ['lms.teacherClassListSubjectAttendance.view', 'lms/guru/attendance', 'attendance'],
            'attendance wins over gradebook class list' => ['lms.teacherClassListSubjectAttendance.view', 'lms/guru/class-list', 'attendance'],
            'gradebook class list view' => ['lms.teacherClassList.view', 'lms/guru/class-list', 'gradebook'],
            'gradebook class list paginate' => ['lms.teacherClassList.paginate', 'lms/guru/class-list/paginate', 'gradebook'],
            'kepsek announcement store' => ['lms.kepsek.pengumuman.store', 'lms/kepsek/pengumuman', 'announcement'],
            'exam entry form stays gated' => ['lms.studentAssessmentExam.form', 'lms/siswa/assessment-exam/form', 'assessment'],
            'exam answer always allowed' => ['lms.studentAssessmentExam.answer', 'lms/siswa/assessment-exam/answer', null],
            'exam end always allowed' => ['lms.studentAssessmentExam.end', 'lms/siswa/assessment-exam/end', null],
            'start timer always allowed' => ['lms.startTimer.test', 'lms/siswa/assessment-exam/start-timer', null],
            'report tab switch always allowed' => ['lms.reportTabSwitch.cheating', 'lms/siswa/assessment-exam/report-tab-switch', null],
            'heartbeat cheating always allowed' => ['lms.heartbeat.cheating', 'lms/siswa/assessment-exam/heartbeat', null],
            'check attempt status cheating always allowed' => ['lms.checkAttemptStatus.cheating', 'lms/siswa/assessment-exam/check-attempt-status', null],
        ];
    }

    #[DataProvider('routeResolutionProvider')]
    public function test_route_resolution(string $routeName, string $path, ?string $expected): void
    {
        $this->assertSame($expected, $this->service()->keyForNameAndPath($routeName, $path));
    }

    public function test_admin_prefix_wins_over_feature_prefix(): void
    {
        config([
            'school-features.admin_prefixes' => ['admin.test.'],
            'school-features.features.test' => [
                'label' => 'T',
                'group' => 'lainnya',
                'default' => true,
                'route_prefixes' => ['admin.test.'],
                'path_prefixes' => [],
                'sub_features' => [],
            ],
        ]);

        $this->assertNull($this->service()->keyForNameAndPath('admin.test.index', 'admin/test'));
    }
}
