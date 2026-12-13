# Visuels App Store — Assokit (iPhone)

**Série à importer depuis le 13/12/2026 : `apercus-v2/`, neuf aperçus** pour l'écran
**iPhone 6,9 pouces**, au format exigé par Apple : **1290 × 2796 px, PNG 24 bits, couleurs
RVB, sans transparence**. Aucun prix, aucune mention d'essai ou d'abonnement, aucun bouton
d'achat : rien ne s'achète dans l'application (règle 3.1.1 d'Apple).

Les deux images de la rubrique « Informations de la page produit » (« En-tête » et « Résultats de recherche », facultatives, iOS 27 et suivants) sont dans [`page-produit/`](page-produit/LISEZ-MOI.md).

Ce qui change par rapport à la série d'octobre (`captures-6.9/`, décrite plus bas et laissée
en place) :

- les légendes ne disent plus « IA » : elles parlent des **agents Assokit** (aperçus 2 et 5) ;
- un neuvième aperçu pour les **collectivités et mairies** ;
- un gabarit plus haut de gamme : fond vert profond, coque d'iPhone en titane, titre plus
  grand, et sur trois aperçus une carte de l'écran agrandie ;
- des écrans recapturés le 13/12/2026 dans l'app du build 46.

## Série du 13/12/2026 : `apercus-v2/`

### Fichiers et emplacement dans App Store Connect

