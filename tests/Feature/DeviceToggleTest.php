<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Services\MqttService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Focused tests for DeviceController::toggle + MqttService::publish failure-safety.
 *
 * MqttService is mocked on every test: the real EMQX broker is never contacted.
 */
final class DeviceToggleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        // Built with create() on purpose: the scaffolded UserFactory inserts
        // email_verified_at, a column this project's users table does not have.
        $this->user = User::create([
            'name' => 'Toggle Tester',
            'email' => 'toggle-tester@example.com',
            'phone' => '01000000000',
            'address' => 'Cairo',
            'password' => 'password', // hashed by the 'hashed' model cast
            'is_verify' => true,
        ]);

        $this->device = Device::create([
            'user_id' => $this->user->id,
            'device_number' => 'PLUG-0001',
            'name' => 'Living room plug',
            'status' => false,
            'connection' => false,
        ]);
    }

    public function test_toggle_publishes_command_and_updates_device_status(): void
    {
        $this->mock(MqttService::class)
            ->shouldReceive('publish')
            ->once()
            ->with('devices/PLUG-0001/command', ['status' => true]);

        $response = $this->actingAs($this->user, 'user')
            ->putJson("/api/devices/{$this->device->id}", ['status' => 1]);

        $response->assertOk()
            ->assertJson([
                'status' => true,
                'message' => 'Command published successfully',
            ]);

        $this->assertDatabaseHas('devices', [
            'id' => $this->device->id,
            'status' => 1,
        ]);
    }

    public function test_toggle_publishes_off_command_and_persists_false(): void
    {
        $this->mock(MqttService::class)
            ->shouldReceive('publish')
            ->once()
            ->with('devices/PLUG-0001/command', ['status' => false]);

        $response = $this->actingAs($this->user, 'user')
            ->putJson("/api/devices/{$this->device->id}", ['status' => 0]);

        $response->assertOk()
            ->assertJson(['status' => true]);

        $this->assertDatabaseHas('devices', [
            'id' => $this->device->id,
            'status' => 0,
        ]);
    }

    public function test_publish_failure_returns_503_and_does_not_update_status(): void
    {
        $this->mock(MqttService::class)
            ->shouldReceive('publish')
            ->once()
            ->with('devices/PLUG-0001/command', ['status' => true])
            ->andThrow(new RuntimeException('Simulated broker failure'));

        // Device starts with status = false (see setUp).
        $response = $this->actingAs($this->user, 'user')
            ->putJson("/api/devices/{$this->device->id}", ['status' => 1]);

        $response->assertStatus(503)
            ->assertJson([
                'status' => false,
                'message' => 'Device command could not be delivered. Please try again.',
            ]);

        // The previous status must remain untouched.
        $this->assertDatabaseHas('devices', [
            'id' => $this->device->id,
            'status' => 0,
        ]);
    }

    public function test_toggle_rejects_other_users_device(): void
    {
        $otherUser = User::create([
            'name' => 'Other Owner',
            'email' => 'other-owner@example.com',
            'phone' => '01000000001',
            'password' => 'password',
            'is_verify' => true,
        ]);

        $otherDevice = Device::create([
            'user_id' => $otherUser->id,
            'device_number' => 'PLUG-9999',
            'name' => 'Not mine',
            'status' => false,
        ]);

        $this->mock(MqttService::class)
            ->shouldReceive('publish')
            ->never();

        $response = $this->actingAs($this->user, 'user')
            ->putJson("/api/devices/{$otherDevice->id}", ['status' => 1]);

        $response->assertNotFound();

        $this->assertDatabaseHas('devices', [
            'id' => $otherDevice->id,
            'status' => 0,
        ]);
    }

    public function test_toggle_validates_status_before_any_publish(): void
    {
        $this->mock(MqttService::class)
            ->shouldReceive('publish')
            ->never();

        $missing = $this->actingAs($this->user, 'user')
            ->putJson("/api/devices/{$this->device->id}", []);

        $invalid = $this->actingAs($this->user, 'user')
            ->putJson("/api/devices/{$this->device->id}", ['status' => 'maybe']);

        $missing->assertStatus(422);
        $invalid->assertStatus(422);

        $this->assertDatabaseHas('devices', [
            'id' => $this->device->id,
            'status' => 0,
        ]);
    }
}
