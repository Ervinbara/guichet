# Test de concurrence : peut-on survendre ?

Commande : `bin/console app:stress:flash-sale`

Le test lance **N processus PHP indépendants**, comme N requêtes traitées en parallèle par N workers PHP-FPM ou FrankenPHP. Ils démarrent au même instant et achètent chacun de 1 à 4 places dans une même catégorie. Ensuite, la commande compare l'état de la base au quota :

- **places survendues** = places réellement vendues (lignes de commande) − quota ;
- **écart de compteur** = compteur de stock − places réellement vendues.

Deux stratégies sont comparées :

- `atomic` : le vrai code de l'application ([`StockReservation`](../../src/Ticketing/StockReservation.php), un `UPDATE … WHERE reserved + n <= quota`) ;
- `naive` : ce qu'on écrit sans y penser, c'est-à-dire lire le stock, vérifier en PHP puis écrire le nouveau total (l'équivalent d'un setter Doctrine suivi d'un `flush()`).

## Résultats

Conditions : 20 processus × 40 tentatives (demande ≈ 2 000 places pour **500** disponibles), poste de développement Windows 11, PHP 8.3, MySQL 8.0.30, 2026-12-09.

| Stratégie | Latence simulée* | Commandes acceptées | Places vendues | Compteur en base | **Survente** | Erreurs | Débit |
|---|---|---|---|---|---|---|---|
| naive | 2 ms | 800 | 1 962 / 500 | 97 | **1 462** | 0 | ~1 200 tentatives/s |
| naive | 0 | 800 | 2 068 / 500 | 125 | **1 568** | 0 | ~1 550 tentatives/s |
| **atomic** | 2 ms | 197 | **500 / 500** | 500 | **0** | 0 | ~1 000 tentatives/s |
| **atomic** | 0 | 199 | **500 / 500** | 500 | **0** | 0 | ~2 250 tentatives/s |

\* Latence simulée entre la lecture et l'écriture (option `--think-time-us`), pour représenter le temps de traitement applicatif. Elle n'est pas nécessaire pour faire apparaître le problème : sans aucune latence, le code naïf survend tout autant.

## Ce qu'il faut retenir

- **Le code naïf ne se contente pas de survendre un peu.** Les écritures concurrentes s'écrasent (*lost update*), si bien que le compteur ne dépasse jamais le quota : le système croit qu'il reste des places et accepte **toutes** les commandes, jusqu'à 4 fois le stock.
- **La stratégie atomique vend exactement le quota**, avec un compteur exact, sans erreur ni nouvelle tentative.
- **Elle est aussi plus rapide**, parce qu'une fois la catégorie complète, un refus coûte une seule requête qui ne modifie aucune ligne.
- Le même test tourne dans la **CI sur PostgreSQL 16** à chaque push : il échoue à la moindre place survendue.

## SQLite : 0 survente, mais pas de concurrence

Sur SQLite, le résultat reste correct (0 survente, compteur exact), mais la plupart des tentatives échouent en `database is locked`. SQLite verrouille le **fichier entier** à chaque écriture. C'est très bien pour la suite de tests, inadapté à une production avec écritures concurrentes, d'où PostgreSQL ([ADR 0001](../adr/0001-symfony-lts-et-postgresql.md)).

## Limites de ce test

- Il mesure la **cohérence**, pas la capacité maximale. Le débit dépend de la machine et n'est pas comparable à une production.
- Les processus parlent directement à la base, sans passer par HTTP. Le test de charge HTTP (k6, FrankenPHP, file d'attente virtuelle) est l'objet de l'étape 3.
- Toutes les requêtes visent **une seule ligne** (une seule catégorie) : c'est le pire cas de contention, volontairement.

## Reproduire

```bash
# MySQL ou PostgreSQL : DATABASE_URL pointant vers une base dédiée
bin/console doctrine:schema:create
bin/console app:stress:flash-sale --workers=20 --attempts=40 --quota=500
bin/console app:stress:flash-sale --workers=20 --attempts=40 --quota=500 --strategy=naive
```