**Apps → Assokit → version iOS 1.0.1 → Aperçus et captures d'écran → iPhone → 6,9 pouces**
(*Previews and Screenshots → iPhone → 6.9" Display*). Supprimez les anciennes captures s'il y
en a, puis glissez les fichiers dans l'ordre 01 → 09.

| Dossier | Contenu | À importer ? |
|---|---|---|
| `apercus-v2/01-accueil.png` … `09-collectivites.png` | Les 9 aperçus légendés | **Oui** |
| `apercus-v2-sans-legende/` (mêmes noms) | Les 9 écrans bruts, en plein cadre, sans coque ni légende | Non : ce sont les sources du gabarit |
| `apercus-v2/outil/` | `compose.js` (gabarit), `serie.json` (les 9 légendes et réglages), `planche-300.png` (planche de contrôle) | Non |
| `captures-6.9/`, `captures-6.9-sans-legende/` | L'ancienne série de 8 (octobre, capture 7 refaite le 03/12) | Non, sauf retour en arrière |

**Condition pour l'aperçu 9.** Il montre l'espace d'une collectivité, visible seulement avec
le compte `collectivite@demo-f.assokit.fr`. Ce compte **n'existe en production qu'après la
mise en ligne du 13/12/2026** suivie de `seed-demo-formation.php` (case à cocher dans
`age-et-revue.md` § 6). Tant que ce n'est pas fait et vérifié dans l'app, importez
**seulement les aperçus 1 à 8** : un aperçu dont l'examinateur ne peut pas retrouver l'écran
est un motif de refus (règle 2.3.1). La même mise en ligne empêche de changer le mot de passe
de ce compte partagé (`action-mairie-settings.php`).

**Deuxième condition pour l'aperçu 9 : la page que traverse l'examinateur.** Pour arriver à
« Mes associations », il défile toute la page `/mairie-dashboard`. Sur un iPhone de 6,3 à
6,9 pouces (largeur de 394 à 440 points), le bloc « Top 5 associations actives / Top 5
projets en cours » s'affichait sur deux colonnes de 184 à 203 px, avec des noms coupés lettre
par lettre : la règle générale de `assets/assokit-app.css`
(`[style*="grid-template-columns"]`, sous 1200 px) ramenait à 180 px le minimum de 340 px
écrit dans `mairie-dashboard.php`. Les deux fonds de cartes blancs en haut de l'aperçu 9 sont
le bas de ce bloc. **Corrigé dans le dépôt le 13/12/2026** (` !important` sur
`grid-template-columns`, une seule colonne de 375 à 440 points au banc). À mettre en ligne
puis à vérifier sur un iPhone 6,9 pouces **avant** d'importer l'aperçu 9.

**Risque à peser avant d'ajouter l'aperçu 9 à la version en cours de vérification (build
46).** Cet aperçu montre une page du site affichée dans l'app, pas un écran natif. Sur le
chemin, l'examinateur voit l'écran natif « Espace collectivité », qui dit deux fois que
l'espace est « disponible sur le site », puis le haut du tableau de bord, titré « 🤖 Assokit
IA · Suivi de vos associations ». Rien de cela n'est interdit, mais c'est une surface de
plus à examiner sur une soumission déjà engagée. **Le choix prudent est la série 1 à 8**,
l'aperçu 9 venant avec une version suivante.

### Les 9 aperçus

Chaque aperçu montre un **vrai écran de l'app en usage**, avec les données fictives de
l'association de démonstration **DEMO F**. Le titre et la phrase ne décrivent que ce qu'on
voit à l'écran. Compte : `admin@demo-f.assokit.fr` pour 1 à 8, `collectivite@demo-f.assokit.fr`
pour 9.

| # | Fichier | Écran | Titre (ligne 1 / ligne 2) | Phrase dessous |
|---|---|---|---|---|
| 1 | `01-accueil.png` | Accueil : budget engagé, factures en retard, adhérents, projets actifs, boîte mail, actions rapides, « Aujourd'hui » | Votre association / en un coup d’œil | Budget, factures en retard, adhérents et projets : l’essentiel dès l’ouverture. |
| 2 | `02-boite-mail.png` | Boîte mail, vue « Prioritaires » : mention « Urgent », catégorie et échéance sur chaque message | Vos agents Assokit / trient vos e-mails | Urgence, catégorie et échéance repérées dans chaque message : l’urgent d’abord. |
| 3 | `03-projet.png` | Fiche projet « Parcours FLE A1→A2 » : avancement 63 % (5 étapes sur 8), budget engagé, description, référent, première étape validée | Suivez vos projets / étape par étape | Avancement, budget engagé, référent et étapes validées : tout le suivi d’un projet. |
| 4 | `04-factures.png` | Factures, liste défilée : en-tête fixe « Factures · 170 factures » et bouton « Nouvelle », puis sept factures (n° 000099 à 000093) avec client, date, montant et statut (Payée, En attente, En retard) | Facturez et suivez / vos encaissements | Montant, client, date et statut de chaque facture : payée, en attente ou en retard. |
| 5 | `05-bilan-semaine.png` | Écran « Coach IA » : bilan de la semaine, points forts, vigilance, début des actions recommandées. Carte agrandie : « 7 factures en retard (16 720 €) » | Vos agents Assokit / font le point | Bilan de la semaine : points forts, points de vigilance et actions recommandées. |
| 6 | `06-cotisations.png` | Cotisations : montant encaissé, campagnes avec le nombre de cotisations payées et en attente. Carte agrandie : « Adhésions 2026 » | Cotisations payées / ou en attente | Chaque campagne avec les cotisations reçues et celles en attente. |
| 7 | `07-agenda.png` | Agenda, jour par jour : heure, lieu et projet de chaque événement | Votre agenda, / relié à vos projets | Réunions, ateliers et formations, jour par jour, avec le lieu et le projet lié. |
| 8 | `08-messagerie.png` | Canal de discussion « Général » | Échangez avec / toute votre équipe | Des canaux de discussion pour toute l’association. |
| 9 | `09-collectivites.png` | Espace collectivité, liste « Mes associations (5) » : adhérents, subventions en instruction, dernière connexion, bouton « Voir ». Carte mise en avant : « Club omnisports de Démoville » | Mairies, suivez / vos associations | Espace collectivité : adhérents, subventions en instruction et dernière connexion. |

Ordre : les trois premiers aperçus (les seuls visibles dans les résultats de recherche)
n'affichent aucun libellé « IA » à l'écran ; depuis la reprise de l'aperçu 4, seul l'aperçu 5
en affiche un. Les deux aperçus « agents » (2 et 5) commencent
par les mêmes mots, exprès : cela installe l'idée de plusieurs agents.

**Ce que les légendes ne peuvent pas changer.** Les libellés de l'app restent ceux du build
46 : l'aperçu 5 affiche le titre d'écran « Coach IA ». Une capture montre l'écran réel ; ce
mot ne partira qu'avec une nouvelle version de l'app. C'est le **seul « IA » visible sur les
9 aperçus** (contrôle sur le texte affiché par chaque écran).

**Aperçu 4.** L'écran Factures commence par trois totaux et un encadré violet « Analyse IA /
Analyser via IA », qui défilent avec la liste ; seul l'en-tête « Factures » est fixe. La
capture est prise liste défilée de 1640 points : les totaux et l'encadré sont sortis de
l'écran, il reste l'en-tête et sept factures entières. L'examinateur retrouve cet écran en
faisant défiler la liste (Plus › Factures). La phrase ne parle donc plus des totaux.

**Aperçu 9.** C'est l'espace collectivité du site, ouvert dans l'app par le bouton « Ouvrir
l’espace collectivité » de l'écran natif ; la pastille « Retour » est celle de l'app. La
légende ne promet ni messagerie ni e-mailing : dans l'app, cet espace ne donne accès qu'au
tableau de bord, à la fiche d'une association et au détail d'un projet. La page est défilée
jusqu'à « Mes associations (5) », titre placé juste sous la pastille « Retour ». Les deux
fonds de cartes blancs sous la barre d'état (le bas du bloc « Top 5 ») ne peuvent pas sortir
de l'écran : il faudrait défiler 18 points de plus, et la pastille « Retour », qui flotte sur
la page, recouvrirait alors le titre. En bas, la dernière association est coupée après son
nom entier.

Les seuls montants en euros sont les chiffres de gestion de DEMO F (budgets, factures émises,
cotisations reçues), pas des prix d'Assokit ; « Enregistrer un paiement » (aperçu 6) note
qu'un adhérent a payé sa cotisation à l'association.

### Mise en page (gabarit « Signature+ »)

Script : `apercus-v2/outil/compose.js`, réglages : `apercus-v2/outil/serie.json`.

- **Texte**, centré, identique sur les 9 : titre en Geist 700, **128 px fixe**, interligne
  1,07, approche −0,038 em, ligne 1 blanche, ligne 2 en couleur d'accent ; les 18 lignes
  mesurent de 697 à 1121 px (1130 au plus). Phrase en Geist 500, 48 px, blanc à 82 %, deux
  lignes équilibrées. Haut du bloc à y = 172, bas à y = 613. Ni logo ni symbole.
- **Coque**, identique sur les 9, entière et centrée : écran de 900 × 1951 px, verre noir,
  tranche en titane naturel, îlot dynamique, boutons, ombre portée ; haut à y = 730, 64 px
  de marge en bas. L'îlot tombe entre l'heure et les icônes de la barre d'état.
- **Fonds**, une teinte par chapitre : vert forêt (`#0C4532` → `#05221A`, accent `#6EE7B7`)
  pour la gestion (1, 3, 4, 6, 7, 8) ; encre (`#0B1F17` → `#060E0A`, accent `#34D399`) pour
  les agents Assokit (2, 5) ; sapin (`#0A3B3A` → `#052423`, accent `#7EE8D2`) pour les
  collectivités (9). Deux halos et un grain léger évitent les bandes dans les dégradés.
- **Carte agrandie** (5, 6 et 9 seulement) : un **recadrage pur de la capture**, posé au
  centre, exactement au-dessus de l'élément d'origine qu'il recouvre. Rien n'est redessiné,
  aucune flèche ni pastille n'est ajoutée ; la carte ne coupe aucune ligne de texte. Zones,
  en px de la capture (x, y, largeur, hauteur, rayon) : aperçu 5 : 48, 1899, 1194, 138, 36
  (échelle 0,96, décalée de 6 px vers le bas pour dégager « VIGILANCE ») ; aperçu 6 : 48,
  1452, 1194, 309, 54 (0,96) ; aperçu 9 : 105, 627, 1080, 408, 30 (échelle 0,81, décalée de
  8,5 px vers le haut). À remesurer après toute recapture.
  Sur l'aperçu 9, la carte est seulement **mise en avant** (875 px de large, 1,16 fois sa
  taille dans la coque) et reste à l'intérieur de l'écran : plus grande, elle recouvrait le
  champ de recherche au-dessus ou le haut de la carte « DEMO F » en dessous (54 px libres
  au-dessus, 30 px en dessous, en px de la capture). Elle s'arrête à 6 px du champ et à 6 px
  de la carte suivante.

