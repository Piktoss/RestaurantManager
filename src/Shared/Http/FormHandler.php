<?php

declare(strict_types=1);

namespace App\Shared\Http;

use App\Auth\Exception\IdentityConflict;
use App\Auth\Exception\InvalidIdentityInput;
use App\Auth\Exception\InvitationDeliveryFailed;
use App\Auth\Exception\InvalidInvitation;
use App\Auth\Exception\AccountNotFound;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Exception\RecordNotFound;
use App\Shared\Exception\RetryableConflict;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** HTTP validation and known error mapping only; domain operations remain in their services. */
final readonly class FormHandler
{
    public function __construct(private UiErrorMapper $errors)
    {
    }

    public function handle(Request $request, FormInterface $form, callable $operation): ActionResult
    {
        $form->handleRequest($request);
        if (!$form->isSubmitted()) {
            return new ActionResult(status: $request->isMethod('POST') ? 400 : 200);
        }
        if (!$form->isValid()) {
            return new ActionResult(status: 422);
        }
        try {
            return new ActionResult(true, $operation($form->getData()));
        } catch (RecordNotFound|AccountNotFound $exception) {
            throw new NotFoundHttpException('Élément introuvable.', $exception);
        } catch (InvalidIdentityInput $exception) {
            foreach ($exception->errors as $field => $messages) {
                foreach ((array) $messages as $message) {
                    ($form->has($field) ? $form->get($field) : $form)->addError(new FormError($message));
                }
            }

            return new ActionResult(status: 422);
        } catch (BusinessRuleViolation|RetryableConflict|IdentityConflict|InvalidInvitation|InvitationDeliveryFailed|\InvalidArgumentException|\OverflowException $exception) {
            $form->addError(new FormError($this->errors->message($exception)));

            return new ActionResult(status: match (true) {
                $exception instanceof InvitationDeliveryFailed => 503,
                $exception instanceof InvalidInvitation => 400,
                $exception instanceof \InvalidArgumentException, $exception instanceof \OverflowException => 422,
                default => 409,
            });
        }
    }
}
