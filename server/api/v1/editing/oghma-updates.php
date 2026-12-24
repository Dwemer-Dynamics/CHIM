<?php

/**
 * Serves the dynamic Oghma view of the local Control Panel: the active playthrough's appends and quest milestones.
 *
 *   GET  /api/v1/edit/oghma-updates?limit&offset&q&filter[status]&filter[topic]&filter[source]&filter[kind]   appends, newest first, with total;
 *        source quest (rule, manual, model) or gameplay (with hand-written rumors), kind knows, fact, spread, renew or
 *        learned (knows and fact; each fact lists its rumor steps and renewals); status active, pending or suppressed
 *   GET  /api/v1/edit/oghma-updates/milestones?limit&offset                     milestones, newest first
 *   GET  /api/v1/edit/oghma-updates/rumors?limit&offset&q&filter[status]&filter[source]&filter[severity]&filter[hold]
 *        rumors, one per happening, newest first, with their reach and a summary; status is a comma list of live,
 *        pending, suppressed, expired and lore (DynamicOghmaRumorAdmin::listRumors)
 *   GET  /api/v1/edit/oghma-updates/gameplay                                    Dynamic Oghma status: switches, counts,
 *        worker run and the oghma.gameplay.* settings (OghmaGameplayStatus)
 *   GET  /api/v1/edit/oghma-updates/world-state                                 the active playthrough's world state: Civil War holds,
 *        main quest, DLC, guilds and notable deaths (OghmaWorldState)
 *   POST /api/v1/edit/oghma-updates/<id>/suppress | /<id>/restore               hide or show one append again
 *   POST /api/v1/edit/oghma-updates/manual                                      add one fact by hand to the active playthrough
 *   POST /api/v1/edit/oghma-updates/rumor  {"where", "type"?, "text", "lifetime_days"?}   add a rumor by hand: a hold tag or everywhere
 *   POST /api/v1/edit/oghma-updates/<id>/extend  {"days"}                       a live rumor is told that many more game days
 *   GET  /api/v1/edit/oghma-updates/rules?q&filter[source]&filter[state]&limit&offset   the rules; source stock, plugin, custom (uploaded) or manual (form)
 *   POST /api/v1/edit/oghma-updates/rules                                       write one rule (new, or overriding a bundled one)
 *   POST /api/v1/edit/oghma-updates/rules/<rule id>/disable | /enable           turn a rule off or on
 *   DELETE /api/v1/edit/oghma-updates/rules/<rule id>                           delete an authored rule or override
 *   GET  /api/v1/edit/oghma-updates/rules/choices                               what the rule form offers: topics, quests, characters, holds
 *   GET  /api/v1/edit/oghma-updates/rules/export                                every authored rule as one file
 *   POST /api/v1/edit/oghma-updates/rules/import  {"document", "preview", "replace_manual"?}  check (preview) or store an uploaded file, all or none;
 *        rules you typed (Manual) are kept unless replace_manual is true
 *
 * Reads are local or web-server authenticated. Writes also need the
 * same-page marker X-Chim-Request: oghma-updates and a JSON body. An
 * append's text and tags are never edited here; only its status changes.
 * The bundled rule package is never changed; authored rules live beside it
 * (DynamicOghmaAdmin).
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\OghmaUpdateDAO;
use Chim\Core\DbManager\Dao\QuestMilestoneDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\OghmaValues;
use Chim\Lib\LocalAccess;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\OghmaManager\DynamicOghmaAdmin;
use Chim\Managers\OghmaManager\DynamicOghmaRumorAdmin;
use Chim\Managers\OghmaManager\OghmaGameplayRules;
use Chim\Managers\OghmaManager\OghmaGameplayStatus;
use Chim\Managers\OghmaManager\OghmaWorldState;
use Chim\Managers\OghmaManager\RumorSeverity;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    return;
}

/**
 * Answers one dynamic Oghma request. It never throws.
 */
