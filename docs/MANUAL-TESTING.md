# Maison — lancement et validation manuelle du Plan 05

Interface française, montants en MAD, dates affichées en Africa/Casablanca.
Implémentation : Symfony 7.4.25 / PHP 8.4.28, Twig, Symfony Forms, AssetMapper,
Stimulus et Turbo déjà installés. Aucune dépendance frontend ajoutée, aucun
serveur Node, aucune ressource CDN requise. Les polices utilisent les équivalents
système locaux lorsque Manrope ou Inter ne sont pas installées.

Le propriétaire a demandé à conserver l'initialisation de la base et la
vérification des workflows. **Aucune migration ni fixture n'a été exécutée
pendant le Plan 05.** La base Compose observée était vide. Les écrans utilisent
uniquement les données persistées ; aucun chiffre ou article de démonstration
n'est ajouté par les contrôleurs ou le JavaScript.

## Fichiers principaux

- templates/layouts et templates/components : structures auth/application,
  navigation, formulaires, boutons, statuts, filtres et pagination partagés.
- templates/identity, menu, order, stock et purchasing : écrans des trois rôles ;
  templates/bundles/TwigBundle/Exception : erreurs de production.
- assets/styles : tokens Maison, base, composants, mises en page, responsive,
  impression et erreurs ; assets/controllers : navigation, confirmations,
  formulaires dynamiques, synchronisation, invitations et retours de stock.
- src/Auth, Menu, Order, Stock et Purchasing : adaptateurs Controller/Form et
  projections de lecture ; les services métier des plans précédents sont réutilisés.
- src/Shared/Http, Form et Twig : traitement des formulaires, erreurs localisées,
  transport décimal exact et présentation ; config/packages : sécurité,
  Twig, AssetMapper et langue française. INSTALL.md et DECISIONS.md sont actualisés.

## Démarrer sur cette machine Windows

Dans PowerShell, depuis le dossier contenant composer.json :

~~~powershell
cd C:\Users\Work\Desktop\RestaurantManager-PFEchallange\RestaurantManager
composer install
docker compose up -d database mailer
docker compose port database 5432
docker compose port mailer 1025
docker compose port mailer 8025
~~~

Compose publie des ports dynamiques. Ne pas supposer que PostgreSQL écoute sur
5432 sur l'hôte. Lors de l'inspection : PostgreSQL 61352, SMTP 61350 et Mailpit
61351 ; relire les ports après chaque recréation de conteneur.

Configurer une base existante **déjà migrée et peuplée**, dans .env.local ignoré
par Git ou dans le terminal qui lancera PHP :

~~~powershell
$databasePort = (docker compose port database 5432).Split(':')[-1]
$smtpPort = (docker compose port mailer 1025).Split(':')[-1]
$env:APP_ENV = 'dev'
$env:APP_DEBUG = '1'
# Remplacer le nom et les identifiants si votre configuration diffère.
$env:DATABASE_URL = "postgresql://app:!ChangeMe!@127.0.0.1:$databasePort/maison_plan05_demo?serverVersion=16&charset=utf8"
$env:MAILER_DSN = "smtp://127.0.0.1:$smtpPort"
$env:MAILER_FROM = 'noreply@restaurant.test'
$env:DEFAULT_URI = 'http://127.0.0.1:8000'
php -d extension=pdo_pgsql bin/console importmap:install
php -d extension=pdo_pgsql bin/console cache:clear
php -d extension=pdo_pgsql -d variables_order=EGPCS -S 127.0.0.1:8000 -t public
~~~

Ouvrir **http://127.0.0.1:8000/auth/login**. Ctrl+C arrête le serveur.
Le flag variables_order permet au serveur PHP Windows de lire les variables
d'environnement du terminal. pdo_pgsql n'est pas activé par défaut sur le PHP
inspecté ; retirer son flag si l'extension est déjà activée dans php.ini.
BCMath, mbstring et intl sont également nécessaires.

Les assets de production sont générés ainsi, sans accès à la base :

~~~powershell
php -d extension=pdo_pgsql bin/console cache:clear --env=prod --no-debug
php -d extension=pdo_pgsql bin/console asset-map:compile --env=prod --no-debug
~~~

