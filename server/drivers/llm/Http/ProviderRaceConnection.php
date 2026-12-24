<?php

/**
 * Races one streamed chat request across several upstream providers and delivers only the first that answers.
 *
 * Each leg is the same request pinned to a different provider. Until a leg sends
 * reply text nothing is delivered; the first leg whose stream carries text wins,
 * the other legs are closed at once, and from then on this connection behaves
 * exactly like the winner's own connection, starting with everything the winner
 * already sent. A leg that ends without reply text (an HTTP error, a network
 * failure, an empty reply) drops out. When every leg has dropped out, the last
 * one is delivered as it is, so the driver reports its failure the usual way.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Http;

use Chim\Drivers\Llm\Response\SseDecoder;

final class ProviderRaceConnection implements HttpConnectionInterface
{
    // Pause between two passes over the running legs while no leg has answered.
    private const STEP_MICROSECONDS = 2000;

    /** @var list<array{provider: string, connection: HttpConnectionInterface, decoder: SseDecoder, received: string, out: bool}> */
    private array $legs = [];
    private ?int $winner = null;
    private bool $winnerHadText = false;
    private ?int $winnerFirstTextMs = null;
    private readonly float $startedAt;

    /**
     * Takes the running connections, one per provider, in the order they were opened.
     *
     * @param array<string, HttpConnectionInterface> $connections Keyed by the provider each leg is pinned to.
     */
    public function __construct(array $connections)
    {
        foreach ($connections as $provider => $connection) {
            $this->legs[] = [
                'provider' => (string) $provider,
                'connection' => $connection,
                'decoder' => new SseDecoder(),
                'received' => '',
                'out' => false,
            ];
        }
        $this->startedAt = microtime(true);
    }

    /**
     * Returns the winner's new bytes, or reads every running leg and picks a winner as soon as one sends reply text.
     *
     * While the race runs, all legs are moved forward together in short steps until
     * the wait is used up, so no leg's connection setup waits for another's turn.
     * The bytes returned when the winner is picked include everything it sent
     * before, so the driver reads its reply from the start.
     */
    public function read(float $waitSeconds): string
    {
        if ($this->winner !== null) {
            return $this->legs[$this->winner]['connection']->read($waitSeconds);
        }

        $deadline = microtime(true) + $waitSeconds;
        do {
            $running = 0;
            foreach ($this->legs as $index => &$leg) {
                if ($leg['out']) {
                    continue;
                }
                $data = $leg['connection']->read(0);
                $leg['received'] .= $data;
                if ($this->carriesReplyText($leg['decoder']->feed($data))) {
                    unset($leg);
                    $this->pickWinner($index, true);

                    return $this->legs[$index]['received'];
                }
                if ($leg['connection']->isFinished()) {
                    // A leg that ended without any reply text cannot win; it stays out of the race.
                    $leg['out'] = true;
                    $leg['connection']->close();
                    continue;
                }
                $running++;
            }
            unset($leg);

            if ($running === 0) {
                // Every leg failed: the last one is delivered, so its status and error reach the driver.
                $last = array_key_last($this->legs);
                $this->pickWinner($last, false);

                return $this->legs[$last]['received'];
            }
            usleep(self::STEP_MICROSECONDS);
        } while (microtime(true) < $deadline);

        return '';
    }

    /**
     * Returns whether the winner's transfer has ended; while the race runs, nothing has ended.
     */
    public function isFinished(): bool
    {
        return $this->winner !== null && $this->legs[$this->winner]['connection']->isFinished();
    }

    /**
     * Returns the winner's HTTP status, or 0 while no leg has won.
     */
    public function getStatusCode(): int
    {
        return $this->winner === null ? 0 : $this->legs[$this->winner]['connection']->getStatusCode();
    }

    /**
     * Returns the network error that ended the winner's transfer, if any.
     */
    public function getError(): ?string
    {
        return $this->winner === null ? null : $this->legs[$this->winner]['connection']->getError();
    }

    /**
     * Returns whether the winner's transfer ended at a network time limit.
     */
    public function hasTimedOut(): bool
    {
        return $this->winner !== null && $this->legs[$this->winner]['connection']->hasTimedOut();
    }

    /**
     * Stops every leg that is still running.
     */
    public function close(): void
    {
        foreach ($this->legs as $leg) {
            $leg['connection']->close();
        }
    }

    /**
     * Describes how each provider did in this race, for the request log.
     *
     * "won" is the leg whose reply was used, "lost" a leg closed because another
     * answered first, "failed" a leg that ended without reply text, and
     * "stopped" a leg still running when the whole request was cancelled or
     * failed before anyone answered. Only "won" has a first-text time.
     *
     * @return array{providers: list<array{provider: string, outcome: string, first_text_ms?: int}>}
     */
    public function getReport(): array
    {
        $providers = [];
        foreach ($this->legs as $index => $leg) {
            $outcome = match (true) {
                $index === $this->winner && $this->winnerHadText => 'won',
                $leg['out'] || $index === $this->winner => 'failed',
                $this->winner !== null && $this->winnerHadText => 'lost',
                default => 'stopped',
            };
            $entry = ['provider' => $leg['provider'], 'outcome' => $outcome];
            if ($outcome === 'won' && $this->winnerFirstTextMs !== null) {
                $entry['first_text_ms'] = $this->winnerFirstTextMs;
            }
            $providers[] = $entry;
        }

        return ['providers' => $providers];
    }

    /**
     * Makes one leg the connection this object stands for and closes every other leg.
     */
    private function pickWinner(int $index, bool $hadText): void
    {
        $this->winner = $index;
        $this->winnerHadText = $hadText;
        if ($hadText) {
            $this->winnerFirstTextMs = (int) round((microtime(true) - $this->startedAt) * 1000);
        }
        foreach ($this->legs as $other => $leg) {
            if ($other !== $index) {
                $leg['connection']->close();
            }
        }
    }

    /**
     * Returns whether any of these streamed events holds reply text.
     *
     * Only the content of a chat completion delta counts; role announcements,
     * keep-alive comments, reasoning and usage events do not.
     *
     * @param array<int, string> $events
     */
    private function carriesReplyText(array $events): bool
    {
        foreach ($events as $eventData) {
            $event = json_decode($eventData, true);
            $content = is_array($event) ? ($event['choices'][0]['delta']['content'] ?? null) : null;
            if (is_string($content) && $content !== '') {
                return true;
            }
        }

        return false;
    }
}
