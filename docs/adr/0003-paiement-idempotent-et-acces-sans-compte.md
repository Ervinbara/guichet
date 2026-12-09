# ADR 0003 · Paiement confirmé par webhook idempotent, accès à la commande sans compte

- Statut : accepté
- Date : 2026-12-09

## Contexte

Un paiement en ligne passe par un prestataire (Stripe). Après paiement, le navigateur est redirigé vers le site, mais cette redirection peut ne jamais arriver (onglet fermé, réseau coupé). À l'inverse, Stripe peut envoyer **plusieurs fois** la même notification, éventuellement en parallèle.

Pendant une vente flash, imposer la création d'un compte fait perdre des acheteurs.

## Décision

1. **Le webhook est la seule source de vérité** du paiement. La page de retour se contente d'afficher l'état de la commande.
2. **Idempotence** à trois niveaux :
   - `Order::markPaid()` ne fait rien si la commande est déjà payée ;
   - `PaymentConfirmation` verrouille la ligne de la commande (`SELECT … FOR UPDATE`) puis la relit : deux webhooks simultanés ne peuvent pas émettre deux fois les billets ;
   - la création de session Stripe utilise une clé d'idempotence (`checkout-<référence>`).
3. **Interface `PaymentGateway`** : le domaine ne dépend pas de Stripe. Une implémentation simulée (`PAYMENT_GATEWAY=fake`) fait tourner la démo et les tests sans compte Stripe.
4. **Pas de compte client** : la commande est accessible par un jeton aléatoire de 256 bits dans l'URL, avec `Referrer-Policy: no-referrer` et `Cache-Control: private` pour éviter les fuites.
5. **QR codes signés (HMAC-SHA256)** : un billet fabriqué à la main est rejeté au contrôle, même hors ligne.

## Conséquences

- Les places sont bloquées 30 minutes, durée minimale d'une session Stripe Checkout. Les places des commandes non payées seront libérées par une tâche planifiée (étape 2).
- Un webhook pour une commande inconnue renvoie 2xx et est journalisé : le renvoyer ne servirait à rien.
