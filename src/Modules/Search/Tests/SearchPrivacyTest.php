<?php
// src/Modules/Search/Tests/SearchPrivacyTest.php
// Regression test for the 2027-01-01 security audit: a contact form's recipient address is a
// private setting and must not reach the index behind the public search page.

require_once dirname(dirname(dirname(__DIR__))) . '/Support/TestBootstrap.php';

use Zero\Database\DB;
use Zero\Models\Page;
use Zero\Modules\Search\Database\Migrations\RemoveFormRecipientsFromSearchIndex;
use Zero\Support\Security;

echo "=== Search Privacy Tests ===\n";

$content = \json_encode([
    ['type' => 'form_builder', 'id' => 'b1', 'title' => 'Contact the gallery', 'recipient_email' => 'private@example.test', 'items' => []],
]);

$text = (new Page(['title' => 'Contact', 'content' => $content]))->getSearchableContent();
assert_test(!\str_contains($text, 'private@example.test'), "The recipient address isn't indexed");
assert_test(\str_contains($text, 'Contact the gallery'), "The form's visible title still is");

echo "Testing the migration cleans rows indexed earlier...\n";
$siteId = Security::uuidv7();
$pageId = Security::uuidv7();
DB::query("INSERT INTO pages (id, site_id, title, slug, content, status, created_at, updated_at) VALUES (?, ?, 'Contact', 'contact', ?, 'published', NOW(), NOW())", [$pageId, $siteId, $content]);
DB::query(
    "INSERT INTO search_index (id, site_id, model_type, model_id, title, content, url, created_at, updated_at) VALUES (?, ?, 'page', ?, 'Contact', ?, '/contact', NOW(), NOW())",
    [Security::uuidv7(), $siteId, $pageId, 'Contact the gallery private@example.test']
);
require_once APPLICATION_ROOT . '/src/Modules/Search/Database/Migrations/0046_RemoveFormRecipientsFromSearchIndex.php';
\ob_start();
(new RemoveFormRecipientsFromSearchIndex())->up();
\ob_end_clean();
$indexed = (string) DB::query('SELECT content FROM search_index WHERE model_id = ?', [$pageId])->fetchColumn();
assert_test(!\str_contains($indexed, 'private@example.test') && \str_contains($indexed, 'Contact the gallery'), "The address is stripped and the rest kept");

DB::query('DELETE FROM search_index WHERE site_id = ?', [$siteId]);
echo "Search privacy tests completed successfully!\n";
