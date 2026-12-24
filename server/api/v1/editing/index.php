<?php

/**
 * Serves /api/v1/edit: one generic API to read and edit every entity of the server.
 *
 * Routes ($editPath holds the path segments after /edit, already URL-decoded):
 * - GET    /edit                     describes every entity (fields, key, JSON Schema).
 * - GET    /edit/{entity}/_schema    describes one entity.
 * - GET    /edit/{entity}            lists records (limit, offset, order, q, filter[column]).
 * - POST   /edit/{entity}            creates a record from a JSON object of column => value.
 * - GET    /edit/{entity}/{key...}   reads one record; a composite key uses one segment per key column.
 * - PATCH  /edit/{entity}/{key...}   changes the columns given in a JSON object.
 *          An NPC save sent with X-Chim-Request: npc-manual-save must come from a page of this
 *          server (403 otherwise).
 * - GET    /edit/npc/{character_id}/profile-revisions   lists retained previous profiles, the current
 *          revision witness and profile_hash. No query parameters.
 * - POST   /edit/npc/{character_id}/profile-revisions   restores one previous profile. Body:
 *          {"revision_id", "expected_revision", "expected_profile_hash"}. Same-origin JSON with
 *          X-Chim-Request: npc-profile-restore, otherwise 403 invalid_origin.
 * - POST   /edit/npc/{character_id}/profile-revisions/evolution-report
 *          writes a plain-text biography and personality evolution report. Body {}.
 *          Local access and same-origin JSON with X-Chim-Request: npc-profile-evolution.
 *          No query parameters. Nothing is stored.
 * - DELETE /edit/{entity}/{key...}   deletes the record.
 * - POST   /edit/npc-profile-rule/preview         who a draft rule catches among NPCs met, and what each rule decides.
 * - GET    /edit/npc-profile-rule/choices         races, classes, plugins and factions for the rule pickers.
 * - POST   /edit/npc-profile-rule/order           puts every rule in the given order, priorities 10 apart.
 * - POST   /edit/npc-profile-rule/apply-preview   lists exactly which NPCs met earlier the rules would change.
 * - POST   /edit/npc-profile-rule/apply           changes those reviewed NPCs, or puts them back with undo.
 *          The four POSTs need same-origin JSON with X-Chim-Request: npc-profile-rules (403 invalid_origin).
 * - POST   /edit/profile-starters/preview          what Add starter profiles would create, with the revision to send back.
 * - POST   /edit/profile-starters/create           creates the missing starters, their rules and an empty follower profile.
 * - POST   /edit/profile-starters/remove           deletes the starter rules and the starter profiles nothing uses.
 *          The three POSTs need same-origin JSON with X-Chim-Request: profile-starters (403 invalid_origin).
 * - GET    /edit/npc/{character_id}/biography/generate    the dialog's connectors, any refusal and the fields to pick.
 * - POST   /edit/npc/{character_id}/biography/generate    writes the NPC's biography, replacing any (kept in Profile versions)
 *          (body {}, or optional "instructions", "connector_id", "event_limit" and "fields"; no connector_id uses the large background model).
 * - GET    /edit/npc/{character_id}/biography/dynamic     reads the dynamic profile status, last update and revision.
 * - POST   /edit/npc/{character_id}/biography/dynamic/refresh  queues "Update profile now" (body {}, or {"force": true} for "Force update"; X-Chim-Request: biography-refresh). The wheel also sends playthrough_id and session_id.
 * - POST   /edit/npc/{character_id}/biography/dynamic/revert   puts back the profile before the last update ({"expected_revision"}).
 * - GET    /edit/npc/{character_id}/biography/dynamic/prompts  reads the prompt and answer of each call of the last update.
 * - GET    /edit/playthrough/{playthrough_id}/background   reads the player background and its revision.
 * - PUT    /edit/playthrough/{playthrough_id}/background   replaces it from {"background", "expected_revision"}.
 * - GET    /edit/playthrough/{playthrough_id}/responses    pages correlated provider attempts in that timeline.
 * - GET    /edit/playthrough/{playthrough_id}/responses/{log_id} reads a scoped recorded request/result.
 * - The rating, replays, explanation, rating-summary and rating-insight routes below .../responses are in reply-review.php.
 * - Global request-log explanations are handled by reply-review.php as well.
 * - GET    /edit/api-keys                                  lists badges, their usage and link status, and the global keys.
 * - POST   /edit/api-keys/badges                           creates a local badge from {"label", "secret"}.
 * - GET    /edit/api-keys/badges/{id}                      reads one badge.
 * - PATCH  /edit/api-keys/badges/{id}                      renames it or replaces its local value at "expected_revision".
 * - POST   /edit/api-keys/badges/{id}/source/preview       shows what a source switch would do; writes nothing.
 * - POST   /edit/api-keys/badges/{id}/source               switches between local and a global key at "expected_revision".
 * - GET    /edit/playthrough/{playthrough_id}/memories                         lists scoped memory previews (status=active|forgotten|all, default active).
 * - GET/PUT/DELETE /edit/playthrough/{playthrough_id}/looks[/{kind}/{subject_id}]  stored Soulgaze looks; see vision-looks.php.
 * - /edit/gallery[...]  the Soulgaze gallery and NPC portraits; see gallery.php.
 * - GET    /edit/playthrough/{playthrough_id}/memories/{memory_id}         reads one scoped memory.
 * - GET    /edit/playthrough/{playthrough_id}/memory-characters?q=         lists catalog characters for the NPC picker.
 * - GET    /edit/playthrough/{playthrough_id}/memory-digests/{character_id} reads active-playthrough digest versions.
 * - POST   /edit/playthrough/{playthrough_id}/memory-digests/{character_id} stores an initial summary at
 *          key 0 from {"text"} when no numeric text summary is editable, including over an empty
 *          array. The text must still fit in a clear body. Same-origin JSON with
 *          X-Chim-Request: npc-middle-term-edit, otherwise 403 invalid_origin.
 * - PATCH  /edit/playthrough/{playthrough_id}/memory-digests/{character_id} replaces the latest stored
 *          summary from {"expected_gamets", "expected_text", "text"}. Same-origin JSON with
 *          X-Chim-Request: npc-middle-term-edit, otherwise 403 invalid_origin.
 * - DELETE /edit/playthrough/{playthrough_id}/memory-digests/{character_id} removes only that latest key
 *          from {"expected_gamets", "expected_text"}. Same-origin JSON with the same marker.
 * - GET    /edit/playthrough/{playthrough_id}/memory-evidence/{memory_id}  reads stored origin and exact memory.recall rows.
 * - GET    /edit/playthrough/{playthrough_id}/sentiments/{source}/player
 *          reads the sentiments (trial) of that source NPC toward the player: enabled,
 *          status learned (vector, labels without evidence text, evaluations, updated_gamets and up
 *          to 12 earlier vectors) or none, and toward_npcs (its feelings toward other NPCs seeded from
 *          its bio). No query parameters. Answers are never cached.
 * - PATCH  /edit/profile/{id}/chat-mode/{mode_key}      sets {"connector_id": int|null}, the profile's own chat
 *          connector for that chat mode; null uses the mode's connector.
 * - PATCH  /edit/gesture-variants/enabled                stores your on/off choice for one animation variant.
 * - POST   /edit/gesture-variants/packs                   transfers mappings and generates the local patch.
 * - GET    /edit/server-logs?source=server   reads the retained diagnostic generations, newest first.
 *          Optional severity, component, q and cursor are checked by the reader. Answers are never cached.
 *
 * Database entities go through EntityEditor. The 'config' entity goes through
 * ConfigManager instead, so settings keep their own validation and defaults.
 * PATCH /edit/config and PATCH /edit/{profile|npc}/{id}/settings replace both
 * keys of one allowlisted boolean pair and answer the same body as GET on
 * that collection. One-key PATCH /edit/config/{key} and
 * PATCH /edit/{profile|npc}/{id}/settings/{key} are unchanged.
 * See api/v1/editing/README.md for examples.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\DbManager\Editor\NpcProfileRuleLadder;
use Chim\Core\DbManager\Editor\ProfileStarters;
use Chim\Core\DbManager\Editor\CharacterCreation;
use Chim\Core\Entities\System\DialogueResponses;
use Chim\Core\Entities\System\LlmRequestLogBrowser;
use Chim\Core\Entities\System\NpcBiographyTemplate;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcBiographyCatalog;
use Chim\Core\Entities\System\OghmaArticle;
use Chim\Core\Entities\System\Profile;
use Chim\Core\Entities\System\ProfileSettingsPreset;
use Chim\Core\Entities\System\MemoryRecords;
use Chim\Core\Entities\System\GesturePack;
use Chim\Core\Entities\System\GestureVariantAdmin;
use Chim\Core\Entities\System\ItemDescriptionAdmin;
use Chim\Core\Entities\System\OghmaCatalogAdmin;
use Chim\Core\Entities\System\OghmaCustomTransfer;
use Chim\Core\Entities\System\OghmaLegacyReview;
use Chim\Core\Entities\System\OghmaValues;
use Chim\Core\Entities\System\LoadOrderRead;
use Chim\Core\Entities\System\LocationCatalogRead;
use Chim\Core\Entities\System\EventTypeRead;
use Chim\Core\Entities\System\HomeSummaryRead;
use Chim\Core\Entities\System\EventCalendarRead;
use Chim\Core\DbManager\Dao\RequestOutcomeReadDAO;
use Chim\Core\Entities\System\DialogueWordsRead;
use Chim\Core\Entities\System\NpcFavorite;
use Chim\Core\Entities\System\PronunciationPreview;
use Chim\Core\Entities\System\ApiKeyAdmin;
use Chim\Core\Entities\System\ApiKeyOutcomeUnknown;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\CharacterManager\BiographyGenerationRefused;
use Chim\Managers\CharacterManager\BiographyGenerator;
use Chim\Managers\CharacterManager\DynamicProfileControl;
use Chim\Managers\CharacterManager\DynamicProfileRefused;
use Chim\Managers\CharacterManager\NpcDialogueModel;
use Chim\Managers\CharacterManager\NpcProfileEvolutionRefused;
use Chim\Managers\CharacterManager\NpcProfileEvolutionReport;
use Chim\Managers\OghmaManager\NpcOghmaMap;
use Chim\Managers\OghmaManager\OghmaManager;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\EventTypeRegistry;
use Chim\Lib\RequestBody;

require_once __DIR__ . '/../../../vendor/autoload.php';

const EDIT_CONFIG_ENTITY = 'config';
const EDIT_MAX_BODY_BYTES = 1048576;
// X-Chim-Request value of the NPC editor's own Save, the only write that may lock a profile automatically.
const EDIT_NPC_MANUAL_SAVE = 'npc-manual-save';

/** @var list<string> $editPath */
$editMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$editEntity = $editPath[0] ?? null;
$editKey = array_slice($editPath, 1);

