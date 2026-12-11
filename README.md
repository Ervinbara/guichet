# Guichet · billetterie conçue pour les ventes flash

> 50 000 personnes se connectent à 10 h pile pour 5 000 places. Aucune survente, aucun paiement perdu, aucun billet émis en double.

Guichet est un projet de démonstration en **Symfony 7.4 LTS**. Il traite les problèmes que rencontrent les plateformes e-commerce, de réservation ou de billetterie : **concurrence sur un stock limité, pics de trafic, paiements fiables, traitements asynchrones**.

![CI](https://github.com/Ervinbara/guichet/actions/workflows/ci.yml/badge.svg)

## Ce que montre le projet

| Problème métier | Solution mise en œuvre | Où regarder |
|---|---|---|
| Ne jamais vendre plus de places qu'il n'en existe | `UPDATE` conditionnel atomique + contrainte `CHECK` en base | [`StockReservation`](src/Ticketing/StockReservation.php), [ADR 0002](docs/adr/0002-reservation-atomique-du-stock.md) |
| Un panier partiellement indisponible ne bloque aucune place | Réservation de tout le panier dans une transaction | [`Checkout`](src/Ticketing/Checkout.php) |
| Webhook de paiement reçu deux fois, ou en parallèle | Verrou de ligne + transition idempotente | [`PaymentConfirmation`](src/Ticketing/PaymentConfirmation.php), [ADR 0003](docs/adr/0003-paiement-idempotent-et-acces-sans-compte.md) |
| Changer de prestataire de paiement sans toucher au métier | Interface `PaymentGateway` (Stripe Checkout, paiement simulé) | [`src/Payment`](src/Payment) |
| Faux billets | QR code signé en HMAC-SHA256, vérifiable hors ligne | [`TicketSigner`](src/Ticketing/TicketSigner.php) |
| Les places des acheteurs qui abandonnent reviennent en vente | Expiration par Symfony Scheduler, verrouillée, par lots | [`ReservationExpirer`](src/Ticketing/ReservationExpirer.php), [ADR 0004](docs/adr/0004-expiration-des-reservations.md) |
| Paiement reçu après l'expiration | Re-réservation sous point de sauvegarde, sinon remboursement | [`PaymentConfirmation`](src/Ticketing/PaymentConfirmation.php) |
| Un changement de tarif ne modifie pas une commande passée | Prix figé sur la ligne de commande | [`OrderLine`](src/Entity/OrderLine.php) |

## La preuve : 0 survente sous concurrence

20 processus PHP achètent en même temps 500 places (demande ≈ 2 000) :

| | Places vendues | Survente |
|---|---|---|
| Code « lire puis écrire » | 2 068 / 500 | **1 568** |
| **Guichet** (`UPDATE` atomique) | **500 / 500** | **0** |

Méthode, résultats et limites : [docs/benchmarks/concurrence-vente-flash.md](docs/benchmarks/concurrence-vente-flash.md). Le test tourne dans la CI sur PostgreSQL à chaque push.

## Qualité

- **PHPStan niveau max**, sans baseline.
- **Tests** unitaires, d'intégration (stock, transactions, idempotence) et fonctionnels (parcours d'achat complet jusqu'au PDF).
- **CI GitHub Actions** : analyse statique, tests sur SQLite **et** PostgreSQL, test de concurrence multi-processus, migrations appliquées puis annulées sur un vrai PostgreSQL.
- **ADR** : chaque choix structurant est documenté dans [`docs/adr`](docs/adr).

## Démarrer

Prérequis : PHP 8.3+ (extensions `intl`, `gd`, `pdo_pgsql` ou `pdo_sqlite`), Composer, Docker (pour PostgreSQL).

```bash
composer install
docker compose up -d database
bin/console doctrine:migrations:migrate -n
bin/console doctrine:fixtures:load -n
symfony serve   # ou : php -S 127.0.0.1:8000 -t public public/index.php
bin/console messenger:consume scheduler_default   # tâches planifiées (expiration des réservations)
```

Essai rapide sans Docker, avec SQLite :

```bash
echo 'DATABASE_URL="sqlite:///%kernel.project_dir%/var/data.db"' > .env.local
bin/console doctrine:schema:create
bin/console doctrine:fixtures:load -n
```

Par défaut le paiement est **simulé** (`PAYMENT_GATEWAY=fake`). Pour Stripe en mode test, dans `.env.local` :

```dotenv
PAYMENT_GATEWAY=stripe
STRIPE_SECRET_KEY=sk_test_...
STRIPE_WEBHOOK_SECRET=whsec_...   # donné par : stripe listen --forward-to localhost:8000/webhooks/stripe
```

## Vérifier

```bash
bin/phpunit
bin/console cache:warmup && vendor/bin/phpstan analyse
```

## Feuille de route

- [x] **1. Socle** : catalogue, panier, réservation atomique, paiement Stripe et simulé, billets PDF avec QR code signé
- [x] **2. Concurrence** : expiration des réservations (Scheduler), paiements tardifs, test multi-processus prouvant l'absence de survente
- [ ] **3. Montée en charge** : salle d'attente virtuelle, cache HTTP, RateLimiter, FrankenPHP en mode worker, benchmarks k6
- [ ] **4. Asynchrone et temps réel** : Messenger (e-mails, PDF), Mercure (places restantes en direct)
- [ ] **5. Professionnalisation** : API Platform, back-office multi-organisateurs, contrôle d'accès par scan, observabilité OpenTelemetry

## Architecture

```
src/
├── Entity/        Modèle métier (Event, TicketCategory, Order, OrderLine, Ticket)
├── Ticketing/     Cas d'usage : Checkout, StockReservation, PaymentConfirmation, émission et rendu des billets
├── Payment/       Port PaymentGateway et ses adaptateurs (Stripe, simulé)
├── Controller/    Couche HTTP, sans logique métier
└── Twig/          Formatage des montants
```

Les montants sont stockés **en centimes** (entiers) : jamais de flottants pour de l'argent.
