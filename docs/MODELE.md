# Modèle de données

L'application repose sur un modèle relationnel de **22 tables métier**, gérées
avec **Doctrine ORM et PostgreSQL**, réparties en cinq modules.

## Organisation

| Module | Entités | Rôle |
| --- | --- | --- |
| Auth | `User`, `UserInvitation` | Employés, rôles manager/chef/serveur et invitations. |
| Menu | `Ingredient`, `IngredientComponent`, `Dish`, `DishIngredient`, `Menu`, `MenuDish`, `PricingRule` | Ingrédients bruts ou préparés, recettes, plats, formules et marges cibles. |
| Order | `RestaurantTable`, `CustomerOrder`, `OrderItem`, `OrderedMenu`, `OrderIngredient` | Tables, commandes, sélections de menus et besoins en ingrédients. |
| Purchasing | `Supplier`, `PurchasedProduct`, `Purchase`, `PurchaseItem` | Fournisseurs, produits conditionnés, informations allergènes et achats. |
| Stock | `StockMovement`, `ProductionBatch`, `Inventory`, `InventoryItem` | Mouvements de stock, lots de préparation et comptages physiques. |

## Relations clés

- Un plat utilise plusieurs ingrédients via `DishIngredient`, qui précise la
  quantité par portion. Un ingrédient préparé possède ses composants via
  `IngredientComponent` et son propre stock.
- Un menu propose des plats via `MenuDish`. Une table possède des commandes,
  chacune contenant des `OrderItem`. Un `OrderedMenu` regroupe une entrée, un plat
  et un dessert choisis ; `OrderIngredient` conserve les besoins de chaque ligne.
- Un achat appartient à un fournisseur et contient des lignes de produits liés
  aux ingrédients bruts. Sa réception alimente le stock. `StockMovement` trace
  les achats, productions, services, pertes et ajustements d'inventaire.

## Règles essentielles

Les commandes réservent les ingrédients, puis le service consomme le stock.
Le stock ne peut pas devenir négatif. Les prix et coûts historiques sont conservés,
et une commande clôturée constitue la facture. Les quantités utilisent les grammes,
millilitres ou pièces ; les montants en MAD sont calculés en décimaux exacts.

Voir aussi les [décisions métier](DECISIONS.md).
