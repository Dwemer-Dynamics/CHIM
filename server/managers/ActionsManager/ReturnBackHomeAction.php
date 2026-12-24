<?php

/** Dialogue can request a trip to this managed NPC's home through Background Life. */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\Entities\System\BglHistory;
use Chim\Core\Entities\System\Npc;
use Chim\Managers\BglManager\BglDrive;
use Chim\Managers\ConfigManager\ConfigManager;

final class ReturnBackHomeAction
{
    public const ACTION = 'return_back_home';
    public const DONOR_NAME = 'ReturnBackHome';
    public const DONOR_COOLDOWN_SECONDS = 60;
    public const SCOPES = ['npc'];

    /** A home trip always belongs to the speaker and takes no model-supplied arguments. */
    public static function actions(): array
    {
        return [[
            'name' => self::ACTION,
            'summary' => 'Return to your home or place of origin.',
            'description' => 'Use when your business here is finished and you mean to leave for home. Leave the target blank and supply no arguments.',
        ]];
    }

    /** Refuses any supplied destination, item, fee or execution metadata. */
    public static function acceptsReply(array $reply): bool
    {
        if (($reply['action'] ?? null) !== self::ACTION) {
            return false;
        }
        foreach (['fee', 'cost', 'cost_gold', 'action_params', 'arguments', 'metadata', 'destination', 'location', 'owner_rid'] as $field) {
            if (array_key_exists($field, $reply)) {
                return false;
            }
        }
        foreach (['action_target', 'target', 'action_item', 'item', 'mode', 'trade_item'] as $field) {
            $value = $reply[$field] ?? null;
            if ($value !== null && (!is_string($value) || trim($value) !== '')) {
                return false;
            }
        }

        return in_array($reply['amount'] ?? null, [null, '', 0, 0.0, '0'], true)
            && in_array($reply['trade_gold'] ?? null, [null, '', 0, 0.0, '0'], true);
    }

    /** Applies the donor's in-game hold to accepted dialogue proposals on this timeline. */
    public static function coolingDown(string $playthroughId, int $characterId, int $gamets): bool
    {
        $latest = BglHistory::latestDialogueDriveGamets($playthroughId, $characterId, $gamets);
        $issued = $latest === null ? 0 : ComeCloserAction::inGameSeconds($latest);
        $now = ComeCloserAction::inGameSeconds($gamets);

        // The window is the catalog's saved cooldown, else the donor's. Zero means no hold.
        return $issued > 0 && $now >= $issued
            && $now - $issued < ActionEligibility::cooldownSeconds(self::ACTION, self::DONOR_COOLDOWN_SECONDS);
    }

    /** Requires explicit NPC permission, package control and a valid home distinct from the current location. */
    public static function available(
        string $playthroughId,
        int $characterId,
        ?int $locationId,
        ConfigManager $config = new ConfigManager(),
        ?BglDrive $drive = null,
    ): bool {
        if ($characterId <= 0 || $locationId === null || (Npc::findActivation($characterId)['active'] ?? false) !== true) {
            return false;
        }
        $permission = $config->explain(ConfigManager::BGL_DIALOGUE_RETURN_HOME, $characterId);
        if ($permission['source'] !== ConfigManager::SCOPE_NPC || $permission['value'] !== true
            || $config->getForCharacter(ConfigManager::BGL_ENABLED, $characterId) !== true) {
            return false;
        }
        $drive ??= new BglDrive($config);
        if (!$drive->isDriven($characterId)) {
            return false;
        }
        $state = $drive->state($playthroughId, $characterId);

        return !$drive->isGoingHome($state)
            && $drive->homeAway($playthroughId, $characterId, $state, $locationId, requireExistingDrive: false) !== null;
    }
}