// Diagnostic generations are read before the database, so a database fault does not hide them.
// The leaf answers every outcome itself and does not open the generic editor.
if ($editEntity === 'server-logs') {
    require_once __DIR__ . '/server-logs.php';
    handleServerLogRead($editMethod, $editKey);
    return;
}

if ($editEntity === 'cost-breakdown') {
    require_once __DIR__ . '/cost-breakdown.php';
    handleCostBreakdownRead($editMethod, $editKey);
    return;
}

try {
    Database::boot();
    $editor = EntityEditor::createDefault();

    if ($editEntity === null) {
        requireEditMethod($editMethod, ['GET']);
        $entities = $editor->describeAll();
        $entities[] = describeConfigEntity();
        sendJsonResponse(200, ['entities' => $entities]);
        return;
    }

    if ($editEntity === 'quickstart') {
        require_once __DIR__ . '/quickstart.php';
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['POST']);
        if (!LocalAccess::allows($_SERVER) || !SameOriginRequest::check($_SERVER, 'quickstart')) {
            sendJsonResponse(403, ['error' => 'Open Quickstart on the local CHIM server.']);
            return;
        }
        if ($editKey !== [] || $_GET !== []) {
            throw EditError::invalid('Unknown Quickstart option.');
        }
        try {
            sendJsonResponse(200, Quickstart::run($editor, readEditBody(8192)));
        } catch (EditError $error) {
            throw $error;
        } catch (Throwable) {
            // Provider, database and key errors may contain private values.
            sendJsonResponse(502, ['error' => 'Setup failed. Check the selected services and API key.']);
        }
        return;
    }
    // The Soulgaze gallery and NPC portraits (Roleplay › Soulgaze); the leaf checks access and origin itself.
    if ($editEntity === 'gallery') {
        require_once __DIR__ . '/gallery.php';
        handleGallery($editMethod, $editKey);
        return;
    }

    // Local and global API keys have their own guarded routes, apart from the generic editor and MCP.
    if ($editEntity === 'api-keys') {
        handleApiKeyEdit($editMethod, $editKey);
        return;
    }

    // Draft pronunciation evaluation uses the native matcher, with no persistence or provider call.
    if ($editEntity === 'pronunciations') {
        header('Cache-Control: no-store');
        if ($_GET !== []) {
            throw EditError::invalid('Pronunciation preview does not accept query options.');
        }
        if ($editKey === []) {
            requireEditMethod($editMethod, ['GET']);
            sendJsonResponse(200, PronunciationPreview::catalog());
        } elseif ($editKey === ['preview']) {
            requireEditMethod($editMethod, ['POST']);
            $values = readEditBody();
            // Associative decoding otherwise turns an empty or numeric-keyed JSON object into a list.
            $document = json_decode((string) RequestBody::read(), false, 64, JSON_THROW_ON_ERROR);
            if (!is_array($document->rules ?? null)) {
                throw EditError::invalid('Pronunciation rules must be a JSON array.');
            }
            sendJsonResponse(200, PronunciationPreview::preview($values));
        } else {
            throw EditError::notFound('Unknown pronunciation path.');
        }
        return;
    }

    // Home reads a saved allowlisted summary; this must not call the status runner or disclose its diagnostic report.
    if ($editEntity === 'server' && ($editKey[0] ?? null) === 'recorded-status') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if ($editKey !== ['recorded-status'] || $_GET !== []) {
            throw EditError::invalid('Invalid recorded server status path or query options.');
        }
        sendJsonResponse(200, $editor->recordedServerStatus());
        return;
    }

    // The Assignment rules page: who rules catch, picker choices, reorder and the reviewed "Apply to existing NPCs".
    if ($editEntity === 'npc-profile-rule' && in_array($editKey, [['preview'], ['choices'], ['order'], ['apply-preview'], ['apply']], true)) {
        header('Cache-Control: no-store');
        if ($_GET !== []) {
            throw EditError::invalid('Assignment rule tools take no query options.');
        }
        $ladder = new NpcProfileRuleLadder(Database::getEntityManager()->getConnection());
        if ($editKey === ['choices']) {
            requireEditMethod($editMethod, ['GET']);
            sendJsonResponse(200, $ladder->choices());
            return;
        }
        requireEditMethod($editMethod, ['POST']);
        if (!SameOriginRequest::check($_SERVER, 'npc-profile-rules')) {
            sendJsonResponse(403, ['error' => 'invalid_origin']);
            return;
        }
        sendJsonResponse(200, match ($editKey[0]) {
            'preview' => $ladder->preview(readEditBody(16384)),
            'order' => $ladder->order(readEditBody(16384)),
            'apply-preview' => $ladder->applyPreview(readEditBody(1024)),
            'apply' => $editor->applyProfileRules(readEditBody(131072)),
        });
        return;
    }

    // Add starter profiles on the Profiles page: preview, then create or remove at the previewed revision.
    if ($editEntity === 'profile-starters') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['POST']);
        if (!in_array($editKey, [['preview'], ['create'], ['remove']], true) || $_GET !== []) {
            throw EditError::notFound('Unknown starter profile path.');
        }
        if (!SameOriginRequest::check($_SERVER, 'profile-starters')) {
            sendJsonResponse(403, ['error' => 'invalid_origin']);
            return;
        }
        $starters = new ProfileStarters(Database::getEntityManager()->getConnection());
        $body = readEditBody(1024);
        sendJsonResponse(200, match ($editKey[0]) {
            'preview' => $starters->preview($body),
            'create' => $starters->create($body),
            'remove' => $starters->remove($body),
        });
        return;
    }

    // The dedicated Rules dialog deletes only an unchanged saved rule in one conditional statement.
    if ($editEntity === 'npc-profile-rule' && ($editKey[1] ?? null) === 'reviewed') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['DELETE']);
        if (count($editKey) !== 2 || $_GET !== []) {
            throw EditError::invalid('Invalid reviewed profile rule path or query options.');
        }
        sendJsonResponse(200, $editor->deleteReviewedProfileRule($editKey[0], readEditBody()));
        return;
    }

    // Card writes compare the reviewed flag atomically and never submit a whole NPC record.
    if ($editEntity === 'npc' && ($editKey[1] ?? null) === 'favorite') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['PATCH']);
        if (count($editKey) !== 2 || $_GET !== []) {
            throw EditError::invalid('Invalid NPC favorite path or query options.');
        }
        sendJsonResponse(200, NpcFavorite::set($editKey[0], readEditBody()));
        return;
    }

    // Text never leaves the server: return only frequencies from the complete bounded sample.
    if ($editEntity === 'dialogue-words') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if ($editKey !== []) {
            throw EditError::notFound('Unknown dialogue word path.');
        }
        sendJsonResponse(200, DialogueWordsRead::read($_GET));
        return;
    }

    // One bounded snapshot of persisted Home facts. It never calls the game, a provider, or a worker.
    if ($editEntity === 'home-summary') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if ($editKey !== []) {
            throw EditError::notFound('Unknown home summary path.');
        }
        // Preserve the Player Diary's machine-local and same-origin boundary.
        $showDiary = LocalAccess::allows($_SERVER)
            && SameOriginRequest::check($_SERVER, 'home-summary');
        sendJsonResponse(200, HomeSummaryRead::read($_GET, $showDiary));
        return;
    }

    // These server-wide counts never infer playthrough ownership or read monetary amounts.
    if ($editEntity === 'request-outcomes') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if ($editKey !== []) {
            throw EditError::notFound('Unknown request outcome path.');
        }
        if ($_GET !== []) {
            throw EditError::invalid('Request outcome counts do not accept query options.');
        }
        sendJsonResponse(200, RequestOutcomeReadDAO::read());
        return;
    }

    if ($editEntity === 'event-calendar') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if ($editKey === ['export']) {
            $download = EventCalendarRead::export($_GET);
            try {
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $download['filename'] . '"');
                header('Content-Length: ' . $download['bytes']);
                header('X-Content-Type-Options: nosniff');
                header('X-CHIM-Export-Events: ' . $download['total_events']);
                header('X-CHIM-Export-Types: ' . implode(',', $download['event_types']));
                $sent = @fpassthru($download['stream']);
                if ($sent === false || $sent !== $download['bytes']) Logger::log(Logger::ERROR, 'EditApi', 'event_calendar_export_transfer_failed');
            } finally {
                fclose($download['stream']);
            }
            return;
        }
        if ($editKey === ['days']) {
            sendJsonResponse(200, EventCalendarRead::days($_GET));
            return;
        }
        if ($editKey !== [] && $editKey !== ['day']) throw EditError::notFound('Unknown event calendar path.');
        sendJsonResponse(200, EventCalendarRead::read($_GET, $editKey === ['day']));
        return;
    }

    // Group the complete selected timeline, not one page of events.
    if ($editEntity === 'event-types') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        // The reference of every event type the server knows: read-only, the same for every playthrough.
        if ($editKey === ['registry']) {
            if ($_GET !== []) {
                throw EditError::invalid('The event type reference takes no query options.');
            }
            $eventTypes = EventTypeRegistry::createDefault()->toArray();
            sendJsonResponse(200, ['items' => $eventTypes, 'total' => count($eventTypes)]);
            return;
        }
        if ($editKey !== []) {
            throw EditError::notFound('Unknown event type path.');
        }
        sendJsonResponse(200, EventTypeRead::read($_GET));
        return;
    }

    // Location ownership is enforced before counts and pages; runtime reference/marker state is never changed.
    if ($editEntity === 'location-catalog') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if ($editKey !== [] && $editKey !== ['status']) {
            throw EditError::notFound('Unknown location catalog path.');
        }
        sendJsonResponse(200, LocationCatalogRead::read($_GET, $editKey === ['status']));
        return;
    }

    // The Home viewer reads the recorded load order; it never synchronizes or edits game files.
    if ($editEntity === 'load-order') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if ($editKey !== [] && $editKey !== ['status']) {
            throw EditError::notFound('Unknown load-order path.');
        }
        sendJsonResponse(200, LoadOrderRead::read($_GET, $editKey === ['status']));
        return;
    }

    // Conversion is read-only; any later native import requires its own complete review.
    if ($editEntity === 'oghma-legacy-review') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['POST']);
        if ($editKey !== [] || $_GET !== []) {
            throw EditError::invalid('Legacy review does not accept paths or query parameters.');
        }
        sendJsonResponse(200, OghmaLegacyReview::convert(readEditBody(OghmaLegacyReview::MAX_BODY_BYTES)));
        return;
    }

    // Native authored transfers preserve kind/provenance and never replace or hide supplied articles.
    if ($editEntity === 'oghma-custom-transfer') {
        header('Cache-Control: no-store');
        if ($_GET !== []) {
            throw EditError::invalid('Authored transfers do not accept query parameters.');
        }
        if ($editKey === ['export']) {
            requireEditMethod($editMethod, ['GET']);
            sendJsonResponse(200, OghmaCustomTransfer::export());
        } elseif (in_array($editKey, [['import', 'preview'], ['import'], ['remove', 'preview'], ['remove']], true)) {
            requireEditMethod($editMethod, ['POST']);
            $body = readEditBody(OghmaCustomTransfer::MAX_BODY_BYTES);
            sendJsonResponse(200, $editKey[0] === 'import' ? OghmaCustomTransfer::import($body, count($editKey) === 1)
                : OghmaCustomTransfer::remove($body, count($editKey) === 1));
        } else {
            throw EditError::notFound('Unknown authored Oghma transfer path.');
        }
        return;
    }

    // Catalog sync accepts only the validated installed bundle, never a caller-supplied path or dataset.
    if ($editEntity === 'oghma-catalog') {
        header('Cache-Control: no-store');
        if ($_GET !== []) {
            throw EditError::invalid('Catalog administration does not accept query parameters.');
        }
        if ($editKey === ['status']) {
            requireEditMethod($editMethod, ['GET']);
            sendJsonResponse(200, OghmaCatalogAdmin::status());
        } elseif ($editKey === ['bundled', 'preview'] || $editKey === ['bundled']) {
            requireEditMethod($editMethod, ['POST']);
            sendJsonResponse(200, OghmaCatalogAdmin::bundled(readEditBody(), $editKey === ['bundled']));
        } else {
            throw EditError::notFound('Unknown Oghma catalog administration path.');
        }
        return;
    }

    // Description administration uses exact base keys and guarded custom writes; supplied catalog rows stay read-only.
    if ($editEntity === 'item-descriptions') {
        header('Cache-Control: no-store');
        if ($editKey === []) {
            requireEditMethod($editMethod, ['GET']);
            sendJsonResponse(200, ItemDescriptionAdmin::page($_GET));
        } elseif ($editKey === ['entry']) {
            requireEditMethod($editMethod, ['GET', 'PUT', 'DELETE']);
            if ($editMethod !== 'GET' && $_GET !== []) {
                throw EditError::invalid('Description writes do not accept query parameters.');
            }
            sendJsonResponse(200, ['item' => $editMethod === 'GET' ? ItemDescriptionAdmin::entry($_GET)
                : ItemDescriptionAdmin::change(readEditBody(), $editMethod === 'DELETE')]);
        } elseif ($editKey === ['export']) {
            requireEditMethod($editMethod, ['GET']);
            if ($_GET !== []) {
                throw EditError::invalid('Complete description export does not accept filters.');
            }
            sendJsonResponse(200, ItemDescriptionAdmin::export());
        } elseif (in_array($editKey, [['import', 'preview'], ['import'], ['reset', 'preview'], ['reset']], true)) {
            requireEditMethod($editMethod, ['POST']);
            if ($_GET !== []) {
                throw EditError::invalid('Description transfers do not accept query parameters.');
            }
            sendJsonResponse(200, ItemDescriptionAdmin::transfer(readEditBody(ItemDescriptionAdmin::MAX_TRANSFER_BYTES),
                count($editKey) === 1, $editKey[0] === 'reset'));
        } else {
            throw EditError::notFound('Unknown description administration path.');
        }
        return;
    }

    // The enabled switch stores your own choice for one shipped donor variant; the stock row is never changed.
    if ($editEntity === 'gesture-variants') {
        header('Cache-Control: no-store');
        if (!LocalAccess::allows($_SERVER)) {
            sendJsonResponse(403, ['error' => 'The server refused this request.']);
            return;
        }
        if (in_array($editMethod, ['POST', 'PATCH'], true) && !SameOriginRequest::check($_SERVER, 'gesture-variants')) {
            sendJsonResponse(403, ['error' => 'Open Animations on this server to change an animation.']);
            return;
        }
        if ($_GET !== []) {
            throw EditError::invalid('Animation switches do not accept query parameters.');
        }
        if ($editKey === ['packs']) {
            requireEditMethod($editMethod, ['POST']);
            sendJsonResponse(200, GesturePack::transfer(readEditBody(131072)));
        } elseif ($editKey === ['enabled']) {
            requireEditMethod($editMethod, ['PATCH']);
            sendJsonResponse(200, GestureVariantAdmin::setEnabled(readEditBody(1024)));
        } else {
            throw EditError::notFound('Unknown animation path.');
        }
        return;
    }

    // The Oghma library list: stock articles and authored entries together, each with its source (stock, custom, manual).
    if ($editEntity === 'oghma-library') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if ($editKey !== []) {
            throw EditError::notFound('Unknown Oghma library path.');
        }
        sendJsonResponse(200, OghmaArticle::library($_GET));
        return;
    }

    // This POST is a read-only draft-tag preview, never a character lookup or retrieval request.
    if ($editEntity === 'oghma-access-preview') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['POST']);
        if ($editKey !== [] || $_GET !== []) {
            throw EditError::invalid('Oghma access preview does not accept paths or query parameters.');
        }
        sendJsonResponse(200, OghmaArticle::accessPreview(readEditBody()));
        return;
    }

    // The bundled catalog is immutable and separate from authored templates or live NPCs.
    if ($editEntity === 'biography-catalog') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if ($editKey !== []) {
            throw EditError::notFound('Unknown biography catalog path.');
        }
        sendJsonResponse(200, NpcBiographyCatalog::read($_GET));
        return;
    }

    // The NPC Biographies library list: stock (bundled) biographies and saved templates together, each with its source.
    if ($editEntity === 'biography-library') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if ($editKey !== []) {
            throw EditError::notFound('Unknown biography library path.');
        }
        sendJsonResponse(200, NpcBiographyCatalog::library($_GET));
        return;
    }

    // One middle-term call over this NPC's saved biography and personality. It does not restore or write a version.
    if ($editEntity === 'npc' && count($editKey) === 3
        && $editKey[1] === EntityEditor::PROFILE_REVISIONS_PATH
        && $editKey[2] === NpcProfileEvolutionReport::PATH
    ) {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['POST']);
        if (!LocalAccess::allows($_SERVER)) {
            sendJsonResponse(403, ['error' => 'forbidden']);
            return;
        }
        if (!SameOriginRequest::check($_SERVER, NpcProfileEvolutionReport::MARKER)) {
            sendJsonResponse(403, ['error' => 'invalid_origin']);
            return;
        }
        if ($_GET !== [] || preg_match('/\A[1-9][0-9]{0,9}\z/', $editKey[0]) !== 1 || (int) $editKey[0] > 2147483647) {
            throw EditError::invalid('The evolution report takes a canonical NPC ID, an empty JSON object and no query parameters.');
        }
        if (readEditBody(1024) !== []) {
            throw EditError::invalid('The evolution report takes a canonical NPC ID, an empty JSON object and no query parameters.');
        }
        try {
            sendJsonResponse(200, (new NpcProfileEvolutionReport($editor))->report((int) $editKey[0]));
        } catch (NpcProfileEvolutionRefused $refusal) {
            sendJsonResponse(409, ['error' => $refusal->getMessage(), 'reason' => $refusal->reason]);
        } catch (EditError $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'EditApi', 'npc_profile_evolution_failed (' . $exception::class . ')');
            sendJsonResponse(502, ['error' => 'The evolution report could not be written. Nothing was stored.']);
        }
        return;
    }

    // The NPC's Oghma map: every article it can read, grouped by what opened it. Read-only. common=1 lists common
    // knowledge too; topic= returns one article as the NPC reads it.
    if ($editEntity === 'npc' && count($editKey) === 2 && $editKey[1] === NpcOghmaMap::PATH) {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $editKey[0]) !== 1 || (int) $editKey[0] > 2147483647
            || array_diff(array_keys($_GET), ['common', 'topic']) !== [] || count($_GET) > 1
            || (isset($_GET['common']) && $_GET['common'] !== '1') || (isset($_GET['topic']) && !is_string($_GET['topic']))) {
            throw EditError::invalid('The Oghma map takes a canonical NPC ID and at most common=1 or one topic.');
        }
        $characterId = (int) $editKey[0];
        if (isset($_GET['topic'])) {
            $topic = OghmaValues::canonicalTopic($_GET['topic']) ?? throw EditError::invalid('topic is not an Oghma topic.');
            $article = NpcOghmaMap::article($characterId, $topic);
            if ($article === null) {
                throw EditError::notFound('This NPC knows nothing of that topic.');
            }
            sendJsonResponse(200, ['item' => $article]);
            return;
        }
        $map = NpcOghmaMap::build($characterId, isset($_GET['common']));
        if ($map === null) {
            throw EditError::notFound('No NPC has that ID.');
        }
        sendJsonResponse(200, $map);
        return;
    }

    // Previous profile edits are listed and restored here. They are not core_npc_history and not generic CRUD.
    if ($editEntity === 'npc' && count($editKey) === 2 && $editKey[1] === EntityEditor::PROFILE_REVISIONS_PATH) {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET', 'POST']);
        if ($_GET !== []) {
            throw EditError::invalid('Profile versions do not accept query parameters.');
        }
        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $editKey[0]) !== 1 || (int) $editKey[0] > 2147483647) {
            throw EditError::invalid('Profile versions take a canonical NPC ID.');
        }
        $characterId = (int) $editKey[0];
        if ($editMethod === 'GET') {
            sendJsonResponse(200, $editor->listNpcProfileRevisions($characterId));
            return;
        }
        if (EntityEditor::profileRestoreRefusal($_SERVER) !== null) {
            sendJsonResponse(403, ['error' => 'invalid_origin']);
            return;
        }
        $body = readEditBody(4096);
        $bodyKeys = array_keys($body);
        sort($bodyKeys);
        if ($bodyKeys !== ['expected_profile_hash', 'expected_revision', 'revision_id']) {
            throw EditError::invalid('Profile restore takes exactly revision_id, expected_revision and expected_profile_hash.');
        }
        foreach (['revision_id', 'expected_revision'] as $field) {
            if (!is_int($body[$field])) {
                throw EditError::invalid($field . ' must be an integer.');
            }
        }
        if (!is_string($body['expected_profile_hash']) || preg_match('/\A[0-9a-f]{64}\z/', $body['expected_profile_hash']) !== 1) {
            throw EditError::invalid('expected_profile_hash must be the profile_hash from the list.');
        }
        sendJsonResponse(200, $editor->restoreNpcProfile(
            $characterId,
            $body['revision_id'],
            $body['expected_revision'],
            $body['expected_profile_hash']
        ));
        return;
    }

    // Application reports are read-only and never reapply a template to an existing NPC.
    if ($editEntity === 'npc' && count($editKey) === 2 && $editKey[1] === 'biography-application') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if ($_GET !== []) {
            throw EditError::invalid('Biography application reads do not accept query parameters.');
        }
        sendJsonResponse(200, ['item' => Npc::biographyApplication($editKey[0])]);
        return;
    }

    // An author asks for a biography; it may replace authored text, which Profile versions keeps.
    if ($editEntity === 'npc' && count($editKey) === 3 && $editKey[1] === 'biography' && $editKey[2] === 'generate') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET', 'POST']);
        if ($_GET !== [] || preg_match('/\A[1-9][0-9]{0,9}\z/', $editKey[0]) !== 1 || (int) $editKey[0] > 2147483647) {
            throw EditError::invalid('Biography generation takes a canonical NPC ID and no query parameters.');
        }
        // The dialog's read: the connectors, any refusal and the fields to pick. No model call.
        if ($editMethod === 'GET') {
            sendJsonResponse(200, ['item' => BiographyGenerator::options((int) $editKey[0])]);
            return;
        }
        // It spends a model call, so only a page of this server may ask, like the other paid routes.
        if (!SameOriginRequest::check($_SERVER, BiographyGenerator::MARKER)) {
            sendJsonResponse(403, ['error' => 'invalid_origin']);
            return;
        }
        $body = readEditBody();
        if (array_diff(array_keys($body), ['instructions', 'connector_id', 'event_limit', 'fields']) !== []) {
            throw EditError::invalid('Biography generation takes a JSON object with at most instructions, connector_id, event_limit and fields.');
        }
        // How many recent events the model reads (the dialog's slider).
        $eventLimit = $body['event_limit'] ?? BiographyGenerator::DEFAULT_EVENTS;
        if (!is_int($eventLimit) || $eventLimit < BiographyGenerator::MIN_EVENTS || $eventLimit > BiographyGenerator::MAX_EVENTS) {
            throw EditError::invalid('event_limit must be a whole number from ' . BiographyGenerator::MIN_EVENTS . ' to ' . BiographyGenerator::MAX_EVENTS . '.');
        }
        // The fields to rewrite; absent means all of them.
        $fields = $body['fields'] ?? null;
        if ($fields !== null && (!is_array($fields) || !array_is_list($fields) || $fields === []
            || array_filter($fields, static fn (mixed $field): bool => !is_string($field)) !== []
            || array_diff($fields, BiographyGenerator::fieldColumns()) !== [] || count(array_unique($fields)) !== count($fields))) {
            throw EditError::invalid('fields must be a list of one or more of ' . implode(', ', BiographyGenerator::fieldColumns()) . '.');
        }
        // Optional custom instructions from the author; blank means none.
        $instructions = array_key_exists('instructions', $body) ? $body['instructions'] : '';
        if (!is_string($instructions) || mb_strlen($instructions = trim($instructions), 'UTF-8') > BiographyGenerator::MAX_INSTRUCTIONS_CHARACTERS) {
            throw EditError::invalid('instructions must be text of at most ' . BiographyGenerator::MAX_INSTRUCTIONS_CHARACTERS . ' characters.');
        }
        // Optional LLM connector the author picked; null or absent uses the default (large background model).
        $connectorId = $body['connector_id'] ?? null;
        if ($connectorId !== null && (!is_int($connectorId)
            || !in_array($connectorId, array_column(BiographyGenerator::connectorChoices(), 'id'), true))) {
            throw EditError::invalid('connector_id must be one of the LLM connectors offered for biographies, or null.');
        }
        try {
            sendJsonResponse(200, ['item' => (new BiographyGenerator())->rewrite((int) $editKey[0], $instructions === '' ? null : $instructions, $connectorId, $eventLimit, $fields)]);
        } catch (BiographyGenerationRefused $refusal) {
            $status = $refusal->reason === BiographyGenerationRefused::NOT_FOUND ? 404 : 409;
            sendJsonResponse($status, ['error' => $refusal->getMessage(), 'reason' => $refusal->reason]);
        } catch (Throwable $exception) {
            // The model or the database failed; the answer may hold generated text, so only the class is logged.
            Logger::log(Logger::ERROR, 'EditApi', 'npc_biography_generation_failed (' . $exception::class . ')');
            sendJsonResponse(502, ['error' => 'The biography could not be generated. Nothing was stored.']);
        }
        return;
    }

    // The dynamic profile's status, "Update profile now" and "Revert last update"; authored columns are never written here.
    if ($editEntity === 'npc' && in_array(count($editKey), [3, 4], true) && $editKey[1] === 'biography' && $editKey[2] === 'dynamic') {
        header('Cache-Control: no-store');
        $action = $editKey[3] ?? null;
        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $editKey[0]) !== 1 || (int) $editKey[0] > 2147483647 || $_GET !== []) {
            throw EditError::invalid('Dynamic profile routes take a canonical NPC ID and no query parameters.');
        }
        if ($action === null) {
            requireEditMethod($editMethod, ['GET']);
        } elseif ($action === 'prompts') {
            requireEditMethod($editMethod, ['GET']);
            // Whole prompts carry the NPC's recent events and summary, and are shown to any browser that reaches the server, like the API keys.
            if (!LocalAccess::allows($_SERVER)) {
                sendJsonResponse(403, ['error' => 'forbidden']);
                return;
            }
        } elseif (in_array($action, ['refresh', 'revert'], true)) {
            requireEditMethod($editMethod, ['POST']);
            // Both change the NPC, and a refresh spends model calls, so only a page of this server may ask.
            if (!SameOriginRequest::check($_SERVER, DynamicProfileControl::MARKER)) {
                sendJsonResponse(403, ['error' => 'invalid_origin']);
                return;
            }
        } else {
            throw EditError::notFound('Unknown dynamic profile path.');
        }
        $body = $action === null || $action === 'prompts' ? [] : readEditBody(1024);
        // Existing editor requests use the active game. The wheel supplies both IDs from its opening.
        $wheelRefresh = count($body) === 3 && ($body['force'] ?? null) === true
            && is_string($body['playthrough_id'] ?? null) && $body['playthrough_id'] !== ''
            && is_string($body['session_id'] ?? null) && $body['session_id'] !== '';
        if ($action === 'refresh' && !$wheelRefresh && $body !== [] && $body !== ['force' => true] && $body !== ['force' => false]) {
            throw EditError::invalid('Update profile now takes an empty JSON object, or {"force": true} to update even with few new events.');
        }
        if ($action === 'revert' && (array_keys($body) !== ['expected_revision'] || !is_string($body['expected_revision']))) {
            throw EditError::invalid('Revert takes {"expected_revision"} with the revision the page read.');
        }
        try {
            $control = new DynamicProfileControl();
            $item = match ($action) {
                null => $control->status((int) $editKey[0]),
                'prompts' => $control->prompts((int) $editKey[0]),
                'refresh' => $control->refresh((int) $editKey[0], ($body['force'] ?? false) === true,
                    $body['playthrough_id'] ?? null, $body['session_id'] ?? null),
                'revert' => $control->revert((int) $editKey[0], $body['expected_revision']),
            };
            sendJsonResponse($action === 'refresh' ? 202 : 200, ['item' => $item]);
        } catch (DynamicProfileRefused $refusal) {
            $status = $refusal->reason === DynamicProfileRefused::NOT_FOUND ? 404 : 409;
            sendJsonResponse($status, ['error' => $refusal->getMessage(), 'reason' => $refusal->reason]);
        }
        return;
    }

    // NPC list bulk tools: a preview of the exact NPCs one operation changes, then apply of that reviewed set only.
    if ($editEntity === 'npc' && ($editKey === ['bulk', 'preview'] || $editKey === ['bulk'])) {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['POST']);
        if (!SameOriginRequest::check($_SERVER, 'npc-bulk')) {
            sendJsonResponse(403, ['error' => 'invalid_origin']);
            return;
        }
        if ($_GET !== []) {
            throw EditError::invalid('NPC bulk tools do not accept query parameters.');
        }
        sendJsonResponse(200, $editor->npcBulk(readEditBody(), $editKey === ['bulk']));
        return;
    }

    // Only the game menu can initiate character creation. Web NPC editing remains available.
    if ($editEntity === 'npc' && $editKey === ['creator']) {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['POST']);
        if (!LocalAccess::allows($_SERVER) || isset($_SERVER['HTTP_ORIGIN']) || isset($_SERVER['HTTP_SEC_FETCH_MODE'])
            || $_GET !== [] || strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
            sendJsonResponse(403, ['error' => 'Open Create Character in the CHIM menu.']);
            return;
        }
        try {
            // The full catalog scan carries every armour piece and outfit the game found in its installed plugins.
            $result = CharacterCreation::menu(Database::getEntityManager()->getConnection(), $editor, readEditBody(8388608));
            sendJsonResponse(200, $result);
        } catch (EditError $error) {
            throw $error;
        } catch (Throwable $error) {
            Logger::log(Logger::ERROR, 'EditApi', 'creator_request_failed (' . $error::class . ')');
            sendJsonResponse(503, ['error' => 'Could not confirm that request. Check saved characters before retrying.']);
        }
        return;
    }
    if ($editEntity === 'npc' && (($editKey[0] ?? '') === 'import' || ($editKey === [] && $editMethod === 'POST'))) {
        throw EditError::notAllowed('Open Create Character in the CHIM menu.');
    }

    // Authored biography templates use revision guards and recoverable deletion, apart from generic CRUD.
    if ($editEntity === 'biography-template') {
        header('Cache-Control: no-store');
        if ($editMethod !== 'GET' && $_GET !== []) {
            throw EditError::invalid('Biography writes do not accept query parameters.');
        }
        if ($editKey === []) {
            requireEditMethod($editMethod, ['GET', 'POST']);
            sendJsonResponse($editMethod === 'GET' ? 200 : 201, $editMethod === 'GET'
                ? NpcBiographyTemplate::page($_GET) : ['item' => NpcBiographyTemplate::create(readEditBody(NpcBiographyTemplate::MAX_TRANSFER_BYTES))]);
        } elseif ($editKey === ['export']) {
            requireEditMethod($editMethod, ['GET']);
            if ($_GET !== []) {
                throw EditError::invalid('Complete biography export does not accept filters.');
            }
            sendJsonResponse(200, NpcBiographyTemplate::export());
        } elseif ($editKey === ['import', 'preview'] || $editKey === ['import']) {
            requireEditMethod($editMethod, ['POST']);
            sendJsonResponse($editKey === ['import'] ? 201 : 200, NpcBiographyTemplate::import(readEditBody(NpcBiographyTemplate::MAX_TRANSFER_BYTES), $editKey === ['import']));
        } elseif ($editKey === ['bulk', 'preview'] || $editKey === ['bulk']) {
            requireEditMethod($editMethod, ['POST']);
            sendJsonResponse(200, NpcBiographyTemplate::bulk(readEditBody(), $editKey === ['bulk']));
        } elseif (count($editKey) === 1) {
            requireEditMethod($editMethod, ['GET', 'PUT', 'DELETE']);
            if ($_GET !== []) {
                throw EditError::invalid('Biography detail does not accept query parameters.');
            }
            if ($editMethod === 'GET') {
                $item = NpcBiographyTemplate::read($editKey[0]);
            } else {
                $operation = $editMethod === 'DELETE' ? 'delete' : 'replace';
                $item = NpcBiographyTemplate::change($editKey[0], readEditBody(NpcBiographyTemplate::MAX_TRANSFER_BYTES), $operation);
            }
            sendJsonResponse(200, ['item' => $item]);
        } elseif (count($editKey) === 2 && $editKey[1] === 'restore') {
            requireEditMethod($editMethod, ['POST']);
            sendJsonResponse(200, ['item' => NpcBiographyTemplate::change($editKey[0], readEditBody(NpcBiographyTemplate::MAX_TRANSFER_BYTES), 'restore')]);
        } else {
            throw EditError::notFound('Unknown biography template path.');
        }
        return;
    }
    if ($editKey === ['_schema']) {
        requireEditMethod($editMethod, ['GET']);
        sendJsonResponse(200, $editEntity === EDIT_CONFIG_ENTITY ? describeConfigEntity() : $editor->describe($editEntity));
        return;
    }

    if ($editEntity === EDIT_CONFIG_ENTITY) {
        header('Cache-Control: no-store');
        handleConfigEdit($editMethod, $editKey);
        return;
    }

    // Configuration checks read saved values only; they never synthesize or contact providers.
    if ($editKey === ['_setup'] || (count($editKey) === 2 && $editKey[1] === 'readiness')) {
        requireEditMethod($editMethod, ['GET']);
        header('Cache-Control: no-store');
        sendJsonResponse(200, $editor->connectorSetup($editEntity, $editKey === ['_setup'] ? null : [$editKey[0]]));
        return;
    }

    // Named profile settings presets: list, save as new, overwrite, apply to one profile, export and import.
    if ($editEntity === 'profile-settings-preset') {
        header('Cache-Control: no-store');
        if ($editMethod !== 'GET' && $_GET !== []) {
            throw EditError::invalid('Profile preset writes do not accept query parameters.');
        }
        if ($editKey === []) {
            requireEditMethod($editMethod, ['GET', 'POST']);
            sendJsonResponse($editMethod === 'GET' ? 200 : 201, $editMethod === 'GET'
                ? ProfileSettingsPreset::catalog($_GET) : ProfileSettingsPreset::saveNew(readEditBody()));
        } elseif ($editKey === ['import']) {
            requireEditMethod($editMethod, ['POST']);
            // The envelope around the file adds a few bytes to its 256 KB limit.
            sendJsonResponse(201, ProfileSettingsPreset::import(readEditBody(ProfileSettingsPreset::MAX_IMPORT_BYTES + 1024)));
        } elseif (count($editKey) === 1) {
            requireEditMethod($editMethod, ['PUT']);
            sendJsonResponse(200, ProfileSettingsPreset::overwrite($editKey[0], readEditBody()));
        } elseif (count($editKey) === 2 && $editKey[1] === 'apply') {
            requireEditMethod($editMethod, ['POST']);
            sendJsonResponse(200, ProfileSettingsPreset::apply($editKey[0], readEditBody()));
        } elseif (count($editKey) === 2 && $editKey[1] === 'export') {
            requireEditMethod($editMethod, ['GET']);
            if ($_GET !== []) {
                throw EditError::invalid('Profile preset export does not accept query parameters.');
            }
            sendJsonResponse(200, ProfileSettingsPreset::export($editKey[0]));
        } else {
            throw EditError::notFound('Unknown profile preset path.');
        }
        return;
    }

    // Copy a saved profile override only after reviewing every destination, independent of UI paging.
    if ($editEntity === 'profile' && ($editKey[1] ?? null) === 'settings' && ($editKey[3] ?? null) === 'copy') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['POST']);
        if ($_GET !== [] || !in_array(count($editKey), [4, 5], true) || (count($editKey) === 5 && $editKey[4] !== 'preview')
            || !ctype_digit($editKey[0]) || strlen($editKey[0]) > 10) {
            throw EditError::invalid('Invalid profile setting copy path or query parameters.');
        }
        sendJsonResponse(200, Profile::copySetting((int) $editKey[0], $editKey[2], readEditBody(), count($editKey) === 4));
        return;
    }

    // A named profile's own chat connector for one chat mode: PATCH /profile/{id}/chat-mode/{mode_key}.
    if ($editEntity === 'profile' && ($editKey[1] ?? null) === 'chat-mode') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['PATCH']);
        if (count($editKey) !== 3 || !ctype_digit($editKey[0]) || strlen($editKey[0]) > 10) {
            throw EditError::notFound('Unknown profile chat mode path.');
        }
        sendJsonResponse(200, $editor->updateProfileChatConnector((int) $editKey[0], $editKey[2], readEditBody()));
        return;
    }

    // Profile and NPC settings use one-key writes so independent edits can coexist.
    // PATCH on the collection is only an allowlisted boolean pair, in one metadata update.
    if (in_array($editEntity, ['npc', 'profile'], true) && ($editKey[1] ?? null) === 'settings') {
        header('Cache-Control: no-store');
        if (count($editKey) === 2) {
            requireEditMethod($editMethod, ['GET', 'PATCH']);
            if ($editMethod === 'PATCH') {
                $editor->updateSettingPair($editEntity, [$editKey[0]], readEditBody());
            }
            sendJsonResponse(200, $editEntity === 'npc' && ($_GET['wheel'] ?? null) === '1'
                ? $editor->npcWheelSettings([$editKey[0]])
                : $editor->readSettings($editEntity, [$editKey[0]]));
        } elseif (count($editKey) === 3) {
            requireEditMethod($editMethod, ['PATCH']);
            $editor->updateSetting($editEntity, [$editKey[0]], $editKey[2], readEditBody());
            sendJsonResponse(200, $editEntity === 'npc' && ($_GET['wheel'] ?? null) === '1'
                ? $editor->npcWheelSettings([$editKey[0]])
                : $editor->readSettings($editEntity, [$editKey[0]]));
        } else {
            throw EditError::notFound('Unknown settings path.');
        }
        return;
    }

    // Ratings, replays and rating summaries of recorded replies have their own script and checks.
    if ($editEntity === 'playthrough' && ($editKey[1] ?? null) === 'responses'
        && (count($editKey) === 4 || in_array($editKey[2] ?? null, ['rating-summary', 'rating-insight'], true))) {
        require_once __DIR__ . '/reply-review.php';
        handleReplyReview($editMethod, $editKey);
        return;
    }

    // Check timeline ownership before reading a response's full prompt or payload.
    if ($editEntity === 'playthrough' && ($editKey[1] ?? null) === 'responses') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if (!in_array(count($editKey), [2, 3], true)) {
            throw EditError::notFound('Unknown response path.');
        }
        $page = DialogueResponses::page($editKey[0], $_GET, $editKey[2] ?? null)
            ?? throw EditError::notFound('Playthrough not found.');
        if (count($editKey) === 3) {
            $entry = $page['items'][0] ?? throw EditError::notFound('Response not found in this playthrough.');
            $item = $editor->read('llm-request-log', [$entry['log_id']]);
            $item['id'] = $entry['log_id'];
            sendJsonResponse(200, ['playthrough_id' => $page['playthrough_id'], 'item' => $item, 'dialogue' => $entry]);
        } else {
            sendJsonResponse(200, $page);
        }
        return;
    }

    // Named NPC lookup for the memory timeline. The playthrough must exist; the catalog search is bounded.
    if ($editEntity === 'playthrough' && ($editKey[1] ?? null) === 'memory-characters') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if (count($editKey) !== 2) {
            throw EditError::notFound('Unknown memory character path.');
        }
        $characters = MemoryRecords::characters($editKey[0], $_GET)
            ?? throw EditError::notFound('Playthrough not found.');
        sendJsonResponse(200, $characters);
        return;
    }

    // Digest versions live on the current NPC row, so only the active playthrough may read or edit them.
    if ($editEntity === 'playthrough' && ($editKey[1] ?? null) === 'memory-digests') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET', 'POST', 'PATCH', 'DELETE']);
        if (count($editKey) !== 3) {
            throw EditError::notFound('Unknown memory digest path.');
        }
        if ($editMethod !== 'GET' && MemoryRecords::editOriginRefusal($_SERVER) !== null) {
            sendJsonResponse(403, ['error' => 'invalid_origin']);
            return;
        }
        if ($_GET !== []) {
            throw new InvalidArgumentException('Memory digest requests take no query options.');
        }
        if ($editMethod === 'POST') {
            $digests = MemoryRecords::createInitialDigest($editKey[0], $editKey[2], readEditBody(MemoryRecords::MAX_BODY_BYTES));
        } elseif ($editMethod === 'PATCH') {
            $digests = MemoryRecords::replaceLatestDigest($editKey[0], $editKey[2], readEditBody(MemoryRecords::MAX_BODY_BYTES));
        } elseif ($editMethod === 'DELETE') {
            $digests = MemoryRecords::clearLatestDigest($editKey[0], $editKey[2], readEditBody(MemoryRecords::MAX_BODY_BYTES));
        } else {
            $digests = MemoryRecords::digests($editKey[0], $editKey[2]);
        }
        if ($digests === null) {
            throw EditError::notFound('Playthrough not found.');
        }
        sendJsonResponse(200, $digests);
        return;
    }

    // Origin and retained recall evidence. This never reports prompt inclusion.
    if ($editEntity === 'playthrough' && ($editKey[1] ?? null) === 'memory-evidence') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if (count($editKey) !== 3) {
            throw EditError::notFound('Unknown memory evidence path.');
        }
        $evidence = MemoryRecords::evidence($editKey[0], $editKey[2], $_GET)
            ?? throw EditError::notFound('Playthrough not found.');
        sendJsonResponse(200, $evidence);
        return;
    }

    // Stored looks of NPCs and places (Roleplay › Soulgaze); the leaf checks access, origin and revisions itself.
    if ($editEntity === 'playthrough' && ($editKey[1] ?? null) === 'looks') {
        require_once __DIR__ . '/vision-looks.php';
        handleVisionLooks($editMethod, $editKey);
        return;
    }

    // What each NPC last saw from its own eyes (NpcPerception), read-only, for the Soulgaze page.
    if ($editEntity === 'playthrough' && ($editKey[1] ?? null) === 'perception') {
        require_once __DIR__ . '/vision-looks.php';
        handleNpcPerceptionList($editMethod, $editKey);
        return;
    }

    // Memory inspection reads only the selected timeline and ownership filters; it never invokes workers.
    if ($editEntity === 'playthrough' && ($editKey[1] ?? null) === 'memories') {
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if (!in_array(count($editKey), [2, 3], true)) {
            throw EditError::notFound('Unknown memory record path.');
        }
        $result = MemoryRecords::read($editKey[0], $_GET, $editKey[2] ?? null)
            ?? throw EditError::notFound('Playthrough not found.');
        if (count($editKey) === 3 && $result['item'] === null) {
            throw EditError::notFound('Memory not found within these timeline and owner filters.');
        }
        sendJsonResponse(200, $result);
        return;
    }

    // The player background has its own revision-checked route, also on an entity that is otherwise read-only.
    if (count($editKey) === 2 && $editKey[1] === EntityEditor::BACKGROUND_PATH && $editor->hasPlayerBackground($editEntity)) {
        requireEditMethod($editMethod, ['GET', 'PUT']);
        if ($editMethod === 'GET') {
            sendJsonResponse(200, ['item' => $editor->readPlayerBackground($editEntity, [$editKey[0]])]);
        } else {
            sendJsonResponse(200, $editor->updatePlayerBackground($editEntity, [$editKey[0]], readEditBody()));
        }
        return;
    }

    // An NPC's sentiments toward the player in a playthrough.
    if (count($editKey) >= 2 && $editKey[1] === EntityEditor::SENTIMENTS_PATH && $editor->hasSentiments($editEntity)) {
        if (count($editKey) === 4 && ($editKey[3] ?? null) === EntityEditor::PLAYER_SENTIMENTS_PATH) {
            handlePlayerSentiments($editor, $editEntity, $editMethod, $editKey);
            return;
        }
        if (count($editKey) === 4 && ($editKey[3] ?? null) === EntityEditor::SENTIMENTS_REPORT_PATH) {
            handleSentimentsReport($editor, $editEntity, $editMethod, $editKey);
            return;
        }
        if (count($editKey) === 4 && ($editKey[3] ?? null) === EntityEditor::SENTIMENTS_RECALCULATION_PATH) {
            handleSentimentsRecalculation($editor, $editEntity, $editMethod, $editKey);
            return;
        }
        throw EditError::notFound('Only the player sentiments of an NPC are addressed under ' . EntityEditor::SENTIMENTS_PATH . '.');
    }

    // Roleplay's global request views use a bounded metadata projection; full payloads are read only on demand.
    if ($editEntity === 'llm-request-log' && ($editKey[0] ?? null) === 'roleplay') {
        if (count($editKey) === 3 && $editKey[2] === 'explanation') {
            require_once __DIR__ . '/reply-review.php';
            handleGlobalReplyExplanation($editMethod, $editKey[1]);
            return;
        }
        header('Cache-Control: no-store');
        requireEditMethod($editMethod, ['GET']);
        if ($editKey === ['roleplay', 'purposes']) {
            if ($_GET !== []) {
                throw EditError::invalid('Purpose options do not accept query parameters.');
            }
            sendJsonResponse(200, LlmRequestLogBrowser::purposeOptions());
        } elseif ($editKey === ['roleplay']) {
            sendJsonResponse(200, LlmRequestLogBrowser::page($_GET));
        } elseif (count($editKey) === 2 && preg_match('/\A[1-9][0-9]{0,18}\z/', $editKey[1]) === 1
            && filter_var($editKey[1], FILTER_VALIDATE_INT) !== false) {
            if ($_GET !== []) {
                throw EditError::invalid('Request log details do not accept query parameters.');
            }
            $item = $editor->read('llm-request-log', [$editKey[1]]);
            $item['id'] = $editKey[1];
            sendJsonResponse(200, ['item' => $item]);
        } else {
            throw EditError::notFound('Unknown roleplay request-log path.');
        }
        return;
    }

    if ($editKey === []) {
        requireEditMethod($editMethod, ['GET', 'POST']);
        if ($editMethod === 'GET') {
            sendJsonResponse(200, ['entity' => $editEntity] + $editor->list($editEntity, $_GET));
        } else {
            sendJsonResponse(201, ['item' => $editor->create($editEntity, readEditBody())]);
        }
        return;
    }

    requireEditMethod($editMethod, ['GET', 'PATCH', 'DELETE']);
    if ($editMethod === 'GET') {
        $result = ['item' => $editor->read($editEntity, $editKey)];
        if ($editEntity === 'npc') {
            // Keep automatic tags outside the editable record and off list reads.
            $result['catalog_tags'] = OghmaManager::readerOf((int) $result['item']['character_id'], null)['tags'];
        }
        sendJsonResponse(200, $result);
    } elseif ($editMethod === 'PATCH') {
        // Only a marked NPC save from this server's own page reads the lock setting; other PATCH callers, MCP included, never do.
        $manualNpcSave = $editEntity === 'npc' && ($_SERVER['HTTP_X_CHIM_REQUEST'] ?? null) === EDIT_NPC_MANUAL_SAVE;
        if ($manualNpcSave && !SameOriginRequest::check($_SERVER, EDIT_NPC_MANUAL_SAVE)) {
            sendJsonResponse(403, ['error' => 'invalid_origin']);
            return;
        }
        $values = readEditBody();
        $item = $editor->update($editEntity, $editKey, $values);
        if ($editEntity === 'npc' && ($_GET['wheel'] ?? null) === '1') {
            sendJsonResponse(200, $editor->npcWheelSettings($editKey));
            return;
        }
        $result = ['item' => $item];
        if ($editEntity === 'npc' && array_key_exists('expected_profile_hash', $values)) {
            $result['profile_hash'] = \Chim\Core\Entities\System\NpcProfileRevision::hash($item);
        }
        sendJsonResponse(200, $result);
    } else {
        $editor->delete($editEntity, $editKey);
        sendJsonResponse(200, ['deleted' => true]);
    }
} catch (EditError $exception) {
    sendJsonResponse($exception->getStatus(), ['error' => $exception->getMessage()]);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    $safeDetails = $editEntity === EDIT_CONFIG_ENTITY || ($editKey[1] ?? null) === 'settings';
    $failure = $safeDetails ? 'settings_edit_failed (' . $exception::class . ')' : $exception->getMessage();
    if ($editEntity === 'biography-template') {
        $failure = 'biography_template_edit_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'profile-settings-preset') {
        $failure = 'profile_settings_preset_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'profile-starters') {
        $failure = 'profile_starters_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'oghma-access-preview') {
        $failure = 'oghma_access_preview_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'oghma-catalog') {
        $failure = 'oghma_catalog_admin_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'oghma-custom-transfer') {
        $failure = 'oghma_custom_transfer_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'oghma-legacy-review') {
        $failure = 'oghma_legacy_review_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'gesture-variants') {
        $failure = 'gesture_variant_enabled_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'load-order') {
        $failure = 'load_order_read_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'location-catalog') {
        $failure = 'location_catalog_read_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'event-types') {
        $failure = 'event_type_read_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'home-summary') {
        $failure = 'home_summary_read_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'event-calendar') {
        $failure = 'event_calendar_read_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'request-outcomes') {
        $failure = 'request_outcome_read_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'dialogue-words') {
        $failure = 'dialogue_words_read_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'server' && ($editKey[0] ?? null) === 'recorded-status') {
        $failure = 'recorded_server_read_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'pronunciations') {
        $failure = 'pronunciation_preview_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'npc' && ($editKey[1] ?? null) === 'favorite') {
        $failure = 'npc_favorite_write_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'npc' && ($editKey[1] ?? null) === EntityEditor::PROFILE_REVISIONS_PATH
        && ($editKey[2] ?? null) === NpcProfileEvolutionReport::PATH
    ) {
        $failure = 'npc_profile_evolution_failed (' . $exception::class . ')';
    } elseif ($editEntity === 'npc' && ($editKey[1] ?? null) === EntityEditor::PROFILE_REVISIONS_PATH) {
        $failure = 'npc_profile_revision_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'playthrough' && ($editKey[1] ?? null) === 'memories') {
        $failure = 'memory_record_read_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'playthrough' && ($editKey[1] ?? null) === 'memory-characters') {
        $failure = 'memory_character_read_failed (' . $exception::class . ')';
    }
    if ($editEntity === 'playthrough' && ($editKey[1] ?? null) === 'memory-digests') {
        $digestAction = 'memory_digest_read_failed';
        if ($editMethod === 'POST') {
            $digestAction = 'memory_digest_create_failed';
        } elseif ($editMethod === 'PATCH') {
            $digestAction = 'memory_digest_edit_failed';
        } elseif ($editMethod === 'DELETE') {
            $digestAction = 'memory_digest_clear_failed';
        }
        $failure = $digestAction . ' (' . $exception::class . ')';
    }
    if ($editEntity === 'playthrough' && ($editKey[1] ?? null) === 'memory-evidence') {
        $failure = 'memory_evidence_read_failed (' . $exception::class . ')';
    }
    Logger::log(Logger::ERROR, 'EditApi', $failure);
    sendJsonResponse(500, ['error' => 'The edit could not be completed.']);
}

