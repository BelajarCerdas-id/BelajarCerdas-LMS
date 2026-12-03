<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthMiddleware;
use App\Models\UserAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class FocusProbeTest extends TestCase
{
    use RefreshDatabase;

    private string $logPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logPath = storage_path('logs/focus-probe.log');
        File::delete($this->logPath);
    }

    protected function tearDown(): void
    {
        File::delete($this->logPath);

        parent::tearDown();
    }

    private function user(): UserAccount
    {
        return UserAccount::create([
            'email' => 'focus-probe@test.id',
            'password' => 'secret',
            'no_hp' => '0811111119',
            'role' => 'Siswa',
        ]);
    }

    public function test_authenticated_user_can_submit_batched_events(): void
    {
        $user = $this->user();

        $response = $this->actingAs($user)->post('/focus-probe', [
            'session' => 'probe-abc123',
            'events' => [
                ['t' => 1, 'type' => 'focus'],
                ['t' => 2, 'type' => 'blur'],
            ],
        ]);

        $response->assertNoContent();

        $this->assertFileExists($this->logPath);
        $contents = File::get($this->logPath);

        $this->assertStringContainsString('probe-abc123', $contents);
        $this->assertStringContainsString('"user_id":'.$user->id, $contents);
        $this->assertStringContainsString('"type":"blur"', $contents);
    }

    public function test_beacon_form_body_accepts_json_string_events(): void
    {
        $user = $this->user();

        $response = $this->actingAs($user)->post('/focus-probe', [
            '_token' => csrf_token(),
            'session' => 'probe-beacon',
            'events' => json_encode([
                ['t' => 5, 'type' => 'hidden'],
                ['t' => 6, 'type' => 'pagehide'],
            ]),
        ]);

        $response->assertNoContent();

        $contents = File::get($this->logPath);
        $this->assertStringContainsString('probe-beacon', $contents);
        $this->assertStringContainsString('"type":"pagehide"', $contents);
    }

    public function test_guest_is_rejected(): void
    {
        // Route middleware redirects guests home; the controller guard returns 403
        // when the middleware is bypassed.
        $this->post('/focus-probe', [
            'session' => 'probe-guest',
            'events' => [['t' => 1, 'type' => 'focus']],
        ])->assertRedirect('/');

        $this->withoutMiddleware(AuthMiddleware::class)
            ->postJson('/focus-probe', [
                'session' => 'probe-guest',
                'events' => [['t' => 1, 'type' => 'focus']],
            ])
            ->assertForbidden();

        $this->assertFileDoesNotExist($this->logPath);
    }
}