Pour refaire la série (Node et Playwright avec Chromium ; la police Geist est prise dans
`assets/app-store/geist-variable.woff2`) :

```
cd mobile/store/app-store/apercus-v2/outil
node compose.js --batch serie.json --planche planche-300.png
```

Le script s'arrête si une ligne de titre dépasse 1130 px, si la phrase fait plus de deux
lignes, si la police ne s'est pas chargée ou si la carte agrandie ne recouvre pas son
élément d'origine. Il écrit lui-même le PNG en RVB 8 bits sans couche alpha.

### Comment les écrans ont été capturés (13/12/2026)

Même méthode que la série d'octobre (détaillée plus bas, « Comment les captures ont été
produites ») :

1. **App réelle** : `mobile/App.js` du commit `d47cd28e` (build 46, Expo 57.0.34) compilé
   pour le navigateur (`npx expo export --platform web`) dans une copie de travail où
   `Platform.OS` vaut `'ios'`, avec les deux retouches de mise en page déjà décrites
   (`flexShrink: 0` sur les filtres de la boîte mail, première `SafeAreaView` sans marge du
   bas). Rien n'est modifié dans `mobile/`.
2. **Données réelles du serveur** : banc PHP local (code du site du même commit), DEMO F
   reconstruite par `seed-demo-formation.php`. La doublure de WebView exécute les vraies
   requêtes `/api/app-*.php`. Connexion réelle de `admin@demo-f.assokit.fr` ; aucune
   écriture (la seule tentée, marquer une notification comme lue dans le canal Général, a
   été bloquée). Aucune erreur JavaScript ni HTTP.
