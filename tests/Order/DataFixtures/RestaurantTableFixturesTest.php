<?php

declare(strict_types=1);

namespace App\Tests\Order\DataFixtures;

use App\Tests\Shared\DataFixtures\FixtureDatabaseTestCase;

final class RestaurantTableFixturesTest extends FixtureDatabaseTestCase
{
    public function testDiningRoomStartsFreeWithSixtyCovers(): void
    {
        self::assertSame(range(1, 15), array_map('intval', $this->database->fetchFirstColumn('SELECT number FROM restaurant_table ORDER BY number')));
        self::assertSame(60, (int) $this->database->fetchOne('SELECT sum(capacity) FROM restaurant_table'));
        $this->assertNoRows('SELECT * FROM restaurant_table WHERE NOT is_active OR capacity <> 4');
        foreach (['customer_order', 'ordered_menu', 'order_item', 'order_ingredient', 'inventory', 'inventory_item'] as $table) {
            self::assertSame(0, (int) $this->database->fetchOne('SELECT count(*) FROM '.$table));
        }
    }
}