Après une modification CSS/JS dans un checkout contenant public/assets/manifest.json,
relancer la compilation pour actualiser les fichiers compilés. Utiliser HTTPS,
un APP_SECRET propre au déploiement et un vrai transport mail en production.
Les cookies de session de production sont obligatoirement Secure.

### Initialiser une nouvelle base de démonstration — action du propriétaire

Avant de lancer le serveur, ces commandes peuvent initialiser la démonstration.
Elles n'ont **pas** été exécutées. Utiliser exclusivement une nouvelle
base dédiée, jamais une base contenant des données à conserver. Les migrations
et fixtures sont celles des Plans 01–04, sans changement de modèle.

~~~powershell
# Si la base existe déjà, arrêter ici et vérifier son contenu.
docker compose exec -T database createdb -U app maison_plan05_demo
if ($LASTEXITCODE -ne 0) { throw 'La création a échoué. Ne pas poursuivre le chargement.' }
# DATABASE_URL doit pointer vers maison_plan05_demo comme ci-dessus.
php -d extension=pdo_pgsql bin/console doctrine:migrations:status
php -d extension=pdo_pgsql bin/console doctrine:migrations:migrate --no-interaction
php -d extension=pdo_pgsql bin/console doctrine:schema:validate
# ATTENTION : cette commande purge la base sélectionnée.
php -d extension=pdo_pgsql bin/console doctrine:fixtures:load --no-interaction
~~~

Vérifier le nom réel de la base avant le chargement. Ne pas utiliser --append
pour essayer de peupler une base existante et ne pas recharger les fixtures entre
les étapes du parcours : commandes, lots et mouvements doivent rester persistés.

## Comptes de démonstration

Valeurs vérifiées dans src/Auth/DataFixtures/UserFixtures.php ; comptes locaux
uniquement, disponibles après chargement des fixtures existantes.

| Rôle | E-mail | Mot de passe | Accueil |
| --- | --- | --- | --- |
| Responsable | manager@restaurant.test | Manager123! | /gestion |
| Chef | chef@restaurant.test | Chef123! | /cuisine |
| Serveuse | waiter@restaurant.test | Waiter123! | /salle |

Utiliser trois profils de navigateur ou trois sessions privées distinctes.
Ces identifiants ne sont jamais affichés dans l'interface de connexion.

## Routes et écrans

Les pages de listes sont en GET. Les pages de formulaire acceptent GET/POST.
Toute mutation utilise POST et un jeton CSRF ; les succès redirigent en 303.
La déconnexion reste le POST protégé du firewall existant.

