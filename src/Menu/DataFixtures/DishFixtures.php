<?php

declare(strict_types=1);

namespace App\Menu\DataFixtures;

use App\Menu\Entity\Dish;
use App\Menu\Entity\DishIngredient;
use App\Menu\Entity\Ingredient;
use App\Menu\Entity\PricingRule;
use App\Menu\Enum\PricingMode;
use App\Shared\DataFixtures\FixtureDecimal;
use App\Stock\DataFixtures\ProductionFixtures;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

final class DishFixtures extends Fixture implements DependentFixtureInterface
{
    /** name, category, manual price (null = automatic), active, description, instructions, direct quantities */
    public const DISHES = [
        'moroccan_salad' => [
            'Salade marocaine', 'STARTER', '32.00', true,
            'Tomates, concombre et oignon, citron et huile d’olive. Portion individuelle fraîche.',
            'Tailler les légumes en dés, mélanger avec huile, jus de citron et sel. Dresser à la commande.',
            ['tomato' => '120', 'cucumber' => '100', 'onion' => '30', 'olive_oil' => '10', 'lemon' => '15', 'salt' => '1'],
        ],
        'carrot_soup' => [
            'Velouté de carottes', 'STARTER', null, true,
            'Un bol de velouté onctueux au bouillon maison et à la crème.',
            'Cuire les carottes dans le bouillon déjà préparé, mixer et ajouter la crème. Rectifier le sel.',
            ['carrot' => '150', 'vegetable_stock' => '200', 'cream' => '20', 'salt' => '1'],
        ],
        'aubergine_gratin' => [
            'Aubergine gratinée', 'STARTER', null, true,
            'Aubergine rôtie, sauce tomate maison et mozzarella fondante.',
            'Rôtir l’aubergine huilée et salée, napper de sauce prête, ajouter la mozzarella et gratiner.',
            ['aubergine' => '180', 'tomato_sauce' => '80', 'mozzarella' => '30', 'olive_oil' => '10', 'salt' => '1'],
        ],
        'green_salad' => [
            'Salade verte aux noix', 'STARTER', null, true,
            'Laitue croquante, concombre et noix, vinaigrette à la moutarde maison.',
            'Essorer la laitue, émincer le concombre et assaisonner avec la vinaigrette prête. Ajouter les noix.',
            ['lettuce' => '80', 'cucumber' => '50', 'vinaigrette' => '25', 'walnut' => '10'],
        ],
        'chickpea_salad' => [
            'Salade de pois chiches', 'STARTER', null, true,
            'Pois chiches, tomates et persil en vinaigrette. Grammage des pois chiches avant trempage.',
            'Tremper les pois chiches une nuit, cuire puis refroidir. Mélanger avec tomate, persil et vinaigrette prête.',
            ['chickpea' => '80', 'tomato' => '60', 'parsley' => '5', 'vinaigrette' => '25'],
        ],
        'bruschetta' => [
            'Tartine du four à pizza', 'STARTER', '36.00', true,
            'Petit pain de pâte à pizza, sauce tomate, mozzarella et basilic.',
            'Abaisser le pâton prêt en petit pain, précuire, garnir de sauce et mozzarella puis gratiner. Ajouter le basilic.',
            ['pizza_dough' => '100', 'tomato_sauce' => '60', 'mozzarella' => '30', 'basil' => '3'],
        ],
        'roast_chicken' => [
            'Poulet rôti et purée', 'MAIN_COURSE', null, true,
            'Filet de poulet de 200 g, purée maison et jus court au bouillon de légumes.',
            'Rôtir le poulet au beurre. Réchauffer la purée prête et réduire le bouillon en jus. Dresser aussitôt.',
            ['chicken' => '200', 'mashed_potato' => '180', 'vegetable_stock' => '60', 'butter' => '10'],
        ],
        'grilled_beef' => [
            'Pavé de bœuf grillé', 'MAIN_COURSE', '110.00', true,
            'Pavé de 200 g, purée maison et courgettes sautées à l’huile d’olive.',
            'Saler et griller le pavé. Sauter les courgettes dans l’huile et réchauffer la purée prête.',
            ['beef' => '200', 'mashed_potato' => '180', 'zucchini' => '100', 'olive_oil' => '10', 'salt' => '2'],
        ],
        'bolognese' => [
            'Pâtes à la bolognaise', 'MAIN_COURSE', null, true,
            'Pâtes au bœuf haché, sauce tomate maison et parmesan. Pâtes pesées sèches.',
            'Saisir le bœuf, ajouter la sauce tomate prête et mijoter. Cuire les pâtes, mélanger puis parsemer de parmesan.',
            ['pasta' => '100', 'minced_beef' => '120', 'tomato_sauce' => '150', 'parmesan' => '15'],
        ],
        'margherita' => [
            'Pizza Margherita', 'MAIN_COURSE', '65.00', true,
            'Pizza individuelle sur pâton de 250 g, sauce tomate maison, mozzarella et basilic.',
            'Abaisser le pâton prêt, étaler la sauce prête et répartir la mozzarella. Cuire au four très chaud, ajouter le basilic.',
            ['pizza_dough' => '250', 'tomato_sauce' => '100', 'mozzarella' => '90', 'basil' => '5'],
        ],
        'vegetable_couscous' => [
            'Couscous aux légumes', 'MAIN_COURSE', null, true,
            'Semoule, pois chiches, carottes et courgettes au bouillon maison. Grammages secs avant cuisson.',
            'Tremper puis cuire les pois chiches. Cuire les légumes au bouillon prêt, hydrater la semoule et dresser avec l’huile.',
            ['semolina' => '100', 'chickpea' => '60', 'carrot' => '80', 'zucchini' => '80', 'vegetable_stock' => '200', 'olive_oil' => '10'],
        ],
        'lemon_fish' => [
            'Poisson blanc au citron', 'MAIN_COURSE', '95.00', true,
            'Filet de 180 g, riz et citron. Réassort attendu : stock physique insuffisant pour une portion.',
            'Cuire le riz, poêler le filet dans l’huile et servir avec le citron. Riz pesé sec.',
            ['fish' => '180', 'rice' => '80', 'lemon' => '20', 'olive_oil' => '10'],
        ],
        'lasagna' => [
            'Lasagnes maison', 'MAIN_COURSE', null, true,
            'Lasagnes au bœuf, sauce tomate et béchamel maison, gratinées au parmesan.',
            'Saisir le bœuf, ajouter la sauce prête. Alterner pâtes sèches, viande et béchamel prête. Parsemer de parmesan et cuire.',
            ['pasta' => '90', 'minced_beef' => '100', 'tomato_sauce' => '120', 'bechamel' => '150', 'parmesan' => '20'],
        ],
        'chicken_skewers' => [
            'Brochettes de poulet', 'MAIN_COURSE', null, true,
            'Poulet de 200 g, poivron et oignon grillés, accompagnés de riz.',
            'Monter les brochettes, huiler et saler puis griller à cœur. Servir avec le riz cuit, pesé sec dans la recette.',
            ['chicken' => '200', 'bell_pepper' => '100', 'onion' => '40', 'rice' => '80', 'olive_oil' => '10', 'salt' => '2'],
        ],
        'zucchini_risotto' => [
            'Risotto aux courgettes', 'MAIN_COURSE', null, false,
            'Riz crémeux, courgette et parmesan. Plat temporairement retiré de la carte par la responsable.',
            'Nacrer le riz au beurre, ajouter le bouillon prêt peu à peu et les courgettes. Terminer avec crème et parmesan.',
            ['rice' => '100', 'zucchini' => '100', 'vegetable_stock' => '300', 'cream' => '30', 'parmesan' => '20', 'butter' => '15'],
        ],
        'pesto_pasta' => [
            'Pâtes au pesto maison', 'MAIN_COURSE', null, true,
            'Pâtes au basilic, noix et parmesan. Le petit lot de pesto ne suffit pas encore à une portion.',
            'Cuire les pâtes pesées sèches, enrober de pesto déjà préparé hors du feu et ajouter le parmesan.',
            ['pasta' => '100', 'pesto' => '80', 'parmesan' => '15'],
        ],
        'chocolate_fondant' => [
            'Fondant au chocolat', 'DESSERT', '38.00', true,
            'Gâteau individuel au cœur de ganache au chocolat noir maison.',
            'Mélanger beurre fondu, sucre, œuf et farine, incorporer la ganache prête et cuire en ramequin en gardant le cœur fondant.',
            ['flour' => '30', 'sugar' => '25', 'butter' => '30', 'egg' => '1', 'chocolate_ganache' => '100'],
        ],
        'apple_crumble' => [
            'Crumble pomme et noix', 'DESSERT', null, true,
            'Pommes rôties sous un crumble croustillant aux noix.',
            'Tailler les pommes, sabler farine, beurre et sucre avec les noix. Répartir sur les fruits et cuire au four.',
            ['apple' => '180', 'flour' => '40', 'butter' => '30', 'sugar' => '25', 'walnut' => '10'],
        ],
        'orange_verrine' => [
            'Verrine yaourt et orange', 'DESSERT', null, true,
            'Yaourt nature, crème fouettée et quartiers d’orange fraîche.',
            'Fouetter la crème avec le sucre, incorporer le yaourt et dresser avec les suprêmes d’orange. Réserver au froid.',
            ['yogurt' => '100', 'cream' => '80', 'sugar' => '20', 'orange' => '80'],
        ],
        'semolina_cake' => [
            'Moelleux de semoule à l’orange', 'DESSERT', null, true,
            'Petit gâteau de semoule et yaourt, parfumé à l’orange.',
            'Blanchir œuf et sucre, ajouter yaourt, huile et jus d’orange puis farine et semoule. Cuire en moule individuel.',
            ['semolina' => '50', 'flour' => '25', 'sugar' => '30', 'egg' => '1', 'yogurt' => '40', 'orange' => '100', 'olive_oil' => '10'],
        ],
    ];

