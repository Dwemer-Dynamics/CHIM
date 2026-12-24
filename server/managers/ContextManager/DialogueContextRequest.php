<?php

/**
 * Describes the moment and scene a dialogue context is built for, and how large it may be.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\MemoryManager\DialogueIntent;
use InvalidArgumentException;

final class DialogueContextRequest
{
    public const DEFAULT_MAX_EVENTS = 30;
    public const DEFAULT_MAX_TOKENS = 2000;
    // The most other placed NPCs of the scene a request names for memory recall.
    public const SCENE_CHARACTER_MAX = 8;
    // A conversation_id is the DLL's lowercase UUID, compared exactly.
    private const CONVERSATION_ID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * Validates the request.
     *
     * @param array<int, int> $characterIds Characters present in the scene, by character_id.
     * @param array<int, int> $party The player's party, by character_id.
     * @param string|null $chainId The current conversation; its pending lines are included.
     * @param int|null $maxAge Oldest event to consider, in gamets units before $gamets; null means no limit.
     * @param int|null $npcCharacterId The NPC the prompt is for; when set, history keeps only the lines it was present for.
     * @param array<string, mixed> $location The game's location as checked by LocationObservation: name,
     *     location_rid, cell_rid, interior, hold and weather when known, and passages.
     * @param array<int, array<string, mixed>> $nearbyActors Actors near the NPC, as {name, distance, is_creature}.
     * @param array<int, string> $companions Names of the player's companions.
     * @param array<string, mixed>|null $crosshairTarget The object the player is looking at.
     * @param string|null $playerText The player's line, used to recall memories that fit it; null recalls none.
     * @param DialogueIntent $intent What MiniMe said about the line; the default has no answers.
     * @param array<string, mixed>|null $listenerInventory What the NPC carried when the player spoke, as checked by
     *     InventoryObservation; null when the game sent none, which means unknown, not empty.
     * @param array<int, int> $sceneCharacterIds Other placed NPCs of the scene, by character_id, that memory recall may
     *     favour; different, never the NPC itself, at most SCENE_CHARACTER_MAX. They do not change which history is selected.
     * @param array<string, mixed>|null $conditionSnapshot The player's and the NPC's health, stamina and magicka when the
     *     player spoke, as checked by ConditionObservation and allowed for this player and NPC; null when unknown.
     * @param array<int, array<string, mixed>> $nearbyCreatures Creatures, enemies and bodies near the player this turn,
     *     as NearbyCreatures returns them: {rid, name, distance?, is_creature, hostile, in_combat, dead}.
     * @param bool $talksToPlayer Whether $npcCharacterId answers or addresses the player in this turn; only then may the
     *     context say it is their first conversation. False for a reply to another NPC, such as a Rechat turn.
     * @param array<string, mixed>|null $speakerScene What the game read about the answering NPC for this line
     *     (SceneObservation::speaker()): its state, and on lines without a player utterance its equipped items and
     *     condition; null when unknown.
     * @param array<string, mixed>|null $playerLook The player's race, sex and visible gear as the game read them for
     *     this line, with the name the line calls the player by; null when unknown or turned off.
     * @param bool $companionOrders Whether the game offered Follow, Wait and Release for this line, so the
     *     action list includes them.
     * @param string|null $conversationId The ordinary player conversation the line belongs to, a lowercase UUID. The
     *     newest opted-in replies in this conversation have priority among witnessed events. History stays chronological.
     * @param bool $currentChainOnly Whether the history keeps only the lines of $chainId. Used when the addressed NPC is
     *     not resolved, so its prompt never falls back to the scene history of lines it may not have witnessed.
     * @param bool $includePending Whether the history adds the lines of $chainId that are still pending. False for a
     *     Rechat follow-up, which answers only speech that was delivered.
     * @param bool $confirmedTrading Whether the game offered a confirmed sale for this line, so the action list
     *     includes offer_sale.
     * @param bool $seatOrders Whether the game can also carry out Sit for this line, so the companion orders include
     *     take_seat. Only meaningful with $companionOrders.
     * @param bool $inspect Whether this direct line offers inspect for a game that reads dialogue.action, in
     *     single-step or two-step mode, so the action list includes inspect.
     * @param bool $inspectSurroundings Whether the game offered a look around on this direct line, so the action
     *     list includes inspect_surroundings in single-step or two-step mode. False leaves targeted inspect unchanged.
     * @param bool $checkInventory Whether the game offered an inventory read on this direct line, so the action
     *     list includes check_inventory in single-step or two-step mode. False leaves targeted inspect and inspect surroundings unchanged.
     * @param bool $endConversation Whether the game offered ending the exchange on this direct line.
     * @param bool $sheatheWeapon Whether the game offered sheathing the drawn weapon on this direct line.
     * @param bool $comeCloser Whether the game offered walking closer to the player on this direct line.
     * @param bool $equipGear Whether the game offered equipping one carried base form on this direct line.
     * @param bool $toast Whether the game offered a toast on this direct line.
     * @param list<string> $withheldOrders Companion orders left off this turn. Follow and Wait are withheld
     *     separately while each one's own in-game hold is running. Release and Sit stay listed.
     * @param array<string, bool> $actionGates Gates of actions added after F39, keyed by ActionDefinitions gate key.
     *     Each is true only when the dialogue route bound the game's flag to this exact line.
     * @param bool $forgiveCrime Whether the game offered forgiving the known bounty on this direct line.
     * @param bool $openInventory Whether the game offered opening this NPC's inventory menu on this direct line.
     * @param bool $acceptGift Whether the game offered opening this NPC's gift menu on this direct line.
     * @param bool $addBounty Whether the game offered adding one crime bounty on this direct line.
     * @param bool $payBounty Whether the game offered paying the known bounty on this direct line.
     * @param bool $training Whether the game offered opening this NPC's training menu on this direct line.
     * @param bool $arrestPlayer Whether the game offered arresting the player on this direct line.
     * @param bool $consume Whether the game offered consuming one carried food, drink, or potion on this direct line.
     * @param bool $giveGoldTo Whether the game offered giving some of the NPC's gold on this direct line.
     * @param bool $giveItemTo Whether the game offered giving one carried item on this direct line.
     * @param bool $useSoulGaze Whether the game offered Soul Gaze on this direct line.
     * @param bool $followActor Whether the game offered following one other nearby actor on this direct line.
     * @param bool $castKnownSpell Whether this direct line may cast one spell from the captured offer.
     * @param bool $takeGoldFromPlayer Whether this direct line may ask the player for gold. The action list
     *     includes take_gold_from_player only then. False leaves offer_sale unchanged.
     * @param bool $rentRoom Whether this direct line may rent a room. The action list includes rent_room only
     *     then. False leaves offer_sale and take_gold_from_player unchanged.
     * @param bool $hireCarriage Whether this direct line may hire a carriage. The action list includes
     *     hire_carriage only then. False leaves rent_room unchanged.
     * @param bool $hireFerry Whether this direct line may hire a ferry. The action list includes
     *     hire_ferry only then. False leaves hire_carriage unchanged.
     * @param bool $makeFollower Whether this direct line may offer make_follower. The action list
     *     includes that row only then. False leaves Follow and every other row unchanged.
     * @param bool $knowledgeRouting Whether $playerText is the player's own current line to the resolved NPC, with nothing
     *     private or special in the turn, so Oghma may send it to its routing connector. The dialogue route decides it;
     *     it is used only with $playerText and $npcCharacterId set and without $currentChainOnly.
     * @param bool $includeMiddleTermMemory Whether the memories keep the NPC's middle-term summary. False only leaves that
     *     summary out of this prompt; recalled memories, the stored summaries and their worker are unchanged.
     * @param bool $playerBiographyEligible Whether this recipient, scene and selection may know the player's biography
     *     when the player made it known to all. Only true with $npcCharacterId set reads the biography; false, the
     *     default, leaves the player background empty without reading it. The dialogue route decides it.
     * @param bool $includeAuthoredSkills Whether the NPC's bio keeps the text of the retired skills column. False shows
     *     the stored background alone in this prompt; the NPC row, its notes and the skills text stay unchanged.
     * @param bool $includeLetterCorrespondence Whether this face-to-face dialogue may show and mark letters discussed.
     * @param bool $withoutIdleActions Whether events that tell nothing, such as who sat down (CommentHistory::isNoise()), are
     *     passed over when the history is chosen, so older lines that matter take their place in maxEvents.
     * @throws InvalidArgumentException When a time, ID, or limit is out of range.
     */
    public function __construct(
        public readonly string $playthroughId,
        public readonly int $gamets,
        public readonly int $gametm,
        public readonly ?int $locationId = null,
        public readonly array $characterIds = [],
        public readonly array $party = [],
        public readonly ?string $chainId = null,
        public readonly int $maxEvents = self::DEFAULT_MAX_EVENTS,
        public readonly int $maxTokens = self::DEFAULT_MAX_TOKENS,
        public readonly ?int $maxAge = null,
        public readonly ?int $npcCharacterId = null,
        public readonly array $location = [],
        public readonly array $nearbyActors = [],
        public readonly array $companions = [],
        public readonly ?array $crosshairTarget = null,
        public readonly ?string $playerText = null,
        public readonly DialogueIntent $intent = new DialogueIntent(),
        public readonly ?array $listenerInventory = null,
        public readonly array $sceneCharacterIds = [],
        public readonly ?array $conditionSnapshot = null,
        public readonly ?array $nearbyItemObservation = null,
        public readonly bool $talksToPlayer = false,
        public readonly array $nearbyCreatures = [],
        public readonly bool $companionOrders = false,
        public readonly ?string $conversationId = null,
        public readonly bool $currentChainOnly = false,
        public readonly bool $includePending = true,
        public readonly bool $confirmedTrading = false,
        public readonly bool $inspect = false,
        public readonly bool $seatOrders = false,
        public readonly bool $knowledgeRouting = false,
        public readonly bool $includeMiddleTermMemory = true,
        public readonly bool $playerBiographyEligible = false,
        public readonly bool $includeAuthoredSkills = true,
        public readonly ?string $oghmaRequestId = null,
        public readonly bool $inspectSurroundings = false,
        public readonly bool $checkInventory = false,
        public readonly bool $endConversation = false,
        public readonly bool $sheatheWeapon = false,
        public readonly bool $comeCloser = false,
        public readonly bool $equipGear = false,
        public readonly bool $toast = false,
        public readonly array $withheldOrders = [],
        public readonly bool $forgiveCrime = false,
        public readonly bool $openInventory = false,
        public readonly bool $acceptGift = false,
        public readonly bool $addBounty = false,
        public readonly bool $payBounty = false,
        public readonly bool $training = false,
        public readonly bool $arrestPlayer = false,
        public readonly bool $consume = false,
        public readonly bool $giveGoldTo = false,
        public readonly bool $giveItemTo = false,
        public readonly bool $useSoulGaze = false,
        public readonly bool $followActor = false,
        public readonly bool $castKnownSpell = false,
        public readonly bool $takeGoldFromPlayer = false,
        public readonly bool $rentRoom = false,
        public readonly bool $hireCarriage = false,
        public readonly bool $hireFerry = false,
        public readonly bool $makeFollower = false,
        public readonly bool $returnBackHome = false,
        public readonly bool $sleepOrders = false,
        public readonly array $actionGates = [],
        public readonly bool $includeLetterCorrespondence = true,
        public readonly ?array $speakerScene = null,
        public readonly ?array $playerLook = null,
        public readonly bool $withoutIdleActions = false,
        public readonly bool $removeGear = false
    ) {
        if ($gamets < 0 || $gametm < 0) {
            throw new InvalidArgumentException('gamets and gametm must be non-negative.');
        }
        if ($maxEvents < 1 || $maxTokens < 1 || ($maxAge !== null && $maxAge < 0)) {
            throw new InvalidArgumentException('The context limits must be positive.');
        }
        if ($conversationId !== null && !self::isConversationId($conversationId)) {
            throw new InvalidArgumentException('The conversation_id must be a lowercase UUID.');
        }
        foreach ([...$characterIds, ...$party, ...($npcCharacterId === null ? [] : [$npcCharacterId])] as $characterId) {
            if (!is_int($characterId) || $characterId < 1) {
                throw new InvalidArgumentException('Characters must be given by positive character_id.');
            }
        }
        // Each scene character is named once, and never the NPC itself.
        if (!array_is_list($sceneCharacterIds) || count($sceneCharacterIds) > self::SCENE_CHARACTER_MAX) {
            throw new InvalidArgumentException('At most ' . self::SCENE_CHARACTER_MAX . ' scene characters can be given, as a list.');
        }
        foreach ($sceneCharacterIds as $index => $characterId) {
            if (!is_int($characterId) || $characterId < 1 || $characterId === $npcCharacterId
                || array_search($characterId, $sceneCharacterIds, true) !== $index) {
                throw new InvalidArgumentException('Scene characters must be different positive character_ids other than the NPC.');
            }
        }
    }

    /**
     * Returns the turn's offer map, keyed by ActionDefinitions gate key.
     *
     * The named flags above are the gates of the actions that existed before F39. An action added later sets
     * its gate in $actionGates instead. A gate is only ever true when the dialogue route bound the game's flag
     * to this exact line; nothing here grants an offer.
     *
     * @return array<string, bool>
     */
    public function offeredActionGates(): array
    {
        $gates = [
            'companion_orders' => $this->companionOrders,
            'seat' => $this->seatOrders,
            'sleep' => $this->sleepOrders,
            'trading' => $this->confirmedTrading,
            'inspect' => $this->inspect,
            'inspect_surroundings' => $this->inspectSurroundings,
            'check_inventory' => $this->checkInventory,
            'end_conversation' => $this->endConversation,
            'sheathe_weapon' => $this->sheatheWeapon,
            'come_closer' => $this->comeCloser,
            'equip_gear' => $this->equipGear,
            'remove_gear' => $this->removeGear,
            'toast' => $this->toast,
            'forgive_crime' => $this->forgiveCrime,
            'open_inventory' => $this->openInventory,
            'accept_gift' => $this->acceptGift,
            'add_bounty' => $this->addBounty,
            'pay_bounty' => $this->payBounty,
            'training' => $this->training,
            'arrest_player' => $this->arrestPlayer,
            'consume' => $this->consume,
            'give_gold_to' => $this->giveGoldTo,
            'give_item_to' => $this->giveItemTo,
            'use_soulgaze' => $this->useSoulGaze,
            'follow_actor' => $this->followActor,
            'take_gold_from_player' => $this->takeGoldFromPlayer,
            'rent_room' => $this->rentRoom,
            'hire_carriage' => $this->hireCarriage,
            'hire_ferry' => $this->hireFerry,
            'make_follower' => $this->makeFollower,
            'return_back_home' => $this->returnBackHome,
            'cast_known_spell' => $this->castKnownSpell,
        ];
        foreach ($this->actionGates as $gate => $offered) {
            if (is_string($gate) && $offered === true) {
                $gates[$gate] = true;
            }
        }

        return $gates;
    }

    /**
     * Returns whether a value is a conversation_id in the canonical form the DLL sends and the server stores.
     */
    public static function isConversationId(mixed $value): bool
    {
        return is_string($value) && preg_match(self::CONVERSATION_ID_PATTERN, $value) === 1;
    }

    /**
     * Returns the oldest gamets an event may have, or null when age is not limited.
     */
    public function oldestGamets(): ?int
    {
        return $this->maxAge === null ? null : max(0, $this->gamets - $this->maxAge);
    }
}
