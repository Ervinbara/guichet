# ADR 0005 · Tenir l'ouverture d'une vente : cache, salle d'attente, FrankenPHP

- Statut : accepté
- Date : 2026-12-11

## Contexte

À l'ouverture d'une vente, presque tout le trafic arrive en quelques secondes. Deux problèmes différents :

1. **La consultation** : tout le monde regarde la même page. Le travail est répété inutilement.
2. **L'achat** : il ne peut pas être mis en cache, et la foule ralentit aussi ceux qui ont déjà leur place en main.

## Décision

### 1. FrankenPHP en mode worker
Symfony démarre une fois et reste en mémoire, la connexion PostgreSQL est réutilisée. Contrepartie : aucun service ne doit garder l'état d'une requête à l'autre (services `readonly`, remise à zéro par Symfony entre deux requêtes).

### 2. Cache HTTP partagé de 2 secondes sur les pages publiques
`s-maxage=2, stale-while-revalidate=10` : la base calcule chaque page au plus une fois toutes les 2 secondes, quel que soit le trafic. Les disponibilités affichées sont donc **indicatives**, seule la réservation fait foi (ADR 0002).
Pour que ces pages soient identiques pour tous, le formulaire est passé sur sa propre page, et les jetons CSRF ne dépendent plus d'une session. L'application n'a **plus aucune session** : n'importe quel serveur peut répondre à n'importe quel acheteur.

### 3. Salle d'attente virtuelle
Au plus `WAITING_ROOM_CAPACITY` acheteurs (100 par défaut) dans le tunnel d'achat, activable par événement.

| Option | Pourquoi (pas) |
|---|---|
| Ajouter des serveurs | La base et la ligne de stock restent le point de passage unique |
| Refuser au-delà d'un seuil (503) | Injuste : c'est celui qui recharge le plus qui gagne |
| File Messenger | Traite des tâches, ne donne pas de rang à une personne qui attend |
| **File dans Redis, script Lua** | Ordre d'arrivée, rang affichable, décision atomique même à plusieurs serveurs |

- Une place se libère dès que la commande est passée, ou après 10 minutes.
- Un visiteur absent 30 secondes perd son rang : un onglet fermé ne bloque pas la file.
- L'intervalle d'interrogation s'allonge avec la distance (2 à 10 s) et ne touche que Redis.
- Quand tout est vendu, la file est prévenue au lieu de défiler devant une page « complet ». Le signal s'efface en 30 secondes, car des réservations non payées peuvent revenir en vente.

### 4. Limitation de débit par adresse IP
10 commandes et 30 entrées dans la file par minute. `X-Forwarded-For` est ignoré sauf s'il vient d'un proxy déclaré dans `SYMFONY_TRUSTED_PROXIES`, sinon un robot changerait d'adresse à volonté.

## Conséquences

- Mesures : [montée en charge](../benchmarks/montee-en-charge.md).
- **Redis devient indispensable** aux événements avec salle d'attente. S'il tombe, leur réservation s'arrête : on préfère cela à laisser la foule atteindre la base. En production, il faut un Redis répliqué.
- La limitation par IP peut gêner un réseau d'entreprise qui partage une seule adresse. Les seuils sont à ajuster avec du trafic réel.
- Le cache HTTP est local à chaque serveur : avec N serveurs, la base calcule chaque page N fois toutes les 2 secondes, ce qui reste négligeable.
