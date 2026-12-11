# Guichet · billetterie conçue pour les ventes flash

> Scénario visé : 50 000 personnes se connectent à 10 h pile pour 5 000 places. Aucune survente, aucun paiement perdu, aucun billet émis en double.
>
> Mesuré à ce jour : **15 000 visiteurs en 10 secondes** sur 4 cœurs, 0 erreur, 0 survente.

Guichet est un projet de démonstration en **Symfony 7.4 LTS**. Il traite les problèmes que rencontrent les plateformes e-commerce, de réservation ou de billetterie : **concurrence sur un stock limité, pics de trafic, paiements fiables, traitements asynchrones**.

![CI](https://github.com/Ervinbara/guichet/actions/workflows/ci.yml/badge.svg)

## Ce que montre le projet

| Problème métier | Solution mise en œuvre | Où regarder |
|---|---|---|
| Ne jamais vendre plus de places qu'il n'en existe | `UPDATE` conditionnel atomique + contrainte `CHECK` en base | [`StockReservation`](src/Ticketing/StockReservation.php), [ADR 0002](docs/adr/0002-reservation-atomique-du-stock.md) |
| Un panier partiellement indisponible ne bloque aucune place | Réservation de tout le panier dans une transaction | [`Checkout`](src/Ticketing/Checkout.php) |
| La foule ralentit ceux qui achètent | Salle d'attente virtuelle dans Redis (script Lua atomique) | [`WaitingRoom`](src/WaitingRoom/WaitingRoom.php), [ADR 0005](docs/adr/0005-montee-en-charge.md) |
| Des milliers de visites par seconde sur la même page | Cache HTTP partagé de 2 s, FrankenPHP en mode worker | [`EventController`](src/Controller/EventController.php) |
| Robots | Limitation de débit par adresse, non contournable par en-tête | [`rate_limiter.yaml`](config/packages/rate_limiter.yaml) |
| Webhook de paiement reçu deux fois, ou en parallèle | Verrou de ligne + transition idempotente | [`PaymentConfirmation`](src/Ticketing/PaymentConfirmation.php), [ADR 0003](docs/adr/0003-paiement-idempotent-et-acces-sans-compte.md) |
| Changer de prestataire de paiement sans toucher au métier | Interface `PaymentGateway` (Stripe Checkout, paiement simulé) | [`src/Payment`](src/Payment) |
| Faux billets | QR code signé en HMAC-SHA256, vérifiable hors ligne | [`TicketSigner`](src/Ticketing/TicketSigner.php) |
| Les places des acheteurs qui abandonnent reviennent en vente | Expiration par Symfony Scheduler, verrouillée, par lots | [`ReservationExpirer`](src/Ticketing/ReservationExpirer.php), [ADR 0004](docs/adr/0004-expiration-des-reservations.md) |
| Paiement reçu après l'expiration | Re-réservation sous point de sauvegarde, sinon remboursement automatique en arrière-plan | [`PaymentConfirmation`](src/Ticketing/PaymentConfirmation.php), [`RefundOrderHandler`](src/MessageHandler/RefundOrderHandler.php) |
| Billets payés mais e-mail jamais parti (serveur tombé entre les deux) | Messenger avec la file dans PostgreSQL : billets et e-mail enregistrés dans la même transaction (outbox) | [`NotifyCustomerHandler`](src/MessageHandler/NotifyCustomerHandler.php), [ADR 0006](docs/adr/0006-asynchrone-et-temps-reel.md) |
| Places restantes affichées en direct sans écrouler le serveur | Mercure intégré à FrankenPHP, mises à jour fusionnées : 2 diffusions par seconde au plus, quel que soit le nombre d'achats | [`StockReservation`](src/Ticketing/StockReservation.php), [`PublishAvailabilityHandler`](src/MessageHandler/PublishAvailabilityHandler.php) |
| Plusieurs organisateurs sur la même plateforme | Chaque événement a son propriétaire, vérifié à chaque action par un voter (changer l'id dans l'URL donne une 403) | [`EventVoter`](src/Security/EventVoter.php) |
| Ajouter ou retirer des places pendant la vente | Quota modifié par un `UPDATE` conditionnel : jamais sous les places déjà prises | [`CategoryQuota`](src/Backoffice/CategoryQuota.php) |
| Un billet partagé par capture d'écran | Contrôle à l'entrée : signature vérifiée, puis billet marqué utilisé par un `UPDATE … WHERE scanned_at IS NULL` (un seul passage, même à deux portes en même temps) | [`TicketCheck`](src/Backoffice/TicketCheck.php) |
| Partenaires et applis mobiles | API publique en lecture seule (API Platform, OpenAPI), ressource dédiée plutôt que l'entité, 2 s de cache partagé | [`EventResource`](src/ApiResource/EventResource.php), `/api/docs` |
| Comprendre une lenteur en production | Traces OpenTelemetry : requête HTTP, requêtes SQL et travaux du worker dans la même trace | [`src/Observability`](src/Observability), [ADR 0007](docs/adr/0007-back-office-api-et-observabilite.md) |
| Un changement de tarif ne modifie pas une commande passée | Prix figé sur la ligne de commande | [`OrderLine`](src/Entity/OrderLine.php) |

## La preuve : 0 survente sous concurrence

20 processus PHP achètent en même temps 500 places (demande ≈ 2 000) :

| | Places vendues | Survente |
|---|---|---|
| Code « lire puis écrire » | 2 068 / 500 | **1 568** |
| **Guichet** (`UPDATE` atomique) | **500 / 500** | **0** |

Méthode, résultats et limites : [docs/benchmarks/concurrence-vente-flash.md](docs/benchmarks/concurrence-vente-flash.md). Le test tourne dans la CI sur PostgreSQL à chaque push.

## La preuve : montée en charge

Mesuré avec k6 sur l'image de production limitée à 4 cœurs :

| Consultation du catalogue | Requêtes/s | p95 |
|---|---|---|
| Avant (PHP classique, sans cache) | 282 | 469 ms |
| **Après (FrankenPHP worker + cache HTTP)** | **11 045** | **17 ms** |

| 5 000 visiteurs en 10 s pour 2 000 places | Passer commande (p95) |
|---|---|
| Sans salle d'attente | 1 519 ms |
| **Avec salle d'attente** | **6 ms** |

Méthode, essai à 15 000 visiteurs et limites : [docs/benchmarks/montee-en-charge.md](docs/benchmarks/montee-en-charge.md).

## Qualité

- **PHPStan niveau max**, sans baseline.
- **Tests** unitaires, d'intégration (stock, transactions, idempotence) et fonctionnels (parcours d'achat complet jusqu'au PDF).
- **CI GitHub Actions** : analyse statique, tests sur SQLite **et** PostgreSQL, test de concurrence multi-processus, vente flash k6 sur l'image de production, migrations appliquées puis annulées sur un vrai PostgreSQL.
- **ADR** : chaque choix structurant est documenté dans [`docs/adr`](docs/adr).

## Démarrer

Seul Docker est nécessaire.

```bash
docker compose up -d --build --wait
docker compose exec app bin/console doctrine:fixtures:load -n
```

L'application est sur <http://localhost:8080>, l'espace organisateur sur <http://localhost:8080/organisateur> (comptes de démonstration affichés sur la page de connexion, mot de passe `guichet-demo`), l'API sur <http://localhost:8080/api/docs>, les traces sur <http://localhost:16686> (Jaeger), les e-mails envoyés (billets, remboursements) sur <http://localhost:8025>. Pour voir les places changer en direct, ouvrir une page d'événement dans deux onglets et réserver dans l'un. Pour voir la file d'attente, n'ouvrir qu'un créneau (`WAITING_ROOM_CAPACITY=1 docker compose up -d --wait`) et réserver « Nuit Électro » depuis deux navigateurs.

Par défaut le paiement est **simulé** (`PAYMENT_GATEWAY=fake`). Pour Stripe en mode test, dans un fichier `.env.local`, puis `docker compose --env-file .env.local up -d` :

```dotenv
PAYMENT_GATEWAY=stripe
STRIPE_SECRET_KEY=sk_test_...
STRIPE_WEBHOOK_SECRET=whsec_...   # donné par : stripe listen --forward-to localhost:8080/webhooks/stripe
```

## Vérifier

```bash
docker compose exec app sh -c 'bin/console doctrine:database:create --env=test --if-not-exists && bin/phpunit'
docker compose exec app vendor/bin/phpstan analyse
benchmarks/run.sh        # mesures k6, environ 5 minutes
```

## Feuille de route

- [x] **1. Socle** : catalogue, panier, réservation atomique, paiement Stripe et simulé, billets PDF avec QR code signé
- [x] **2. Concurrence** : expiration des réservations (Scheduler), paiements tardifs, test multi-processus prouvant l'absence de survente
- [x] **3. Montée en charge** : salle d'attente virtuelle, cache HTTP, RateLimiter, FrankenPHP en mode worker, benchmarks k6
- [x] **4. Asynchrone et temps réel** : e-mails et billets PDF en arrière-plan (Messenger, outbox PostgreSQL), remboursements automatiques, places restantes en direct (Mercure)
- [x] **5. Professionnalisation** : back-office multi-organisateurs, contrôle des billets à l'entrée, API publique (API Platform), traces OpenTelemetry

## Architecture

```
src/
├── Entity/        Modèle métier (Event, TicketCategory, Order, OrderLine, Ticket)
├── Ticketing/     Cas d'usage : Checkout, StockReservation, PaymentConfirmation, émission et rendu des billets
├── WaitingRoom/   Salle d'attente virtuelle (Redis)
├── Payment/       Port PaymentGateway et ses adaptateurs (Stripe, simulé) : paiement et remboursement
├── Message/       Travaux confiés à la file : e-mail, remboursement, diffusion des places
├── MessageHandler/ Leur exécution par le worker (docker compose : service worker)
├── Backoffice/    Espace organisateur : chiffres de vente, quotas, contrôle des billets
├── ApiResource/   API publique (API Platform) et son fournisseur de données (State/)
├── Observability/ Traces OpenTelemetry : HTTP, SQL (middleware DBAL), Messenger
├── Security/      Droits des organisateurs sur leurs événements
├── Controller/    Couche HTTP, sans logique métier
└── Twig/          Formatage (montants, dates), habillage des affiches
```

Les montants sont stockés **en centimes** (entiers) : jamais de flottants pour de l'argent.