| Écran / action | Route | Accès |
| --- | --- | --- |
| Accueil selon rôle | / | Authentifié |
| Connexion | /auth/login | Public |
| Invitation depuis l'e-mail | /auth/invitations/accept#token=… | Public |
| Vérification privée de l'invitation | POST /auth/invitations/preview | Public + CSRF + limite |
| Déconnexion | POST /auth/logout | Authentifié + CSRF |
| Vue d'ensemble opérationnelle | /gestion | Responsable |
| Carte / recette d'un plat | /carte ; /carte/{id} | Trois rôles ; prix masqué au chef |
| Créer / modifier un plat | /gestion/plats/nouveau ; /gestion/plats/{id} | Responsable |
| Ingrédients | /gestion/ingredients | Responsable |
| Créer brut / préparation | /gestion/ingredients/nouveau/RAW ; /gestion/ingredients/nouveau/PREPARED | Responsable |
| Informations / recette de préparation | /gestion/ingredients/{id} | Responsable |
| Menus | /menus | Trois rôles ; prix masqué au chef |
| Créer / modifier un menu | /gestion/menus/nouveau ; /gestion/menus/{id} | Responsable |
| Cibles, prix et approbations | /gestion/tarification | Responsable |
| Stock / recette / mouvements | /stocks ; /stocks/{id} | Responsable et chef ; coûts masqués au chef |
| Disponibilité pour la saisie de perte | GET /stocks/{id}/disponibilite | Responsable et chef ; aucun coût |
| Aperçu et confirmation de production | /production | Responsable et chef |
| Déclaration et historique des pertes | /pertes | Responsable et chef |
| Fournisseurs | /gestion/fournisseurs ; /gestion/fournisseurs/nouveau ; /gestion/fournisseurs/{id} | Responsable |
| Produits | /gestion/produits ; /gestion/produits/nouveau ; /gestion/produits/{id} | Responsable |
| Achats | /gestion/achats ; /gestion/achats/nouveau ; /gestion/achats/{id} | Responsable |
| Inventaires | /gestion/inventaires ; /gestion/inventaires/{id} | Responsable |
| Équipe, invitations, révocations, désactivations | /gestion/equipe | Responsable |
| Salle / ouverture d'une table | /salle | Responsable et serveur |
| Commandes ouvertes / détail | /commandes ; /commandes/{id} | Responsable et serveur |
| État de la commande | GET /commandes/{id}/fragment | Responsable et serveur |
| Servir un article | POST /commandes/{id}/articles/{item}/servir | Responsable et serveur |
| Annuler un article en attente | POST /commandes/{id}/articles/{item}/annuler | Responsable et serveur |
| Annuler un menu en attente | POST /commandes/{id}/menus/{menu}/annuler | Responsable et serveur |
| Clôture / libération sans facture | POST /commandes/{id}/cloturer ; POST /commandes/{id}/liberer | Responsable et serveur |
| Passe / transitions en cuisine | /cuisine | Responsable et chef |
| Tickets actualisés | GET /cuisine/fragment | Responsable et chef ; aucun prix |
| Décision d'annulation | /cuisine/annuler/article/{id} ; /cuisine/annuler/menu/{id} | Responsable et chef |
| Historique / addition imprimable | /factures ; /factures/{id} | Responsable et serveur ; calcul financier réservé au responsable |

Les routes JSON des Plans 03–04 d'identité restent compatibles : envoyer
Accept: application/json, ou omettre Accept, pour conserver les réponses JSON
existantes de connexion et d'acceptation. Le navigateur demande text/html.
Les écrans ne sérialisent jamais les entités User ni les champs de coût interdits.

## Parcours de validation du propriétaire

Noter les références et les quantités avant/après. Les mutations suivantes
modifient réellement la base choisie ; utiliser la base de démonstration.

### 05.1 — Identité, navigation et accès

1. Se connecter avec chaque compte. Vérifier les trois accueils, le nom, le rôle,
   les liens actifs et la déconnexion depuis le menu de compte.
2. Essayer un mot de passe erroné et une adresse inexistante : même message
   générique, aucun mot de passe réaffiché. Vérifier le bouton afficher/masquer.
3. Anonyme, ouvrir /salle : redirection vers la connexion. Chef ou serveur,
   ouvrir /gestion/equipe et /gestion/tarification : refus 403.
4. Serveur, essayer /cuisine, /production, /pertes et /stocks : refus. Chef,
   essayer /salle, /commandes et /factures : refus.
5. Essayer un POST sans CSRF ou avec un choix de rôle falsifié : aucune mutation.
   Les formulaires Symfony affichent une erreur de validation avec statut 422 ;
   les contrats JSON conservent leurs statuts propres.

### 05.2 — Catalogue et tarification

1. Responsable : créer un ingrédient brut, puis une préparation avec instructions,
   rendement standard et composants en unités de base. Vérifier qu'aucun champ
   de stock physique/réservé n'est modifiable.
2. Modifier le nom/seuil/activation séparément de la recette. Essayer doublon,
   quantité négative, zéro de recette, auto-référence et cycle indirect :
   erreurs françaises, aucune recette invalide persistée.
3. Créer un plat avec recette et prix. Modifier description/catégorie,
   composition et activation dans leurs formulaires respectifs. Une catégorie
   utilisée par un menu ne peut pas être changée avant son retrait du menu.
4. Vérifier la distinction entre activation manuelle et disponibilité calculée.
   Une entrée en stock ne réactive pas un plat archivé.
5. Créer un menu avec plusieurs choix par catégorie. Tenter son activation sans
   dessert : erreur. Compléter une entrée, un plat et un dessert, puis activer.