/**
 * Reads the sentiments (trial) of one source NPC toward the player, without caching.
 *
 * GET only, no query parameters. A database failure is logged by exception class only.
 *
 * @param list<string> $key
 */
function handlePlayerSentiments(EntityEditor $editor, string $entity, string $method, array $key): void
{
    header('Cache-Control: no-store');
    requireEditMethod($method, ['GET']);
    try {
        $answer = $editor->readPlayerSentiments($entity, $key, $_GET);
    } catch (EditError $exception) {
        throw $exception;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'player_sentiments_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The sentiments toward the player could not be read.']);
        return;
    }

    sendJsonResponse(200, $answer);
}

/**
 * Answers the detailed sentiment report of one NPC toward the player as an HTML page (never cached).
 *
 * GET reads only the reply cache and asks no model. POST {"confirm": true} also asks the model for missing answers
 * and must be same-origin with X-Chim-Request sentiments-report, checked before the body is read.
 * X-Chim-Sentiment-Uncached tells how many evaluations the report could not include (with "+" when at least).
 * The page is self-contained, escapes every text and runs no script. A failure is logged by exception class only.
 *
 * @param list<string> $key
 */
function handleSentimentsReport(EntityEditor $editor, string $entity, string $method, array $key): void
{
    header('Cache-Control: no-store');
    requireEditMethod($method, ['GET', 'POST']);
    if ($_GET !== []) {
        throw EditError::invalid('The report does not accept query parameters.');
    }
    $originRefusal = EntityEditor::sentimentsReportRefusal($_SERVER, $method);
    if ($originRefusal !== null) {
        sendJsonResponse(403, ['error' => $originRefusal]);
        return;
    }
    $values = $method === 'POST' ? readEditBody() : [];
    if ($method === 'POST') {
        set_time_limit(600);
    }
    try {
        $answer = $editor->sentimentsReport($entity, $key, $method, $values);
    } catch (EditError $exception) {
        throw $exception;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'sentiments_report_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The sentiment report could not be built.']);
        return;
    }

    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");
    header('X-Content-Type-Options: nosniff');
    header('X-Chim-Sentiment-Uncached: ' . $answer['uncached'] . ($answer['complete'] ? '' : '+'));
    header('X-Chim-Sentiment-Requests: ' . $answer['requests']);
    echo $answer['html'];
}

