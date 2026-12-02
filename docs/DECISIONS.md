# Décisions métier

## 1. Le coût d'un plat déjà servi change-t-il si le prix d'achat d'un ingrédient évolue ?

**Non.** Au service, les quantités consommées et leur coût unitaire moyen pondéré
sont figés dans les mouvements `SERVING`. Une réception à un nouveau prix peut
modifier la valorisation du stock et les estimations courantes, sans recalculer
les plats déjà servis ni les factures clôturées.

## 2. Comment enregistrer les pertes (casse, péremption, erreur en cuisine) ?

Le chef ou le manager déclare l'ingrédient, la quantité et un motif. Un mouvement
négatif `WASTE` diminue le stock non réservé et conserve la date, l'auteur et le
coût. Pour un plat annulé en préparation, la cuisine précise si les ingrédients
ont été utilisés : ils sont alors comptabilisés en perte ; sinon, seule leur
réservation est libérée.

## 3. Un menu « entrée + plat + dessert au choix » est-il un plat comme les autres ?

**Non.** C'est une formule distincte à prix fixe, avec un choix parmi les options
autorisées pour chaque catégorie : entrée, plat et dessert. Les trois plats
gardent leur recette, leur suivi en cuisine et leur consommation de stock.
La facture compte le prix du menu une seule fois, sans ajouter le prix des plats.

## 4. Le stock d'un ingrédient peut-il devenir négatif ?

**Non.** Les nouvelles réservations utilisent uniquement le stock physique moins
les quantités déjà réservées. Au service, la consommation et la libération de
la réservation sont atomiques. Les transactions avec verrouillage et une
contrainte PostgreSQL imposent `0 ≤ stock réservé ≤ stock physique`.

## 5. Que faire quand l'information allergène est absente ou incohérente ?

Une information absente ou douteuse doit être traitée comme **inconnue**
(`UNKNOWN`), jamais comme « sans allergènes », et vérifiée auprès du fournisseur.
Le projet affiche cet avertissement et conserve les informations existantes lors
des modifications de produit. L'intégration Open Food Facts et la détection
automatique des incohérences restent à implémenter.
