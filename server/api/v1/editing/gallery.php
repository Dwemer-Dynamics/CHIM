<?php

/**
 * Serves /api/v1/edit/gallery: the Soulgaze gallery (core_soulgaze_image) and NPC portraits.
 *
 * - GET    /edit/gallery?limit=&offset=&source=<source>|captures|tools&media=image|video&playthrough=&q=
 *          {"items":[...], "total", "usage":{"count","bytes","max_bytes"}, "keep_images", "tools":{id:{label,makes,available}}}
 * - POST   /edit/gallery                          uploads one picture: the raw JPEG, PNG or WebP body (at most 7 MB).
 * - GET    /edit/gallery/auto-portraits           Auto NPC Portraits status (AutoPortraits::status()): mode, tool, waiting
 *          NPCs for the current mode and for All NPCs, styled portraits.
 * - GET    /edit/gallery/{id}                     one item.
 * - PATCH  /edit/gallery/{id}                     {"description": string|null}.
 * - DELETE /edit/gallery/{id}                     deletes the file and row; {"cleared_portraits": [NPC names]}.
 * - PUT    /edit/gallery/{id}/portrait            {"character_id"} makes it that NPC's portrait (pictures only).
 * - DELETE /edit/gallery/portraits/{character_id} the NPC shows its race art again.
 * - POST   /edit/gallery/{id}/location-look       {"locked": bool} stores the description as the authored look of the
 *          place the picture was captured at (the original "Lock as Location Description").
 * - POST   /edit/gallery/{id}/appearance          {"character_id"} describes the NPC's appearance from the picture with
 *          the NPC's vision connector and writes it to the NPC's appearance (the original AI appearance); {"text"}.
 * - POST   /edit/gallery/{id}/tools/{tool}        {"hint", "traits"?: bool} runs a gallery tool (GalleryTools); the result is
 *          a new item; {"item", "traits"}. With "traits" true, an image tool first reads the picture's distinctive
 *          features (marks, skin tone, eyes and gaze, lips) with the vision connector (the NPC's for an NPC picture,
 *          else the default rule's) and adds them to the prompt; "traits" in the answer is that text or null.
 *
 * Every route needs LocalAccess (403). Writes need X-Chim-Request: soulgaze-gallery from this server's own page
 * (403 invalid_origin); a JSON write must be application/json. Provider calls run outside any transaction, one
 * tool at a time (429 busy).
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\SoulgazeImageDAO;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\IttConnector;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\VisionDescription;
use Chim\Drivers\Itt\ImagePreparation;
use Chim\Drivers\Itt\SceneDescription;
use Chim\Drivers\Itt\VisionProviderException;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\CharacterManager\NpcVision;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\VisionManager\AutoPortraits;
use Chim\Managers\VisionManager\Gallery;
use Chim\Managers\VisionManager\GalleryTools;

require_once __DIR__ . '/../../../vendor/autoload.php';

const GALLERY_MARKER = 'soulgaze-gallery';
const GALLERY_UPLOAD_MAX_BYTES = 7340032;

/**
 * Answers one gallery request. Path, body and conflict errors are thrown as EditError for the editor's handler.
 *
 * @param list<string> $key The path after /edit/gallery.
 */
