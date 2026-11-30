<?php

namespace App\Rules;

use App\Models\Customer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ColombianMobile implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! preg_match('/^3\d{9}$/', (string) Customer::normalizePhone((string) $value))) {
            $fail('Escribe un celular colombiano de 10 dígitos, por ejemplo 300 123 4567.');
        }
    }
}