function handleOghmaUpdatesEdit(string $method, string $operation): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }

    if ($operation === 'manual' || $operation === 'rules' || str_starts_with($operation, 'rules/') || $operation === 'rumor'
        || preg_match('#\A\d{1,18}/extend\z#', $operation) === 1) {
        handleOghmaUpdateAuthoring($method, $operation);
        return;
    }

    if ($operation === 'gameplay' || $operation === 'world-state') {
        if ($method !== 'GET') {
            header('Allow: GET');
            sendJsonResponse(405, ['error' => 'Method not allowed.']);
            return;
        }
        if ($_GET !== []) {
            sendJsonResponse(400, ['error' => 'This status takes no options.']);
            return;
        }
        $world = $operation === 'world-state';
        try {
            Database::boot();
            sendJsonResponse(200, $world ? OghmaWorldState::describe() : OghmaGameplayStatus::describe());
        } catch (Throwable $exception) {
            \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'OghmaUpdatesApi', 'Reading ' . ($world ? 'the world state' : 'Dynamic Oghma status') . ' failed (' . $exception::class . ')');
            sendJsonResponse(503, ['error' => ($world ? 'World State' : 'Dynamic Oghma') . ' is temporarily unavailable.']);
        }
        return;
    }

    if (preg_match('#\A(\d{1,18})/(suppress|restore)\z#', $operation, $match) === 1) {
        if ($method !== 'POST') {
            header('Allow: POST');
            sendJsonResponse(405, ['error' => 'Method not allowed.']);
            return;
        }
        if (!SameOriginRequest::check($_SERVER, 'oghma-updates') || $_GET !== []) {
            sendJsonResponse(400, ['error' => 'Send this change from the Oghma page.']);
            return;
        }
        try {
            Database::boot();
            $changed = OghmaUpdateDAO::setStatus((int) $match[1], $match[2] === 'suppress' ? OghmaUpdateDAO::STATUS_SUPPRESSED : OghmaUpdateDAO::STATUS_ACTIVE);
        } catch (Throwable $exception) {
            \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'OghmaUpdatesApi', 'Changing a Dynamic Oghma update failed (' . $exception::class . ')');
            sendJsonResponse(503, ['error' => 'Oghma updates are temporarily unavailable.']);
            return;
        }
        $changed ? sendJsonResponse(200, ['update_id' => (int) $match[1], 'status' => $match[2] === 'suppress' ? 'suppressed' : 'active'])
            : sendJsonResponse(404, ['error' => 'No such append in the active playthrough, or it waits for the rumor judge and can only be suppressed.']);
        return;
    }

    if ($operation === 'rumors') {
        if ($method !== 'GET') {
            header('Allow: GET');
            sendJsonResponse(405, ['error' => 'Method not allowed.']);
            return;
        }
        $limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
        $filters = $_GET['filter'] ?? [];
        $query = $_GET['q'] ?? null;
        $statusList = is_array($filters) && is_string($filters['status'] ?? null) ? explode(',', $filters['status']) : [];
        $source = is_array($filters) ? ($filters['source'] ?? null) : null;
        $severity = is_array($filters) ? ($filters['severity'] ?? null) : null;
        $hold = is_array($filters) ? ($filters['hold'] ?? null) : null;
        if ($limit === false || $offset === false || !is_array($filters)
            || array_diff(array_keys($filters), ['status', 'source', 'severity', 'hold']) !== []
            || array_diff(array_keys($_GET), ['limit', 'offset', 'filter', 'q']) !== []
            || (isset($filters['status']) && !is_string($filters['status']))
            || array_diff($statusList, ['live', 'pending', 'suppressed', 'expired', 'lore']) !== []
            || ($source !== null && (!is_string($source) || preg_match('/\A[a-z][a-z_]{0,31}\z/', $source) !== 1))
            || ($severity !== null && !in_array($severity, RumorSeverity::SEVERITIES, true))
            || ($hold !== null && !in_array($hold, OghmaGameplayRules::HOLD_TAGS, true))
            || ($query !== null && (!is_string($query) || mb_strlen($query, 'UTF-8') > 200))
        ) {
            sendJsonResponse(400, ['error' => 'Use supported statuses, a source, severity and hold, and a search of at most 200 characters.']);
            return;
        }
        try {
            Database::boot();
            sendJsonResponse(200, DynamicOghmaRumorAdmin::listRumors(array_values(array_unique($statusList)), $source, $severity, $hold, $query, $limit, $offset));
        } catch (Throwable $exception) {
            \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'OghmaUpdatesApi', 'Listing Dynamic Oghma rumors failed (' . $exception::class . ')');
            sendJsonResponse(503, ['error' => 'Rumors are temporarily unavailable.']);
        }
        return;
    }

    if ($operation !== '' && $operation !== 'milestones') {
        sendJsonResponse(404, ['error' => 'Not found.']);
        return;
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        sendJsonResponse(405, ['error' => 'Method not allowed.']);
        return;
    }
    $limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
    $filters = $_GET['filter'] ?? [];
    $allowed = $operation === 'milestones' ? [] : ['status', 'topic', 'source', 'kind'];
    $status = is_array($filters) ? ($filters['status'] ?? null) : null;
    $query = $operation === 'milestones' ? null : ($_GET['q'] ?? null);
    $topic = is_array($filters) ? ($filters['topic'] ?? null) : null;
    $system = is_array($filters) ? ($filters['source'] ?? null) : null;
    $kind = is_array($filters) ? ($filters['kind'] ?? null) : null;
    if ($limit === false || $offset === false || !is_array($filters)
        || array_diff(array_keys($filters), $allowed) !== []
        || array_diff(array_keys($_GET), ['limit', 'offset', 'filter', 'q']) !== []
        || ($query !== null && (!is_string($query) || mb_strlen($query, 'UTF-8') > 200))
        || ($status !== null && !in_array($status, ['active', 'suppressed', 'pending'], true))
        || ($topic !== null && (!is_string($topic) || OghmaValues::canonicalTopic($topic) === null))
        || ($system !== null && !in_array($system, ['quest', 'gameplay'], true))
        || ($kind !== null && !in_array($kind, ['knows', 'fact', 'spread', 'renew', OghmaUpdateDAO::KIND_LEARNED], true))
    ) {
        sendJsonResponse(400, ['error' => 'Use a supported status, source and kind, a valid topic and a search of at most 200 characters.']);
        return;
    }

    try {
        Database::boot();
        $page = $operation === 'milestones'
            ? QuestMilestoneDAO::listActive($limit, $offset)
            : OghmaUpdateDAO::listActive($topic === null ? null : OghmaValues::canonicalTopic($topic), $status, $limit, $offset, $system, $kind, $query);
        sendJsonResponse(200, $page);
    } catch (Throwable $exception) {
        \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'OghmaUpdatesApi', 'Listing Dynamic Oghma updates failed (' . $exception::class . ')');
        sendJsonResponse(503, ['error' => 'Oghma updates are temporarily unavailable.']);
    }
}

