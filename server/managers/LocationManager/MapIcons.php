<?php

/**
 * The game's own world-map icons, drawn from the player's interface/map.swf and kept on this machine.
 *
 * The game sends the map.swf its load order uses (a map-icon mod's, or the stock one), and SkyUI's
 * skyui/mapmarkerart.swf when there is one, whenever they change. In the stock file each map marker type
 * (ExtraMapMarker MARKER_TYPE) is a sprite exported by name, such as DwemerMarker. SkyUI's map.swf has none and
 * draws its markers from MapMarkerArt instead, one frame per type (frame = type + 1). Each icon's first frame is
 * converted to one small SVG of solid-colour paths. The SVGs are cached in cache/map-icons and, being
 * the game's own pictures, are served to any browser that reaches the server (GET /api/v1/locations/map-icons). Nothing of the
 * game's art is shipped with CHIM; until the game has sent its file, pages draw CHIM's own glyphs.
 */
declare(strict_types=1);

namespace Chim\Managers\LocationManager;

use InvalidArgumentException;
use RuntimeException;

final class MapIcons
{
    /** The largest map.swf accepted; the stock one is about 100 KiB. */
    public const MAX_BYTES = 4194304;
    /** SkyUI's marker art sprite and the frame of marker type 1 in it. */
    private const ART_SPRITE = 'MapMarkerArt';
    private const ART_FIRST_FRAME = 2;

    /** The export name of each map marker type, without its "Marker" suffix. */
    public const NAMES = [
        1 => 'City', 2 => 'Town', 3 => 'Settlement', 4 => 'Cave', 5 => 'Camp', 6 => 'Fort', 7 => 'NordicRuin', 8 => 'Dwemer',
        9 => 'Shipwreck', 10 => 'Grove', 11 => 'Landmark', 12 => 'Dragonlair', 13 => 'Farm', 14 => 'WoodMill', 15 => 'Mine',
        16 => 'ImperialCamp', 17 => 'StormcloakCamp', 18 => 'Doomstone', 19 => 'WheatMill', 20 => 'Smelter', 21 => 'Stable',
        22 => 'ImperialTower', 23 => 'Clearing', 24 => 'Pass', 25 => 'Altar', 26 => 'Rock', 27 => 'Lighthouse',
        28 => 'OrcStronghold', 29 => 'GiantCamp', 30 => 'Shack', 31 => 'NordicTower', 32 => 'NordicDwelling', 33 => 'Docks',
        34 => 'Shrine', 35 => 'RiftenCastle', 36 => 'RiftenCapitol', 37 => 'WindhelmCastle', 38 => 'WindhelmCapitol',
        39 => 'WhiterunCastle', 40 => 'WhiterunCapitol', 41 => 'SolitudeCastle', 42 => 'SolitudeCapitol', 43 => 'MarkarthCastle',
        44 => 'MarkarthCapitol', 45 => 'WinterholdCastle', 46 => 'WinterholdCapitol', 47 => 'MorthalCastle', 48 => 'MorthalCapitol',
        49 => 'FalkreathCastle', 50 => 'FalkreathCapitol', 51 => 'DawnstarCastle', 52 => 'DawnstarCapitol',
        53 => 'DLC02MiraakTemple', 54 => 'DLC02RavenRock', 55 => 'DLC02StandingStones', 56 => 'DLC02TelvanniTower',
        57 => 'DLC02ToSkyrim', 58 => 'DLC02ToSolstheim', 59 => 'DLC02CastleKarstaag',
    ];

    // Tag codes: DefineShape 1 to 4, DefineSprite, PlaceObject2 and 3, ExportAssets, SymbolClass, ShowFrame, End.
    private const SHAPE_TAGS = [2 => 1, 22 => 2, 32 => 3, 83 => 4];
    private const SPRITE = 39;
    private const PLACE_2 = 26;
    private const PLACE_3 = 70;
    private const EXPORTS = [56, 76];
    private const SHOW_FRAME = 1;
    private const REMOVE_2 = 28;
    private const END = 0;
    // Sprites inside sprites deeper than this are not followed (the stock icons use two levels).
    private const MAX_NESTING = 8;

    /** @var array<int, array{0: int, 1: string}> Shapes by character ID: [shape version, tag data]. */
    private array $shapes = [];
    /** @var array<int, string> Sprite tag data by character ID. */
    private array $sprites = [];
    /** @var array<string, int> Character IDs by export name. */
    private array $exports = [];