    public function load(ObjectManager $manager): void
    {
        foreach (self::DISHES as $key => [$name, $category, $manualPrice, $active, $description, $recipe, $quantities]) {
            $totalCost = '0';
            foreach ($quantities as $ingredientKey => $quantity) {
                $ingredient = $this->getReference('ingredient.'.$ingredientKey, Ingredient::class);
                $totalCost = bcadd($totalCost, bcmul($quantity, $ingredient->unitCost, 20), 20);
            }

            $cost = FixtureDecimal::round($totalCost, 8);
            $rule = $this->getReference('pricing.'.$category, PricingRule::class);
            $price = $manualPrice ?? FixtureDecimal::divide(
                $cost,
                bcsub('1', bcdiv($rule->targetMargin, '100', 20), 20),
                2,
            );
            $dish = new Dish(
                $name,
                $category,
                $price,
                $cost,
                $manualPrice === null ? PricingMode::Automatic : PricingMode::Manual,
                $description,
                $recipe,
                isActive: $active,
                createdAt: new DateTimeImmutable('2026-12-01T10:00:00+00:00'),
                updatedAt: new DateTimeImmutable('2026-12-01T10:00:00+00:00'),
            );
            $manager->persist($dish);
            $this->addReference('dish.'.$key, $dish);
            foreach ($quantities as $ingredientKey => $quantity) {
                $manager->persist(new DishIngredient(
                    $dish,
                    $this->getReference('ingredient.'.$ingredientKey, Ingredient::class),
                    $quantity,
                ));
            }
        }

        $manager->flush();
        // Recipe triggers run after each line; read their final result into Doctrine.
        foreach (array_keys(self::DISHES) as $key) {
            $manager->refresh($this->getReference('dish.'.$key, Dish::class));
        }
    }

    public function getDependencies(): array
    {
        return [PricingRuleFixtures::class, ProductionFixtures::class];
    }
}
