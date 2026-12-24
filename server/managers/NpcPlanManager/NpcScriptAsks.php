<?php

/**
 * The model calls of NPC script nodes (decide, ask), run beside the npc-plan worker so a slow model never holds it.
 *
 * start() writes the request to a file and launches bin/npc-script-ask.php for it, which answers with answer() and
 * writes the answer file; the interpreter reads it with result() on a later run and lets both files go with forget().
 * A decide asks CHIM's decision model (TypedChoice) and always answers, with the first option when no model gives a
 * usable answer; an ask sends a short prompt to the Global dialogue connector, as a plugin's talk ask does
 * (PluginAsks). Files older than an hour are swept, so a script that ended meanwhile leaves nothing behind.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcPlanManager;

use Chim\Lib\Logger;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\TypedChoice;
use Chim\Managers\PluginManager\Api\LlmService;
use Chim\Managers\PluginManager\PluginAsks;
use Closure;
use InvalidArgumentException;
use Throwable;

class NpcScriptAsks
{
    public const DIRECTORY = __DIR__ . '/../../cache/npc-script-asks';
    private const COMMAND = __DIR__ . '/../../bin/npc-script-ask.php';
    private const SWEEP_SECONDS = 3600;
    private const ID_PATTERN = '/\A[0-9a-z-]{1,80}\z/';

    /**
     * @param (Closure(string): void)|null $launch Starts the answer for an ask id whose request file is written; the
     *        default launches bin/npc-script-ask.php in the background. Tests answer at once instead.
     */
    public function __construct(private readonly ?Closure $launch = null, private readonly string $directory = self::DIRECTORY)
    {
    }

    /**
     * Writes the request and starts answering it. Starting the same ask id again only answers it again.
     *
     * @param array<string, mixed> $request {kind: decide, question, options, context} or {kind: talk, prompt, max_words}.
     */
    public function start(string $askId, array $request): void
    {
        if (preg_match(self::ID_PATTERN, $askId) !== 1) {
            throw new InvalidArgumentException('An ask id is lowercase letters, digits and dashes.');
        }
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0775, true);
        }
        $this->sweep();
        $this->write($this->path($askId, 'request'), $request);
        if ($this->launch !== null) {
            ($this->launch)($askId);

            return;
        }
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::COMMAND) . ' ' . escapeshellarg($askId);
        if (PHP_OS_FAMILY === 'Windows') {
            pclose(popen('start /B "" ' . $command, 'r'));
        } else {
            exec($command . ' > /dev/null 2>&1 &');
        }
    }

    /**
     * The request of an ask id, for the process that answers it; null when it is gone.
     *
     * @return array<string, mixed>|null
     */
    public function request(string $askId): ?array
    {
        return preg_match(self::ID_PATTERN, $askId) === 1 ? $this->read($this->path($askId, 'request')) : null;
    }

    /**
     * The answer of an ask id once it is written: {choice, source, reason} for decide, {text} or {error} for talk.
     *
     * @return array<string, mixed>|null
     */
    public function result(string $askId): ?array
    {
        return $this->read($this->path($askId, 'answer'));
    }

    /**
     * Writes the answer of an ask id; written whole, so a reader never sees half of it.
     *
     * @param array<string, mixed> $answer
     */
    public function store(string $askId, array $answer): void
    {
        $this->write($this->path($askId, 'answer'), $answer);
    }

    /** Lets an ask's files go once its node is settled or its script stopped. */
    public function forget(string $askId): void
    {
        if (preg_match(self::ID_PATTERN, $askId) === 1) {
            @unlink($this->path($askId, 'request'));
            @unlink($this->path($askId, 'answer'));
        }
    }

    /**
     * Answers one request with the models. Never throws: a talk that fails answers {error: model_failed}.
     *
     * @param array<string, mixed> $request
     * @param (Closure(list<array{role: string, content: string}>, int): string)|null $chat Sends a talk's messages with
     *        its max_tokens; the Global dialogue connector when left out.
     * @return array<string, mixed>
     */
    public static function answer(array $request, ?TypedChoice $choice = null, ?Closure $chat = null): array
    {
        try {
            if (($request['kind'] ?? null) === 'decide') {
                $options = array_values(array_map('strval', $request['options'] ?? []));
                $result = ($choice ?? TypedChoice::forConnector())->choose(new ChoiceQuestion(
                    purpose: 'npc_script.decide',
                    instruction: mb_substr((string) $request['question'], 0, 2000),
                    context: is_array($request['context'] ?? null) ? $request['context'] : [],
                    options: array_map(static fn (string $option): array => ['id' => $option, 'description' => $option], $options),
                    fallback: $options[0],
                ));

                return ['choice' => $result->chosen, 'source' => $result->source, 'reason' => $result->reason];
            }
            $maxWords = (int) ($request['max_words'] ?? PluginAsks::DEFAULT_MAX_WORDS);
            $messages = [
                ['role' => 'system', 'content' => "Answer in at most {$maxWords} words of plain text, with no preamble."],
                ['role' => 'user', 'content' => (string) $request['prompt']],
            ];
            $maxTokens = min(4000, $maxWords * 4 + 32);
            $text = $chat !== null ? $chat($messages, $maxTokens)
                : (new LlmService('npc-script', static fn (string $setting): int => 0))->chat($messages, null, ['max_tokens' => $maxTokens]);
            $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            return ['text' => mb_substr(implode(' ', array_slice($words, 0, $maxWords)), 0, PluginAsks::MAX_TEXT_CHARACTERS)];
        } catch (Throwable $error) {
            Logger::log(Logger::WARN, 'NpcScript', 'npc_script_ask_failed (' . $error::class . '): ' . mb_substr($error->getMessage(), 0, 200));

            return ['error' => 'model_failed'];
        }
    }

    private function path(string $askId, string $part): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . "{$askId}.{$part}.json";
    }

    /** @param array<string, mixed> $data */
    private function write(string $file, array $data): void
    {
        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        rename($temporary, $file);
    }

    /** @return array<string, mixed>|null */
    private function read(string $file): ?array
    {
        $text = is_file($file) ? @file_get_contents($file) : false;
        $data = is_string($text) ? json_decode($text, true) : null;

        return is_array($data) ? $data : null;
    }

    /** Removes files of asks nobody came back for. */
    private function sweep(): void
    {
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
            if (filemtime($file) < time() - self::SWEEP_SECONDS) {
                @unlink($file);
            }
        }
    }
}
