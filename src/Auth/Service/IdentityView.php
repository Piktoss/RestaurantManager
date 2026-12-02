<?php

declare(strict_types=1);

namespace App\Auth\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

final readonly class IdentityView
{
    public function __construct(private Environment $twig, private CsrfTokenManagerInterface $csrf)
    {
    }

    public function login(Request $request, ?string $error = null, int $status = 200, array $headers = []): Response
    {
        $email = $request->request->all()['email'] ?? '';

        return new Response($this->twig->render('identity/login.html.twig', [
            'csrfToken' => $this->csrf->getToken('authenticate')->getValue(),
            'email' => is_string($email) ? $email : '', 'error' => $error,
        ]), $status, $headers);
    }
}