    /**
     * Returns the cached icons, or null when the game has not sent its map.swf yet.
     *
     * @return array{sha: string, icons: array<string, string>}|null
     */
    public static function read(): ?array
    {
        $file = self::file();
        if (!is_file($file)) {
            return null;
        }
        $stored = json_decode((string) file_get_contents($file), true);

        return is_array($stored) && is_string($stored['sha'] ?? null) && is_array($stored['icons'] ?? null) ? $stored : null;
    }

    /**
     * Converts the game's map.swf (and SkyUI's marker art, if sent) and caches the icons under the game's content
     * signature of those files; returns the stored set. Files whose signature is already cached are not converted again.
     *
     * @return array{sha: string, icons: array<string, string>}
     */
    public static function store(string $signature, string $mapSwf, ?string $markerArt): array
    {
        if (preg_match('/^[0-9a-f]{16}$/D', $signature) !== 1) {
            throw new InvalidArgumentException('The signature must be 16 lower-case hex digits.');
        }
        $current = self::read();
        if ($current !== null && $current['sha'] === $signature) {
            return $current;
        }
        $converted = (new self($mapSwf))->convert();
        if ($converted === [] && $markerArt !== null) {
            foreach ((new self($markerArt))->convertFrames(self::ART_SPRITE, self::ART_FIRST_FRAME, self::ART_FIRST_FRAME + 58) as $frame => $svg) {
                $converted[$frame - self::ART_FIRST_FRAME + 1] = $svg;
            }
        }
        $icons = [];
        foreach ($converted as $type => $svg) {
            if (isset(self::NAMES[$type])) {
                $icons[(string) $type] = $svg;
            }
        }
        if ($icons === []) {
            throw new InvalidArgumentException('The map.swf has none of the map marker icons.');
        }
        $stored = ['sha' => $signature, 'icons' => $icons];
        $directory = dirname(self::file());
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('The map icon cache cannot be created.');
        }
        $temporary = self::file() . '.tmp';
        if (file_put_contents($temporary, json_encode($stored, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) === false || !rename($temporary, self::file())) {
            throw new RuntimeException('The map icons cannot be written.');
        }

        return $stored;
    }

    /**
     * Returns the cache file of the icons.
     */
    private static function file(): string
    {
        return dirname(__DIR__, 2) . '/cache/map-icons/icons.json';
    }

    /**
     * Reads the tags of an SWF file: its shapes, sprites and export names.
     */
    public function __construct(string $swf)
    {
        if (strlen($swf) > self::MAX_BYTES || strlen($swf) < 8) {
            throw new InvalidArgumentException('The map.swf is empty or too large.');
        }
        $signature = substr($swf, 0, 3);
        if ($signature === 'CWS') {
            $body = @gzuncompress(substr($swf, 8), 16 * self::MAX_BYTES);
            if ($body === false) {
                throw new InvalidArgumentException('The map.swf cannot be decompressed.');
            }
        } elseif ($signature === 'FWS') {
            $body = substr($swf, 8);
        } else {
            throw new InvalidArgumentException('The file is not an uncompressed or zlib-compressed SWF.');
        }
        $reader = new SwfBits($body);
        $reader->rect();
        $reader->u16();
        $reader->u16();
        foreach (self::tags($body, $reader->position()) as [$code, $data]) {
            if (isset(self::SHAPE_TAGS[$code]) && strlen($data) >= 2) {
                $this->shapes[unpack('v', $data)[1]] = [self::SHAPE_TAGS[$code], $data];
            } elseif ($code === self::SPRITE && strlen($data) >= 4) {
                $this->sprites[unpack('v', $data)[1]] = $data;
            } elseif (in_array($code, self::EXPORTS, true)) {
                $names = new SwfBits($data);
                for ($count = $names->u16(), $i = 0; $i < $count; $i++) {
                    $id = $names->u16();
                    $this->exports[$names->string()] = $id;
                }
            }
        }
    }

    /**
     * Converts every marker type the file exports; returns SVG markup by marker type.
     *
     * @return array<int, string>
     */
    private function convert(): array
    {
        $icons = [];
        foreach (self::NAMES as $type => $name) {
            $id = $this->exports[$name . 'Marker'] ?? null;
            if ($id === null) {
                continue;
            }
            $paths = [];
            $this->draw($id, [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], [], 0, $paths);
            $svg = self::svg($paths);
            if ($svg !== null) {
                $icons[$type] = $svg;
            }
        }

        return $icons;
    }

