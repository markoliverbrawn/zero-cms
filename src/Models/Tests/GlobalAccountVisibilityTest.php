<?php
// src/Models/Tests/GlobalAccountVisibilityTest.php
// Global (site_id NULL) super_admin accounts belong to the platform, not to any tenant. A site
// admin must not see them in the users list or reach them by id; a super_admin still can.

require_once dirname(dirname(__DIR__)) . '/Support/TestBootstrap.php';

use Zero\Support\Security;
use Zero\Support\TestRequest;

echo "=== Global Account Visibility Tests ===\n";

$adminModules = ['security'];
$globalId = Security::uuidv7();
$globalAccount = [
    'id' => $globalId,
    'username' => 'platform_global_root',
    'email' => 'platform_global_root@example.test',
    'role' => 'super_admin',
    'site_id' => null,
];

// 1. A site admin's users list leaves global accounts out.
echo "Testing a site admin's users list hides global accounts...\n";
$response = TestRequest::get('/admin/list/users')
    ->onSite(['enabled_modules' => $adminModules])
    ->withAccount($globalAccount)
    ->asUser(['username' => 'visibility_site_admin', 'role' => 'admin'])
    ->send();

// Matched on the row's edit link and the email field's value rather than the bare username: the
// dev SQL debug panel echoes query binds (including the fixture setup's) into every page.
assert_test(strpos($response['stdout'], '/admin/edit/users/' . $globalId) === false, "A global super_admin is not listed to a site admin");

// 2. A site admin can't open a global account by id.
echo "Testing a site admin cannot open a global account by id...\n";
$response = TestRequest::get('/admin/edit/users/' . $globalId)
    ->onSite(['enabled_modules' => $adminModules])
    ->withAccount($globalAccount)
    ->asUser(['username' => 'visibility_site_admin_2', 'role' => 'admin'])
    ->send();

assert_test(strpos($response['stdout'], 'value="platform_global_root@example.test"') === false, "A global super_admin's email is not shown to a site admin");

// 3. A super_admin still sees global accounts.
echo "Testing a super_admin still sees global accounts...\n";
$response = TestRequest::get('/admin/list/users')
    ->onSite(['enabled_modules' => $adminModules])
    ->withAccount($globalAccount)
    ->asUser(['username' => 'visibility_super', 'role' => 'super_admin'])
    ->send();

assert_test(strpos($response['stdout'], '/admin/edit/users/' . $globalId) !== false, "A super_admin's users list includes global accounts");

echo "Global account visibility tests completed successfully!\n\n";
