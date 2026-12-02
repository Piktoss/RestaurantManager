<?php

declare(strict_types=1);

namespace App\Shared\Service;

use App\Menu\Entity\Ingredient;
use App\Shared\Exception\RecordNotFound;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/** Lock and refresh once per operation, preserving that operation's pending writes. */
final class EntityLock
{
    private int $sequence = -1;
    /** @var array<string, object> */
    private array $locked = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BusinessTransaction $transaction,
    ) {
    }

    /** @template T of object @param class-string<T> $class @return T */
    public function get(string $class, int $id): object
    {
        $sequence = $this->transaction->sequence();
        if ($sequence !== $this->sequence) {
            $this->locked = [];
            $this->sequence = $sequence;
        }
        $key = $class.':'.$id;
        if (!isset($this->locked[$key])) {
            $entity = $id > 0 ? $this->em->find($class, $id) : null;
            if ($entity === null) {
                throw new RecordNotFound('Enregistrement introuvable.');
            }
            $this->em->refresh($entity, LockMode::PESSIMISTIC_WRITE);
            $this->locked[$key] = $entity;
        }

        return $this->locked[$key];
    }

    /** @param list<int> $ids @return array<int, Ingredient> */
    public function ingredients(array $ids): array
    {
        $ids = array_unique($ids);
        sort($ids, SORT_NUMERIC);
        $ingredients = [];
        foreach ($ids as $id) {
            if (!is_int($id)) {
                throw new \InvalidArgumentException('Ingredient identifiers must be integers.');
            }
            $ingredients[$id] = $this->get(Ingredient::class, $id);
        }

        return $ingredients;
    }
}
