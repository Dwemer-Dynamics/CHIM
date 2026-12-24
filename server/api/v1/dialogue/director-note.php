<?php

/**
 * Stores one explicit Director scene note that every NPC answering during the current load reads for five minutes.
 *
 * The note is public scene text, not an order: no model or provider is
 * called, nothing is queued and nothing enters dialogue history. It is
 * admitted under the same serialized dialogue lock and load session check
 * as a Director instruction, so a load or a newer save waits for it and a
 * note sent for an old load is refused. The game's chain_id names the note,
 * so a retry with the same text is acknowledged again without a second note.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\DirectorSceneNote;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ConfigManager\ConfigManager;

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 2048) {
        throw new InvalidArgumentException('The Director scene note is missing or too large.');
    }
    $wire = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($wire) || ($wire['type'] ?? null) !== 'dialogue.director.note') {
        throw new InvalidArgumentException('Expected a Director scene note.');
    }
    $text = DirectorSceneNote::normalizedText($wire['text'] ?? null);
    if ($text === null) {
        throw new InvalidArgumentException('A Director scene note needs one line of text of up to '
            . DirectorSceneNote::MAX_TEXT_BYTES . ' bytes.');
    }
    ['playthrough_id' => $playthrough, 'session_id' => $session] = dialogueSession($wire);
    $noteId = requestUuid($wire['chain_id'] ?? null, 'chain_id');
    Database::boot();

    $admission = Playthrough::withActivePlaythrough($playthrough, static function () use ($playthrough, $session, $noteId, $text): string {
        if (!Playthrough::companionCommentSessionMatches($playthrough, $session)) {
            return 'The Director scene note belongs to an old game.';
        }
        return match (DirectorSceneNote::admit($playthrough, $session, $noteId, $text)) {
            DirectorSceneNote::STORED, DirectorSceneNote::REPEATED => '',
            DirectorSceneNote::CONFLICT => 'Another Director scene note already uses this chain_id.',
            DirectorSceneNote::EXPIRED => 'This Director scene note has already expired.',
            DirectorSceneNote::FULL => 'The scene already has ' . DirectorSceneNote::MAX_ACTIVE_NOTES . ' Director scene notes.',
        };
    }, serializeDialogue: true);
    $refusal = $admission['result'] ?? 'The Director scene note belongs to an inactive playthrough.';
    if ($refusal !== '') {
        sendErrorResponse(409, $refusal);
        return;
    }
    sendAcceptedResponse();
} catch (JsonException|InvalidArgumentException $exception) {
    sendErrorResponse(400, $exception->getMessage());
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'DirectorNoteApi', $exception->getMessage());
    sendErrorResponse(503, 'Director scene notes are unavailable.');
}
