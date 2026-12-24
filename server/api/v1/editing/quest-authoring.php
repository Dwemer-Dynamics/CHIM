<?php

/** Serves the local AI Quest Manager without exposing drafts to plugin hooks. */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\DbManager\Dao\QuestAuthoringDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\QuestAuthoring\QuestDefinition;
use Chim\Managers\QuestAuthoring\QuestDefinitionInvalid;
use Chim\Managers\QuestAuthoring\QuestDraftGenerator;
use Chim\Managers\QuestAuthoring\QuestDraftRefused;
use Chim\Managers\QuestEngine\QuestProgressRpc;
use Chim\Workers\QuestAssets\QuestAssetsWorker;
use Chim\Workers\Supervisor\WorkerWake;

/** Answers a local authoring operation, with explicit same-origin approval for writes. */
function handleQuestAuthoring(string $method, string $operation): void
{
    header('Cache-Control: no-store');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    if (!in_array($operation, ['', 'progress', 'draft', 'activate', 'generate'], true)) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    $allowed = in_array($operation, ['', 'progress'], true) ? 'GET' : 'POST';
    if ($method !== $allowed) {
        header('Allow: ' . $allowed);
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    if ($method === 'POST' && !SameOriginRequest::check($_SERVER, 'quest-authoring')) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    if ($_GET !== []) {
        sendJsonResponse(400, ['error' => 'This route does not accept query parameters.']);
        return;
    }

    try {
        if ($operation === 'progress') {
            Database::boot();
            readQuestProgress();
            return;
        }
        if ($method === 'GET') {
            Database::boot();
            $config = new ConfigManager();
            $enabled = $config->get(ConfigManager::QUEST_CREATION_ENABLED) === true;
            $connector = questCreationConnectorId();
            $page = PlaythroughDAO::captureWorkerControl(static function (array $control): array {
                $id = $control['playthrough_id'];
                return [
                    'playthrough_id' => $id,
                    'characters' => $id === null ? [] : QuestAuthoringDAO::listCharacters(),
                    'drafts' => $id === null ? [] : array_map('questDraftView', QuestAuthoringDAO::listDrafts($id)),
                ];
            });
            sendJsonResponse(200, $page['input'] + [
                'enabled' => $enabled,
                'can_generate' => $page['playthrough_id'] !== null && $enabled && $connector !== null
                    && LlmConnector::findById($connector) !== null,
            ]);
            return;
        }

        if (strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
            sendJsonResponse(415, ['error' => 'Quest authoring requires JSON.']);
            return;
        }
        $limit = 32768;
        RequestBody::limit($limit);
        $raw = RequestBody::read();
        if ($raw === false || strlen($raw) > $limit) {
            sendJsonResponse(413, ['error' => 'The quest request is too large.']);
            return;
        }
        $object = json_decode($raw, false, 12, JSON_THROW_ON_ERROR);
        if (!$object instanceof stdClass
            || (isset($object->definition) && (!$object->definition instanceof stdClass || !is_array($object->definition->steps ?? null)))
            || (isset($object->character_ids) && !is_array($object->character_ids))) {
            throw new InvalidArgumentException('Use a JSON object with arrays for steps and character IDs.');
        }
        $body = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
        $fields = match ($operation) {
            'draft' => ['playthrough_id', 'quest_id', 'revision', 'definition', 'request_id'],
            'activate' => ['playthrough_id', 'quest_id', 'revision'],
            'generate' => ['playthrough_id', 'prompt', 'character_ids'],
        };
        if (!is_array($body) || array_diff(array_keys($body), $fields) !== []) {
            throw new InvalidArgumentException('The quest request has unexpected fields.');
        }
        $playthrough = $body['playthrough_id'] ?? null;
        if (!is_string($playthrough) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $playthrough) !== 1) {
            throw new InvalidArgumentException('A valid playthrough ID is required.');
        }
        Database::boot();
        if ($operation === 'generate') {
            generateQuestDraft($playthrough, $body);
            return;
        }

        $quest = $body['quest_id'] ?? null;
        $revision = $body['revision'] ?? null;
        if (($operation === 'activate' || array_key_exists('quest_id', $body) || array_key_exists('revision', $body))
            && (!is_string($quest) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $quest) !== 1
                || !is_int($revision) || $revision < 1 || $revision > QuestAuthoringDAO::MAX_REVISIONS_PER_QUEST)) {
            throw new InvalidArgumentException('A valid quest ID and revision are required.');
        }
        if ($operation === 'draft') {
            $definition = $body['definition'] ?? null;
            if (!is_array($definition)) {
                throw new InvalidArgumentException('A quest definition is required.');
            }
            $requestId = $body['request_id'] ?? null;
            if ($quest === null && !is_string($requestId)) {
                throw new InvalidArgumentException('A request ID is required when creating a draft.');
            }
            if ($quest !== null && array_key_exists('request_id', $body)) {
                throw new InvalidArgumentException('A request ID is only accepted when creating a draft.');
            }
            $result = QuestAuthoringDAO::saveDraft($playthrough, $quest, $revision, $definition, $requestId);
        } else {
            $result = QuestAuthoringDAO::activate($playthrough, $quest, $revision);
        }
        if ($result['outcome'] !== PlaythroughDAO::ACCEPTED) {
            $reason = $result['reason'];
            $status = match ($reason) {
                'invalid_definition', 'unknown_character', 'invalid_draft_request' => 400,
                'unknown_quest' => 404,
                default => 409,
            };
            sendJsonResponse($status, ['error' => $reason]);
            return;
        }
        if ($operation === 'activate') {
            // The quest-assets worker tells the game this quest's NPCs, items and letters.
            (new WorkerWake())->signal(QuestAssetsWorker::NAME);
        }
        sendJsonResponse($operation === 'draft' && !($result['replayed'] ?? false) ? 201 : 200, [
            'item' => [
                'quest_id' => $result['quest_id'],
                'revision' => $result['revision'],
                'definition' => $result['definition'],
                'active' => $operation === 'activate',
            ],
        ]);
    } catch (JsonException) {
        sendJsonResponse(400, ['error' => 'The quest request must be valid JSON.']);
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'QuestAuthoring', 'quest_authoring_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'Quest authoring could not complete this request.']);
    }
}

