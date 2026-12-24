<?php

/** Prepares gallery pictures: the bounded JPEG for vision requests, and the centred 3:4 crop of NPC portrait captures. */
declare(strict_types=1);

namespace Chim\Drivers\Itt;

use InvalidArgumentException;
use RuntimeException;

final class ImagePreparation
{
    private const MAX_SOURCE_BYTES = 20971520;
    private const MAX_SOURCE_PIXELS = 16000000;
    private const MAX_SOURCE_SIDE = 16000;

    /** Width / height of an NPC portrait capture, like an ID photo. */
    public const PORTRAIT_RATIO = 0.75;

    /**
     * Crops a JPEG frame to its centred PORTRAIT_RATIO area at full height (the NPC under the crosshair is centred),
     * returned as a JPEG. A frame already as narrow as the ratio, or narrower, is returned unchanged.
     *
     * @throws InvalidArgumentException When the bytes are not a readable JPEG within the decode limits.
     * @throws RuntimeException When GD is missing or the crop fails.
     */
    public static function portraitCrop(string $jpeg, float $ratio = self::PORTRAIT_RATIO): string
    {
        $size = @getimagesizefromstring($jpeg);
        if ($size === false || $size[2] !== IMAGETYPE_JPEG || $size[0] < 1 || $size[1] < 1) {
            throw new InvalidArgumentException('The frame must be a readable JPEG.');
        }
        if (max($size[0], $size[1]) > self::MAX_SOURCE_SIDE || $size[0] * $size[1] > self::MAX_SOURCE_PIXELS) {
            throw new InvalidArgumentException('The frame is too large to decode.');
        }
        [$width, $height] = [$size[0], $size[1]];
        $cropWidth = (int) round($height * $ratio);
        $cropHeight = $height;
        if ($cropWidth >= $width) {
            return $jpeg;
        }
        if (!extension_loaded('gd') || !function_exists('imagecrop') || (imagetypes() & IMG_JPG) === 0) {
            throw new RuntimeException('Cropping a portrait requires the PHP GD extension with JPEG support.');
        }
        $source = @imagecreatefromstring($jpeg);
        if ($source === false) {
            throw new InvalidArgumentException('The frame could not be decoded.');
        }
        try {
            $cropped = imagecrop($source, ['x' => intdiv($width - $cropWidth, 2), 'y' => 0, 'width' => $cropWidth, 'height' => $cropHeight]);
            if ($cropped === false) {
                throw new RuntimeException('The portrait could not be cropped.');
            }
            try {
                ob_start();
                try {
                    $encoded = imagejpeg($cropped, null, 92);
                    $out = ob_get_contents();
                } finally {
                    ob_end_clean();
                }
            } finally {
                imagedestroy($cropped);
            }
        } finally {
            imagedestroy($source);
        }
        if (!$encoded || !is_string($out) || $out === '') {
            throw new RuntimeException('The cropped portrait could not be encoded as JPEG.');
        }

        return $out;
    }

    /** Converts a supported picture only when it does not already satisfy the vision limits. */
    public static function jpeg(string $bytes): string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_SOURCE_BYTES) {
            throw new InvalidArgumentException('The picture must be at most 20 MB.');
        }
        $size = @getimagesizefromstring($bytes);
        if ($size === false || !in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $size[0] < 1 || $size[1] < 1) {
            throw new InvalidArgumentException('The picture must be a readable JPEG, PNG or WebP.');
        }
        if (max($size[0], $size[1]) > self::MAX_SOURCE_SIDE || $size[0] * $size[1] > self::MAX_SOURCE_PIXELS) {
            throw new InvalidArgumentException('The picture is too large to decode (maximum 16 megapixels and 16000 pixels per side).');
        }
        if ($size[2] === IMAGETYPE_JPEG && strlen($bytes) <= SceneDescription::MAX_IMAGE_BYTES
            && max($size[0], $size[1]) <= SceneDescription::MAX_SIDE && str_ends_with($bytes, "\xff\xd9")) {
            return $bytes;
        }
        if (!extension_loaded('gd') || !function_exists('imagejpeg') || !function_exists('imagecreatefromstring')) {
            throw new RuntimeException('Preparing this picture requires the PHP GD extension with JPEG support.');
        }
        $requiredType = match ($size[2]) {
            IMAGETYPE_JPEG => IMG_JPG,
            IMAGETYPE_PNG => IMG_PNG,
            IMAGETYPE_WEBP => IMG_WEBP,
        };
        if ((imagetypes() & $requiredType) === 0 || (imagetypes() & IMG_JPG) === 0) {
            throw new RuntimeException('The PHP GD extension does not support this picture format and JPEG.');
        }
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            throw new InvalidArgumentException('The picture could not be decoded.');
        }
        try {
            $scale = min(1, SceneDescription::MAX_SIDE / max($size[0], $size[1]));
            $width = max(1, (int) floor($size[0] * $scale));
            $height = max(1, (int) floor($size[1] * $scale));
            do {
                $image = imagecreatetruecolor($width, $height);
                if ($image === false) {
                    throw new RuntimeException('The picture could not be resized.');
                }
                try {
                    // JPEG has no alpha channel; composite transparent pictures on white.
                    $white = imagecolorallocate($image, 255, 255, 255);
                    if ($white === false || !imagefill($image, 0, 0, $white)
                        || !imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1])) {
                        throw new RuntimeException('The picture could not be resized.');
                    }
                    foreach ([85, 70, 55, 40, 25, 10] as $quality) {
                        ob_start();
                        try {
                            $encoded = imagejpeg($image, null, $quality);
                            $jpeg = ob_get_contents();
                        } finally {
                            ob_end_clean();
                        }
                        if (!$encoded || !is_string($jpeg)) {
                            throw new RuntimeException('The picture could not be encoded as JPEG.');
                        }
                        if (strlen($jpeg) <= SceneDescription::MAX_IMAGE_BYTES) {
                            try {
                                SceneDescription::validateImage($jpeg);
                            } catch (InvalidArgumentException $error) {
                                throw new RuntimeException('The prepared JPEG is invalid.', 0, $error);
                            }
                            return $jpeg;
                        }
                    }
                } finally {
                    imagedestroy($image);
                }
                $width = max(1, (int) floor($width * 0.75));
                $height = max(1, (int) floor($height * 0.75));
            } while ($width > 1 || $height > 1);
        } finally {
            imagedestroy($source);
        }
        throw new RuntimeException('The picture could not be made small enough for vision.');
    }
}
