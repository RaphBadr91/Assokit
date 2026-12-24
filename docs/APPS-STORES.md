# « Assokit est disponible sur Google Play » — écran de choix et bandeau

## Ce que voit le visiteur

**Téléphone Android, dans un navigateur** (Chrome, Samsung Internet, Firefox, Edge, Android Go…) :

1. **Première visite** d'une page autorisée : un écran « Assokit est disponible sur Google Play », avec
   **[Télécharger l'application]** (ouvre Google Play), **[Continuer sur le site]** et le bouton
   « Disponible sur Google Play » (dessiné en SVG, aucune image téléchargée).
2. Le choix est mémorisé **30 jours** (cookie `ak_app_store`, sans donnée personnelle). Ensuite, un **petit
   bandeau** discret en haut de page (en bas sur la connexion et l'inscription, avec la place laissée sous la
   page pour que les derniers liens restent accessibles), refermable.
3. **Bandeau refermé** : plus rien pendant 30 jours.
4. Arrivée depuis **Google, Bing, Qwant, DuckDuckGo, Ecosia, Yahoo…** : jamais l'écran plein écran (Google
   pénalise les interstitiels), seulement le bandeau, y compris sur les pages suivantes.
5. Sans JavaScript, ou si les cookies sont bloqués : rien de bloquant (au pire, le bandeau).
6. Le geste **Retour** d'Android ferme l'écran (comme « Continuer ») au lieu de quitter le site (CloseWatcher,
   sinon une entrée d'historique).

L'invite « Installer Assokit » (raccourci web) du tableau de bord se tait pour ce téléphone, et la barre
« Installer » de Chrome aussi (`beforeinstallprompt` annulé) : on ne propose pas deux installations différentes.
La page `/application` propose Google Play (et l'App Store une fois allumé) hors de l'app ; dans l'app, elle ne
change pas. La page `/cookies` décrit les cookies `ak_app_store` (30 jours) et `ak_app_store_t` (60 s).

**Jamais** : dans l'application (agent `AssokitApp`, iPhone et Android : aucun octet de plus, vérifié), aux
robots (Googlebot, Google-Read-Aloud, DuplexWeb-Google…), sur ordinateur, sur tablette (le site y est pleinement utilisable), sur iPhone tant que
l'interrupteur iPhone est éteint.

## Où (liste blanche, `apps-stores.php` → `ak_stores_whitelist()`)

- Pages vitrines : accueil, tarifs, fonctionnalités, à propos, contact, avis, application, blog, pages
  « logiciel-… », « pour-… », guides et modèles.
- Connexion et inscription (`/connexion`, `/signup`). Sur la connexion, rien : par-dessus un message
  (`?deleted=1`, `?acces=…`), quand la page visée ensuite (`?next=`) n'est pas autorisée (lien « Régler ma
  facture » → `/mon-asso-plan`, « Mes factures »…), ou pour un visiteur venu d'un autre site (bouton « Espace
  adhérent » du site d'une association). Inscription depuis un autre site : bandeau seulement.
- Espace connecté, **responsables seulement** (administrateur, coordinateur, référent, collectivité ; pas un
  simple membre/adhérent, pas pendant une incarnation) : tableau de bord, projets, agenda, adhérents, messages,
  notifications, communication, cotisations, subventions, assemblées, émargement, comptabilité, factures de
  l'association, devis, clients, paramètres, support, tableau de bord collectivité.

Jamais (garde-fou `ak_stores_never()`, même si une page était ajoutée par erreur) : paiement et abonnement
Assokit (`mon-asso-plan`, `mon-asso-paiement*`, `mon-asso-annuler-abonnement`, `mon-asso-factur*` dont « Mes
factures » de l'abonnement, `facturation`, `stripe-*`, `action-*`, `abonnement`), pages du public des associations (factures, devis, adhésions, dons, événements, sites,
`espace-public`, `ag-public`, QR codes), désinscription, mots de passe, invitations, liens à jeton, API,
webhooks, fichiers, exports, cron, cockpit Fondateur. Les pages légales (CGU, confidentialité, mentions,
cookies, suppression de compte) ne sont pas dans la liste blanche : rien n'y apparaît.

La page d'accueil https://assokit.fr/ est servie par `index.php` (Assokit), pas par WordPress : le dossier
`wp-content/` est un reste sans cœur WordPress (`wp-config.php`, `wp-load.php` absents du dépôt). Si un jour
un `index.html` était déposé à la racine, il passerait avant `index.php` (`DirectoryIndex`) et ne montrerait
pas l'écran.

## Interrupteurs (en SSH, depuis `~/public_html`)

```
/usr/local/bin/php cli-apps-stores.php --etat              état, liens, compteurs de clics
/usr/local/bin/php cli-apps-stores.php --android-off       éteindre sur Android
/usr/local/bin/php cli-apps-stores.php --android-on        rallumer sur Android
/usr/local/bin/php cli-apps-stores.php --ios-on --app-store-id=1234567890
/usr/local/bin/php cli-apps-stores.php --ios-off
```

- Sans aucun réglage (juste après le déploiement) : **Android allumé, iPhone éteint**.
- L'état est enregistré dans la table `assokit_reglages` (créée si absente) et recopié dans
  `uploads/apps-stores.json` (les pages vitrines n'ouvrent pas la base). `--etat` signale un fichier absent ou
  différent de la base ; toute commande `--…-on/off` le réécrit.

### Le jour où Apple valide l'app iPhone

1. App Store Connect › l'app › Informations sur l'app › **Identifiant Apple** (un nombre, aussi visible après
   « id » dans le lien `apps.apple.com/…/id1234567890`).
2. `/usr/local/bin/php cli-apps-stores.php --ios-on --app-store-id=CE_NOMBRE`
3. Sur iPhone : même écran (« Assokit est disponible sur l'App Store », bouton « Télécharger dans l'App
   Store »), et la balise Safari `<meta name="apple-itunes-app" content="app-id=…">` sur les pages de la liste
   blanche. Dans Safari, la bannière native d'Apple remplace notre bandeau après le choix.

Rien ne change dans l'application, ni sur iPhone ni sur Android.

## Mesure

- Liens Google Play avec provenance : `…details?id=fr.assokit.app&referrer=utm_source%3Dassokit.fr%26utm_medium%3Decran-choix`
  (écran) et `…utm_medium%3Dbandeau` (bandeau). Les installations se lisent dans la Play Console
  (Statistiques › Acquisition).
- Clics comptés côté site, **sans donnée personnelle** (ni IP, ni agent, ni compte) : écran affiché,
  « Télécharger » (écran / bandeau), « Continuer sur le site », bandeau refermé. Total et mois en cours dans
  `assokit_reglages` (clés `appstore_n_…` et `appstore_mAAAAMM_…`), affichés par `--etat`.
  Adresse d'envoi : `POST /apps-stores-clic` (`apps-stores-clic.php` : n'ouvre aucune session, ne pose aucun
  cookie, ignore l'app, les robots, les autres sites, plus de 300 appels/heure par adresse).

## Fichiers

| Fichier | Rôle |
|---|---|
| `apps-stores.php` | détection, liste blanche, état, balisage + style + script (sans dépendance externe) |
| `apps-stores-clic.php` | compteur des clics |
| `cli-apps-stores.php` | interrupteurs et état |
| `includes-public.php` | pages vitrines : balise Safari dans `<head>`, écran en fin de pied de page |
| `includes-layout.php` | espace connecté : balise Safari, écran avant `</body>`, invite PWA masquée pour ce téléphone |
| `connexion.php`, `signup.php` | balise Safari et écran |
| `application.php`, `cookies.php` | bouton Google Play / App Store et description du cookie (hors app seulement) |

Pas de bouton « Ouvrir l'application » : l'app déclare le schéma `assokit://` (Expo) mais ne traite aucun lien
entrant ; la page Google Play propose d'elle-même « Ouvrir » quand l'app est installée.

## Mise en production

1. Déployer les fichiers ci-dessus, puis `php -l` sur chacun.
2. `/usr/local/bin/php cli-apps-stores.php --android-on` (crée la table si besoin, écrit `uploads/apps-stores.json`),
   puis `--etat`.
3. Vérifier sur un téléphone Android, en navigation privée : écran à la première visite de https://assokit.fr/,
   bandeau ensuite ; dans l'app Android et l'app iPhone (TestFlight), rien.
4. Arrêt immédiat si besoin : `--android-off`.
