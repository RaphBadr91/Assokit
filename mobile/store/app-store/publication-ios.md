# Publier Assokit sur l'App Store — guide pas à pas

Ce guide va de « rien n'est fait chez Apple » à « l'app est en ligne », puis explique les
mises à jour. Chaque étape dit où cliquer. Apple renomme parfois ses menus : le libellé
anglais est donné entre parenthèses.

Fichiers de ce dossier utilisés en route :

| Fichier | Sert à |
|---|---|
| [`IOS-PRODUCTION-DECEMBRE-2026.md`](IOS-PRODUCTION-DECEMBRE-2026.md) | La même marche à suivre, en une page (décembre 2026) |
| [`conformite-ios.md`](conformite-ios.md) | Ce qui a été vérifié et corrigé avant le build (à lire une fois) |
| [`fiche-app-store.md`](fiche-app-store.md) | Nom, sous-titre, description, mots-clés, URL, catégories, copyright |
| [`confidentialite-app.md`](confidentialite-app.md) | Rubrique « Confidentialité de l'app », case par case |
| [`age-et-revue.md`](age-et-revue.md) | Classification par âge, chiffrement, droits, DSA, informations pour la vérification et notes en anglais |
| [`README-visuels.md`](README-visuels.md) + `captures-6.9/` | Les 8 captures iPhone 6,9 pouces |

> **Ce qui a changé depuis le 23/10/2026 (mise à jour du 03/12/2026).** Côté site : nouvelle
> grille (Essentiel 14,99 €, Pro 21,99 €, Équipe 59,99 € HT par mois), Stripe en production,
> parcours de fin d'essai sur le web (bandeau « Activer mon abonnement · 0 € aujourd'hui »,
> e-mails d'essai), option Site internet. **Rien de cela n'apparaît dans l'app** : ces pages
> renvoient au tableau de bord quand elles sont ouvertes dans l'app, et l'app ne montre aucun
> prix. Elle montre en revanche, depuis le 12/11/2026, le **nom** de la formule et ses limites
> (Plus › Paramètres, carte « Votre formule »), en lecture seule, et grise les fonctions non
> incluses. Les notes pour Apple (`age-et-revue.md` § 6) ont été corrigées en conséquence.
> Le 03/12/2026 : suggestions « Aujourd'hui » mieux filtrées dans l'app, notifications push
> plus fiables (serveur et app), bouton Face ID qui redemande Face ID, build lancé depuis un
> clone neuf. Version courte de ce guide : [`IOS-PRODUCTION-DECEMBRE-2026.md`](IOS-PRODUCTION-DECEMBRE-2026.md).

> **Coût des builds.** Chaque `eas build` est compté par Expo (quota mensuel de l'offre
> gratuite, crédits des offres payantes, facturation à l'usage au-delà : voir
> expo.dev › votre compte › *Billing* avant de lancer). Ce guide n'en demande **qu'un**
> pour iOS. Ne relancez un build que si du code natif ou `app.json` a changé ; le reste
> part en mise à jour OTA (étape 10).

---

## Étape 0 — Mettre le serveur à jour (avant tout)

L'examinateur d'Apple utilise l'app contre **assokit.fr**. Les corrections des 18 et
19/10/2026 côté serveur (textes sans « essai gratuit » dans l'app, suppression du compte seul
de son association, **demande de création d'espace sur iPhone validée par l'équipe sous 48 h,
signalement et suppression d'un message, accord pour l'IA, clause « tolérance zéro » des
CGU** — liste dans `conformite-ios.md` § C) doivent être en ligne, ainsi que celles du
03/12/2026 (suggestions « Aujourd'hui », notifications push, déconnexion : sixième lot de
`conformite-ios.md` § C). Sans elles, l'app iPhone
1.0.1 propose des actions que le serveur ne connaît pas.

1. En SSH sur O2Switch, dans le dossier du site : `git pull`.
   Facultatif : `/usr/local/bin/php migrations/run.php 2026-10-18-accord-ia.sql` (la table
   `user_ai_consent` est de toute façon créée à la première utilisation).
2. Vérifier, depuis un navigateur :
   - `https://assokit.fr/suppression-compte` s'affiche sans connexion, et son § 6 parle de
     « Plus › Paramètres › Supprimer mon compte » pour le seul compte d'une association ;
   - `https://assokit.fr/retirer-demande` s'affiche sans connexion (e-mail, mot de passe, case
     « Je confirme le retrait de ma demande… », bouton « Retirer ma demande ») ;
   - `https://assokit.fr/confidentialite` s'affiche sans connexion ;
   - `https://assokit.fr/cgu` montre, au § 7, « Contenus inacceptables et signalements :
     tolérance zéro », au § 3 le retrait d'une demande (« Retirer ma demande ») et la date
     « Version du 23/10/2026 ».