3. **Aperçu 9** : connexion réelle de `collectivite@demo-f.assokit.fr` par l'écran de
   connexion natif, puis « Ouvrir l’espace collectivité » ; la WebView est un cadre qui
   charge la vraie page `/mairie-dashboard` du banc avec le CSS que l'app y injecte.
   Page défilée pour placer le titre « Mes associations (5) » à 61 points du haut de la
   WebView.
4. **Rendu** : 430 × 932 points × 3 = 1290 × 2796 px, marges sûres 59/34 points, horloge à
   9 h 41, fuseau Europe/Paris, barre d'état iOS et barre d'accueil ajoutées par-dessus.
   Police Inter à la place de SF Pro, Geist pour la page du site (aperçu 9), emojis Noto
   au lieu de ceux d'Apple.

**Données de démo corrigées pour ces captures** (dans `demo-formation/`, non committé, à
mettre en ligne avec le reste : sans cela la démo en ligne affichera encore les anciens
textes) :

| Fichier | Avant | Après | Aperçu |
|---|---|---|---|
| `15-agenda.php` | « Médiathèque de Massy » (établissement public réel) | « Médiathèque de Démoville » | 1, 7 |
| `50-pilotage.php` | « Le module Word de la Ville de Démoville noté 4,7/5 » (marque) | « Le module bureautique de la Ville noté 4,7/5 » | 5 |
| `catalogue.php` | projet « Certification CléA numérique — session entreprises » (marque de certification) | « Certification numérique — session entreprises » | 7 |
| `00-organisation.php` | commune de DEMO F : « Massy » | « Démoville » | 9 |
| `00-organisation.php` | dernières connexions tirées jusqu'au jour même (17:06 sous une barre d'état à 9:41) | la veille au plus tard | 9 |

Recapturés après ces corrections, les écrans des aperçus 1, 2, 3, 4, 6 et 8 sont identiques
au pixel près à ceux retenus par la direction artistique ; seuls 5, 7 et 9 ont changé.

**Reprise du 13/12/2026 (après relecture).** Deux écrans recapturés sur les mêmes bancs, DEMO F
régénérée juste avant : l'aperçu 4 (liste des factures défilée, voir plus haut) et l'aperçu 9
(nouvelle position de défilement). Les sept autres aperçus, recomposés, sont identiques au
pixel près. Aucune erreur JavaScript ni HTTP ; seule requête non-GET : `POST /connexion`.

**Limite.** Le schéma de la base du banc est en partie reconstruit (le dépôt ne contient
pas le schéma complet) : sur la base de production, un chiffre peut différer. DEMO F est
recalée chaque nuit sur la date du jour : dates et chiffres bougent d'un jour à l'autre.

### Vérifications faites sur les 9 aperçus

- 1290 × 2796 px, PNG 8 bits par canal, type « RVB », sans canal alpha ni bloc tRNS (lu
  dans l'en-tête de chaque fichier, et relu avec un second décodeur) ; même contrôle sur
  les 9 écrans bruts ;
- légendes : aucune des chaînes « IA », « intelligence artificielle », « essai »,
  « gratuit », « abonnement », aucun prix, aucun nom d'autre plateforme (contrôle par
  programme sur `serie.json`) ; apostrophes courbes, espace insécable avant « : » ;
  les 50 caractères utilisés existent tous dans Geist ;
- texte affiché dans les écrans : aucun « Massy », « Word », « CléA », « Urssaf »,
  « Préfecture », « Qualiopi », « France Travail » ; les clients de l'aperçu 4 sont des noms
  inventés (« CCAS de Démoville », « Christine Lefort », « OPCO Cohésion & Territoires »,
  « Clinique Sainte-Aude », « Centre social Les Tilleuls », « CCAS de Villebon-les-Prés ») ;
  restent des dispositifs seulement cités (FDVA, OPCO, PLIE, CLAS, DILF) ;
