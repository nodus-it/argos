<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Validation: a URL Argos may call from inside its network (OutboundUrlGuard). */
class OutboundUrlRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $reason = is_string($value) ? OutboundUrlGuard::refusal($value) : 'scheme';
        if ($reason !== null) {
            $fail(__('common.outbound_refused', ['url' => is_string($value) ? $value : '', 'reason' => $reason]));
        }
    }
}
