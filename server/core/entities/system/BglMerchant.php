<?php

/**
 * Provides application-facing operations for the Background Life merchant catalog.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\BglDAO;
use Chim\Core\Entities\Base\AbstractBglMerchant;

class BglMerchant extends AbstractBglMerchant
{
    /**
     * Stores the merchants the game listed: reference, name, place and vendor terms. Goods and character_id already stored stay.
     *
     * @param list<array{plugin: string, refid: string, name: string, location_id: ?int, faction_name: ?string,
     *     hours: ?array{start: int, end: int}, buys_stolen: bool, buys_non_stolen: bool}> $merchants
     */
    public static function storeListed(string $playthroughId, array $merchants): int
    {
        return BglDAO::storeListedMerchants($playthroughId, $merchants);
    }

    /**
     * Removes a merchant from the catalog, with its goods, once the game says the actor is no longer a merchant.
     */
    public static function forget(string $playthroughId, string $plugin, string $refid): int
    {
        return BglDAO::deleteMerchant($playthroughId, $plugin, $refid);
    }

    /**
     * Stores what one merchant held when it was read: goods, gold, vendor terms and, when known, its character_id.
     *
     * Creates the row when the merchant was not listed yet (a merchant read before the game could list them).
     *
     * @param array{plugin: string, refid: string, name: string, character_id: ?int, location_id: ?int,
     *     hours: ?array{start: int, end: int}, buys_stolen: bool, buys_non_stolen: bool,
     *     goods: list<array{name: string, count: int, value: int, plugin?: string, baseid?: string}>, gold: int} $merchant
     */
    public static function storeRead(string $playthroughId, array $merchant, int $gamets): void
    {
        BglDAO::storeReadMerchant($playthroughId, $merchant, $gamets);
    }

    /**
     * Notes the character_id CHIM gave a merchant of the catalog.
     */
    public static function noteCharacter(string $playthroughId, string $plugin, string $refid, int $characterId): void
    {
        BglDAO::noteMerchantCharacter($playthroughId, $plugin, $refid, $characterId);
    }

    /**
     * Returns every merchant of the playthrough's catalog, by name.
     *
     * Goods come as entries with a name; count and value are null for an older row that stored names only.
     *
     * @return list<array{plugin: string, refid: string, name: string, character_id: ?int, location_id: ?int, faction_name: ?string,
     *     hours: ?array{start: int, end: int}, buys_stolen: bool, buys_non_stolen: bool,
     *     goods: ?list<array{name: string, count: ?int, value: ?int, plugin?: string, baseid?: string}>, gold: ?int, goods_gamets: ?int}>
     */
    public static function findAll(string $playthroughId): array
    {
        return BglDAO::findMerchants($playthroughId);
    }

    /**
     * Stores the value the game read for items, by lower-cased plugin and local base id, in the playthrough's price cache.
     *
     * @param list<array{plugin: string, baseid: string, name: string, value: int}> $prices Distinct keys.
     */
    public static function storePrices(string $playthroughId, array $prices, int $gamets): void
    {
        BglDAO::storeItemPrices($playthroughId, $prices, $gamets);
    }

    /**
     * Returns the newest cached value of items with these names, by lower-cased name; a name the cache does not know is left out.
     *
     * @param list<string> $names
     * @return array<string, int>
     */
    public static function findPricesByName(string $playthroughId, array $names): array
    {
        return BglDAO::findItemPricesByName($playthroughId, $names);
    }

    /**
     * Returns how many seconds ago the game last listed the playthrough's merchants, or null when it never did.
     */
    public static function listedAgoSeconds(string $playthroughId): ?int
    {
        return BglDAO::merchantsListedAgoSeconds($playthroughId);
    }
}