    /**
     * Converts frames of an exported sprite that keeps one icon per frame (SkyUI's MapMarkerArt); returns SVG by frame.
     *
     * @return array<int, string>
     */
    private function convertFrames(string $exportName, int $first, int $last): array
    {
        $id = $this->exports[$exportName] ?? null;
        $icons = [];
        for ($frame = $first; $id !== null && $frame <= $last; $frame++) {
            $paths = [];
            $this->draw($id, [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], [], 0, $paths, $frame);
            $svg = self::svg($paths);
            if ($svg !== null) {
                $icons[$frame] = $svg;
            }
        }

        return $icons;
    }

    /**
     * Splits tag data into [code, data] pairs, up to the End tag.
     *
     * @return iterable<array{0: int, 1: string}>
     */
    private static function tags(string $data, int $position): iterable
    {
        $length = strlen($data);
        while ($position + 2 <= $length) {
            $header = unpack('v', $data, $position)[1];
            $position += 2;
            $code = $header >> 6;
            $size = $header & 0x3f;
            if ($size === 0x3f) {
                if ($position + 4 > $length) {
                    return;
                }
                $size = unpack('V', $data, $position)[1];
                $position += 4;
            }
            if ($position + $size > $length) {
                return;
            }
            yield [$code, substr($data, $position, $size)];
            $position += $size;
            if ($code === self::END) {
                return;
            }
        }
    }

    /**
     * Draws a character (shape or sprite) into the path list, under a matrix and a chain of colour transforms.
     *
     * Only a sprite's first frame is drawn: the icon at rest, before any rollover animation.
     *
     * @param array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} $matrix
     * @param list<array{0: list<int>, 1: list<int>}> $colors innermost first
     * @param list<array{d: string, fill: ?array{0: int, 1: int, 2: int, 3: int}, stroke: ?array{0: int, 1: int, 2: int, 3: int}, width: float, bounds: array{0: float, 1: float, 2: float, 3: float}}> $paths
     */
    private function draw(int $id, array $matrix, array $colors, int $nesting, array &$paths, int $frame = 1): void
    {
        if (isset($this->shapes[$id])) {
            [$version, $data] = $this->shapes[$id];
            foreach (self::shapePaths($version, $data, $matrix) as $path) {
                foreach (['fill', 'stroke'] as $key) {
                    if ($path[$key] !== null) {
                        $path[$key] = self::transformColor($path[$key], $colors);
                    }
                }
                $paths[] = $path;
            }

            return;
        }
        if (!isset($this->sprites[$id]) || $nesting >= self::MAX_NESTING) {
            return;
        }
        // The display list at the frame: each placement replaces what stood at its depth, a removal clears it.
        $placed = [];
        $shown = 1;
        foreach (self::tags($this->sprites[$id], 4) as [$code, $data]) {
            if ($code === self::SHOW_FRAME) {
                if (++$shown > $frame) {
                    break;
                }
                continue;
            }
            if ($code === self::REMOVE_2 && strlen($data) >= 2) {
                unset($placed[unpack('v', $data)[1]]);
                continue;
            }
            if ($code !== self::PLACE_2 && $code !== self::PLACE_3) {
                continue;
            }
            $place = self::placement($code, $data);
            if ($place !== null) {
                $placed[$place['depth']] = $place;
            }
        }
        ksort($placed);
        foreach ($placed as $place) {
            $inner = $colors;
            if ($place['color'] !== null) {
                $inner[] = $place['color'];
            }
            $this->draw($place['id'], self::multiply($place['matrix'], $matrix), $inner, $nesting + 1, $paths);
        }
    }

