<?php

namespace App\Support;

use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Hides the secrets a gallery-dl or yt-dlp command carries (a proxy's
 * password, password options, authorization headers) in text about its run.
 * Error messages quote the command line (a timeout names the whole command)
 * and tools echo their arguments, and those messages reach the failed
 * downloads list, the logs and notifications.
 */
final class CommandSecrets
{
    private const MASK = '***';

    /** Options whose value is a secret. */
    private const SECRET_OPTIONS = [
        '--password', '-p', '--video-password', '--ap-password',
        '--client-certificate-password', '--twofactor', '-2',
    ];

    /** Options whose value is a "Name: value" header. */
    private const HEADER_OPTIONS = ['--add-header', '--add-headers', '--header', '-H'];

    /** gallery-dl's "-o key=value" options. */
    private const KEY_VALUE_OPTIONS = ['-o', '--option'];

    /** Header names and option keys that name a secret. */
    private const SECRET_NAME = '/pass|token|secret|key|auth|cookie|session/i';

    /** The password in "scheme://user:password@host". */
    private const ADDRESS_PASSWORD = '#([a-z][a-z0-9+.\-]*://[^\s/@:\'"]*):([^\s/@\'"]+)@#i';

    /**
     * Shorter values aren't replaced: hiding every "ab" in a message would
     * garble it, and a two-character secret gives little away.
     */
    private const MIN_LENGTH = 3;

    /**
     * Run $process; a failure to run it (a timeout quotes the whole command
     * line) comes back with $command's secrets hidden.
     *
     * @param  list<string>  $command
     *
     * @throws DownloadCancelledException when the download was cancelled
     */
    public static function run(Process $process, array $command, ?callable $callback = null): void
    {
        try {
            StoppableProcess::run($process, $callback);
        } catch (DownloadCancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException(self::redact($e->getMessage(), $command));
        }
    }

    /**
     * @param  list<string>  $command
     */
    public static function redact(string $text, array $command): string
    {
        $secrets = self::in($command);
        // Longest first, so a secret that contains another goes whole.
        usort($secrets, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        foreach ($secrets as $secret) {
            // The command line quotes each argument ('it'\''s'), so the
            // secret may appear in that form too.
            $text = str_replace([str_replace("'", "'\\''", $secret), $secret], self::MASK, $text);
        }

        return (string) preg_replace(self::ADDRESS_PASSWORD, '$1:'.self::MASK.'@', $text);
    }

    /**
     * @param  list<string>  $command
     * @return list<string>
     */
    private static function in(array $command): array
    {
        $secrets = [];

        foreach ($command as $i => $argument) {
            if ($argument === '--') {
                break;
            }

            [$option, $value] = str_contains($argument, '=') && str_starts_with($argument, '--')
                ? explode('=', $argument, 2)
                : [$argument, $command[$i + 1] ?? null];

            if (! is_string($value)) {
                continue;
            }

            if (in_array($option, self::SECRET_OPTIONS, true)) {
                $secrets[] = $value;
            } elseif (in_array($option, self::HEADER_OPTIONS, true) && str_contains($value, ':')) {
                [$name, $headerValue] = explode(':', $value, 2);

                if (preg_match(self::SECRET_NAME, $name)) {
                    $secrets[] = trim($headerValue);
                }
            } elseif (in_array($option, self::KEY_VALUE_OPTIONS, true) && preg_match('/^([\w.\-]+)=(.*)$/s', $value, $match)) {
                if (preg_match(self::SECRET_NAME, $match[1])) {
                    $secrets[] = $match[2];
                }
            }
        }

        foreach ($command as $argument) {
            if (preg_match_all(self::ADDRESS_PASSWORD, $argument, $matches)) {
                array_push($secrets, ...$matches[2]);
            }
        }

        return array_values(array_unique(array_filter($secrets, fn (string $secret) => strlen($secret) >= self::MIN_LENGTH)));
    }
}
