# Design · « L'Affichage »

Le site est un mur d'affiches collées sur le vert d'une colonne Morris. Chaque événement est une affiche typographique ; les états de vente sont des bandeaux collés en travers, comme dans la rue. Les étapes d'achat (file d'attente, bon de réservation, paiement, reçu) sont des feuilles imprimées collées sur le même mur.

## Couleurs

| Rôle | Valeur | Usage |
|---|---|---|
| Mur | `#173a2e` (nervures `#1b4235`, corniche `#10291f`) | Fond de toutes les pages |
| Texte sur le mur | `#eef1ea`, secondaire `#a9c2b4` | Titres de page, navigation, pied |
| Papier | `#f3f3ee` | Feuilles, avis, bandeaux |
| Encre | `#141414`, secondaire `#46463f` | Texte sur papier |
| Encres d'affiche | jaune `#f2e300`, rose `#ff4f8b`, bleu `#1b3fd1`, vermillon `#e8371f` | Affiches, bouton principal (vermillon), mise en évidence (jaune) |
| Succès | `#1d6b43` | Statut « Payée », indicateur de mise à jour |

Chaque événement reçoit un jeu (papier, encre, accent) et un motif d'impression (trame, cercles, bandes, damier, disque), déduits de son slug par `App\Twig\PosterExtension::posterClasses()` : la même affiche sur toutes les pages et dans le PDF, sans rien stocker en base.

## Typographie

- Affiches et titres : **Big Shoulders Display** (700 à 900, capitales), auto-hébergée dans `public/fonts`.
- Texte courant : **Archivo** (400 à 800).
- PDF : DejaVu Sans et DejaVu Sans Condensed (polices fournies avec Dompdf).
- Chiffres en `tabular-nums` dans les tableaux, les prix et la position dans la file.

## Composants

- **Affiche** (`templates/_partials/poster.html.twig`) : date sur un bandeau de papier, motif en haut, titre en bas, pied avec prix et places restantes. Taille du titre en unités de conteneur, pour que le même gabarit serve à toutes les tailles.
- **Bandeau** (`.strip`) : « Forte affluence », « Dernières places » (moins de 10 % restantes), « Complet ».
- **Feuille** (`.sheet`) : papier avec grain, filets d'encre de 3 px pour ouvrir et fermer les tableaux.
- **Bouton** : vermillon, bord d'encre, capitales condensées.
- **Talon de billet** (`.stub`) : couleurs de l'affiche, encoches découpées par masque.

## Mouvement

- Les affiches de l'accueil se collent une à une à l'ouverture.
- Dans la file d'attente, le nouveau rang est « recollé » par-dessus l'ancien quand il change.
- Tout est désactivé avec `prefers-reduced-motion`.

## Contraintes

- Pas d'étape de build : une feuille de style (`public/css/app.css`), deux petits scripts (`waiting-room.js`, `booking.js`).
- Les pages en cache partagé (accueil, événement, « Comment ça marche ») ne contiennent aucune donnée propre au visiteur.
- Les sélecteurs utilisés par les tests fonctionnels restent stables : `.event-card`, `.badge`, `.total`, `[data-position]`, `[data-state]`, `.waiting-room`.

## Espace organisateur (mode « outil »)

L'espace organisateur réutilise les feuilles, la typographie et les couleurs, mais pas le décor : ni affiches penchées, ni bandeaux. Les chiffres priment.

- Tableaux `.bo-table` : nombres alignés à droite en chiffres tabulaires, colonnes de texte marquées `.is-text`. Sur mobile, le tableau de bord passe en fiches (`.bo-table--cards`, libellés tirés de `data-label`) ; les tableaux de détail défilent horizontalement.
- Chiffres clés `.bo-figures` : grands nombres en Big Shoulders, libellé en petites capitales au-dessus.
- Contrôle à l'entrée : verdict plein cadre lisible à un mètre, vert « valide », vermillon « refusé », jaune « erreur », doublé d'un symbole (✓ / ✕) pour ne pas reposer sur la seule couleur.