- un seul libellé « IA » à l'écran sur toute la série : le titre « Coach IA » de l'aperçu 5 ;
- planche à 300 px de large (`apercus-v2/outil/planche-300.png`) : titres lisibles, même
  ligne de base partout ;
- bords des trois cartes agrandies contrôlés à pleine résolution (aperçu 9 : champ de
  recherche entier, carte « DEMO F » entière) ; relecture visuelle des 9 aperçus.

Défauts connus, laissés tels quels : sur l'aperçu 2, un message du 28 nov. marqué urgent
parle d'une échéance « avant le 15 novembre » (dates écrites en dur dans la démo) ; sur
l'aperçu 3, les libellés « Avancement » et « Budget engagé » touchent leur barre (c'est le
rendu de l'app).

Les points « À vérifier sur un vrai iPhone avant publication », en fin de fichier, valent
aussi pour cette série.

---

# Série d'octobre 2026 : `captures-6.9/` (conservée, n'est plus à importer)

Huit captures d'écran pour l'écran **iPhone 6,9 pouces**, même format. Tout ce qui suit
décrit cette ancienne série ; les sections sur la méthode de capture et sur les contrôles à
faire sur un vrai iPhone restent valables pour la nouvelle.

## Fichiers et emplacement dans App Store Connect

Dans App Store Connect : **Apps → Assokit → version iOS 1.0.1 → Aperçus et captures
d'écran → iPhone → 6,9 pouces**. En anglais : *Previews and Screenshots → iPhone →
6.9" Display*. Glissez les fichiers dans l'ordre 01 → 08. Apple renomme parfois ces
menus.

| Dossier | Contenu | À importer ? |
|---|---|---|
| `captures-6.9/01-accueil.png` … `08-coach-ia.png` | 8 captures avec légende, sur fond vert Assokit | **Oui**, c'est la série conseillée |
| `captures-6.9-sans-legende/01-accueil.png` … `08-coach-ia.png` | Les 8 mêmes écrans en plein cadre, sans légende ni cadre de téléphone | Seulement **à la place** de la série précédente. N'importez pas les deux. |

- 1290 × 2796 fait partie des tailles qu'Apple accepte pour l'écran 6,9 pouces (avec
  1260 × 2736 et 1320 × 2868). Apple en accepte jusqu'à 10 par taille d'écran.
- Apple réduit lui-même ces captures pour les iPhone plus petits : aucune autre taille
  n'est à fournir.
- **Pas de captures iPad** : `app.json` déclare `ios.supportsTablet: false`,
  l'application n'est publiée que pour l'iPhone.
- Les trois premières captures sont les seules visibles dans les résultats de recherche
  de l'App Store, sans faire défiler. D'où l'ordre : accueil, projet, agenda.

### Icône

Rien à produire. `mobile/assets/icon.png` fait déjà **1024 × 1024 px, en RVB sans
canal alpha** (vérifié le 18/10/2026), ce qu'Apple exige. Apple prend l'icône dans le
build envoyé par EAS ; App Store Connect ne demande plus de l'importer.

## Les 8 captures

Chaque capture montre un **écran natif réel** d'`App.js`, avec les données de
l'association de démonstration **DEMO F** (compte de revue `admin@demo-f.assokit.fr`).
La légende et la phrase dessous décrivent seulement ce qu'on voit à l'écran.

