<?php

declare(strict_types=1);

namespace App\Tests\Menu\Unit;

use App\Menu\Service\RecipeGraph;
use App\Shared\Exception\BusinessRuleViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecipeGraphTest extends TestCase
{
    public function testNestedGraphCanSharePreparedAndRawComponents(): void
    {
        $graph = new RecipeGraph();
        $graph->assertAcyclic([10 => [20, 30], 20 => [30, 40], 30 => [40]]);
        $graph->assertReplacement([10 => [20], 20 => [30]], 10, [20, 30]);
        $graph->assertAcyclic([]);
        $this->addToAssertionCount(3);
    }

    #[DataProvider('cycles')]
    public function testDirectAndIndirectCyclesAreRejected(array $graph): void
    {
        $this->expectException(BusinessRuleViolation::class);
        $this->expectExceptionMessage('cycle');
        (new RecipeGraph())->assertAcyclic($graph);
    }

    public static function cycles(): iterable
    {
        yield 'self' => [[1 => [1]]];
        yield 'two-node' => [[1 => [2], 2 => [1]]];
        yield 'indirect' => [[1 => [2, 5], 2 => [3], 3 => [4], 4 => [1]]];
        yield 'disconnected' => [[1 => [2], 3 => [4], 4 => [3]]];
    }

    public function testReplacementChecksTheResultingGraphRatherThanOnlyNewChildren(): void
    {
        $this->expectException(BusinessRuleViolation::class);
        (new RecipeGraph())->assertReplacement([1 => [2], 2 => [3]], 3, [1]);
    }
}
