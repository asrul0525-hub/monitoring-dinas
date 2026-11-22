<?php

namespace App\Rules;

use App\Monitoring\Security\OutboundUrlGuard;
use App\Monitoring\Security\UnsafeUrlException;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class PublicHttpUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        try {
            OutboundUrlGuard::inspect($value);
        } catch (UnsafeUrlException $e) {
            $fail('URL harus mengarah ke host publik: '.$e->getMessage().'.');
        }
    }
}
