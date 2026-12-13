# Assokit sur Android — la marche à suivre (décembre 2026)

Une page, dans l'ordre. L'app est fabriquée sur les serveurs d'Expo (pas besoin d'Android Studio).
Détails et captures : `publication-android.md`. Textes à coller : `contenu-de-l-application.md`,
`securite-des-donnees.md`, `fiche-google-play.md`. Version iPhone : `../app-store/IOS-PRODUCTION-DECEMBRE-2026.md`.

## 1. Avant de commencer (une fois)

- [ ] **Compte Play Console** (play.google.com/console, 25 $ une fois). **Organisation** (numéro
      D-U-N-S de RBPS, gratuit, quelques jours) : pas de test fermé obligatoire. **Personnel** :
      il faudra **12 testeurs inscrits pendant 14 jours d'affilée** avant la production (point 6).
- [ ] Terminer toutes les vérifications du compte (identité, téléphone, appareil Android).
- [ ] **Clé de notifications Android** : console.firebase.google.com › projet `assokit-ddca2` ›
      Paramètres › Comptes de service › **Générer une nouvelle clé privée** (fichier JSON, hors de
      git). Puis `npx eas-cli@latest credentials` › Android › production › Google Service Account ›
      **Push Notifications (FCM V1)** › Upload. Sans elle, **aucune notification n'arrive**.

## 2. Le serveur (O2Switch), avant tout envoi à Google

- [ ] En SSH, dans le dossier du site : `git pull`. Les correctifs « examinateurs » doivent être en
      ligne : l'examinateur teste l'app contre le vrai serveur (dont le signalement des messages).
- [ ] Sans être connecté : `https://assokit.fr/suppression-compte` et `/confidentialite` s'affichent.
- [ ] `php seed-demo-formation.php --verifier` affiche les 5 comptes OK et « Démo opérationnelle » ;
      `tail -50 cron-demo-reset.log` montre « DEMO F régénérée » pour la nuit dernière.
- [x] **Heure de remise à zéro de la démo** : cron `cron-demo-reset.php` réglé sur **`0 7 * * *`**
      (22 h en Californie) le 05/12/2026 ; les notes Apple et Google le disent déjà.
- [ ] **Démo protégée** : connecté au site en `admin@demo-f.assokit.fr`, `/abonnement` renvoie au
      tableau de bord ; la démo ne peut plus être résiliée ni supprimée par un visiteur.
- [ ] phpMyAdmin : `SELECT slug,limit_adherents,limit_managers FROM asso_plans WHERE slug='pro-essai'`
      donne **500 / 10** (sinon un examinateur qui crée son espace ne peut ajouter personne).
- [ ] **Cloudflare** (si utilisé) : ni blocage par pays, ni « Bot Fight Mode », ni défi JavaScript
      sur `/connexion`, `/signup` et `/api/*`. Les examinateurs sont aux États-Unis.

## 3. Fabriquer l'app (sur votre ordinateur, dans un dossier neuf)

```bash
git clone -b claude/new-session-36m7pw https://github.com/RaphBadr91/Assokit.git ~/assokit-build
cd ~/assokit-build/mobile
npm ci
npx expo-doctor
npx eas-cli@latest build --platform android --profile production
```

- Premier build : « Generate a new Android Keystore? » → **Yes** (ne jamais la supprimer d'Expo).
- Ce build contient déjà la permission « par-dessus les autres applis » **bloquée** et la petite
  **icône de notification** (carré Assokit blanc, teinte verte) : rien à faire.
- Télécharger le `.aab` : expo.dev › projet assokit › Builds › Android › **Download**.
- **Uniquement un `.aab` fabriqué après le 10/12/2026** (mise à jour Expo 57.0.34) : les plus
  anciens ne doivent être ni importés ni promus.

## 4. Play Console › Créer l'application, puis « Contenu de l'application »

- [ ] Nom `Assokit – Gestion asso & TPE`, Français (France), **Application**, **Gratuite**.
- [ ] **Accès à l'application** : « Tout ou partie des fonctionnalités sont soumises à des
      restrictions » ; **trois** jeux d'identifiants à copier depuis `../ACCES-EVALUATEURS.txt`
      (administrateur, membre, et l'information sur l'espace réservé à l'équipe Assokit ; plus un
      quatrième, le compte collectivité, seulement une fois ce compte créé en production), mot de
      passe `DemoFormation2026!`. Mêmes identifiants admin dans **Tester et publier ›
      Rapport de pré-lancement › Paramètres**.
- [ ] **Annonces** : Non. **Identifiant publicitaire** : Non.
- [ ] **Classification (IARC)** : « Utilitaire, productivité, communication ou autre » ; interaction
      entre utilisateurs : Oui ; achat de biens numériques : Non ; le reste : Non (§ 5).
- [ ] **Public cible** : 18 ans et plus seulement ; attire les enfants : Non.
- [ ] **Sécurité des données** : `securite-des-donnees.md` case par case. **Adresse** et **Numéro de
      téléphone** : **Obligatoire** (exigés à l'inscription). URL de suppression :
      `https://assokit.fr/suppression-compte`. Chiffré en transit : Oui. Partage : Non.
- [ ] Confidentialité `https://assokit.fr/confidentialite` ; fonctions financières, santé,
      gouvernement, actualités, COVID-19 : non / aucune.
- [ ] **Fiche** : textes de `fiche-google-play.md`, `icon-512.png`, `feature-graphic-1024x500.png`,
      **une seule** des deux séries de 8 captures, catégorie **Entreprise**, `contact@assokit.fr`.

## 5. Test interne (premier `.aab` envoyé à la main)

- [ ] Tester et publier › Test interne › liste « Équipe Assokit » (votre Gmail) › Créer une release ›
      **clé de signature générée par Google** › importer le `.aab` › déployer.
- [ ] Sur le téléphone : connexion `admin@` puis `membre@demo-f.assokit.fr` ; aucun prix nulle part ;
      une notification arrive avec le carré Assokit dans la barre d'état ; avec `membre@`, Plus ›
      Paramètres › « Supprimer mon compte (RGPD) » affiche « Compte de démonstration partagé… ».

## 6. Test fermé (compte personnel seulement)

- [ ] Piste Alpha, France, 15 à 20 testeurs (Gmail ou groupe Google), « Envoyer pour examen ».
- [ ] 14 jours avec au moins 12 inscrits, puis Tableau de bord › **Demander l'accès à la production**.

## 7. Production

- [ ] Pays : France (en option Belgique, Suisse, Luxembourg, Monaco). **Publication gérée** activée.
- [ ] Juste avant : se connecter dans l'app avec les deux comptes de démo. Ne pas envoyer dans
      l'heure qui précède la remise à zéro. Pendant l'examen, ne jamais la lancer à la main.
- [ ] Release › le `.aab` d'après le 10/12/2026 (versionCode le plus élevé ; « Promouvoir » seulement
      si la release de test contient ce `.aab`) › **Envoyer pour examen**.

Sur Android, le bouton « Créer mon espace » crée un vrai espace en essai de 14 jours
(ensuite accès limité, aucun achat dans l'app).

## 8. Mettre à jour l'app sans repasser par Apple/Google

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
