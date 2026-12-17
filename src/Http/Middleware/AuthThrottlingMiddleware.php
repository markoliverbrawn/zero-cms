<?php

declare(strict_types=1);

/**
 * File: src/Http/Middleware/AuthThrottlingMiddleware.php
 * Architectural Purpose: HTTP request routing, request filtering middleware, or dynamic content-security controllers.
 * Package: Zero\Http\Middleware
 * Systemic Role: Standardized, zero-dependency engine component supporting secure platform execution.
 */

namespace Zero\Http\Middleware;

use Zero\Core\App;
use Zero\Support\Logger;
use Zero\Support\Security;

/**
 * Class AuthThrottlingMiddleware
 *
 * Wraps an authentication POST handler to rate-limit repeated attempts, keyed on the submitted
 * username and falling back to the client IP where no username is present (such as completing a
 * password reset).
 */
class AuthThrottlingMiddleware
{
    /**
     * Intercept and throttle authentication attempts (login, password resets and registration) based on username/IP.
     *
     * @param string $action Action category ('login' or 'password_reset').
     * @param string $view View template path to render on lockout.
     * @param array $viewData View parameters to pass to the template on lockout.
     * @param callable $next The callback to proceed with on success.
     */
    public static function handle(string $action, string $view, array $viewData, callable $next)
    {
        $method = $_SERVER['REQUEST_METHOD'];
        if ($method === 'POST') {
            // A non-string username (username[]=...) would TypeError in trim(); treat it as absent.
            $username = \is_string($_POST['username'] ?? null) ? \trim($_POST['username']) : '';
            if (empty($username)) {
                // Fallback to IP address if no username is present (e.g., during reset completion)
                $username = Security::getClientIp();
            }

            if (!Security::checkAuthRateLimit($action, $username)) {
                $ip = Security::getClientIp();
                Logger::log(null, $action . '_lockout', 'user', null, [
                    'username' => $username,
                    'ip_address' => $ip
                ]);

                $errorMsg = match ($action) {
                    'login' => 'Too many failed login attempts. Please try again in 15 minutes.',
                    'registration' => 'Too many sign-up attempts. Please try again in 15 minutes.',
                    default => 'Too many password reset attempts. Please try again in 15 minutes.',
                };

                $viewData['error'] = $errorMsg;
                if (!isset($viewData['csrf'])) {
                    $viewData['csrf'] = Security::csrfToken();
                }

                App::render($view, $viewData);
                exit;
            }
        }

        return $next();
    }
}
