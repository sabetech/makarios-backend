<?php

namespace Tests\Feature;

use App\Models\Bacenta;
use App\Models\Church;
use App\Models\Member;
use App\Models\Region;
use App\Models\Stream;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A bacenta's region drives every role-scoped read, so its zone must always
 * be inside that region. Mismatches put leaders in the wrong region's list.
 */
class BacentaZoneRegionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $leader;
    private Region $regionA;
    private Region $regionB;
    private Zone $zoneA;
    private Zone $zoneB;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Super Admin', 'Region Lead', 'Zone Lead', 'Bacenta Leader'] as $role) {
            Role::create(['name' => $role, 'guard_name' => 'web']);
        }

        $church = Church::create(['name' => 'Test Church']);
        $stream = fn (string $name) => Stream::create([
            'name' => $name, 'meeting_day' => 'Sunday', 'meeting_time' => '09:00',
            'church_id' => $church->id, 'is_active' => true,
        ]);
        $streamA = $stream('Stream A');
        $streamB = $stream('Stream B');

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Super Admin');
        $this->leader = User::factory()->create();
        $this->leader->assignRole('Bacenta Leader');

        $this->regionA = Region::create(['name' => 'Region A', 'stream_id' => $streamA->id]);
        $this->regionB = Region::create(['name' => 'Region B', 'stream_id' => $streamB->id]);
        $this->zoneA = Zone::create(['name' => 'Zone A', 'region_id' => $this->regionA->id]);
        $this->zoneB = Zone::create(['name' => 'Zone B', 'region_id' => $this->regionB->id]);
    }

    private function bacentaInZoneA(): Bacenta
    {
        $bacenta = Bacenta::create([
            'name' => 'Bacenta 1', 'region_id' => $this->regionA->id,
            'zone_id' => $this->zoneA->id, 'leader_id' => $this->leader->id,
        ]);
        Member::create([
            'name' => 'Member 1', 'bacenta_id' => $bacenta->id, 'region_id' => $this->regionA->id,
            'zone_id' => $this->zoneA->id, 'stream_id' => $this->regionA->stream_id,
        ]);

        return $bacenta;
    }

    public function test_create_rejects_a_zone_from_another_region(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v2/bacentas', [
                'name' => 'New', 'leader_id' => $this->leader->id,
                'region_id' => $this->regionA->id, 'zone_id' => $this->zoneB->id,
            ])
            ->assertStatus(422);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v2/bacentas', [
                'name' => 'New', 'leader_id' => $this->leader->id,
                'region_id' => $this->regionA->id, 'zone_id' => $this->zoneA->id,
            ])
            ->assertOk();
    }

    public function test_moving_a_bacenta_to_another_region_drops_its_old_zone(): void
    {
        $bacenta = $this->bacentaInZoneA();

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v2/bacentas/{$bacenta->id}", ['region_id' => $this->regionB->id])
            ->assertOk();

        $bacenta->refresh();
        $this->assertSame($this->regionB->id, (int) $bacenta->region_id);
        $this->assertNull($bacenta->zone_id);

        $member = Member::sole();
        $this->assertSame($this->regionB->id, (int) $member->region_id);
        $this->assertNull($member->zone_id);
        $this->assertSame($this->regionB->stream_id, (int) $member->stream_id);
    }

    public function test_update_rejects_a_zone_from_another_region(): void
    {
        $bacenta = $this->bacentaInZoneA();

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v2/bacentas/{$bacenta->id}", ['zone_id' => $this->zoneB->id])
            ->assertStatus(422);

        $this->assertSame($this->zoneA->id, (int) $bacenta->fresh()->zone_id);
    }

    public function test_moving_a_zone_moves_its_bacentas_and_members(): void
    {
        $bacenta = $this->bacentaInZoneA();

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v2/zones/{$this->zoneA->id}", ['region_id' => $this->regionB->id])
            ->assertOk();

        $bacenta->refresh();
        $this->assertSame($this->regionB->id, (int) $bacenta->region_id);
        $this->assertSame($this->zoneA->id, (int) $bacenta->zone_id);
        $this->assertSame($this->regionB->id, (int) Member::sole()->region_id);

        // The bacenta leader now shows in Region B's leaders list, not A's.
        $this->assertContains($this->leader->id, $this->regionB->leaderIds()->all());
        $this->assertNotContains($this->leader->id, $this->regionA->leaderIds()->all());
    }

    public function test_repair_command_lists_then_detaches_mismatched_zones(): void
    {
        $bacenta = $this->bacentaInZoneA();
        $bacenta->update(['zone_id' => $this->zoneB->id]); // legacy mismatch
        Member::sole()->update(['zone_id' => $this->zoneB->id]);

        $this->artisan('bacentas:fix-zone-mismatches')
            ->expectsOutputToContain('1 mismatched')
            ->assertSuccessful();
        $this->assertSame($this->zoneB->id, (int) $bacenta->fresh()->zone_id);

        $this->artisan('bacentas:fix-zone-mismatches --fix')->assertSuccessful();

        $bacenta->refresh();
        $this->assertNull($bacenta->zone_id);
        $this->assertSame($this->regionA->id, (int) $bacenta->region_id);
        $this->assertNull(Member::sole()->zone_id);
    }
}
