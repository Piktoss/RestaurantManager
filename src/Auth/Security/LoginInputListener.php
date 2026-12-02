<?php

declare(strict_types=1);

namespace App\Auth\Security;

use App\Auth\DTO\LoginInput;
use App\Auth\Service\IdentityView;
use App\Shared\Http\BrowserRequest;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsEventListener(priority: 10)]
final readonly class LoginInputListener
{
    public function __construct(private ValidatorInterface $validator, private IdentityView $view)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->attributes->get('_route') !== 'auth_login' || !$request->isMethod('POST')) {
            return;
        }

        $data = $request->request->all();
        if (
            !is_string($data['email'] ?? null) || !is_string($data['password'] ?? null)
            || !is_string($data['_csrf_token'] ?? '')
            || count($this->validator->validate(new LoginInput($data['email'], $data['password']))) > 0
        ) {
            $event->setResponse(BrowserRequest::acceptsHtml($request)
                ? $this->view->login($request, 'Renseignez une adresse e-mail valide et votre mot de passe.', 400)
                : new JsonResponse(['message' => 'Données de connexion invalides.'], 400));
        }
    }
}
