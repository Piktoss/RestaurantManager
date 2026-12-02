<?php

declare(strict_types=1);

namespace App\Shared\Http;

use Symfony\Component\HttpFoundation\Request;

final class BrowserRequest
{
    public static function acceptsHtml(Request $request): bool
    {
        return str_contains($request->headers->get('Accept', ''), 'text/html')
            && !str_contains($request->headers->get('Accept', ''), 'application/json');
    }
}
