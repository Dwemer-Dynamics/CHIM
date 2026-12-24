<?php

/** List and play saved performances. Only a same-origin editor can change a favourite or delete a song. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\MusicConnector;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Lib\LocalAccess;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\WorldManager\WorldManager;

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json');
if (!LocalAccess::allows($_SERVER) || !in_array($method ?? '', ['GET', 'POST'], true)
    || ($method === 'POST' && !SameOriginRequest::check($_SERVER, 'bard-songs'))) {
    http_response_code(403);
    return;
}

try {
    Database::boot();
    $db = Database::getEntityManager()->getConnection();
    if ($method === 'POST') {
        RequestBody::limit(1024);
        $input = json_decode(RequestBody::read() ?: '', true, 4);
        if (!is_int($input['id'] ?? null) || $input['id'] < 1 || !is_string($input['playthrough_id'] ?? null)) {
            throw new InvalidArgumentException();
        }
        $where = ['id' => $input['id'], 'playthrough_id' => $input['playthrough_id']];
        $action = $input['action'] ?? '';
        if ($action === 'delete') {
            $hash = $db->fetchOne('DELETE FROM core_bard_song WHERE id = :id AND playthrough_id = :playthrough_id RETURNING recording_key', $where);
            $changed = $hash === false ? 0 : 1;
            // Only remove the playback copy belonging to the row actually deleted.
            if (is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                $cache = new AudioCache(AudioCache::getDefaultDirectory());
                @unlink($cache->getPath('bard-' . $hash . '.wav'));
            }
        } elseif (in_array($action, ['favourite', 'unfavourite'], true)) {
            $changed = $db->update('core_bard_song', ['favourite' => $action === 'favourite' ? 'true' : 'false'], $where);
        } else {
            throw new InvalidArgumentException();
        }
        http_response_code($changed ? 200 : 404);
        echo json_encode(['changed' => $changed === 1]);
        return;
    }

    // The player fetches one complete, bounded WAV as a blob so seeking never re-requests the track.
    if (isset($_GET['audio'])) {
        $id = filter_var($_GET['audio'], FILTER_VALIDATE_INT);
        if (!$id || $id < 1) {
            throw new InvalidArgumentException();
        }
        $data = $db->fetchOne("SELECT encode(audio, 'base64') FROM core_bard_song WHERE id = ?", [$id]);
        if (!$data) {
            http_response_code(404);
            return;
        }
        $wav = base64_decode($data, true);
        header('Content-Type: audio/wav');
        header('Content-Length: ' . strlen($wav));
        echo $wav;
        return;
    }

    // Search the whole library, but keep WAV data out of list responses.
    $where = [];
    $params = [];
    foreach (['performer', 'playthrough_id', 'q'] as $key) {
        $value = $_GET[$key] ?? '';
        if (!is_string($value) || mb_strlen($value) > 300) {
            throw new InvalidArgumentException();
        }
        if ($value !== '') {
            $where[] = $key === 'q'
                ? "strpos(lower(concat_ws(' ', title, performer, location, lyrics)), lower(?)) > 0"
                : "CAST($key AS text) = ?";
            $params[] = $value;
        }
    }
    if (($_GET['favourites'] ?? '') === '1') {
        $where[] = 'favourite';
    }
    $filter = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $offset = max(0, (int) ($_GET['offset'] ?? 0));
    $rows = $db->fetchAllAssociative("SELECT id, playthrough_id, performer, title, lyrics, location, provider,
        model, voice, duration_ms, favourite, created_at, gamets FROM core_bard_song $filter ORDER BY id DESC LIMIT 50 OFFSET $offset", $params);
    foreach ($rows as &$row) {
        $row['game_date'] = $row['gamets'] === null ? null : WorldManager::clock((int) $row['gamets'])['date'];
        $row['driver'] = $row['provider'];
        $row['provider'] = MusicConnector::SERVICES[$row['provider']] ?? $row['provider'];
    }
    unset($row);
    echo json_encode([
        'items' => $rows,
        'total' => (int) $db->fetchOne("SELECT count(*) FROM core_bard_song $filter", $params),
        'performers' => $db->fetchFirstColumn('SELECT DISTINCT performer FROM core_bard_song ORDER BY performer'),
        'playthroughs' => $db->fetchAllAssociative('SELECT DISTINCT p.playthrough_id, p.character_name, p.active
            FROM core_playthrough p JOIN core_bard_song s ON s.playthrough_id = p.playthrough_id ORDER BY p.active DESC, p.character_name'),
    ], JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException) {
    http_response_code(400);
} catch (Throwable) {
    http_response_code(500);
    echo '{"error":"Song library unavailable."}';
}