3. Se connecter une fois sur le site avec `admin@demo-f.assokit.fr` / `DemoFormation2026!`
   pour vérifier que la démo DEMO F est là et remplie. Elle ne doit **pas être en essai** et
   ne doit avoir **aucune fonction grisée** (Boîte mail, Coach IA, Copilote) : les notes pour
   Apple les citent. Sinon, la mettre sur une formule active qui les inclut.
4. **Notifications push** : cPanel d'O2Switch › **Tâches Cron** : cette ligne doit exister
   (sinon l'ajouter), toutes les 5 minutes :
   `*/5 * * * * /usr/local/bin/php /home/pura7044/public_html/cron-push-notifications.php >/dev/null 2>>/home/pura7044/cron-push-erreurs.log`.
   Sans elle, aucune notification ne part, et rien ne le signale. Ses erreurs (Expo
   injoignable, dont « InvalidCredentials » = clé Apple manquante) vont dans le fichier
   `/home/pura7044/cron-push-erreurs.log`.
5. Les demandes de création d'espace faites sur iPhone arrivent par e-mail (« 🔔 Demande
   d'espace à valider ») avec deux boutons, **Valider** et **Refuser**, qui ouvrent une page de
   confirmation (lien personnel, valable 7 jours) ; elles sont aussi dans le cockpit
   (Associations › « à valider »). Rien n'est actif avant la validation ; l'essai PRO de
   14 jours démarre à la validation et l'administrateur reçoit « Votre espace Assokit est
   activé ». Promesse faite au demandeur : réponse **sous 48 h** (rappel automatique au bout
   de 24 h, par `cron-trial-check.php`, déjà planifié). **Ne répondez pas à cet e-mail** et ne
   le transférez pas : il contient les liens « Valider » / « Refuser », qui suffisent à
   décider. Pour écrire au demandeur, cliquez sur son adresse dans le tableau de l'e-mail
   (message neuf, sans les liens).

## Étape 1 — Prérequis (une seule fois)

1. **Compte Apple Developer actif** : https://developer.apple.com/account › *Membership
   details* (Abonnement) : l'adhésion doit être active (cotisation annuelle, 99 USD).
2. **Accords** : https://appstoreconnect.apple.com › **Business** (ou *Accords, taxes et
   opérations bancaires*) : si un bandeau demande d'accepter un nouvel accord, l'accepter.
   Pour une app **gratuite**, l'accord « Apps payantes » et les coordonnées bancaires ne
   sont **pas** nécessaires.
3. **Compte Expo** : sur l'ordinateur, `npx eas-cli@latest login` (le même compte que pour
   Android ; projet `dae894d1-…` déjà lié dans `app.json`).
4. **Le code à jour sur l'ordinateur, dans un clone neuf** (jamais le dossier `~/Assokit` s'il
   contient `config.php` : EAS envoie tout le dossier aux serveurs d'Expo, secrets compris) :

   ```bash
   git clone <adresse du dépôt> ~/assokit-build
   cd ~/assokit-build/mobile && npm ci
   npx expo-doctor
   ```

   `npm ci` installe exactement les versions du `package-lock.json` (React Native 0.86.3).
   EAS en a besoin en local pour lire les autorisations de l'app avant le build.
   `npx expo-doctor` doit afficher 21 contrôles sur 21. Il ne doit y avoir **ni dossier
   `mobile/ios` ni `mobile/android`** (sinon les supprimer) : EAS les utiliserait tels quels et
   ignorerait `app.json` (textes des autorisations, manifeste de confidentialité). Le clone a
   déjà été fait ? `cd ~/assokit-build && git pull && cd mobile && npm ci`.

## Étape 2 — Le build iOS (cloud EAS, pas besoin de Mac)

```bash
cd ~/assokit-build/mobile
npx eas-cli@latest build --platform ios --profile production
```

Questions posées au **premier** build, et réponses :

