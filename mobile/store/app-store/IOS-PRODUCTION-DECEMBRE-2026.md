# Assokit sur iPhone — la marche à suivre (décembre 2026)

Une page, dans l'ordre. Pas besoin de Mac : l'app est fabriquée sur les serveurs d'Expo.
Détails et captures : `publication-ios.md`. Notes pour Apple : `age-et-revue.md` § 6.

## 1. Avant de commencer (une fois)

- [ ] Compte **Apple Developer** actif (developer.apple.com › Membership).
- [ ] **App Store Connect › Business** : accepter les accords en attente. App gratuite :
      pas besoin de coordonnées bancaires.
- [ ] Compte **Expo** (expo.dev), le même que pour Android.
- [ ] Sur votre ordinateur : **Node.js** version LTS (nodejs.org) et **Git**.

## 2. Le serveur (O2Switch)

- [ ] En SSH, dans le dossier du site : `git pull`.
- [ ] cPanel › **Tâches Cron** : cette ligne existe, sinon l'ajouter :
      `*/5 * * * * /usr/local/bin/php /home/pura7044/public_html/cron-push-notifications.php >/dev/null 2>>/home/pura7044/cron-push-erreurs.log`
      Les erreurs (dont « InvalidCredentials » = clé Apple manquante) vont dans le fichier
      `/home/pura7044/cron-push-erreurs.log`.
- [ ] Sur le site, avec `admin@demo-f.assokit.fr` / `DemoFormation2026!` : DEMO F n'est
      **pas en essai**, et Boîte mail, Coach IA et Copilote ne sont **pas grisés**.
- [ ] En SSH : `php seed-demo-formation.php --verifier` affiche les 5 comptes OK et
      « Démo opérationnelle » ; `tail -50 cron-demo-reset.log` montre « DEMO F régénérée »
      pour la nuit dernière.
- [x] **Heure de remise à zéro de DEMO F** : cron `cron-demo-reset.php` réglé sur **`0 7 * * *`**
      (7 h Paris = 22 h Californie) le 05/12/2026 ; les notes Apple et Google le disent déjà.
      Ne lancez jamais de remise à zéro à la main pendant l'examen.
- [ ] **Démo protégée** (correctif de décembre en ligne) : sur le site, connecté en
      `admin@demo-f.assokit.fr`, ouvrir `https://assokit.fr/abonnement` doit renvoyer au
      tableau de bord. Les envois de résiliation ou de suppression de l'association sont
      refusés pour toutes les démos : DEMO F ne peut plus être fermée par un visiteur.
- [ ] **Cloudflare** (si le site passe par Cloudflare) : aucun blocage par pays, ni « Bot
      Fight Mode », ni défi JavaScript sur `/connexion`, `/signup`, `/retirer-demande` et
      `/api/*`. Les évaluateurs sont aux États-Unis et l'app ne sait pas passer un défi.

> **Compte Apple : l'ANCIEN compte** (celui qui a déjà la fiche et le build TestFlight
> `fr.assokit.app`). Au premier build, choisissez **son équipe**, pas FOCUS POINT AGENCY :
> `fr.assokit.app` n'est pas disponible pour FOCUS POINT AGENCY. Le transfert vers FOCUS POINT
> AGENCY se fera après la première publication (section 9).

> **iOS 27 (corrigé le 10/12/2026)** : le build 1.0.1 (45), fait avec Xcode 27, se fermait au
> lancement (« UIScene life cycle is required »). Correctif officiel d'Expo : expo 57.0.34 et
> `expo-build-properties` avec `ios.enableSceneSupport: true` (app.json). Il faut un **nouveau
> build** iOS (et Android, mêmes dépendances natives) : une mise à jour à distance ne suffit pas.

## 3. Fabriquer l'app (sur votre ordinateur)

Toujours dans un **dossier neuf**, jamais dans votre dossier qui contient `config.php`.
Tapez, ligne par ligne :

```bash
git clone -b claude/new-session-36m7pw https://github.com/RaphBadr91/Assokit.git ~/assokit-build
cd ~/assokit-build/mobile
npm ci
npx expo-doctor
npx eas-cli@latest login
npx eas-cli@latest build --platform ios --profile production
```

- `expo-doctor` doit afficher **21/21**.
- Il ne doit pas y avoir de dossier `ios` ni `android` dans `mobile` (sinon les supprimer).

Réponses aux questions d'EAS :

| Question | Réponse |
|---|---|
| Log in to your Apple account? | **Yes**, puis identifiant Apple, mot de passe, code reçu sur l'iPhone |
| Select a team | l'équipe Apple d'Assokit |
| Register bundle identifier fr.assokit.app? | **Yes** |
| Generate a new Apple Distribution Certificate? | **Yes** |
| Generate a new Apple Provisioning Profile? | **Yes** |
| Set up Push Notifications for your project? | **Yes** |
| Generate a new Apple Push Notifications service key? | **Yes** (sans cette clé, aucune notification sur iPhone) |
| Set the remote version from the local project? | **Yes** |

