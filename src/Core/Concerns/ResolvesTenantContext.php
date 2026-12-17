<?php

declare(strict_types=1);

/**
 * File: src/Core/Concerns/ResolvesTenantContext.php
 * Architectural Purpose: The per-request tenant/user lookup query, one-time model/module/session
 * initialization, and CLI-context detection that App::bootstrap() drives. Extracted out of App.php.
 * Package: Zero\Core\Concerns
 */

namespace Zero\Core\Concerns;

use Zero\Database\DB;
use Zero\Models\Media;
use Zero\Models\Page;
use Zero\Models\Site;
use Zero\Models\User;
use Zero\Modules\Security\Models\AuditLog;
use Zero\Modules\Security\Models\SecurityAudit;
use Zero\Support\Security;
use Zero\Support\Session\DatabaseSessionHandler;

/**
 * Trait ResolvesTenantContext
 */
trait ResolvesTenantContext
{

    /**
     * Executes the consolidated UNION ALL query to fetch both the active tenant Site
     * and the logged-in User in a single roundtrip, registering them in identity caches.
     */
    protected static function bootstrapFetchSiteAndUser(string $host, ?string $userId): bool
    {
        if ($userId) {
            $sql = "
                SELECT
                    'site' AS record_type, id, name, domain, theme, enabled_modules,
                    homepage_id, timezone, default_language, settings, email_override,
                    NULL AS email, NULL AS password_hash, NULL AS password_changed_at, NULL AS role, NULL AS site_id, NULL AS preferences,
                    created_at, updated_at
                FROM sites WHERE domain = ?
                UNION ALL
                SELECT
                    'user' AS record_type, id, username AS name, NULL AS domain, NULL AS theme, NULL AS enabled_modules,
                    NULL AS homepage_id, NULL AS timezone, NULL AS default_language, NULL AS settings, NULL AS email_override,
                    email, password_hash, password_changed_at, role, site_id, preferences,
                    created_at, updated_at
                FROM users WHERE id = ? AND deleted_at IS NULL
            ";
            $params = [$host, $userId];
        } else {
            $sql = "
                SELECT
                    'site' AS record_type, id, name, domain, theme, enabled_modules,
                    homepage_id, timezone, default_language, settings, email_override,
                    NULL AS email, NULL AS password_hash, NULL AS role, NULL AS site_id, NULL AS preferences,
                    created_at, updated_at
                FROM sites WHERE domain = ?
            ";
            $params = [$host];
        }

        $userFound = false;
        $siteFound = false;
        try {
            $stmt = DB::query($sql, $params);
            $rows = $stmt->fetchAll();

            foreach ($rows as $row) {
                if ($row['record_type'] === 'site') {
                    $siteFound = true;
                    $siteData = [
                        'id' => $row['id'],
                        'name' => $row['name'],
                        'domain' => $row['domain'],
                        'theme' => $row['theme'],
                        'enabled_modules' => $row['enabled_modules'] ?? '[]',
                        'homepage_id' => $row['homepage_id'] ?? null,
                        'timezone' => $row['timezone'] ?? 'UTC',
                        'default_language' => $row['default_language'] ?? 'en',
                        'settings' => $row['settings'] ?? null,
                        'email_override' => $row['email_override'] ?? null,
                        'created_at' => $row['created_at'],
                        'updated_at' => $row['updated_at']
                    ];
                    require_once APPLICATION_ROOT . '/src/Models/Site.php';
                    self::$currentSite = new Site($siteData);
                    DB::setIdentity('sites', $row['id'], self::$currentSite);
                } elseif ($row['record_type'] === 'user') {
                    // A session that signed in before the password last changed is no longer
                    // valid: changing or resetting a password signs out every other session.
                    $changedAt = $row['password_changed_at'] ?? null;
                    if ($changedAt !== null && (int) ($_SESSION['_auth_at'] ?? 0) < (int) \strtotime($changedAt . ' UTC')) {
                        continue;
                    }
                    $userFound = true;
                    $userData = [
                        'id' => $row['id'],
                        'username' => $row['name'], // Aliased as 'name' in UNION query
                        'email' => $row['email'],
                        'role' => $row['role'],
                        'site_id' => $row['site_id'],
                        'preferences' => $row['preferences'],
                        'password_hash' => $row['password_hash'],
                        'created_at' => $row['created_at'],
                        'updated_at' => $row['updated_at']
                    ];
                    require_once APPLICATION_ROOT . '/src/Models/User.php';
                    self::$currentUser = new User($userData);
                    DB::setIdentity('users', $row['id'], self::$currentUser);
                }
            }
        } catch (\Exception $e) {
            // Safe fallback during seeding or database initialization
        }

        // A site's domain may optionally include a port (e.g. 'test.localhost:8370'), to
        // disambiguate a docker-compose dev setup exposed on a non-standard port. If nothing
        // matched the exact Host header (including port), retry once against the bare hostname,
        // so a site registered WITHOUT a port still resolves normally when accessed on one.
        if (!$siteFound && \strpos($host, ':') !== false) {
            return self::bootstrapFetchSiteAndUser(\explode(':', $host)[0], $userId);
        }

        return $userFound;
    }

    /**
     * Registers core models and discovers modules on bootstrap initialization.
     */
    protected static function bootstrapInitialize(): void
    {
        // Register core models dynamically in the core on bootstrap!
        self::registerModel('audit_logs', AuditLog::class);
        self::registerModel('files', Media::class);
        self::registerModel('pages', Page::class);
        self::registerModel('security_audits', SecurityAudit::class);
        self::registerModel('sites', Site::class);
        self::registerModel('users', User::class);

        // Register core form-field component types before any module's own init() runs, so a
        // module can safely register additional custom types without an ordering hazard.
        self::registerCoreFormFieldTypes();

        // Populate standard core dashboard, content, and security sidebar items
        self::initializeDefaultSidebar();

        // Auto-discover and register all modular capabilities on bootstrap! Must run before
        // applyContentSecurityPolicyMiddleware() below, since a module's init() may call
        // App::registerCspSource() and the CSP header is built and sent immediately.
        self::discoverAndRegisterModules();

        // Enforce Content Security Policy and standard security response headers platform-wide
        self::applyContentSecurityPolicyMiddleware();

        self::ensureSession();
    }

    /**
     * Ensure session processing implementation helper.
     *
     * @return mixed Response output.
     */
    public static function ensureSession()
    {
        if (\session_status() === PHP_SESSION_NONE) {
            // CLI processes (migrate/seed/scheduler) are single-shot and have no cross-instance
            // sharing need, so they keep PHP's default file handler; this also sidesteps the
            // handler querying a `sessions` table that a fresh install's migration hasn't created
            // yet. Everywhere else, sessions must survive being served by a different app server
            // instance on the next request, so they're backed by the database instead of local disk.
            if (!self::isCli()) {
                \session_set_save_handler(new DatabaseSessionHandler(), true);
            }

            // SECURITY REMEDIATION: Enforce strict secure session cookie configurations
            \session_start([
                'cookie_httponly' => true,
                'cookie_secure' => Security::resolveScheme() === 'https',
                'cookie_samesite' => 'Lax',
                // Refuse session ids the server didn't issue (session fixation); the database
                // handler answers this through validateId().
                'use_strict_mode' => true,
            ]);
        }
    }

    /**
     * Check if the application is running in a command-line interface (CLI) context.
     */
    public static function isCli(): bool
    {
        return PHP_SAPI === 'cli' || \defined('CLI_CONTEXT');
    }

}
