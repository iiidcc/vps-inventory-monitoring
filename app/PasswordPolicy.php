<?php
declare(strict_types=1);
namespace App;

/** Shared by installation, registration, account editing, password changes and recovery. */
final class PasswordPolicy
{
    public const MIN_LENGTH = 8;
    public const MAX_BYTES = 72;

    public static function accepts(#[\SensitiveParameter] string $password): bool
    {
        return strlen($password) <= self::MAX_BYTES
            && mb_check_encoding($password, 'UTF-8')
            && mb_strlen($password, 'UTF-8') >= self::MIN_LENGTH
            && trim($password) === $password && !str_contains($password, "\0");
    }
}
