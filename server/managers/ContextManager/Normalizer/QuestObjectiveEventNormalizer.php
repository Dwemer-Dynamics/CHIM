<?php

/**
 * Handles a quest objective the game showed the player as shown, completed or failed.
 *
 * The payload is the quest's plugin and local FormID, the objective index and
 * the quest instance ID, and either nothing else or all of state, quest_name
 * and objective_text: the journal's own wording of what the player was shown.
 * An identity-only event names nobody and reaches nobody. With the wording,
 * the only people are the witnesses QuestObjectiveIngress lists from the
 * party the game sent: the followers who were with the player. No stage,
 * chain, lifetime or location is accepted. QuestObjectiveIngress is the only
 * way the game sends one.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager\Normalizer;

use Chim\Core\Entities\System\ItemDescription;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\QuestProgressText;
use InvalidArgumentException;

final class QuestObjectiveEventNormalizer implements ContextEventNormalizer
{
    // The identity fields every event has, in the order they are stored.
    public const FIELDS = ['plugin', 'baseid', 'objective_index', 'instance_id'];
    // The journal's wording: all three or none, stored after the identity.
    public const TEXT_FIELDS = ['state', 'quest_name', 'objective_text'];
    // The role of everyone who learned of a worded objective.
    public const WITNESS_ROLE = 'present';
    // BGSQuestObjective::index is 16 bits and the instance ID of an instanced objective 32 bits.
    public const MAX_OBJECTIVE_INDEX = 0xFFFF;
    public const MAX_INSTANCE_ID = 0xFFFFFFFF;

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
    private const PLUGIN_FILE_PATTERN = '/\.es[mpl]$/D';

    /**
     * Returns the quest.objective_displayed type.
     */
    public function eventType(): ContextEventType
    {
        return ContextEventType::QuestObjectiveDisplayed;
    }

    /**
     * Names the four identity fields; no role has to take part in it.
     */
    public function requirements(): array
    {
        return ['payload' => self::FIELDS, 'roles' => []];
    }

    /**
     * Checks that the event carries only what its form allows and a request ID to recognize a retried delivery.
     *
     * The payload itself was put in canonical form by ContextEventInput with
     * canonicalPayload(), so it is only checked again here.
     *
     * @throws InvalidArgumentException When an identity-only event names people, a worded one a role other than a witness, or
     *     either has a chain, a lifetime or a location, or no UUID request_id.
     */
    public function normalize(ContextEventInput $input): array
    {
        $worded = array_key_exists('objective_text', $input->payload);
        if ((!$worded && ($input->characters !== [] || $input->party !== [])) || $input->locationId !== null) {
            throw new InvalidArgumentException('A quest.objective_displayed event has no characters_present, party or location.');
        }
        if (array_diff(array_column($input->characters, 'role'), [self::WITNESS_ROLE]) !== []) {
            throw new InvalidArgumentException('The witnesses of a quest.objective_displayed event have the role ' . self::WITNESS_ROLE . '.');
        }
        if ($input->chainId !== null || $input->lifetimeHours !== null) {
            throw new InvalidArgumentException('A quest.objective_displayed event has no chain_id or lifetime_hours.');
        }
        if ($input->requestId === null || preg_match(self::UUID_PATTERN, $input->requestId) !== 1) {
            throw new InvalidArgumentException('A quest.objective_displayed event needs request_id as a lowercase UUID.');
        }
        if (self::canonicalPayload($input->payload) !== $input->payload) {
            throw new InvalidArgumentException('The payload of a quest.objective_displayed event is not in its canonical form.');
        }

        return ['dialogue_status' => null, 'metadata' => []];
    }

    /**
     * Returns the payload with the plugin in lower case and the FormID as eight uppercase digits, in the stored field order.
     *
     * Any other field is refused rather than dropped, so a sender that adds
     * a stage or a briefing finds out instead of having it silently ignored.
     *
     * @param array<string, mixed> $payload
     * @return array<string, int|string>
     * @throws InvalidArgumentException When a field is missing, extra or out of range.
     */
    public static function canonicalPayload(array $payload): array
    {
        $keys = array_map('strval', array_keys($payload));
        $worded = array_intersect($keys, self::TEXT_FIELDS) !== [];
        $fields = $worded ? [...self::FIELDS, ...self::TEXT_FIELDS] : self::FIELDS;
        if (count($keys) !== count($fields) || array_diff($keys, $fields) !== []) {
            throw new InvalidArgumentException('The payload of a quest.objective_displayed event has exactly the fields '
                . implode(', ', self::FIELDS) . ', alone or with all of ' . implode(', ', self::TEXT_FIELDS) . '.');
        }
        // The stable form of a record is the same plugin and local FormID pair the item descriptions use.
        try {
            $key = ItemDescription::canonicalKey($payload['plugin'], $payload['baseid']);
        } catch (InvalidArgumentException) {
            $key = null;
        }
        if ($key === null || preg_match(self::PLUGIN_FILE_PATTERN, $key['plugin']) !== 1 || $key['baseid'] === '00000000') {
            throw new InvalidArgumentException('payload.plugin and payload.baseid must be a plugin file and a nonzero local FormID, such as skyrim.esm and 0003372B.');
        }
        $index = $payload['objective_index'];
        if (!is_int($index) || $index < 0 || $index > self::MAX_OBJECTIVE_INDEX) {
            throw new InvalidArgumentException('payload.objective_index must be an integer from 0 to ' . self::MAX_OBJECTIVE_INDEX . '.');
        }
        $instance = $payload['instance_id'];
        if (!is_int($instance) || $instance < 0 || $instance > self::MAX_INSTANCE_ID) {
            throw new InvalidArgumentException('payload.instance_id must be an integer from 0 to ' . self::MAX_INSTANCE_ID . '.');
        }

        $canonical = ['plugin' => $key['plugin'], 'baseid' => $key['baseid'], 'objective_index' => $index, 'instance_id' => $instance];

        return $worded ? $canonical + self::wording($payload) : $canonical;
    }

    /**
     * Checks the journal's wording of one objective change and returns it unchanged.
     *
     * @param array<string, mixed> $payload
     * @return array{state: string, quest_name: string, objective_text: string}
     * @throws InvalidArgumentException When the state is unknown or a text is not plain game text.
     */
    private static function wording(array $payload): array
    {
        $state = $payload['state'];
        if (!is_string($state) || !isset(QuestProgressText::STATES[$state])) {
            throw new InvalidArgumentException('payload.state must be one of ' . implode(', ', array_keys(QuestProgressText::STATES)) . '.');
        }
        // A quest without a journal name sends an empty one.
        $name = $payload['quest_name'];
        if ($name !== '' && !QuestProgressText::isPlain($name, QuestProgressText::MAX_NAME_BYTES)) {
            throw new InvalidArgumentException('payload.quest_name must be plain text of at most ' . QuestProgressText::MAX_NAME_BYTES . ' bytes, or empty.');
        }
        $text = $payload['objective_text'];
        if (!QuestProgressText::isPlain($text, QuestProgressText::MAX_OBJECTIVE_BYTES)) {
            throw new InvalidArgumentException('payload.objective_text must be plain text of 1 to ' . QuestProgressText::MAX_OBJECTIVE_BYTES . ' bytes.');
        }

        return ['state' => $state, 'quest_name' => $name, 'objective_text' => $text];
    }
}