/**
 * Estimates, queues or cancels the recalculation of the sentiments of one NPC toward the player.
 *
 * GET needs no marker and asks no model. POST ({"confirm": true}) and DELETE must be same-origin with
 * X-Chim-Request sentiments-recalculation, checked before the body is read. Answers are never
 * cached. A database failure is logged by exception class only.
 *
 * @param list<string> $key
 */
function handleSentimentsRecalculation(EntityEditor $editor, string $entity, string $method, array $key): void
{
    header('Cache-Control: no-store');
    requireEditMethod($method, ['GET', 'POST', 'DELETE']);
    if ($_GET !== []) {
        throw EditError::invalid('The recalculation does not accept query parameters.');
    }
    $originRefusal = EntityEditor::sentimentsRecalculationRefusal($_SERVER, $method);
    if ($originRefusal !== null) {
        sendJsonResponse(403, ['error' => $originRefusal]);
        return;
    }
    $values = $method === 'POST' ? readEditBody() : [];
    try {
        $answer = $editor->sentimentsRecalculation($entity, $key, $method, $values);
    } catch (EditError $exception) {
        throw $exception;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'sentiments_recalculation_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The recalculation could not be estimated, queued or cancelled. A change may or may not have been stored.']);
        return;
    }

    sendJsonResponse(200, $answer);
}

