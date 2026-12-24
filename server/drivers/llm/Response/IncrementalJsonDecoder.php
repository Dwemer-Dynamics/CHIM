<?php

/**
 * Decodes one JSON object that arrives in pieces, reporting each top-level field as soon as it is complete.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Response;

use Chim\Drivers\Llm\Exception\ResponseParseException;
use JsonException;

final class IncrementalJsonDecoder
{
    // Where the decoder currently is inside the top-level object.
    private const BEFORE_OBJECT = 'before_object';
    private const EXPECT_KEY_OR_END = 'expect_key_or_end';
    private const EXPECT_KEY = 'expect_key';
    private const IN_KEY = 'in_key';
    private const EXPECT_COLON = 'expect_colon';
    private const EXPECT_VALUE = 'expect_value';
    private const IN_STRING_VALUE = 'in_string_value';
    private const IN_NESTED_VALUE = 'in_nested_value';
    private const IN_SCALAR_VALUE = 'in_scalar_value';
    private const EXPECT_COMMA_OR_END = 'expect_comma_or_end';
    private const DONE = 'done';

    private const WHITESPACE = " \t\n\r";
    // Models often wrap JSON in a Markdown code block; only these wrappers are accepted.
    private const ALLOWED_OPENING_FENCES = ['```json', '```'];
    private const ALLOWED_CLOSING_FENCE = '```';

    private string $state = self::BEFORE_OBJECT;
    private int $offset = 0;
    private string $wrapperText = '';

    private string $currentKey = '';
    private string $rawToken = '';
    private bool $escapePending = false;
    private string $undecodedFragment = '';
    /** @var array<int, string> Closing brackets expected inside a nested value. */
    private array $nestingStack = [];
    private bool $inNestedString = false;
    /** @var array<string, true> Fields with multiple entries before json_decode collapses duplicate keys. */
    private array $multipleEntries = [];

    /** @var array<string, true> */
    private array $seenKeys = [];
    /** @var array<string, mixed> */
    private array $completedFields = [];
    /** @var array<string, string> */
    private array $stringFragments = [];

    public function hasMultipleEntries(string $field): bool
    {
        return isset($this->multipleEntries[$field]);
    }

    /**
     * Consumes the next piece of JSON text.
     *
     * The text can be split anywhere, even inside escape sequences or multibyte
     * characters. Malformed JSON is reported as soon as it is detected.
     *
     * @throws ResponseParseException When the text cannot be part of a valid JSON object.
     */
    public function feed(string $text): void
    {
        $length = strlen($text);
        $index = 0;

        while ($index < $length) {
            $index = match ($this->state) {
                self::IN_STRING_VALUE, self::IN_KEY => $this->consumeString($text, $index),
                self::IN_NESTED_VALUE => $this->consumeNestedValue($text, $index),
                self::IN_SCALAR_VALUE => $this->consumeScalarValue($text, $index),
                default => $this->consumeStructure($text, $index),
            };
        }

        // Make the text received so far available while a string value is still open.
        if ($this->state === self::IN_STRING_VALUE) {
            $this->emitStringFragment(false);
        }
    }

    /**
     * Confirms that the complete object has been received.
     *
     * @throws ResponseParseException When the reply was empty or ended mid-object.
     */
    public function finish(): void
    {
        if ($this->state === self::DONE) {
            return;
        }

        if ($this->state === self::BEFORE_OBJECT) {
            throw new ResponseParseException('The reply did not contain a JSON object.');
        }

        throw new ResponseParseException(
            "The reply ended before the JSON object was complete (after {$this->offset} bytes)."
        );
    }

    /**
     * Returns whether the closing brace of the top-level object has been received.
     */
    public function isComplete(): bool
    {
        return $this->state === self::DONE;
    }

    /**
     * Returns the fields completed since the last call, in the order they arrived.
     *
     * @return array<string, mixed>
     */
    public function takeCompletedFields(): array
    {
        $fields = $this->completedFields;
        $this->completedFields = [];

        return $fields;
    }

    /**
     * Returns the decoded text added to top-level string fields since the last call.
     *
     * @return array<string, string>
     */
    public function takeStringFragments(): array
    {
        $fragments = $this->stringFragments;
        $this->stringFragments = [];

        return $fragments;
    }

    /**
     * Handles one character between values: braces, keys, colons, commas, and whitespace.
     *
     * Returns the position of the next character to read.
     */
    private function consumeStructure(string $text, int $index): int
    {
        $character = $text[$index];
        $this->offset++;

        if (str_contains(self::WHITESPACE, $character) && $this->state !== self::DONE) {
            return $index + 1;
        }

        switch ($this->state) {
            case self::BEFORE_OBJECT:
                $this->consumeOpeningWrapper($character);
                break;

            case self::EXPECT_KEY_OR_END:
            case self::EXPECT_KEY:
                if ($character === '"') {
                    $this->rawToken = '';
                    $this->state = self::IN_KEY;
                } elseif ($character === '}' && $this->state === self::EXPECT_KEY_OR_END) {
                    $this->state = self::DONE;
                } else {
                    $this->fail("expected a field name but found '{$character}'");
                }
                break;

            case self::EXPECT_COLON:
                if ($character !== ':') {
                    $this->fail("expected ':' after field \"{$this->currentKey}\" but found '{$character}'");
                }
                $this->state = self::EXPECT_VALUE;
                break;

            case self::EXPECT_VALUE:
                $this->startValue($character);
                break;

            case self::EXPECT_COMMA_OR_END:
                if ($character === ',') {
                    $this->state = self::EXPECT_KEY;
                } elseif ($character === '}') {
                    $this->state = self::DONE;
                } else {
                    $this->fail("expected ',' or '}' but found '{$character}'");
                }
                break;

            case self::DONE:
                $this->consumeClosingWrapper($character);
                break;
        }

        return $index + 1;
    }

    /**
     * Accepts the opening brace, optionally preceded by a Markdown code block marker.
     */
    private function consumeOpeningWrapper(string $character): void
    {
        if ($character === '{') {
            if ($this->wrapperText !== '' && !in_array(strtolower($this->wrapperText), self::ALLOWED_OPENING_FENCES, true)) {
                $this->fail("unexpected text '{$this->wrapperText}' before the JSON object");
            }
            $this->wrapperText = '';
            $this->state = self::EXPECT_KEY_OR_END;

            return;
        }

        $this->wrapperText .= $character;
        if (!str_starts_with(self::ALLOWED_OPENING_FENCES[0], strtolower($this->wrapperText))) {
            $this->fail("unexpected text '{$this->wrapperText}' before the JSON object");
        }
    }

    /**
     * Accepts only whitespace or a closing Markdown code block marker after the object.
     */
    private function consumeClosingWrapper(string $character): void
    {
        if (str_contains(self::WHITESPACE, $character)) {
            return;
        }

        $this->wrapperText .= $character;
        if (!str_starts_with(self::ALLOWED_CLOSING_FENCE, $this->wrapperText)) {
            $this->fail('unexpected content after the end of the JSON object');
        }
    }

    /**
     * Starts reading a field value based on its first character.
     */
    private function startValue(string $character): void
    {
        $this->rawToken = '';

        if ($character === '"') {
            $this->undecodedFragment = '';
            $this->state = self::IN_STRING_VALUE;
        } elseif ($character === '{' || $character === '[') {
            $this->rawToken = $character;
            $this->nestingStack = [$character === '{' ? '}' : ']'];
            $this->inNestedString = false;
            $this->state = self::IN_NESTED_VALUE;
        } elseif (str_contains('-0123456789tfn', $character)) {
            $this->rawToken = $character;
            $this->state = self::IN_SCALAR_VALUE;
        } else {
            $this->fail("unexpected '{$character}' at the start of field \"{$this->currentKey}\"");
        }
    }

    /**
     * Reads the inside of a field name or a top-level string value up to its closing quote.
     *
     * Plain runs of text are copied in one step; escape sequences are kept as raw
     * text and decoded later, so a chunk may end in the middle of one.
     */
    private function consumeString(string $text, int $index): int
    {
        $length = strlen($text);

        while ($index < $length) {
            if ($this->escapePending) {
                $this->appendStringText($text[$index]);
                $this->escapePending = false;
                $index++;
                $this->offset++;
                continue;
            }

            $runLength = strcspn($text, '"\\', $index);
            if ($runLength > 0) {
                $this->appendStringText(substr($text, $index, $runLength));
                $index += $runLength;
                $this->offset += $runLength;
                continue;
            }

            $character = $text[$index];
            $index++;
            $this->offset++;

            if ($character === '\\') {
                $this->appendStringText($character);
                $this->escapePending = true;
                continue;
            }

            // An unescaped quote closes the string.
            if ($this->state === self::IN_KEY) {
                $this->completeKey();
            } else {
                $this->completeStringValue();
            }

            return $index;
        }

        return $index;
    }

    /**
     * Adds raw string text to the current token and, for values, to the text awaiting decoding.
     */
    private function appendStringText(string $rawText): void
    {
        $this->rawToken .= $rawText;
        if ($this->state === self::IN_STRING_VALUE) {
            $this->undecodedFragment .= $rawText;
        }
    }

    /**
     * Decodes the finished field name and rejects duplicates, which would make the reply ambiguous.
     */
    private function completeKey(): void
    {
        $key = $this->decodeJson('"' . $this->rawToken . '"', 'field name');
        if (isset($this->seenKeys[$key])) {
            $this->fail("field \"{$key}\" appears more than once");
        }

        $this->seenKeys[$key] = true;
        $this->currentKey = $key;
        $this->state = self::EXPECT_COLON;
    }

    /**
     * Records a finished top-level string value and its last unreported text.
     */
    private function completeStringValue(): void
    {
        $this->emitStringFragment(true);
        $this->completedFields[$this->currentKey] = $this->decodeJson(
            '"' . $this->rawToken . '"',
            "value of field \"{$this->currentKey}\""
        );
        $this->state = self::EXPECT_COMMA_OR_END;
    }

    /**
     * Reports the decoded text of the open string value received so far.
     *
     * Before the string closes, only text that can be decoded safely is reported:
     * an unfinished escape sequence, an unpaired half of a surrogate pair, or a
     * partial UTF-8 character stays buffered until the rest arrives.
     */
    private function emitStringFragment(bool $isFinal): void
    {
        $safeLength = $isFinal ? strlen($this->undecodedFragment) : $this->findSafeFragmentLength();
        if ($safeLength === 0) {
            return;
        }

        $rawText = substr($this->undecodedFragment, 0, $safeLength);
        $this->undecodedFragment = substr($this->undecodedFragment, $safeLength);
        $decodedText = $this->decodeJson('"' . $rawText . '"', "value of field \"{$this->currentKey}\"");

        $this->stringFragments[$this->currentKey] = ($this->stringFragments[$this->currentKey] ?? '') . $decodedText;
    }

    /**
     * Returns how many bytes of the buffered string text can be decoded without splitting a character.
     */
    private function findSafeFragmentLength(): int
    {
        $rawText = $this->undecodedFragment;
        $length = strlen($rawText);
        $safeLength = $length;
        $position = strpos($rawText, '\\');

        while ($position !== false) {
            $escapeLength = 2;
            if (($rawText[$position + 1] ?? '') === 'u') {
                $codeUnit = substr($rawText, $position + 2, 4);
                // A high surrogate must be decoded together with the low surrogate that follows it.
                $isHighSurrogate = strlen($codeUnit) === 4 && ctype_xdigit($codeUnit)
                    && hexdec($codeUnit) >= 0xD800 && hexdec($codeUnit) <= 0xDBFF;
                $escapeLength = $isHighSurrogate ? 12 : 6;
            }

            if ($position + $escapeLength > $length) {
                $safeLength = $position;
                break;
            }
            $position = strpos($rawText, '\\', $position + $escapeLength);
        }

        // Step back over an incomplete multibyte character at the end.
        $stepsBack = 0;
        while ($safeLength > 0 && $stepsBack < 4 && !mb_check_encoding(substr($rawText, 0, $safeLength), 'UTF-8')) {
            $safeLength--;
            $stepsBack++;
        }

        return $safeLength;
    }

    /**
     * Reads an object or array value, tracking brackets and strings until it closes.
     *
     * The complete value is decoded once, so nested content is validated exactly
     * as json_decode() would validate it.
     */
    private function consumeNestedValue(string $text, int $index): int
    {
        $length = strlen($text);

        while ($index < $length) {
            $specialCharacters = $this->inNestedString ? '"\\' : '"{}[],';
            $runLength = $this->escapePending ? 0 : strcspn($text, $specialCharacters, $index);
            if ($runLength > 0) {
                $this->rawToken .= substr($text, $index, $runLength);
                $index += $runLength;
                $this->offset += $runLength;
                continue;
            }

            $character = $text[$index];
            $this->rawToken .= $character;
            $index++;
            $this->offset++;

            if ($this->escapePending) {
                $this->escapePending = false;
            } elseif ($this->inNestedString) {
                if ($character === '\\') {
                    $this->escapePending = true;
                } elseif ($character === '"') {
                    $this->inNestedString = false;
                }
            } elseif ($character === '"') {
                $this->inNestedString = true;
            } elseif ($character === '{' || $character === '[') {
                $this->nestingStack[] = $character === '{' ? '}' : ']';
            } elseif ($character === ',') {
                if (count($this->nestingStack) === 1) {
                    $this->multipleEntries[$this->currentKey] = true;
                }
            } elseif (array_pop($this->nestingStack) !== $character) {
                $this->fail("mismatched '{$character}' in field \"{$this->currentKey}\"");
            } elseif ($this->nestingStack === []) {
                $this->completedFields[$this->currentKey] = $this->decodeJson(
                    $this->rawToken,
                    "value of field \"{$this->currentKey}\""
                );
                $this->state = self::EXPECT_COMMA_OR_END;

                return $index;
            }
        }

        return $index;
    }

    /**
     * Reads a number, true, false, or null value up to the character that ends it.
     *
     * The ending character is left for the structure reader, since it is a comma,
     * closing brace, or whitespace.
     */
    private function consumeScalarValue(string $text, int $index): int
    {
        $runLength = strcspn($text, self::WHITESPACE . ',}', $index);
        $this->rawToken .= substr($text, $index, $runLength);
        $this->offset += $runLength;
        $index += $runLength;

        if ($index < strlen($text)) {
            $this->completedFields[$this->currentKey] = $this->decodeJson(
                $this->rawToken,
                "value of field \"{$this->currentKey}\""
            );
            $this->state = self::EXPECT_COMMA_OR_END;
        }

        return $index;
    }

    /**
     * Decodes one complete JSON token, reporting a parse error instead of a PHP warning.
     */
    private function decodeJson(string $json, string $description): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->fail("invalid {$description} ({$exception->getMessage()})");
        }
    }

    /**
     * Stops decoding with a message that says where the JSON went wrong.
     */
    private function fail(string $reason): never
    {
        throw new ResponseParseException("Malformed JSON in the reply near byte {$this->offset}: {$reason}.");
    }
}
