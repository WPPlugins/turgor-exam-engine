<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * What a submitted login / signup / forgot form came to. The page and the
 * popup both render from this, so neither re-derives success or failure.
 */
final class AuthResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly string $message,
        public readonly string $redirect,
        public readonly int $userId
    ) {
    }

    public static function ok(string $message = '', string $redirect = '', int $userId = 0): self
    {
        return new self(true, $message, $redirect, $userId);
    }

    public static function fail(string $message): self
    {
        return new self(false, $message, '', 0);
    }
}
