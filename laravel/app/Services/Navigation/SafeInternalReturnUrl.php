<?php

namespace App\Services\Navigation;

use Illuminate\Http\Request;

class SafeInternalReturnUrl
{
    public function resolve(Request $request, string $fallback): string
    {
        $returnTo = $request->input('return_to', $request->query('return_to'));
        if (! is_string($returnTo)) {
            return $fallback;
        }

        $returnTo = trim($returnTo);
        $parts = parse_url($returnTo);
        if ($returnTo === ''
            || ! str_starts_with($returnTo, '/')
            || str_starts_with($returnTo, '//')
            || str_contains($returnTo, '\\')
            || $parts === false
            || isset($parts['scheme'])
            || isset($parts['host'])) {
            return $fallback;
        }

        return $returnTo;
    }
}
