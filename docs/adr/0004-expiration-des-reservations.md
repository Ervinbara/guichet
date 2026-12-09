# ADR 0004 · Expiration des réservations et paiements tardifs

- Statut : accepté
- Date : 2026-12-09

## Contexte

Une commande bloque des places pendant 30 minutes, le temps du paiement. Pendant une vente flash, une part importante des acheteurs abandonne : si leurs places ne reviennent pas en vente, l'événement affiche « complet » alors qu'il reste des places, et l'organisateur perd du chiffre d'affaires.

Le cas difficile est la course entre l'expiration et un paiement qui arrive à la dernière seconde, ou un webhook retardé.

## Décision

1. **Tâche planifiée Symfony Scheduler**, toutes les minutes (`messenger:consume scheduler_default`) :
   - `stateful` : après un redémarrage, l'exécution manquée est rattrapée une fois ;
   - `lock` : plusieurs workers peuvent tourner pour la haute disponibilité sans exécution en double.
   La même logique est exposée en commande (`app:reservations:expire`) pour un cron ou une intervention manuelle.
2. **Traitement par lots** (200 commandes, 50 lots maximum par exécution) via l'index `(status, expires_at)`. Chaque commande a sa propre transaction courte, et l'EntityManager est vidé entre deux lots pour garder une mémoire constante.
3. **Verrou de ligne partagé avec le paiement** : l'expiration et la confirmation de paiement verrouillent toutes les deux la commande (`SELECT … FOR UPDATE`) puis la relisent. Elles ne peuvent pas s'entrelacer.
4. **Paiement arrivé après l'expiration** : l'argent est encaissé, donc on tente de reprendre les places.
   - Si elles sont encore libres, la commande est rétablie puis payée, et les billets sont émis.
   - Si elles ont été revendues, la commande passe en `refund_required` (log `critical`). **Jamais de survente, jamais d'argent encaissé sans suite.**
   Les re-réservations d'une commande se font sous un point de sauvegarde (`SAVEPOINT`) : un échec partiel ne bloque aucune place.
5. Le webhook Stripe `checkout.session.expired` libère les places immédiatement, sans attendre la tâche planifiée.

## Conséquences

- Le remboursement des commandes `refund_required` est pour l'instant manuel. Il sera automatisé à l'étape 4 (Messenger, appel à l'API de remboursement avec clé d'idempotence).
- Le délai de paiement est le même côté Stripe (`expires_at` de la session Checkout) et côté application, ce qui rend le cas du paiement tardif rare. Il reste néanmoins géré.
