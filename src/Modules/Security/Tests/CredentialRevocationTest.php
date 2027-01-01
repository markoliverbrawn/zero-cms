<?php
// src/Modules/Security/Tests/CredentialRevocationTest.php
// Regression tests for the 2027-01-01 security audit: reset links don't outlive the password or
// email address they were issued for, and no API key is published with the default seed data.

require_once dirname(dirname(dirname(__DIR__))) . '/Support/TestBootstrap.php';

use Zero\Database\DB;
use Zero\Database\Migrations\RevokeSeededDefaultApiKey;
use Zero\Models\User;
use Zero\Support\Security;
use Zero\Support\TestRequest;

echo "=== Credential Revocation Tests ===\n";

$userId = Security::uuidv7();
$pending = static fn (): int => (int) DB::query('SELECT COUNT(*) FROM password_resets WHERE user_id = ?', [$userId])->fetchColumn();
$issue = static function () use ($userId): void {
    DB::query('DELETE FROM password_resets WHERE user_id = ?', [$userId]);
    DB::query(
        'INSERT INTO password_resets (id, site_id, user_id, token, expires_at) VALUES (?, NULL, ?, ?, ?)',
        [Security::uuidv7(), $userId, \hash('sha256', \random_bytes(16)), \gmdate('Y-m-d H:i:s', \time() + 3600)]
    );
};

// 1. Changing your own password.
echo "Testing a password change cancels pending reset links...\n";
TestRequest::post('/admin/change-password', ['current_password' => 'CorrectHorse123', 'password' => 'NewPassword123', 'confirm_password' => 'NewPassword123'])
    ->onSite(['enabled_modules' => ['security']])
    ->asUser(['id' => $userId, 'username' => 'revoke_self', 'password' => 'CorrectHorse123', 'role' => 'super_admin'])
    ->withPasswordReset(['user_id' => $userId, 'token' => 'pending-token'])
    ->withCsrf()
    ->send();
$hash = (string) DB::query('SELECT password_hash FROM users WHERE id = ?', [$userId])->fetchColumn();
assert_test(\password_verify('NewPassword123', $hash), "The password was changed");
assert_test($pending() === 0, "The reset link requested earlier no longer works");

// 2. Saves through the model.
echo "Testing saves through the model...\n";
$_SESSION['user_id'] = $userId;
$user = User::find($userId);
$issue();
$user->save();
assert_test($pending() === 1, "An unrelated save leaves the link alone");
$user->email = 'revoke_new_' . \bin2hex(\random_bytes(4)) . '@example.test';
$user->save();
assert_test($pending() === 0, "Changing the email address cancels links sent to the old one");
$issue();
$user->password_hash = \password_hash('AnotherPass123', PASSWORD_BCRYPT);
$user->save();
assert_test($pending() === 0, "Setting a password cancels them too");

// 3. Seeded API key.
echo "Testing no API key ships with the default seed data...\n";
$seed = require APPLICATION_ROOT . '/src/Modules/Admin/Seeders/default.php';
assert_test(\array_filter($seed['users'], static fn (array $row): bool => !empty($row['api_token'])) === [], "The default seed sets no api_token");

require_once APPLICATION_ROOT . '/src/Database/Migrations/0045_RevokeSeededDefaultApiKey.php';
$keyOf = static fn () => DB::query('SELECT api_token FROM users WHERE id = ?', [$userId])->fetchColumn();
$migrate = static function (): void {
    \ob_start();
    (new RevokeSeededDefaultApiKey())->up();
    \ob_end_clean();
};
DB::query('UPDATE users SET api_token = ? WHERE id = ?', [\hash('sha256', 'super-admin-api-key-2026'), $userId]);
$migrate();
assert_test($keyOf() === null, "The migration revokes the published key");
DB::query('UPDATE users SET api_token = ? WHERE id = ?', [\hash('sha256', 'a-deliberate-key'), $userId]);
$migrate();
assert_test($keyOf() === \hash('sha256', 'a-deliberate-key'), "Any other key is left alone");

DB::query('DELETE FROM users WHERE id = ?', [$userId]);
unset($_SESSION['user_id']);
echo "Credential revocation tests completed successfully!\n";
