<?php

/**
 * Answers one dialogue.combat_bark request, then generates the admitted bark after the game has its answer.
 *
 * Required from api/v1/dialogue/request.php, which has read the body into
 * $body and $input and whose try block turns an invalid request into a 400.
 * api/index.php marks the request private ($privateCombatBark) before any
 * plugin sees it. The decision is CombatBarkDialogue::accept(): 409
 * {"error": "inactive_playthrough"} for an inactive playthrough, 200
 * {"type": "dialogue.combat_bark", "status": "skipped", "reason": ...} for a
 * refused bark, and 202 {"type": "dialogue.accepted"} for an admitted one,
 * whose line is then generated on this same worker.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Managers\ContextManager\CombatBarkDialogue;

if (($route ?? 'dialogue/request') !== 'dialogue/request' || ($privateCombatBark ?? true) !== true
    || strlen($body) > CombatBarkDialogue::MAX_BODY_BYTES) {
    throw new InvalidArgumentException('Invalid combat bark request.');
}
$combatBarkInput = CombatBarkDialogue::validate($input);
Database::boot();
$combatBarks = CombatBarkDialogue::createDefault();
$combatBarkDecision = $combatBarks->accept($combatBarkInput);
if ($combatBarkDecision['outcome'] === CombatBarkDialogue::INACTIVE) {
    sendErrorResponse(409, 'inactive_playthrough');
    return;
}
if ($combatBarkDecision['outcome'] !== CombatBarkDialogue::ACCEPTED) {
    sendJsonResponse(200, ['type' => CombatBarkDialogue::TYPE, 'status' => 'skipped', 'reason' => $combatBarkDecision['reason']]);
    return;
}

sendAcceptedResponse();
$combatBarks->generate($combatBarkInput, $combatBarkDecision);