function handleGallery(string $method, array $key): void
{
    header('Cache-Control: no-store');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    if ($method !== 'GET') {
        // An upload is not JSON; its custom marker still needs a same-origin page, which a cross-site form cannot send.
        $server = $method === 'POST' && $key === [] ? ['CONTENT_TYPE' => 'application/json'] + $_SERVER : $_SERVER;
        if (!SameOriginRequest::check($server, GALLERY_MARKER)) {
            sendJsonResponse(403, ['error' => 'invalid_origin']);
            return;
        }
    }

    if ($key === []) {
        requireEditMethod($method, ['GET', 'POST']);
        $method === 'GET' ? galleryList() : galleryUpload();
        return;
    }
    if ($key === ['auto-portraits']) {
        requireEditMethod($method, ['GET']);
        sendJsonResponse(200, (new AutoPortraits())->status());
        return;
    }
    if (count($key) === 2 && $key[0] === 'player') {
        requireEditMethod($method, ['GET', 'POST']);
        galleryPlayer($key[1], $method);
        return;
    }
    if (count($key) === 2 && $key[0] === 'portraits') {
        requireEditMethod($method, ['DELETE']);
        $characterId = galleryCharacterId($key[1]);
        if (!SoulgazeImageDAO::setPortrait($characterId, null)) {
            throw EditError::notFound('NPC not found.');
        }
        sendJsonResponse(200, ['outcome' => 'accepted']);
        return;
    }
    $imageId = $key[0];
    $item = Gallery::isId($imageId) ? SoulgazeImageDAO::find($imageId) : null;
    if ($item === null) {
        throw EditError::notFound('Gallery item not found.');
    }
    if (count($key) === 1) {
        requireEditMethod($method, ['GET', 'PATCH', 'DELETE']);
        if ($method === 'GET') {
            sendJsonResponse(200, ['item' => $item]);
        } elseif ($method === 'PATCH') {
            $body = readEditBody(65536);
            $description = $body['description'] ?? null;
            if (($description !== null && !is_string($description)) || array_diff(array_keys($body), ['description']) !== []) {
                throw EditError::invalid('The body must be {"description": string|null}.');
            }
            $description = is_string($description) && trim($description) !== '' ? mb_substr(trim($description), 0, Gallery::MAX_TEXT_LENGTH) : null;
            SoulgazeImageDAO::updateDescription($imageId, $description, Gallery::now());
            sendJsonResponse(200, ['item' => SoulgazeImageDAO::find($imageId)]);
        } else {
            sendJsonResponse(200, ['cleared_portraits' => Gallery::delete($imageId) ?? []]);
        }
        return;
    }

    $action = $key[1];
    if (count($key) === 2 && $action === 'portrait') {
        requireEditMethod($method, ['PUT']);
        if ($item['mime'] === 'video/mp4') {
            throw EditError::invalid('A video cannot be a portrait.');
        }
        $characterId = galleryCharacterId(readEditBody(4096)['character_id'] ?? null);
        // Either member of a captured pair selects the same NPC portrait.
        $portrait = $item['source'] === 'portrait' ? SoulgazeImageDAO::headshotFor($imageId) : $imageId;
        if (!SoulgazeImageDAO::setPortrait($characterId, $portrait)) {
            throw EditError::notFound('NPC not found.');
        }
        sendJsonResponse(200, ['item' => SoulgazeImageDAO::find($imageId)]);
        return;
    }
    if (count($key) === 2 && $action === 'location-look') {
        requireEditMethod($method, ['POST']);
        $locked = readEditBody(4096)['locked'] ?? true;
        if ($item['subject_kind'] !== 'location' || $item['subject_id'] === null) {
            throw EditError::invalid('Only a place capture knows its location.');
        }
        if (!is_string($item['description']) || trim($item['description']) === '') {
            throw EditError::invalid('Write a description first.');
        }
        $now = Gallery::now();
        $text = mb_substr(trim($item['description']), 0, VisionDescription::MAX_TEXT_LENGTH);
        try {
            VisionDescription::putAuthored('location', (int) $item['subject_id'], null, $text, $now);
            VisionDescription::setLocked('location', (int) $item['subject_id'], null, $locked !== false, $now);
        } catch (InvalidArgumentException $error) {
            throw EditError::invalid($error->getMessage());
        }
        sendJsonResponse(200, ['outcome' => 'accepted', 'location' => $item['location_name']]);
        return;
    }
    if (count($key) === 2 && $action === 'appearance') {
        requireEditMethod($method, ['POST']);
        galleryAppearance($item, galleryCharacterId(readEditBody(4096)['character_id'] ?? null));
        return;
    }
    if (count($key) === 3 && $action === 'tools') {
        requireEditMethod($method, ['POST']);
        $body = readEditBody(16384);
        $hint = $body['hint'] ?? '';
        $traits = $body['traits'] ?? false;
        if (!is_string($hint)) {
            throw EditError::invalid('The hint must be text.');
        }
        if (!is_bool($traits)) {
            throw EditError::invalid('traits must be true or false.');
        }
        galleryTool($item, $key[2], $hint, $traits);
        return;
    }
    throw EditError::notFound('Unknown gallery path.');
}

