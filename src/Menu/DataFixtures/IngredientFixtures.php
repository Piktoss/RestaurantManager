<?php

declare(strict_types=1);

namespace App\Menu\DataFixtures;

use App\Menu\Entity\Ingredient;
use App\Menu\Entity\IngredientComponent;
use App\Menu\Enum\IngredientType;
use App\Shared\Enum\Unit;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

final class IngredientFixtures extends Fixture
{
    /** name, canonical unit, minimum stock, supplier key, package quantity, MAD/package, package count */
    public const RAW = [
        'tomato' => ['Tomate ronde', Unit::Gram, '3000', 'produce', '10000', '80.00', '1'],
        'onion' => ['Oignon jaune', Unit::Gram, '2000', 'produce', '5000', '30.00', '2'],
        'garlic' => ['Ail', Unit::Gram, '200', 'produce', '1000', '35.00', '2'],
        'carrot' => ['Carotte', Unit::Gram, '2000', 'produce', '5000', '30.00', '2'],
        'potato' => ['Pomme de terre', Unit::Gram, '3000', 'produce', '10000', '60.00', '2'],
        'zucchini' => ['Courgette', Unit::Gram, '2000', 'produce', '5000', '45.00', '2'],
        'aubergine' => ['Aubergine', Unit::Gram, '1500', 'produce', '5000', '40.00', '1'],
        'bell_pepper' => ['Poivron rouge', Unit::Gram, '1000', 'produce', '3000', '36.00', '2'],
        'lettuce' => ['Laitue lavée', Unit::Gram, '500', 'produce', '1000', '18.00', '3'],
        'cucumber' => ['Concombre', Unit::Gram, '1000', 'produce', '3000', '24.00', '2'],
        'lemon' => ['Citron', Unit::Gram, '500', 'produce', '2000', '24.00', '2'],
        'basil' => ['Basilic frais', Unit::Gram, '100', 'produce', '500', '25.00', '2'],
        'parsley' => ['Persil frais', Unit::Gram, '100', 'produce', '500', '10.00', '2'],
        'celery' => ['Céleri branche', Unit::Gram, '500', 'produce', '1000', '12.00', '2'],
        'apple' => ['Pomme Golden', Unit::Gram, '1500', 'produce', '5000', '60.00', '2'],
        'orange' => ['Orange à jus', Unit::Gram, '1500', 'produce', '5000', '40.00', '2'],
        'chicken' => ['Filet de poulet', Unit::Gram, '2000', 'meat', '5000', '275.00', '2'],
        'beef' => ['Pavé de bœuf', Unit::Gram, '1000', 'meat', '5000', '500.00', '1'],
        'minced_beef' => ['Bœuf haché', Unit::Gram, '1000', 'meat', '5000', '375.00', '1'],
        'fish' => ['Filet de poisson blanc', Unit::Gram, '1000', 'meat', '100', '12.00', '1'],
        'milk' => ['Lait entier', Unit::Millilitre, '3000', 'dairy', '1000', '8.50', '20'],
        'cream' => ['Crème entière', Unit::Millilitre, '1000', 'dairy', '1000', '45.00', '5'],
        'butter' => ['Beurre doux', Unit::Gram, '500', 'dairy', '1000', '80.00', '4'],
        'mozzarella' => ['Mozzarella', Unit::Gram, '1000', 'dairy', '1000', '75.00', '4'],
        'parmesan' => ['Parmesan', Unit::Gram, '500', 'dairy', '1000', '180.00', '2'],
        'yogurt' => ['Yaourt nature', Unit::Gram, '1000', 'dairy', '1000', '20.00', '4'],
        'egg' => ['Œuf frais', Unit::Piece, '30', 'dairy', '30', '45.00', '3'],
        'flour' => ['Farine de blé', Unit::Gram, '3000', 'dry_goods', '5000', '40.00', '4'],
        'sugar' => ['Sucre semoule', Unit::Gram, '2000', 'dry_goods', '5000', '45.00', '2'],
        'rice' => ['Riz rond', Unit::Gram, '2000', 'dry_goods', '5000', '70.00', '2'],
        'pasta' => ['Pâtes sèches', Unit::Gram, '2000', 'dry_goods', '5000', '75.00', '2'],
        'semolina' => ['Semoule fine', Unit::Gram, '2000', 'dry_goods', '5000', '50.00', '2'],
        'chickpea' => ['Pois chiche sec', Unit::Gram, '1500', 'dry_goods', '5000', '60.00', '2'],
        'olive_oil' => ["Huile d'olive", Unit::Millilitre, '1000', 'dry_goods', '5000', '350.00', '2'],
        'vinegar' => ['Vinaigre de cidre', Unit::Millilitre, '500', 'dry_goods', '1000', '15.00', '3'],
        'mustard' => ['Moutarde', Unit::Gram, '300', 'dry_goods', '1000', '35.00', '2'],
        'salt' => ['Sel fin', Unit::Gram, '500', 'dry_goods', '1000', '3.00', '3'],
        'pepper' => ['Poivre noir moulu', Unit::Gram, '100', 'dry_goods', '500', '60.00', '2'],
        'yeast' => ['Levure boulangère sèche', Unit::Gram, '100', 'dry_goods', '500', '25.00', '1'],
        'chocolate' => ['Chocolat noir pâtissier', Unit::Gram, '500', 'dry_goods', '1000', '95.00', '3'],
        'walnut' => ['Cerneaux de noix', Unit::Gram, '500', 'dry_goods', '1000', '110.00', '2'],
        'water' => ['Eau de source', Unit::Millilitre, '5000', 'dry_goods', '5000', '6.00', '5'],
    ];

