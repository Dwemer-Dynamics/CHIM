<?php

/**
 * Names the only game forms an AI quest step may spawn or hand out, by a short key the author or model writes.
 *
 * A quest definition never carries a FormID: a step's asset names a key from
 * this list, and the server sends the game the Skyrim.esm base FormID kept
 * here. Every entry was checked against Skyrim.esm by its editor ID (in the
 * comment), and none has a script of its own. NPCs are placeable NPC_ records,
 * mostly leveled templates, so they scale with the player. Letters always use
 * DBHandPrintNote, the note Background Life letters already use, whose text the
 * game shows from the stored letter.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestAuthoring;

final class QuestAssetCatalog
{
    public const PLUGIN = 'Skyrim.esm';

    // The note every quest letter copies: DBHandPrintNote.
    public const LETTER_FORM_ID = '000C2BE4';

    // NPC templates: key => [plugin-local FormID, what it is].
    private const NPCS = [
        'adventurer' => ['00105D3C', 'a travelling warrior (LvlWEAdventurerWarrior)'],
        'battlemage' => ['0010612B', 'a travelling battlemage (LvlWEAdventurerBattlemageAll)'],
        'courier' => ['001065F7', 'a road courier (LvlWERoadCourier)'],
        'farmer' => ['00106A61', 'a farmer (WEFarmerMale02)'],
        'hunter' => ['0004E50A', 'a hunter (LvlHunter)'],
        'mercenary' => ['00056AFD', 'a mercenary (LvlEastEmpireMercenary)'],
        'bandit' => ['0003DECB', 'a hostile bandit (LvlBanditMelee1H)'],
        'wolf' => ['000B83C1', 'a hostile wolf (LvlWolf)'],
    ];

    // Items: key => [plugin-local FormID, what it is].
    private const ITEMS = [
        'gold' => ['0000000F', 'gold coins (Gold001)'],
        'iron_sword' => ['00012EB7', 'an iron sword (IronSword)'],
        'steel_sword' => ['00013989', 'a steel sword (SteelSword)'],
        'iron_dagger' => ['0001397E', 'an iron dagger (IronDagger)'],
        'hunting_bow' => ['00013985', 'a hunting bow (HuntingBow)'],
        'iron_helmet' => ['00012E4D', 'an iron helmet (ArmorIronHelmet)'],
        'iron_cuirass' => ['00012E49', 'an iron cuirass (ArmorIronCuirass)'],
        'gold_ring' => ['0001CF2B', 'a gold ring (JewelryRingGold)'],
        'silver_ring' => ['0003B97C', 'a silver ring (JewelryRingSilver)'],
        'gold_necklace' => ['000877D5', 'a gold necklace (JewelryNecklaceGold)'],
        'silver_necklace' => ['0009171B', 'a silver necklace (JewelryNecklaceSilver)'],
        'health_potion' => ['0003EADD', 'a potion of minor healing (RestoreHealth01)'],
        'magicka_potion' => ['0003EAE0', 'a potion of minor magicka (RestoreMagicka01)'],
        'stamina_potion' => ['0003EAE5', 'a potion of minor stamina (RestoreStamina01)'],
        'apple' => ['00064B2E', 'a red apple (FoodApple)'],
        'sweetroll' => ['00064B3D', 'a sweetroll (FoodSweetroll)'],
        'lockpick' => ['0000000A', 'a lockpick (Lockpick)'],
        'iron_ingot' => ['0005ACE4', 'an iron ingot (IngotIron)'],
        'amethyst' => ['00063B46', 'an amethyst (GemAmethyst)'],
        'ruby' => ['00063B42', 'a ruby (GemRuby)'],
        'sapphire' => ['00063B44', 'a sapphire (GemSapphire)'],
        'emerald' => ['00063B43', 'an emerald (GemEmerald)'],
        'diamond' => ['00063B47', 'a diamond (GemDiamond)'],
    ];

    /**
     * Returns the Skyrim.esm FormID of an NPC template key, or null when the key is not listed.
     */
    public static function npcFormId(string $key): ?string
    {
        return self::NPCS[$key][0] ?? null;
    }

    /**
     * Returns the Skyrim.esm FormID of an item key, or null when the key is not listed.
     */
    public static function itemFormId(string $key): ?string
    {
        return self::ITEMS[$key][0] ?? null;
    }

    /**
     * Returns every NPC template key with what it places, in list order.
     *
     * @return array<string, string>
     */
    public static function npcs(): array
    {
        return array_map(static fn (array $entry): string => $entry[1], self::NPCS);
    }

    /**
     * Returns every item key with what it gives, in list order.
     *
     * @return array<string, string>
     */
    public static function items(): array
    {
        return array_map(static fn (array $entry): string => $entry[1], self::ITEMS);
    }
}
