# Classification par âge, conformité et informations pour la vérification (App Review)

Tout ce qu'App Store Connect demande en plus de la fiche et de la confidentialité, avec les
réponses vérifiées dans le code. Les libellés exacts peuvent changer d'une version de la
console à l'autre : la logique des réponses, elle, reste valable.

---

## 1. Classification par âge

App Store Connect › **Apps › Assokit › Informations sur l'app** (*App Information*) ›
**Classification par âge** › **Modifier** (ou **Configurer**).

Depuis 2025, Apple utilise des classifications **4+, 9+, 13+, 16+ et 18+**, avec un
questionnaire en plusieurs parties : contrôles dans l'app, fonctions (*capabilities*),
thèmes. Réponses :

### Contrôles dans l'app (*In-App Controls*)

| Question | Réponse | Pourquoi |
|---|---|---|
| Contrôle parental (*Parental Controls*) | **Non** | Aucun |
| Vérification de l'âge (*Age Assurance*) | **Non** | Aucune ; l'inscription est réservée aux structures (CGU § 3) |

### Fonctions de l'app (*Capabilities*)

| Question | Réponse | Pourquoi |
|---|---|---|
| Accès Web sans restriction (*Unrestricted Web Access*) | **Non** | La WebView n'ouvre que `assokit.fr` et ses sous-domaines (`isAssokitUrl` dans `App.js`) ; tout autre lien part dans Safari. Ce n'est pas un navigateur. |
| Contenu généré par les utilisateurs (*User-Generated Content*) | **Oui** | Projets, documents, comptes rendus partagés **à l'intérieur d'une association** |
| Messagerie et discussion (*Messaging and Chat*) | **Oui** | Canaux de discussion entre membres d'une même association |
| Publicité (*Advertising*) | **Non** | Aucune publicité, ni de tiers ni d'Assokit |
| Fonctions de réseau social (*Social Media Capabilities* : fil ou découverte de contenus publics) | **Non** | Pas de fil public ni de profils publics : messages et documents restent dans une association |
| Localisation partagée (*Shared Location*) | **Non** | L'app n'accède pas à la localisation |
| Rencontres et relations (*Dating and Relationships*) | **Non** | Aucune fonction de rencontre ni de compagnon virtuel |

### Thèmes (fréquence : Aucune / Rare / Fréquente)

Répondre **Aucune** (ou **Non**) à tout : grossièretés ou humour vulgaire ; horreur ou
peur ; alcool, tabac ou drogues ; thèmes adultes ou suggestifs ; nudité, contenu sexuel ;
violence de dessin animé, réaliste, prolongée ; armes ; informations médicales ou de
traitement ; santé et bien-être ; jeux d'argent simulés ; concours ; jeux d'argent réels ;
coffres à butin (*loot boxes*).

Assokit est un outil de gestion : comptabilité, factures, adhérents, agenda. Les
contenus libres (messages, documents) sont ceux d'une association, entre ses membres.

### Résultat attendu

**4+** en principe. Si App Store Connect calcule une classification plus élevée à cause
de la messagerie ou des contenus des utilisateurs, l'accepter telle quelle : c'est sans
conséquence pour un outil professionnel. Ne pas « forcer » une classification plus basse.

Ne pas cocher **« Conçue pour les enfants »** (*Made for Kids*) : le public visé est
adulte (Google Play : « 18 ans et plus »).

### Modération des messages (règle 1.2)

Apple demande aux apps avec du contenu d'utilisateurs un moyen de filtrer, de signaler, de
bloquer et un contact. Ce qui existe, vérifié dans le code et sur le banc le 18/10/2026 :

- les échanges sont **privés**, limités aux membres d'une même association, inscrits par ses
  administrateurs : pas de profil public, pas de messages d'inconnus ;
- **dans l'app** (Plus › Messages › un canal), un **appui long sur un message** ouvre une
  feuille d'actions (`NativeChat`, `App.js`) :
  - **« Signaler ce message »** : ouvre un ticket de support pré-rempli (canal, identifiant du
    message, auteur, extrait), priorité haute, que l'équipe Assokit reçoit comme tout ticket
    (alerte par e-mail et dans la cloche) ; la personne le suit dans **Plus › Support**
    (`api/app-message-action.php`, action `report`) ;
  - **« Masquer les messages de cette personne »** : ses messages disparaissent de tous les
    canaux, sur cet appareil et pour ce compte (liste gardée dans le trousseau,
    `expo-secure-store`) ; un bandeau « N messages masqués · Réafficher » permet de revenir
    en arrière ;
  - **« Supprimer le message »** : pour son auteur et pour un administrateur, avec les règles
    du site (`action-message-canal.php`, reprises dans `api/app-message-action.php`, action
    `delete`) ;
