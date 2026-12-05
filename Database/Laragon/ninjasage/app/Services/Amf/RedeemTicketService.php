<?php

namespace App\Services\Amf;

use App\Models\Character;
use App\Models\CharacterItem;
use App\Models\CharacterPet;
use App\Models\Pet;
use App\Models\User;
use App\Services\Amf\Concerns\ValidatesSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RedeemTicketService
{
    use ValidatesSession;

    private const TICKET_ITEM = 'material_2063';

    private const TAILED_BEASTS = [
        'pet_ichibi',
        'pet_nibi',
        'pet_sanbi',
        'pet_gobi',
        'pet_rokubi',
        'pet_nanabi',
        'pet_hachibi',
        'pet_jyubi',
    ];

    private const DRAGON_BALL_PACKAGES = [
        'material_819',
        'material_820',
        'material_821',
        'material_822',
        'material_823',
    ];

    private const REWARD_AMOUNTS = [
        'pet' => 1,
        'prestige' => 100,
        'tokens' => 50,
        'gold' => 50000,
        'tp' => 100,
        'ss' => 50,
        'onigiri' => 1,
        'friendship_kunai' => 1,
        'pvp_coin' => 10,
        'moyai' => 1,
        'dragon_ball' => 1,
        'vitality_gourd' => 1,
        'golden_stamina_roll' => 1,
    ];

    private const MATERIAL_REWARDS = [
        'onigiri' => 'material_69',
        'friendship_kunai' => 'material_1002',
        'moyai' => 'material_874',
        'vitality_gourd' => 'material_939',
        'golden_stamina_roll' => 'material_941',
    ];

    private const CHARACTER_CURRENCY_REWARDS = [
        'prestige' => 'prestige',
        'gold' => 'gold',
        'tp' => 'tp',
        'ss' => 'ss',
        'pvp_coin' => 'pvp_points',
    ];

    public function getData($charId, $sessionKey)
    {
        $guard = $this->guardCharacterSession((int) $charId, $sessionKey);
        if ($guard) {
            return $guard;
        }

        $char = Character::find((int) $charId);
        if (!$char) {
            return ['status' => 0, 'error' => 'Character not found'];
        }

        $tickets = (int) CharacterItem::where('character_id', $char->id)
            ->where('item_id', self::TICKET_ITEM)
            ->value('quantity');

        return [
            'status' => 1,
            'error' => 0,
            'tickets' => $tickets,
            'exchanges' => $this->exchangeOffers(),
        ];
    }

    public function exchange($charId, $sessionKey, $code, $amount, $selectedDragonBallMaterial = null)
    {
        $guard = $this->guardCharacterSession((int) $charId, $sessionKey);
        if ($guard) {
            return $guard;
        }

        $code = is_string($code) ? trim($code) : '';
        if (!array_key_exists($code, self::REWARD_AMOUNTS)) {
            return ['status' => 2, 'result' => 'Invalid exchange reward.'];
        }

        if (!is_numeric($amount) || (float) $amount !== (float) (int) $amount || (int) $amount < 1) {
            return ['status' => 2, 'result' => 'Invalid exchange amount.'];
        }
        $amount = (int) $amount;

        $selectedDragonBallMaterial = is_string($selectedDragonBallMaterial)
            ? trim($selectedDragonBallMaterial)
            : null;

        if ($code === 'dragon_ball' && !in_array($selectedDragonBallMaterial, self::DRAGON_BALL_PACKAGES, true)) {
            return ['status' => 2, 'result' => 'Invalid Dragon Ball selection.'];
        }

        Log::info("AMF RedeemTicket.exchange: Char $charId Code $code Amount $amount");

        return DB::transaction(function () use ($charId, $code, $amount, $selectedDragonBallMaterial) {
            $char = Character::lockForUpdate()->find((int) $charId);
            if (!$char) {
                return ['status' => 0, 'error' => 'Character not found'];
            }

            $user = User::lockForUpdate()->find($char->user_id);
            if (!$user) {
                return ['status' => 0, 'error' => 'User not found'];
            }

            $ticket = CharacterItem::where('character_id', $char->id)
                ->where('item_id', self::TICKET_ITEM)
                ->lockForUpdate()
                ->first();

            if (!$ticket || (int) $ticket->quantity < $amount) {
                $message = !$ticket || (int) $ticket->quantity < 1
                    ? "You don't have Redeem Ticket"
                    : 'Cannot exceed owned ticket';
                return ['status' => 2, 'result' => $message];
            }

            $pet = null;
            if ($code === 'pet') {
                $petId = $this->featuredPetId();
                $pet = Pet::where('pet_id', $petId)->first();
                if (!$pet) {
                    return ['status' => 2, 'result' => 'Tailed Beast Pet reward is unavailable.'];
                }
            }

            $ticket->quantity -= $amount;
            if ($ticket->quantity === 0) {
                $ticket->delete();
            } else {
                $ticket->save();
            }

            $rewardQuantity = self::REWARD_AMOUNTS[$code] * $amount;
            $this->grantReward(
                $char,
                $user,
                $code,
                $rewardQuantity,
                $pet,
                $selectedDragonBallMaterial
            );

            return $this->exchangeResult($char, $user, $selectedDragonBallMaterial);
        });
    }

    private function exchangeOffers(): array
    {
        $offers = [];
        foreach (self::REWARD_AMOUNTS as $code => $quantity) {
            $offer = ['code' => $code, 'qty' => $quantity];

            if ($code === 'pet') {
                $offer['swf'] = $this->featuredPetId();
                $offer['expiry'] = 'Monday, ' . now()->next(\Carbon\Carbon::MONDAY)->format('M j');
            }

            $offers[] = $offer;
        }

        return $offers;
    }

    private function featuredPetId(): string
    {
        $week = (int) now()->format('W');
        return self::TAILED_BEASTS[$week % count(self::TAILED_BEASTS)];
    }

    private function grantReward(
        Character $char,
        User $user,
        string $code,
        int $quantity,
        ?Pet $pet,
        ?string $selectedDragonBallMaterial
    ): void {
        if ($code === 'pet') {
            for ($i = 0; $i < $quantity; $i++) {
                CharacterPet::create([
                    'character_id' => $char->id,
                    'pet_id' => $pet->pet_id,
                    'name' => $pet->name,
                    'level' => 1,
                    'xp' => 0,
                ]);
            }
            return;
        }

        if ($code === 'tokens') {
            $user->tokens = (int) $user->tokens + $quantity;
            $user->save();
            return;
        }

        if (isset(self::CHARACTER_CURRENCY_REWARDS[$code])) {
            $field = self::CHARACTER_CURRENCY_REWARDS[$code];
            $char->{$field} = (int) $char->{$field} + $quantity;
            $char->save();
            return;
        }

        $itemId = $code === 'dragon_ball'
            ? $selectedDragonBallMaterial
            : self::MATERIAL_REWARDS[$code];

        $item = CharacterItem::where('character_id', $char->id)
            ->where('item_id', $itemId)
            ->lockForUpdate()
            ->first();

        if ($item) {
            $item->quantity += $quantity;
            $item->category = 'material';
            $item->save();
            return;
        }

        CharacterItem::create([
            'character_id' => $char->id,
            'item_id' => $itemId,
            'quantity' => $quantity,
            'category' => 'material',
        ]);
    }

    private function exchangeResult(
        Character $char,
        User $user,
        ?string $selectedDragonBallMaterial
    ): array {
        $materialIds = array_values(array_unique(array_merge(
            [self::TICKET_ITEM],
            array_values(self::MATERIAL_REWARDS),
            self::DRAGON_BALL_PACKAGES,
            $selectedDragonBallMaterial ? [$selectedDragonBallMaterial] : []
        )));

        $materials = array_fill_keys($materialIds, 0);
        foreach (
            CharacterItem::where('character_id', $char->id)
                ->whereIn('item_id', $materialIds)
                ->get(['item_id', 'quantity']) as $item
        ) {
            $materials[$item->item_id] = (int) $item->quantity;
        }

        return [
            'status' => 1,
            'error' => 0,
            'materials' => $materials,
            'currencies' => [
                'tokens' => (int) $user->tokens,
                'gold' => (int) $char->gold,
                'tp' => (int) $char->tp,
                'ss' => (int) $char->ss,
                'prestige' => (int) $char->prestige,
                'merit' => 0,
                'pvp_points' => (int) $char->pvp_points,
            ],
        ];
    }
}
