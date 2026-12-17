<?php

declare(strict_types=1);

/**
 * File: src/Modules/Admin/Controllers/RegisterController.php
 * Architectural Purpose: Modular backend controller, back-office views manager, or module bootstrapping registry hook.
 * Package: Zero\Modules\Admin\Controllers
 * Systemic Role: Standardized, zero-dependency engine component supporting secure platform execution.
 */

namespace Zero\Modules\Admin\Controllers;

use Zero\Core\App;
use Zero\Database\DB;
use Zero\Http\Middleware\AuthThrottlingMiddleware;
use Zero\Interfaces\Controller;
use Zero\Models\User;
use Zero\Support\Logger;
use Zero\Support\Security;

/**
 * Class RegisterController
 *
 * Account sign-up handler, creating the user and its starting role.
 */
class RegisterController implements Controller
{
    /**
     * Handles the incoming HTTP action request context and dispatches response frames.
     *
     * @param mixed $param Argument descriptor.
     * @return mixed Response output.
     */
    public function handle($param)
    {
        App::ensureSession();
        if (App::getCurrentUser()) {
            \header('Location: /shop/account');
            exit;
        }

        $method = $_SERVER['REQUEST_METHOD'];
        if ($method === 'POST') {
            App::applyCsrfMiddleware();
            // Throttle failed sign-ups: the duplicate check below runs against every tenant's
            // users, so unthrottled it would let anyone enumerate accounts across the platform.
            AuthThrottlingMiddleware::handle('registration', 'register', [], function() {});

            $username = \is_string($_POST['username'] ?? null) ? \trim($_POST['username']) : '';
            $email = \is_string($_POST['email'] ?? null) ? \trim($_POST['email']) : '';
            $password = \is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            $confirm = \is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';

            if (empty($username) || empty($email) || empty($password)) {
                $error = 'All fields are required.';
            } elseif ($password !== $confirm) {
                $error = 'Passwords do not match.';
            } elseif (($policyError = Security::passwordPolicyError((string) $password)) !== null) {
                $error = $policyError;
            } else {
                // Check if username already exists globally or for this site
                $existsUser = DB::query("SELECT id FROM users WHERE username = ? LIMIT 1", [$username])->fetch();
                $existsEmail = DB::query("SELECT id FROM users WHERE email = ? LIMIT 1", [$email])->fetch();

                // One message for both cases: usernames and emails are unique platform-wide, so
                // saying which one clashed would confirm accounts on other tenants.
                if ($existsUser || $existsEmail) {
                    $error = 'That username or email address cannot be used. Please choose another, or sign in.';
                } else {
                    $userId = Security::uuidv7();
                    $siteId = App::getCurrentSiteId();
                    
                    // Create new customer account strictly partitioned to the active tenant site!
                    $newUser = new User([
                        'id' => $userId,
                        'site_id' => $siteId,
                        'username' => $username,
                        'email' => $email,
                        'password_hash' => \password_hash($password, PASSWORD_DEFAULT),
                        'role' => 'member', // Register as standard customer 'member' (CSP & RBAC hardened)
                        'preferences' => \json_encode(['theme' => 'light', 'addresses' => []]),
                        'created_at' => \gmdate('Y-m-d H:i:s'),
                        'updated_at' => \gmdate('Y-m-d H:i:s')
                    ]);
                    
                    $newUser->save();
                    
                    // Log the customer in instantly!
                    App::loginUser($userId);
                    
                    Logger::log($userId, 'registration_success', 'user', $userId, ['username' => $username, 'ip_address' => Security::getClientIp()]);
                    
                    \header('Location: /shop/account');
                    exit;
                }
            }

            Logger::log(null, 'registration_failed', 'user', null, [
                'username' => $username,
                'email' => $email,
                'error' => $error ?? '',
                'ip_address' => Security::getClientIp(),
            ]);
            App::render('register', ['error' => $error ?? '']);
            exit;
        }

        App::render('register');
        exit;
    }
}