| Question d'EAS | Réponse |
|---|---|
| *Do you want to log in to your Apple account?* | **Yes**, puis identifiant Apple, mot de passe et code à 6 chiffres reçu sur l'iPhone |
| *Select a team* (si plusieurs) | L'équipe du compte Apple Developer d'Assokit |
| *Bundle identifier fr.assokit.app is not registered… register it?* (si posée) | **Yes** |
| *Generate a new Apple Distribution Certificate?* | **Yes** (EAS le garde) |
| *Generate a new Apple Provisioning Profile?* | **Yes** |
| *Would you like to set up Push Notifications for your project?* | **Yes** |
| *Generate a new Apple Push Notifications service key?* | **Yes** (clé APNs : sans elle, aucune notification n'arrive sur iPhone) |
| Version distante absente (*no remote version… set it from the local project?*) | **Yes** (numéro de build 1 ; EAS l'augmente ensuite seul) |

Le build dure en général 15 à 30 minutes (plus en file gratuite). Le terminal donne un lien
vers la page du build sur expo.dev, avec ses journaux. À la fin : « Build finished » et un
fichier `.ipa`.

Si une étape des notifications a été sautée :
`npx eas-cli@latest credentials --platform ios` › *Push Notifications* › configurer, puis
refaire le build. Sans clé APNs, aucune notification n'arrive sur iPhone, sans message
d'erreur à l'écran. Sur expo.dev › projet assokit › *Credentials*, laisser **« Enhanced push
security » désactivé** (sinon le serveur devrait envoyer un jeton d'accès Expo, à mettre dans
`config.php` du serveur, jamais dans le dépôt).

## Étape 3 — Créer la fiche de l'app dans App Store Connect (si elle n'existe pas)

À faire **après** le build de l'étape 2, qui a enregistré l'identifiant `fr.assokit.app`
chez Apple (sinon il n'apparaît pas dans la liste).

1. https://appstoreconnect.apple.com › **Apps** (*Mes apps*) › bouton **+** › **Nouvelle app**
   (*New App*).
2. Remplir :
   - **Plateformes** : iOS
   - **Nom** : `Assokit – Gestion asso & TPE` (voir `fiche-app-store.md` § 1 ; si le nom
     est refusé car déjà pris, `Assokit – Asso & TPE`)
   - **Langue principale** : Français (France)
   - **Identifiant de lot** (*Bundle ID*) : `fr.assokit.app`
   - **SKU** : `assokit-ios`
   - **Accès utilisateur** : Accès complet
3. **Créer**.
4. **Numéro de version.** App Store Connect crée la première version sous le numéro
   **1.0**, alors que le build porte **1.0.1** (`app.json › expo.version`, devenu
   `CFBundleShortVersionString`). Onglet **Distribution** › version en préparation (colonne
   de gauche) › champ **Version** : saisir `1.0.1`, puis **Enregistrer**. Sinon le build
   risque de ne pas être proposé dans « Ajouter un build » (étape 5.4). Si la fiche existait
   déjà (anciens builds TestFlight en 1.0.0), faire la même vérification sur la version en
   préparation.

## Étape 4 — Envoyer le build à Apple, puis le tester sur votre iPhone (TestFlight)

```bash
cd ~/assokit-build/mobile
npx eas-cli@latest submit --platform ios --latest
```

- Se connecter au compte Apple si demandé ; choisir l'app **Assokit** (`fr.assokit.app`) ;
  à la question *Generate a new App Store Connect API Key?* répondre **Yes** (EAS la garde
  pour les envois suivants).
- Apple « traite » ensuite le build : **5 à 30 minutes**. Un e-mail « has completed
  processing » arrive. Le build apparaît dans **App Store Connect › Apps › Assokit ›
  TestFlight**. Aucune question de chiffrement : la réponse est déjà dans l'app
  (`ITSAppUsesNonExemptEncryption = false`).

**Test interne** (sans validation d'Apple) :

1. **TestFlight › Tests internes** (*Internal Testing*) › **+** › nom du groupe : `Équipe`.
2. **Testeurs** › **+** › cocher votre propre compte (il doit figurer dans *Utilisateurs et
   accès*).
3. **Builds** › **+** › choisir le build.
4. Sur l'iPhone : installer l'app **TestFlight** depuis l'App Store, ouvrir l'invitation
   reçue par e-mail, **Installer**.

**À vérifier sur l'iPhone avant d'aller plus loin** (15 minutes) :

- [ ] **Écran d'accueil vert** : trois atouts (« Projets, adhérents & cotisations »,
      « Devis & factures », « Comptabilité analytique incluse »), « Se connecter » et
      « Créer l'espace de ma structure » (**pas** « Créer ma démo » sur iPhone).
      « Confidentialité » et « Conditions générales » s'ouvrent **dans l'app**, sans
      lien « Tarifs » ni « Essai gratuit » ; dans les Conditions générales, le § 4 s'appelle
      « Conditions commerciales » et ne parle ni de carte bancaire ni de Stripe, et le § 7
      contient la clause « tolérance zéro » ; « Retour » ramène à l'écran de connexion.
- [ ] **Écran de connexion** : en bas, « Pas encore d'espace ? Demander la création de mon
      espace ».
- [ ] **Demande d'espace** (« Créer l'espace de ma structure ») : la page dit « Validation par
      notre équipe sous 48 h » et « Un e-mail vous confirme l'activation… » ; **aucun** prix,
      « essai », « gratuit » ni abonnement ; bouton « Envoyer ma demande ». Après l'envoi :
      page « Demande envoyée » (pas de connexion), avec en bas « Vous ne souhaitez plus de cet
      espace ? Retirer ma demande », e-mail « Demande reçue — validation sous
      48 h » au demandeur, e-mail « 🔔 Demande d'espace à valider » chez vous. « Retour à la
      connexion » ramène à l'écran de connexion natif ; s'y connecter avec le compte demandé
      affiche « Votre espace est en cours de validation par notre équipe (48 h maximum)… »,
      avec dessous **« Retirer ma demande »**.
- [ ] **Retrait d'une demande** (règle 5.1.1 v) : toucher « Retirer ma demande » → la page
      « Retirer ma demande de création d'espace » s'ouvre **dans l'app** (en-tête de l'app,
      aucun prix ni « essai »). Un mauvais mot de passe → « Email ou mot de passe incorrect. » ;
      le bon mot de passe, la case cochée, « Retirer ma demande » → « Demande retirée » ;
      e-mail « Votre demande a été retirée » au demandeur ; chez vous, notification « Demande
      retirée par le demandeur : … », l'association apparaît « ↩ Retirée » dans le cockpit et
      ne compte plus dans « à valider » ; les boutons Valider / Refuser de l'e-mail d'alerte
      affichent « Demande retirée ». « Retour à la connexion » ramène à l'écran natif ; se
      reconnecter avec ce compte → « Email ou mot de passe incorrect. ».
      Facultatif : une seconde demande, refusée (bouton « Refuser » de l'e-mail) ; s'y connecter
      affiche « Demande non validée » avec « Retirer ma demande » : même retrait.
- [ ] **Connexion** avec `admin@demo-f.assokit.fr` / `DemoFormation2026!` : l'accueil
      ressemble à `captures-6.9/01-accueil.png` (bande vert foncé sous l'heure), la barre
      d'onglets reste au-dessus de la barre d'accueil de l'iPhone.
- [ ] **Notifications** : la demande d'autorisation arrive après l'écran d'accueil (plus en
      même temps que Face ID) ; l'accepter. Puis, depuis un ordinateur, se connecter
      sur le site avec `benevole@demo-f.assokit.fr` (même mot de passe) et écrire un
      message dans le canal « Général ». iPhone verrouillé, une notification doit arriver
      dans les 5 à 10 minutes. Refaire le test **app ouverte**, **app en arrière-plan** et
      **app complètement fermée** : toucher la notification ouvre le bon écran. Si rien
      n'arrive : vérifier la tâche Cron (étape 0, point 4), puis que la clé APNs existe
      (`npx eas-cli@latest credentials --platform ios`), puis `/home/pura7044/cron-push-erreurs.log`
      (« InvalidCredentials » = clé APNs absente ou révoquée).
- [ ] **Déconnexion** : toucher « Se déconnecter » (menu Plus) ; un nouveau message dans
      « Général » ne doit **plus** arriver sur ce téléphone.
- [ ] **Permission refusée** (Réglages iOS › Assokit › Notifications, désactiver) : l'app
      fonctionne normalement.
- [ ] **Face ID** : fermer complètement l'app, la rouvrir : Face ID est demandé (première
      fois : texte « Assokit utilise Face ID pour déverrouiller… »). Sur l'écran de
      connexion, le bouton « Se connecter avec Face ID » redemande lui aussi Face ID.
- [ ] **+ › Scanner une facture** : demande d'accès à l'appareil photo en français, photo,
      montants lus.
- [ ] **Plus › Paramètres › Changer le logo** (administrateur) : la première fois, iOS
      demande l'accès aux photos, en français (« Assokit accède à vos photos pour importer un
      logo ou une facture. »), puis le sélecteur s'ouvre. La demande vient de l'app elle-même
      (`requestMediaLibraryPermissionsAsync`, appelé avant `launchImageLibraryAsync` dans
      `uploadLogo` et dans le scan depuis la galerie) : sans cet appel, le sélecteur d'iOS 14+
      ne demanderait rien.
