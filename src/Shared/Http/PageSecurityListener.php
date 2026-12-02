<?php

declare(strict_types=1);

namespace App\Shared\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

final class PageSecurityListener
{
    #[AsEventListener(priority: 128)]
    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $event->getRequest()->attributes->set('_csp_nonce', base64_encode(random_bytes(24)));
        }
    }

    #[AsEventListener(priority: -32)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || !str_contains($event->getResponse()->headers->get('Content-Type', ''), 'text/html')) {
            return;
        }
        $headers = $event->getResponse()->headers;
        $headers->set('Cache-Control', 'no-store, private');
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set('X-Content-Type-Options', 'nosniff');
        if (str_starts_with($event->getRequest()->getPathInfo(), '/auth/')) {
            $nonce = $event->getRequest()->attributes->get('_csp_nonce');
            $headers->set('Content-Security-Policy', "default-src 'self'; script-src 'self' 'nonce-".$nonce."'; style-src 'self'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
        }
    }
}
