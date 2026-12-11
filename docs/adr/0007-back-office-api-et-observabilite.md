# 0007 · Back-office multi-organisateurs, API publique et traces

## Contexte

Une billetterie sert plusieurs organisateurs : chacun crée ses événements, suit ses ventes et contrôle ses billets à l'entrée, sans voir ceux des autres. Des partenaires (comparateurs, applis) veulent lire le catalogue. En production, il faut pouvoir expliquer une lenteur sans la deviner.

## Décisions

### Comptes et cloisonnement

- Entité `Organizer` (e-mail, mot de passe haché, rôles). `ROLE_ADMIN` voit tout.
- Chaque `Event` a un organisateur. Le contrôle se fait dans un **voter** appelé sur chaque action (`#[IsGranted(EVENT_MANAGE, subject: 'event')]`), pas seulement dans les listes : modifier l'identifiant dans l'URL renvoie une 403.
- Pare-feu **paresseux** : les pages publiques ne lisent jamais la session, elles restent donc en cache partagé même pour un organisateur connecté (testé).
- Connexion limitée à 5 essais par minute et par e-mail + IP.

### Modifier une vente en cours

Le quota d'une catégorie change par une requête unique, `UPDATE … SET quota = :q WHERE reserved <= :q`. Lire le compteur puis écrire laisserait passer les achats arrivés entre les deux. Si des places au-delà du nouveau quota sont déjà prises, la baisse est refusée et l'organisateur en est informé. Le changement est aussitôt diffusé en direct (ADR 0006).

### Contrôle à l'entrée

1. La signature HMAC du QR code (ADR 0003) écarte les faux billets sans requête.
2. `UPDATE ticket SET scanned_at = :now WHERE code = :code AND scanned_at IS NULL AND category_id IN (… de cet événement)` : une seule ligne modifiée au plus. Deux portes qui scannent le même billet à la même milliseconde ne l'acceptent qu'une fois.
3. Un billet présenté au mauvais événement est refusé sans être consommé.

La page utilise la caméra quand le navigateur sait lire les QR codes (`BarcodeDetector`), sinon un champ de saisie qui reçoit aussi les lecteurs externes (douchettes).

### API publique en lecture seule

API Platform, avec une **ressource dédiée** (`EventResource`) et un fournisseur de données, plutôt que l'entité exposée directement : l'API ne montre que ce qui est public (ni organisateur, ni compteurs internes) et le modèle peut évoluer sans casser les clients. Documentation OpenAPI sur `/api/docs`. Mêmes règles de cache que les pages : 2 secondes en cache partagé.

Pas d'écriture par l'API pour l'instant : l'achat passe par la salle d'attente et le paiement, qu'une API d'écriture devrait reproduire (jeton d'admission, limitation de débit).

### Traces OpenTelemetry, instrumentées à la main

Le SDK OpenTelemetry pour PHP, sans l'extension d'auto-instrumentation : trois points d'accroche suffisent et restent lisibles.

- **HTTP** : un span par requête, nommé d'après la route ; un en-tête `traceparent` entrant est repris.
- **SQL** : un middleware DBAL crée un span par requête (texte paramétré, sans données client). Hors requête tracée (worker qui interroge sa file), rien n'est créé : pas de bruit.
- **Messenger** : le contexte de trace voyage avec le message. Le traitement dans le worker devient l'enfant de la requête qui l'a demandé : le paiement et l'e-mail parti 1,4 s plus tard dans un autre processus forment une seule trace.

Export OTLP/HTTP par lots, vidé après l'envoi de la réponse ; échantillonnage réglable (`OTEL_TRACES_SAMPLER_ARG`). Désactivé par défaut (tests, benchmark) : aucun middleware n'est alors installé, le coût est nul. Docker Compose l'active et envoie à Jaeger.

## Conséquences

- En production, on enverrait les traces à un collecteur OpenTelemetry local (export rapide, choix du stockage hors de l'application) et on échantillonnerait (5 % par exemple).
- Les événements créés avant les comptes n'ont pas d'organisateur : seul l'administrateur les voit.
