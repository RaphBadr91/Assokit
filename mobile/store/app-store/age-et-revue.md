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
au nom de **FOCUS POINT AGENCY**, ce sont les coordonnées professionnelles de cette société
(son adresse, son téléphone, `contact@assokit.fr` ou l'e-mail de l'agence) qui sont
demandées, pas des coordonnées personnelles.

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

Le second compte (membre, pour la suppression de compte) est donné dans les notes : la
console n'a qu'un seul couple identifiant / mot de passe.

Vérifié dans le code : ces comptes n'ont pas de double authentification, leur mot de passe
ne peut pas être changé (`demo-guard.php`), les e-mails et SMS qu'ils envoient sont
simulés, et une erreur de saisie ne bloque que l'adresse IP de l'examinateur, pas le
compte. Les comptes gardent leur identifiant d'une nuit à l'autre : la remise à zéro de
minuit ne déconnecte personne.

### Coordonnées de contact (non publiques)

| Champ | Valeur |
|---|---|
| Prénom | `[Prénom du fondateur]` |
| Nom | `[Nom du fondateur]` |
| Téléphone | `[+33 6 XX XX XX XX]` (format international, joignable en anglais aux heures de bureau américaines si possible) |
| E-mail | `contact@assokit.fr` |

### Notes (en anglais, 3955 caractères sur 4 000)

**Mis à jour le 03/12/2026** : le paragraphe « NOTHING IS SOLD IN THE APP » ne dit plus que l'app n'affiche « aucune formule » (faux depuis le 12/11/2026 : Plus › Paramètres montre la carte « Votre formule », nom et limites, sans prix ni bouton, et des fonctions grisées). Il dit maintenant : formule choisie et payée sur le web par l'organisation, aucun achat, prix, essai, bouton ou lien d'achat dans l'app, nom de la formule en lecture seule. Ne **pas** invoquer la règle 3.1.3(b) « multiplateforme » : elle exige que l'abonnement soit aussi vendu par achat intégré dans l'app. Garder 3.1.3(f) et 3.1.3(c). Pour rester sous 4 000 caractères, la phrase « Approved accounts are deleted… (below) » du paragraphe des demandes d'espace a été retirée (le paragraphe suivant le dit déjà). Recompté par programme : 3939 caractères Unicode (autant d'unités UTF-16), 3953 octets UTF-8, 3976 avec les 37 retours à la ligne comptés double (CR LF). Puis « Plus and Paramètres only show the current plan name (and its limits in Paramètres), read-only; » (la carte « Votre formule » est aussi dans Plus) et, pour rester sous 4 000 même en CR LF, « reviewed by our team within 48 hours » devient « reviewed within 48 hours » : recompté par programme, 3955 caractères Unicode (autant d'unités UTF-16), 3970 octets UTF-8, 3992 avec les 37 retours à la ligne comptés double (CR LF).

Compté par programme le 30/10/2026, après l'ajout du paragraphe « PAYMENTS TO ORGANISATIONS » (paiements en ligne reçus par les associations, voir `conformite-ios.md` § B1 bis) et le resserrement de quelques phrases (étapes de connexion, données de démo, Face ID, boîte mail, demande d’espace) : 3940 caractères Unicode, autant d'unités UTF-16 (aucun caractère hors du plan de base), 3954 octets UTF-8 ; texte du bloc ci-dessous seul, sans ses lignes de délimitation ni le retour à la ligne final. Ses 37 retours à la ligne comptés double (CR LF) : 3977, encore sous la limite. Avant : 3932 (23/10/2026), 3852 (19/10/2026, ajout du retrait), 3730.

```
Assokit is the iPhone companion app of assokit.fr, a management service for French non-profit associations and small businesses: members and fees, projects, calendar and general meetings, quotes and invoices, team messaging. The app is in French.

SIGN-IN
Use the account in Sign-In Information: admin@demo-f.assokit.fr / DemoFormation2026!
Administrator of "DEMO F", a sample organisation with fictional data: no need to create an account. Its e-mails and texts are simulated. Data is reset nightly.

WHAT TO LOOK AT (native screens)
- Home: key figures, today's events, quick actions.
- Tabs: Projets, Membres, "+" (new invoice, quote, client, member, fee received, event, project, grant), Plus.
- Plus: Factures, Devis, Clients, Statistiques, Agenda, Cotisations, Subventions, Assemblées, Émargement, Messages, Boîte mail, Notifications, Coach IA, Paramètres, Support.
- "+" > "Scanner une facture": photo of a supplier invoice, amounts read by AI. Camera access is asked only then.
- Cotisations > "Enregistrer un paiement" only records a fee a member paid the association offline; nothing is paid in the app.
- Amounts on screen are the organisation's own bookkeeping, not prices of our service.

NOTHING IS SOLD IN THE APP
Organisations choose and pay for their Assokit plan on the web, not in the app: no in-app purchase, price, trial, upgrade button or purchase link. Plus and Paramètres only show the current plan name (and its limits in Paramètres), read-only; features not included are greyed out with a neutral message. A free companion app (3.1.3(f), 3.1.3(c)).

PAYMENTS TO ORGANISATIONS
On the web, an organisation can link its own Stripe account to be paid by its clients, members and donors. The app only offers "Partager le lien de paiement" (share sheet); these pages open in Safari and our server refuses checkout to the app (3.1.3(e), 3.2.2(iv)).

NEW ORGANISATIONS: ACCOUNT REQUEST
"Créer l'espace de ma structure" (welcome screen) or "Demander la création de mon espace" (sign-in screen) opens a request form, reviewed within 48 hours. An e-mail confirms the activation. The app then shows "Demande envoyée"; signing in before approval shows "Votre espace est en cours de validation". A pending or refused request can be withdrawn and its data erased in the app: "Retirer ma demande" (Withdraw my request) on that page, under that message, or on the "Demande non validée" screen shown at sign-in after a refusal > e-mail, password, confirmation box.

ACCOUNT DELETION (5.1.1(v))
Plus > Paramètres > "Supprimer mon compte (RGPD)" at the bottom > password > "Supprimer définitivement": personal data is anonymised at once and the user is signed out.
- The admin demo account cannot delete itself (only administrator; the reason is shown).
- Member account membre@demo-f.assokit.fr / DemoFormation2026! shows the full flow; this shared account is protected at the last step (the message says so) so the demo keeps working.

USER-GENERATED CONTENT
Messages and documents are shared only inside one organisation, between invited members; no public profiles. In Plus > Messages, long-press a message to report it or hide its author; admins can delete it. A report opens a support ticket. Our terms have a zero-tolerance policy for objectionable content and abusive users: reports are reviewed within 24 hours, offending content is removed and its author can be excluded.

PUBLISHER
Published by FOCUS POINT AGENCY (developer account holder) with the authorization of the Assokit rights holder, Raphaël Badr Pujol-Siwane (service operated by RBPS, see assokit.fr/mentions-legales). Written authorization available on request.

PRIVACY
No advertising, no tracking, no analytics SDK. AI features send only the needed content to Anthropic, after an in-app consent prompt (Paramètres > Fonctions IA). The web view only shows assokit.fr; other links open in Safari. Privacy policy: Paramètres and the sign-in screen.

Thank you for your review.
```

### Pièce jointe

Facultative. Pas nécessaire : le compte de démonstration suffit.

### Avant chaque envoi en vérification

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
- [ ] La démo a été remise à zéro depuis votre propre essai (la remise à zéro de minuit efface
      aussi les accords pour l'IA des comptes DEMO F) : l'examinateur doit voir la question
      « Fonctions IA » à sa première fonction IA.
