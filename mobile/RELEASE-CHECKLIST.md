# Assokit Mobile — Checklist de mise en ligne (App Store + Google Play)

Application Expo SDK 57 / React Native 0.86 · bundle iOS `fr.assokit.mobile`, package Android `fr.assokit.app` · EAS project `dae894d1-…`.
Ce document liste tout ce qui reste à faire pour publier. ✅ = déjà en place · ⏳ = à faire.

---

> **Mise en production iOS (décembre 2026)** : suivre la page courte
> [`store/app-store/IOS-PRODUCTION-DECEMBRE-2026.md`](store/app-store/IOS-PRODUCTION-DECEMBRE-2026.md),
> puis le guide détaillé `store/app-store/publication-ios.md`. Ils remplacent les commandes
> ci-dessous en cas de différence.
>
> **Mise en production Android (décembre 2026)** : page courte
> [`store/google-play/ANDROID-PRODUCTION-DECEMBRE-2026.md`](store/google-play/ANDROID-PRODUCTION-DECEMBRE-2026.md),
> puis `store/google-play/publication-android.md`.

## 🚀 0. Envoyer une version sur TestFlight (le plus court chemin)

**Toujours depuis un clone neuf du dépôt**, jamais depuis le dossier du serveur ou un dossier
qui contient `config.php` (EAS envoie tout le dossier à Expo, voir `.easignore`), et sans
dossier `mobile/ios` ni `mobile/android` :

```bash
git clone <adresse du dépôt> ~/assokit-build
cd ~/assokit-build/mobile
npm ci                      # versions exactes du package-lock.json
npx expo-doctor             # doit afficher 21/21
npx eas-cli@latest login    # compte Expo
npx eas-cli@latest build --platform ios --profile production   # « Yes » aux deux questions Push
npx eas-cli@latest submit --platform ios --latest
```

Puis dans **App Store Connect → TestFlight**, le build apparaît après le traitement Apple
(≈ 5 à 20 min). Ajoute-toi comme testeur interne pour le recevoir immédiatement — un groupe de
test **interne** ne passe pas par la revue Apple.

Prérequis : compte Apple Developer actif (99 $/an) et l'app créée dans App Store Connect avec le
bundle `fr.assokit.mobile`. EAS gère les certificats de signature tout seul si tu le laisses faire.

> ⚠️ `supportsTablet: true` dans `app.json` n'empêche **pas** TestFlight, mais obligera à fournir des
> captures iPad le jour de la soumission en production. Voir §1.

### 0-bis. Mises à jour suivantes : OTA sans repasser par un build

Voir le détail dans `store/app-store/publication-ios.md`, étape 10 (iPhone **et** Android). L'essentiel :

```bash
cd ~/assokit-build/mobile && git pull && npx eas-cli@latest update --channel production --platform all --message "…"
```

- Les téléphones s'ouvrent directement sur la nouvelle version (vérification ≤ 4 s pendant
  l'écran de lancement), sinon au prochain moment sûr ou via la bannière « Nouvelle version
  prête ». Pas de Face ID redemandé pour ce rechargement. Logique : `ota.js` (testée sous node).
- OTA = JavaScript, textes, écrans. Module natif, permission, icône, `app.json` natif, Expo/React
  Native → nouveau build **et** `expo.version` à `1.0.2` (`runtimeVersion` = `appVersion`).
- Règle Apple 2.5.2 / 3.3.1 : pas de changement de la finalité de l'app par OTA.
- Vérifier : Paramètres › « Version 1.0.1 · mise à jour du <date> ».
- Retour arrière : `npx eas-cli@latest update:republish --branch production` ou
  `npx eas-cli@latest update:rollback`.
- `app.json › updates.checkAutomatically` = `"NEVER"` : seule l'app vérifie et télécharge (pas
  de double téléchargement) ; effectif au prochain build.

## 0-ter. Correctifs déjà intégrés (nécessitent un rebuild pour être actifs)

Ces changements sont dans le code mais **ne prennent effet qu'au prochain build EAS** :
- ✅ 03/12/2026 (Android, natif : premier `.aab`) : `app.json › android.blockedPermissions` bloque aussi `SYSTEM_ALERT_WINDOW` ; plugin `expo-notifications` avec `icon` `./assets/notification-icon.png` (96 × 96, blanc sur transparent) et `color` `#059669`. Vérifié par `npx expo prebuild --platform android --no-install` (manifeste : `tools:node="remove"`, `meta-data` `default_notification_icon` / `default_notification_color`). Sans effet sur iOS (`npx expo export --platform ios` compile toujours).
- ✅ 03/12/2026 (`UI_REV` `2026-12-ios-prod`) : le bouton « Se connecter avec Face ID » redemande Face ID ; le jeton push est renvoyé au retour au premier plan et après une session perdue ; la permission des notifications est demandée après l'écran d'accueil, plus en même temps que Face ID. JavaScript seul : dans le build soumis à Apple, puis en OTA pour les builds déjà installés.
- ✅ Sécurité : auto-login biométrique fail-closed, validation stricte du domaine (`isAssokitUrl`), `originWhitelist` HTTPS uniquement, permission Android `READ_EXTERNAL_STORAGE` retirée.
- ✅ Fonctionnel : message chat non perdu sur échec, scan facture MIME réel, raccourcis TPE Devis/Recettes natifs, menu « Plus » filtré par profil.
- ✅ Accessibilité : labels sur champs / œil mot de passe / switch, contraste MUTE relevé.

