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

## 3. Fabriquer l'app (sur votre ordinateur)

Toujours dans un **dossier neuf**, jamais dans votre dossier qui contient `config.php`.
Tapez, ligne par ligne :

```bash
git clone <adresse de votre dépôt> ~/assokit-build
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
- [ ] **Digital Services Act** : professionnel, coordonnées de FOCUS POINT AGENCY.
- [ ] **Informations pour la vérification** : compte `admin@demo-f.assokit.fr` /
      `DemoFormation2026!`, vos vraies coordonnées (pas celles entre crochets), et les
      **notes en anglais** de `age-et-revue.md` § 6, copiées telles quelles.

## 5. TestFlight

- [ ] Attendre l'e-mail d'Apple « has completed processing » (5 à 30 minutes).
- [ ] TestFlight › Tests internes › groupe `Équipe` › vous ajouter › ajouter le build.
- [ ] Sur l'iPhone : app **TestFlight**, ouvrir l'invitation, **Installer**.

## 6. Tester sur l'iPhone

- [ ] Se connecter avec le compte de démo. Accepter les notifications.
- [ ] Plus › Paramètres : la ligne grise du bas contient `2026-12-ios-prod`. La carte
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
- [ ] Réponse en 24 à 48 heures. En cas de refus : `publication-ios.md`, étape 7.
