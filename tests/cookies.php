<?php
/**
 * Copyright 2026 Arte e Informatica di Loris Modena e C. s.a.s.
 *
 * @author    Tecnoacquisti.com <helpdesk@tecnoacquisti.com>
 * @copyright 2026 Arte e Informatica di Loris Modena e C. s.a.s.
 * @license   https://opensource.org/licenses/MIT MIT License
 */
declare(strict_types=1);

use TecInputGuard\CookiePolicy;

if (PHP_SAPI !== 'cli' || empty($argv[1])) {
    exit(1);
}

define('_PS_VERSION_', basename($argv[1]));
require dirname(__DIR__) . '/src/CookiePolicy.php';

$count = 0;
$check = static function (bool $ok, string $test) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException($test);
    }
    ++$count;
};
$read = static function (string $file) use ($argv): string {
    return file_get_contents($argv[1] . '/' . $file . '.php');
};
$check(CookiePolicy::supports(_PS_VERSION_), 'Reviewed version');
foreach (['8.2.10', '8.2.9-dev', '8.1.9', '9.0.0'] as $other) {
    $check(!CookiePolicy::supports($other), 'Unreviewed version');
}
$check(strpos($read('config.inc'), '$cookie_lifetime = time() + (max($cookie_lifetime, 1) * 3600);') !== false, 'Absolute expiration');
$check((bool) preg_match('/new SessionHandler\(\s*\$cookie_lifetime,/', $read('config.inc')), 'Handler receives timestamp');
$check(strpos($read('SessionHandler'), "'lifetime' => " . '$this->lifetime') !== false, 'Duration passed to PHP');
$source = version_compare(_PS_VERSION_, '8.2.2', '<') ? 'FrontController' : 'Tools';
$check(strpos($read($source), "new Cookie('psAdmin')") !== false, 'Maintenance cookie');
$check(strpos($read('Cookie'), '$secure = false') !== false, 'Core Secure default');
foreach (['actionFrontControllerInitAfter', 'displayMaintenance', 'actionOutputHTMLBefore'] as $hook) {
    $check(strpos($read('FrontController'), "'" . $hook . "'") !== false, $hook);
}
$check(strpos($read('Dispatcher'), "'actionDispatcherBefore'") !== false, 'Dispatcher hook');
$now = 1700000000;
$ttl = 1728000;
$tail = '; path=/shop/; Secure; HttpOnly; SameSite=Lax';
$line = 'Set-Cookie: PHPSESSID=example; expires=old; Max-Age=1701728000' . $tail;
$apply = static function (string $value, bool $secure = true, int $duration = 1728000) use ($now): string {
    return CookiePolicy::apply($value, $secure, 'PHPSESSID', 'example', $duration, $now);
};
$fixed = $apply($line);
$check($fixed === 'Set-Cookie: PHPSESSID=example; expires=' . gmdate('D, d M Y H:i:s', $now + $ttl) . ' GMT; Max-Age=1728000' . $tail, 'Duration and date');
$check($apply($fixed) === $fixed, 'Idempotence');
$check($apply($line, false) === $fixed, 'Independent lifetime setting');
$check($apply($line, true, 0) === $line, 'Lifetime disabled');
foreach (['PHPSESSID=example', 'PHPSESSID=example; Max-Age=0; expires=past', 'other=example', 'PHPSESSID=example; Max-Age=1701728000'] as $raw) {
    $check($apply('Set-Cookie: ' . $raw) === 'Set-Cookie: ' . $raw, 'Unrelated or transient cookie');
}
$otherId = str_replace('=example', '=other', $line);
$check($apply($otherId) === $otherId, 'Different session ID');
$admin = 'Set-Cookie: PrestaShop-' . str_repeat('a', 32) . '=sample; path=/; HttpOnly';
$check($apply($admin) === $admin . '; Secure', 'Secure on HTTPS');
$check($apply($admin, false) === $admin, 'Secure disabled');
$check($apply($admin . '; secure') === $admin . '; secure', 'Already secure');
$check($apply('Set-Cookie: Other=sample') === 'Set-Cookie: Other=sample', 'Third-party cookie');
echo _PS_VERSION_ . ' passed ' . $count . " cookie checks\n";
