<?php
// src/Modules/Security/Tests/AuthThrottleTest.php
// The auth lockout counts failures across every site, so nothing a site admin can do to their own
// audit log (purge, or soft-delete through the model API) may reset it. It also separates the
// per-IP counter from the per-username one, so a stranger can't lock a known account out with a
// handful of guesses, and counts successful reset requests so a username can't be email-flooded.

require_once dirname(dirname(dirname(__DIR__))) . '/Support/TestBootstrap.php';

use Zero\Database\DB;
use Zero\Modules\Security\Models\AuditLog;
use Zero\Support\Security;

echo "=== Auth Throttle Tests ===\n";

$siteId = 'throttle-site-' . \bin2hex(\random_bytes(4));

/**
 * Insert an audit row for $siteId with the given action and meta, created $ageSeconds ago.
 */
$insertLog = function (string $action, array $meta, int $ageSeconds = 0, ?string $deletedAt = null) use ($siteId): void {
    DB::query(
        'INSERT INTO audit_logs (id, site_id, user_id, action, object_type, object_id, meta, created_at, deleted_at)
         VALUES (?, ?, NULL, ?, ?, NULL, ?, ?, ?)',
        [Security::uuidv7(), $siteId, $action, 'user', \json_encode($meta), \gmdate('Y-m-d H:i:s', \time() - $ageSeconds), $deletedAt]
    );
};

$reset = function (): void {
    DB::query('DELETE FROM audit_logs');
};

// 1. Soft-deleted failures still count.
echo "Testing soft-deleted failures still count towards the lockout...\n";
$reset();
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
for ($i = 0; $i < 5; $i++) {
    $insertLog('login_failed', ['username' => 'platform_root', 'ip_address' => '203.0.113.10'], 0, \gmdate('Y-m-d H:i:s'));
}
assert_test(Security::checkAuthRateLimit('login', 'platform_root') === false, "Soft-deleting failed-login rows does not lift the lockout");

// 2. A site purge keeps throttle rows inside the window, and removes everything else.
echo "Testing a site purge keeps recent throttle rows...\n";
$reset();
for ($i = 0; $i < 5; $i++) {
    $insertLog('login_failed', ['username' => 'platform_root', 'ip_address' => '203.0.113.10']);
}
$insertLog('edit_page', []);
$insertLog('login_failed', ['username' => 'platform_root', 'ip_address' => '203.0.113.10'], 2 * Security::AUTH_THROTTLE_RETENTION_SECONDS);

AuditLog::purgeForSite($siteId);

$remaining = DB::query('SELECT action, created_at FROM audit_logs WHERE site_id = ?', [$siteId])->fetchAll();
assert_test(\count($remaining) === 5, "Only the five recent failed-login rows survive the purge");
assert_test(!\in_array('edit_page', \array_column($remaining, 'action'), true), "Ordinary audit rows are purged");
assert_test(Security::checkAuthRateLimit('login', 'platform_root') === false, "The lockout still holds after a site purge");

// 3. A username alone takes four times the attempts to lock out on login.
echo "Testing login lockout separates IP and username counters...\n";
$reset();
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
for ($i = 0; $i < 5; $i++) {
    $insertLog('login_failed', ['username' => 'victim_admin', 'ip_address' => '203.0.113.' . (20 + $i)]);
}
assert_test(Security::checkAuthRateLimit('login', 'victim_admin') === true, "Five failures from other IPs don't lock the account out");
for ($i = 0; $i < 15; $i++) {
    $insertLog('login_failed', ['username' => 'victim_admin', 'ip_address' => '203.0.113.' . (30 + $i)]);
}
assert_test(Security::checkAuthRateLimit('login', 'victim_admin') === false, "Twenty failures across IPs do lock the username");

$reset();
for ($i = 0; $i < 5; $i++) {
    $insertLog('login_failed', ['username' => 'user_' . $i, 'ip_address' => '198.51.100.7']);
}
assert_test(Security::checkAuthRateLimit('login', 'someone_else') === false, "Five failures from one IP lock that IP out for any username");

// 4. Successful reset requests count, so one username can't be flooded with emails.
echo "Testing successful reset requests are throttled...\n";
$reset();
for ($i = 0; $i < 5; $i++) {
    $insertLog('password_reset_request', ['username' => 'flood_target', 'ip_address' => '203.0.113.' . (50 + $i)]);
}
assert_test(Security::checkAuthRateLimit('password_reset', 'flood_target') === false, "Five reset emails to one username within the window block a sixth");

// 5. Failed registrations are throttled.
echo "Testing failed registrations are throttled...\n";
$reset();
for ($i = 0; $i < 5; $i++) {
    $insertLog('registration_failed', ['username' => 'probe_' . $i, 'ip_address' => '198.51.100.7']);
}
assert_test(Security::checkAuthRateLimit('registration', 'probe_new') === false, "Five failed sign-ups from one IP block the next");

$reset();
unset($_SERVER['REMOTE_ADDR']);

echo "Auth throttle tests completed successfully!\n\n";
