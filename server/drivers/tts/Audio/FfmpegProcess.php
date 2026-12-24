<?php

/**
 * Runs ffmpeg for the audio services, without a shell and with a time limit.
 *
 * Arguments are passed to proc_open() as an array, so nothing is ever
 * interpreted by a shell. Standard input and output are closed (ffmpeg's
 * messages are discarded and never reach an error), and a run that passes its
 * time limit is killed.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Audio;

use Chim\Drivers\Tts\Exception\TTSFileException;

final class FfmpegProcess
{
    /**
     * Runs the program with the arguments and returns its exit code, stopping it after the time limit.
     *
     * $purpose completes the error messages, such as "convert the voice sample".
     *
     * @param array<int, string> $arguments
     * @throws TTSFileException When the program cannot be started or found, or runs too long.
     */
    public static function run(string $ffmpeg, array $arguments, float $timeoutSeconds, string $purpose): int
    {
        $command = [$ffmpeg, ...array_values($arguments)];
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new TTSFileException("Unable to start ffmpeg to {$purpose}; check that ffmpeg is installed.");
        }

        // proc_close() would wait forever, so the status is polled until the time limit.
        $deadline = microtime(true) + $timeoutSeconds;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                proc_close($process);

                // 127 is the shell-style code for a program that could not be found.
                if ($status['exitcode'] === 127) {
                    throw new TTSFileException("ffmpeg was not found; install it to {$purpose}.");
                }

                return $status['exitcode'];
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($process, 9);
                proc_close($process);
                throw new TTSFileException("ffmpeg took too long to {$purpose}.");
            }
            usleep(10000);
        }
    }
}