- [ ] **Plus › Paramètres** : carte « Votre formule » avec le nom de la formule et ses
      limites, **sans prix, sans bouton ni lien** ; rien sur un « Essai » ; rubrique
      **Fonctions IA** avec un interrupteur et la phrase qui nomme Anthropic. Tout en bas, la
      ligne grise commence par `v1.0.1 (` et contient `2026-12-ota` : c'est bien
      le code de ce build. Au-dessus : « Version 1.0.1 » et le bouton « Rechercher une mise à jour ».
- [ ] **Première fonction IA** (Factures › « Analyser via IA », ou + › Scanner une facture) :
      la fenêtre **« Fonctions IA »** nomme Anthropic (États-Unis), avec « Refuser » et
      « Accepter ». Refuser : les boutons IA passent en gris, un appui explique comment les
      réactiver ; l'interrupteur des Paramètres les réactive. Le choix reste enregistré pour
      ce compte jusqu'à la remise à zéro de minuit de la démo.
- [ ] **Plus › Messages › Général** : **appui long** sur le message d'une autre personne →
      « Signaler ce message », « Masquer les messages de … », et, pour l'administrateur,
      « Supprimer le message ». Signaler : message de confirmation, puis le ticket
      « Signalement d'un message — #Général » apparaît dans Plus › Support (et chez vous,
      côté support). Masquer : ses messages disparaissent, un bandeau « N messages masqués ·
      Réafficher » permet de revenir en arrière.
