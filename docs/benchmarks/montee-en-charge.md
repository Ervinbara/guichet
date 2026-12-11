# Montée en charge : mesures k6

Tout se relance avec `benchmarks/run.sh`. L'image testée est celle de production.

**Conditions** (2026-12-11) : un poste Windows 11, Docker dans WSL 2. Application limitée à **4 cœurs** et 16 threads PHP, PostgreSQL 16 (données en mémoire) à 4 cœurs, Redis 7 à 1 cœur, k6 sur la même machine.

## 1. Consultation du catalogue

100 visiteurs constants, sans pause, sur l'accueil et la page d'un événement. Médiane de 3 passages de 20 secondes.

| Configuration | Requêtes/s | Médiane | p95 |
|---|---|---|---|
| Mode classique, sans cache (étape 2) | 282 | 364 ms | 469 ms |
| Mode worker, sans cache | 3 344 | 26 ms | 79 ms |
| Mode classique + cache HTTP | 7 339 | 14 ms | 22 ms |
| **Mode worker + cache HTTP** | **11 045** | **9 ms** | **17 ms** |

Soit **39 fois plus** de requêtes par seconde sur le même matériel, sans erreur.

Le premier écart est grand parce qu'en mode classique chaque requête redémarre Symfony **et** ouvre une connexion PostgreSQL (OPcache était bien actif). Un PgBouncer réduirait une partie de cet écart.

## 2. Ouverture d'une vente flash

Chaque visiteur suit tout le parcours : page de l'événement, file, formulaire, paiement simulé. Ils arrivent tous en 10 secondes.

| Visiteurs / places | Salle d'attente | Passer commande : médiane | p95 | p99 | Durée totale | Erreurs | Survente |
|---|---|---|---|---|---|---|---|
| 5 000 / 2 000 | sans | 1 100 ms | 1 519 ms | 1 651 ms | 17 s | 0 | **0** |
| 5 000 / 2 000 | **avec** | **4 ms** | **6 ms** | **16 ms** | 35 s | 0 | **0** |
| 15 000 / 5 000 | sans | 5 331 ms | 8 508 ms | 8 907 ms | 40 s | 0 | **0** |
| 15 000 / 5 000 | **avec** | **4 ms** | 1 110 ms | 3 295 ms | 81 s | 0 | **0** |

Dans les quatre cas, la base concorde exactement : places vendues = compteur = places payées = billets émis = quota.

## Ce qu'il faut retenir

- **La salle d'attente ne fait pas aller plus vite, elle protège ceux qui achètent.** La vente dure environ deux fois plus longtemps, mais un acheteur admis obtient une réponse immédiate au lieu d'attendre plusieurs secondes sans savoir si sa commande passe.
- **Elle a une limite** : à 15 000 arrivées en 10 secondes, l'entrée dans la file sature à elle seule les 4 cœurs, d'où un p95 de 1,1 s. L'étape suivante serait d'ajouter des serveurs d'application (ils n'ont plus d'état) ou de servir la page d'attente depuis un CDN.

## Limites de ces mesures

- Une seule machine fait tourner k6 et l'application : ce sont des **comparaisons**, pas une capacité de production.
- Un seul passage par ligne pour la vente flash.
- 15 000 visiteurs, pas 50 000 : l'objectif affiché du projet n'est pas encore démontré et demanderait plusieurs machines.
- PostgreSQL écrit en mémoire : un vrai disque ralentirait les commandes.
- Le paiement est simulé ; Stripe ajouterait sa propre latence.
