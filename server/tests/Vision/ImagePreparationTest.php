<?php

/** Tests local preparation of gallery pictures without contacting a vision provider. */
declare(strict_types=1);

namespace Chim\Tests\Vision;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Drivers\Itt\ImagePreparation;
use Chim\Drivers\Itt\SceneDescription;
use Chim\Managers\VisionManager\GalleryTools;
use GdImage;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../api/v1/editing/gallery.php';

final class ImagePreparationTest extends TestCase
{
    /** Encodes an in-memory test picture. */
    private function encode(GdImage $image, string $format, int $quality = 90): string
    {
        ob_start();
        try {
            $ok = match ($format) {
                'jpeg' => imagejpeg($image, null, $quality),
                'png' => imagepng($image),
                'webp' => imagewebp($image),
            };
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertTrue($ok);
        self::assertIsString($bytes);

        return $bytes;
    }

    /** Returns a true-colour picture for conversion tests. */
    private function image(int $width, int $height): GdImage
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('PHP GD is required for picture conversion tests.');
        }
        $image = imagecreatetruecolor($width, $height);
        self::assertInstanceOf(GdImage::class, $image);

        return $image;
    }

    /** Already suitable captures are sent byte for byte. */
    public function testValidJpegIsUnchanged(): void
    {
        $jpeg = $this->encode($this->image(30, 20), 'jpeg');

        self::assertSame($jpeg, ImagePreparation::jpeg($jpeg));
    }

    /** Transparent PNGs are flattened on white and large dimensions are reduced. */
    public function testTransparentPngIsConvertedAndResized(): void
    {
        $image = $this->image(1600, 900);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        $jpeg = ImagePreparation::jpeg($this->encode($image, 'png'));

        SceneDescription::validateImage($jpeg);
        self::assertSame([1280, 720], array_slice(getimagesizefromstring($jpeg), 0, 2));
        $pixel = imagecolorat(imagecreatefromstring($jpeg), 0, 0);
        self::assertGreaterThan(240, $pixel & 0xff);
        self::assertGreaterThan(240, ($pixel >> 8) & 0xff);
        self::assertGreaterThan(240, ($pixel >> 16) & 0xff);
    }

    /** WebP gallery uploads are accepted when GD supports them. */
    public function testWebpIsConverted(): void
    {
        $image = $this->image(40, 30);
        if (!function_exists('imagewebp') || (imagetypes() & IMG_WEBP) === 0) {
            self::markTestSkipped('PHP GD WebP support is not installed.');
        }
        $jpeg = ImagePreparation::jpeg($this->encode($image, 'webp'));

        SceneDescription::validateImage($jpeg);
        self::assertSame(IMAGETYPE_JPEG, getimagesizefromstring($jpeg)[2]);
    }

    /** A hard-to-compress JPEG must meet the byte cap as well as the dimension cap. */
    public function testLargeNoisyJpegIsCompressedToExactLimits(): void
    {
        $image = $this->image(1280, 1280);
        $random = random_bytes(1280 * 1280 * 3);
        $i = 0;
        for ($y = 0; $y < 1280; $y++) {
            for ($x = 0; $x < 1280; $x++) {
                $color = (ord($random[$i]) << 16) | (ord($random[$i + 1]) << 8) | ord($random[$i + 2]);
                imagesetpixel($image, $x, $y, $color);
                $i += 3;
            }
        }
        $original = $this->encode($image, 'jpeg', 100);
        self::assertGreaterThan(SceneDescription::MAX_IMAGE_BYTES, strlen($original));

        $jpeg = ImagePreparation::jpeg($original);
        SceneDescription::validateImage($jpeg);
        self::assertLessThanOrEqual(SceneDescription::MAX_IMAGE_BYTES, strlen($jpeg));
        self::assertLessThanOrEqual(SceneDescription::MAX_SIDE, max(array_slice(getimagesizefromstring($jpeg), 0, 2)));
    }

    /** Invalid image data stays a client error rather than becoming a provider error. */
    public function testInvalidImageIsReportedByGalleryAsClientError(): void
    {
        try {
            \galleryJpegFor('not an image');
            self::fail('Invalid images must be refused.');
        } catch (EditError $error) {
            self::assertSame(400, $error->getStatus());
            self::assertStringContainsString('picture', $error->getMessage());
        }
    }

    /** A picture with a valid header but truncated image data must not reach a provider. */
    public function testTruncatedPictureIsRejected(): void
    {
        $png = $this->encode($this->image(10, 10), 'png');
        $headerOnly = substr($png, 0, 33);
        self::assertIsArray(getimagesizefromstring($headerOnly));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('could not be decoded');
        ImagePreparation::jpeg($headerOnly);
    }

    /** An image with an enormous header is rejected before decoding. */
    public function testOversizedDimensionsAreRejectedBeforeDecoding(): void
    {
        $image = $this->image(1, 1);
        $png = $this->encode($image, 'png');
        $png = substr_replace($png, pack('N', 16001), 16, 4);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('too large to decode');
        ImagePreparation::jpeg($png);
    }

    /** The total pixel count is also bounded even when neither side exceeds its limit. */
    public function testOversizedPixelCountIsRejectedBeforeDecoding(): void
    {
        $png = $this->encode($this->image(1, 1), 'png');
        $png = substr_replace($png, pack('NN', 5000, 4000), 16, 8);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('too large to decode');
        ImagePreparation::jpeg($png);
    }

    /** Video rejection happens before any NPC lookup or provider call. */
    public function testGalleryStillRejectsVideo(): void
    {
        try {
            \galleryAppearance(['mime' => 'video/mp4'], 1);
            self::fail('Videos must be refused.');
        } catch (EditError $error) {
            self::assertSame(400, $error->getStatus());
            self::assertStringContainsString('video', $error->getMessage());
        }
    }

    /** A wide NPC capture keeps its centred 3:4 area at full height: the sides are dropped. */
    public function testPortraitCropKeepsCentredThreeByFour(): void
    {
        $image = $this->image(1600, 900);
        $red = imagecolorallocate($image, 255, 0, 0);
        $blue = imagecolorallocate($image, 0, 0, 255);
        imagefill($image, 0, 0, $red);
        // The centre 675 px (900 * 3 / 4) are blue; everything outside is red and must be cropped away.
        imagefilledrectangle($image, 462, 0, 1137, 899, $blue);
        $cropped = ImagePreparation::portraitCrop($this->encode($image, 'jpeg'));

        self::assertSame([675, 900, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($cropped), 0, 3));
        $result = imagecreatefromstring($cropped);
        foreach ([[2, 2], [672, 450], [337, 897]] as [$x, $y]) {
            $pixel = imagecolorat($result, $x, $y);
            self::assertGreaterThan(200, $pixel & 0xff, "blue at $x,$y");
            self::assertLessThan(60, ($pixel >> 16) & 0xff, "no red at $x,$y");
        }
    }

    /** A frame already 3:4 or narrower is kept byte for byte. */
    public function testPortraitCropLeavesNarrowFramesUnchanged(): void
    {
        foreach ([[300, 400], [200, 400]] as [$width, $height]) {
            $jpeg = $this->encode($this->image($width, $height), 'jpeg');
            self::assertSame($jpeg, ImagePreparation::portraitCrop($jpeg));
        }
    }

    /** Anything but a JPEG frame is refused, so the gallery keeps the original instead. */
    public function testPortraitCropRefusesNonJpeg(): void
    {
        $png = $this->encode($this->image(40, 30), 'png');

        $this->expectException(InvalidArgumentException::class);
        ImagePreparation::portraitCrop($png);
    }

    /** The gallery falls back to the whole frame when a portrait cannot be cropped. */
    public function testGalleryPortraitFrameFallsBackToTheOriginal(): void
    {
        self::assertSame('not a picture', \Chim\Managers\VisionManager\Gallery::portraitFrame('not a picture'));
    }

    /** Traits answers become one bounded line, and "nothing found" answers add nothing to the prompt. */
    public function testTraitsAnswersAreCleaned(): void
    {
        self::assertNull(GalleryTools::cleanTraits('NONE.'));
        self::assertNull(GalleryTools::cleanTraits("  none visible\n"));
        self::assertNull(GalleryTools::cleanTraits(''));
        self::assertSame('ashen grey skin, red eyes, narrow suspicious gaze, freckles',
            GalleryTools::cleanTraits("\"ashen grey skin,\n red eyes,  narrow suspicious gaze, freckles.\""));
        self::assertSame(GalleryTools::MAX_TRAITS_LENGTH, mb_strlen((string) GalleryTools::cleanTraits(str_repeat('scar, ', 300))));
    }

    /** An unknown tool is refused before any traits are read or provider called. */
    public function testUnknownToolIsRefusedBeforeTraits(): void
    {
        try {
            \galleryTool(['image_id' => 'x', 'mime' => 'image/jpeg'], 'unknown_tool', '', true);
            self::fail('An unknown tool must be refused.');
        } catch (EditError $error) {
            self::assertSame(404, $error->getStatus());
        }
    }
}