    /** Topological order: bouillon must exist and be produced before tomato sauce. */
    public const PREPARED = [
        'vegetable_stock' => [
            'Bouillon de légumes', Unit::Millilitre, '1000', '5000',
            'Tailler les légumes, couvrir avec l’eau et frémir 45 minutes. Filtrer et mesurer 5 litres de bouillon.',
            ['water' => '4500', 'carrot' => '300', 'onion' => '250', 'celery' => '150', 'salt' => '30'],
        ],
        'tomato_sauce' => [
            'Sauce tomate maison', Unit::Millilitre, '1000', '5000',
            'Suer l’oignon et l’ail dans l’huile. Ajouter tomates et bouillon, mijoter puis mixer. Mesurer le rendement réel après réduction.',
            ['tomato' => '4500', 'onion' => '500', 'vegetable_stock' => '300', 'olive_oil' => '100', 'garlic' => '30', 'salt' => '20', 'pepper' => '3'],
        ],
        'bechamel' => [
            'Béchamel', Unit::Millilitre, '500', '3000',
            'Cuire un roux de beurre et farine, verser le lait chaud progressivement et cuire en remuant. Assaisonner.',
            ['milk' => '2700', 'butter' => '180', 'flour' => '180', 'salt' => '12', 'pepper' => '3'],
        ],
        'pizza_dough' => [
            'Pâte à pizza', Unit::Gram, '1000', '5000',
            'Pétrir farine, eau, levure, huile et sel. Laisser fermenter au froid puis peser et portionner les pâtons.',
            ['flour' => '3000', 'water' => '1800', 'olive_oil' => '120', 'yeast' => '30', 'salt' => '50'],
        ],
        'vinaigrette' => [
            'Vinaigrette à la moutarde', Unit::Millilitre, '200', '1000',
            'Dissoudre le sel dans le vinaigre, ajouter moutarde et poivre puis émulsionner avec l’huile.',
            ['olive_oil' => '650', 'vinegar' => '250', 'mustard' => '80', 'salt' => '15', 'pepper' => '5'],
        ],
        'mashed_potato' => [
            'Purée de pommes de terre', Unit::Gram, '500', '3000',
            'Cuire les pommes de terre à la vapeur, passer au moulin et incorporer lait chaud, beurre et sel. Peser après dessiccation.',
            ['potato' => '2700', 'milk' => '450', 'butter' => '150', 'salt' => '20'],
        ],
        'chocolate_ganache' => [
            'Ganache au chocolat noir', Unit::Gram, '200', '1000',
            'Verser la crème chaude sur le chocolat haché, émulsionner et refroidir rapidement.',
            ['chocolate' => '650', 'cream' => '350'],
        ],
        'pesto' => [
            'Pesto basilic et noix', Unit::Gram, '150', '600',
            'Mixer basilic, noix, parmesan et ail avec l’huile, saler puis conserver au froid. Petit lot d’essai avant réassort.',
            ['basil' => '150', 'olive_oil' => '250', 'parmesan' => '150', 'garlic' => '20', 'walnut' => '50', 'salt' => '5'],
        ],
    ];

    public function load(ObjectManager $manager): void
    {
        foreach (self::RAW as $key => [$name, $unit, $minimum]) {
            $ingredient = new Ingredient($name, IngredientType::Raw, $unit, minimumStock: $minimum);
            $manager->persist($ingredient);
            $this->addReference('ingredient.'.$key, $ingredient);
        }

        foreach (self::PREPARED as $key => [$name, $unit, $minimum, $yield, $recipe]) {
            $ingredient = new Ingredient(
                $name,
                IngredientType::Prepared,
                $unit,
                minimumStock: $minimum,
                recipe: $recipe,
                yieldQuantity: $yield,
            );
            $manager->persist($ingredient);
            $this->addReference('ingredient.'.$key, $ingredient);
        }

        $manager->flush();

        foreach (self::PREPARED as $key => $definition) {
            foreach ($definition[5] as $componentKey => $quantity) {
                $manager->persist(new IngredientComponent(
                    $this->getReference('ingredient.'.$key, Ingredient::class),
                    $this->getReference('ingredient.'.$componentKey, Ingredient::class),
                    $quantity,
                ));
            }
        }

        $manager->flush();
    }
}