- [ ] **Export FEC** (Plus › ouvrir une page Comptabilité du site › « Export FEC ») : la
      feuille de partage s'ouvre avec un fichier `FEC_….txt` ; « Enregistrer dans Fichiers »
      fonctionne. Même chose pour un export Excel (Clients › Export Excel).
- [ ] **Appui long sur une image** d'une page web (logo dans une facture, QR code) ›
      *Enregistrer dans Photos* : demande d'autorisation en français, **pas de plantage**.
- [ ] **Plus › Paramètres** tout en bas : « Supprimer mon compte (RGPD) » grisé avec la
      raison (seule administratrice). Avec `membre@demo-f.assokit.fr` : le bouton s'ouvre,
      la dernière étape affiche le message de compte de démonstration protégé.
- [ ] Aucun écran ne montre un prix d'Assokit, un essai, un compte à rebours, un bouton
      d'abonnement ou le bandeau « Activer mon abonnement » (le **nom** de la formule, sans
      prix, est permis). Ouvrir dans l'app une page du site (tableau de bord, Paramètres du
      site) : pas de bandeau ni de « Passer à Pro ».
- [ ] **Langue** : dans l'app TestFlight, sur la page d'Assokit, la langue indiquée (si la
      rubrique est affichée) doit être le français ; après publication, la fiche App Store
      doit indiquer « Langues : Français » (`CFBundleLocalizations` = `fr`, voir
      `conformite-ios.md` § A2). Sinon, le signaler avant la soumission suivante.

Si un écran diffère des captures, refaire la capture concernée sur l'iPhone (voir
`README-visuels.md`).

## Étape 5 — Remplir App Store Connect, rubrique par rubrique

Dans **App Store Connect › Apps › Assokit**.

### 5.1 Informations sur l'app (*App Information*, menu de gauche, rubrique Général)

- **Nom**, **Sous-titre** : `fiche-app-store.md` § 1 et 2.
- **Catégorie** : principale **Économie et entreprise**, secondaire **Productivité**.
- **Droits sur le contenu** : **Non** (`age-et-revue.md` § 3).
- **Classification par âge** : **Modifier**, réponses de `age-et-revue.md` § 1.
- **Digital Services Act** : déclarer le statut de **professionnel**, avec des coordonnées
  professionnelles vérifiées (`age-et-revue.md` § 5). Sans cela, l'app ne peut pas être
  distribuée dans l'Union européenne.
- **Enregistrer**.

### 5.2 Tarifs et disponibilité (*Pricing and Availability*)

- **Prix** : **0 (Gratuit)**.
- **Disponibilité** : **France** recommandé (l'app est en français, pensée pour la loi 1901,
  la facturation et la comptabilité françaises ; les départements et régions d'outre-mer
  font partie de la boutique France). Tous les pays sont possibles, mais sans intérêt
  aujourd'hui.
