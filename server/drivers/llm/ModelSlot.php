<?php

/** One in-flight generation per endpoint and model, shared by web requests and workers. */
declare(strict_types=1);

namespace Chim\Drivers\Llm;

use Chim\Core\DbManager\Dao\LlmConnectorDAO;
use Chim\Core\DbManager\Dao\WorkerUnitDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\IttConnector;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\ConfigSetting;
use Chim\Drivers\Llm\Exception\DriverTimeoutException;
use Chim\Drivers\Llm\Exception\ModelDeferred;
use Chim\Managers\ConfigManager\ConfigManager;
use Closure;
use WeakReference;

final class ModelSlot
{
    private const COMBAT = 1;
    private const PLAYER = 2;
    private const CONVERSATION = 3;
    private const QUEUED = 4;
    private const AMBIENT = 5;
    private const BACKGROUND = 6;

    // Session locks are reentrant. A second fiber on this connection must never wait on itself.
    private static array $held = [];
    private int $nextCheck = 0;
    private bool $reserved = false;
    private bool $claimed = false;
    private bool $released = false;

    private function __construct(private readonly string $key, private readonly int $priority)
    {
        self::$held[$key] = WeakReference::create($this);
    }

    /** Read the global switch again for each call, including in long-lived workers. */
    public static function enabled(): bool
    {
        try {
            $db = Database::getEntityManager()->getConnection();
        } catch (\LogicException) {
            // A standalone driver has no shared server settings or worker sessions.
            return false;
        }
        return ($db->getParams()['driver'] ?? null) === 'pdo_pgsql'
            && (ConfigSetting::readValues([ConfigManager::SINGLE_MODEL_MODE])[ConfigManager::SINGLE_MODEL_MODE] ?? false) === true;
    }

    /** Connector labels, credentials and generation parameters do not create new inference capacity. */
    private static function key(string $url, string $model): string
    {
        $parts = parse_url(trim($url)) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $path = rtrim($parts['path'] ?? '', '/');
        return 'model:' . hash('sha256', "$scheme://$host:$port$path\n" . trim($model));
    }

    /** Skip optional prompt work only when it would compete with this turn's actual dialogue model. */
    public static function sameModel(?int $first, ?int $second): bool
    {
        if (!$first || !$second || $first === $second) {
            return $first !== null && $first > 0 && $first === $second;
        }
        $a = LlmConnector::findById($first);
        $b = LlmConnector::findById($second);
        return $a !== null && $b !== null
            && self::key((string) $a->getUrl(), (string) $a->getModel()) === self::key((string) $b->getUrl(), (string) $b->getModel());
    }

    /** A suspended diagnostic on this PHP connection must finish before its alias starts. */
    public static function inUseHere(LlmConnector $connector): bool
    {
        return isset(self::$held[self::key((string) $connector->getUrl(), (string) $connector->getModel())]);
    }

    /** Reserve before charging a diary or background picture attempt. */
    public static function reserve(LlmConnector|IttConnector $connector): ?self
    {
        if (!self::enabled()) {
            return null;
        }
        if ($connector instanceof IttConnector) {
            $settings = $connector->settings();
            if (!is_string($settings['model']) || trim($settings['model']) === '') {
                return null;
            }
            $slot = self::acquire(self::key((string) $settings['url'], (string) $settings['model']), self::AMBIENT, 0, null);
        } else {
            $slot = self::acquire(self::key((string) $connector->getUrl(), (string) $connector->getModel()), self::BACKGROUND, 0, null);
            $slot->claimed = true;
        }
        $slot->reserved = true;
        return $slot;
    }