6. Tarification : enregistrer une marge cible, changer explicitement le mode,
   approuver une suggestion. Essayer une marge de 100 %. Appliquer un prix
   manuel : il reste manuel après achat/production. Une valorisation jamais
   établie s'affiche « Inconnu », sans suggestion automatique fictive.
7. Vérifier les recherches, filtres, pagination et recettes consultables par le
   chef. Aucune marge/coût ne doit apparaître dans le HTML du serveur ou du chef.

### 05.3 — Achats et inventaire

1. Créer un fournisseur et un produit lié à un ingrédient RAW, avec quantité
   par colis. Laisser le code-barres vide. Les allergènes restent inconnus.
2. Créer un achat avec plusieurs produits. Tenter un doublon. Corriger,
   enregistrer le brouillon, puis confirmer la commande. Aucun stock ne change.
3. Noter le stock, réceptionner après confirmation, puis vérifier les quantités,
   la valorisation autorisée au responsable et les mouvements. Un second POST
   de réception doit être refusé sans seconde entrée en stock.
4. Vérifier qu'un achat réceptionné n'est plus éditable. Une annulation avant
   réception n'entraîne aucun mouvement.
5. Démarrer un inventaire sur quelques ingrédients. Enregistrer chaque comptage.
   Laisser un champ vide : validation refusée. Saisir 0 pour une absence réelle.
6. Vérifier attendu/compté/écart. Valider et constater les ajustements réels,
   l'absence de mouvement pour écart nul et la lecture seule après validation.
7. Pendant un autre comptage, enregistrer un mouvement : validation refusée,
   actualiser l'instantané (confirmation effaçant les comptages), puis recompter.
   Un compte inférieur au réservé exige d'abord la résolution des commandes.

### 05.4 — Production et pertes

1. Chef : choisir une préparation, saisir le rendement prévu dans son unité,
   demander l'aperçu. Vérifier les composants directs, leur disponibilité et la
   recette. Le stock ne doit pas changer pendant l'aperçu.
2. Saisir le rendement réellement produit, confirmer le lot physique terminé.
   Vérifier baisse des composants, hausse de la préparation, date/auteur et
   historique. Le chef ne voit aucun coût.
3. Essayer une quantité supérieure au stock des composants : refus et message,
   aucun lot partiellement enregistré. Actualiser après réapprovisionnement.
4. Déclarer une perte de **200 ml d'une sauce préparée** avec motif. Vérifier
   baisse de sauce seulement, sans nouvelle consommation des composants bruts.
5. Essayer zéro, quantité négative, unité incompatible, motif vide et perte
   dépassant le disponible. Le serveur refuse ; les réservations restent intactes.

### 05.5 — Salle et cuisine

1. Serveur : ouvrir une table libre. Depuis une deuxième session, reprendre cette
   même table ; ne pas créer un second ordre ouvert.
2. Ajouter un plat, quantité et note. Après acceptation seulement, vérifier
   l'article En attente, le prix enregistré et les réservations. Chaque ajout
   crée un article confirmé distinct, sans étape de panier supplémentaire.
3. Ajouter un menu en choisissant exactement une entrée, un plat et un dessert.
   Vérifier un prix de menu unique et trois éléments inclus.
4. Chef : le passe reçoit les tickets en huit secondes environ. Commencer,
   puis marquer prêt. Le serveur voit la nouvelle disponibilité pour le service.
5. Serveur : marquer les éléments prêts comme servis. Vérifier consommation
   physique et libération des réservations une seule fois, même après double clic.
6. Annuler un article encore en attente : libération sans perte. Pour un article
   commencé/prêt, utiliser le chef/responsable, préciser l'utilisation des
   ingrédients et un motif ; une utilisation crée une perte complète.
7. Annuler un menu encore en attente en groupe. Après un premier élément servi,
   vérifier que le menu doit être terminé et ne propose pas de remboursement.
8. Essayer le dernier stock disponible depuis deux sessions. Une seule
   réservation compatible doit réussir ; l'autre reçoit un conflit lisible.
