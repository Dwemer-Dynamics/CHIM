<?php

/**
 * Turns one POST /api/v1/npc/hypnosis request into the HTTP status and JSON answer (api/v1/npc/hypnosis.php).
 *
 * Body {"type": "npc.hypnosis.apply", "playthrough_id", "session_id", "rid", "character_id", "instruction"}
 * or {"type": "npc.hypnosis.undo", same target, "revision_id", "expected_revision", "expected_profile_hash"}.
 * An Undo names the revision its Hypnosis returned, so revision_id must equal expected_revision.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Lib\Logger;
use Closure;
use DomainException;
use InvalidArgumentException;
use JsonException;
use Throwable;

final class NpcHypnosisRequest
{
    public const MAX_BODY_BYTES = 4096;

    /**
     * Returns [status, answer] for a request with this content type and body.
     *
     * @param Closure(): NpcHypnosis $hypnosis Makes the Hypnosis once the request is valid.
     * @param Closure(mixed, mixed, mixed, mixed): bool $targets NpcHypnosis::targets() or a test's stand-in.
     * @param Closure(int): list<string> $shadowed NpcHypnosis::shadowedFields() or a test's stand-in.
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function handle(string $contentType, string|false $body, Closure $hypnosis, Closure $targets, Closure $shadowed): array
    {
        try {
            // JSON only, so a form on another web site cannot send it without a preflight.
            if (strtolower(trim(explode(';', $contentType)[0])) !== 'application/json') {
                throw new InvalidArgumentException();
            }
            if ($body === false || strlen($body) > self::MAX_BODY_BYTES) {
                throw new InvalidArgumentException();
            }
            $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
            $type = is_array($input) ? ($input['type'] ?? null) : null;
            if (!in_array($type, ['npc.hypnosis.apply', 'npc.hypnosis.undo'], true)) {
                throw new InvalidArgumentException();
            }
            $characterId = $input['character_id'] ?? null;
            $undo = $type === 'npc.hypnosis.undo';
            $instruction = '';
            if ($undo) {
                $hash = $input['expected_profile_hash'] ?? null;
                if (!is_int($input['revision_id'] ?? null) || ($input['expected_revision'] ?? null) !== $input['revision_id']
                    || !is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
                    throw new InvalidArgumentException();
                }
            } else {
                $instruction = NpcHypnosis::instructionOf($input['instruction'] ?? null);
            }
            if (!$targets($input['playthrough_id'] ?? null, $input['session_id'] ?? null, $input['rid'] ?? null, $characterId)) {
                return [404, ['error' => 'The server does not know this NPC in the loaded game.', 'reason' => NpcHypnosisRefused::NOT_FOUND]];
            }
            if ($undo) {
                $result = $hypnosis()->undo($characterId, $input['revision_id'], $input['expected_revision'], $hash);
                Logger::log(Logger::INFO, 'NpcHypnosis', "npc_hypnosis_undone character_id={$characterId} restored=" . ($result['restored'] ? 'true' : 'false'));

                return [200, ['type' => 'npc.hypnosis.undone'] + $result];
            }
            $result = $hypnosis()->apply($characterId, $instruction);
            Logger::log(Logger::INFO, 'NpcHypnosis', "npc_hypnosis_applied character_id={$characterId} changed=" . ($result['changed'] ? 'true' : 'false'));

            return [200, ['type' => 'npc.hypnosis.result'] + $result + ['shadowed' => $result['changed'] ? $shadowed($characterId) : []]];
        } catch (InvalidArgumentException | JsonException) {
            return [400, ['error' => 'Invalid Hypnosis request.']];
        } catch (DomainException) {
            return [409, ['error' => 'The loaded game is no longer active.', 'reason' => 'inactive_game']];
        } catch (NpcHypnosisRefused $refusal) {
            return [$refusal->reason === NpcHypnosisRefused::NOT_FOUND ? 404 : 409, ['error' => $refusal->getMessage(), 'reason' => $refusal->reason]];
        } catch (EditError $error) {
            Logger::log(Logger::INFO, 'NpcHypnosis', 'npc_hypnosis_refused (' . $error->getStatus() . ')');

            return [$error->getStatus() === 400 ? 400 : 409, ['error' => 'The profile could not be changed. Nothing was stored.', 'reason' => 'refused']];
        } catch (Throwable $exception) {
            // The model or the database failed; the answer may hold generated text, so only the class is logged.
            Logger::log(Logger::ERROR, 'NpcHypnosis', 'npc_hypnosis_failed (' . $exception::class . ')');

            return [502, ['error' => 'Hypnosis could not be written. Nothing was stored.']];
        }
    }
}
