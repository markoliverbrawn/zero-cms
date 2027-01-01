<?php

declare(strict_types=1);

/**
 * File: src/Modules/Search/Database/Migrations/0046_RemoveFormRecipientsFromSearchIndex.php
 * Architectural Purpose: Removes contact form recipient addresses from the search index. They are
 * a private block setting, but were indexed with the page's text and so could appear in public
 * search results. Searchable no longer indexes them; this cleans rows indexed before that change.
 * Package: Zero\Modules\Search\Database\Migrations
 * Systemic Role: Standardized, zero-dependency engine component supporting secure platform execution.
 */

namespace Zero\Modules\Search\Database\Migrations;

use Zero\Database\DB;
use Zero\Database\Migration;

/**
 * Class RemoveFormRecipientsFromSearchIndex
 *
 * An address that also appears in the page's visible text is removed too, until the page is next
 * saved or the site is re-indexed.
 */
class RemoveFormRecipientsFromSearchIndex extends Migration
{
    /**
     * The addresses are not put back on rollback.
     *
     * @return void
     */
    public function down(): void
    {
        echo "Nothing to roll back: form recipient addresses stay out of the search index.\n";
    }

    /**
     * Strip each form's recipient address from its page's index row.
     *
     * @return void
     */
    public function up(): void
    {
        echo "Removing form recipient addresses from the search index...\n";
        $pages = DB::query("SELECT id, content FROM pages WHERE content LIKE '%recipient_email%'")->fetchAll();
        foreach ($pages as $page) {
            $blocks = \json_decode((string) $page['content'], true);
            if (!\is_array($blocks)) {
                continue;
            }
            \array_walk_recursive($blocks, static function ($value, $key) use ($page): void {
                if ($key === 'recipient_email' && \is_string($value) && $value !== '') {
                    DB::query(
                        "UPDATE search_index SET content = REPLACE(content, ?, '') WHERE model_id = ?",
                        [$value, $page['id']]
                    );
                }
            });
        }
    }
}
