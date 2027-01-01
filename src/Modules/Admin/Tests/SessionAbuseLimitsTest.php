<?php
// src/Modules/Admin/Tests/SessionAbuseLimitsTest.php
// Regression tests for the 2027-01-01 security audit: limits on what a signed-in (or stolen)
// session can do -- draft homepages, current-password guessing, AI summaries -- and the silent
// per-account cap on reset emails.

require_once dirname(dirname(dirname(__DIR__))) . '/Support/TestBootstrap.php';

use Zero\Modules\Admin\Controllers\Api\AiApiController;
use Zero\Support\Security;
use Zero\Support\TestRequest;

echo "=== Session Abuse Limits Tests ===\n";

// 1. Draft homepages.
echo "Testing who can see a draft homepage...\n";
$draft = ['title' => 'Unreleased Draft Homepage', 'slug' => '', 'status' => 'draft'];
$homepage = static fn (array $user): string => TestRequest::get('/')->onSite()->withHomepage($draft)->asUser($user)->send()['stdout'];
assert_test(!\str_contains($homepage(['username' => 'draft_member', 'role' => 'member']), 'Unreleased Draft Homepage'), "A signed-in member doesn't see a draft homepage");
assert_test(!\str_contains($homepage(['username' => 'draft_foreign', 'role' => 'admin', 'site_id' => Security::uuidv7()]), 'Unreleased Draft Homepage'), "Another tenant's admin doesn't see it either");
assert_test(\str_contains($homepage(['username' => 'draft_editor', 'role' => 'editor']), 'Unreleased Draft Homepage'), "An editor of the site still does");

// 2. Current-password guessing.
echo "Testing current-password guesses are limited...\n";
// Earlier attempts are declared on the request: the child empties audit_logs when it connects.
$withLogs = static function (TestRequest $request, string $action, int $count, array $meta = []): TestRequest {
    for ($i = 0; $i < $count; $i++) {
        $request->withAuditLog(['action' => $action, 'meta' => $meta + ['ip_address' => '203.0.113.' . $i]]);
    }
    return $request;
};
$change = static fn (string $name, int $failures): string => $withLogs(
    TestRequest::post('/admin/change-password', ['current_password' => 'Wrong-Guess-1', 'password' => 'NewPassword123', 'confirm_password' => 'NewPassword123']),
    'password_change_failed',
    $failures,
    ['username' => $name]
)
    ->onSite(['enabled_modules' => ['security']])
    ->asUser(['username' => $name, 'password' => 'CorrectHorse123', 'role' => 'admin'])
    ->withCsrf()
    ->send()['stdout'];
assert_test(\str_contains($change('change_fresh', 0), 'current password is incorrect'), "A first wrong guess is reported as incorrect");
assert_test(\str_contains($change('change_guessed', 5), 'Too many incorrect attempts'), "After five wrong guesses the password isn't checked");

// 3. Reset emails.
echo "Testing the reset email cap is silent...\n";
$forgot = static fn (string $name, int $earlier): array => $withLogs(TestRequest::post('/admin/forgot', ['username' => $name]), 'password_reset_request', $earlier, ['username' => $name])
    ->onSite()
    ->withUser(['username' => $name, 'email' => $name . '@example.test', 'role' => 'admin'])
    ->withCsrf()
    ->captureEmails()
    ->send();
$flooded = $forgot('reset_flooded', 5);
assert_test($flooded['emails'] === [], "No sixth reset email is sent");
assert_test(\str_contains($flooded['stdout'], 'If an account matches') && !\str_contains($flooded['stdout'], 'Too many'), "The page answers as usual");
assert_test(\count($forgot('reset_normal', 0)['emails']) === 1, "Other accounts still get their email");

// 4. AI summaries.
echo "Testing AI summaries are limited per site...\n";
\putenv('AI_PROVIDER=mock');
$_ENV['AI_PROVIDER'] = 'mock';
$summary = static fn (string $name, int $earlier): string => $withLogs(TestRequest::post('/api/v1/admin/ai/generate-summary', ['content' => 'Some page content']), 'ai_summary_requested', $earlier)
    ->onSite()
    ->asUser(['username' => $name, 'role' => 'editor'])
    ->withCsrf()
    ->send()['stdout'];
assert_test(!\str_contains($summary('ai_quiet', AiApiController::MAX_SUMMARIES_PER_HOUR - 1), 'hourly limit'), "A site under its limit isn't refused");
assert_test(\str_contains($summary('ai_busy', AiApiController::MAX_SUMMARIES_PER_HOUR), 'hourly limit'), "A site at its hourly limit is refused");
assert_test(\in_array('ai_summary_requested', Security::authThrottleActions(), true), "A site purge can't reset the AI limit");

// 5. Cascade preview.
echo "Testing the delete preview needs the same permission as the delete...\n";
$accountId = Security::uuidv7();
$cascade = static fn (string $role): string => TestRequest::get('/api/v1/admin/models/users/' . $accountId . '/cascade-check')
    ->onSite()
    ->withAccount(['id' => $accountId, 'username' => 'cascade_target', 'role' => 'admin'])
    ->asUser(['username' => 'cascade_' . $role, 'role' => $role])
    ->send()['stdout'];
assert_test(!\str_contains($cascade('editor'), 'has_cascade'), "An editor can't look up user accounts");
assert_test(\str_contains($cascade('admin'), 'has_cascade'), "An admin can");

echo "Session abuse limits tests completed successfully!\n";
