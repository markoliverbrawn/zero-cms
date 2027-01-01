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

// 4. Reset emails are limited per account, without blocking the account's owner.
echo "Testing reset emails are limited per account...\n";
$reset();
for ($i = 0; $i < 5; $i++) {
    assert_test(Security::canSendResetEmail('flood_target'), "Reset email " . ($i + 1) . " of 5 is allowed");
    $insertLog('password_reset_request', ['username' => 'flood_target', 'ip_address' => '203.0.113.' . (50 + $i)]);
}
assert_test(Security::canSendResetEmail('flood_target') === false, "A sixth reset email to one account within the window is not sent");
assert_test(Security::checkAuthRateLimit('password_reset', 'flood_target') === true, "Requests from other IPs don't lock the account's owner out of the reset pages");
$reset();
for ($i = 0; $i < 5; $i++) {
    $insertLog('password_reset_request_failed', ['username' => 'guess_' . $i, 'ip_address' => '198.51.100.7']);
}
assert_test(Security::checkAuthRateLimit('password_reset', 'anyone') === false, "Five reset requests from one IP still block that IP");

// 5. Failed registrations are throttled.
echo "Testing failed registrations are throttled...\n";
$reset();
for ($i = 0; $i < 5; $i++) {
    $insertLog('registration_failed', ['username' => 'probe_' . $i, 'ip_address' => '198.51.100.7']);
}
assert_test(Security::checkAuthRateLimit('registration', 'probe_new') === false, "Five failed sign-ups from one IP block the next");

// 6. One IPv6 /64 is one client; spelling variants of a username are one account.
echo "Testing IPv6 networks and username variants share one counter...\n";
assert_test(Security::ipBucket('2001:db8:1:2::1') === Security::ipBucket('2001:db8:1:2:ffff::9'), "Addresses in one /64 share a bucket");
assert_test(Security::ipBucket('2001:db8:1:2::1') !== Security::ipBucket('2001:db8:1:3::1'), "Different /64s don't");
assert_test(Security::ipBucket('::ffff:192.0.2.5') === '192.0.2.5' && Security::ipBucket('192.0.2.5') === '192.0.2.5', "IPv4 and IPv4-mapped addresses are counted individually");

$reset();
for ($i = 1; $i <= 5; $i++) {
    $insertLog('login_failed', ['username' => 'user_' . $i, 'ip_address' => '2001:db8:1:2::' . $i]);
}
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2::ffff';
assert_test(Security::checkAuthRateLimit('login', 'someone_else') === false, "A new address in the same /64 doesn't get a fresh allowance");

$reset();
$accountId = Security::uuidv7();
$account = 'variant_' . \bin2hex(\random_bytes(4));
DB::query('INSERT INTO users (id, username, email, password_hash, role, created_at) VALUES (?, ?, ?, ?, ?, NOW())', [$accountId, $account, $account . '@example.test', 'x', 'member']);
assert_test(Security::throttleId($account . "\u{0301}") === 'user:' . $accountId, "An accented spelling MySQL matches to the account is counted against the account");
for ($i = 0; $i < 20; $i++) {
    $_SERVER['REMOTE_ADDR'] = '203.0.113.' . ($i + 1);
    $insertLog('login_failed', Security::throttleMeta($account . \str_repeat("\u{0301}", $i + 1)));
}
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
assert_test(Security::checkAuthRateLimit('login', $account . "\u{0300}") === false, "Twenty failures across spellings lock the account");
DB::query('DELETE FROM users WHERE id = ?', [$accountId]);

// 7. Current-password checks are limited per account.
echo "Testing current-password guesses are throttled...\n";
$reset();
for ($i = 0; $i < 5; $i++) {
    $insertLog('password_change_failed', ['username' => 'hijacked', 'ip_address' => '203.0.113.' . (70 + $i)]);
}
assert_test(Security::checkAuthRateLimit('password_change', 'hijacked') === false, "Five wrong current passwords block a sixth");

$reset();
unset($_SERVER['REMOTE_ADDR']);

echo "Auth throttle tests completed successfully!\n\n";