/**
 * Answers the progress of every activated quest of the current load, read from the game in one call.
 *
 * The active playthrough, its recorded load session and the pinned activated
 * definitions are captured in one short transaction under the shared control
 * lock; the game is asked after it commits, and its answer is used only when
 * no save, load or switch happened since and the session is still the same
 * one. A quest without a valid answer is unavailable.
 */
function readQuestProgress(): void
{
    $captured = PlaythroughDAO::captureWorkerControl(static fn (array $control): ?array => $control['playthrough_id'] === null ? null : [
        'session_id' => PlaythroughDAO::findCompanionCommentSession($control['playthrough_id']),
        'quests' => QuestAuthoringDAO::listActivations($control['playthrough_id']),
    ]);
    $playthrough = $captured['playthrough_id'];
    if ($playthrough === null) {
        sendJsonResponse(200, ['playthrough_id' => null, 'quests' => []]);
        return;
    }
    $quests = $captured['input']['quests'];
    if ($quests === null) {
        Logger::log(Logger::ERROR, 'QuestAuthoring', 'quest_progress_over_active_limit');
        sendJsonResponse(409, ['error' => 'active_limit_exceeded']);
        return;
    }

    $session = $captured['input']['session_id'];
    $readable = [];
    foreach ($quests as $quest) {
        if ($quest['definition'] !== null) {
            $readable[] = ['quest_id' => $quest['quest_id'], 'revision' => $quest['revision'], 'step_count' => count($quest['definition']['steps'])];
        }
    }
    $progress = null;
    if ($session !== null && $readable !== []) {
        // One game call, given at most three seconds; each call also stops at the game's own limit.
        $progress = QuestProgressRpc::createDefault()->readBatch($playthrough, $session, $readable, hrtime(true) + 3_000_000_000);
        $current = PlaythroughDAO::withCurrentWorkerCapture(
            $captured,
            static fn (): bool => PlaythroughDAO::companionCommentSessionMatches($playthrough, $session)
        );
        if ($current['outcome'] !== PlaythroughDAO::ACCEPTED || $current['result'] !== true) {
            sendJsonResponse(409, ['error' => 'stale_load']);
            return;
        }
    }

    $rows = [];
    foreach ($quests as $quest) {
        $definition = $quest['definition'];
        $answer = $progress['quests'][$quest['quest_id']] ?? null;
        $status = 'unavailable';
        $objective = null;
        if ($definition !== null && $answer !== null) {
            // A step equal to the step count means every step is done.
            $step = $answer['current_step'];
            $status = $step >= count($definition['steps']) ? 'complete' : 'current';
            $objective = $status === 'current' ? $definition['steps'][$step]['objective'] : null;
        }
        $rows[] = [
            'quest_id' => $quest['quest_id'],
            'revision' => $quest['revision'],
            'title' => $definition['title'] ?? '',
            'status' => $status,
            'current_objective' => $objective,
        ];
    }
    sendJsonResponse(200, ['playthrough_id' => $playthrough, 'quests' => $rows]);
}

