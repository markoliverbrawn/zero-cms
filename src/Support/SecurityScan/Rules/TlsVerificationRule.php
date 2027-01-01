<?php

declare(strict_types=1);

/**
 * File: src/Support/SecurityScan/Rules/TlsVerificationRule.php
 * Architectural Purpose: Flags outbound connections that don't verify the server's certificate.
 * Package: Zero\Support\SecurityScan\Rules
 * Systemic Role: Keeps API keys and content sent to other services safe from interception.
 */

namespace Zero\Support\SecurityScan\Rules;

use Zero\Support\SecurityScan\FileRule;
use Zero\Support\SecurityScan\Finding;
use Zero\Support\SecurityScan\SourceFile;

/**
 * Class TlsVerificationRule
 *
 * Reports cURL, stream-context and PDO options that turn certificate checks off: the option name
 * followed by ',' or '=>' and a literal that disables it.
 */
final class TlsVerificationRule implements FileRule
{
    public const ID = 'tls-verification';

    /**
     * Option name => the literal values that weaken it.
     */
    private const UNSAFE_VALUES = [
        'curlopt_ssl_verifypeer' => ['false', '0'],
        'curlopt_ssl_verifyhost' => ['false', '0', '1', 'true'],
        'mysql_attr_ssl_verify_server_cert' => ['false', '0'],
        'attr_ssl_verify_server_cert' => ['false', '0'],
        'verify_peer' => ['false', '0'],
        'verify_peer_name' => ['false', '0'],
        'allow_self_signed' => ['true', '1'],
    ];

    /**
     * {@inheritdoc}
     */
    public function check(SourceFile $file): array
    {
        $findings = [];
        foreach ($file->tokens as $i => $token) {
            $name = \strtolower(\ltrim(\trim($token[1], '\'"'), '\\'));
            $unsafe = self::UNSAFE_VALUES[$name] ?? null;
            $separator = $file->tokens[$i + 1][1] ?? '';
            $value = \strtolower(\ltrim($file->tokens[$i + 2][1] ?? '', '\\'));
            if ($unsafe === null || !\in_array($separator, [',', '=>'], true) || !\in_array($value, $unsafe, true)) {
                continue;
            }
            $findings[] = new Finding(self::ID, Finding::HIGH, $file->path, $token[2],
                "{$name} is set to {$value}, so the server's certificate isn't checked and the connection can be intercepted. Leave verification on.",
                $file->lineText($token[2]));
        }

        return $findings;
    }
}
