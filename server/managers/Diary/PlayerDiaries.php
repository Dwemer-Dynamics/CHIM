<?php

/**
 * Writes private first-person diary entries for the player's character, by hand from the page or after a completed sleep or wait.
 *
 * Every switch of a playthrough is off until the player turns it on: the
 * Player diary itself (enabled), automatic entries after a sleep
 * (after_sleep) and after a wait (after_wait). The player's Diary Connector defaults to Global.
 * A manual entry needs the player's fresh consent
 * to the exact sources and destination of a preview. An automatic entry
 * needs the player's standing consent, which binds the destination and the
 * source policy below, and is refused for 120 seconds after the last
 * automatic entry. Any change of the switches or of the consent revokes a
 * call already out: its reply is never stored. Neither the prompt nor the
 * reply reaches the request log or the driver's file log, and nothing is
 * written to NPCs or memories. See PLAYER.md in this directory.
 */
declare(strict_types=1);

namespace Chim\Managers\Diary;

use Chim\Managers\PromptManager\PromptTokenLimits;
use Chim\Managers\PromptManager\PromptWording;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\PlayerDiary;
use Chim\Core\Entities\System\Playthrough;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Logging\LlmRequestRecorder;
use Chim\Drivers\Llm\Logging\DatabaseLlmRequestRecorder;
use Chim\Lib\Logger;
use Chim\Lib\PlayerName;
use Chim\Managers\PluginManager\Api\Payload\DiaryPublishedEvent;
use Chim\Managers\PluginManager\CoreEvents;
use Chim\Managers\ConfigManager\ConfigManager;
use Closure;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class PlayerDiaries
{
    // Value of the X-Chim-Request header the page sends with every request.
    public const MARKER = 'player-diary';
    public const PURPOSE = 'player_diary';
    public const DEFAULT_READ_ENTRIES = 10;
    // An automatic entry is refused this long after the last automatic entry was stored.
    public const AUTOMATIC_COOLDOWN_SECONDS = 120;
    // The standing_consent value of a settings save that leaves the stored consent as it is.
    public const KEEP_CONSENT = 'keep';

    // What the standing consent covers: every category of source an entry may hold, and nothing else.
    public const SOURCE_POLICY_VERSION = 'player-diary.policy.v1';
    public const SOURCE_CATEGORIES = [
        'player_name' => 'Your character\'s name, from the server configuration.',
        'player_background' => 'The player background (at most 2000 characters) and speech style (at most 500 characters) you wrote for this playthrough.',
        'player_dialogue' => 'Your own confirmed lines to an NPC, and the replies an NPC spoke to you that the game played, '
            . 'in this playthrough: the 30 newest, each cut to 600 characters, at most 9000 characters in all.',
        'time_skip' => 'For an automatic entry: that you slept or waited, and for how many game hours.',
    ];
    public const NOT_SENT = [
        'Lines between NPCs, lines only an NPC heard, private, interrupted, unconfirmed or translated text.',
        'Other game events, memories, NPC diaries, Background Life output and plugin output.',
        'Anything from another playthrough.',
    ];

    private const MANUAL_CONSENT_VERSION = 'player-diary.consent.v1';
    private const STANDING_CONSENT_VERSION = 'player-diary.standing.v1';
    // How often a call that is out checks whether it was revoked, in seconds.
    private const REVOKE_CHECK_SECONDS = 1.0;
    // Follows the editable player_diary_style wording.
    private const INSTRUCTIONS = 'Use only these notes: do not invent names, places or events, and do not quote the lines in full. '
        . RequestedDiaries::NO_HEADING;

    /** @var Closure(LlmConnector, LlmRequestRecorder): LLMWrapper */
    private readonly Closure $wrapperFor;
    private readonly string $lockDirectory;
    private readonly ?int $profileId;

    /**
     * Creates the manager.
     *
     * @param Closure(LlmConnector, LlmRequestRecorder): LLMWrapper|null $wrapperFor Builds the wrapper of the checked
     *        connector with the given recorder; tests pass scripted ones. By default it calls the connector over the network.
     * @param string|null $lockDirectory Where the per-playthrough lock files live; the server cache by default.
     * @param int|null $profileId Optional explicit diary profile. The player uses Global by default.
     */
    public function __construct(?Closure $wrapperFor = null, ?string $lockDirectory = null, ?int $profileId = null)
    {
        $this->wrapperFor = $wrapperFor
            ?? static fn (LlmConnector $connector, LlmRequestRecorder $recorder): LLMWrapper => LLMWrapper::fromConnector($connector, null, $recorder);
        $this->lockDirectory = $lockDirectory ?? dirname(__DIR__, 2) . '/cache';
        $this->profileId = $profileId;
    }

    /**
     * Writes the automatic entry of a completed sleep or wait the game reported, when the player allowed it; never throws for a refusal.
     *
     * This is the one entry point for the server code that admits a
     * time.skip event: call it once, outside any transaction, after the event
     * is stored, with the stored event's ID, the playthrough and load
     * session it was checked against, and the request ID it carried. It runs
     * every gate itself (the switches, the standing consent, the cooldown, the
     * connector, the loaded game and the event's own shape), makes at most
     * one provider call, and records a receipt so the same event is never
     * handled twice. It may take as long as one bounded provider call.
     *
     * @return array{outcome: string, reason: ?string, entry_id: ?int}
     *         outcome is written, skipped, duplicate, refused, failed or revoked; reason is a fixed code.
     * @throws InvalidArgumentException When an argument is malformed.
     */
    public function afterTimeSkip(int $contextEventId, string $playthroughId, string $sessionId, string $requestId): array
    {
        if ($contextEventId < 1) {
            throw new InvalidArgumentException('The time skip event ID must be positive.');
        }
        PlayerDiary::checkUuid($playthroughId);
        PlayerDiary::checkUuid($sessionId);
        PlayerDiary::checkUuid($requestId);
        $result = static fn (string $outcome, ?string $reason = null, ?int $entryId = null): array
            => ['outcome' => $outcome, 'reason' => $reason, 'entry_id' => $entryId];

        try {
            return $this->whileLocked($playthroughId, function () use ($contextEventId, $playthroughId, $sessionId, $requestId, $result): array {
                $capture = Playthrough::captureWorkerControl(
                    fn (array $control): array => $this->readAutomatic($control, $contextEventId, $playthroughId, $sessionId, $requestId)
                );
                $read = $capture['input'];
                if (isset($read['refused'])) {
                    return $result('refused', $read['refused']);
                }
                if (isset($read['duplicate'])) {
                    return $result('duplicate', $read['duplicate']['outcome'], $read['duplicate']['entry_id']);
                }
                if (isset($read['skip'])) {
                    $recorded = Playthrough::withCurrentWorkerCapture(
                        $capture,
                        static fn (): bool => PlayerDiary::recordReceipt($playthroughId, $read['receipt'], 'skipped', $read['skip'])
                    );
                    if ($recorded['outcome'] !== Playthrough::ACCEPTED) {
                        return $result('refused', 'stale_load');
                    }

                    return $recorded['result'] ? $result('skipped', $read['skip']) : $result('duplicate', 'skipped');
                }

                try {
                    // Reserve before the automatic receipt. A busy model must leave the wait job open.
                    $slot = \Chim\Drivers\Llm\ModelSlot::reserve($read['plan']['connector']);
                    $written = $this->writeClaimed($capture, $read['plan']);
                } catch (DomainException $exception) {
                    $code = $exception->getMessage();

                    if ($code === 'model_busy') {
                        return $result('skipped', $code);
                    }
                    return $result(in_array($code, ['revoked', 'stale_load'], true) ? 'revoked' : 'failed', $code);
                }
                if ($written['receipt'] !== null) {
                    return $result('duplicate', $written['receipt']['outcome'], $written['receipt']['entry_id']);
                }

                return $result($written['created'] ? 'written' : 'duplicate', $written['created'] ? null : 'existing', $written['entry']['id']);
            });
        } catch (\Chim\Drivers\Llm\Exception\ModelDeferred $busy) {
            throw $busy;
        } catch (DomainException $exception) {
            // Only the lock refuses here: another Player diary request of this playthrough is running.
            return $result('skipped', $exception->getMessage() === 'busy' ? 'busy' : 'unavailable');
        } catch (RuntimeException) {
            // The lock file or the store failed; the receipt, if any, already says failed.
            return $result('failed', 'unavailable');
        }
    }

    /**
     * Shows what a manual entry would be written from and where it would go, with the fingerprint to consent to, without calling it.
     *
     * @param array<string, mixed> $values Exactly playthrough_id and session_id.
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the values are not accepted.
     * @throws DomainException disabled, no_loaded_game or no_diary_connector.
     */
    public function preview(array $values): array
    {
        $input = self::input($values, ['playthrough_id', 'session_id']);
        $read = Playthrough::captureWorkerControl(fn (array $control): array => $this->readManual($control, $input, false))['input'];

        return [
            'type' => 'player_diary.preview',
            'playthrough_id' => $input['playthrough_id'],
            'session_id' => $input['session_id'],
            'player_name' => $read['player_name'],
            'profile_id' => $this->profileId,
            'connector_id' => $read['destination']['connector_id'],
            'connector_label' => $read['destination']['destination']['label'],
            'connector_host' => self::host($read['destination']['destination']['url']),
            'source_fingerprint' => $read['fingerprint'],
            'sources' => array_map(static fn (array $source): array => [
                'event_id' => $source['event_id'], 'gamets' => $source['gamets'], 'kind' => $source['kind'],
                'npc' => $source['npc'], 'text' => $source['text'],
            ], $read['sources']),
            'background' => $read['profile']['background'],
            'speech_style' => $read['profile']['speech_style'],
            'entry' => $read['entry'],
            'categories' => self::SOURCE_CATEGORIES,
            'limits' => self::limits(),
        ];
    }

    /**
     * Writes the manual entry for the previewed sources with one call to the player's Diary Connector, or returns the one already written.
     *
     * The call happens only when consent is true, the Player diary is on, and
     * the sources, the destination and the settings revision still give the
     * previewed fingerprint. Repeating a finished operation ID returns its
     * entry without a call.
     *
     * @param array<string, mixed> $values Exactly playthrough_id, session_id, source_fingerprint,
     *        operation_id (a new UUID chosen by the page) and consent (true).
     * @return array{type: string, created: bool, entry: array<string, mixed>}
     * @throws InvalidArgumentException When the values are not accepted.
     * @throws DomainException consent_required, disabled, no_loaded_game, no_diary_connector, no_sources, stale_source,
     *         busy, operation_reused, revoked, stale_load, connector_unusable or provider_failed.
     */
    public function submit(array $values): array
    {
        $input = self::input($values, ['playthrough_id', 'session_id', 'source_fingerprint', 'operation_id', 'consent']);
        if ($input['consent'] !== true) {
            throw new DomainException('consent_required');
        }

        return $this->whileLocked($input['playthrough_id'], function () use ($input): array {
            $capture = Playthrough::captureWorkerControl(fn (array $control): array => $this->readManual($control, $input, true));
            $read = $capture['input'];
            if ($read['receipt'] !== null) {
                return self::replayed($input['playthrough_id'], $read['receipt']);
            }
            if ($read['sources'] === []) {
                throw new DomainException('no_sources');
            }
            if (!hash_equals($read['fingerprint'], $input['source_fingerprint'])
                || $read['connector'] === null || self::destination($read['connector']) !== $read['destination']['destination']) {
                throw new DomainException('stale_source');
            }

            $scope = 'manual:' . $read['digest'];
            $written = $this->writeClaimed($capture, [
                'playthrough_id' => $input['playthrough_id'],
                'receipt' => ['scope_key' => 'operation:' . $input['operation_id'], 'trigger_kind' => PlayerDiary::MANUAL,
                    'trigger_event_id' => null, 'request_id' => null],
                'entry' => self::claimedEntry($scope, $input['operation_id'], $read, $read['sources'][count($read['sources']) - 1]),
                'settings_revision' => $read['settings']['revision'],
                'destination' => $read['destination'],
                'connector' => $read['connector'],
                'messages' => $this->messages($read['player_name'], $read['profile'], $read['sources'], null),
            ]);
            if ($written['receipt'] !== null) {
                return self::replayed($input['playthrough_id'], $written['receipt']);
            }

            return ['type' => 'player_diary.entry', 'created' => $written['created'], 'entry' => $written['entry']];
        });
    }

    /**
     * Returns the Player's written entries in the loaded game, newest first.
     *
     * @param array<string, mixed> $values playthrough_id, session_id and optionally limit (1 to MAX_READ_ENTRIES).
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the values are not accepted.
     * @throws DomainException no_loaded_game.
     */
    public function entries(array $values): array
    {
        $input = self::input($values, ['playthrough_id', 'session_id'], ['limit']);

        return [
            'type' => 'player_diary.entries',
            'playthrough_id' => $input['playthrough_id'],
            'entries' => PlayerDiary::readEntries($input['playthrough_id'], $input['session_id'], $input['limit'] ?? self::DEFAULT_READ_ENTRIES),
        ];
    }

    /**
     * Returns the switches and the standing consent of the loaded playthrough, and what the consent covers.
     *
     * The settings belong to the playthrough: another playthrough starts with
     * every switch off and no consent, and saves and loads never change them.
     * consent_fingerprint is what the page sends back to grant the standing
     * consent; it is null when no Diary Connector is selected.
     * standing_consent.current is false when the consent was granted for a
     * destination or policy that changed since, and automatic entries are
     * then refused until it is granted again.
     *
     * @param array<string, mixed> $values Exactly playthrough_id and session_id.
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the values are not accepted.
     * @throws DomainException no_loaded_game.
     */
    public function settings(array $values): array
    {
        $input = self::input($values, ['playthrough_id', 'session_id']);
        PlayerDiary::checkLoaded($input['playthrough_id'], $input['session_id']);
        $settings = PlayerDiary::readSettings($input['playthrough_id']);
        $destination = $this->destinationOrNull();
        $fingerprint = $destination === null ? null : $this->standingFingerprint($input['playthrough_id'], $destination);

        return [
            'type' => 'player_diary.settings',
            'playthrough_id' => $input['playthrough_id'],
            'enabled' => $settings['enabled'],
            'after_sleep' => $settings['after_sleep'],
            'after_wait' => $settings['after_wait'],
            'revision' => $settings['revision'],
            'updated_at' => $settings['updated_at'],
            'standing_consent' => [
                'granted' => $settings['standing_consent'] !== null,
                'current' => $fingerprint !== null && $settings['standing_consent'] !== null && hash_equals($fingerprint, $settings['standing_consent']),
                'granted_at' => $settings['consent_granted_at'],
            ],
            'consent_fingerprint' => $fingerprint,
            'connector' => $destination === null ? null : [
                'profile_id' => $destination['profile_id'],
                'connector_id' => $destination['connector_id'],
                'label' => $destination['destination']['label'],
                'host' => self::host($destination['destination']['url']),
            ],
            'source_policy' => [
                'version' => self::SOURCE_POLICY_VERSION,
                'categories' => self::SOURCE_CATEGORIES,
                'not_sent' => self::NOT_SENT,
                'limits' => self::limits(),
            ],
            'automatic_cooldown_seconds' => self::AUTOMATIC_COOLDOWN_SECONDS,
        ];
    }

    /**
     * Saves the switches of the loaded playthrough and grants, keeps or revokes its standing consent; any change revokes its calls already out.
     *
     * standing_consent is true to grant, with the consent_fingerprint the
     * settings read showed, which must still match the current destination
     * and source policy; false to revoke; or "keep" to leave the stored
     * consent exactly as it is. The revision is the one the page read.
     *
     * @param array<string, mixed> $values playthrough_id, session_id, revision, enabled, after_sleep, after_wait,
     *        standing_consent and, when it is true, consent_fingerprint.
     * @return array<string, mixed> The settings as settings() returns them, with changed.
     * @throws InvalidArgumentException When the values are not accepted.
     * @throws DomainException no_loaded_game, no_diary_connector, stale_consent or stale_revision.
     */
    public function saveSettings(array $values): array
    {
        $input = self::input(
            $values,
            ['playthrough_id', 'session_id', 'revision', 'enabled', 'after_sleep', 'after_wait', 'standing_consent'],
            ['consent_fingerprint']
        );
        $consent = null;
        if ($input['standing_consent'] === true) {
            $given = $input['consent_fingerprint'] ?? throw new InvalidArgumentException('invalid_input');
            $consent = $this->standingFingerprint($input['playthrough_id'], PlayerDiary::readDestination($this->profileId));
            if (!hash_equals($consent, $given)) {
                throw new DomainException('stale_consent');
            }
        } elseif (array_key_exists('consent_fingerprint', $input)) {
            throw new InvalidArgumentException('invalid_input');
        }
        $saved = PlayerDiary::saveSettings($input['playthrough_id'], $input['session_id'], $input['revision'], $input['enabled'],
            $input['after_sleep'], $input['after_wait'], $consent, $input['standing_consent'] === self::KEEP_CONSENT);

        return ['changed' => $saved['changed']] + $this->settings(['playthrough_id' => $input['playthrough_id'], 'session_id' => $input['session_id']]);
    }

    /**
     * Reads everything an automatic entry needs inside the capture, or says why there is none.
     *
     * @param array{control_revision: int, playthrough_id: ?string} $control
     * @return array<string, mixed> One of refused, duplicate, skip (with receipt) or plan.
     */
    private function readAutomatic(array $control, int $eventId, string $playthroughId, string $sessionId, string $requestId): array
    {
        if ($control['playthrough_id'] !== $playthroughId) {
            return ['refused' => 'no_loaded_game'];
        }
        try {
            PlayerDiary::checkLoaded($playthroughId, $sessionId);
            $skip = PlayerDiary::readTimeSkip($playthroughId, $eventId, $sessionId, $requestId);
        } catch (DomainException $exception) {
            return ['refused' => $exception->getMessage()];
        }
        $scope = 'time.skip:' . $eventId;
        $receipt = ['scope_key' => $scope, 'trigger_kind' => $skip['cause'], 'trigger_event_id' => $eventId, 'request_id' => $requestId];
        $earlier = PlayerDiary::findReceipt($playthroughId, $scope);
        if ($earlier !== null) {
            return ['duplicate' => $earlier];
        }

        $settings = PlayerDiary::readSettings($playthroughId);
        $waitDisabled = $skip['cause'] === PlayerDiary::WAIT && !$settings['after_wait'];
        if (!$settings['enabled'] || !$settings['after_sleep'] || $waitDisabled) {
            return ['skip' => 'disabled', 'receipt' => $receipt];
        }
        $destination = $this->destinationOrNull();
        if ($destination === null) {
            return ['skip' => 'no_diary_connector', 'receipt' => $receipt];
        }
        // A grant applies to skips recorded after it. Both timestamps are in UTC with microsecond precision.
        if ($settings['standing_consent'] === null || $settings['consent_granted_at'] === null
            || $settings['consent_granted_at'] > $skip['recorded_at']) {
            return ['skip' => 'no_consent', 'receipt' => $receipt];
        }
        if (!hash_equals($this->standingFingerprint($playthroughId, $destination), $settings['standing_consent'])) {
            return ['skip' => 'consent_stale', 'receipt' => $receipt];
        }
        if (PlayerDiary::automaticWrittenWithin($playthroughId, self::AUTOMATIC_COOLDOWN_SECONDS)) {
            return ['skip' => 'cooldown', 'receipt' => $receipt];
        }
        $connector = LlmConnector::findById($destination['connector_id']);
        if ($connector === null || self::destination($connector) !== $destination['destination']) {
            return ['skip' => 'no_diary_connector', 'receipt' => $receipt];
        }

        $playerName = self::playerName();
        $profile = PlayerDiary::readPlayerProfile($playthroughId);
        $sources = PlayerDiary::readSources($playthroughId, $skip);
        $trigger = ['event_id' => $eventId, 'cause' => $skip['cause'], 'hours' => $skip['hours']];
        $digest = PlayerDiary::sourceDigest($sources, $profile, $playerName, $trigger);
        $operationId = self::newUuid();

        return ['plan' => [
            'playthrough_id' => $playthroughId,
            'receipt' => $receipt,
            // The time skip is the newest source by game time, so its event keys the entry's rollback.
            'entry' => self::claimedEntry($scope, $operationId, ['digest' => $digest, 'sources' => $sources, 'settings' => $settings,
                'destination' => $destination], ['event_id' => $eventId, 'gamets' => $skip['gamets'], 'gametm' => $skip['gametm']]),
            'settings_revision' => $settings['revision'],
            'destination' => $destination,
            'connector' => $connector,
            'messages' => $this->messages($playerName, $profile, $sources, $skip),
        ]];
    }

    /**
     * Reads everything a manual entry needs inside the capture, for exactly the playthrough and load the page named.
     *
     * @param array{control_revision: int, playthrough_id: ?string} $control
     * @param array<string, mixed> $input
     * @param bool $forRequest Whether to load the connector object and the operation's receipt as well.
     * @return array<string, mixed>
     */
    private function readManual(array $control, array $input, bool $forRequest): array
    {
        if ($control['playthrough_id'] !== $input['playthrough_id']) {
            throw new DomainException('no_loaded_game');
        }
        PlayerDiary::checkLoaded($input['playthrough_id'], $input['session_id']);
        $settings = PlayerDiary::readSettings($input['playthrough_id']);
        if (!$settings['enabled']) {
            throw new DomainException('disabled');
        }
        $destination = PlayerDiary::readDestination($this->profileId);
        $playerName = self::playerName();
        $profile = PlayerDiary::readPlayerProfile($input['playthrough_id']);
        $sources = PlayerDiary::readSources($input['playthrough_id']);
        $digest = PlayerDiary::sourceDigest($sources, $profile, $playerName, null);

        return [
            'settings' => $settings,
            'destination' => $destination,
            'player_name' => $playerName,
            'profile' => $profile,
            'sources' => $sources,
            'digest' => $digest,
            'fingerprint' => self::manualFingerprint($digest, $destination, $settings['revision']),
            'entry' => $sources === [] ? null : PlayerDiary::findWritten($input['playthrough_id'], 'manual:' . $digest),
            'connector' => $forRequest ? LlmConnector::findById($destination['connector_id']) : null,
            'receipt' => $forRequest ? PlayerDiary::findReceipt($input['playthrough_id'], 'operation:' . $input['operation_id']) : null,
        ];
    }

    /**
     * Claims the call, makes it and stores the entry, each step only while the consent it was allowed under still holds.
     *
     * The claim and the store run inside withCurrentWorkerCapture(), so a
     * save, load or switch in between keeps nothing; both check that the
     * settings revision and the destination are unchanged, so a change of a
     * switch, of the consent or of the connector revokes the call. The call
     * itself checks at every read, at most once a second, whether its claim
     * was revoked, and stops. A call that stored nothing ends its receipt as
     * failed or revoked.
     *
     * @param array<string, mixed> $capture What captureWorkerControl() returned.
     * @param array<string, mixed> $plan
     * @return array{created: bool, entry: ?array<string, mixed>, receipt: ?array<string, mixed>}
     * @throws DomainException revoked, stale_load, connector_unusable or provider_failed.
     */
    private function writeClaimed(array $capture, array $plan): array
    {
        $playthroughId = $plan['playthrough_id'];
        $revision = $plan['settings_revision'];
        $stillAllowed = function () use ($plan, $playthroughId, $revision): void {
            if (PlayerDiary::readSettings($playthroughId, true)['revision'] !== $revision
                || PlayerDiary::readDestination($this->profileId) !== $plan['destination']) {
                throw new DomainException('revoked');
            }
        };

        try {
            $claim = Playthrough::withCurrentWorkerCapture($capture, static function () use ($plan, $playthroughId, $stillAllowed): array {
                $stillAllowed();

                return PlayerDiary::claim($playthroughId, $plan['receipt'], $plan['entry']);
            });
        } catch (DomainException $exception) {
            throw new DomainException($exception->getMessage() === 'no_diary_connector' ? 'revoked' : $exception->getMessage());
        }
        if ($claim['outcome'] !== Playthrough::ACCEPTED) {
            throw new DomainException('stale_load');
        }
        if (!$claim['result']['claimed']) {
            return ['created' => false, 'entry' => $claim['result']['entry'], 'receipt' => $claim['result']['receipt']];
        }

        $operationId = $plan['entry']['operation_id'];
        $scope = $plan['receipt']['scope_key'];
        $entry = null;
        $failure = 'provider_failed';
        try {
            $text = $this->write($plan['connector'], $plan['messages'], $operationId, $revision, $plan['receipt']['trigger_kind'] !== PlayerDiary::MANUAL);
            $published = Playthrough::withCurrentWorkerCapture($capture, static function () use ($playthroughId, $scope, $operationId, $revision, $text, $stillAllowed): ?array {
                $stillAllowed();

                return PlayerDiary::publish($playthroughId, $scope, $operationId, $revision, $text);
            });
            if ($published['outcome'] !== Playthrough::ACCEPTED) {
                throw new DomainException('stale_load');
            }
            $entry = $published['result'] ?? throw new DomainException('revoked');
        } catch (DomainException $exception) {
            $failure = $exception->getMessage() === 'no_diary_connector' ? 'revoked' : $exception->getMessage();
            throw new DomainException($failure);
        } catch (Throwable $exception) {
            $failure = 'unavailable';
            Logger::log(Logger::ERROR, 'PlayerDiary', 'write_failed ' . $exception::class);
            throw new RuntimeException('The Player diary entry could not be written.');
        } finally {
            if ($entry === null) {
                $outcome = match ($failure) {
                    'revoked', 'stale_load' => 'revoked',
                    'model_busy' => 'skipped',
                    default => 'failed',
                };
                PlayerDiary::release($playthroughId, $scope, $operationId, $outcome, $failure);
            }
        }

        CoreEvents::diaryWritten($playthroughId, DiaryPublishedEvent::PLAYER, $entry, null);

        return ['created' => true, 'entry' => $entry, 'receipt' => null];
    }

    /**
     * Makes the one provider call and returns the checked entry text.
     *
     * No request log row is written and the driver leaves prompt and reply
     * out of its file log. The call stops at its next read once its claim is
     * revoked.
     *
     * @param list<array{role: string, content: string}> $messages
     * @throws DomainException connector_unusable, revoked or provider_failed.
     */
    private function write(LlmConnector $connector, array $messages, string $operationId, int $revision, bool $automatic): string
    {
        if (!self::usableForDialogue($connector)) {
            throw new DomainException('connector_unusable');
        }
        if (!PlayerDiary::stillAuthorized($operationId, $revision)) {
            throw new DomainException('revoked');
        }
        $checkedAt = microtime(true);
        $revoked = false;
        $request = new LLMRequest(
            messages: $messages,
            stream: false,
            connectTimeout: 5.0,
            readTimeout: 60.0,
            totalTimeout: 120.0,
            maxResponseBytes: 65536,
            cancelWhen: static function () use ($operationId, $revision, &$checkedAt, &$revoked): bool {
                if (!$revoked && microtime(true) - $checkedAt >= self::REVOKE_CHECK_SECONDS) {
                    $checkedAt = microtime(true);
                    $revoked = !PlayerDiary::stillAuthorized($operationId, $revision);
                }

                return $revoked;
            },
            options: ['max_tokens' => PromptTokenLimits::get('player_diary')],
            meta: ['purpose' => self::PURPOSE, 'omit_payload_logs' => true],
        );

        try {
            $response = ($this->wrapperFor)($connector, new DatabaseLlmRequestRecorder())->run($request, static fn () => null);
        } catch (DriverConfigurationException) {
            throw new DomainException('connector_unusable');
        } catch (DriverException $exception) {
            Logger::log(Logger::ERROR, 'PlayerDiary', 'provider_failed ' . $exception::class);
            throw new DomainException('provider_failed');
        }
        if ($response === null) {
            // An automatic entry may have yielded its slot without losing consent.
            throw new DomainException($automatic && !$revoked ? 'model_busy' : 'revoked');
        }

        $text = str_replace(["\r\n", "\r"], "\n", trim($response->content));
        if ($response->getFinishReason() === 'length' || $text === '' || !mb_check_encoding($text, 'UTF-8')
            || mb_strlen($text) > PlayerDiary::MAX_ENTRY_CHARS || preg_match('/(?![\n\t])[\p{C}\p{Zl}\p{Zp}]/u', $text) !== 0) {
            Logger::log(Logger::ERROR, 'PlayerDiary', 'provider_failed unusable_reply');
            throw new DomainException('provider_failed');
        }

        return $text;
    }

    /**
     * Builds the private first-person prompt from the checked sources only.
     *
     * @param array{background: string, speech_style: string} $profile
     * @param list<array{kind: string, npc: string, text: string}> $sources
     * @param array{cause: string, hours: float}|null $skip The time skip of an automatic entry.
     * @return list<array{role: string, content: string}>
     */
    private function messages(string $playerName, array $profile, array $sources, ?array $skip): array
    {
        $notes = [];
        if ($profile['background'] !== '') {
            $notes[] = "Background of {$playerName}, as the player wrote it:\n" . $profile['background'];
        }
        if ($profile['speech_style'] !== '') {
            $notes[] = "How {$playerName} speaks:\n" . $profile['speech_style'];
        }
        $lines = [];
        foreach ($sources as $index => $source) {
            $lines[] = ($index + 1) . '. ' . ($source['kind'] === 'said' ? "I said to {$source['npc']}: " : "{$source['npc']} said to me: ")
                . $source['text'];
        }
        $notes[] = $lines === [] ? 'Recent conversations: none.' : "Recent conversations, oldest first:\n" . implode("\n", $lines);
        if ($skip !== null) {
            $hours = $skip['hours'] < 1 ? 'less than an hour' : 'about ' . (int) round($skip['hours']) . ' hour' . ((int) round($skip['hours']) === 1 ? '' : 's');
            $notes[] = 'What just happened: I ' . ($skip['cause'] === PlayerDiary::SLEEP ? 'slept' : 'waited') . " for {$hours}.";
        }

        return [
            ['role' => 'system', 'content' => PromptWording::owned('player_diary', ['{{player}}' => $playerName]) . ' '
                . PromptWording::owned('player_diary_style') . ' ' . self::INSTRUCTIONS],
            ['role' => 'user', 'content' => implode("\n\n", $notes)],
        ];
    }

    /**
     * Returns the values a claim stores for an entry.
     *
     * @param array<string, mixed> $read The digest, sources, settings and destination read in the capture.
     * @param array{event_id: int, gamets: int, gametm: int} $newest The newest source by game time, whose event keys the rollback.
     * @return array<string, mixed>
     */
    private static function claimedEntry(string $scope, string $operationId, array $read, array $newest): array
    {
        return [
            'scope_key' => $scope,
            'operation_id' => $operationId,
            'settings_revision' => $read['settings']['revision'],
            'connector_id' => $read['destination']['connector_id'],
            'source_digest' => $read['digest'],
            'sources' => $read['sources'],
            'last_event_id' => $newest['event_id'],
            'gamets' => $newest['gamets'],
            'gametm' => $newest['gametm'],
        ];
    }

    /**
     * Answers a repeated operation ID: its entry when it wrote or found one, otherwise a refusal.
     *
     * @param array{outcome: string, reason: ?string, entry_id: ?int} $receipt
     * @return array{type: string, created: bool, entry: array<string, mixed>}
     * @throws DomainException operation_reused.
     */
    private static function replayed(string $playthroughId, array $receipt): array
    {
        $entry = $receipt['entry_id'] === null ? null : PlayerDiary::findWritten($playthroughId, null, $receipt['entry_id']);
        if ($entry === null) {
            throw new DomainException('operation_reused');
        }

        return ['type' => 'player_diary.entry', 'created' => false, 'entry' => $entry];
    }

    /**
     * Returns the fingerprint of a manual consent: the exact sources, the exact destination and the settings revision.
     *
     * @param array{profile_id: int, destination: array<string, mixed>} $destination
     */
    private static function manualFingerprint(string $sourceDigest, array $destination, int $revision): string
    {
        return hash('sha256', json_encode(
            [self::MANUAL_CONSENT_VERSION, $sourceDigest, $destination['profile_id'], $destination['destination'], $revision],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
    }

    /**
     * Returns the fingerprint of a playthrough's standing consent: the exact destination and the source policy with its limits.
     *
     * @param array{profile_id: int, destination: array<string, mixed>} $destination
     */
    private function standingFingerprint(string $playthroughId, array $destination): string
    {
        return hash('sha256', json_encode(
            [self::STANDING_CONSENT_VERSION, self::SOURCE_POLICY_VERSION, self::SOURCE_CATEGORIES, self::NOT_SENT, self::limits(),
                $playthroughId, $destination['profile_id'], $destination['destination']],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
    }

    /**
     * Returns the player's Diary Connector and destination, or null when it has none.
     *
     * @return array{profile_id: int, connector_id: int, destination: array<string, mixed>}|null
     */
    private function destinationOrNull(): ?array
    {
        try {
            return PlayerDiary::readDestination($this->profileId);
        } catch (DomainException) {
            return null;
        }
    }

    /**
     * Returns the stored values of a connector that decide where the sources go, as PlayerDiary::readDestination() reads them.
     *
     * @return array{connector_id: ?int, label: ?string, driver: ?string, url: ?string, model: ?string, provider: ?string, api_badge_id: ?int}
     */
    private static function destination(LlmConnector $connector): array
    {
        return [
            'connector_id' => $connector->getId(),
            'label' => $connector->getLabel(),
            'driver' => $connector->getDriver(),
            'url' => $connector->getUrl(),
            'model' => $connector->getModel(),
            'provider' => $connector->getProvider(),
            'api_badge_id' => $connector->getApiBadgeId(),
        ];
    }

    /**
     * Returns the host (and port) of a connector URL for the consent text, never its credentials, path or query; null if it has none.
     */
    private static function host(?string $url): ?string
    {
        $parts = parse_url(trim((string) $url));
        if (!is_array($parts) || !is_string($parts['host'] ?? null) || $parts['host'] === '') {
            return null;
        }

        return strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Tells whether LLMWrapper::forDialogue() would accept this connector, checked on the object the call is built from.
     */
    private static function usableForDialogue(LlmConnector $connector): bool
    {
        $parts = parse_url(trim((string) $connector->getUrl()));

        return is_array($parts) && !LLMWrapper::isDecisionOnly($connector->getModel(), $parts)
            && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']);
    }

    /**
     * Returns the player's character name for the prompt, cut to its limit.
     */
    private static function playerName(): string
    {
        return mb_substr(PlayerName::forDisplay(), 0, PlayerDiary::MAX_NAME_CHARS);
    }

    /**
     * Returns a new random UUID for an automatic claim.
     */
    private static function newUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Checks that the values hold exactly the required keys (and allowed optional ones) with valid values.
     *
     * @param array<string, mixed> $values
     * @param list<string> $required
     * @param list<string> $optional
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    private static function input(array $values, array $required, array $optional = []): array
    {
        $keys = array_keys($values);
        if (array_diff($required, $keys) !== [] || array_diff($keys, $required, $optional) !== []) {
            throw new InvalidArgumentException('invalid_input');
        }
        foreach ($values as $key => $value) {
            $valid = match ($key) {
                'playthrough_id', 'session_id', 'operation_id' => is_string($value) && self::isUuid($value),
                'source_fingerprint', 'consent_fingerprint' => is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1,
                'consent', 'enabled', 'after_sleep', 'after_wait' => is_bool($value),
                'standing_consent' => is_bool($value) || $value === self::KEEP_CONSENT,
                'revision' => is_int($value) && $value >= 0,
                'limit' => is_int($value) && $value >= 1 && $value <= PlayerDiary::MAX_READ_ENTRIES,
                default => false,
            };
            if (!$valid) {
                throw new InvalidArgumentException('invalid_input');
            }
        }

        return $values;
    }

    /**
     * Tells whether a value is a canonical lowercase UUID.
     */
    private static function isUuid(string $value): bool
    {
        try {
            PlayerDiary::checkUuid($value);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * Returns the limits the page shows next to a preview and the standing consent.
     *
     * @return array<string, int>
     */
    private static function limits(): array
    {
        return [
            'max_sources' => PlayerDiary::MAX_SOURCES,
            'max_source_chars' => PlayerDiary::MAX_SOURCE_CHARS,
            'max_total_source_chars' => PlayerDiary::MAX_TOTAL_SOURCE_CHARS,
            'max_background_chars' => PlayerDiary::MAX_BACKGROUND_CHARS,
            'max_speech_style_chars' => PlayerDiary::MAX_SPEECH_STYLE_CHARS,
            'max_entry_chars' => PlayerDiary::MAX_ENTRY_CHARS,
            'max_read_entries' => PlayerDiary::MAX_READ_ENTRIES,
        ];
    }

    /**
     * Runs a Player diary request while holding the playthrough's lock, or refuses at once when it is held.
     *
     * A file lock, never waited for and freed when the process ends, so a
     * running claim found while holding it belongs to a request that died.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     * @throws DomainException busy when another Player diary request of this playthrough is running.
     * @throws RuntimeException When the lock file cannot be used.
     */
    private function whileLocked(string $playthroughId, callable $action): mixed
    {
        $lock = @fopen($this->lockDirectory . '/player-diary-' . $playthroughId . '.lock', 'c');
        if ($lock === false) {
            Logger::log(Logger::ERROR, 'PlayerDiary', 'lock_unavailable');
            throw new RuntimeException('The Player diary lock is unavailable.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $heldElsewhere)) {
                if ($heldElsewhere === 1) {
                    throw new DomainException('busy');
                }
                Logger::log(Logger::ERROR, 'PlayerDiary', 'lock_failed');
                throw new RuntimeException('The Player diary lock is unavailable.');
            }
            try {
                return $action();
            } finally {
                flock($lock, LOCK_UN);
            }
        } finally {
            fclose($lock);
        }
    }
}