/** Projects the latest revision in the format the authoring page uses. */
function questDraftView(array $row): array
{
    return [
        'quest_id' => $row['quest_id'],
        'revision' => $row['latest_revision'],
        'definition' => $row['definition'],
        'active' => $row['active_revision'] === $row['latest_revision'],
    ];
}

/** Captures actor names on the requested timeline and releases database locks before calling the model. */
function generateQuestDraft(string $playthrough, array $body): void
{
    $prompt = $body['prompt'] ?? null;
    $ids = $body['character_ids'] ?? null;
    if (!is_string($prompt) || !is_array($ids) || !array_is_list($ids) || count($ids) < 1 || count($ids) > QuestDefinition::MAX_STEPS) {
        throw new InvalidArgumentException('Enter a quest idea and choose one to eight NPCs.');
    }
    foreach ($ids as $id) {
        if (!is_int($id) || $id < 1 || $id > QuestDefinition::MAX_CHARACTER_ID) {
            throw new InvalidArgumentException('Choose registered NPCs for this quest.');
        }
    }
    $config = new ConfigManager();
    $enabled = $config->get(ConfigManager::QUEST_CREATION_ENABLED) === true;
    $connector = questCreationConnectorId();
    if (!$enabled || $connector === null || LlmConnector::findById($connector) === null) {
        sendJsonResponse(409, ['error' => $enabled ? 'no_connector' : 'creation_disabled']);
        return;
    }
    $purpose = QuestDraftGenerator::PURPOSE;
    if (!WorkerUnit::tryLock($purpose, 0)) {
        sendJsonResponse(409, ['error' => 'generation_in_progress']);
        return;
    }
    try {
        $captured = PlaythroughDAO::captureWorkerControl(
            static fn (array $control): ?array => $control['playthrough_id'] === $playthrough
                ? QuestAuthoringDAO::findCharacters($ids) : null
        );
        if ($captured['playthrough_id'] !== $playthrough) {
            sendJsonResponse(409, ['error' => 'inactive_playthrough']);
            return;
        }
        $names = $captured['input'] ?? [];
        if (count($names) !== count($ids)) {
            sendJsonResponse(400, ['error' => 'unknown_character']);
            return;
        }
        $cast = [];
        foreach ($names as $id => $name) {
            $cast[] = ['character_id' => $id, 'name' => $name];
        }
        $definition = (new QuestDraftGenerator(true, $connector))->generate($prompt, $cast);
        $current = PlaythroughDAO::withCurrentWorkerCapture($captured, static fn (): bool => true);
        if ($current['outcome'] !== PlaythroughDAO::ACCEPTED) {
            sendJsonResponse(409, ['error' => 'stale_load']);
            return;
        }
        $settings = $config->getMany(ConfigManager::QUEST_CREATION_ENABLED);
        if ($settings[ConfigManager::QUEST_CREATION_ENABLED] !== true || questCreationConnectorId() !== $connector) {
            sendJsonResponse(409, ['error' => 'generation_settings_changed']);
            return;
        }
        sendJsonResponse(200, ['definition' => $definition]);
    } catch (QuestDefinitionInvalid) {
        sendJsonResponse(422, ['error' => 'invalid_generated_definition']);
    } catch (QuestDraftRefused $exception) {
        sendJsonResponse(400, ['error' => $exception->reason]);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'QuestAuthoring', 'quest_draft_generation_failed (' . $exception::class . ')');
        sendJsonResponse(502, ['error' => 'generation_unavailable']);
    } finally {
        WorkerUnit::unlock($purpose, 0);
    }
}

/** The quest creation connector: its own assignment, else the large background model. Off and invalid assignments stay unused. */
function questCreationConnectorId(): ?int
{
    return ConfigManager::resolveTaskConnector(
        ConfigManager::QUEST_CREATION_CONNECTOR_ID,
        ConfigManager::LLM_BACKGROUND_LARGE
    )['connector_id'];
}