---

## 1. Conformité `app.json` / `eas.json` (à vérifier avant build)

| Point | État | Action |
|-------|------|--------|
| `version` 1.0.1 / `buildNumber` / `versionCode` | ✅ | 1.0.0 → 1.0.1 le 18/10/2026 (React Native 0.86.3 : les binaires 1.0.0 distribués ne doivent plus recevoir d'OTA, voir `store/app-store/conformite-ios.md` § A4) ; `eas.json` a `autoIncrement:true` + `appVersionSource:"remote"` → EAS gère l'incrément. |
| `bundleIdentifier` iOS `fr.assokit.mobile`, `package` Android `fr.assokit.app` | ✅ | différents exprès : `fr.assokit.app` est réservé chez Apple par l'ancien compte (build TestFlight envoyé), non transférable avant une première publication. |
| iOS `infoPlist` : Face ID, Caméra, Photos + `ITSAppUsesNonExemptEncryption:false` | ✅ | descriptions présentes (évite le prompt export chiffrement). |
| Permissions Android (CAMERA, biometric) | ✅ | minimales. |
| Icônes (1024²) + splash (2732²) | ✅ | présents dans `assets/`. |
| `supportsTablet` | ✅ | `false` : app iPhone seulement, pas de captures iPad. Manifeste de confidentialité, enregistrement dans Photos, langue française et React Native 0.86.3 ajoutés le 18/10/2026 : voir `store/app-store/conformite-ios.md`. |
| Icône avec canal alpha | ℹ️ | EAS régénère l'icône store (opaque). OK en pratique. |


---

## 2. Comptes & prérequis

- ⏳ **Compte Apple Developer** (99 $/an) — https://developer.apple.com
- ⏳ **Compte Google Play Developer** (25 $ une fois) — https://play.google.com/console
- ✅ **Politique de confidentialité** en ligne : https://assokit.fr/confidentialite (URL demandée par les 2 stores)
- ⏳ **Compte de démo pour la revue** (email + mot de passe d'une asso de test) — **OBLIGATOIRE** : Apple et Google se connectent pour tester. À mettre dans les notes de revue. Sans ça = rejet quasi certain (login requis).

---

## 3. Build & soumission EAS

```bash
cd mobile
npm install -g eas-cli      # si pas déjà installé
eas login                   # compte Expo

# iOS (nécessite le compte Apple Developer)
eas build --platform ios --profile production
eas submit --platform ios --latest

# Android
eas build --platform android --profile production
eas submit --platform android --latest
```
- Le profil `production` d'`eas.json` est prêt. `eas submit` téléverse vers App Store Connect / Play Console.
- ⏳ Renseigner les identifiants de signature (EAS gère les certificats iOS et le keystore Android automatiquement si tu le laisses faire — recommandé).

---

## 4. Apple App Store Connect

> **Tout est détaillé dans `mobile/store/app-store/`** (18/10/2026) : `publication-ios.md` (guide pas à pas),
> `conformite-ios.md`, `fiche-app-store.md`, `confidentialite-app.md`, `age-et-revue.md` (notes pour l'examen
> et comptes DEMO F), captures `captures-6.9/`. La liste ci-dessous n'est qu'un rappel ; en cas de différence,
> c'est ce dossier qui fait foi.

- ⏳ Créer l'app (bundle `fr.assokit.mobile`, compte FOCUS POINT AGENCY).
- ⏳ **App Privacy** (« nutrition label ») : déclarer les données collectées. Assokit collecte au moins : e-mail/identifiant (compte), contenu utilisateur (via le compte web), usage. Caméra & Face ID = **locaux, non collectés**.
- ⏳ **Politique de confidentialité URL** : https://assokit.fr/confidentialite
- ⏳ **Captures d'écran** : iPhone 6.7" **et** 6.5" (obligatoires). iPad **si** `supportsTablet:true`.
- ⏳ **Notes de revue** : copier celles de `store/app-store/age-et-revue.md` § 6 (mises à jour le 03/12/2026 : l'app affiche le nom de la formule sans prix ni bouton ; formules choisies et payées sur le web ; 3.1.3(f) et 3.1.3(c), jamais 3.1.3(b)).
- ⏳ **Achats intégrés** : n'en déclarer aucun.
- ⏳ Description, mots-clés, URL support (https://assokit.fr/contact), catégorie (Business/Productivité).
- ⚠️ **Guideline 4.2 (minimum functionality)** : Apple rejette les simples « wrappers de site web ». Assokit a de vrais écrans **natifs** (accueil KPI, projets, factures, chat, scan…) → mets-les en avant dans les captures et la description pour prouver la valeur native.
- ℹ️ **Sign in with Apple** non requis (pas de login social tiers, uniquement email/mot de passe).

---

## 5. Google Play Console

> **Tout est détaillé dans `mobile/store/google-play/`** : `publication-android.md` (guide pas à pas),
> `fiche-google-play.md`, `securite-des-donnees.md`, `contenu-de-l-application.md`, et les visuels
> (`icon-512.png`, `feature-graphic-1024x500.png`, `captures/`, détail dans `README-visuels.md`).
> Page de suppression de compte exigée par Google : https://assokit.fr/suppression-compte.
> La liste ci-dessous n'est qu'un rappel.

- ⏳ Créer l'app (`fr.assokit.app`).
- ⏳ **Data safety form** : réponses case par case dans `securite-des-donnees.md` (dont l'IBAN de la structure, « Informations de paiement de l'utilisateur »).
- ⏳ **Content rating** : questionnaire (app pro → tout public probable).
- ⏳ **Politique de confidentialité URL** : https://assokit.fr/confidentialite
- ✅ **Assets** : icône 512×512 (`icon-512.png`), feature graphic 1024×500, 8 captures téléphone 1080×1920 — prêts dans `mobile/store/google-play/`. À comparer au rendu réel du build de test interne.
- ✅ **Corrections natives avant le premier build Android** (13/10/2026) : icône adaptative refaite (rond dans la zone sûre, fond transparent, `monochromeImage`) ; module `react-native-safe-area-context` (~5.7.0) pour les marges de la barre d'état et de la barre de navigation. Lu sans import, donc sans risque pour l'OTA vers l'iPhone 1.0.0 (voir `publication-android.md`, étape 9).
- ✅ **Lien vers la politique de confidentialité dans l'app** : Plus › Paramètres › Informations légales, sous le formulaire de connexion et sur l'écran d'accueil.
- ⏳ **Compte personnel** : vérifier l'accès à un appareil Android avec l'application Play Console (`publication-android.md`, étape 1.2).
- ⏳ **Target API level** : Play exige API récente (34+). Expo SDK 57 la cible → OK.
- ⏳ Publier d'abord en **test interne** (rapide) → valider → promouvoir en production.
- ⏳ Compte de démo dans les instructions de test.

---

## 6. Tests avant soumission (build `preview` ou `development`)

- ⏳ Connexion + auto-login biométrique (accepter / refuser / annuler Face ID).
- ⏳ Scan facture depuis **appareil photo ET galerie** (PNG/HEIC inclus) → rattachement à une dépense.
- ⏳ Création : adhérent/client, facture, devis, projet, dépense.
- ⏳ Chat : envoi OK + envoi sur canal lecture seule (doit alerter, garder le texte).
- ⏳ Notifications push, dans 4 situations : app ouverte, app en arrière-plan, app complètement fermée (toucher la notification ouvre le bon écran), permission refusée (l'app fonctionne normalement). Puis se déconnecter : plus aucune notification sur ce téléphone.
- ⏳ Serveur : tâche cPanel `*/5 * * * * /usr/local/bin/php /home/pura7044/public_html/cron-push-notifications.php >/dev/null 2>>/home/pura7044/cron-push-erreurs.log` présente (les erreurs, dont « InvalidCredentials » = clé Apple manquante, vont dans ce fichier).
- ⏳ Profil TPE : onglets + menu « Plus » sans les items d'association ; raccourcis Devis/Recettes → écrans natifs.
- ⏳ Déconnexion propre (pas de flash de page web).

---

## 7. Récap listing (à rédiger)

- ⏳ **Nom** : Assokit — Gestion d'association & TPE
- ⏳ **Sous-titre / court** : Adhérents, cotisations, compta, factures — en un seul outil français.
- ⏳ **Description longue** : reprendre les arguments du site (tout-en-un, IA intégrée, hébergé en France, RGPD), en insistant sur les écrans natifs.
- ⏳ **Mots-clés** : association, gestion association, adhérents, cotisations, facturation, compta, TPE.
- ⏳ **Captures** : accueil KPI, projets, facture, scan, chat (montrer le natif, pas la WebView).

---

*Point le plus souvent oublié → le **compte de démo** dans les notes de revue. Sans lui, Apple/Google ne peuvent pas dépasser l'écran de connexion et rejettent. À préparer en priorité.*
