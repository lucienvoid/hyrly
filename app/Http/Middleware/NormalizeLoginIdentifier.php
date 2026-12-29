<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

class NormalizeLoginIdentifier
{
    /**
     * Normalize login identifier before throttling and authentication so
     * case/whitespace variations share one rate-limit bucket.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('login') && $request->isMethod('post')) {
            $field = Fortify::username();
            $value = $request->input($field);

            if (is_string($value)) {
                $request->merge([
                    $field => Str::lower(trim($value)),
                ]);
            }
        }

        return $next($request);
    }
}