/**
 * Serves /edit/api-keys: badge overview and detail, local create/rename/replace and the previewed source switch.
 *
 * Any browser that reaches the server may use it
 * (LocalAccess); every write must also come from a page of this server
 * (SameOriginRequest, X-Chim-Request: api-keys). Answers are never cached and
 * never hold a secret or masked secret. Other failures are logged by
 * exception class only.
 *
 * @param list<string> $key
 */
function handleApiKeyEdit(string $method, array $key): void
{
    header('Cache-Control: no-store');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    if ($method !== 'GET' && !SameOriginRequest::check($_SERVER, ApiKeyAdmin::MARKER)) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    if ($_GET !== []) {
        throw EditError::invalid('API key routes take no query options.');
    }
    $isBadge = ($key[0] ?? null) === 'badges' && count($key) >= 2;
    try {
        if ($key === []) {
            requireEditMethod($method, ['GET']);
            sendJsonResponse(200, ApiKeyAdmin::overview());
        } elseif ($key === ['badges']) {
            requireEditMethod($method, ['POST']);
            sendJsonResponse(201, ApiKeyAdmin::create(readEditBody(ApiKeyAdmin::MAX_BODY_BYTES)));
        } elseif ($isBadge && count($key) === 2) {
            requireEditMethod($method, ['GET', 'PATCH']);
            sendJsonResponse(200, $method === 'GET' ? ApiKeyAdmin::read($key[1])
                : ApiKeyAdmin::update($key[1], readEditBody(ApiKeyAdmin::MAX_BODY_BYTES)));
        } elseif ($isBadge && count($key) === 3 && $key[2] === 'source') {
            requireEditMethod($method, ['POST']);
            sendJsonResponse(200, ApiKeyAdmin::switchSource($key[1], readEditBody(ApiKeyAdmin::MAX_BODY_BYTES)));
        } elseif ($isBadge && count($key) === 4 && $key[2] === 'source' && $key[3] === 'preview') {
            requireEditMethod($method, ['POST']);
            sendJsonResponse(200, ApiKeyAdmin::preview($key[1], readEditBody(ApiKeyAdmin::MAX_BODY_BYTES)));
        } else {
            throw EditError::notFound('Unknown API key path.');
        }
    } catch (EditError|JsonException|InvalidArgumentException $exception) {
        throw $exception;
    } catch (ApiKeyOutcomeUnknown $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'api_key_link_outcome_unknown');
        sendJsonResponse(500, ['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        // Database messages can quote a submitted value, so only the class is logged.
        Logger::log(Logger::ERROR, 'EditApi', 'api_key_edit_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The API key change could not be completed. It may or may not have been stored; reload before trying again.']);
    }
}