9. Masquer l'onglet puis le rouvrir, couper/rétablir le réseau, saisir des notes
   pendant l'attente. Vérifier absence de requêtes simultanées, aucune perte de
   saisie/focus, message de synchronisation et lien Actualiser. Une session
   expirée ne doit pas injecter une page de connexion dans le passe.

### 05.6 — Addition et équipe

1. Servir ou annuler tous les articles, puis clôturer une commande facturable.
   Une commande vide/entièrement annulée se libère sans facture.
2. Ouvrir l'addition depuis /factures et imprimer. Navigation, boutons et
   informations financières du responsable sont absents du papier.
3. Vérifier que le menu est facturé une fois, ses trois choix étant inclus.
   Les prix des commandes existantes restent indépendants des modifications
   ultérieures de carte. Une addition clôturée est définitive.
4. Comparer le HTML de la facture dans la session serveur et responsable :
   seuls les responsables reçoivent le coût et la marge brute.
5. Responsable : inviter une adresse de chef/serveur, ouvrir Mailpit sur son
   port 8025 publié, puis suivre le lien reçu dans un navigateur anonyme.
6. Vérifier e-mail/rôle non modifiables, prénom/nom, mot de passe de 12–128
   caractères et confirmation. L'activation ne connecte pas automatiquement.
7. Le fragment token doit disparaître immédiatement de la barre d'adresse.
   Aucun jeton brut n'apparaît dans la liste d'équipe ou dans une URL de requête.
8. Essayer invitation déjà acceptée, révoquée, expirée et invalide : indication
   générique et contact du responsable. Renvoyer une invitation via la même
   adresse : seul le lien récent reste valable.
9. Arrêter temporairement SMTP pour simuler une livraison échouée : erreur
   honnête, invitation conservée, renvoi/révocation possibles après rétablissement.
10. Désactiver un employé ; sa session perd l'accès. Essayer de désactiver le
    dernier responsable : refus. Aucun changement arbitraire de rôle ni
    suppression d'employé n'est proposé.

### 05.7 — Erreurs, responsive et accessibilité

1. Vérifier téléphone 320/390 px, tablette 768/1024 px, bureau 1440 px et zoom
   200 %. Aucun défilement horizontal de page ; les tableaux ont leur propre
   zone de défilement. Tester le clavier dans ces zones.
2. Tester lien d'évitement, Tab/Shift+Tab, focus visible, menu de compte,
   tiroir mobile avec Échap et retour du focus, dialogues avec Annuler par
   défaut. Les libellés et erreurs doivent être lisibles sans se fier à la couleur.
3. Activer la préférence système de réduction des animations. Vérifier absence
   de mouvements non essentiels et d'attente artificielle.
4. Corriger un formulaire invalide : résumé d'erreurs focalisable, erreurs sous
   les champs, saisies non sensibles conservées, bouton utilisable après réponse.
5. Sur une instance locale avec APP_ENV=prod, APP_DEBUG=0 et cache reconstruit,
   ouvrir une URL inexistante : page Maison et **HTTP 404**. Tester le 403 en
   session autorisée à se connecter mais interdite sur la page demandée.
6. Les templates 500/429/503 sont rendus par le framework lors d'une vraie erreur
   applicative. Aucun endpoint public provoquant volontairement une 500 n'a été
   ajouté. Vérifier Retry-After sur les réponses limitées. Les erreurs d'un proxy
   ou de PHP avant le démarrage de Symfony échappent aux templates Twig.

## Vérifications effectuées pendant l'implémentation

