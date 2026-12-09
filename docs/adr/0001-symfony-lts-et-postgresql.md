# ADR 0001 · Symfony 7.4 LTS et PostgreSQL

- Statut : accepté
- Date : 2026-12-09

## Contexte

Une billetterie est un produit qui vit longtemps et qui doit tenir des pics de charge. On veut une base stable, maintenue plusieurs années, et une base de données solide sur les transactions concurrentes.

## Décision

- **Symfony 7.4 LTS** plutôt que la dernière version mineure : correctifs de sécurité garantis jusqu'en 2029, ce que choisirait une équipe produit. La migration vers la LTS suivante sera un chantier planifié.
- **PHP 8.3** minimum (constantes de classe typées, classes `readonly`).
- **PostgreSQL 16** en production : niveau d'isolation fiable, `CHECK` constraints, `SELECT … FOR UPDATE SKIP LOCKED` (utile plus tard pour traiter les expirations en parallèle).
- **SQLite** pour les tests : suite rapide sans service externe. La CI rejoue toute la suite sur PostgreSQL pour ne pas tester un autre moteur que celui de production.

## Conséquences

- Les migrations sont écrites pour PostgreSQL uniquement (garde-fou `abortIf`).
- Le code n'utilise que du SQL portable (`UPDATE … WHERE`), pour que les tests SQLite restent représentatifs.