- **Achats intégrés** (*In-App Purchases*, menu Monétisation) : n'en déclarer **aucun**.
- **Mac avec puce Apple** et **Apple Vision Pro** : **décocher** (l'app n'y a pas été testée ;
  Face ID et l'appareil photo n'y fonctionnent pas de la même façon).
- **Enregistrer**.

### 5.3 Confidentialité de l'app (*App Privacy*)

- **URL de la politique de confidentialité** : `https://assokit.fr/confidentialite`.
- **Commencer** et suivre `confidentialite-app.md` (16 types de données, aucun suivi), puis
  **Publier**.

### 5.4 Page de la version (*onglet Distribution › iOS 1.0.1*)

Dans l'ordre de la page :

1. **Aperçus et captures d'écran › iPhone › 6,9"** : glisser
   `captures-6.9/01-accueil.png` … `08-coach-ia.png` dans l'ordre (ou la série
   `captures-6.9-sans-legende/`, pas les deux). Rien pour l'iPad.
2. **Texte promotionnel**, **Description**, **Mots-clés** : `fiche-app-store.md` § 3 à 5.
3. **URL d'assistance** : `https://assokit.fr/contact`. **URL marketing** : laisser vide
   (`fiche-app-store.md` § 6).
4. **Build** : vérifier d'abord que le champ **Version** vaut `1.0.1` (étape 3, point 4),
   puis **+** (ou *Ajouter un build*) › choisir **1.0.1 (46)** (le build 45 se ferme au lancement
   sous iOS 27 : ne jamais le choisir ; le faire expirer dans TestFlight) › **Terminé**.
5. **Informations générales** : **Copyright** `2026 Raphaël Badr Pujol-Siwane` (titulaire des droits ; le vendeur affiché est le titulaire du compte Apple qui publie)
   (`fiche-app-store.md` § 8). L'icône vient du build, rien à importer.
6. **Informations pour la vérification de l'app** : connexion requise, identifiant, mot de
   passe, coordonnées et **Notes** en anglais : copier-coller depuis `age-et-revue.md` § 6
   (notes mises à jour le 03/12/2026 ; remplacer les coordonnées entre crochets par les
   vraies). Ne pas invoquer la règle 3.1.3(b).
7. **Publication de la version** (*Version Release*) : **Publier manuellement cette
   version** pour la première fois (vous choisissez le jour, après un dernier contrôle) ;
   « automatiquement » conviendra pour les suivantes.
8. **Enregistrer** (en haut à droite).

## Étape 6 — Soumettre

1. En haut de la page de version : **Ajouter pour vérification** (*Add for Review*).
2. App Store Connect liste ce qui manque éventuellement ; corriger, puis **Soumettre pour
   vérification** (*Submit to App Review*).
3. Statuts successifs : *En attente de vérification* → *En cours de vérification* →
   *En attente de publication par le développeur* (publication manuelle) ou *Prêt à la
   distribution*.
4. Délai habituel : **24 à 48 heures** (souvent moins). Apple écrit à l'adresse du compte à
   chaque changement.

## Étape 7 — Si Apple refuse

1. **App Store Connect › Apps › Assokit** : le message d'Apple est dans la rubrique **App
   Review** (Centre de résolution, *Resolution Center*). Il cite une règle (« Guideline
   3.1.1 », « 5.1.1(v) »…) et souvent une capture.
