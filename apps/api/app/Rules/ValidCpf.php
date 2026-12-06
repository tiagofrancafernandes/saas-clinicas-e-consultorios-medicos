<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class ValidCpf implements ValidationRule
{
    public static function normalize(?string $cpf): string
    {
        return preg_replace('/\D+/', '', (string) $cpf) ?? '';
    }

    public static function isValid(?string $cpf): bool
    {
        $digits = self::normalize($cpf);

        if (strlen($digits) !== 11 || preg_match('/^(\d)\1{10}$/', $digits) === 1) {
            return false;
        }

        for ($t = 9; $t < 11; $t++) {
            $sum = 0;

            for ($i = 0; $i < $t; $i++) {
                $sum += (int) $digits[$i] * (($t + 1) - $i);
            }

            $remainder = ((10 * $sum) % 11) % 10;

            if ((int) $digits[$t] !== $remainder) {
                return false;
            }
        }

        return true;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::isValid($value)) {
            $fail('The :attribute must be a valid CPF.');
        }
    }
}
