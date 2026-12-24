<?php

/** Validates portable character recipes and coordinates a single placement with the current game. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Editor;

use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\DbManager\Dao\ItemDescriptionDAO;
use Chim\Core\Entities\System\ItemDescription;
use Chim\Managers\CharacterManager\CharacterCatalog;
use Chim\Managers\CharacterManager\CharacterDraft;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

final class CharacterCreation
{
    /** Accept only requests for the current game. Each mutation also requires a one-use menu approval. */
    public static function menu(Connection $db, EntityEditor $editor, array $message, ?GameRpcClient $client = null): array
    {
        $scope = PlaythroughDAO::findActiveSession();
        $operation = $message['operation'] ?? null;
        $body = $message['payload'] ?? null;
        $ticket = $message['request_id'] ?? null;
        if (!$scope || ($message['session_id'] ?? null) !== $scope['session_id']
            || ($message['playthrough_id'] ?? null) !== $scope['playthrough_id']) {
            throw EditError::conflict('Load a game and reopen Create Character.');
        }
        if (!is_string($operation) || !is_array($body) || !is_string($ticket)
            || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $ticket)) {
            throw EditError::invalid('Invalid character request.');
        }
        $catalog = CharacterCatalog::load($message['assets'] ?? null);
        $scan = $message['assets']['itemScan'] ?? null;
        $skippedPacks = $message['assets']['skippedPacks'] ?? 0;
        if (is_int($skippedPacks) && $skippedPacks > 0) {
            $catalog['skippedPacks'] = $skippedPacks;
        }
        if ($scan !== null && !in_array($operation, ['list', 'state'], true)) {
            if (!is_string($scan) || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $scan)) {
                throw EditError::invalid('Invalid item scan.');
            }
            if ($operation === 'catalog' && !$body) {
                $resolved = self::describedItems($db, $scope, $scan, $client, $catalog, $message['detected'] ?? null);
            } else {
                $snapshot = $db->fetchOne('SELECT items FROM core_creator_item_scan WHERE session_id=? AND scan_id=?',
                    [$scope['session_id'], $scan]);
                if ($snapshot === false) {
                    throw EditError::conflict('Refresh the character creator to check installed items.');
                }
                $resolved = json_decode($snapshot, true, 8, JSON_THROW_ON_ERROR);
            }
            // A scan stores {"items", "outfits"}; a row written before installed outfits were detected is a bare item map.
            $outfits = array_key_exists('outfits', $resolved) ? $resolved['outfits'] : [];
            CharacterCatalog::addDescribedItems($catalog, array_key_exists('outfits', $resolved) ? $resolved['items'] : $resolved);
            CharacterCatalog::addDetectedOutfits($catalog, $outfits);
        }
        if ($operation === 'catalog' || $operation === 'pieces') {
            CharacterCatalog::applyItemOverrides($db, $catalog);
        }
        if ($operation === 'list') {
            return ['profiles' => $db->fetchAllAssociative("SELECT n.character_id, n.canonical_name,
                c.creation_key IS NOT NULL AS placed FROM core_npc n
                LEFT JOIN core_character_creation c ON c.character_id=n.character_id
                WHERE (c.playthrough_id IS NULL OR c.playthrough_id=?)
                AND (c.character_id IS NOT NULL OR NOT EXISTS (SELECT 1 FROM core_npc_actor a WHERE a.character_id=n.character_id))
                ORDER BY c.character_id IS NULL, n.character_id DESC LIMIT 500", [$scope['playthrough_id']])];
        }
        if ($operation === 'catalog') {
            return self::browse($db, $body, $catalog);
        }
        if ($operation === 'pieces') {
            $items = self::pieces(is_array($body['ids'] ?? null) ? $body['ids'] : [], $catalog);
            return ['items' => $items, 'descriptions' => ItemDescription::forCreator(array_keys($items))];
        }
        $id = $body['id'] ?? null;
        if (!in_array($operation, ['create', 'generate'], true) && (!is_int($id) || $id <= 0)) {
            throw EditError::invalid('Choose a saved character.');
        }
        if ($operation === 'state') {
            return self::state($db, $id);
        }
        if ($operation === 'spawn') {
            return self::spawn($db, $id, ['session' => $scope['session_id'], 'request_id' => $ticket] + $body, $client, $catalog);
        }
        if (!in_array($operation, ['create', 'save', 'generate'], true)) {
            throw EditError::invalid('Unknown character operation.');
        }
        $client ??= GameRpcClient::fromConfig(require __DIR__ . '/../../../config/config.inc.php');
        $approval = $scope + ['request_id' => $ticket, 'operation' => $operation];
        try {
            $reply = $client->call('character.menu', $approval, 5000);
        } catch (GameRpcException) {
            throw EditError::conflict('The game could not confirm this request. Reopen Create Character.');
        }
        foreach ($approval as $key => $value) {
            if (($reply[$key] ?? null) !== $value) {
                throw EditError::conflict('Game approval did not match the request.');
            }
        }
        if ($operation === 'generate') {
            // Never hold a database transaction while waiting for the connector.
            if (PlaythroughDAO::findActiveSession() !== $scope) {
                throw EditError::conflict('The loaded game changed.');
            }
            $catalog = CharacterCatalog::forDraft($db, $catalog);
            $place = is_string($message['location'] ?? null) ? mb_substr($message['location'], 0, 120) : '';
            $generator = new CharacterDraft(
                descriptions: ItemDescription::forCreator(...),
                descriptionMatches: static fn (array $ids, array $terms): array => ItemDescriptionDAO::creatorMatches($db, $ids, $terms, true)
            );
            $draft = $generator->generate($body, $catalog, $place, $ticket);
            if (PlaythroughDAO::findActiveSession() !== $scope) {
                throw EditError::conflict('The loaded game changed.');
            }
            return $draft;
        }
        return $db->transactional(static function () use ($db, $scope, $operation, $editor, $id, $body, $catalog): array {
            $current = PlaythroughDAO::captureTimelineSession();
            if ($current['session_id'] !== $scope['session_id'] || $current['playthrough_id'] !== $scope['playthrough_id']) {
                throw EditError::conflict('The loaded game changed.');
            }
            if ($operation === 'save') {
                return self::save($db, $id, $body, $catalog);
            }
            CharacterCatalog::validate($body['document']['creation'] ?? null, $catalog);
            $result = $editor->importCatalogNpc($body, false, $catalog);
            return self::state($db, (int) $result['character_id']);
        });
    }

    /** Validate a standalone vanilla recipe when no installed asset snapshot was provided. */
    public static function validate(mixed $recipe, ?array $catalog = null): array
    {
        return CharacterCatalog::validate($recipe, $catalog ?? CharacterCatalog::load());
    }

    /**
     * Ask the game once per refresh. Later picker pages and drafts reuse only that session's record metadata.
     * $detected is the armour and outfits the game found in its installed plugins; it is kept with the described items.
     *
     * @return array{items: array<string, list<mixed>>, outfits: array<string, list<mixed>>}
     */
    private static function describedItems(Connection $db, array $scope, string $scan, ?GameRpcClient $client, array &$catalog,
        mixed $detected): array
    {
        $found = CharacterCatalog::detected($detected);
        $keys = ItemDescriptionDAO::creatorCandidates($db, $unavailable);
        $overflow = count($keys) > 8192;
        $keys = array_diff(array_slice($keys, 0, 8192), array_keys($catalog['items']), array_keys($found['items']));
        $items = [];
        $skipped = [];
        $skippedCount = 0;
        $deadline = hrtime(true) + 7000000000;
        try {
            foreach (array_chunk($keys, 512) as $batch) {
                $client ??= GameRpcClient::fromConfig(require __DIR__ . '/../../../config/config.inc.php');
                $reply = $client->callUntil('character.items', [
                    'session_id' => $scope['session_id'], 'playthrough_id' => $scope['playthrough_id'],
                    'scan' => $scan, 'keys' => $batch,
                ], 3000, $deadline);
                if (($reply['session_id'] ?? null) !== $scope['session_id'] || ($reply['playthrough_id'] ?? null) !== $scope['playthrough_id']
                    || ($reply['scan'] ?? null) !== $scan || !is_array($reply['items'] ?? null)
                    || array_diff_key($reply['items'], array_flip($batch))) {
                    throw EditError::conflict('The installed items changed. Refresh the creator.');
                }
                // Count every rejected key, but keep the menu response bounded. Authored keys come first.
                foreach ($batch as $key) {
                    if (isset($reply['items'][$key])) {
                        continue;
                    }
                    ++$skippedCount;
                    if (count($skipped) < 32) {
                        $reason = $reply['skipped'][$key] ?? null;
                        $skipped[$key] = is_string($reason) && strlen($reason) <= 96 && trim($reason) !== ''
                            ? $reason : 'Record missing or ineligible';
                    }
                }
                $items += $reply['items'];
            }
        } catch (GameRpcException) {
            $catalog['packs'][] = ['name' => 'Items', 'error' => 'Item check unavailable. Refresh to retry.'];
            $items = [];
            $skippedCount = 0;
            $skipped = [];
        }
        if ($skippedCount + $unavailable['count'] > 0) {
            $catalog['itemSkips'] = [
                'count' => $skippedCount + $unavailable['count'],
                'examples' => array_slice($unavailable['examples'] + $skipped, 0, 32, true),
            ];
        }
        if (PlaythroughDAO::findActiveSession() !== $scope) {
            throw EditError::conflict('The loaded game changed.');
        }
        if ($overflow) {
            $catalog['packs'][] = ['name' => 'Items', 'error' => 'Only the first 8192 installed mod records were checked.'];
        }
        if ($found['skipped'] > 0) {
            $catalog['packs'][] = ['name' => 'Items', 'error' => 'Only the first ' . count($found['items']) . ' installed armour pieces and '
                . count($found['outfits']) . ' outfits are listed.'];
        }
        $snapshot = ['items' => $items + $found['items'], 'outfits' => $found['outfits']];
        $db->executeStatement('INSERT INTO core_creator_item_scan (session_id,scan_id,items)
            VALUES (?, ?, ?) ON CONFLICT (singleton) DO UPDATE SET
                session_id=EXCLUDED.session_id, scan_id=EXCLUDED.scan_id, items=EXCLUDED.items',
            [$scope['session_id'], $scan, json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        return $snapshot;
    }

    /** Only send a bounded page of matches. Resolve descriptions for the selected piece on demand. */
    public static function browse(Connection $db, array $query, ?array $catalog = null): array
    {
        $catalog ??= CharacterCatalog::load();
        $items = $catalog['items'];
        if (isset($query['item'])) {
            $id = $query['item'];
            if (!is_string($id) || !isset($items[$id])) {
                throw EditError::invalid('Unknown item.');
            }
            [$plugin, $local] = str_contains($id, ':') ? explode(':', $id, 2) : ['skyrim.esm', $id];
            return ['description' => ItemDescription::forPrompt($plugin, '00' . $local)];
        }
        if (isset($query['q'])) {
            $q = $query['q'];
            $category = $query['category'] ?? '';
            $slot = filter_var($query['slot'] ?? -1, FILTER_VALIDATE_INT);
            if ($slot === false || $slot < -1 || $slot > 13) {
                throw EditError::invalid('Invalid apparel slot.');
            }
            $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT);
            if (!is_string($q) || strlen($q) > 160 || !is_string($category) || $offset === false || $offset < 0 || $offset > count($items)) {
                throw EditError::invalid('Invalid item search.');
            }
            $source = $query['source'] ?? '';
            if (!in_array($source, ['', 'vanilla', 'custom'], true)) {
                throw EditError::invalid('Invalid asset source.');
            }
            $needle = trim($q);
            $described = $needle === '' ? [] : ItemDescriptionDAO::creatorMatches($db, array_keys($items), [$needle], false);
            $matches = [];
            foreach ($items as $key => $item) {
                if ($source !== '' && ($source === 'custom') !== isset($item[7])) {
                    continue;
                }
                if (($slot === -1 || ($item[2] & (1 << $slot))) && ($category === '' || $item[1] === $category)
                    && (isset($described[$key]) || stripos($item[0] . ' ' . $item[5] . ' ' . $key . ' ' . ($item[6] ?? '') . ' ' . ($item[7] ?? ''), $needle) !== false)) {
                    $matches[$key] = $item;
                }
            }
            $page = array_slice($matches, $offset, 30, true);
            return ['items' => $page, 'total' => count($matches), 'descriptions' => ItemDescription::forCreator(array_keys($page))];
        }
        $locations = CharacterCatalog::locations($db);
        $pieceNames = [];
        foreach ($catalog['outfits'] as $key => [, $pieces]) {
            if (str_contains((string) $key, ':')) {
                foreach ($pieces as $piece) {
                    $pieceNames[$piece] = $items[$piece][0];
                }
            }
        }
        return ['packs' => $catalog['packs'] ?? [], 'skippedPacks' => $catalog['skippedPacks'] ?? 0,
            'itemSkips' => $catalog['itemSkips'] ?? null, 'pieceNames' => $pieceNames, 'faces' => $catalog['faces'], 'outfits' => $catalog['outfits'],
            'categories' => array_values(array_unique(array_column($items, 1))), 'locations' => $locations];
    }

    /** Resolve IDs for saved inventory and presets without sending the full catalog to the browser. */
    public static function pieces(array $ids, ?array $catalog = null): array
    {
        if (!array_is_list($ids) || count($ids) > 64 || array_filter($ids, static fn ($id) => !is_string($id))) {
            throw EditError::invalid('Invalid selection.');
        }
        return array_intersect_key(($catalog ?? CharacterCatalog::load())['items'], array_flip($ids));
    }

    /** An existing actor cannot be cloned through this editor. */
    public static function state(Connection $db, int $id): array
    {
        $row = $db->fetchAssociative('SELECT n.canonical_name, n.occupation, c.recipe, c.revision, c.creation_key, c.bound_rid,
            c.bound_session, EXISTS(SELECT 1 FROM core_npc_actor a WHERE a.character_id=n.character_id) AS linked
            FROM core_npc n LEFT JOIN core_character_creation c ON c.character_id=n.character_id WHERE n.character_id=?', [$id]);
        if (!$row) {
            throw EditError::notFound('Character no longer exists.');
        }
        $session = PlaythroughDAO::findActiveSession();
        $recipe = $row['recipe'] === null ? null : json_decode($row['recipe'], true, 16, JSON_THROW_ON_ERROR);
        $confirmed = $row['bound_session'] !== null && $row['bound_session'] === ($session['session_id'] ?? null)
            && $db->fetchOne("SELECT 1 FROM core_npc_actor WHERE plugin='' AND character_id=? AND refid=?", [$id, $row['bound_rid']]) !== false;
        // rid names the placed actor of this session for the creator's live preview; the game checks it again.
        return ['id' => $id, 'name' => $row['canonical_name'], 'occupation' => $row['occupation'], 'recipe' => $recipe,
            'revision' => (int) $row['revision'], 'locked' => $row['creation_key'] !== null,
            'linked' => (bool) $row['linked'], 'session' => $session['session_id'] ?? null,
            'confirmed' => $confirmed, 'rid' => $confirmed ? $row['bound_rid'] : null];
    }

    /** Save the physical settings separately from ordinary biography edits. Lock out concurrent placement. */
    public static function save(Connection $db, int $id, array $body, ?array $catalog = null): array
    {
        $recipe = self::validate($body['recipe'] ?? null, $catalog);
        $db->transactional(static function () use ($db, $id, $body, $recipe): void {
            $db->fetchOne('SELECT character_id FROM core_npc WHERE character_id=? FOR UPDATE', [$id]);
            $state = self::state($db, $id);
            if ($state['linked'] || $state['locked'] || ($body['revision'] ?? null) !== $state['revision']) {
                throw EditError::conflict('This profile changed or has an actor. Reload before editing.');
            }
            $db->executeStatement('INSERT INTO core_character_creation (character_id, recipe) VALUES (?, ?)
                ON CONFLICT (character_id) DO UPDATE SET recipe=EXCLUDED.recipe, revision=core_character_creation.revision+1',
                [$id, $recipe], [1 => Types::JSON]);
        });
        return self::state($db, $id);
    }

    /** Persist the token before contacting Skyrim. An uncertain reply never gets a new token. */
    public static function spawn(
        Connection $db,
        int $id,
        array $body,
        ?GameRpcClient $client = null,
        ?array $catalog = null
    ): array {
        $client ??= GameRpcClient::fromConfig(require __DIR__ . '/../../../config/config.inc.php');
        $catalog ??= CharacterCatalog::load();
        $params = $db->transactional(static function () use ($db, $id, $body, $catalog): array {
            $scope = PlaythroughDAO::captureTimelineSession();
            if (!$scope['playthrough_id'] || !$scope['session_id'] || ($body['session'] ?? null) !== $scope['session_id']) {
                throw EditError::conflict('Load a game and reopen the creator.');
            }
            $db->fetchOne('SELECT character_id FROM core_npc WHERE character_id=? FOR UPDATE', [$id]);
            $state = self::state($db, $id);
            if (!$state['recipe'] || ($body['revision'] ?? null) !== $state['revision'] || ($body['name'] ?? null) !== $state['name']
                || ($state['linked'] && !$state['locked']) || strlen($state['name']) > 240 || trim($state['name']) === '') {
                throw EditError::conflict('Check the name and reload the saved character before spawning.');
            }
            $recipe = CharacterCatalog::validate($state['recipe'], $catalog);
            // External variants are explicit plugin-local keys. Keep the numeric wire format for bundled bases.
            $variant = $catalog['faces'][$recipe['face']][6][$recipe['protection']] ?? null;
            $base = $variant ?? (0x900 + 3 * array_search($recipe['face'], array_map('strval', array_keys($catalog['faces'])), true)
                + array_search($recipe['protection'], ['normal', 'protected', 'essential'], true));
            $local = $variant === null ? sprintf('%08X', $base) : '00' . substr($variant, -6);
            $scope = array_intersect_key($scope, array_flip(['playthrough_id', 'session_id']));
            foreach (['location', 'destination'] as $field) {
                if ($recipe[$field] !== null) {
                    if (!$db->fetchOne("SELECT 1 FROM core_location WHERE kind='game' AND lower(plugin)='skyrim.esm'
                        AND playthrough_id IS NULL AND upper(baseid)=?", [$recipe[$field]])) {
                        throw EditError::invalid('Location unavailable. Choose another marker.');
                    }
                    $recipe[$field] = ['plugin' => 'Skyrim.esm', 'baseid' => $recipe[$field]];
                }
            }
            $placement = $db->fetchAssociative('UPDATE core_character_creation SET
                creation_key=COALESCE(creation_key,gen_random_uuid()), playthrough_id=?, base_formid=?,
                requested_session=COALESCE(requested_session,?), revision=revision+1,
                spawn_name=COALESCE(spawn_name,?) WHERE character_id=? AND (playthrough_id IS NULL OR playthrough_id=?)
                AND (base_formid IS NULL OR base_formid=?)
                RETURNING creation_key,spawn_name,bound_rid,requested_session', [$scope['playthrough_id'], $local,
                    $scope['session_id'], $state['name'], $id, $scope['playthrough_id'], $local]);
            if (!$placement) {
                throw EditError::conflict('This placement belongs to another playthrough or the original face variant has changed.');
            }
            $items = array_map(static fn ($item) => str_contains($item['id'], ':')
                ? $item : ['id' => hexdec($item['id'])] + $item, $recipe['items']);
            return $scope + ['request_id' => $body['request_id'], 'creation_key' => $placement['creation_key'], 'first' => !$state['locked'],
                'allow_new' => $placement['bound_rid'] === null && $placement['requested_session'] === $scope['session_id'],
                'name' => $placement['spawn_name'], 'base' => $base,
                'donor' => str_starts_with($recipe['face'], 'donor/') ? substr($recipe['face'], 6) : '',
                'location' => $recipe['location'], 'destination' => $recipe['destination'], 'disposition' => $recipe['disposition'], 'items' => $items];
        });
        $first = $params['first'];
        unset($params['first']);
        try {
            $answer = $client->call('character.spawn', $params, 6000);
        } catch (GameRpcException $e) {
            // Only undo an uncontested first request that definitely stopped before placement.
            if ($first && ($e->notForwarded || ($e instanceof GameCallFailedException
                && in_array($e->errorCode, ['bad_params', 'session_mismatch', 'place_failed', 'menu_closed'], true)))) {
                $db->executeStatement('UPDATE core_character_creation SET creation_key=NULL, requested_session=NULL,
                    playthrough_id=NULL, base_formid=NULL, spawn_name=NULL WHERE creation_key=? AND revision=? AND bound_rid IS NULL',
                    [$params['creation_key'], $body['revision'] + 1]);
            }
            if ($e instanceof GameCallFailedException) {
                throw EditError::conflict('Game refused the placement (' . $e->errorCode . '). Check the installed plugin and locations.');
            }
            if ($e->notForwarded) {
                throw EditError::conflict('The game was unavailable. Reconnect and refresh.');
            }
            throw EditError::conflict('Placement has not been confirmed. Reconnect and retry this same character.');
        }
        if (($answer['request_id'] ?? null) !== $params['request_id'] || ($answer['playthrough_id'] ?? null) !== $params['playthrough_id'] || ($answer['creation_key'] ?? null) !== $params['creation_key'] || ($answer['session_id'] ?? null) !== $params['session_id']) {
            throw EditError::conflict('The game reply did not match the placement.');
        }
        return ['complete' => ($answer['complete'] ?? false) === true, 'repeated' => ($answer['repeated'] ?? false) === true]
            + self::state($db, $id);
    }
}
