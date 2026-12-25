<?php
/**
 * Copyright 2026 Arte e Informatica di Loris Modena e C. s.a.s.
 *
 * @author    Tecnoacquisti.com <helpdesk@tecnoacquisti.com>
 * @copyright 2026 Arte e Informatica di Loris Modena e C. s.a.s.
 * @license   https://opensource.org/licenses/MIT MIT License
 */
declare(strict_types=1);

namespace TecInputGuard;

if (!defined('_PS_VERSION_')) {
    exit;
}

/** Adjust only the attributes of matching outgoing cookies on reviewed releases. */
final class CookiePolicy
{
    public static function supports(string $version): bool
    {
        return preg_match('/\A8\.2\.[0-9]\z/', $version) === 1;
    }

    /** Preserve every original cookie and its order, including repeated names. */
    public static function apply(
        string $line,
        bool $secure,
        string $sessionName,
        string $sessionId,
        int $duration,
        int $now
    ): string {
        if (stripos($line, 'Set-Cookie: ') !== 0 || strpbrk($line, "\r\n\0") !== false) {
            return $line;
        }

        $parts = explode(';', substr($line, 12));
        $pair = $parts[0];
        $name = explode('=', $pair, 2)[0];

        if ($secure && preg_match('/\APrestaShop-[a-f0-9]{32}\z/', $name)
            && !preg_match('/;\s*secure\s*(?:;|$)/i', $line)) {
            return $line . '; Secure';
        }

        if ($duration <= 0 || $sessionId === '' || $sessionName === ''
            || $pair !== $sessionName . '=' . $sessionId) {
            return $line;
        }

        $age = null;
        $expires = null;
        foreach ($parts as $index => $part) {
            if (preg_match('/^\s*Max-Age=([0-9]+)$/i', $part, $match)) {
                if ($age !== null || abs((int) $match[1] - $now - $duration) > 300) {
                    return $line;
                }
                $age = $index;
            }
            if (preg_match('/^\s*expires=/i', $part)) {
                if ($expires !== null) {
                    return $line;
                }
                $expires = $index;
            }
        }
        if ($age === null || $expires === null) {
            return $line;
        }

        $parts[$age] = ' Max-Age=' . $duration;
        $parts[$expires] = ' expires=' . gmdate('D, d M Y H:i:s', $now + $duration) . ' GMT';

        return substr($line, 0, 12) . implode(';', $parts);
    }
}
