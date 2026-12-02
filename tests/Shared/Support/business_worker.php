<?php

declare(strict_types=1);

use App\Auth\Entity\User;
use App\Menu\Entity\Dish;
use App\Menu\Service\RecipeService;
use App\Order\Entity\CustomerOrder;
use App\Order\Entity\OrderIngredient;
use App\Order\Entity\OrderItem;
use App\Order\Entity\RestaurantTable;
use App\Order\Enum\OrderItemStatus;
use App\Order\Enum\OrderStatus;
use App\Order\Service\OrderService;
use App\Order\Service\OrderItemWorkflow;
use App\Purchasing\Exception\AlreadyReceived;
use App\Purchasing\Service\PurchaseService;
use App\Shared\Enum\Capability;
use App\Shared\Exception\BusinessRuleViolation;
use App\Shared\Service\BusinessTransaction;
use App\Shared\Service\Decimal;
use App\Shared\Service\EntityLock;
use App\Stock\Entity\InventoryItem;
use App\Stock\Enum\InventoryStatus;
use App\Stock\Enum\StockMovementType;
use App\Stock\Service\StockService;
use App\Stock\Service\ProductionService;
use App\Stock\Service\WasteService;
use App\Stock\Service\InventoryService;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 3).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$kernel = new App\Kernel('test', true);
$kernel->boot();

try {
    $container = $kernel->getContainer()->get('test.service_container');
    if (isset($input['time'])) {
        $container->set('clock', new MockClock($input['time']));
    }
    $entityManager = $container->get('doctrine')->getManager();
    $database = $entityManager->getConnection();
    if (getenv('BUSINESS_DATABASE_TESTS') !== '1'
        || !preg_match('/^plan04_[a-z0-9_]+_test$/D', $database->fetchOne('SELECT current_database()'))) {
        throw new LogicException('An explicitly enabled disposable business database is required.');
    }
    $database->executeQuery("SELECT set_config('application_name', ?, false)", [$input['name']])->free();
    $database->executeStatement("SET lock_timeout = '12s'");
    $database->executeStatement("SET statement_timeout = '13s'");
    $actor = $entityManager->find(User::class, $input['actor']);
    if (!$actor instanceof User) {
        throw new LogicException('The test actor must be committed before starting workers.');
    }

    try {
        switch ($input['operation']) {
            case 'recipe':
                $container->get(RecipeService::class)->setPreparedRecipe(
                    $actor,
                    $input['ingredient'],
                    $input['instructions'],
                    $input['yield'],
                    $input['components'],
                );
                break;
            case 'waste_stock':
                $container->get(BusinessTransaction::class)->run($actor, Capability::Waste, function () use ($container, $input): void {
                    $ingredients = $container->get(EntityLock::class)->ingredients(array_keys($input['quantities']));
                    foreach ($input['quantities'] as $id => $quantity) {
                        $container->get(StockService::class)->decrease(
                            $ingredients[$id],
                            $quantity,
                            StockMovementType::Waste,
                            null,
                            'Concurrent stock test waste',
                        );
                    }
                });
                break;
            case 'increase_stock':
                $container->get(BusinessTransaction::class)->run($actor, Capability::Inventory, function () use ($container, $input): void {
                    $locks = $container->get(EntityLock::class);
                    $ingredients = $locks->ingredients(array_keys($input['quantities']));
                    foreach ($input['quantities'] as $id => $quantity) {
                        $line = $locks->get(InventoryItem::class, $input['inventoryLines'][$id]);
                        $container->get(StockService::class)->increase(
                            $ingredients[$id],
                            $quantity,
                            Decimal::mul($quantity, $ingredients[$id]->unitCost),
                            StockMovementType::InventoryAdjustment,
                            $line,
                            'Concurrent stock test adjustment',
                        );
                        $line->inventory->status = InventoryStatus::Validated;
                        $line->inventory->validatedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                    }
                });
                break;
            case 'receive_purchase':
                $container->get(PurchaseService::class)->receive($actor, $input['purchase']);
                break;
            case 'produce_preparation':
                $container->get(ProductionService::class)->confirm($actor, $input['ingredient'], $input['planned'], $input['actual']);
                break;
            case 'declare_waste':
                $container->get(WasteService::class)->declare($actor, $input['ingredient'], $input['quantity'], $input['unit'], 'Concurrent public waste declaration');
                break;
            case 'validate_inventory':
                $container->get(InventoryService::class)->validate($actor, $input['inventory']);
                break;
            case 'open_order':
                $container->get(OrderService::class)->open($actor, $input['table']);
                break;
            case 'add_dish':
                $container->get(OrderService::class)->addDish($actor, $input['order'], $input['dish'], $input['quantity']);
                break;
            case 'serve_item':
                $container->get(OrderItemWorkflow::class)->serve($actor, $input['item']);
                break;
            case 'reserve_stock':
                $container->get(BusinessTransaction::class)->run($actor, Capability::Orders, function (User $fresh) use ($container, $entityManager, $input): void {
                    $locks = $container->get(EntityLock::class);
                    $table = $locks->get(RestaurantTable::class, $input['table']);
                    $dish = $locks->get(Dish::class, $input['dish']);
                    $ingredients = $locks->ingredients(array_keys($input['quantities']));
                    $order = new CustomerOrder('CONCURRENT-RESERVE-'.$input['name'], $table, $fresh, OrderStatus::Confirmed);
                    $item = new OrderItem($order, $dish, $dish->name, 1, $dish->sellingPrice, '0.00000000', OrderItemStatus::Pending);
                    $entityManager->persist($order);
                    $entityManager->persist($item);
                    $requirements = [];
                    foreach ($input['quantities'] as $id => $quantity) {
                        $requirement = new OrderIngredient($item, $ingredients[$id], $quantity, $ingredients[$id]->unitCost);
                        $entityManager->persist($requirement);
                        $requirements[] = $requirement;
                    }
                    $entityManager->flush();
                    $container->get(StockService::class)->reserve($requirements);
                });
                break;
            default:
                throw new LogicException('Unknown concurrent business operation.');
        }
        echo json_encode(['status' => 'OK'], JSON_THROW_ON_ERROR);
    } catch (AlreadyReceived $error) {
        echo json_encode(['status' => 'ALREADY_RECEIVED', 'message' => $error->getMessage()], JSON_THROW_ON_ERROR);
    } catch (BusinessRuleViolation $error) {
        echo json_encode(['status' => 'REJECTED', 'message' => $error->getMessage()], JSON_THROW_ON_ERROR);
    }
} finally {
    $kernel->shutdown();
}
