# Mise en ligne avec Claude dans Chrome

Deux consignes à copier-coller dans **Claude dans Chrome** (l'extension), une par boutique.
Avant chaque consigne : ouvrez l'onglet de la boutique et connectez-vous vous-même
(Apple : appstoreconnect.apple.com ; Google : play.google.com/console).

Règles valables pour les deux :
- Ne jamais donner un mot de passe ou un code à Claude : c'est vous qui vous connectez.
- Les images (aperçus, captures, icône) : Claude ne peut pas toujours choisir un fichier sur
  votre ordinateur. Téléchargez-les d'abord (liens plus bas) ; s'il vous le demande, glissez-les
  vous-même dans la zone indiquée.
- Le dernier clic (« Envoyer pour examen » / « Envoyer pour vérification ») : c'est vous.

Images à télécharger avant de commencer :
- iPhone, 8 aperçus : https://github.com/RaphBadr91/Assokit/tree/claude/new-session-36m7pw/mobile/store/app-store/apercus-v2
  (fichiers 01 à 08 ; le 09 « collectivités » seulement si le compte collectivité existe sur le site).
- Android : https://github.com/RaphBadr91/Assokit/tree/claude/new-session-36m7pw/mobile/store/google-play
  (`icon-512.png`, `feature-graphic-1024x500.png`, et les 8 images du dossier `captures`).

---

## 1. Consigne Apple (App Store Connect)

```
Tu m'aides à publier mon application iPhone « Assokit » (bundle fr.assokit.app) dans App Store Connect. Je suis connecté. Travaille uniquement dans l'app Assokit.

Les textes et réponses à utiliser sont dans ces fichiers publics ; ouvre-les dans un nouvel onglet et recopie-les exactement, sans rien inventer ni reformuler :
- Fiche (nom, sous-titre, texte promotionnel, description, mots-clés, URL, catégories, copyright, notes de version) : https://raw.githubusercontent.com/RaphBadr91/Assokit/claude/new-session-36m7pw/mobile/store/app-store/fiche-app-store.md
- Classification par âge, chiffrement, droits, IDFA, Digital Services Act, informations pour la vérification (compte de démo et notes en anglais) : https://raw.githubusercontent.com/RaphBadr91/Assokit/claude/new-session-36m7pw/mobile/store/app-store/age-et-revue.md
- Confidentialité de l'app (étiquettes « App Privacy ») : https://raw.githubusercontent.com/RaphBadr91/Assokit/claude/new-session-36m7pw/mobile/store/app-store/confidentialite-app.md

Étapes :
1. Version iOS 1.0.1 (la créer si elle n'existe pas). Langue de la fiche : Français (France).
2. Section « Build » : choisir le build 1.0.1 (47).
3. Remplir la fiche avec fiche-app-store.md.
4. Aperçus iPhone 6,9 pouces : je vais te fournir les 8 images, dans l'ordre 01 à 08. Si tu ne peux pas les importer toi-même, dis-moi quand les glisser.
5. Classification par âge, conformité de l'exportation, droits sur le contenu, identifiant publicitaire, Digital Services Act : selon age-et-revue.md.
6. Confidentialité de l'app : selon confidentialite-app.md ; URL de confidentialité https://assokit.fr/confidentialite.
7. Informations pour la vérification : compte admin@demo-f.assokit.fr, mot de passe DemoFormation2026! ; les notes en anglais de age-et-revue.md § 6 copiées telles quelles ; mes coordonnées de contact : demande-les-moi.
8. Aucun achat intégré, aucun prix. Ne touche ni aux contrats, ni aux informations bancaires, ni aux utilisateurs, ni aux prix et disponibilités.
9. Enregistre à chaque étape. Quand tout est rempli, fais-moi un récapitulatif de ce qui est rempli et de ce qui manque, puis ARRÊTE-TOI : je clique moi-même sur « Ajouter pour vérification » puis « Envoyer ».
Si un champ n'est pas couvert par les fichiers, demande-moi au lieu de deviner.
```

---

## 2. Consigne Google (Play Console)

```
Tu m'aides à publier mon application Android « Assokit » (package fr.assokit.app) dans la Google Play Console. Je suis connecté.

Les textes et réponses à utiliser sont dans ces fichiers publics ; ouvre-les dans un nouvel onglet et recopie-les exactement, sans rien inventer ni reformuler :
- Marche à suivre complète : https://raw.githubusercontent.com/RaphBadr91/Assokit/claude/new-session-36m7pw/mobile/store/google-play/ANDROID-PRODUCTION-DECEMBRE-2026.md
- Contenu de l'application (accès, annonces, classification IARC, public cible, etc.) : https://raw.githubusercontent.com/RaphBadr91/Assokit/claude/new-session-36m7pw/mobile/store/google-play/contenu-de-l-application.md
- Sécurité des données : https://raw.githubusercontent.com/RaphBadr91/Assokit/claude/new-session-36m7pw/mobile/store/google-play/securite-des-donnees.md
- Fiche Play Store : https://raw.githubusercontent.com/RaphBadr91/Assokit/claude/new-session-36m7pw/mobile/store/google-play/fiche-google-play.md
- Identifiants pour les examinateurs : https://raw.githubusercontent.com/RaphBadr91/Assokit/claude/new-session-36m7pw/mobile/store/ACCES-EVALUATEURS.txt

Étapes :
1. Si l'application n'existe pas : « Créer une application », nom « Assokit – Gestion asso & TPE », Français (France), Application, Gratuite ; accepte les déclarations requises seulement après me les avoir montrées.
2. Dis-moi si mon compte développeur est « Personnel » ou « Organisation » (Paramètres du compte), avant d'aller plus loin.
3. « Contenu de l'application » : remplis chaque rubrique selon contenu-de-l-application.md et securite-des-donnees.md.
4. « Fiche Play Store principale » : textes de fiche-google-play.md ; catégorie Entreprise ; e-mail contact@assokit.fr. Images (icône, image de présentation, 8 captures) : si tu ne peux pas les importer, dis-moi quand les glisser.
5. Tester et publier › Test interne : crée une liste de testeurs avec mon adresse Gmail (demande-la-moi), crée une release, accepte la clé de signature gérée par Google, et dis-moi quand importer le fichier .aab (je l'importe moi-même).
6. Ne touche ni aux paiements, ni au profil de paiement, ni aux utilisateurs et autorisations, ni aux prix.
7. Enregistre à chaque étape. Fais-moi un récapitulatif de ce qui est rempli et de ce qui manque, puis ARRÊTE-TOI : je clique moi-même sur les boutons d'envoi pour examen.
Si un champ n'est pas couvert par les fichiers, demande-moi au lieu de deviner.
```

Fichier de l'app Android à importer à l'étape 5 (version 1.0.1, build 10, du 11/12/2026) :
https://expo.dev/artifacts/eas/Yg0TBdeoLa1ie04EODxTCSimOwZ1moexfnJm-TD6a44.aab

Avant d'envoyer pour examen (les deux boutiques) : sur le serveur, `git pull`, puis
`/usr/local/bin/php seed-demo-formation.php --verifier` doit afficher « Démo opérationnelle ».
