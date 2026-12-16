<?php

declare(strict_types=1);

/**
 * File: src/Models/Traits/HasSlug.php
 * Architectural Purpose: Active Record data model or behavioral trait wrapping database schema representation with tenant-scoping.
 * Package: Zero\Models\Traits
 * Systemic Role: Standardized, zero-dependency engine component supporting secure platform execution.
 */

namespace Zero\Models\Traits;

use Zero\Core\App;
use Zero\Database\DB;

/**
 * Trait HasSlug
 *
 * Defines systemic behavioral interface contract mechanisms.
 */
trait HasSlug
{
    public $slug;

    // This method will be used by controllers to get config for views
    /**
     * Find by slug processing implementation helper.
     *
     * @param mixed $slug Argument descriptor.
     * @return mixed Response output.
     */
    public static function findBySlug($slug)
    {
        $sql = "SELECT * FROM " . static::$tableName . " WHERE slug = ?";
        $params = [$slug];

        // Assume site_id is inherently present on all tables except 'sites'
        if (static::$tableName !== 'sites') {
            $sql .= " AND site_id = ?";
            $params[] = App::getCurrentSiteId();
        }

        // Restrict guests to 'published' items if the model specifies it. Only back-office users see
        // drafts: a signed-in shop member is still a guest for this purpose.
        $isAdmin = isset($_SESSION['user_id']) && App::authorize('backoffice.access');
        $restrictGuests = static::$restrictGuests ?? false;
        if ($restrictGuests && !$isAdmin && DB::hasColumn(static::$tableName, 'status')) {
            $sql .= " AND status = 'published'";
        }

        // No `type` filter: every slugged model has its own table (Page has no $modelType, and a
        // module model like Blog's Post lives in blog_posts), so the table already identifies the
        // model. Filtering on `type` only ever hid rows whose type wasn't written -- every
        // admin-created blog post 404'd that way.
        $sql .= " LIMIT 1";

        $stmt = DB::query($sql, $params);
        $data = $stmt->fetch();
        if ($data) {
            return new static($data);
        }
        return null;
    }
}
