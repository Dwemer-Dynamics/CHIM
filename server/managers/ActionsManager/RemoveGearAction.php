<?php
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

/** Uses the same carried forms and proof receipt as equip, with a separate worn inventory. */
final class RemoveGearAction extends EquipGearAction
{
    public const ACTION = 'remove_gear';
    public const CAPABILITY = self::ACTION;
    public const RESULT_FIELD = self::ACTION;
    public const TWO_STEP_ACTION_ITEM = 'remove_gear: name only worn armor or clothing marked (equipped). '
        . 'For several pieces, separate their exact names with commas.';

    /** The same item field selects one piece or a set in both resolution modes. */
    public static function actions(): array
    {
        return [[
            'name' => self::ACTION,
            'summary' => 'Take off armor or clothing you are wearing.',
            'description' => 'Take off worn armor or clothing and keep it in your inventory. '
                . 'Copy the offered base FormIDs into action_item, separated by commas for several pieces. Leave the target empty.',
            'arguments' => ['item' => 'Exact offered worn base FormIDs, up to ten, separated by commas.'],
            'fields' => ['item' => self::ITEM_FIELD],
        ]];
    }
}