Compter 15 à 30 minutes. Puis envoyer l'app à Apple :

```bash
npx eas-cli@latest submit --platform ios --latest
```

Répondre **Yes** à « Generate a new App Store Connect API Key? ».
Sur expo.dev › Credentials : laisser **« Enhanced push security » désactivé**.

## 4. App Store Connect (appstoreconnect.apple.com › Apps › Assokit)

- [ ] Créer l'app si besoin : bundle `fr.assokit.app`, SKU `assokit-ios`, français.
- [ ] Champ **Version** : `1.0.1`.
- [ ] **Fiche** : textes de `fiche-app-store.md`. Ni prix, ni « essai », ni « abonnement ».
- [ ] **Captures** : celles du dossier `captures-6.9/` (8 images, dans l'ordre).
- [ ] **Confidentialité** : URL `https://assokit.fr/confidentialite`, puis les réponses de
      `confidentialite-app.md`.
- [ ] **Achats intégrés** : aucun.
- [ ] **Digital Services Act** : professionnel, coordonnées du titulaire du compte Apple
      utilisé (l'ancien compte, celui du build TestFlight).
- [ ] **Informations pour la vérification** : compte `admin@demo-f.assokit.fr` /
      `DemoFormation2026!`, vos vraies coordonnées (pas celles entre crochets), et les
      **notes en anglais** de `age-et-revue.md` § 6, copiées telles quelles.
      **Ne donnez pas `apple.review@assokit.fr`** : gardez `admin@demo-f`, dont les données
      sont remplies et remises à zéro chaque jour.

## 5. TestFlight

- [ ] Attendre l'e-mail d'Apple « has completed processing » (5 à 30 minutes).
- [ ] TestFlight › Tests internes › groupe `Équipe` › vous ajouter › ajouter le build.
- [ ] Sur l'iPhone : app **TestFlight**, ouvrir l'invitation, **Installer**.

## 6. Tester sur l'iPhone

- [ ] Se connecter avec le compte de démo. Accepter les notifications.
- [ ] Plus › Paramètres : « Version 1.0.1 », le bouton « Rechercher une mise à jour » (réponse
      « Vous avez la dernière version »), et la ligne grise du bas contient `2026-12-ota`. La carte
      « Votre formule » n'a ni prix ni bouton.
- [ ] Aucun prix, aucun « essai », aucun « Activer mon abonnement » nulle part.
- [ ] **Notification** : sur un ordinateur, se connecter au site avec
      `benevole@demo-f.assokit.fr`, écrire dans le canal « Général ». La notification
      arrive en 5 à 10 minutes. Essayer app ouverte, app en arrière-plan, app fermée :
      toucher la notification ouvre le bon écran.
- [ ] Se déconnecter de l'app : un nouveau message n'arrive plus sur ce téléphone.
- [ ] Fermer l'app, la rouvrir : Face ID est demandé.
- [ ] Rien n'arrive ? Vérifier la tâche Cron (point 2), puis
      `npx eas-cli@latest credentials --platform ios` (une clé Push doit exister).

## 7. Envoyer à Apple

- [ ] Page de la version › **Build** › choisir le build testé.
- [ ] **Publier manuellement cette version**.
- [ ] **Ajouter pour vérification** › **Soumettre pour vérification**.
- [ ] Juste avant : se connecter dans l'app avec `admin@` puis `membre@demo-f.assokit.fr`.
      Éviter d'envoyer dans l'heure qui précède la remise à zéro de la démo.
- [ ] Pendant l'examen : répondre sous 48 h aux e-mails « Demande d'espace à valider »
      (un évaluateur peut essayer le formulaire, puis « Retirer ma demande »).
- [ ] Réponse en 24 à 48 heures. En cas de refus : `publication-ios.md`, étape 7.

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

## 9. Plus tard : transférer l'app vers FOCUS POINT AGENCY

Apple ne transfère une app qu'après **au moins une version publiée** sur l'App Store.
Conditions et étapes :
- [ ] La version 1.0.1 est en ligne sur l'App Store.
- [ ] Ancien compte : TestFlight arrêté (testeurs et builds retirés, « Informations de test »
      vidées), aucune version en cours d'examen, accords à jour des deux côtés.
- [ ] Ancien compte (rôle Titulaire du compte) : App Store Connect › Apps › Assokit ›
      Informations sur l'app › **Transférer l'app** › identifiant d'équipe de FOCUS POINT
      AGENCY : `3TQQRQ35QZ` et l'identifiant Apple de son Titulaire.
- [ ] FOCUS POINT AGENCY accepte le transfert (sous 60 jours) dans App Store Connect.
- [ ] Ensuite : `npx eas-cli@latest credentials --platform ios` sur le compte FOCUS POINT AGENCY
      (nouveau certificat de distribution, nouveau profil, **nouvelle clé de notifications** :
      sans elle, plus aucune notification iPhone), puis un nouveau build et un envoi.
      L'identifiant `fr.assokit.app`, les avis et les utilisateurs suivent l'app.