    /** Resolve priority only after the existing routing policy has chosen the actual provider. */
    public static function enter(DriverSettings $settings, string $purpose, float &$seconds, ?Closure $cancel,
        ?string $endpoint = null, ?string $model = null): ?self
    {
        $started = hrtime(true);
        $key = self::key($endpoint ?? $settings->url, $model ?? $settings->model);
        $held = (self::$held[$key] ?? null)?->get();
        if ($held?->reserved) {
            $held->reserved = false;
            return $held;
        }
        if (!self::enabled()) {
            return null;
        }
        $priority = match (true) {
            $purpose === 'decision.dialogue.combat' => self::COMBAT,
            'decision.schedule.review' === $purpose, 'decision.schedule.meetup' === $purpose,
            str_starts_with($purpose, 'worker.'), str_starts_with($purpose, 'decision.worker.') => self::BACKGROUND,
            in_array($purpose, ['npc_greeting', 'combat_bark', 'npc_bored', 'npc_bored.instruction',
                'event_comment', 'companion_comment', 'quest_comment', 'decision.event_comment.speaker',
                'decision.scene.classifier', 'decision.oghma.topic',
                'decision.narrator.automatic_speaker', 'narrator.ambient', 'vision.background'], true) => self::AMBIENT,
            str_starts_with($purpose, 'dialogue.director'), str_starts_with($purpose, 'dialogue.rechat'),
            str_starts_with($purpose, 'decision.dialogue.rechat'), str_starts_with($purpose, 'decision.director.') => self::CONVERSATION,
            'decision.quest.progress' === $purpose, 'decision.npc_script.decide' === $purpose,
            'plugin:npc-script' === $purpose => self::QUEUED,
            default => self::PLAYER,
        };
        $slot = self::acquire($key, $priority, $started + (int) ($seconds * 1e9), $cancel, $settings);
        $seconds -= (hrtime(true) - $started) / 1e9;
        if ($seconds <= 0) {
            throw new DriverTimeoutException('The model slot deadline expired.');
        }
        return $slot;
    }

    /** Interactive and queued callers wait. Each wait consumes the caller's existing deadline. */
    private static function acquire(string $key, int $priority, int $deadline, ?Closure $cancel, ?DriverSettings $settings = null): self
    {
        if (isset(self::$held[$key])) {
            throw new ModelDeferred('This turn already has a request on that model.');
        }
        $waiting = false;
        try {
            do {
                if ($cancel !== null && $cancel()) {
                    throw new ModelDeferred('The turn ended while waiting for the model.');
                }
                if (WorkerUnitDAO::tryLock($key, 0)) {
                    $slot = new self($key, $priority);
                    if (!WorkerUnitDAO::higherPriorityWaiting($key, $priority)) {
                        if ($waiting && $settings?->connectorId !== null
                            && !LlmConnectorDAO::stillTargets($settings->connectorId, $settings->url, $settings->model)) {
                            throw new ModelDeferred('The model changed while this request was queued.');
                        }
                        return $slot;
                    }
                    $slot->release();
                }
                if ($priority >= self::AMBIENT) {
                    throw new ModelDeferred('The model is busy.');
                }
                if (!$waiting) {
                    WorkerUnitDAO::markWaiting($key, $priority, true);
                    $waiting = true;
                }
                $left = $deadline - hrtime(true);
                if ($left > 0) {
                    usleep(min(40000, (int) ($left / 1000)));
                }
            } while (hrtime(true) < $deadline);
            if ($priority === self::QUEUED) {
                throw new ModelDeferred('The model stayed busy.');
            }
            throw new DriverTimeoutException('The model slot deadline expired.');
        } finally {
            if ($waiting) {
                WorkerUnitDAO::markWaiting($key, $priority, false);
            }
        }
    }

    /** Only player requests and combat may interrupt an already claimed automatic entry. */
    public function yieldIfNeeded(): void
    {
        $now = hrtime(true);
        if ($this->priority < self::QUEUED || $now < $this->nextCheck) {
            return;
        }
        $this->nextCheck = $now + 150_000_000;
        if (WorkerUnitDAO::higherPriorityWaiting($this->key, $this->claimed ? self::CONVERSATION : $this->priority)) {
            throw new ModelDeferred('Yielding the model to gameplay.');
        }
    }

    /** Release on completion, cancellation or a discarded reservation. */
    public function release(): void
    {
        if (!$this->released) {
            $this->released = true;
            unset(self::$held[$this->key]);
            WorkerUnitDAO::unlock($this->key, 0);
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
