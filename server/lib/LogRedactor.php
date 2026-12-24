<?php

/**
 * Removes credentials from log text before the Server Logs page shows or searches it.
 *
 * Runs on every line the reader accepts, before filtering, so a search cannot be used
 * to probe for a secret one character at a time. It covers key=value and JSON pairs with
 * credential-like names, Authorization/Bearer values, URL user info and secret query
 * values, and the well-known shapes of provider keys and JWTs. In-fiction NPC text is
 * left as written.
 */
declare(strict_types=1);

namespace Chim\Lib;

final class LogRedactor
{
    public const MARK = '[redacted]';

    /** Credential-like field names; a name may carry a prefix such as openai_api_key or x-api-key. */
    private const NAMES = 'api[_-]?key|apikey|access[_-]?token|refresh[_-]?token|auth[_-]?token|id[_-]?token|session[_-]?token'
        . '|client[_-]?secret|secret[_-]?key|private[_-]?key|secret|password|passwd|pwd|passphrase|authorization|token|credentials?';

    /**
     * Returns the text with every recognized secret replaced by [redacted].
     */
    public static function redact(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $patterns = [
            // Authorization: Bearer abc / Basic abc. The value must look like a credential (12+ characters with a digit),
            // so plain words such as "basic information" or "the token provided" stay readable.
            '~\b(Bearer|Basic|Token)\s+(?=[A-Za-z0-9._\~+/=-]*[0-9])[A-Za-z0-9._\~+/=-]{12,}~i' => '$1 ' . self::MARK,
            // "api_key": "value", api_key=value, x-api-key: value
            '~(?<![A-Za-z0-9])((?:[A-Za-z0-9]+[_-])*(?:' . self::NAMES . '))(?![A-Za-z0-9_])(\\\\?["\']?\s*[:=]\s*\\\\?["\']?)(?!\[redacted\])[^\s"\'&,;}\]\\\\]+~i'
                => '$1$2' . self::MARK,
            // Query values that carry credentials under short names.
            '~([?&](?:key|sig|signature|code|auth))=[^&\s"\'#]+~i' => '$1=' . self::MARK,
            // scheme://user:password@host
            '~([a-z][a-z0-9+.-]*://)[^/\s:@]+:[^/\s@]+@~i' => '$1' . self::MARK . '@',
            // Provider key shapes.
            '~\bsk-(?:ant-|or-v1-|proj-)?[A-Za-z0-9_-]{16,}~' => self::MARK,
            '~\bAIza[0-9A-Za-z_-]{30,}~' => self::MARK,
            '~\b(?:gh[pousr]|github_pat)_[A-Za-z0-9_]{20,}~' => self::MARK,
            '~\bhf_[A-Za-z0-9]{20,}~' => self::MARK,
            '~\bxox[abpr]-[A-Za-z0-9-]{10,}~' => self::MARK,
            '~\bAKIA[0-9A-Z]{16}\b~' => self::MARK,
            '~\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}~' => self::MARK,
        ];
        $result = preg_replace(array_keys($patterns), array_values($patterns), $text);

        // A pattern error must never let the original text through.
        return is_string($result) ? $result : self::MARK;
    }
}