| Vérification | État |
| --- | --- |
| Syntaxe PHP des sources, Twig, YAML | Exécutée, corrections appliquées |
| Conteneur Symfony dev et prod, cache prod sans debug | Exécutés |
| Syntaxe JavaScript via node --check | Exécutée |
| Compilation AssetMapper de production | Exécutée, 31 assets locaux |
| Rendu des quatre types de formulaires sans données métier | Inspecté en diagnostic, sans fichier de test |
| Connexion HTML / invitation HTML | HTTP 200 vérifiés sans accès aux données |
| Contrat GET de connexion JSON | Réponse JSON avec CSRF vérifiée |
| Connexion mal formée sans mot de passe | HTTP 400 vérifié |
| Salle / disponibilité de stock anonymes | Redirection vers connexion vérifiée |
| 404 réel en prod, templates 403/404/429/500/503 | 404 HTTP vérifié ; templates rendus hors requête métier |
| Captures auth desktop 1440 px et compact 500 px | Inspection visuelle locale, limitée aux pages publiques ; 320/390 px restent à vérifier dans un vrai viewport mobile |
| Contrôleur d'invitation sous CSP de production | Exécuté sans token : message sûr affiché, modules exclusivement locaux |
| Connexion réelle des trois rôles et parcours persistés | **Non exécutés, laissés au propriétaire à sa demande** |
| Invitations via SMTP, acceptation réelle, impression papier, réseau interrompu, lecteur d'écran | **Non vérifiés** |
| Nouvelles suites ou nouveaux fichiers de tests automatisés | **Aucun** |
| Suite automatisée existante | **Non relancée** ; tests existants conservés |
| Migration / chargement de fixtures / modification de modèle | **Aucun pendant ce plan** |

Commandes de vérification non destructive utilisées :

~~~powershell
Get-ChildItem src -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName }
php -d extension=pdo_pgsql bin/console lint:twig templates
php -d extension=pdo_pgsql bin/console lint:yaml config --parse-tags
php -d extension=pdo_pgsql bin/console lint:container
php -d extension=pdo_pgsql bin/console lint:container --env=prod --no-debug
php -d extension=pdo_pgsql bin/console debug:router --show-controllers
Get-ChildItem assets -Recurse -Filter *.js |
    Where-Object { $_.FullName -notmatch '[\\/]vendor[\\/]' } |
    ForEach-Object { node --check $_.FullName }
git diff --check
~~~

Les commandes de compilation/cache figurent dans la section de lancement.
La validation du schéma et les parcours connectés restent à exécuter après
l'initialisation de la base par le propriétaire.

Les premiers diagnostics ont révélé un import de macro Twig à rendre explicite
dans les templates enfants, un dimensionnement intrinsèque du panneau auth,
un ancien cache prod et un import CSS de module bloqué par la CSP. La CSS est
désormais liée directement dans le document, sans module data: ni assouplissement
de script-src. Ces points ont été corrigés/reconstruits avant les vérifications
finales. Le navigateur local de capture impose une largeur minimale de rendu ;
les petits viewports mobiles et les interactions clavier restent à valider.

## Limites du backend conservées

- **Conflit de prix périmé :** OrderService prend les identifiants, quantités et
  sélections, sans prix attendu/version. Il fixe atomiquement le prix courant ;
  l'écran affiche immédiatement le prix réellement accepté. Le rejet atomique
  d'un prix ayant changé depuis l'affichage n'est pas une capacité exposée.
  Proposition de correction ultérieure : argument optionnel de prix attendu,
  comparé dans les verrous existants du service. Aucun contrôle concurrent
  parallèle en contrôleur/JavaScript ni changement de modèle n'a été inventé.
- La production ne possède pas de clé d'idempotence de soumission. Le bouton
  est protégé contre les doubles clics ; deux nouvelles confirmations physiques
  distinctes restent deux lots. Ne pas rejouer manuellement un formulaire.
- L'aperçu de production ne réserve pas de stock. La confirmation revalide.
- Un inventaire touché par un mouvement, même dans la même seconde, exige un
  instantané neuf et un recomptage complet.
- Pas de réception partielle, retour/remboursement, modification de quantité
  confirmée, annulation indépendante d'un enfant de menu ou remboursement
  partiel après premier service. Les interfaces exposent les règles existantes.
- Pas de désactivation de produit dans le modèle, de gestion arbitraire des
  rôles, de création/renumérotation des tables via un nouveau service, ni de
  récupération de mot de passe non prise en charge.
- Les prix manuels et approuvés ne changent jamais à la lecture d'une page.
  Les estimations utilisent les calculateurs exacts existants ; aucun flottant
  n'est introduit pour les quantités et montants.

Le Plan 05 s'arrête ici. La validation manuelle appartient au propriétaire.
Aucun reporting avancé, export/PDF, intégration Open Food Facts, paiement,
infrastructure temps réel ou phase suivante n'est commencé.
