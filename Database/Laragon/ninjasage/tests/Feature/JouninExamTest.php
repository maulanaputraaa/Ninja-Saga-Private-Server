<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Character;
use App\Services\Amf\JouninExamService;
use Illuminate\Foundation\Testing\RefreshDatabase;

class JouninExamTest extends TestCase
{
    use RefreshDatabase;

    public function test_finishing_exam_then_promoting_awards_jounin_rewards()
    {
        $user = User::factory()->create();
        $sessionKey = 'test-session-key';
        $user->forceFill(['session_key' => $sessionKey])->save();

        $character = Character::create([
            'user_id' => $user->id,
            'name' => 'ChuninNinja',
            'level' => 40,
            'rank' => 3,
            'jounin_exam_progress' => '2,2,2,2,1',
            'jounin_claimed' => 0
        ]);

        $service = new JouninExamService();
        $finishResult = $service->finishStage($sessionKey, $character->id, 10, []);

        $this->assertEquals(1, $finishResult['status']);
        $this->assertEquals(3, $character->fresh()->rank);

        $result = $service->promoteToJounin($sessionKey, $character->id);

        $this->assertEquals(1, $result['status']);
        $character->refresh();
        $this->assertEquals(5, $character->rank);
        $this->assertEquals(1, $character->jounin_claimed);
        $this->assertDatabaseHas('character_skills', [
            'character_id' => $character->id,
            'skill_id' => 'skill_176',
        ]);
        foreach (['material_01', 'material_02', 'material_03', 'material_04', 'material_05'] as $materialId) {
            $this->assertDatabaseHas('character_items', [
                'character_id' => $character->id,
                'item_id' => $materialId,
                'quantity' => 5,
            ]);
        }
        $this->assertEquals(200, $user->fresh()->tokens);
    }

    public function test_promote_to_jounin_incomplete()
    {
        $user = User::factory()->create();
        $sessionKey = 'test-session-key';
        $user->forceFill(['session_key' => $sessionKey])->save();

        $character = Character::create([
            'user_id' => $user->id,
            'name' => 'LazyNinja',
            'level' => 40,
            'rank' => 3,
            'jounin_exam_progress' => '2,2,2,1,0', // Incomplete
        ]);

        $service = new JouninExamService();
        $result = $service->promoteToJounin($sessionKey, $character->id);

        $this->assertEquals(2, $result['status']);
        $this->assertEquals(3, $character->fresh()->rank);
    }

    public function test_already_promoted_character_can_claim_unclaimed_jounin_rewards()
    {
        $user = User::factory()->create();
        $sessionKey = 'test-session-key';
        $user->forceFill(['session_key' => $sessionKey])->save();
        $character = Character::create([
            'user_id' => $user->id,
            'name' => 'PromotedChunin',
            'level' => 40,
            'rank' => 5,
            'jounin_exam_progress' => '1,1,1,1,1',
            'jounin_claimed' => 0,
        ]);

        $service = new JouninExamService();
        $data = $service->getData($sessionKey, $character->id);
        $this->assertSame(['2', '2', '2', '2', '2'], array_column($data['data'], 'status'));

        $result = $service->promoteToJounin($sessionKey, $character->id);

        $this->assertEquals(1, $result['status']);
        $this->assertEquals(5, $character->fresh()->rank);
        $this->assertEquals(1, $character->fresh()->jounin_claimed);
        $this->assertEquals(200, $user->fresh()->tokens);
    }
}
