<?php

declare(strict_types=1);

namespace App\Auth\Service;

use App\Auth\Entity\UserInvitation;
use App\Auth\Exception\InvitationDeliveryFailed;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

final readonly class InvitationMailer
{
    public function __construct(
        private MailerInterface $mailer,
        #[Autowire('%env(DEFAULT_URI)%')]
        private string $publicUrl,
        #[Autowire('%env(MAILER_FROM)%')]
        private string $sender,
    ) {
        $parts = parse_url($publicUrl);
        if (
            $parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new \InvalidArgumentException('DEFAULT_URI must be a trusted HTTP(S) application URL.');
        }
    }

    public function deliver(UserInvitation $invitation, #[\SensitiveParameter] string $token): void
    {
        $url = rtrim($this->publicUrl, '/') . '/auth/invitations/accept#token=' . $token;
        $message = (new Email())
            ->from($this->sender)
            ->to($invitation->email)
            ->subject('Invitation à rejoindre le restaurant')
            ->text("Vous êtes invité à rejoindre l’équipe du restaurant.\n\nActivez votre compte : " . $url
                . "\n\nCette invitation est personnelle et utilisable une seule fois. Elle expire le "
                . $invitation->expiresAt->format('d/m/Y à H:i') . " UTC.\nSi vous n’attendiez pas cette invitation, ignorez ce message.");
        try {
            $this->mailer->send($message);
        } catch (TransportExceptionInterface) {
            // Do not retain SMTP debug details, credentials or the raw message in an exception chain.
            throw new InvitationDeliveryFailed($invitation->getId());
        }
    }
}
