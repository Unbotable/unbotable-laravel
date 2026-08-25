<?php

namespace Unbotable\Laravel\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Unbotable\Laravel\Services\TokenValidator;

/**
 * Use as a validation rule in a Form Request when you prefer that approach
 * over the ValidateUnbotableToken middleware.
 *
 * Example:
 *   'token' => ['required', new UnbotableToken],
 */
class UnbotableToken implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $validator = app(TokenValidator::class);
        $payload = is_string($value) ? $validator->verify($value) : null;

        if ($payload === null) {
            $fail('Request could not be verified. Please try again.');

            return;
        }

        if (($payload['verdict'] ?? 'block') !== 'pass') {
            $fail('Request could not be verified. Please try again.');
        }
    }
}
