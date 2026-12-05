<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\CharacterPet;
use App\Models\Pet;
use App\Models\User;
use App\Services\Amf\RedeemTicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SabreAMF_InputStream;
use SabreAMF_Message;
use SabreAMF_OutputStream;
use Tests\TestCase;

class RedeemTicketServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_get_data_returns_ticket_balance_and_exchange_options(): void
    {
        [$user, $character] = $this->createCharacterWithTickets(3);

        $result = (new RedeemTicketService())->getData($character->id, $user->session_key);

        $this->assertSame(1, $result['status']);
        $this->assertSame(3, $result['tickets']);
        $this->assertNotEmpty($result['exchanges']);

        $petOffer = collect($result['exchanges'])->firstWhere('code', 'pet');
        $this->assertSame(1, $petOffer['qty']);
        $this->assertStringStartsWith('pet_', $petOffer['swf']);
        $this->assertStringStartsWith('Monday, ', $petOffer['expiry']);
        $this->assertContains('tokens', array_column($result['exchanges'], 'code'));
    }

    public function test_amf_get_data_resolves_the_redeem_ticket_service(): void
    {
        [$user, $character] = $this->createCharacterWithTickets(3);

        $body = $this->sendAmfRequest('RedeemTicket.getData', '/3', [
            $character->id,
            $user->session_key,
        ]);

        $this->assertSame('/3/onResult', $body['target']);
        $this->assertEquals(1, $body['data']['status']);
        $this->assertEquals(3, $body['data']['tickets']);
        $this->assertNotEmpty($body['data']['exchanges']);

        $exchangeBody = $this->sendAmfRequest('RedeemTicket.exchange', '/4', [
            $character->id,
            $user->session_key,
            'tokens',
            1,
            null,
        ]);

        $this->assertSame('/4/onResult', $exchangeBody['target']);
        $this->assertEquals(1, $exchangeBody['data']['status']);
        $this->assertEquals(50, $exchangeBody['data']['currencies']['tokens']);
        $this->assertEquals(2, $exchangeBody['data']['materials']['material_2063']);
    }

    public function test_exchange_deducts_tickets_and_grants_selected_currency(): void
    {
        [$user, $character] = $this->createCharacterWithTickets(3);
        $user->update(['tokens' => 20]);

        $result = (new RedeemTicketService())->exchange(
            $character->id,
            $user->session_key,
            'tokens',
            2
        );

        $this->assertSame(1, $result['status']);
        $this->assertSame(1, CharacterItem::where('character_id', $character->id)
            ->where('item_id', 'material_2063')
            ->value('quantity'));
        $this->assertSame(120, $user->fresh()->tokens);
        $this->assertSame(1, $result['materials']['material_2063']);
        $this->assertSame(120, $result['currencies']['tokens']);
    }

    public function test_exchange_rejects_amount_above_ticket_balance_without_changes(): void
    {
        [$user, $character] = $this->createCharacterWithTickets(1);
        $originalGold = $character->gold;

        $result = (new RedeemTicketService())->exchange(
            $character->id,
            $user->session_key,
            'gold',
            2
        );

        $this->assertSame(2, $result['status']);
        $this->assertSame('Cannot exceed owned ticket', $result['result']);
        $this->assertSame(1, CharacterItem::where('character_id', $character->id)
            ->where('item_id', 'material_2063')
            ->value('quantity'));
        $this->assertSame($originalGold, $character->fresh()->gold);
    }

    public function test_exchange_rejects_unlisted_dragon_ball_package(): void
    {
        [$user, $character] = $this->createCharacterWithTickets(1);

        $result = (new RedeemTicketService())->exchange(
            $character->id,
            $user->session_key,
            'dragon_ball',
            1,
            'material_812'
        );

        $this->assertSame(2, $result['status']);
        $this->assertSame('Invalid Dragon Ball selection.', $result['result']);
        $this->assertSame(1, CharacterItem::where('character_id', $character->id)
            ->where('item_id', 'material_2063')
            ->value('quantity'));
    }

    public function test_exchange_grants_the_selected_dragon_ball_package(): void
    {
        [$user, $character] = $this->createCharacterWithTickets(1);

        $result = (new RedeemTicketService())->exchange(
            $character->id,
            $user->session_key,
            'dragon_ball',
            1,
            'material_819'
        );

        $this->assertSame(1, $result['status']);
        $this->assertSame(1, CharacterItem::where('character_id', $character->id)
            ->where('item_id', 'material_819')
            ->value('quantity'));
        $this->assertSame(1, $result['materials']['material_819']);
        $this->assertDatabaseMissing('character_items', [
            'character_id' => $character->id,
            'item_id' => 'material_2063',
        ]);
    }

    public function test_exchange_grants_the_current_tailed_beast_pet(): void
    {
        [$user, $character] = $this->createCharacterWithTickets(1);
        $offer = collect((new RedeemTicketService())->getData($character->id, $user->session_key)['exchanges'])
            ->firstWhere('code', 'pet');

        Pet::create([
            'pet_id' => $offer['swf'],
            'name' => 'Featured Tailed Beast',
            'swf' => $offer['swf'],
        ]);

        $result = (new RedeemTicketService())->exchange(
            $character->id,
            $user->session_key,
            'pet',
            1
        );

        $this->assertSame(1, $result['status']);
        $this->assertDatabaseHas('character_pets', [
            'character_id' => $character->id,
            'pet_id' => $offer['swf'],
            'name' => 'Featured Tailed Beast',
        ]);
        $this->assertSame(1, CharacterPet::where('character_id', $character->id)->count());
    }

    private function createCharacterWithTickets(int $quantity): array
    {
        $user = User::factory()->create([
            'tokens' => 0,
        ]);
        $user->forceFill(['session_key' => 'redeem-ticket-test-session'])->save();

        $character = Character::create([
            'user_id' => $user->id,
            'name' => 'Ticket Tester',
            'gold' => 1000,
        ]);

        CharacterItem::create([
            'character_id' => $character->id,
            'item_id' => 'material_2063',
            'quantity' => $quantity,
            'category' => 'material',
        ]);

        return [$user, $character];
    }

    private function sendAmfRequest(string $target, string $responseTarget, array $data): array
    {
        $message = new SabreAMF_Message();
        $message->addBody([
            'target' => $target,
            'response' => $responseTarget,
            'data' => $data,
        ]);

        $stream = new SabreAMF_OutputStream();
        $message->serialize($stream);

        $response = $this->call(
            'POST',
            '/gateway.php',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-amf'],
            $stream->getRawData()
        );
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/x-amf');

        $input = new SabreAMF_InputStream($response->getContent());
        $responseMessage = new SabreAMF_Message();
        $responseMessage->deserialize($input);

        return $responseMessage->getBodies()[0];
    }
}