- **pages de messages ouvertes dans l'app (WebView) et sur le site**, depuis le 07/12/2026
  (`moderation-helpers.php`, migration `migrations/2026-12-07-moderation.sql`) :
  - **discussions de projet** (`/projet/<id>/messages`, ouvertes par exemple depuis une
    notification) : sous chaque message, **Signaler** (même ticket de support,
    `api/app-message-action.php` avec `kind: 'project'`, limité aux projets de l'association),
    **Masquer cette personne**, et **Supprimer** pour l'auteur, un administrateur ou un
    coordinateur (suppression douce, `project_messages.deleted_at`) ;
  - **canaux et messages privés du site** (`/messages`, par exemple « Message » depuis la fiche
    d'un membre) : **Signaler** et **Masquer les messages de cette personne** sur chaque message
    d'autrui, à côté de Répondre et Supprimer ;
  - le masquage fait sur le site est **enregistré pour le compte** (`user_hidden_authors`) et
    appliqué aussi à l'écran natif des canaux (`api/app-channel-messages.php`) ; il se défait
    dans « Personnes masquées », sous la liste des canaux, ou « Réafficher » en haut d'une
    discussion de projet ;
- **acceptation des CGU avant d'écrire** : un membre invité coche « J'accepte les Conditions
  générales » (tolérance zéro) en activant son compte (`definir-mot-de-passe.php`) ; un compte
  qui ne l'a jamais fait voit la case une fois avant d'écrire sur le site, et l'envoi depuis
  l'écran natif est refusé avec un message clair (`api/app-send-message.php`, `cgu_required`).
  Les comptes de démonstration `@demo-f.assokit.fr` sont déjà acceptés : l'examinateur écrit
  sans écran supplémentaire ;
- un administrateur peut aussi **désactiver ou retirer un membre** (`supprimer-adherent.php`) ;
- tout utilisateur peut écrire au support (**Plus › Support**) ou à `contact@assokit.fr` ;
- les CGU (`cgu.php` § 7, « Contenus inacceptables et signalements : tolérance zéro », depuis le
  19/10/2026) interdisent les contenus illicites, haineux, de harcèlement, sexuels, violents,
  diffamatoires et le spam, annoncent la tolérance zéro envers les utilisateurs abusifs, un
  examen de chaque signalement **sous 24 heures**, le retrait du contenu et l'exclusion possible
  de son auteur, et disent comment signaler (appui long › « Signaler ce message », ou support).
  Engagement à tenir : traiter les tickets « Signalement d'un message » dans la journée.

---

## 2. Conformité de l'exportation (chiffrement)

Rien à faire. `app.json › ios.infoPlist.ITSAppUsesNonExemptEncryption = false` (vérifié
dans l'`Info.plist` généré par `npx expo prebuild`) : l'app n'utilise que le chiffrement
fourni par iOS (HTTPS, trousseau), ce qui est exempté. App Store Connect et TestFlight ne
posent donc plus la question à chaque build, et aucune déclaration de chiffrement
française n'est demandée.

Si la console la pose quand même : l'app **n'utilise pas de chiffrement non exempté** ;
elle utilise uniquement le chiffrement intégré à iOS (HTTPS).

## 3. Droits sur le contenu (*Content Rights*)

App Store Connect › **Informations sur l'app** › **Droits sur le contenu** :
« Votre app contient-elle, affiche-t-elle ou donne-t-elle accès à du contenu de tiers ? »
→ **Non**.

L'app affiche les données de l'association de l'utilisateur et les textes qu'il fait
rédiger par l'IA. Aucun contenu sous licence (musique, vidéo, presse, images de banques).

## 4. Identifiant publicitaire (IDFA)

Si la question apparaît (anciennes versions de la console) : **Non**, l'app n'utilise pas
l'identifiant publicitaire. Aucun SDK de publicité, pas de demande App Tracking
Transparency, et `NSPrivacyTracking = false` dans le manifeste de confidentialité.

## 5. Statut de professionnel (Digital Services Act, Union européenne)

Obligatoire pour être distribué dans l'UE (donc en France). App Store Connect ›
**Informations sur l'app** › **Digital Services Act** (ou **Business › Conformité DSA** pour
le compte) : déclarer **« Je suis un professionnel »** (*trader*) — Assokit est un service
commercial. Apple demande alors une **adresse, un téléphone et un e-mail**, vérifiés par
code, et **les affiche sur la fiche App Store dans l'UE**. Le compte Apple Developer étant
utilisé pour la publication étant **l'ancien compte** (transfert vers FOCUS POINT AGENCY après
la première publication), ce sont les coordonnées professionnelles de **son titulaire** qui
sont demandées (adresse, téléphone, `contact@assokit.fr`).

---

## 6. Informations pour la vérification de l'app (*App Review Information*)

App Store Connect › onglet **Distribution** › version **iOS 1.0.1** › tout en bas,
**Informations pour la vérification de l'app**.

### Connexion requise (*Sign-In Information*)

| Champ | Valeur |
|---|---|
| Connexion requise | **cochée** |
| Nom d'utilisateur | `admin@demo-f.assokit.fr` |
| Mot de passe | `DemoFormation2026!` |

Le second compte (membre, pour la suppression de compte) et le troisième (collectivité,
pour l'aperçu 9, depuis le 13/12/2026) sont donnés dans les notes : la console n'a qu'un seul
couple identifiant / mot de passe.

Vérifié dans le code : ces comptes n'ont pas de double authentification, leur mot de passe
ne peut pas être changé (`demo-guard.php`), les e-mails et SMS qu'ils envoient sont
simulés, et une erreur de saisie ne bloque que l'adresse IP de l'examinateur, pas le
compte. Les comptes gardent leur identifiant d'une nuit à l'autre : la remise à zéro de
7 h (heure de Paris) ne déconnecte personne.

### Coordonnées de contact (non publiques)

| Champ | Valeur |
|---|---|
| Prénom | `[Prénom du fondateur]` |
| Nom | `[Nom du fondateur]` |
| Téléphone | `[+33 6 XX XX XX XX]` (format international, joignable en anglais aux heures de bureau américaines si possible) |
| E-mail | `contact@assokit.fr` |

### Notes (en anglais, 3953 caractères sur 4 000)

**Mis à jour le 13/12/2026 (aperçu 9, chemin de l'examinateur)** : LOCAL AUTHORITIES dit maintenant « scroll to "Mes associations" » : la liste de l'aperçu 9 est en bas de la page, sous le tableau de bord, comme le dit déjà le jeu 4 de Google Play. Pour rester sous 4 000 : « (assokit.fr page shown in the app) » devient « (assokit.fr page in the app) ». Recompté par programme : 3953 caractères Unicode (autant d'unités UTF-16), 3971 octets UTF-8, 3994 avec les 41 retours à la ligne comptés double (CR LF) ; marge de 6 caractères. Le bloc est identique, caractère pour caractère, à celui de `../ACCES-EVALUATEURS.txt`.

**Mis à jour le 13/12/2026 (aperçu 9, collectivités et mairies)** : ajout du paragraphe LOCAL AUTHORITIES, qui donne le compte `collectivite@demo-f.assokit.fr` (même mot de passe) et le chemin jusqu'à l'écran de l'aperçu 9 (« Ouvrir l’espace collectivité », puis « Mes associations »), en précisant que cet espace est une page d'assokit.fr affichée dans l'app. Sans ce compte, l'examinateur ne peut pas retrouver l'écran de l'aperçu 9 (règle 2.3.1). **Ce compte n'existe pas encore en production** : voir la case à cocher ajoutée dans « Avant chaque envoi en vérification ». Tant qu'il n'existe pas, retirez ce paragraphe, l'aperçu 9 et la rubrique « COLLECTIVITÉS ET MAIRIES » de la description. Pour rester sous 4 000 : liste du « + » raccourcie (sans client ni « fee received », déjà expliqué à la ligne Cotisations), « Clients » et « Assemblées » retirés de la liste Plus, la phrase sur l'écran « Votre espace est en cours de validation » retirée (« on that page » devient « on the pending-request page »), STAFF AREA resserré (« manage customer spaces » et « shows no purchase option » retirés), « (reason shown) », « (message shown) » et « at the bottom » retirés. Recompté par programme : 3949 caractères Unicode (autant d'unités UTF-16), 3967 octets UTF-8, 3990 avec les 41 retours à la ligne comptés double (CR LF).

**Mis à jour le 03/12/2026 (fonction non documentée, règle 2.3.1 a)** : ajout du paragraphe STAFF AREA, qui déclare l'espace d'administration réservé aux comptes de l'équipe Assokit (`is_founder` côté serveur ; raccourcis `FOUNDER_SHORTCUTS` de `mobile/App.js`, API `api/app-founder-*.php`). Un espace caché découvert dans le binaire est traité comme une fonction non documentée ; le même texte est dans `../google-play/contenu-de-l-application.md` § 2. Pour rester sous 4 000 : dans l'introduction, la liste des fonctions (déjà dans WHAT TO LOOK AT) et « non-profit » retirés ; phrase « Retirer ma demande » resserrée ; PUBLISHER resserré (« service operated by RBPS » retiré, la page mentions légales le dit) ; « donors », « Thank you for your review. » retirés ; deux tournures raccourcies. Recompté par programme : 3946 caractères Unicode (autant d'unités UTF-16), 3960 octets UTF-8, 3984 avec les 38 retours à la ligne comptés double (CR LF).

**Mis à jour le 03/12/2026 (évaluateurs)** : SIGN-IN donne l'heure de la remise à zéro de DEMO F, « 07:00 Paris time (10 pm Pacific) » (cron passé à 7 h le 05/12/2026), au lieu de « nightly » (inexact pour un évaluateur américain : ce qu'il a créé disparaît à 15 h, heure du Pacifique ; sa session reste ouverte). **Si vous passez le cron à 7 h** (voir `IOS-PRODUCTION-DECEMBRE-2026.md`), remplacez par « 07:00 Paris time (10 pm Pacific) » (un caractère de plus). ACCOUNT DELETION explique comment voir une **vraie** suppression : les comptes de démo partagés ne peuvent pas être supprimés, mais une demande d'espace envoyée depuis l'iPhone puis retirée (« Retirer ma demande ») anonymise le compte et efface ses données (vérifié au banc : `/retirer-demande` → 303 `?retrait=ok`, compte `deleted_…@anonyme.assokit.local`, connexion refusée ensuite). Pour rester sous 4 000 : liste « Plus » raccourcie (sans Statistiques, Émargement, Notifications), « no need to create an account » et « An e-mail confirms the activation » retirés, « calendar and general meetings » devient « calendar, meetings ». Recompté par programme : 3925 caractères Unicode (autant d'unités UTF-16), 3939 octets UTF-8, 3962 avec les retours à la ligne comptés double (CR LF). Le paragraphe USER-GENERATED CONTENT n'a pas été touché ; s'il s'allonge, recompter (marge : 38 caractères en CR LF).

**Mis à jour le 03/12/2026** : le paragraphe « NOTHING IS SOLD IN THE APP » ne dit plus que l'app n'affiche « aucune formule » (faux depuis le 12/11/2026 : Plus › Paramètres montre la carte « Votre formule », nom et limites, sans prix ni bouton, et des fonctions grisées). Il dit maintenant : formule choisie et payée sur le web par l'organisation, aucun achat, prix, essai, bouton ou lien d'achat dans l'app, nom de la formule en lecture seule. Ne **pas** invoquer la règle 3.1.3(b) « multiplateforme » : elle exige que l'abonnement soit aussi vendu par achat intégré dans l'app. Garder 3.1.3(f) et 3.1.3(c). Pour rester sous 4 000 caractères, la phrase « Approved accounts are deleted… (below) » du paragraphe des demandes d'espace a été retirée (le paragraphe suivant le dit déjà). Recompté par programme : 3939 caractères Unicode (autant d'unités UTF-16), 3953 octets UTF-8, 3976 avec les 37 retours à la ligne comptés double (CR LF). Puis « Plus and Paramètres only show the current plan name (and its limits in Paramètres), read-only; » (la carte « Votre formule » est aussi dans Plus) et, pour rester sous 4 000 même en CR LF, « reviewed by our team within 48 hours » devient « reviewed within 48 hours » : recompté par programme, 3955 caractères Unicode (autant d'unités UTF-16), 3970 octets UTF-8, 3992 avec les 37 retours à la ligne comptés double (CR LF).

Compté par programme le 30/10/2026, après l'ajout du paragraphe « PAYMENTS TO ORGANISATIONS » (paiements en ligne reçus par les associations, voir `conformite-ios.md` § B1 bis) et le resserrement de quelques phrases (étapes de connexion, données de démo, Face ID, boîte mail, demande d’espace) : 3940 caractères Unicode, autant d'unités UTF-16 (aucun caractère hors du plan de base), 3954 octets UTF-8 ; texte du bloc ci-dessous seul, sans ses lignes de délimitation ni le retour à la ligne final. Ses 37 retours à la ligne comptés double (CR LF) : 3977, encore sous la limite. Avant : 3932 (23/10/2026), 3852 (19/10/2026, ajout du retrait), 3730.

```
Assokit is the iPhone companion app of assokit.fr, a management service for French associations and small businesses. The app is in French.

SIGN-IN
Use the account in Sign-In Information: admin@demo-f.assokit.fr / DemoFormation2026!
Administrator of "DEMO F", a sample organisation with fictional data. Its e-mails and texts are simulated. Data is reset daily at 07:00 Paris time (10 pm Pacific): your changes are erased, you stay signed in.

WHAT TO LOOK AT (native screens)
- Home: key figures, today's events, quick actions.
- Tabs: Projets, Membres, "+" (new invoice, quote, member, event, project, grant…), Plus.
- Plus: Factures, Devis, Agenda, Cotisations, Subventions, Messages, Boîte mail, Coach IA, Paramètres, Support.
- "+" > "Scanner une facture": photo of a supplier invoice, amounts read by AI. Camera access is asked only then.
- Cotisations > "Enregistrer un paiement" only records a fee paid to the association offline; nothing is paid in the app.
- Amounts shown are the organisation's own bookkeeping, not prices of our service.

LOCAL AUTHORITIES (screenshot 9)
collectivite@demo-f.assokit.fr / DemoFormation2026! > "Ouvrir l’espace collectivité" (assokit.fr page in the app) > scroll to "Mes associations": associations followed by a fictional town.

NOTHING IS SOLD IN THE APP
Organisations choose and pay for their Assokit plan on the web, not in the app: no in-app purchase, price, trial, upgrade button or purchase link. Plus and Paramètres only show the current plan name (and its limits in Paramètres), read-only; features not included are greyed out with a neutral message. A free companion app (3.1.3(f), 3.1.3(c)).

PAYMENTS TO ORGANISATIONS
On the web, an organisation can link its own Stripe account to be paid by its clients and members. The app only offers "Partager le lien de paiement" (share sheet); these pages open in Safari and our server refuses checkout to the app (3.1.3(e), 3.2.2(iv)).

NEW ORGANISATIONS: ACCOUNT REQUEST
"Créer l'espace de ma structure" (welcome screen) or "Demander la création de mon espace" (sign-in screen) opens a request form, reviewed within 48 hours. The app then shows "Demande envoyée". "Retirer ma demande" (Withdraw my request), on the pending-request page or on the "Demande non validée" screen after a refusal, withdraws a pending or refused request and erases its data.

ACCOUNT DELETION (5.1.1(v))
Plus > Paramètres > "Supprimer mon compte (RGPD)" > password > "Supprimer définitivement": personal data is anonymised at once and the user is signed out.
- Shared demo accounts cannot be deleted: the admin is the only administrator; membre@demo-f.assokit.fr / DemoFormation2026! shows the flow up to the last step.
- For a real deletion, withdraw an account request (above): account and data are erased.

USER-GENERATED CONTENT
Messages and documents are shared only inside one organisation, between invited members; no public profiles. In Plus > Messages, long-press a message to report it or hide its author; admins can delete it. A report opens a support ticket. Our terms have a zero-tolerance policy for objectionable content and abusive users: reports are reviewed within 24 hours, offending content is removed and its author can be excluded.

STAFF AREA
The app also contains an administration area reserved to Assokit staff accounts (flag is_founder on the server). Our team uses it to validate space requests and answer support tickets. Customer and demo accounts never see it; it sells nothing.

PUBLISHER
Assokit belongs to Raphaël Badr Pujol-Siwane (assokit.fr/mentions-legales), who authorizes this developer account to publish it; written authorization available on request.

PRIVACY
No advertising, no tracking, no analytics SDK. AI features send only the needed content to Anthropic, after an in-app consent prompt (Paramètres > Fonctions IA). The web view only shows assokit.fr; other links open in Safari. Privacy policy: Paramètres and the sign-in screen.
```

### Pièce jointe

Facultative. Pas nécessaire : le compte de démonstration suffit.

### Avant chaque envoi en vérification

- [ ] **Compte collectivité (aperçu 9, depuis le 13/12/2026)** : `collectivite@demo-f.assokit.fr`
      n'existe en production qu'après la mise en ligne du 13/12/2026 (`git pull`), puis
      `/usr/local/bin/php seed-demo-formation.php` et
      `/usr/local/bin/php seed-demo-formation.php --verifier`, qui doit afficher
      « collectivite@demo-f.assokit.fr   OK ». Cette mise en ligne contient aussi le garde qui
      empêche de changer le mot de passe de ce compte partagé (`action-mairie-settings.php`,
      vérifié au banc). Puis, dans l'app (TestFlight) : se connecter avec ce compte, « Ouvrir
      l’espace collectivité », défiler jusqu'à « Mes associations » : l'écran doit ressembler à
      l'aperçu 9. Si ce n'est pas fait, retirer l'aperçu 9, le paragraphe LOCAL AUTHORITIES des
      notes et la rubrique « COLLECTIVITÉS ET MAIRIES » de la description.
- [ ] **Page traversée pour l'aperçu 9 (`/mairie-dashboard`)** : pour atteindre « Mes
      associations », l'examinateur défile tout le tableau de bord. Le bloc « Top 5
      associations actives / Top 5 projets en cours » s'affichait sur deux colonnes étroites,
      noms coupés lettre par lettre, sur les iPhone de 6,3 à 6,9 pouces. Corrigé dans le dépôt
      le 13/12/2026 (`mairie-dashboard.php`, une seule colonne de 375 à 440 points au banc).
      Après la mise en ligne, **vérifier sur un iPhone 6,9 pouces** (TestFlight, compte
      collectivité) que le bloc est lisible. À savoir aussi : le haut de cette page est titré
      « Assokit IA · Suivi de vos associations », et l'écran natif « Espace collectivité » dit
      deux fois « disponible sur le site ».
- [ ] **Décision sur l'aperçu 9** : il montre une page du site affichée dans l'app, pas un
      écran natif. L'ajouter à la version en cours de vérification (build 46) donne une
      surface de plus à examiner. Le choix prudent : envoyer les aperçus 1 à 8, sans le
      paragraphe LOCAL AUTHORITIES ni la rubrique « COLLECTIVITÉS ET MAIRIES », et garder
      l'aperçu 9 pour une version suivante.
- [ ] **DEMO F n'est pas en essai** et n'a **aucune fonction grisée** : se connecter dans
      l'app avec `admin@demo-f.assokit.fr`, ouvrir Plus : Boîte mail, Coach IA et Copilote
      doivent être actifs (les notes les citent), et rien ne doit dire « Pendant l'essai ».
      Sinon, mettre DEMO F sur une formule active qui inclut ces fonctions avant l'envoi.
- [ ] **Coordonnées de contact** ci-dessus : remplacer les valeurs entre crochets
      (`[Prénom du fondateur]`…) par les vraies avant de coller dans App Store Connect.
- [ ] **Achats intégrés** (App Store Connect › Monétisation › Achats intégrés) : n'en
      déclarer **aucun**.
- [ ] Se connecter **depuis l'app** (build TestFlight) avec `admin@demo-f.assokit.fr`, puis
      avec `membre@demo-f.assokit.fr` : la démo répond, les écrans sont remplis.
- [ ] Les fichiers PHP modifiés ou ajoutés du 18 au 23/10/2026 sont **en ligne** sur
      assokit.fr (voir `publication-ios.md`, étape 0, et `conformite-ios.md` § C) : l'examinateur
      teste l'app contre le serveur réel. Sans eux, l'appui long sur un message, l'accord pour
      l'IA, la demande de création d'espace sur iPhone (validée sous 48 h, sans essai dans
      l'app) et son retrait (« Retirer ma demande ») ne fonctionnent pas : l'ancien serveur
      renverrait le formulaire vers la connexion.
- [ ] Pendant l'examen, surveiller les e-mails « 🔔 Demande d'espace à valider » : un
      examinateur peut essayer le formulaire. Répondre **sous 48 h** comme promis (« Valider »
      ou « Refuser » dans l'e-mail, ou dans le cockpit) ; un rappel arrive au bout de 24 h.
      Ne pas répondre à cet e-mail (il contient les liens « Valider » / « Refuser ») : pour
      écrire au demandeur, utiliser son adresse dans le tableau de l'e-mail.
- [ ] `https://assokit.fr/suppression-compte`, `https://assokit.fr/retirer-demande` et
      `https://assokit.fr/confidentialite` répondent sans connexion.
- [ ] La démo a été remise à zéro depuis votre propre essai (la remise à zéro de 7 h efface
      aussi les accords pour l'IA des comptes DEMO F) : l'examinateur doit voir la question
      « Fonctions IA » à sa première fonction IA.