function galleryList(): void
{
    $limit = max(1, min(200, (int) ($_GET['limit'] ?? 60)));
    $offset = max(0, (int) ($_GET['offset'] ?? 0));
    $source = $_GET['source'] ?? null;
    $media = $_GET['media'] ?? null;
    $playthrough = $_GET['playthrough'] ?? null;
    $q = $_GET['q'] ?? null;
    $result = SoulgazeImageDAO::list([
        'sources' => match (true) {
            $source === 'captures' => ['scene', 'capture', 'portrait', 'action', 'perception'],
            $source === 'tools' => ['reimagine', 'animate'],
            is_string($source) && in_array($source, Gallery::SOURCES, true) => [$source],
            default => null,
        },
        'media' => in_array($media, ['image', 'video'], true) ? $media : null,
        'playthrough' => is_string($playthrough) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $playthrough) === 1 ? $playthrough : null,
        'q' => is_string($q) && trim($q) !== '' ? mb_substr(trim($q), 0, 200) : null,
    ], $limit, $offset);
    $available = GalleryTools::availability();
    $tools = [];
    foreach (GalleryTools::TOOLS as $id => $info) {
        $tools[$id] = ['label' => $info['label'], 'makes' => $info['makes'], 'provider' => $info['provider'], 'available' => $available[$id]];
    }
    $config = new ConfigManager();
    sendJsonResponse(200, $result + [
        'usage' => SoulgazeImageDAO::usage() + ['max_bytes' => (int) $config->get(ConfigManager::VISION_GALLERY_MAX_MEGABYTES) * 1048576],
        'keep_images' => Gallery::keepsFrames(),
        'tools' => $tools,
    ]);
}

function galleryUpload(): void
{
    RequestBody::limit(GALLERY_UPLOAD_MAX_BYTES);
    $bytes = RequestBody::read();
    if (!is_string($bytes) || $bytes === '' || strlen($bytes) > GALLERY_UPLOAD_MAX_BYTES) {
        throw EditError::invalid('Send one JPEG, PNG or WebP picture of at most 7 MB.');
    }
    try {
        if (Gallery::inspect($bytes)['mime'] === 'video/mp4') {
            throw new InvalidArgumentException('Only pictures can be uploaded.');
        }
        $id = Gallery::store($bytes, 'upload');
    } catch (InvalidArgumentException $error) {
        throw EditError::invalid($error->getMessage());
    }
    sendJsonResponse(201, ['item' => SoulgazeImageDAO::find($id)]);
}

/**
 * @param array<string, mixed> $item
 */
function galleryAppearance(array $item, int $characterId): void
{
    if ($item['mime'] === 'video/mp4') {
        throw EditError::invalid('Pick a picture, not a video.');
    }
    $npc = Npc::findByCharacterId($characterId) ?? throw EditError::notFound('NPC not found.');
    $connector = galleryVisionConnector($npc) ?? throw EditError::unavailable('No vision connector is chosen for this NPC.');
    // Even when the full figure is open in the gallery, only its headshot supplies physical traits.
    $imageId = (string) $item['image_id'];
    if ($item['source'] === 'portrait') {
        $imageId = SoulgazeImageDAO::headshotFor($imageId);
    }
    $bytes = Gallery::bytes($imageId) ?? throw EditError::notFound('The gallery file is missing.');
    $name = $npc->getCanonicalName();
    $jpeg = galleryJpegFor($bytes);
    try {
        $text = NpcVision::describeAppearance($connector, $name, $jpeg);
    } catch (InvalidArgumentException) {
        throw EditError::unavailable('The vision connector is incomplete.');
    } catch (VisionProviderException $error) {
        throw EditError::unavailable('The vision provider could not describe the picture: ' . $error->reason() . '.');
    } catch (Throwable) {
        throw EditError::unavailable('The vision provider could not describe the picture.');
    }
    // Written to the NPC's appearance, as the original "AI appearance from portrait" filled it; the editor keeps the revision.
    EntityEditor::createDefault()->update('npc', [(string) $characterId], ['appearance' => $text]);
    sendJsonResponse(200, ['text' => $text, 'name' => $name]);
}