| # | Fichier | Écran | Légende | Phrase dessous |
|---|---|---|---|---|
| 1 | `01-accueil.png` | Accueil : budget engagé, factures en retard, adhérents, projets actifs, boîte mail, actions rapides, « Aujourd'hui » | Pilotez votre association en un coup d'œil | Budget, factures en retard, adhérents et projets : l'essentiel dès l'ouverture. |
| 2 | `02-projet.png` | Fiche projet « Parcours FLE A1→A2 » : avancement 63 % (5 étapes sur 8), budget engagé, description, référent, première étape validée avec son compte rendu | Suivez chaque projet, étape par étape | Avancement, budget, référent et compte rendu de chaque étape validée. |
| 3 | `03-agenda.png` | Agenda, jour par jour : heure, lieu et projet de chaque événement (dont un événement « Journée ») | Votre agenda, relié à vos projets | Réunions, ateliers et formations, jour par jour, avec le lieu et le projet lié. |
| 4 | `04-factures.png` | Factures : total, encaissé, à encaisser, analyse IA, liste avec statuts (Brouillon, En attente) | Facturez et suivez vos encaissements | Total, encaissé, reste à encaisser et statut de chaque facture. |
| 5 | `05-cotisations.png` | Cotisations : montant encaissé, campagnes avec le nombre de cotisations reçues et en attente | Cotisations : qui a payé, qui est en attente | Chaque campagne avec les cotisations reçues et celles en attente. |
| 6 | `06-messagerie.png` | Canal de discussion « Général » | Échangez avec votre équipe et vos bénévoles | Des canaux de discussion pour toute l'association. |
| 7 | `07-boite-mail.png` | Boîte mail, vue « Prioritaires » : catégorie, mention « Urgent » et échéance repérées par l'IA | Vos e-mails triés par l'IA, l'urgent d'abord | Catégorie, urgence et échéance repérées dans chaque message. |
| 8 | `08-coach-ia.png` | Coach IA : bilan de la semaine, points forts, points de vigilance, début des actions recommandées | Chaque semaine, un bilan et des conseils par l'IA | Points forts, points de vigilance et actions recommandées. |

Ce sont les mêmes écrans et les mêmes légendes que sur Google Play
(`../google-play/captures/`), avec deux différences : la capture 3 montre la liste de
l'agenda (plus remplie sur l'écran plus haut de l'iPhone) au lieu de la fiche d'un
événement, et chaque capture porte une phrase sous la légende.

### Sur les montants visibles

Les seuls montants en euros sont les **chiffres de gestion de DEMO F** : budgets,
factures émises par l'association à ses clients, cotisations reçues de ses adhérents.
Ce ne sont pas des prix d'Assokit. Le bouton « Enregistrer un paiement » (capture 5)
sert à noter qu'un adhérent a payé sa cotisation à l'association (espèces, chèque,
virement) : ce n'est pas un achat dans l'application. Les notes pour l'équipe de revue le
disent (`age-et-revue.md` § 6, partie WHAT TO LOOK AT).

La phrase sous la légende de la capture 5 disait « paiements reçus » : remplacée le
18/10/2026 par « les cotisations reçues et celles en attente » (la fiche évite le mot
« paiement », règle 3.1.1). Seule la capture légendée `captures-6.9/05-cotisations.png` a été
recomposée (même gabarit, même écran) ; les 7 autres, recomposées pour contrôle, sont
identiques au pixel près à celles livrées le jour même, et la série sans légende ne change
pas.

## Mise en page

