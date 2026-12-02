<?php

declare(strict_types=1);

namespace App\Shared\Service;

use App\Auth\Entity\User;
use App\Auth\Repository\UserRepository;
use App\Auth\Security\BusinessPolicy;
use App\Shared\Enum\Capability;
use App\Shared\Exception\RetryableConflict;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/** One authorized outer transaction per use case; collaborators never commit. */
final class BusinessTransaction
{
    private ?User $actor = null;
    private ?Capability $capability = null;
    private int $sequence = 0;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
        private readonly BusinessPolicy $policy,
    ) {
    }

    /** @template T @param callable(User): T $operation @return T */
    public function run(User $actor, Capability $capability, callable $operation): mixed
    {
        $db = $this->em->getConnection();
        if ($this->actor !== null || $db->isTransactionActive()) {
            throw new \LogicException('Business entry points require their own outer transaction.');
        }
        $actorId = $actor->getId();
        // Entity arguments identify records only. Never flush arbitrary caller mutations.
        $this->em->clear();
        ++$this->sequence;
        try {
            return $db->transactional(function () use ($actorId, $capability, $operation): mixed {
                $db = $this->em->getConnection();
                $db->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $db->executeStatement("SET LOCAL lock_timeout = '5s'");
                $db->executeStatement("SET LOCAL statement_timeout = '15s'");
                // Deliberately coarse for this restaurant: graph edits, recipe/stock
                // trigger locks and all aggregate writes have a single lock order.
                $db->executeQuery('SELECT pg_advisory_xact_lock(33705, 1)')->free();
                $fresh = $actorId === null ? null : $this->users->findLocked($actorId, LockMode::PESSIMISTIC_READ);
                $this->policy->denyUnlessAllowed($fresh, $capability);
                $this->actor = $fresh;
                $this->capability = $capability;
                $result = $operation($fresh);
                $this->em->flush();

                return $result;
            });
        } catch (RetryableException $exception) {
            $this->em->clear();
            throw new RetryableConflict('Conflit temporaire; recommencez l’opération complète.', previous: $exception);
        } catch (\Throwable $exception) {
            $this->em->clear();
            throw $exception;
        } finally {
            $this->actor = null;
            $this->capability = null;
        }
    }

    /** Internal collaborators require an authorized operation, never arbitrary public stock access. */
    public function assertActive(Capability ...$allowed): User
    {
        if ($this->actor === null || !$this->em->getConnection()->isTransactionActive()) {
            throw new \LogicException('An authorized business transaction is required.');
        }
        if ($allowed !== [] && !in_array($this->capability, $allowed, true)) {
            throw new \LogicException('This collaborator cannot be used by the current operation.');
        }

        return $this->actor;
    }

    public function sequence(): int
    {
        $this->assertActive();

        return $this->sequence;
    }
}