/**
 * The vision connector for a picture: the NPC's profile rule for an NPC, else the default rule (the one places use).
 */
function galleryVisionConnector(?Npc $npc): ?IttConnector
{
    $connectorId = NpcVision::connectorFor($npc?->getProfileId())['connector_id'];

    return $connectorId === null ? null : IttConnector::findById($connectorId);
}

/**
 * Reads the distinctive traits of the picture's character with ITT before a paid image tool, so a missing
 * connector or a failed reading stops before anything is billed. Returns the cleaned line, or null when none.
 *
 * @param array<string, mixed> $item
 */
function galleryTraits(array $item, string $bytes): ?string
{
    $npc = $item['subject_kind'] === 'npc' && $item['subject_id'] !== null ? Npc::findByCharacterId((int) $item['subject_id']) : null;
    $connector = galleryVisionConnector($npc)
        ?? throw EditError::unavailable('No vision connector is chosen, so the traits cannot be read. Untick "Read distinctive traits first".');
    $jpeg = galleryJpegFor($bytes);
    try {
        $answer = SceneDescription::describe($connector, $jpeg, GalleryTools::TRAITS_INSTRUCTION);
    } catch (InvalidArgumentException) {
        throw EditError::unavailable('The vision connector is incomplete.');
    } catch (VisionProviderException $error) {
        // The call, with the provider's status, error and an excerpt of its answer, is in the vision log.
        throw EditError::unavailable('The vision provider could not read the traits (' . $error->reason() . '); nothing was sent to the image tool.');
    } catch (Throwable) {
        throw EditError::unavailable('The vision provider could not read the traits; nothing was sent to the image tool.');
    }

    return GalleryTools::cleanTraits($answer);
}

/**
 * Prepares the picture separately so conversion errors are not mistaken for connector errors.
 */
function galleryJpegFor(string $bytes): string
{
    try {
        return ImagePreparation::jpeg($bytes);
    } catch (InvalidArgumentException $error) {
        throw EditError::invalid($error->getMessage());
    } catch (RuntimeException $error) {
        Logger::log(Logger::ERROR, 'SoulgazeGallery', 'Appearance picture preparation failed: ' . $error->getMessage());
        throw EditError::unavailable($error->getMessage());
    }
}

/**
 * @param array<string, mixed> $item
 */
function galleryTool(array $item, string $tool, string $hint, bool $readTraits = false): void
{
    if (!isset(GalleryTools::TOOLS[$tool])) {
        throw EditError::notFound('Unknown gallery tool.');
    }
    $bytes = Gallery::bytes((string) $item['image_id']) ?? throw EditError::notFound('The gallery file is missing.');
    $readTraits = $readTraits && GalleryTools::TOOLS[$tool]['makes'] === 'image' && $item['mime'] !== 'video/mp4';
    $lockPath = __DIR__ . '/../../../cache/gallery-tool.lock';
    $lock = @fopen($lockPath, 'c');
    if ($lock === false) {
        throw EditError::unavailable('The gallery tools are unavailable.');
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            sendJsonResponse(429, ['error' => 'Another gallery tool is running.']);
            return;
        }
        $traits = $readTraits ? galleryTraits($item, $bytes) : null;
        try {
            $result = GalleryTools::run($tool, $bytes, (string) $item['mime'], $hint, [
                'subject_name' => $item['subject_name'], 'description' => $item['description'], 'traits' => $traits,
            ]);
            $id = Gallery::store($result['bytes'], GalleryTools::TOOLS[$tool]['makes'] === 'video' ? 'animate' : 'reimagine', [
                'playthrough_id' => (string) $item['playthrough_id'], 'subject_kind' => $item['subject_kind'],
                'subject_id' => $item['subject_id'] === null ? null : (int) $item['subject_id'], 'subject_name' => $item['subject_name'],
                'location_name' => $item['location_name'], 'prompt' => $result['prompt'], 'parent_image_id' => (string) $item['image_id'],
                'description' => $item['description'],
            ]);
        } catch (InvalidArgumentException $error) {
            throw EditError::invalid($error->getMessage());
        } catch (RuntimeException|JsonException $error) {
            sendJsonResponse(502, ['error' => $error->getMessage()]);
            return;
        }
    } finally {
        fclose($lock);
    }
    sendJsonResponse(201, ['item' => SoulgazeImageDAO::find($id), 'traits' => $traits]);
}