/**
 * Handles the configuration settings, which are listed and changed but never created or deleted.
 *
 * @param list<string> $key
 */
function handleConfigEdit(string $method, array $key): void
{
    $manager = new ConfigManager();
    if ($key === []) {
        requireEditMethod($method, ['GET', 'PATCH']);
        if ($method === 'PATCH') {
            try {
                $manager->setBooleanPair(readEditBody());
            } catch (DomainException $exception) {
                throw EditError::conflict($exception->getMessage());
            }
        }
        $items = array_map(
            static fn (array $definition): array => configItem($manager, $definition),
            $manager->definitions()
        );
        sendJsonResponse(200, [
            'entity' => EDIT_CONFIG_ENTITY,
            'items' => $items,
            'total' => count($items),
            'limit' => count($items),
            'offset' => 0,
            'connectors' => EntityEditor::createDefault()->globalConnectors(),
            'choices' => EntityEditor::createDefault()->globalConnectorChoices() + [
                // Named profiles only: the NPC defaults row cannot be the follower profile.
                ConfigManager::FOLLOWER_PROFILE_ID => Database::getEntityManager()->getConnection()->fetchAllAssociative(
                    'SELECT id, label FROM core_profiles WHERE settings_role IS NULL ORDER BY label, id'
                ),
            ],
            'llm_routing' => EntityEditor::createDefault()->llmRouting(),
            // The NPC defaults profile, edited at /profile/{id}/settings/{key}.
            'npc_defaults_profile_id' => $manager->npcDefaultsProfileId(),
            'player_provider_settings' => null,
        ]);
        return;
    }
    if (count($key) !== 1) {
        throw EditError::invalid('A setting is addressed as /config/{key}.');
    }

    requireEditMethod($method, ['GET', 'PATCH']);
    // Dotted keys, such as context.max_events; the old UPPER_SNAKE names are still accepted.
    try {
        $settingKey = ConfigManager::normalizeKey($key[0]);
    } catch (InvalidArgumentException) {
        throw EditError::notFound("Unknown configuration key '{$key[0]}'.");
    }
    $definition = null;
    foreach ($manager->definitions() as $candidate) {
        if ($candidate['key'] === $settingKey) {
            $definition = $candidate;
        }
    }
    if ($definition === null) {
        throw EditError::notFound("Unknown configuration key '{$key[0]}'.");
    }

    if ($method === 'PATCH') {
        $body = readEditBody();
        $present = $body['present'] ?? true;
        $expected = $body['expected'] ?? null;
        if (!is_bool($present) || ($present && !array_key_exists('value', $body))
            || ($expected !== null && (!is_array($expected) || !is_bool($expected['present'] ?? null)))
            || ((!$present || in_array($settingKey, [...ConfigManager::LLM_ROUTING_KEYS, ConfigManager::CONVERSATION_MODE], true)) && $expected === null)) {
            throw EditError::invalid('Supply the new value or inherit, and the previous presence and value when checking for changes.');
        }
        try {
            $manager->set($settingKey, $body['value'] ?? null, $expected, $present);
        } catch (DomainException $exception) {
            throw EditError::conflict($exception->getMessage());
        }
    }

    $response = ['item' => configItem($manager, $definition), 'connectors' => EntityEditor::createDefault()->globalConnectors()];
    if ($settingKey === ConfigManager::CONVERSATION_MODE) {
        // The game's mode menu: every chat mode's key, name, icon and colour, in list order. Rotate is not listed.
        $response['modes'] = NpcDialogueModel::modeList();
    }
    sendJsonResponse(200, $response);
}

