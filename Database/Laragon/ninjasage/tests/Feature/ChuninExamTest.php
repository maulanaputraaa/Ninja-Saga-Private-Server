<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Character;
use App\Models\Item;
use App\Models\User;
use App\Services\Amf\ChuninExamService;
use Illuminate\Foundation\Testing\RefreshDatabase;

class ChuninExamTest extends TestCase
{
    use RefreshDatabase;

    public function test_finishing_exam_then_promoting_awards_chunin_rewards()
    {
        $user = User::factory()->create();
        $sessionKey = 'test-session-key';
        $user->forceFill(['session_key' => $sessionKey])->save();

        $character = Character::create([
            'user_id' => $user->id,
            'name' => 'GeninNinja',
            'level' => 20,
            'gender' => 0,
            'rank' => 1,
            'chunin_exam_progress' => '2,2,2,2,1',
            'chunin_claimed' => 0,
        ]);

        Item::create(['item_id' => 'set_150_0', 'name' => 'Chunin Costume Male', 'category' => 'set']);
        Item::create(['item_id' => 'wpn_794', 'name' => 'Chunin Nunchaku', 'category' => 'weapon']);

        $service = new ChuninExamService();
        $finishResult = $service->finishStage($sessionKey, $character->id, 5);

        $this->assertEquals(1, $finishResult['status']);
        $this->assertEquals(1, $character->fresh()->rank);

        $result = $service->promoteToChunin($sessionKey, $character->id);

        $this->assertEquals(1, $result['status']);
        $character->refresh();
        $this->assertEquals(3, $character->rank);
        $this->assertEquals(1, $character->chunin_claimed);
        $this->assertDatabaseHas('character_items', [
            'character_id' => $character->id,
            'item_id' => 'set_150_0',
            'quantity' => 1,
        ]);
        $this->assertDatabaseHas('character_items', [
            'character_id' => $character->id,
            'item_id' => 'wpn_794',
            'quantity' => 1,
        ]);
        $this->assertDatabaseHas('character_skills', [
            'character_id' => $character->id,
            'skill_id' => 'skill_109',
        ]);
        $this->assertEquals(200, $user->fresh()->tokens);
    }

    public function test_already_promoted_character_can_claim_unclaimed_chunin_rewards()
    {
        $user = User::factory()->create();
        $sessionKey = 'test-session-key';
        $user->forceFill(['session_key' => $sessionKey])->save();
        $character = Character::create([
            'user_id' => $user->id,
            'name' => 'PromotedGenin',
            'level' => 20,
            'gender' => 0,
            'rank' => 3,
            'chunin_exam_progress' => '1,1,1,1,1',
            'chunin_claimed' => 0,
        ]);
        Item::create(['item_id' => 'set_150_0', 'name' => 'Chunin Costume Male', 'category' => 'set']);
        Item::create(['item_id' => 'wpn_794', 'name' => 'Chunin Nunchaku', 'category' => 'weapon']);

        $service = new ChuninExamService();
        $data = $service->getData($sessionKey, $character->id);
        $this->assertSame(['2', '2', '2', '2', '2'], array_column($data['data'], 'status'));

        $result = $service->promoteToChunin($sessionKey, $character->id);

        $this->assertEquals(1, $result['status']);
        $this->assertEquals(3, $character->fresh()->rank);
        $this->assertEquals(1, $character->fresh()->chunin_claimed);
        $this->assertEquals(200, $user->fresh()->tokens);
    }
}
