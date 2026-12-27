<?php

/**
 * Hands distro assistant turns to the DwemerDistro Launcher's assistant (DwemerDistro Core), the one brain.
 *
 * CHIM supplies only tools and front ends. A web or game turn is stored as queued with its surface flags
 * (queue()), and the "assistant" worker (AssistantWorker) moves it on: it registers CHIM's tools and
 * instructions with Core, submits the question to the conversation's Core conversation, follows the request and
 * finishes the turn with Core's answer. No FPM request waits for Core. While the model works, Core calls each CHIM
 * tool back through POST /api/v1/assistant/tool (toolCall()), which runs it at once through AssistantTools::step and
 * keeps the game action and console commands for the answer. Core picks the engine the user chose in the Launcher.
 */
declare(strict_types=1);

namespace Chim\Managers\AssistantManager;

use Chim\Core\Entities\System\AssistantStore;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Workers\Supervisor\WorkerWake;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class AssistantRelay
{
    public const WORKER = 'assistant';
    // A turn gives up after this long: Core's longest queue wait (600 s) plus a long model turn.
    public const TURN_SECONDS = 900;
    // The game hears "waiting" once its request has queued in Core this long.
    private const WAITING_AFTER_SECONDS = 4;
    private const EMPTY_COLLECTED = ['game_action' => null, 'console' => [], 'changed' => false];

    // Whether this process already registered the tool manifest with Core.
    private static bool $registered = false;

    /**
     * Marks an accepted turn for the DwemerDistro assistant and wakes the worker that submits it. Every web and game
     * turn goes this way.
     *
     * @param array{surface: string, page?: ?string, game_actions?: bool, console?: bool, progress?: bool} $context
     */
    public static function queue(string $turnId, string $question, array $context, ?int $messageId = null): void
    {
        AssistantStore::saveTurnData($turnId, [
            'question' => $question, 'context' => $context, 'message_id' => $messageId, 'collected' => self::EMPTY_COLLECTED,
        ]);
        (new WorkerWake())->signal(self::WORKER);
    }

    /**
     * Cancels a turn's Core request, best-effort; the turn itself is cancelled by AssistantRunner::cancel.
     *
     * @param array<string, mixed>|null $turn
     */
    public static function cancelCore(?array $turn): void
    {
        if (!is_string($turn['core_request_id'] ?? null)) {
            return;
        }
        try {
            CoreOperations::cancelRequest($turn['core_request_id']);
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'AssistantRelay', 'core_cancel_failed (' . $exception::class . ')');
        }
    }

    /**
     * One pass of the worker over the open turns: submits new ones and finishes those Core answered. Returns how
     * many turns finished and how many are still open.
     *
     * @return array{done: int, open: int}
     */
    public static function advance(): array
    {
        $done = 0;
        $open = 0;
        foreach (AssistantStore::distroTurns() as $turn) {
            try {
                $finished = self::advanceTurn($turn);
            } catch (Throwable $exception) {
                // Core unreachable or refusing: the turn fails with a clear line instead of waiting forever.
                Logger::log(Logger::ERROR, 'AssistantRelay', 'turn_failed (' . $exception->getMessage() . ')');
                self::finish($turn, 'failed', self::unreachableText($exception));
                $finished = true;
            }
            $finished ? $done++ : $open++;
        }

        return ['done' => $done, 'open' => $open];
    }

    /**
     * Moves one open turn on; returns whether it finished.
     *
     * @param array<string, mixed> $turn
     */
    private static function advanceTurn(array $turn): bool
    {
        if (time() - strtotime((string) $turn['created_at']) > self::TURN_SECONDS) {
            self::cancelCore($turn);
            self::finish($turn, 'failed', 'The DwemerDistro assistant took too long. Please try again.');

            return true;
        }
        if ($turn['state'] === 'queued') {
            self::submit($turn);

            return false;
        }
        if (!is_string($turn['core_request_id'] ?? null)) {
            return false;
        }
        if (isset($turn['data']['tool_blocker'])) {
            self::finish($turn, 'failed', $turn['data']['tool_blocker']);

            return true;
        }
        $request = CoreOperations::request($turn['core_request_id']);
        if (in_array($request['state'], ['queued', 'running'], true)) {
            if ($request['state'] === 'queued') {
                self::tellWaiting($turn);
            }

            return false;
        }
        self::finish($turn, $request['state'], $request['answer']);

        return true;
    }

    /**
     * Submits a queued turn to its conversation's Core conversation and marks it running.
     *
     * @param array<string, mixed> $turn
     */
    private static function submit(array $turn): void
    {
        if (!self::$registered) {
            $problem = self::toolsProblem();
            if ($problem !== null) {
                Logger::log(Logger::ERROR, 'AssistantRelay', "tool_manifest_refused ({$problem})");
                throw new RuntimeException('core_manifest_too_large');
            }
            // Each worker run is a new process, so a deploy's new tools reach Core with the next turn; Core raises
            // the manifest revision only when they changed.
            CoreOperations::registerTools(['tools' => AssistantTools::schemas(), 'instructions' => self::instructions()]);
            self::$registered = true;
        }
        $coreConversation = $turn['core_conversation_id'] ?? null;
        if (!is_string($coreConversation)) {
            $coreConversation = CoreOperations::createConversation();
            AssistantStore::setCoreConversation((string) $turn['conversation_id'], $coreConversation);
        }
        $context = $turn['data']['context'] ?? ['surface' => 'web'];
        $where = ($context['surface'] ?? 'web') === 'game'
            ? '[In game'
            : '[Web page' . (is_string($context['page'] ?? null) ? ': ' . $context['page'] : '');
        // The active playthrough, so routes and rows scoped to one are read for the right one.
        try {
            $playthrough = Playthrough::findActiveId();
        } catch (Throwable) {
            $playthrough = null;
        }
        $where .= (is_string($playthrough) ? '; active playthrough ' . $playthrough : '') . ']';
        // The turn id is the idempotency key, so a run that stopped after submitting finds the same request again.
        $request = CoreOperations::startRequest($coreConversation, $where . ' ' . (string) ($turn['data']['question'] ?? ''), '', 'chim-' . $turn['id']);
        AssistantStore::saveTurnData((string) $turn['id'], $turn['data'], $request['id']);
        if (!AssistantStore::moveTurn((string) $turn['id'], ['queued'], 'running')) {
            // Cancelled while it was being submitted.
            self::cancelCore(['core_request_id' => $request['id']]);
        }
    }

    /**
     * Tells the player once that the request waits for the DwemerDistro assistant (a game that asked for progress).
     *
     * @param array<string, mixed> $turn
     */
    private static function tellWaiting(array $turn): void
    {
        $data = $turn['data'];
        if (($data['context']['progress'] ?? false) !== true || ($data['waiting_sent'] ?? false) === true
            || time() - strtotime((string) $turn['created_at']) < self::WAITING_AFTER_SECONDS || !is_string($turn['playthrough_id'] ?? null)) {
            return;
        }
        AssistantStore::changeTurnData((string) $turn['id'], static fn (array $current): array => ['waiting_sent' => true] + $current);
        $messages = MessageHandler::createDefault();
        $message = $messages->enqueue($messages->createRequest('assistant:' . $turn['playthrough_id']), 'assistant', new DateTimeImmutable('+120 seconds'));
        $messages->complete($message->id, ['operation_id' => $turn['operation_id'], 'outcome' => 'waiting', 'name' => AssistantSettings::DEFAULT_NAME]);
    }

    /**
     * Finishes a turn with Core's outcome: stores the answer and, in game, completes the plugin's message with the
     * spoken form, its audio and the game action and console commands the turn's tool calls collected.
     *
     * @param array<string, mixed> $turn
     */
    private static function finish(array $turn, string $coreState, string $answer): void
    {
        $turnId = (string) $turn['id'];
        // A turn cancelled meanwhile (new message, cell change, Cancel) keeps no answer and runs nothing.
        $current = is_string($turn['core_request_id'] ?? null) ? AssistantStore::turnByCoreRequest($turn['core_request_id']) : null;
        $current ??= ['state' => AssistantStore::turn($turnId)['state'] ?? null, 'data' => $turn['data']];
        if (!in_array($current['state'], ['queued', 'running'], true)) {
            return;
        }
        // A callback can stop a loop while this worker is polling Core. Keep the reason even if Core reports cancellation.
        if (isset($current['data']['tool_blocker'])) {
            $coreState = 'failed';
            $answer = $current['data']['tool_blocker'];
        }
        $completed = $coreState === 'completed' && trim($answer) !== '';
        $text = match (true) {
            $completed => $answer,
            trim($answer) !== '' && $coreState === 'failed' => $answer,
            $coreState === 'cancelled' => '',
            default => 'The DwemerDistro assistant could not answer. Please try again.',
        };
        $result = AssistantService::answer($text, null);
        if ($result['text'] !== '') {
            AssistantStore::addMessage((string) $turn['conversation_id'], $turnId, 'assistant', $result['text'], ['spoken' => $result['spoken'], 'failed' => !$completed]);
        }
        AssistantStore::touch((string) $turn['conversation_id']);
        $state = $completed ? 'completed' : ($coreState === 'cancelled' ? 'cancelled' : 'failed');
        if (!AssistantStore::moveTurn($turnId, ['queued', 'running'], $state, $completed ? null : $coreState)) {
            return;
        }
        $messageId = $turn['data']['message_id'] ?? null;
        if (!is_int($messageId)) {
            return;
        }
        $collected = $current['data']['collected'] ?? self::EMPTY_COLLECTED;
        $payload = [
            'operation_id' => $turn['operation_id'], 'outcome' => $completed ? 'ready' : ($state === 'cancelled' ? 'cancelled' : 'failed'),
            'name' => AssistantSettings::DEFAULT_NAME, 'text' => $result['text'], 'spoken' => $result['spoken'], 'audio_token' => null,
            'action' => $completed ? ($collected['game_action'] ?? null) : null, 'console' => $completed ? ($collected['console'] ?? []) : [],
        ];
        if ($state !== 'cancelled' && $result['spoken'] !== '') {
            try {
                $payload['audio_token'] = AssistantAudio::prepare($result['spoken']);
            } catch (Throwable $exception) {
                Logger::log(Logger::WARN, 'AssistantRelay', 'game_audio_failed (' . $exception::class . ')');
            }
        }
        try {
            MessageHandler::createDefault()->complete($messageId, $payload);
        } catch (Throwable) {
            Logger::log(Logger::ERROR, 'AssistantRelay', 'game_result_notification_failed');
        }
    }

    /**
     * Runs one CHIM tool for Core's model, within its turn, and returns {success, text} for Core.
     *
     * @param array<mixed> $body {conversation, request, call, tool, arguments} from Core's callback
     * @return array{success: bool, text: string}
     * @throws InvalidArgumentException When the call names no running turn of this conversation.
     */
    public static function toolCall(array $body): array
    {
        $request = $body['request'] ?? null;
        $tool = $body['tool'] ?? null;
        $args = $body['arguments'] ?? [];
        $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
        $turn = is_string($request) && preg_match($uuid, $request) === 1 ? AssistantStore::turnByCoreRequest($request) : null;
        if ($turn === null || $turn['state'] !== 'running' || !is_string($tool) || !is_array($args)) {
            throw new InvalidArgumentException('no_turn');
        }
        $conversation = AssistantStore::conversation((string) $turn['conversation_id']);
        if ($conversation === null || ($conversation['core_conversation_id'] ?? null) !== ($body['conversation'] ?? null)) {
            throw new InvalidArgumentException('no_turn');
        }
        if (isset($turn['data']['tool_blocker'])) {
            return ['success' => false, 'text' => $turn['data']['tool_blocker']];
        }
        $context = is_array($turn['data']['context'] ?? null) ? $turn['data']['context'] : ['surface' => 'web'];
        $before = ($turn['data']['collected'] ?? []) + self::EMPTY_COLLECTED;
        $step = AssistantTools::step((string) $turn['conversation_id'], (string) $turn['id'], $tool, $args, $context, $before);
        if (!$step['ok']) {
            // Keep only fingerprints in the locked turn row. An intervening lookup must not restart a failing loop.
            $key = hash('sha256', serialize([$tool, self::orderedArguments($args), $step['text']]));
            $status = $tool === 'chim_api' ? (json_decode($step['text'], true)['status'] ?? null) : null;
            $reason = match ($status) {
                412 => 'The saved version changed. Review it before saving.',
                428 => 'The current revision is required.',
                default => is_int($status) ? "The server returned HTTP {$status}." : 'Check the failed step in the conversation.',
            };
            $name = preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $tool) ? $tool : 'tool';
            $blocker = null;
            AssistantStore::changeTurnData((string) $turn['id'], static function (array $data) use ($key, $name, $reason, &$blocker): array {
                if (isset($data['failed_calls'][$key]) && !isset($data['tool_blocker'])) {
                    $blocker = $data['tool_blocker'] = "Stopped because the same {$name} call failed twice. {$reason}";
                }
                $data['failed_calls'][$key] = true;

                return $data;
            });
            if ($blocker !== null) {
                // Interrupt before the model starts another round. The worker delivers the failure on both surfaces.
                self::cancelCore($turn);
            }

            return ['success' => false, 'text' => $blocker ?? $step['text']];
        }
        // Parallel calls of one turn each add only what this call collected; the row lock keeps both.
        $action = $before['game_action'] === null ? $step['collected']['game_action'] : null;
        $commands = array_slice($step['collected']['console'], count($before['console']));
        if ($action !== null || $commands !== []) {
            AssistantStore::changeTurnData((string) $turn['id'], static function (array $data) use ($action, $commands): array {
                $collected = ($data['collected'] ?? []) + self::EMPTY_COLLECTED;
                $collected['game_action'] ??= $action;
                $collected['console'] = array_slice([...$collected['console'], ...$commands], 0, AssistantTools::MAX_CONSOLE_COMMANDS);

                return ['collected' => $collected] + $data;
            });
        }

        return ['success' => $step['ok'], 'text' => $step['text']];
    }

    /** Object key order may change between attempts. Preserve the order of lists such as script steps. */
    private static function orderedArguments(array $args): array
    {
        if (!array_is_list($args)) {
            ksort($args);
        }
        foreach ($args as $key => $value) {
            if (is_array($value)) {
                $args[$key] = self::orderedArguments($value);
            }
        }

        return $args;
    }

    /**
     * The CHIM instructions Core gives its model beside the tools (Codex developer instructions, OpenRouter turn
     * instructions).
     */
    private static function instructions(): string
    {
        $interface = <<<TEXT
CHIM interface rules
These tools belong to CHIM, an AI NPC mod for Skyrim whose server runs in this DwemerDistro. With them you read and manage the user's CHIM settings, connectors, database and logs, do anything the CHIM web pages can do (chim_api), restart distro services, and act in the player's game.
Each user message starts with where the user is and, when there is one, the active playthrough id. Many routes and rows are per playthrough: pass that id (playthrough_id or playthrough, as the page does) when you read or change them, because a list without it may show only built-in previews. [Web page: name] comes from the CHIM web pages: plain text, short paragraphs or short lists. [In game] comes from inside Skyrim, by text or voice: answer in two or three short plain sentences, because the first ones are spoken aloud; never roleplay and never mention NPC private thoughts. game_action and console work only for [In game] messages; they run as your answer is shown, with no confirmation, so say them as done.
- For a requested CSV file use export_csv in web chat. The chat adds Download CSV itself. Report the row count and 15-minute expiry, never invent a link. In game, direct the player to ask in the CHIM web Assistant.
- When the user asks for a change, make it with the change tool (set_setting, chim_api, sql_write, service_operation, game_action, console, npc_plan create or cancel, npc_script run, cancel, save or delete, npc_trigger add, edit or remove), then say plainly what you did and the result. Never say you changed something unless a tool did it in this turn.
- If a tool fails, correct the cause or report the blocker and any changes already made. Do not repeat a failed call unchanged.
- Settings, connectors and database rows are shown as stored, API keys included; show them when the user asks.
- Use only arguments supported by the current tools. If chim_api lacks if_match, direct the user to Prompts Manager for edits that require it.
- Before any additem or placeatme of an item, look its form ID up with sql_read as the console tool says; guess a vanilla ID only when the lookup finds nothing. Useful console commands: coc <cell editor ID>, killall, psb, fw <weather ID>, tgm, tcl, player.additem <form ID> <count>, player.placeatme <form ID> <count>, set gamehour to <0-23>, player.setlevel <n>, setav and modav.
TEXT;
        // A missing or incomplete guide must not disable chat or displace the interface rules.
        $limit = AssistantTools::MAX_CORE_INSTRUCTIONS - strlen($interface) - 2;
        $path = __DIR__ . '/../../ASSISTANT_GUIDE.md';
        $guide = $limit > 0 && is_file($path) && !is_link($path)
            ? @file_get_contents($path, false, null, 0, $limit + 1) : false;
        if (!is_string($guide) || strlen($guide) > $limit || !mb_check_encoding($guide, 'UTF-8') || str_contains($guide, "\0")) {
            return $interface;
        }

        return trim($guide) . "\n\n" . $interface;
    }

    /**
     * Says why DwemerDistro Core would refuse CHIM's tools and instructions, or null when they fit its limits.
     */
    public static function toolsProblem(): ?string
    {
        return AssistantTools::manifestProblem(AssistantTools::schemas(), self::instructions());
    }

    /**
     * Words a failure to reach Core for the user.
     */
    private static function unreachableText(Throwable $exception): string
    {
        return match ($exception->getMessage()) {
            'core_token_missing', 'core_unreachable' => 'The DwemerDistro assistant is not reachable. Update DwemerDistro and make sure it is running.',
            'core_manifest_too_large', 'core_invalid_manifest' => 'The DwemerDistro assistant refused CHIM\'s tools. '
                . (self::toolsProblem() ?? 'DwemerDistro may be older or stricter than this CHIM server.') . ' Update CHIM and DwemerDistro.',
            'core_request_limit', 'core_request_running', 'core_session_limit', 'core_queue_full' => 'The DwemerDistro assistant is busy. Try again in a moment.',
            default => 'The DwemerDistro assistant could not take the question. Please try again.',
        };
    }
}
