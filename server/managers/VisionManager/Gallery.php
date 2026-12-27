<?php

/**
 * The Soulgaze gallery: stores, lists and removes the pictures and videos behind core_soulgaze_image.
 *
 * Files live in cache/soulgaze-gallery/<image_id>.<jpg|png|webp|mp4>, never under a name a client chose, and are
 * served only through api/v1/gallery/file (LocalAccess). A file is written to a temporary name and renamed into
 * place before its row is stored, and removed again when the row cannot be stored, so a listed row always has its
 * file. Types are read from the bytes, never from a name or a client's header. Images are not decoded or resized
 * during storage; dimensions come from the file header. The one exception is a kept NPC capture ('portrait'), which
 * keepFrame() crops to its centred 3:4 area first, like an ID photo.
 */
declare(strict_types=1);

namespace Chim\Managers\VisionManager;

use Chim\Core\DbManager\Dao\SoulgazeImageDAO;
use Chim\Core\DbManager\Database;
use Chim\Drivers\Itt\ImagePreparation;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class Gallery
{
    public const SOURCES = ['scene', 'capture', 'portrait', 'action', 'upload', 'reimagine', 'animate', 'perception', 'player'];
    public const MAX_IMAGE_BYTES = 20971520;
    public const MAX_VIDEO_BYTES = 104857600;
    public const MAX_TEXT_LENGTH = 4096;
    public const MAX_NAME_LENGTH = 200;
    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'video/mp4' => 'mp4'];

    /**
     * Returns the folder the files live in, creating it when needed.
     */
    public static function directory(): string
    {
        $directory = dirname(__DIR__, 2) . '/cache/soulgaze-gallery';
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('The gallery folder cannot be created.');
        }

        return $directory;
    }

    /**
     * Tells whether frames the player asked for are kept (vision.gallery.keep_images).
     */
    public static function keepsFrames(): bool
    {
        return (new ConfigManager())->get(ConfigManager::VISION_GALLERY_KEEP_IMAGES) === true;
    }

    /**
     * Reads the type and size of a picture or video from its bytes.
     *
     * @return array{mime: string, width: ?int, height: ?int}
     * @throws InvalidArgumentException When it is not a JPEG, PNG, WebP or MP4 file within the size limits.
     */
    public static function inspect(string $bytes): array
    {
        $length = strlen($bytes);
        if ($length >= 12 && substr($bytes, 4, 4) === 'ftyp') {
            if ($length > self::MAX_VIDEO_BYTES) {
                throw new InvalidArgumentException('The video is larger than 100 MB.');
            }

            return ['mime' => 'video/mp4', 'width' => null, 'height' => null];
        }
        $info = $length > 0 ? @getimagesizefromstring($bytes) : false;
        $mime = is_array($info) ? ($info['mime'] ?? null) : null;
        if (!is_string($mime) || !isset(self::EXTENSIONS[$mime]) || $mime === 'video/mp4') {
            throw new InvalidArgumentException('Only JPEG, PNG, WebP and MP4 files are accepted.');
        }
        if ($length > self::MAX_IMAGE_BYTES) {
            throw new InvalidArgumentException('The image is larger than 20 MB.');
        }

        return ['mime' => $mime, 'width' => (int) $info[0] ?: null, 'height' => (int) $info[1] ?: null];
    }

    /**
     * Stores a file and its row and returns the new image id.
     *
     * @param array{playthrough_id?: string, subject_kind?: ?string, subject_id?: ?int, subject_name?: ?string, location_name?: ?string, gamets?: ?int, description?: ?string, prompt?: ?string, parent_image_id?: ?string} $meta
     * @throws InvalidArgumentException When the file or a value is refused, or the gallery is full.
     */
    public static function store(string $bytes, string $source, array $meta = []): string
    {
        if (!in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException('Unknown gallery source.');
        }
        $type = self::inspect($bytes);
        $usage = SoulgazeImageDAO::usage();
        $limit = (int) (new ConfigManager())->get(ConfigManager::VISION_GALLERY_MAX_MEGABYTES) * 1048576;
        if ($usage['bytes'] + strlen($bytes) > $limit) {
            throw new InvalidArgumentException('The Soulgaze gallery is full. Delete some files or raise its space in World rules.');
        }
        $id = self::newId();
        $path = self::directory() . '/' . $id . '.' . self::EXTENSIONS[$type['mime']];
        $temporary = $path . '.tmp';
        if (@file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes) || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('The gallery file could not be written.');
        }
        try {
            SoulgazeImageDAO::insert([
                'image_id' => $id,
                'source' => $source,
                'playthrough_id' => self::playthrough($meta['playthrough_id'] ?? ''),
                'subject_kind' => in_array($meta['subject_kind'] ?? null, ['npc', 'location'], true) ? $meta['subject_kind'] : null,
                'subject_id' => isset($meta['subject_id']) && is_int($meta['subject_id']) && $meta['subject_id'] > 0 ? $meta['subject_id'] : null,
                'subject_name' => self::text($meta['subject_name'] ?? null, self::MAX_NAME_LENGTH),
                'location_name' => self::text($meta['location_name'] ?? null, self::MAX_NAME_LENGTH),
                'gamets' => isset($meta['gamets']) && is_int($meta['gamets']) ? $meta['gamets'] : null,
                'mime' => $type['mime'],
                'bytes' => strlen($bytes),
                'width' => $type['width'],
                'height' => $type['height'],
                'sha256' => hash('sha256', $bytes),
                'description' => self::text($meta['description'] ?? null, self::MAX_TEXT_LENGTH),
                'prompt' => self::text($meta['prompt'] ?? null, self::MAX_TEXT_LENGTH),
                'parent_image_id' => self::isId($meta['parent_image_id'] ?? null) ? $meta['parent_image_id'] : null,
            ], self::now());
        } catch (Throwable $error) {
            @unlink($path);
            throw $error;
        }

        return $id;
    }

    /**
     * Keep the headshot as the NPC link and the full figure as its parent. A refresh replaces the link only
     * once both files and rows exist. An older client can still send just the headshot.
     *
     * @param array<string, mixed> $meta See store().
     */
    public static function storePortrait(string $headshot, ?string $fullBody, array $meta): string
    {
        $files = [];
        $db = Database::getEntityManager()->getConnection();
        try {
            return $db->transactional(static function () use ($headshot, $fullBody, $meta, &$files): string {
                if ($fullBody !== null) {
                    $meta['parent_image_id'] = self::store($fullBody, 'portrait', ['description' => null] + $meta);
                    $files[] = $meta['parent_image_id'];
                }
                $id = self::store(self::portraitFrame($headshot), 'portrait', $meta);
                $files[] = $id;
                if (!SoulgazeImageDAO::setPortrait($meta['subject_id'], $id)) {
                    throw new RuntimeException('The NPC is no longer available.');
                }

                return $id;
            });
        } catch (Throwable $error) {
            // The database rolls back the links and rows, but the files need separate cleanup.
            foreach ($files as $id) {
                if (!@unlink(self::directory() . '/' . $id . '.jpg')) {
                    Logger::log(Logger::WARN, 'SoulgazeGallery', 'Could not remove an incomplete NPC portrait.');
                }
            }
            throw $error;
        }
    }

    /**
     * Keeps a frame the player asked for when the setting allows; never throws, so a capture is never refused for it.
     *
     * @param array<string, mixed> $meta See store().
     * @return string|null The new image id, or null when nothing was kept.
     */
    public static function keepFrame(string $jpeg, string $source, array $meta): ?string
    {
        try {
            if (!self::keepsFrames()) {
                return null;
            }

            return self::store($source === 'portrait' ? self::portraitFrame($jpeg) : $jpeg, $source, $meta);
        } catch (Throwable $error) {
            Logger::log(Logger::WARN, 'SoulgazeGallery', 'A Soulgaze frame was not kept (' . $error::class . ': ' . $error->getMessage() . ').');

            return null;
        }
    }

    /**
     * Crops an NPC capture to its centred 3:4 area; when cropping fails the whole frame is kept, as before.
     */
    public static function portraitFrame(string $jpeg): string
    {
        try {
            return ImagePreparation::portraitCrop($jpeg);
        } catch (Throwable $error) {
            Logger::log(Logger::WARN, 'SoulgazeGallery', 'A portrait frame was kept uncropped (' . $error::class . ': ' . $error->getMessage() . ').');

            return $jpeg;
        }
    }

    /**
     * Returns the file of an image and its type, or null when there is none.
     *
     * @return array{path: string, mime: string}|null
     */
    public static function file(string $imageId): ?array
    {
        if (!self::isId($imageId)) {
            return null;
        }
        $row = SoulgazeImageDAO::find($imageId);
        if ($row === null) {
            return null;
        }
        $path = self::directory() . '/' . $imageId . '.' . self::EXTENSIONS[(string) $row['mime']];

        return is_file($path) ? ['path' => $path, 'mime' => (string) $row['mime']] : null;
    }

    /**
     * Reads the bytes of an image, or null when there is none.
     */
    public static function bytes(string $imageId): ?string
    {
        $file = self::file($imageId);
        $bytes = $file === null ? false : @file_get_contents($file['path']);

        return is_string($bytes) ? $bytes : null;
    }

    /**
     * Deletes an image and its file; returns the NPCs whose portrait it was, or null when there was no such image.
     *
     * @return list<string>|null
     */
    public static function delete(string $imageId, bool $automaticOnly = false): ?array
    {
        if (!self::isId($imageId)) {
            return null;
        }
        $file = self::file($imageId);
        $cleared = SoulgazeImageDAO::delete($imageId, $automaticOnly);
        if ($cleared !== null && $file !== null && !@unlink($file['path'])) {
            Logger::log(Logger::WARN, 'SoulgazeGallery', 'A deleted gallery file could not be removed from disk.');
        }

        return $cleared;
    }

    /**
     * Tells whether a value is an image id this gallery makes.
     */
    public static function isId(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $value) === 1;
    }

    /**
     * Returns the current time in UTC.
     */
    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private static function newId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function playthrough(mixed $value): string
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value) === 1 ? $value : '';
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        return mb_substr($value, 0, $max);
    }
}
