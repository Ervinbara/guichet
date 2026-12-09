# ADR 0002 · Réservation du stock par UPDATE conditionnel atomique

- Statut : accepté
- Date : 2026-12-09

## Contexte

Lors d'une vente flash, des milliers d'acheteurs visent les mêmes places à la même seconde. L'approche naïve (lire le stock, vérifier en PHP, puis écrire) laisse une fenêtre où deux requêtes lisent « 1 place restante » et vendent toutes les deux : c'est la **survente**.

## Options étudiées

| Option | Pour | Contre |
|---|---|---|
| Lire puis écrire (ORM) | Simple | Survente garantie sous charge |
| Verrou optimiste (`@Version`) | Pas de verrou tenu | Sous forte contention, la plupart des requêtes échouent et doivent réessayer |
| `SELECT … FOR UPDATE` puis `UPDATE` | Correct | Deux allers-retours, verrou de ligne tenu plus longtemps |
| **`UPDATE … SET reserved = reserved + n WHERE id = ? AND reserved + n <= quota`** | Correct, un seul aller-retour, verrou le plus court possible | Contourne l'ORM pour ce compteur |
| Compteur Redis (`DECRBY`) | Très rapide, soulage la base | Deux sources de vérité à réconcilier |

## Décision

`UPDATE` conditionnel : la base vérifie et décrémente en une seule opération atomique. Si aucune ligne n'est modifiée, il n'y a plus assez de places. Une contrainte `CHECK (reserved <= quota)` sert de filet de sécurité en base.

Un panier sur plusieurs catégories est réservé dans **une transaction** : si une catégorie échoue, les réservations déjà faites sont annulées.

## Conséquences

- Le compteur `reserved` n'est jamais modifié via l'ORM (aucun setter), pour éviter qu'un `flush()` écrase une valeur concurrente.
- Le formulaire ne contrôle pas le stock : seule la réservation fait foi, car le stock peut changer entre l'affichage et l'envoi.
- **Mesuré** ([résultats](../benchmarks/concurrence-vente-flash.md)) : 20 processus simultanés, 500 places, 0 survente, alors que la version « lire puis écrire » en survend plus de 1 400.
- **À mesurer à l'étape 3** : avec plusieurs milliers de requêtes par seconde sur la même ligne, la contention peut devenir le goulot d'étranglement. Le passage à un compteur Redis en amont sera décidé sur la base de tests de charge (k6), pas par intuition.
