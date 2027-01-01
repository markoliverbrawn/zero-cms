<?php

declare(strict_types=1);

/**
 * File: src/Database/Migrations/0045_RevokeSeededDefaultApiKey.php
 * Architectural Purpose: Revokes the API key the default seeder used to give the super_admin
 * 'admin' user. The key was a fixed string published in this repository, so on any database
 * seeded from it, anyone who had read the source held a super_admin API key. The seeder no longer
 * sets one; this clears it from databases seeded before that change.
 * Package: Zero\Database\Migrations
 * Systemic Role: Standardized, zero-dependency engine component supporting secure platform execution.
 */

namespace Zero\Database\Migrations;

use Zero\Database\DB;
use Zero\Database\Migration;

/**
 * Class RevokeSeededDefaultApiKey
 *
 * Matches on the stored SHA-256 of the published key (the Seeder hashes api_token values), so only
 * that exact key is cleared and any key set deliberately since is left alone.
 */
class RevokeSeededDefaultApiKey extends Migration
{
    /**
     * The revoked key is not restored on rollback.
     *
     * @return void
     */
    public function down(): void
    {
        echo "Nothing to roll back: the published seeded API key stays revoked.\n";
    }

    /**
     * Clear the published key wherever it is still stored.
     *
     * @return void
     */
    public function up(): void
    {
        echo "Revoking the published seeded super_admin API key...\n";
        // Literal kept only to compute the hash of the value being revoked.
        DB::query('UPDATE users SET api_token = NULL WHERE api_token = ?', [\hash('sha256', 'super-admin-api-key-2026')]);
    }
}