2. Répondre **en anglais**, poliment, factuellement, dans ce même fil. Modèles plus bas.
3. Selon la cause :
   - **problème côté serveur** (texte d'une page, compte de démo) : corriger, `git pull` sur
     O2Switch, répondre « fixed on our server », sans nouveau build ;
   - **problème dans `App.js`** : corriger, puis **nouveau build** (étapes 2 et 4) et
     choisir ce build dans la page de version. Une mise à jour OTA ne suffit pas pour la
     revue : l'app télécharge la mise à jour au lancement mais ne l'applique qu'au
     lancement suivant (`fallbackToCacheTimeout: 0`), l'examinateur ne la verrait pas ;
   - **réglage natif** (`app.json`) : nouveau build obligatoire.
4. Puis **Soumettre à nouveau** (*Resubmit*). En cas de désaccord persistant : formulaire
   d'appel à l'*App Review Board* (lien dans le message de refus).

**Modèles de réponse (anglais)**

*3.1.1 / 3.1.3 (achats)*

```
Thank you for your review. Assokit is a free companion app for the organisations
(associations and small businesses) that use our web service. Nothing can be bought
in the app: it shows no price, no trial status, no purchase or upgrade button and no
link to a purchase page. It only shows the name of the organisation's current plan and
its limits, read-only; plans are chosen and paid for on the web by the organisation. A new organisation can only send an account request from
the app; our team reviews it within 48 hours, nothing is active before approval, and
no trial or paid period starts in the app.
Organisations arrange their Assokit plan with us outside the app, which we understand
is allowed for free stand-alone companion apps (3.1.3(f)) and services sold to
organisations (3.1.3(c)). Could you tell us which screen looked like a purchase flow?
We will remove it right away.
```

*5.1.1(v) (suppression de compte)*

```
Account deletion is in the app: Plus > Paramètres > "Supprimer mon compte (RGPD)" at the
bottom of the screen > password > "Supprimer définitivement". Personal data is
anonymised immediately and the user is signed out.
An account request made in the app that is still pending (or was refused) can be
withdrawn in the app too: "Retirer ma demande" (Withdraw my request) > e-mail, password,
confirmation box. The link is on the "Demande envoyée" page shown after the request,
under the "en cours de validation" message shown when signing in with the request's
e-mail and password, and, after a refusal, on the "Demande non validée" screen shown at
sign-in. The account is deleted and the data sent with the request is erased at once.
The admin demo account is the organisation's only administrator, so the button is
disabled with the reason shown. The member demo account membre@demo-f.assokit.fr
(password DemoFormation2026!) shows the whole flow, but its last step is disabled
because the account is shared by reviewers. On a real account, the deletion is
immediate.
```

*1.2 (contenus des utilisateurs)*

```
Team messages are private to one organisation. In Plus > Messages, long-press any
message: "Signaler ce message" reports it to our team (it opens a support ticket we
review), "Masquer les messages de ..." hides everything that person writes, and an
administrator can delete any message. Administrators can also deactivate or remove a
member. Our terms (section 7) have a zero-tolerance policy for objectionable content
and abusive users: every report is reviewed within 24 hours, offending content is
removed and its author can be excluded.
```

*5.1.2(i) (IA)*

```
Before any content is sent to our AI provider, the app shows a consent prompt that
names Anthropic (United States) and what is sent; nothing is sent if the user refuses,
and the AI buttons are then disabled. The choice can be changed at any time in
Plus > Paramètres > Fonctions IA. Our server also refuses AI requests from the app
without this consent.
```

*4.2 (fonctionnalités minimales)*

```
Most of Assokit is built with native screens: home dashboard, projects with steps and
budget, members, invoices with creation and AI analysis, quotes, clients, statistics,
calendar, membership fees, grants, team messaging, a shared mailbox sorted by AI,
notifications, settings, support, a quick "+" creation menu, invoice scanning with the
camera, Face ID unlock and push notifications. The web view is only used for advanced
features.
```

*2.1 (connexion impossible)* : vérifier d'abord que la démo répond (étape 0, point 3) ;
après 10 erreurs de mot de passe, l'adresse IP de l'examinateur est bloquée 15 minutes.

```
We have checked the demo account again and it works: admin@demo-f.assokit.fr /
DemoFormation2026! (please mind the capital D and F and the final "!"). After ten failed
attempts our server pauses sign-in from the same network for 15 minutes; please try
again after that delay.
```

## Étape 8 — Publication

Statut *En attente de publication par le développeur* : page de version › **Publier cette
version**. L'app apparaît sur l'App Store en quelques heures (jusqu'à 24 h selon les pays).
Lien public : App Store Connect › *Informations sur l'app* › *Afficher sur l'App Store*.

---

## Étape 9 — Après la publication : Android et iPhone sur la même base

Le passage à React Native 0.86.3 (`conformite-ios.md` § A4) est un changement natif. Des
binaires **1.0.0** ont déjà été distribués (TestFlight, et peut-être un test interne Android),
compilés avec une version antérieure de React Native. Avec `runtimeVersion: appVersion`, un
binaire 1.0.0 **accepterait** une mise à jour OTA compilée pour 1.0.0 avec le JavaScript de
0.86.3 : JavaScript et code natif ne correspondraient plus, ce qui peut faire planter l'app ou
la ramener au code embarqué. C'est pourquoi `app.json › expo.version` est passé à **1.0.1** le
18/10/2026 : les builds 1.0.1 (iPhone **et** Android) ont leur propre version d'exécution, et
les anciens binaires 1.0.0 ne reçoivent plus aucune mise à jour OTA nouvelle (ils gardent la
dernière reçue). Remplacer ces anciens builds de test par les builds 1.0.1. Le build Android
de production doit lui aussi être fait **depuis ce même état du dépôt** (voir
`../google-play/publication-android.md`).

## Étape 10 — Les mises à jour

### Mettre à jour l'app sans repasser par Apple/Google

**Changement de JavaScript seulement** (écrans, textes, corrections) : pas de build, pas de
nouvel examen. Une seule commande, sur votre ordinateur :

```bash
cd ~/assokit-build/mobile && git pull && npx eas-cli@latest update --channel production --platform all --message "Ce qui change"
```

(Si `package.json` a changé depuis la dernière fois : `npm ci` juste avant.)

**Ce que voient les utilisateurs (iPhone et Android).** À l'ouverture suivante, l'app vérifie
pendant l'écran de lancement (4 s au plus) et s'ouvre directement sur la nouvelle version :
un seul lancement, pas besoin de la fermer deux fois. Réseau lent ou absent : l'app s'ouvre
normalement et la mise à jour s'installe au prochain moment sûr (retour dans l'app après 5 min
d'absence, rien en cours de saisie : bref écran « Mise à jour d'Assokit… »), ou quand
l'utilisateur touche la bannière « Nouvelle version prête · Mettre à jour ». Ce rechargement ne
redemande pas Face ID et rouvre le même onglet. Au démarrage à froid, Face ID est demandé
comme toujours.

**Part en OTA** : tout le JavaScript (`App.js`, `ota.js`), les textes, les écrans, les couleurs,
les images utilisées par le code.

**Exige un nouveau build** (et un nouvel examen Apple/Google) : un nouveau module natif
(`npm install` d'un paquet `expo-…` ou `react-native-…`), une permission ou son texte (Face ID,
appareil photo, photos), l'icône, l'écran de lancement, tout ce qui est natif dans `app.json`
(`ios`, `android`, `plugins`, `updates`, `version`), une mise à jour d'Expo ou de React Native.
Dans ce cas, passer d'abord `app.json › expo.version` à `1.0.2`.

**Pourquoi `1.0.2` ?** `runtimeVersion` suit la version de l'app (`appVersion`) : une mise à jour
publiée depuis le dépôt en `1.0.1` n'atteint que les apps `1.0.1`. Un JavaScript qui
appellerait du code natif absent ne peut donc jamais arriver sur un ancien binaire.

**Règle Apple 2.5.2 / 3.3.1** (Google applique la même) : l'OTA sert à corriger et à améliorer.
Jamais changer la finalité de l'app, ajouter un service ou des achats, ni rien qui contournerait
l'examen. Dans le doute : nouveau build, soumis à l'examen.

**Vérifier** : fermer puis rouvrir l'app › Plus › Paramètres, tout en bas : « Version 1.0.1 · mise
à jour du <date> » et un code de 8 caractères (identique à celui d'expo.dev › projet assokit ›
Updates). Le bouton « Rechercher une mise à jour » force la vérification (« Vous avez la dernière
version » sinon).

**Revenir en arrière** si une mise à jour pose problème :

```bash
npx eas-cli@latest update:republish --branch production   # republier une mise à jour précédente (choisir dans la liste)
npx eas-cli@latest update:rollback                         # ou revenir à la version contenue dans le build
```

Si l'app plante au démarrage après une mise à jour, le téléphone revient tout seul à la version
précédente, et Assokit ne retente jamais la même mise à jour en boucle.

Réglage technique (`app.json › updates`) : `checkAutomatically: "NEVER"`. C'est le code de l'app
qui vérifie et télécharge (démarrage, retour au premier plan, bouton) : un seul téléchargement à
la fois. Ce réglage prend effet au prochain build ; les builds 1.0.1 déjà installés reçoivent
quand même cette logique par OTA.

### Changement natif : nouvelle version

**Changement natif** (`app.json › ios` ou `android`, autorisations, nouveau module, icône,
écran de lancement, mise à jour d'Expo ou de React Native) : l'OTA n'y suffit pas.

1. `app.json › expo.version` : passer à la version suivante, `1.0.2` (la version
   d'exécution suit la version : les anciens binaires ne recevront pas un JavaScript qui
   appellerait du code natif absent).
2. `npx eas-cli@latest build --platform ios --profile production` puis
   `npx eas-cli@latest submit --platform ios --latest` (idem Android).
3. App Store Connect › Apps › Assokit › **+** à côté de « iOS » › **Nouvelle version** `1.0.2` ›
   remplir « Nouveautés » (`fiche-app-store.md` § 9), choisir le build › **Ajouter pour
   vérification**.

Le **texte promotionnel** et la rubrique **Confidentialité de l'app** se modifient à tout
moment sans nouvelle version.