    /**
     * Reads a PlaceObject2 or PlaceObject3 that places a character; null for a move or removal without one.
     *
     * @return array{depth: int, id: int, matrix: array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}, color: ?array{0: list<int>, 1: list<int>}}|null
     */
    private static function placement(int $code, string $data): ?array
    {
        $reader = new SwfBits($data);
        $flags = $reader->u8();
        $flags2 = $code === self::PLACE_3 ? $reader->u8() : 0;
        $depth = $reader->u16();
        if (($flags2 & 0x08) !== 0) {
            $reader->string();
        }
        if (($flags & 0x02) === 0) {
            return null;
        }
        $id = $reader->u16();
        $matrix = ($flags & 0x04) !== 0 ? $reader->matrix() : [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $color = ($flags & 0x08) !== 0 ? $reader->colorTransform(true) : null;

        return ['depth' => $depth, 'id' => $id, 'matrix' => $matrix, 'color' => $color];
    }

    /**
     * Returns the matrix that applies $inner first, then $outer.
     *
     * @param array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} $inner
     * @param array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} $outer
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}
     */
    private static function multiply(array $inner, array $outer): array
    {
        [$a, $b, $c, $d, $e, $f] = $inner;
        [$oa, $ob, $oc, $od, $oe, $of] = $outer;

        return [
            $a * $oa + $b * $oc, $a * $ob + $b * $od,
            $c * $oa + $d * $oc, $c * $ob + $d * $od,
            $e * $oa + $f * $oc + $oe, $e * $ob + $f * $od + $of,
        ];
    }

    /**
     * Applies colour transforms, innermost first, to an RGBA colour.
     *
     * @param array{0: int, 1: int, 2: int, 3: int} $color
     * @param list<array{0: list<int>, 1: list<int>}> $colors
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private static function transformColor(array $color, array $colors): array
    {
        foreach (array_reverse($colors) as [$multiply, $add]) {
            for ($i = 0; $i < 4; $i++) {
                $color[$i] = max(0, min(255, intdiv($color[$i] * $multiply[$i], 256) + $add[$i]));
            }
        }

        return $color;
    }

    /**
     * Converts one DefineShape into closed fill paths and open line paths, in pixels, under a matrix.
     *
     * Each edge belongs to the fill on its right (fill style 1) as drawn and to the fill on its left (fill style
     * 0) reversed; a fill's edges are then joined end to start into closed outlines.
     *
     * @param array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} $matrix
     * @return list<array{d: string, fill: ?array{0: int, 1: int, 2: int, 3: int}, stroke: ?array{0: int, 1: int, 2: int, 3: int}, width: float, bounds: array{0: float, 1: float, 2: float, 3: float}}>
     */
    private static function shapePaths(int $version, string $data, array $matrix): array
    {
        $reader = new SwfBits($data, 2);
        $reader->rect();
        if ($version === 4) {
            $reader->rect();
            $reader->u8();
        }
        $fills = [];
        $lines = [];
        self::styles($reader, $version, $fills, $lines);
        $reader->align();
        $fillBits = $reader->ub(4);
        $lineBits = $reader->ub(4);
        $fillEdges = [];
        $lineEdges = [];
        $x = 0;
        $y = 0;
        $fill0 = 0;
        $fill1 = 0;
        $line = 0;
        $fillBase = 0;
        $lineBase = 0;
        while (true) {
            if ($reader->ub(1) === 0) {
                $flags = $reader->ub(5);
                if ($flags === 0) {
                    break;
                }
                if (($flags & 0x01) !== 0) {
                    $bits = $reader->ub(5);
                    $x = $reader->sb($bits);
                    $y = $reader->sb($bits);
                }
                if (($flags & 0x02) !== 0) {
                    $index = $reader->ub($fillBits);
                    $fill0 = $index === 0 ? 0 : $fillBase + $index;
                }
                if (($flags & 0x04) !== 0) {
                    $index = $reader->ub($fillBits);
                    $fill1 = $index === 0 ? 0 : $fillBase + $index;
                }
                if (($flags & 0x08) !== 0) {
                    $index = $reader->ub($lineBits);
                    $line = $index === 0 ? 0 : $lineBase + $index;
                }
                if (($flags & 0x10) !== 0 && $version >= 2) {
                    // A new style group: its indexes start after the styles read so far.
                    $fillBase = count($fills);
                    $lineBase = count($lines);
                    self::styles($reader, $version, $fills, $lines);
                    $reader->align();
                    $fillBits = $reader->ub(4);
                    $lineBits = $reader->ub(4);
                }
                continue;
            }
            $straight = $reader->ub(1) === 1;
            $bits = $reader->ub(4) + 2;
            if ($straight) {
                $dx = 0;
                $dy = 0;
                if ($reader->ub(1) === 1) {
                    $dx = $reader->sb($bits);
                    $dy = $reader->sb($bits);
                } elseif ($reader->ub(1) === 1) {
                    $dy = $reader->sb($bits);
                } else {
                    $dx = $reader->sb($bits);
                }
                $edge = [$x, $y, null, null, $x + $dx, $y + $dy];
            } else {
                $controlX = $x + $reader->sb($bits);
                $controlY = $y + $reader->sb($bits);
                $edge = [$x, $y, $controlX, $controlY, $controlX + $reader->sb($bits), $controlY + $reader->sb($bits)];
            }
            [$x, $y] = [$edge[4], $edge[5]];
            if ($fill1 !== 0) {
                $fillEdges[$fill1][] = $edge;
            }
            if ($fill0 !== 0) {
                $fillEdges[$fill0][] = [$edge[4], $edge[5], $edge[2], $edge[3], $edge[0], $edge[1]];
            }
            if ($line !== 0) {
                $lineEdges[$line][] = $edge;
            }
        }

        $paths = [];
        foreach ($fillEdges as $index => $edges) {
            $color = $fills[$index - 1] ?? null;
            if ($color !== null && $color[3] > 0) {
                $paths[] = self::path(self::outlines($edges), $matrix, $color, null, 0.0);
            }
        }
        foreach ($lineEdges as $index => $edges) {
            [$color, $width] = $lines[$index - 1] ?? [null, 0];
            if ($color !== null && $color[3] > 0) {
                $paths[] = self::path(array_map(static fn (array $edge): array => [$edge], $edges), $matrix, null, $color, $width / 20);
            }
        }

        return array_values(array_filter($paths));
    }

    /**
     * Reads a fill style array and a line style array. A gradient fill is kept as its first colour and a bitmap
     * fill as none: the stock icons are solid colours.
     *
     * @param list<?array{0: int, 1: int, 2: int, 3: int}> $fills
     * @param list<array{0: ?array{0: int, 1: int, 2: int, 3: int}, 1: int}> $lines
     */
    private static function styles(SwfBits $reader, int $version, array &$fills, array &$lines): void
    {
        $color = static fn (): array => $version >= 3
            ? [$reader->u8(), $reader->u8(), $reader->u8(), $reader->u8()]
            : [$reader->u8(), $reader->u8(), $reader->u8(), 255];
        $fill = static function () use ($reader, $color): ?array {
            $type = $reader->u8();
            if ($type === 0x00) {
                return $color();
            }
            if ($type === 0x10 || $type === 0x12 || $type === 0x13) {
                $reader->matrix();
                $count = $reader->u8() & 0x0f;
                $first = null;
                for ($i = 0; $i < $count; $i++) {
                    $reader->u8();
                    $stop = $color();
                    $first ??= $stop;
                }
                if ($type === 0x13) {
                    $reader->u16();
                }

                return $first;
            }
            if ($type >= 0x40 && $type <= 0x43) {
                $reader->u16();
                $reader->matrix();

                return null;
            }
            throw new InvalidArgumentException('The map.swf has an unknown fill style.');
        };

        $count = $reader->u8();
        if ($count === 0xff && $version >= 2) {
            $count = $reader->u16();
        }
        for ($i = 0; $i < $count; $i++) {
            $fills[] = $fill();
        }
        $count = $reader->u8();
        if ($count === 0xff && $version >= 2) {
            $count = $reader->u16();
        }
        for ($i = 0; $i < $count; $i++) {
            $width = $reader->u16();
            if ($version < 4) {
                $lines[] = [$color(), $width];
                continue;
            }
            $reader->ub(2);
            $join = $reader->ub(2);
            $hasFill = $reader->ub(1) === 1;
            $reader->ub(11);
            if ($join === 2) {
                $reader->u16();
            }
            $lines[] = [$hasFill ? $fill() : $color(), $width];
        }
    }

    /**
     * Joins a fill's edges end to start into outlines.
     *
     * @param list<array{0: int, 1: int, 2: ?int, 3: ?int, 4: int, 5: int}> $edges
     * @return list<list<array{0: int, 1: int, 2: ?int, 3: ?int, 4: int, 5: int}>>
     */
    private static function outlines(array $edges): array
    {
        $byStart = [];
        foreach ($edges as $i => $edge) {
            $byStart[$edge[0] . ',' . $edge[1]][] = $i;
        }
        $used = [];
        $outlines = [];
        foreach ($edges as $i => $edge) {
            if (isset($used[$i])) {
                continue;
            }
            $outline = [];
            $next = $i;
            while ($next !== null && !isset($used[$next])) {
                $used[$next] = true;
                $outline[] = $edges[$next];
                $key = $edges[$next][4] . ',' . $edges[$next][5];
                $next = null;
                foreach ($byStart[$key] ?? [] as $candidate) {
                    if (!isset($used[$candidate])) {
                        $next = $candidate;
                        break;
                    }
                }
            }
            $outlines[] = $outline;
        }

        return $outlines;
    }

    /**
     * Writes outlines as SVG path data in pixels under a matrix; null when there is nothing to draw.
     *
     * @param list<list<array{0: int, 1: int, 2: ?int, 3: ?int, 4: int, 5: int}>> $outlines
     * @param array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} $matrix
     * @param ?array{0: int, 1: int, 2: int, 3: int} $fill
     * @param ?array{0: int, 1: int, 2: int, 3: int} $stroke
     * @return array{d: string, fill: ?array{0: int, 1: int, 2: int, 3: int}, stroke: ?array{0: int, 1: int, 2: int, 3: int}, width: float, bounds: array{0: float, 1: float, 2: float, 3: float}}|null
     */
    private static function path(array $outlines, array $matrix, ?array $fill, ?array $stroke, float $width): ?array
    {
        $bounds = [INF, INF, -INF, -INF];
        $point = static function (int $x, int $y) use ($matrix, &$bounds): string {
            $px = ($x * $matrix[0] + $y * $matrix[2] + $matrix[4]) / 20;
            $py = ($x * $matrix[1] + $y * $matrix[3] + $matrix[5]) / 20;
            $bounds = [min($bounds[0], $px), min($bounds[1], $py), max($bounds[2], $px), max($bounds[3], $py)];

            return self::number($px) . ' ' . self::number($py);
        };
        $d = '';
        foreach ($outlines as $outline) {
            if ($outline === []) {
                continue;
            }
            $d .= 'M' . $point($outline[0][0], $outline[0][1]);
            foreach ($outline as $edge) {
                $d .= $edge[2] === null
                    ? 'L' . $point($edge[4], $edge[5])
                    : 'Q' . $point($edge[2], $edge[3]) . ' ' . $point($edge[4], $edge[5]);
            }
            if ($fill !== null) {
                $d .= 'Z';
            }
        }

        return $d === '' ? null : ['d' => $d, 'fill' => $fill, 'stroke' => $stroke, 'width' => $width, 'bounds' => $bounds];
    }

    /**
     * Writes the paths of one icon as a standalone SVG fitted to their bounds; null when the icon draws nothing.
     *
     * @param list<array{d: string, fill: ?array{0: int, 1: int, 2: int, 3: int}, stroke: ?array{0: int, 1: int, 2: int, 3: int}, width: float, bounds: array{0: float, 1: float, 2: float, 3: float}}> $paths
     */
    private static function svg(array $paths): ?string
    {
        if ($paths === []) {
            return null;
        }
        $bounds = [INF, INF, -INF, -INF];
        $body = '';
        foreach ($paths as $path) {
            $pad = $path['width'] / 2;
            $bounds = [min($bounds[0], $path['bounds'][0] - $pad), min($bounds[1], $path['bounds'][1] - $pad),
                max($bounds[2], $path['bounds'][2] + $pad), max($bounds[3], $path['bounds'][3] + $pad)];
            $body .= '<path d="' . $path['d'] . '"';
            if ($path['fill'] !== null) {
                $body .= ' fill="' . self::hex($path['fill']) . '"' . self::opacity('fill', $path['fill']) . ' fill-rule="evenodd"';
            } else {
                $body .= ' fill="none" stroke="' . self::hex($path['stroke']) . '"' . self::opacity('stroke', $path['stroke'])
                    . ' stroke-width="' . self::number(max($path['width'], 0.05)) . '" stroke-linecap="round" stroke-linejoin="round"';
            }
            $body .= '/>';
        }
        $width = $bounds[2] - $bounds[0];
        $height = $bounds[3] - $bounds[1];
        if (!is_finite($width) || $width <= 0 || $height <= 0) {
            return null;
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="' . self::number($bounds[0]) . ' ' . self::number($bounds[1]) . ' '
            . self::number($width) . ' ' . self::number($height) . '">' . $body . '</svg>';
    }

    /**
     * Writes a colour as #rrggbb.
     *
     * @param array{0: int, 1: int, 2: int, 3: int} $color
     */
    private static function hex(array $color): string
    {
        return sprintf('#%02x%02x%02x', $color[0], $color[1], $color[2]);
    }

    /**
     * Writes a fill-opacity or stroke-opacity attribute for a colour that is not opaque.
     *
     * @param array{0: int, 1: int, 2: int, 3: int} $color
     */
    private static function opacity(string $kind, array $color): string
    {
        return $color[3] >= 255 ? '' : ' ' . $kind . '-opacity="' . self::number($color[3] / 255) . '"';
    }

    /**
     * Writes a coordinate with at most two decimals.
     */
    private static function number(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.2F', $value), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }
}
