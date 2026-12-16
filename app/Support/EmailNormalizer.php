<?php

namespace App\Support;

use Closure;

class EmailNormalizer
{
    /**
     * Tolak karakter kontrol, combining marks, formatting Unicode (U+034F, U+FE0F, ZWSP, dll.),
     * dan karakter non-ASCII pada alamat email agar kolasi utf8mb4_unicode_ci tidak memecah bucket rate-limiter.
     */
    public static function containsDisallowedUnicode(string $email): bool
    {
        if (preg_match('/[\p{C}\p{Mn}\p{Cf}]/u', $email) === 1) {
            return true;
        }

        $trimmed = trim($email);
        if ($trimmed === '') {
            return false;
        }

        return preg_match('/^[\x21-\x7E]+$/', $trimmed) !== 1;
    }

    public static function normalize(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * @return Closure(string, mixed, Closure): void
     */
    public static function validationRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            if (self::containsDisallowedUnicode($value)) {
                $fail('Format alamat email mengandung karakter yang tidak diizinkan.');
            }
        };
    }
}
