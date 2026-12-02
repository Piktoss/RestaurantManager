<?php

declare(strict_types=1);

namespace App\Menu\Service;

use App\Shared\Exception\BusinessRuleViolation;

final class RecipeGraph
{
    /** @param array<int, list<int>> $graph Parent ingredient to direct component identifiers. */
    public function assertAcyclic(array $graph): void
    {
        $visited = [];
        $active = [];
        foreach (array_keys($graph) as $ingredient) {
            $this->visit($ingredient, $graph, $visited, $active);
        }
    }

    /** @param array<int, list<int>> $graph */
    public function assertReplacement(array $graph, int $parentId, array $componentIds): void
    {
        $graph[$parentId] = $componentIds;
        $this->assertAcyclic($graph);
    }

    private function visit(int $ingredient, array $graph, array &$visited, array &$active): void
    {
        if (isset($active[$ingredient])) {
            throw new BusinessRuleViolation('Ingredient recipes cannot contain a cycle.');
        }
        if (isset($visited[$ingredient])) {
            return;
        }
        $active[$ingredient] = true;
        foreach ($graph[$ingredient] ?? [] as $component) {
            $this->visit($component, $graph, $visited, $active);
        }
        unset($active[$ingredient]);
        $visited[$ingredient] = true;
    }
}