/**
 * Answers the authoring routes: manual facts, rules, hand-written rumors and rumor extensions. It never throws.
 */
function handleOghmaUpdateAuthoring(string $method, string $operation): void
{
    $ruleId = '[a-z0-9][a-z0-9_.-]{0,95}';
    $write = $method !== 'GET';
    if ($write && (!SameOriginRequest::check($_SERVER, 'oghma-updates') || $_GET !== [])) {
        sendJsonResponse(400, ['error' => 'Send this change from the Oghma page.']);
        return;
    }
    try {
        $body = null;
        if ($write && $method !== 'DELETE') {
            RequestBody::limit(1048576);
            $raw = RequestBody::read();
            $body = is_string($raw) && $raw !== '' ? json_decode($raw, true, 32) : null;
            if (!is_array($body)) {
                sendJsonResponse(400, ['error' => 'Send a JSON object.']);
                return;
            }
        }
        Database::boot();
        if ($operation === 'manual' && $method === 'POST') {
            sendJsonResponse(201, DynamicOghmaAdmin::addManual($body));
        } elseif ($operation === 'rumor' && $method === 'POST') {
            sendJsonResponse(201, DynamicOghmaRumorAdmin::addRumor($body));
        } elseif (preg_match('#\A(\d{1,18})/extend\z#', $operation, $match) === 1 && $method === 'POST') {
            sendJsonResponse(200, DynamicOghmaRumorAdmin::extend((int) $match[1], $body));
        } elseif ($operation === 'rules' && $method === 'GET') {
            $filters = $_GET['filter'] ?? [];
            $limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
            $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
            $source = is_array($filters) ? ($filters['source'] ?? null) : false;
            $state = is_array($filters) ? ($filters['state'] ?? null) : false;
            $query = $_GET['q'] ?? null;
            if ($limit === false || $offset === false || $source === false || array_diff(array_keys($_GET), ['q', 'filter', 'limit', 'offset']) !== []
                || ($source !== null && !in_array($source, DynamicOghmaAdmin::SOURCES, true))
                || ($state !== null && !in_array($state, ['applies', 'off', 'reached', 'waiting'], true))
                || ($query !== null && (!is_string($query) || mb_strlen($query, 'UTF-8') > 200))
            ) {
                sendJsonResponse(400, ['error' => 'Use a supported source and state, and a search of at most 200 characters.']);
                return;
            }
            sendJsonResponse(200, DynamicOghmaAdmin::listRules($query, $source, $state, $limit, $offset));
        } elseif ($operation === 'rules' && $method === 'POST') {
            sendJsonResponse(200, DynamicOghmaAdmin::saveRule($body['rule'] ?? $body));
        } elseif ($operation === 'rules/choices' && $method === 'GET') {
            if ($_GET !== []) {
                sendJsonResponse(400, ['error' => 'This list takes no options.']);
                return;
            }
            sendJsonResponse(200, DynamicOghmaAdmin::choices());
        } elseif ($operation === 'rules/export' && $method === 'GET') {
            header('Content-Disposition: attachment; filename="dynamic-oghma-rules.json"');
            sendJsonResponse(200, DynamicOghmaAdmin::export());
        } elseif ($operation === 'rules/import' && $method === 'POST') {
            sendJsonResponse(200, DynamicOghmaAdmin::import($body['document'] ?? null, ($body['preview'] ?? true) !== false, ($body['replace_manual'] ?? false) === true));
        } elseif (preg_match('#\Arules/(' . $ruleId . ')/(disable|enable)\z#', $operation, $match) === 1 && $method === 'POST') {
            sendJsonResponse(200, DynamicOghmaAdmin::setRuleStatus($match[1], $match[2] === 'enable'));
        } elseif (preg_match('#\Arules/(' . $ruleId . ')\z#', $operation, $match) === 1 && $method === 'DELETE') {
            sendJsonResponse(200, DynamicOghmaAdmin::revertRule($match[1]));
        } else {
            sendJsonResponse(404, ['error' => 'Not found.']);
        }
    } catch (InvalidArgumentException $error) {
        sendJsonResponse(400, ['error' => $error->getMessage()]);
    } catch (OutOfBoundsException $error) {
        sendJsonResponse(404, ['error' => $error->getMessage()]);
    } catch (DomainException $error) {
        // The rule store's limit carries a code; the rumor tools say why in words.
        sendJsonResponse(409, ['error' => $error->getMessage() === 'oghma_update_rule_limit' ? 'Too many authored rules.' : $error->getMessage()]);
    } catch (Throwable $error) {
        \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'OghmaManager', 'dynamic_oghma_authoring_failed (' . $error::class . ')');
        sendJsonResponse(503, ['error' => 'Oghma updates are temporarily unavailable.']);
    }
}
