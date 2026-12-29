<?php

/**
 * Prepares the one approved sound tag an NPC reply may speak, and the words everyone else keeps.
 *
 * The tag list comes from the answering NPC's voice connector. The spoken message
 * may open with one of those sounds. Subtitles, history, lip-sync and the narrator
 * receive the same words with approved sound tags removed. Only the NPC's own
 * synthesis receives the opening sound, written as a single leading tag.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Drivers\Tts\DeliveryCues;
use Chim\Drivers\Tts\TTSWrapper;
use Throwable;

final class SpeechTagSpeech
{
    /** How many connector sounds the fixed instruction may name. */
    private const MAX_TAGS = 8;

    /** A finished bracket tag at the start of the buffer: short, one line, no nested bracket. */
    private const TAG = '/^\[([^\[\]\r\n]{1,40})\]/';

    private const MAX_TAG_BYTES = 42;

    /** Text still waiting to be checked, so a tag split across updates stays intact. */
    private string $pending = '';

    /** The one opening sound for NPC synthesis, or '' when this reply has none. */
    private string $prefix = '';

    /** True until the message has opened with something other than a leading sound tag. */
    private bool $atOpening = true;

    /** Skip padding around an opening tag, even if the padding comes in a later fragment. */
    private bool $skipOpeningPadding = false;

    /** Only the first leading tag may become a sound. */
    private bool $sawOpeningTag = false;

    /**
     * @param list<string> $allowed Canonical sound names, without brackets.
     */
    private function __construct(private readonly array $allowed)
    {
    }

    /**
     * Starts a pass over one reply. An empty list leaves every character as it arrived.
     *
     * @param list<string> $allowed Canonical sound names, without brackets.
     */
    public static function begin(array $allowed): self
    {
        return new self(array_values($allowed));
    }

    /**
     * Returns the sounds this connector will perform, or none when it will not.
     *
     * A missing connector, a provider that does not perform sounds, and a failure
     * while reading the connector all return none, so the reply is unchanged.
     *
     * @return list<string>
     */
    public static function approvedSounds(?int $connectorId): array
    {
        if ($connectorId === null) {
            return [];
        }
        try {
            $speech = TTSWrapper::fromConnectorId($connectorId);
            if (($speech->getCapabilities()['supports_non_verbal_sounds'] ?? false) !== true) {
                return [];
            }

            return self::canonicalTags($speech->getNonVerbalTags());
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('SpeechTagSpeech', 'Reading the speech connector tags', $exception);
            return [];
        }
    }

    /**
     * Keeps the connector's own sound names that are safe to write in the prompt and the voice request.
     *
     * Names stay in the connector's order. Duplicates and anything that is not a
     * short lowercase token are left out. The instruction never grows past MAX_TAGS.
     *
     * @param array<mixed> $tags
     * @return list<string>
     */
    public static function canonicalTags(array $tags): array
    {
        $approved = [];
        foreach ($tags as $tag) {
            if (!is_string($tag)) {
                continue;
            }
            $name = strtolower(trim($tag));
            if ($name === 'clear throat') {
                $name = 'clear_throat';
            }
            if (preg_match('/^[a-z0-9_]{1,32}$/', $name) !== 1 || isset($approved[$name])) {
                continue;
            }
            $approved[$name] = $name;
            if (count($approved) >= self::MAX_TAGS) {
                break;
            }
        }

        return array_values($approved);
    }

    /**
     * The fixed sentence that offers only those sounds, at the start of the spoken message.
     *
     * Empty when there is nothing to offer. It does not ask for emotion, style or a tag anywhere else.
     *
     * @param list<string> $tags Canonical sound names, without brackets.
     */
    public static function instruction(array $tags): string
    {
        if ($tags === []) {
            return '';
        }
        $shown = [];
        foreach ($tags as $tag) {
            $shown[] = '[' . $tag . ']';
        }

        return 'If a sound fits the spoken message, begin it with exactly one of these tags and no other bracketed tag: '
            . implode(', ', $shown)
            . '. Put that tag at the very start, then the words. If none fits, begin with the words.';
    }

    /**
     * Removes approved sound tags from a finished message, using the same rules as a streamed reply.
     *
     * An empty allow-list returns the message unchanged, including its spaces.
     *
     * @param list<string> $allowed Canonical sound names, without brackets.
     */
    public static function display(string $text, array $allowed): string
    {
        if ($allowed === []) {
            return $text;
        }
        $stream = self::begin($allowed);

        return $stream->push($text) . $stream->finish();
    }

    /**
     * Forgets a pass that was started and then discarded, so the next attempt reads the message again.
     */
    public function reset(): void
    {
        $this->pending = '';
        $this->prefix = '';
        $this->atOpening = true;
        $this->skipOpeningPadding = false;
        $this->sawOpeningTag = false;
    }

    /**
     * Releases the next visible characters of a streamed message.
     *
     * With no approved sounds, the fragment is returned exactly. Otherwise a tag
     * that is still arriving stays held until it is complete.
     */
    public function push(string $fragment): string
    {
        if ($this->allowed === []) {
            return $fragment;
        }
        $this->pending .= $fragment;

        return $this->drain(false);
    }

    /**
     * Releases whatever the end of the message still holds.
     *
     * An unfinished bracket is ordinary text and is preserved.
     */
    public function finish(): string
    {
        if ($this->allowed === []) {
            return '';
        }
        $out = $this->drain(true);
        $rest = $this->pending;
        $this->pending = '';

        return $out . $rest;
    }

    /**
     * Gives the first audible NPC words any opening sound that the provider should perform.
     *
     * Empty words do not use up the sound, and a later NPC line can still take it.
     * Narration must not call this: the narrator never receives the tag.
     */
    public function takeNpcSound(string $words): ?string
    {
        if ($this->prefix === '' || trim($words) === '' || DeliveryCues::isCueOnly($words)) {
            return null;
        }
        $sound = $this->prefix;
        $this->prefix = '';

        return $sound;
    }

    /**
     * Removes approved sound tags without changing word boundaries across updates.
     * An opener is held only while it could still form an approved sound.
     */
    private function drain(bool $flush): string
    {
        $out = '';
        while ($this->pending !== '') {
            if ($this->skipOpeningPadding) {
                $this->pending = ltrim($this->pending, " \t");
                if ($this->pending === '') {
                    break;
                }
                $this->skipOpeningPadding = false;
            }
            $length = strcspn($this->pending, '[');
            if ($length > 0) {
                $visible = substr($this->pending, 0, $length);
                $out .= $visible;
                $this->pending = substr($this->pending, $length);
                if (trim($visible) !== '') {
                    $this->atOpening = false;
                }
                continue;
            }
            if (preg_match(self::TAG, $this->pending, $match) === 1 && strlen($match[0]) <= self::MAX_TAG_BYTES) {
                $name = strtolower(trim($match[1]));
                if ($name === 'clear throat') {
                    $name = 'clear_throat';
                }
                $this->pending = substr($this->pending, strlen($match[0]));
                if (!in_array($name, $this->allowed, true)) {
                    $out .= $match[0];
                    $this->atOpening = false;
                    continue;
                }
                if ($this->atOpening && !$this->sawOpeningTag) {
                    $this->prefix = $name;
                }
                $this->skipOpeningPadding = $this->atOpening;
                $this->sawOpeningTag = true;
                continue;
            }

            $delimiter = strcspn($this->pending, "[]\r\n", 1);
            if (!$flush && $delimiter === strlen($this->pending) - 1 && strlen($this->pending) < self::MAX_TAG_BYTES) {
                break;
            }
            $out .= '[';
            $this->pending = substr($this->pending, 1);
            $this->atOpening = false;
        }

        return $out;
    }
}
