# 0006 · Traitements en arrière-plan et places en direct

## Contexte

Après un paiement, il faut générer le PDF des billets et l'envoyer par e-mail. Un paiement arrivé après la revente des places doit être remboursé. Ces travaux sont lents (rendu PDF, SMTP, API Stripe) et peuvent échouer temporairement : les faire pendant la requête ferait attendre l'acheteur, ou le webhook de paiement, et perdrait le travail en cas d'erreur.

Par ailleurs, pendant une vente flash, les places restantes affichées vieillissent vite. Les pages publiques sont en cache 2 secondes (ADR 0005) : il faut un moyen de les tenir à jour sans renoncer au cache.

## Décisions

### File de messages dans PostgreSQL, pas Redis ni RabbitMQ, pour les travaux métier

Les messages `NotifyCustomer` et `RefundOrder` passent par le transport Doctrine de Messenger, **sur la même connexion que les commandes**. Ils sont envoyés **dans la transaction** qui change le statut de la commande :

- billets émis et e-mail programmé sont validés ensemble ; si le serveur tombe avant le `COMMIT`, il n'y a ni l'un ni l'autre ;
- impossible d'avoir une commande payée sans e-mail programmé, ou un e-mail pour un paiement annulé.

C'est le motif « outbox transactionnelle », sans table ni relais à écrire : la table de la file est l'outbox. Le volume (un message par commande) est sans rapport avec ce que PostgreSQL absorbe.

### Traitements rejouables

Messenger réessaie un message en échec (5 essais, délai croissant), puis le range dans la file `failed`. Chaque traitement doit donc supporter d'être exécuté deux fois :

- **e-mail** : la commande retient le dernier statut annoncé (`notified_status`). Un message rejoué ne renvoie pas un e-mail déjà parti. Si le processus tombe entre l'envoi SMTP et l'enregistrement, l'e-mail peut partir deux fois : on préfère « au moins une fois » à « peut-être jamais ».
- **remboursement** : la commande est verrouillée (`SELECT … FOR UPDATE`) pendant l'appel au prestataire, qui reçoit une clé d'idempotence (`refund-<référence>`). Un second essai, même après une panne au pire moment, retrouve le remboursement déjà fait au lieu d'en créer un autre.

### Places en direct : Mercure intégré à FrankenPHP, diffusions fusionnées

Le hub Mercure est le module intégré à FrankenPHP : même origine que le site, pas de CORS, pas de service en plus. Les sujets sont publics (abonnement anonyme) et identiques pour tous : les pages restent dans le cache partagé, seul le flux SSE est propre au navigateur.

Diffuser à chaque réservation serait intenable en vente flash (des milliers par seconde). Chaque changement de stock envoie une demande `PublishAvailability` dans une file Redis dédiée, avec :

- un `DeduplicateStamp` par événement : tant qu'une demande attend, les suivantes sont ignorées ;
- un délai de 500 ms, qui regroupe les changements.

Le worker lit les places **au moment de diffuser**, pas au moment de l'achat : la dernière diffusion est toujours juste, et le coût est d'au plus deux diffusions par seconde et par événement, quel que soit le trafic. Le verrou de déduplication est libéré dès que le worker prend la demande : un achat qui arrive pendant la diffusion en déclenche une nouvelle.

Cette file est Redis et sans nouvel essai : une mise à jour en direct perdue est remplacée par la suivante, inutile de l'enregistrer en base.

## Conséquences

- Un service `worker` (`messenger:consume async realtime`) tourne à côté de l'application. S'il s'arrête, les achats continuent ; e-mails et remboursements attendent dans la file et partent à son retour.
- Les tests utilisent des transports en mémoire : ils vérifient qu'un seul message est programmé, puis exécutent le traitement deux fois pour prouver qu'il est rejouable.
- Limite : un seul hub Mercure local. Avec plusieurs instances de l'application derrière un répartiteur, il faudrait un hub partagé (Mercure.rocks, ou le transport Redis du hub).