Le gabarit est celui des planches `assets/app-store/` (script `generer-maquettes.js`),
toujours valable : dégradé vertical `#0B3B2A` → `#0E7A5A` (48 %) → `#12B886`, symbole
Assokit blanc en haut à gauche, titre en Geist gras, coque de téléphone `#0B1A13` de
912 × 1944 px placée à 189 px du bord gauche et 730 px du haut, écran de
884 × 1916 px (exactement le rapport d'une capture 1290 × 2796).

- Titre : Geist 700, **82 px** pour les huit (taille la plus grande où chaque ligne tient
  dans la colonne de 1090 px ; la plus large, « Échangez avec votre équipe », mesure
  1074 px). Deuxième ligne en vert clair `#A7F3D0`, comme sur Google Play.
- Phrase dessous : Geist 500, 42 px, blanc à 80 %, une ou deux lignes.
- Sur la coque seulement, l'îlot dynamique (*Dynamic Island*) de l'iPhone est dessiné
  en noir. Il ne cache rien : il tombe entre l'heure et les icônes de la barre d'état.
  La série sans légende ne l'a pas, comme une vraie capture d'iPhone.

**Les planches `assets/app-store/maquette-01.jpg` à `maquette-10.jpg` n'ont pas été
réutilisées telles quelles.** Elles ne montrent aucun prix, mais ce sont des cadres
vides (« Déposez ici votre capture d'écran »), le dossier parle encore d'écran
« 6,7 pouces » (Apple dit aujourd'hui 6,9 pouces pour 1290 × 2796), et leurs textes
annoncent des écrans absents de cette série (adhérents, subventions, codes QR,
« Fait en France ») avec des promesses qu'aucune de ces captures ne montre
(« relances envoyées sans y penser », « reçus fiscaux, facturation conforme »,
« Hébergé en France »). Seuls le gabarit, les couleurs, la police et le symbole ont été
repris. Si vous gardez le fichier Figma « Assokit — Captures App Store », remplacez ses
textes par ceux du tableau ci-dessus.

## Comment les captures ont été produites

Même méthode que pour Google Play (`../google-play/README-visuels.md`), adaptée à
l'iPhone :

1. **L'application réelle** a été compilée pour le navigateur à partir d'une copie de
   travail de `mobile/` (`npx expo export --platform web`) : écrans, styles, icônes
   Ionicons et barre d'onglets sont ceux d'`App.js` du 13/10/2026. La retouche d'`App.js`
   du 18/10/2026 (liens « Confidentialité » et « Conditions générales » des écrans
   d'accueil et de connexion, désormais ouverts dans l'app) ne touche aucun de ces
   8 écrans. Les retouches suivantes du même jour (appui long sur un message, accord
   pour l'IA, connexion seule sur iPhone, téléchargement des exports) ne changent rien de
   visible sur ces 8 écrans pour un compte qui n'a ni masqué de messages ni refusé l'IA,
   et DEMO F n'est pas en essai : aucune pastille d'essai n'y apparaissait déjà. Celle du
   19/10/2026 (demande de création d'espace sur iPhone : bouton « Créer l'espace de ma
   structure » de l'écran d'accueil vert, lien de l'écran de connexion) ne touche que ces
   deux écrans d'avant la connexion, qui ne figurent pas parmi les captures.
2. **Données réelles du serveur.** La WebView est remplacée par une doublure qui exécute
   les requêtes `fetch('/api/app-*.php')` injectées par l'app. Elles partent vers un banc
   PHP local (base `assokit_t_ios`), peuplé par `seed-demo-formation.php` puis par les
   migrations du 09 au 12/10/2026, avec la session de `admin@demo-f.assokit.fr`. Les
   réponses JSON affichées sont donc les vraies réponses du serveur. Lecture seule :
   les 3 écritures tentées par l'app (marquer une notification comme lue) ont été
   bloquées, rien n'a été modifié sur le banc.
3. **Rendu iPhone 6,9/6,7 pouces** : 430 × 932 points, densité × 3, soit
   1290 × 2796 px. Marges sûres d'iOS émulées dans le navigateur : 59 points en haut,
   34 en bas. Horloge du navigateur réglée sur 9 h 41 (d'où « Bonjour Sophie »). Barre
   d'état iOS (9:41, réseau, Wi-Fi, batterie) et barre d'accueil (*home indicator*)
   ajoutées par-dessus.
4. **Branches iOS d'`App.js`.** Dans la copie de travail seulement (rien n'est changé
   dans le dépôt) :
   - `Platform.OS` y vaut `'ios'`, pour que l'app prenne ses réglages iPhone (marges du
     bas de la barre d'onglets, de la zone de saisie des messages, des champs) ;
   - la première `SafeAreaView` d'`AppShell` (bande colorée sous la barre d'état) ne
     reçoit que la marge du haut, comme sur iPhone : la version navigateur de React
     Native lui ajoutait aussi celle du bas ;
   - `flexShrink: 0` sur la rangée de filtres de la boîte mail, comme pour Google Play
     (le navigateur l'écrasait, le moteur de mise en page natif ne le fait pas).
5. **Polices.** L'app n'impose aucune police : sur iPhone, elle s'affiche en SF Pro, la
   police système d'Apple, indisponible ici. Les captures utilisent **Inter**, police
   libre (licence SIL OFL) au dessin très proche. Les emojis (👋, ⚡, ☀️, 📞) sont ceux de
   Noto, ceux d'Apple sont un peu différents.

Vérifications faites sur chaque image :
- 1290 × 2796 px, PNG 8 bits par canal, type « RVB » sans canal alpha ni transparence
  (lu dans l'en-tête de chaque fichier) ;
- aucune erreur JavaScript, aucune erreur HTTP pendant la capture ;
- les 84 icônes Ionicons affichées correspondent toutes à un glyphe de la police ;
- polices chargées (Inter pour l'app, Geist pour les légendes) et chaque caractère
  affiché, emojis mis à part, présent dans sa police ;
- textes visibles relevés écran par écran : entièrement en français, sans « lorem »,
  sans « undefined » ni « NaN », sans prix Assokit, essai, abonnement ou offre ;
- relecture visuelle des 16 images.

Données personnelles : seules les données fictives de DEMO F apparaissent (personnes,
clients, « Démoville », « Région Île-de-Démo », « Services de l'État (démo) », « Caisse
sociale (démo) », « Certificateur qualité (démo) »…). Les adresses e-mail de démonstration
sont en `@demo-f.assokit.fr`. Aucun expéditeur ne porte le nom d'un organisme public ou d'une marque réels
(les dispositifs comme le FDVA sont seulement cités) (règles 5.2.1 et 5.2.5 d'Apple).

### Capture 7 refaite le 03/12/2026 (noms d'organismes réels retirés)

L'ancienne capture 7 montrait comme expéditeurs « Préfecture (démo) », « Urssaf (démo) » et
« Audit de surveillance Qualiopi » (Qualiopi est une marque de l'État) : un examinateur peut y
voir un lien avec une administration ou l'usage d'une marque sans autorisation. Dans les
données de démo (`demo-formation/55-boite-mail.php`), ces expéditeurs sont devenus
« Services de l'État (démo) — vie associative », « Caisse sociale (démo) » (objet
« Déclaration sociale à transmettre avant le 15 novembre ») et « Certificateur qualité
(démo) » (« Audit de surveillance qualité : proposition de dates ») ; « France Travail —
agence de Massy », absent de la capture, est devenu « Agence pour l'emploi de Démoville ».
Le fil d'OPCO Proxi-Services est de nouveau classé « Urgent » quel que soit le numéro de sa
facture (la clé de priorité citait un numéro fixe).

Seules les deux captures 7 (`captures-6.9/` et `captures-6.9-sans-legende/`) ont été
refaites, avec la méthode ci-dessus : DEMO F reconstruite par `seed-demo-formation.php` sur
un banc PHP local (fuseau Europe/Paris), app compilée pour le navigateur depuis `App.js` du
jour (`npx expo export --platform web`, `Platform.OS` remplacé par `'ios'` dans la copie de
travail, `flexShrink: 0` sur les filtres), doublure de la WebView qui exécute les vraies
requêtes `/api/app-*.php` du banc (aucune écriture : 0 requête POST), connexion réelle de
`admin@demo-f.assokit.fr`, 430 × 932 points × 3, marges sûres 59/34 points
(`Emulation.setSafeAreaInsetsOverride`), horloge à 9 h 41, police Inter. Barre d'état,
îlot dynamique, barre d'accueil, légende et gabarit sont ceux de l'ancienne image ; seul
l'écran de l'app est remplacé (réduction bicubique à 884 × 1916 posée en (203, 744), le
même calage que l'ancienne capture : écart moyen de 0,3 sur 255 dans l'en-tête). Contrôles :
1290 × 2796, PNG RVB 8 bits sans alpha ni tRNS ; aucune erreur JavaScript ou HTTP ; aucun
des mots « Urssaf », « Préfecture », « Qualiopi », « France Travail » dans le texte affiché.
Les dates (« 1 déc. », « 18 nov. »…) sont celles du jour de la capture.

## À vérifier sur un vrai iPhone avant publication

Les captures montrent le rendu prévu par le code. À contrôler sur le build TestFlight,
sur un iPhone à îlot dynamique (15 Pro Max, 15 Plus, 16 Plus ou 16 Pro Max) :

1. **Haut de l'accueil.** Sous la barre d'état, l'app pose une bande vert foncé
   (`#0B3B2A`) avant le dégradé de l'en-tête (deux `SafeAreaView` superposées, voir
   `AppShell`). La capture 1 la montre telle que le code la produit. Si l'iPhone affiche
   autre chose, refaire la capture 1.
2. **Bas de l'écran.** La barre d'onglets doit rester au-dessus de la barre d'accueil,
   avec le même écart que sur les captures ; dans un canal de discussion, la zone
   « Écrire un message… » doit rester au-dessus de la barre d'onglets (capture 6).
3. **Coupures de texte.** SF Pro est un peu plus étroite qu'Inter : sur l'iPhone,
   certaines fins de ligne coupées par « … » (« 10 non lus » sur l'accueil, lieux de
   l'agenda, objets des e-mails) peuvent tenir en entier. Ce n'est pas gênant ; les
   captures restent fidèles.
4. **Données du jour.** DEMO F est recréée chaque nuit avec des dates recalées sur le
   jour même : les dates et les chiffres d'une capture faite plus tard seront
   légèrement différents. C'est normal.

Si un écran diffère, refaites la capture concernée directement sur l'iPhone (bouton
latéral + volume haut) : un iPhone 15 Pro Max, 15 Plus ou 16 Plus donne exactement
1290 × 2796 ; un iPhone 16 Pro Max donne 1320 × 2868, taille acceptée elle aussi pour
l'écran 6,9 pouces. Une capture brute peut remplacer la version légendée, à condition
que toute la série soit du même type.
