<?php

/**
 * Reads the bit-packed values of an SWF (Flash) file: whole bytes, signed and unsigned bit fields, 16.16 fixed
 * numbers, and the RECT, MATRIX and colour-transform records MapIcons needs to draw the game's map icons.
 *
 * Reading past the end throws, so a truncated or hostile file stops the conversion instead of looping.
 */
declare(strict_types=1);

namespace Chim\Managers\LocationManager;

use InvalidArgumentException;

final class SwfBits
{
    private int $bitBuffer = 0;
    private int $bitCount = 0;

    /**
     * Starts reading at a byte offset of the data.
     */
    public function __construct(private readonly string $data, private int $position = 0)
    {
    }

    /**
     * Returns the byte offset of the next whole byte.
     */
    public function position(): int
    {
        return $this->position;
    }

    /**
     * Drops the rest of a partly read byte, so the next read starts on a byte.
     */
    public function align(): void
    {
        $this->bitBuffer = 0;
        $this->bitCount = 0;
    }

    /**
     * Reads one unsigned byte.
     */
    public function u8(): int
    {
        $this->align();
        if ($this->position >= strlen($this->data)) {
            throw new InvalidArgumentException('The SWF data ends early.');
        }

        return ord($this->data[$this->position++]);
    }

    /**
     * Reads an unsigned 16-bit little-endian number.
     */
    public function u16(): int
    {
        return $this->u8() | ($this->u8() << 8);
    }

    /**
     * Reads a zero-terminated string.
     */
    public function string(): string
    {
        $this->align();
        $end = strpos($this->data, "\0", $this->position);
        if ($end === false) {
            throw new InvalidArgumentException('The SWF data ends inside a string.');
        }
        $text = substr($this->data, $this->position, $end - $this->position);
        $this->position = $end + 1;

        return $text;
    }

    /**
     * Reads an unsigned bit field of the given width (0 to 31 bits).
     */
    public function ub(int $bits): int
    {
        $value = 0;
        for ($i = 0; $i < $bits; $i++) {
            if ($this->bitCount === 0) {
                if ($this->position >= strlen($this->data)) {
                    throw new InvalidArgumentException('The SWF data ends early.');
                }
                $this->bitBuffer = ord($this->data[$this->position++]);
                $this->bitCount = 8;
            }
            $this->bitCount--;
            $value = ($value << 1) | (($this->bitBuffer >> $this->bitCount) & 1);
        }

        return $value;
    }

    /**
     * Reads a signed (two's complement) bit field of the given width.
     */
    public function sb(int $bits): int
    {
        if ($bits === 0) {
            return 0;
        }
        $value = $this->ub($bits);

        return ($value & (1 << ($bits - 1))) !== 0 ? $value - (1 << $bits) : $value;
    }

    /**
     * Reads a signed 16.16 fixed-point bit field as a float.
     */
    public function fb(int $bits): float
    {
        return $this->sb($bits) / 65536;
    }

    /**
     * Reads a RECT and returns [xMin, xMax, yMin, yMax] in twips.
     *
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    public function rect(): array
    {
        $this->align();
        $bits = $this->ub(5);
        $rect = [$this->sb($bits), $this->sb($bits), $this->sb($bits), $this->sb($bits)];
        $this->align();

        return $rect;
    }

    /**
     * Reads a MATRIX as [scaleX, rotateSkew0, rotateSkew1, scaleY, translateX, translateY].
     *
     * A point maps to (x * scaleX + y * rotateSkew1 + translateX, x * rotateSkew0 + y * scaleY + translateY).
     *
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}
     */
    public function matrix(): array
    {
        $this->align();
        $scaleX = 1.0;
        $scaleY = 1.0;
        $skew0 = 0.0;
        $skew1 = 0.0;
        if ($this->ub(1) === 1) {
            $bits = $this->ub(5);
            $scaleX = $this->fb($bits);
            $scaleY = $this->fb($bits);
        }
        if ($this->ub(1) === 1) {
            $bits = $this->ub(5);
            $skew0 = $this->fb($bits);
            $skew1 = $this->fb($bits);
        }
        $bits = $this->ub(5);
        $translateX = (float) $this->sb($bits);
        $translateY = (float) $this->sb($bits);
        $this->align();

        return [$scaleX, $skew0, $skew1, $scaleY, $translateX, $translateY];
    }

    /**
     * Reads a colour transform; with alpha for PlaceObject2 and later. Returns [multiply RGBA, add RGBA], the
     * multipliers in 8.8 fixed point (256 = unchanged).
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    public function colorTransform(bool $withAlpha): array
    {
        $this->align();
        $hasAdd = $this->ub(1) === 1;
        $hasMultiply = $this->ub(1) === 1;
        $bits = $this->ub(4);
        $channels = $withAlpha ? 4 : 3;
        $multiply = [256, 256, 256, 256];
        $add = [0, 0, 0, 0];
        if ($hasMultiply) {
            for ($i = 0; $i < $channels; $i++) {
                $multiply[$i] = $this->sb($bits);
            }
        }
        if ($hasAdd) {
            for ($i = 0; $i < $channels; $i++) {
                $add[$i] = $this->sb($bits);
            }
        }
        $this->align();

        return [$multiply, $add];
    }
}
