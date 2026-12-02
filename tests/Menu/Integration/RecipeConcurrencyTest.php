<?php

declare(strict_types=1);

namespace App\Tests\Menu\Integration;

use App\Menu\Entity\Ingredient;
use App\Menu\Entity\IngredientComponent;
use App\Menu\Enum\IngredientType;
use App\Shared\Enum\Unit;
use App\Tests\Shared\Support\BusinessTestCase;
use App\Tests\Shared\Support\ConcurrentBusinessOperations;

final class RecipeConcurrencyTest extends BusinessTestCase
{
    use ConcurrentBusinessOperations;

    public function testConcurrentRecipeEditsCannotCreateAnIndirectCycle(): void
    {
        $manager = $this->staff();
        $raw = new Ingredient('Raw component', IngredientType::Raw, Unit::Gram);
        $first = new Ingredient('First preparation', IngredientType::Prepared, Unit::Gram, recipe: 'Original first recipe', yieldQuantity: '100.000');
        $second = new Ingredient('Second preparation', IngredientType::Prepared, Unit::Gram, recipe: 'Original second recipe', yieldQuantity: '100.000');
        $this->save($raw, $first, $second);
        $this->save(new IngredientComponent($first, $raw, '20.000'), new IngredientComponent($second, $raw, '20.000'));

        // All setup is committed: each worker owns its own real PostgreSQL connection.
        $this->db()->beginTransaction();
        $this->db()->executeQuery('SELECT pg_advisory_xact_lock(33705, 1)')->free();
        $results = $this->raceBusinessOperations($this->db(), [
            [
                'operation' => 'recipe',
                'actor' => $manager->getId(),
                'ingredient' => $first->getId(),
                'instructions' => 'Concurrent first recipe',
                'yield' => '100.000',
                'components' => [$second->getId() => '10.000'],
            ],
            [
                'operation' => 'recipe',
                'actor' => $manager->getId(),
                'ingredient' => $second->getId(),
                'instructions' => 'Concurrent second recipe',
                'yield' => '100.000',
                'components' => [$first->getId() => '10.000'],
            ],
        ]);

        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame(['OK', 'REJECTED'], $statuses);
        $rejected = array_values(array_filter($results, static fn (array $result): bool => $result['status'] === 'REJECTED'));
        self::assertStringContainsString('cycle', strtolower($rejected[0]['message']));
        self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(*) FROM ingredient_component'));
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM ingredient_component WHERE component_ingredient_id = ?', [$raw->getId()]));
        self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM ingredient WHERE recipe LIKE 'Concurrent%'"));
        self::assertSame(1, (int) $this->db()->fetchOne("SELECT count(*) FROM ingredient WHERE recipe LIKE 'Original%'"));
        $winner = $results[0]['status'] === 'OK' ? $first : $second;
        $loser = $results[0]['status'] === 'OK' ? $second : $first;
        self::assertSame('10.000', $this->db()->fetchOne(
            'SELECT quantity FROM ingredient_component WHERE parent_ingredient_id = ? AND component_ingredient_id = ?',
            [$winner->getId(), $loser->getId()],
        ));
        self::assertSame('20.000', $this->db()->fetchOne(
            'SELECT quantity FROM ingredient_component WHERE parent_ingredient_id = ? AND component_ingredient_id = ?',
            [$loser->getId(), $raw->getId()],
        ));
        self::assertSame([], $this->db()->fetchAllAssociative(<<<'SQL'
            WITH RECURSIVE paths AS (
                SELECT parent_ingredient_id, component_ingredient_id AS node,
                    ARRAY[parent_ingredient_id] AS visited, false AS cycle
                FROM ingredient_component
                UNION ALL
                SELECT p.parent_ingredient_id, c.component_ingredient_id,
                    p.visited || p.node, c.component_ingredient_id = ANY(p.visited || p.node)
                FROM paths p JOIN ingredient_component c ON c.parent_ingredient_id = p.node
                WHERE NOT p.cycle
            ) SELECT * FROM paths WHERE cycle
            SQL));
    }
}
