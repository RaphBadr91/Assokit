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
- [ ] **Heure de remise à zéro de la démo** (cPanel › Tâches Cron, ligne `cron-demo-reset.php`) :
      `0 0 * * *` = minuit à Paris = **15 h en Californie**, en pleine journée des examinateurs.
      Conseillé : **`0 7 * * *`** (22 h en Californie). Si vous le changez, remplacez dans
      `contenu-de-l-application.md` § 2 `00:00 Paris time, 3 pm Pacific` par
      `07:00 Paris time, 10 pm Pacific` (et de même dans les notes Apple).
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

## 4. Play Console › Créer l'application, puis « Contenu de l'application »

- [ ] Nom `Assokit – Gestion asso & TPE`, Français (France), **Application**, **Gratuite**.
- [ ] **Accès à l'application** : « Tout ou partie des fonctionnalités sont soumises à des
      restrictions » ; **deux** jeux d'identifiants, `admin@demo-f.assokit.fr` puis
      `membre@demo-f.assokit.fr`, mot de passe `DemoFormation2026!`, avec les textes anglais de
      `contenu-de-l-application.md` § 2. Mêmes identifiants admin dans **Tester et publier ›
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
- [ ] Release › même `.aab` (ou « Promouvoir » depuis le test fermé) › **Envoyer pour examen**.

À trancher par vous : sur Android, « Créer ma démo » crée un **vrai espace** en essai de 14 jours
(ensuite accès limité, aucun achat dans l'app). Le libellé peut devenir « Créer mon espace ».
