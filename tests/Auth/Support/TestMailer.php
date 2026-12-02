<?php

declare(strict_types=1);

namespace App\Tests\Auth\Support;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

final class TestMailer implements MailerInterface
{
    public array $messages = [];
    public ?\Closure $beforeSend = null;
    public bool $fail = false;

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        if ($this->beforeSend !== null) {
            ($this->beforeSend)($message);
        }
        if ($this->fail) {
            throw new TransportException('Simulated SMTP failure with private diagnostics.');
        }
        $this->messages[] = $message;
    }

    public function token(int $index = 0): string
    {
        if (!preg_match('/#token=([A-Za-z0-9_-]{43})/', $this->messages[$index]->getTextBody(), $match)) {
            throw new \LogicException('Invitation message missing.');
        }

        return $match[1];
    }
}