function galleryCharacterId(mixed $value): int
{
    $text = is_int($value) ? (string) $value : $value;
    if (!is_string($text) || preg_match('/\A[1-9][0-9]{0,9}\z/', $text) !== 1) {
        throw EditError::invalid('A character_id is required.');
    }

    return (int) $text;
}

/** Profile pictures are independent of the biography. A description is only a preview. */
function galleryPlayer(string $id, string $method): void
{
    $profile = SoulgazeImageDAO::playerPortrait($id) ?? throw EditError::notFound('Playthrough not found.');
    if ($method === 'GET') {
        // A missing file must not suppress the next automatic capture.
        if ($profile['generated'] && !Gallery::file($profile['generated'])) {
            $profile['signature'] = '';
            $profile['generated'] = null;
        }
        if ($profile['pinned'] && !Gallery::file($profile['pinned'])) {
            $profile['pinned'] = null;
        }
        $profile['image_id'] = $profile['pinned'] ?? $profile['generated'] ?? '';
        if (isset($_GET['thumbnail'])) {
            if (!$profile['image_id']) {
                http_response_code(204);
                return;
            }
            header('Location: ../../../gallery/file/' . $profile['image_id'], true, 302);
            return;
        }
        sendJsonResponse(200, $profile);
        return;
    }
    $body = readEditBody(4096);
    $action = $body['action'] ?? null;
    if (array_diff(array_keys($body), ['action', 'image_id'])) {
        throw EditError::invalid('Unexpected player portrait field.');
    }
    if ($action === 'refresh' || $action === 'automatic') {
        if (!SoulgazeImageDAO::choosePlayerPortrait($id, null, $action === 'refresh')) {
            throw EditError::invalid('Load this character in Skyrim first.');
        }
    } else {
        $image = $body['image_id'] ?? '';
        $item = Gallery::isId($image) ? SoulgazeImageDAO::find($image) : null;
        if (!$item || !str_starts_with($item['mime'], 'image/') || !Gallery::file($image)) {
            throw EditError::invalid('Choose an available picture from the gallery.');
        }
        if ($action === 'choose') {
            SoulgazeImageDAO::choosePlayerPortrait($id, $image, false);
        } elseif ($action === 'copy') {
            Gallery::store(Gallery::bytes($image) ?? throw EditError::notFound('Picture missing.'), 'upload',
                ['playthrough_id' => $id, 'subject_name' => $profile['character_name'] ?? 'Player']);
        } elseif ($action === 'describe' && $image === $profile['image_id']) {
            $connector = galleryVisionConnector(null) ?? throw EditError::unavailable('Choose a vision connector first.');
            $jpeg = galleryJpegFor(Gallery::bytes($image) ?? throw EditError::notFound('Picture missing.'));
            try {
                $text = SceneDescription::describe($connector, $jpeg,
                    'Describe only visible physical appearance in one short third-person paragraph. Do not infer identity or history.');
            } catch (Throwable) {
                throw EditError::unavailable('Could not describe this portrait. Check the vision connector.');
            }
            sendJsonResponse(200, ['appearance' => mb_substr(trim($text), 0, 1400)]);
            return;
        } else {
            throw EditError::invalid('Unknown action or the portrait changed. Reload the picture.');
        }
    }
    sendJsonResponse(200, SoulgazeImageDAO::playerPortrait($id));
}