/**
 * Builds the record returned for one setting: its effective value next to its default.
 *
 * @param array{key: string, group: string, type: string, default: mixed, scopes: list<string>, json_schema: array<string, mixed>} $definition
 * @return array{key: string, value: mixed, default: mixed, type: string, group: string, scopes: list<string>}
 */
function configItem(ConfigManager $manager, array $definition): array
{
    $setting = $manager->explain($definition['key']);
    return [
        'key' => $definition['key'],
        'value' => $setting['value'],
        'source' => $setting['source'],
        'default' => $definition['default'],
        'type' => $definition['type'],
        'group' => $definition['group'],
        'scopes' => $definition['scopes'],
    ];
}

/**
 * Describes the configuration in the same shape as the database entities, plus each setting's own schema.
 *
 * @return array<string, mixed>
 */
function describeConfigEntity(): array
{
    $field = static fn (string $name, string $type, bool $updatable): array => [
        'name' => $name,
        'type' => $type,
        'db_type' => null,
        'nullable' => false,
        'key' => $name === 'key',
        'generated' => false,
        'required_on_create' => false,
        'writable_on_create' => false,
        'writable_on_update' => $updatable,
        'write_only' => false,
    ];

    return [
        'name' => EDIT_CONFIG_ENTITY,
        'label' => 'Configuration',
        'description' => 'Global settings, with dotted keys grouped by their first part. Each setting has a fixed key; '
            . 'only its value can change. The accepted values of each setting are in settings[].json_schema. '
            . 'A setting whose scopes include "profile" or "npc" may also be overridden in the "settings" object '
            . 'of a profile\'s or an NPC\'s metadata.',
        'operations' => ['list', 'read', 'update'],
        'key' => ['key'],
        'fields' => [
            $field('key', 'string', false),
            $field('value', 'json', true),
            $field('default', 'json', false),
            $field('type', 'string', false),
            $field('group', 'string', false),
            $field('scopes', 'json', false),
        ],
        'json_schema' => [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'title' => EDIT_CONFIG_ENTITY,
            'type' => 'object',
            'properties' => [
                'key' => ['type' => 'string', 'readOnly' => true],
                'value' => new stdClass(),
                'default' => ['readOnly' => true],
                'type' => ['type' => 'string', 'readOnly' => true],
                'group' => ['type' => 'string', 'readOnly' => true],
                'scopes' => ['type' => 'array', 'items' => ['type' => 'string'], 'readOnly' => true],
            ],
            'required' => ['value'],
        ],
        'settings' => (new ConfigManager())->definitions(),
    ];
}

/**
 * Stops the request with 405 unless it uses one of the allowed methods.
 *
 * @param list<string> $allowed
 */
function requireEditMethod(string $method, array $allowed): void
{
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        throw EditError::notAllowed('Method not allowed. Use ' . implode(' or ', $allowed) . '.');
    }
}

/**
 * Reads the request body as a JSON object of column => value.
 *
 * @return array<string, mixed>
 */
function readEditBody(int $maxBytes = EDIT_MAX_BODY_BYTES): array
{
    RequestBody::limit($maxBytes);
    $body = RequestBody::read();
    if ($body === false || $body === '' || strlen($body) > $maxBytes) {
        $limit = $maxBytes % 1048576 === 0 ? intdiv($maxBytes, 1048576) . ' MiB' : intdiv($maxBytes, 1024) . ' KiB';
        throw EditError::invalid('The request body must be a JSON object of at most ' . $limit . '.');
    }

    $values = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($values) || !str_starts_with(ltrim($body), '{')) {
        throw EditError::invalid('The request body must be a JSON object.');
    }

    return $values;
}
