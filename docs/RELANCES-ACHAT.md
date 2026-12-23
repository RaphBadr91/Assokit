# Relances d'achat : les e-mails qui donnent envie de s'abonner

Ce document explique, simplement, les e-mails qu'Assokit envoie aux associations pour les aider à
utiliser le service et, au bon moment, à choisir une formule. Il dit aussi comment les voir, comment
les arrêter, et ce qu'il faut lancer sur le serveur.

Rien ne change dans l'application mobile : ces e-mails s'ouvrent dans le navigateur, et toutes les
pages d'achat restent bloquées dans l'app.

---

## 1. En bref

- **Pendant l'essai de 14 jours**, toujours 6 e-mails au plus (comme avant), mais mieux placés :
  une aide concrète au 2e jour, un point « où en êtes-vous » au 7e jour avant la fin (avec les vrais
  chiffres de l'association), puis les rappels de fin d'essai.
- **Chaque mois** (nouveau), le premier jour ouvré : « Votre mois de novembre avec Assokit », avec
  ce qu'Assokit a vraiment fait pour l'association (factures relancées, paiements reçus…). Selon la
  formule, l'e-mail propose Pro, ou le paiement à l'année, ou rien du tout.
- **Préavis de l'accès limité** (contractuel, CGU § 12) : un script à lancer une fois, **après la
  validation des apps** ; 31 jours plus tard, les espaces sans formule passent automatiquement en
  lecture seule.
- **Aucune remise, aucun code promo.** L'offre reste l'essai gratuit de 14 jours. La formule annuelle
  (12 mois payés 10, soit 2 mois offerts) n'est citée que lorsque sa vente est ouverte
  (`cli-formule-annuelle.php --activer`, voir `docs/formule-annuelle.md`).
- **Si personne ne se connecte pendant 7 jours** (nouveau, § 2 bis) : pendant l'essai, le rappel J-7 devient
  « Encore 7 jours pour profiter de votre essai Assokit » avec un bouton « Me reconnecter » (actif dès le `git pull`) ;
  après l'essai, en Démarrage gratuit, l'e-mail du mois devient « Votre espace Assokit vous attend » (au plus un par
  mois, **seulement une fois l'e-mail du mois branché**, après la validation des apps). Jamais aux clients qui paient.
- Tous les e-mails sont signés « L'équipe Assokit », au vouvoiement, et on peut y répondre (la
  réponse arrive à contact@assokit.fr).

---

## 2. Ce qui part, quand, et à qui

Destinataires : les **administrateurs actifs** de l'association (pas les simples membres).

### Pendant l'essai (cron-trial-check.php, déjà planifié toutes les 10 minutes)

| Moment | Objet de l'e-mail | Contenu | Prix ? |
|---|---|---|---|
| **J+2** (2 jours après l'inscription) | « 3 choses qu'Assokit peut faire pour <Nom> dès cette semaine » | 3 réglages concrets, choisis parmi ceux que l'association n'a pas encore faits : importer ses membres, activer les relances automatiques, encaisser en ligne, programmer une facture récurrente, faire signer un devis, poser une question au copilote. Chaque étape a son lien vers la bonne page. Seulement si l'essai a encore plus de 9 jours devant lui (l'essai habituel de 14-15 jours : oui ; un essai raccourci : non, pour ne jamais tomber le même jour ni la veille du J-7), et avec les mêmes exclusions que J-7/J-3/J-1 (souscription pendant l'essai, premier prélèvement SEPA en vérification, client payant). | **Non** |
| **J-7**, essai **actif** | « Votre essai Assokit, en chiffres » | Les vrais chiffres depuis le début de l'essai (factures émises et réglées, devis signés, paiements en ligne, relances, nouveaux membres), puis « Avec Pro, profitez-en chaque mois pour… », le prix de Pro, l'année si elle est ouverte, l'activation « 0 € aujourd'hui » quand c'est possible. | Oui |
| **J-7**, essai **peu actif** | « Encore 7 jours d'essai : on vous aide à démarrer ? » | 2 réglages pour commencer, et une proposition d'aide (« répondez à cet e-mail »). | **Non** |
| **J-7**, **aucune connexion depuis 7 jours** (nouveau) | « Encore 7 jours pour profiter de votre essai Assokit » | Remplace les deux versions ci-dessus quand aucun administrateur ne s'est connecté depuis 7 jours (une association jamais revenue depuis son inscription en fait partie) : jours restants et date de fin, ce qu'Assokit fait concrètement, les vrais chiffres de l'essai s'il y en a, aide (« répondez à cet e-mail »), « mot de passe oublié ? », bouton **« Me reconnecter »**. Voir § 2 bis. | **Non** |
| **J-3** | « Plus que 3 jours d'essai : on garde ce que vous avez construit ? » | Chiffres depuis le début de l'essai, formules, prix. | Oui |
| **J-1** | « Votre essai se termine demain » | Formules, prix. | Oui |
| **Jour de fin** | « Votre essai est terminé : vos données vous attendent » | Ce qui est conservé, formules, prix, bouton « Choisir ma formule ». L'ancien rappel « dernier jour » (J-0) est **fusionné** avec cet e-mail : un seul e-mail ce jour-là. | Oui |
| **J+3** (3 à 10 jours après la fin) | « Vos données vous attendent toujours sur Assokit » | Choisir sa formule en 2 minutes. | Oui |

« Actif » veut dire : au moins une facture émise ou réglée, un devis signé, un paiement en ligne, une
relance ou une facture récurrente partie, ou au moins 5 membres enregistrés depuis le début de l'essai.

Une association qui a souscrit pendant l'essai ne reçoit pas les rappels « choisissez votre formule »
(elle reçoit, comme avant, le rappel du premier prélèvement, qui est un e-mail lié au compte).

### 2 bis. Si personne ne se connecte pendant 7 jours (e-mail d'inactivité, nouveau)

**Ce qui compte comme une connexion** : celle de **n'importe quel administrateur actif** de l'association (si un
administrateur s'est connecté, l'association n'est pas inactive ; les simples membres ne comptent pas) :
- la connexion par la page de connexion, sur le site **ou dans l'app iPhone/Android** (l'app passe par la même page ;
  c'est la date « Dernière connexion » des fiches) ;
- une page vue ou une action sur le site ou dans l'app (journal d'activité, agent « AssokitApp » compris) ;
- l'ouverture de l'app (le téléphone renvoie son jeton de notifications à chaque retour au premier plan) ;
- l'inscription elle-même, qui compte comme la connexion du jour 0 (ou la validation d'un espace demandé depuis l'iPhone).
Les pages vues par le Fondateur **en incarnation** ne comptent pas. « 7 jours » = 7 jours calendaires, heure de Paris.

**Pendant l'essai** (cron-trial-check.php, **actif dès le `git pull`**) : au plus **un** e-mail d'inactivité par essai.
- Si, le jour du **J-7**, personne ne s'est connecté depuis 7 jours, le J-7 **prend la forme « reconnexion »** (tableau
  ci-dessus) : un seul e-mail ce jour-là, qui compte comme l'e-mail d'inactivité de l'essai.
- Sinon, un e-mail séparé « Encore N jours pour profiter de votre essai Assokit » (même contenu, N = jours restants
  exacts) part dès que l'association est inactive depuis 7 jours, mais **jamais le même jour qu'un autre e-mail d'essai,
  ni dans les 2 jours qui le précèdent ou le suivent** (J+2, J-7, J-3, J-1, fin, qu'ils soient partis ou à venir ; et le
  rappel du préavis d'accès limité), et **jamais dans les 2 derniers jours** de l'essai (J-1 et la fin s'en chargent).
  S'il tombe trop près d'un autre e-mail, il est **décalé** au premier jour possible.
- Conséquence : dans l'essai habituel de 14 jours, c'est toujours le J-7 qui joue ce rôle (une association revenue au
  2e jour puis disparue reçoit le J-3 habituel) ; l'e-mail séparé ne part que dans un essai plus long (prolongé par vous).
- Mêmes exclusions que les autres rappels : client payant, abonnement souscrit pendant l'essai, premier prélèvement en
  vérification, association suspendue ou fermée, démos et comptes d'examen, adresses désinscrites ; et, pour l'e-mail
  séparé, une association qui paie l'option « Site internet ». Une prolongation de l'essai ne redonne pas d'e-mail.
- Pour une **TPE / entreprise** (type choisi à l'inscription), le texte parle de « votre structure », de clients, devis
  et factures, jamais de dons, de cotisations ni de membres (les dons lui sont fermés).
- Aucun prix dans cet e-mail : le J-3, le J-1 et la fin présentent les formules.

**Après l'essai, en Démarrage gratuit** (cron-mois-assokit.php, **qui n'est pas encore planifié** : rien ne part avant
que vous branchiez l'e-mail du mois, après la validation des apps, § 5 étape 5) : quand le mois écoulé n'a **aucun
chiffre** (ce qui, avant, n'envoyait rien) et qu'aucun administrateur ne s'est connecté depuis 7 jours, l'e-mail du mois
prend la forme « **Votre espace Assokit vous attend — <Nom>** » : vos données sont là (« Tout est conservé : 42 membres,
7 factures… », compté en base), ce que Pro fait chaque mois, le prix de Pro lu en base (HT, sans engagement), l'année
seulement si la vente est ouverte, l'accès limité seulement s'il est annoncé, la note de TVA, bouton **« Me reconnecter »**.
- au plus **un par mois** : il prend la place de l'e-mail commercial du mois (plafond commun) ;
- **jamais dans les 7 jours** d'un autre e-mail d'Assokit (essai, mois, préavis ou rappel d'accès limité, déjà parti ou
  prévu dans les 7 jours), jamais moins de 10 jours après la fin de l'essai (la relance J+3 a sa place) ;
- jamais à une association cliente (Essentiel, Pro, Équipe, Sur-mesure, offre fondateur, abonnement Stripe actif, en
  retard de paiement ou en attente, souscription pendant l'essai) ; **ni à une association qui paie encore l'option
  « Site internet »** (abonnement distinct, par carte, SEPA ou virement, actif, en retard ou en attente de paiement :
  il continue quand la formule repasse en Démarrage). Cette dernière règle vaut aussi pour le récapitulatif du mois
  Démarrage, qui présente Pro ;
- **arrêt après 6 e-mails Démarrage** (récapitulatifs et « reconnexion » confondus) restés sans reconnexion.
Un mois qui a des chiffres garde le récapitulatif habituel (qui dit déjà « Vos données sont là » et présente Pro).

Les deux boutons mènent à la **page de connexion** du site (`https://assokit.fr/connexion?src=inactivite-essai` ou
`?src=inactivite-demarrage`) : **aucun lien de connexion automatique**, aucun jeton dans l'e-mail. Une personne déjà
connectée arrive directement sur son tableau de bord. Pied « Me désinscrire » et en-tête de désinscription en un clic,
comme tous les e-mails commerciaux.

### Chaque mois (cron-mois-assokit.php, nouveau)

Le **premier jour ouvré du mois** (jours fériés exclus), entre 8 h et 19 h, sur le mois écoulé.
Objet : « Votre mois de novembre avec Assokit — <Nom> » (« Votre mois d'avril », « d'août », « d'octobre » : élision). **Seulement si au moins un chiffre réel du
mois est supérieur à zéro** : sinon, rien ne part.

| Formule de l'association | Ce que dit l'e-mail | Bouton |
|---|---|---|
| **Démarrage** (essai terminé, résiliée, impayé) | Ses chiffres du mois, « Vos données sont là » (membres, factures… conservés et exportables), puis Pro : prix lu en base, HT, sans engagement, annulable ; l'année si la vente est ouverte. **Arrêt après 6 e-mails Démarrage envoyés** (récapitulatifs et « reconnexion ») sans reconnexion réelle depuis (une connexion ou une page vue par un membre ; les visites du Fondateur en incarnation ne comptent pas). Un mois sans aucun chiffre n'envoie pas de récapitulatif : si aucun administrateur ne s'est connecté depuis 7 jours, il envoie à la place l'e-mail « reconnexion » (§ 2 bis), sinon rien. | Voir les formules (récapitulatif) / Me reconnecter |
| **Essentiel**, avec une jauge à 80 % ou plus (membres, e-mails du mois ou crédits IA du mois) | Ses chiffres, la jauge (« vous comptez 18 membres sur les 20 que permet Essentiel »), et ce que Pro apporte (volumes lus en base). | Comparer les formules |
| **Essentiel**, sans jauge haute | Ses chiffres seulement. Aucune vente. | Ouvrir mon espace |
| **Pro, Équipe, offre fondateur** | Ses chiffres, un merci. Si l'abonnement est **mensuel par carte ou SEPA**, que la vente à l'année est ouverte **et que l'association paie le prix actuel de la grille** (prix Stripe de son abonnement relu une fois, mensuel, du montant affiché) : une ligne sobre (« 219,90 € HT/an au lieu de 263,88 € HT sur 12 mois, soit 43,98 € HT d'économie ; répondez à cet e-mail »). Ancien prix gardé (ancienne formule historique, prix d'avant un changement de grille) ou Stripe illisible : pas de ligne, jamais un « au lieu de » faux. Le passage à l'année se fait ensuite avec `cli-formule-annuelle.php --passer-annuel`. | Ouvrir mon espace |

Jamais d'e-mail du mois : pendant un essai en cours, à une association qui a souscrit pendant
l'essai ou dont le premier paiement est en vérification, au Sur-mesure, ni à une association qui a
reçu un e-mail d'essai dans les 7 derniers jours.

Les chiffres sont comptés directement en base, en lecture seule, sur le mois demandé : brouillons,
factures annulées, avoirs et paiements de test ne comptent jamais ; le compte qui a créé l'association
n'est pas un « nouveau membre » ; aucun texte n'est écrit par l'IA ; jamais d'« adhérents à jour ».
Exemple : « Assokit a relancé pour vous 6 factures ; 4 ont été payées depuis. »

### Préavis de l'accès limité (cli-preavis-lecture-seule.php, à lancer une fois)

| Moment | Objet | À qui |
|---|---|---|
| Le jour où vous lancez `--envoyer --apres-examen` | « À partir du 18 janvier 2027, accès limité pour les espaces sans formule — <Nom> » | Associations sans formule (Démarrage) et associations en essai sans souscription |
| 7 jours avant la date d'effet (automatique, cron-trial-check) | « Rappel : à partir du 18 janvier 2027, … » : « Comme annoncé… évolue dans N jours, le … » (délai réel, calculé à l'envoi) | Les associations concernées à ce moment-là **qui ont reçu le préavis** |
| Même moment, association concernée qui n'a **pas** reçu le préavis (inscrite ou passée en Démarrage depuis) | « À partir du 18 janvier 2027, … » : première annonce, sans « Comme annoncé » ni « 30 jours », avec le délai réel (« dans 5 jours, le … ») | Ces associations-là |
| Date d'effet, à 0 h heure de Paris (automatique) | — | L'accès limité s'active : données consultables et exportables, plus rien ne se crée, ne se modifie ni ne s'envoie ; les pages de cotisation déjà diffusées restent ouvertes 60 jours. |

L'e-mail dit ce qui change et comment l'éviter (choisir une formule : « au mois, sans engagement », et, si
la vente est ouverte, « à l'année (12 mois pour le prix de 10, résiliation effective à la fin de l'année
payée) »). C'est un **e-mail lié au contrat** : sa partie contractuelle part à tous, y compris aux adresses
désinscrites des offres. Deux versions :
- **avec offre** (prix d'Essentiel et de Pro, l'année, bouton « Choisir ma formule ») : seulement avec le pied
  d'opposition (« Vous pouvez vous opposer à recevoir nos offres… », lien « Me désinscrire ») et l'en-tête de
  désinscription en un clic, comme les e-mails commerciaux ;
- **informative** (date d'effet, ce qui change, « choisissez une formule depuis Mon abonnement », ni prix ni
  bouton ni lien de désinscription) : adresses désinscrites des offres ou opposées à la prospection, ou lien
  de désinscription impossible à signer.

Dans l'application, rien ne vend : l'espace en accès limité affiche le message neutre existant
(« Votre espace est en accès limité : vos données restent consultables et exportables. »), sans prix
ni bouton d'achat. Les comptes de démonstration (formule Sur-mesure) ne sont jamais concernés :
`--envoyer` est **refusé** tant qu'une association de démonstration ou d'examen (demo…, df-suivie-…,
focus-point-…, DEMO F, ou contenant un compte d'examen) serait en Démarrage ou en essai sans souscription ;
`--simuler` les liste.

Les e-mails d'essai, une fois le préavis envoyé, ajoutent une phrase : « À partir du 18 janvier 2027,
un espace sans formule passe en accès limité : … ».

### Qui ne reçoit JAMAIS d'e-mail commercial ni de prix

La garde commune (`ak_marketing_mail_allowed`, marketing-helpers.php) refuse :
les comptes de démonstration et d'examen (demo@, apple.review@, demo-review@, comptes @demo-f, toute
adresse @assokit.fr) ; les associations de démonstration (DEMO F, démos commerciales, demo-…,
df-suivie-…, focus-point-…) ou qui contiennent un de ces comptes ; les demandes d'espace iPhone en
attente ; les associations fermées ou suspendues à la main ; les adresses désinscrites ; les prospects
« unsubscribed » ; toute personne qui n'est pas administrateur actif.
Le préavis passe par la même garde, sauf la désinscription (c'est un e-mail lié au contrat).

### Rythme et désinscription

- **Au plus un e-mail commercial par mois et par association** en dehors de la séquence d'essai, tous
  e-mails de ce socle confondus (récapitulatif du mois, futurs e-mails d'offre).
- Une désinscription vaut **partout** : l'adresse est notée dans `marketing_optouts` et, si elle figure
  dans vos listes de prospection (`asso_prospects`), elle y passe à « unsubscribed » : vos campagnes
  (Fondateur › Campagnes) et la séquence de prospection ne lui écrivent plus. Une réinscription ne la remet
  pas dans la prospection, mais elle fait repartir les offres et récapitulatifs d'Assokit (la page le
  confirme, et c'est vrai même pour une ancienne prospecte devenue cliente). Attention : vos campagnes et la prospection ne passent pas par ce socle et ne
  comptent pas dans le plafond mensuel : **n'importez pas vos clients dans vos listes de prospection.**
- Chaque e-mail commercial a en pied « Vous recevez cet e-mail parce que vous administrez <Nom> sur
  Assokit. Me désinscrire… » et l'en-tête de désinscription en un clic (Gmail, Outlook…). La page
  /desinscription-assokit ne demande pas de connexion.
- Les e-mails liés au compte (factures, sécurité, prélèvement à venir, préavis) partent toujours.

---

## 3. Voir ce qui part

```
/usr/local/bin/php cli-relances-achat.php
```
affiche : pause ou non, formule annuelle citée ou non, e-mails d'inactivité en service ou coupés, date de l'accès
limité, nombre de désinscrits, e-mails partis sur 30 jours par type, **nombre d'e-mails d'inactivité partis sur 30 jours**
(essai, J-7 « reconnexion », Démarrage), associations examinées pour l'e-mail du mois.

Pour voir **qui recevrait aujourd'hui l'e-mail d'inactivité** (et pourquoi les autres non : « connexion il y a 2 jours »,
« trop près de l'e-mail J-3 », « e-mail d'Assokit reçu le … », « aucun destinataire autorisé » pour une démo, un compte
d'examen ou une adresse désinscrite, « récapitulatif du mois » quand le mois écoulé a des chiffres, « option Site
internet en cours »…), sans rien envoyer ni écrire. La partie Démarrage applique les mêmes règles que
`cron-mois-assokit.php` (démos exclues, garde des destinataires, mois avec chiffres = récapitulatif) :
```
/usr/local/bin/php cli-relances-achat.php --simuler-inactivite
/usr/local/bin/php cli-relances-achat.php --simuler-inactivite --apercus=/home/pura7044/apercus-inactivite
```

Avant un envoi, pour voir **qui recevrait quoi** sans rien envoyer :
```
/usr/local/bin/php cron-mois-assokit.php --simuler --maintenant
/usr/local/bin/php cron-mois-assokit.php --simuler --maintenant --apercus=/home/pura7044/apercus-mois   (aperçus « reconnexion-… » compris)
/usr/local/bin/php cli-preavis-lecture-seule.php --simuler
```
(`--apercus=` écrit un fichier HTML par e-mail dans le dossier indiqué : ouvrez-les dans un navigateur.
Choisissez un dossier hors de public_html.)

La sortie des crons (e-mail du cPanel) montre aussi chaque refus : « · Org #… non envoyé (motif) ».

Pour le suivi des clics, chaque bouton vers les formules porte `?src=…` (par exemple
`/mon-asso-plan?src=mois-demarrage`, `?src=essai-j7-actif`). Ces paramètres ne sont pas encore
enregistrés par la page : ils serviront au futur tableau de suivi.

Dans phpMyAdmin : table `marketing_envois` (un e-mail commercial par ligne ; types `essai-inactif`, `essai-j7-inactif`
et `demarrage-inactif` pour l'inactivité), `marketing_optouts` (désinscriptions), `cron_envois` (jobs `trial-check` —
clé `inactif:<jour d'inscription>` pour l'inactivité pendant l'essai —, `mois-assokit`, `inactivite` — clé
`demarrage:AAAA-MM` —, `lecture-seule`, `marketing`).

## 4. Arrêter

| Je veux arrêter… | Commande |
|---|---|
| **tous** les e-mails commerciaux (essai et mois), tout de suite | `/usr/local/bin/php cli-relances-achat.php --pause` (reprendre : `--reprendre`). Pendant la pause, les e-mails d'essai prévus ne repartent pas à la reprise ; l'e-mail du mois attend la reprise s'il est encore dans sa semaine. |
| seulement l'e-mail du mois | supprimer la tâche `cron-mois-assokit.php` dans le cPanel |
| seulement les e-mails d'inactivité (J-7 « reconnexion », e-mail séparé de l'essai, « Votre espace Assokit vous attend ») | `/usr/local/bin/php cli-relances-achat.php --inactivite-off` (remettre : `--inactivite-on`). Le J-7 reprend alors ses deux formes d'avant, et l'e-mail du mois reste le récapitulatif. |
| l'accès limité avant sa date | `/usr/local/bin/php cli-preavis-lecture-seule.php --annuler` (les préavis déjà partis ne se reprennent pas : prévenez les associations ; un nouvel `--envoyer` renvoie le préavis à tous avec la nouvelle date) |
| l'accès limité en urgence, même après sa date | ajouter `define('AK_DEMARRAGE_READONLY_LIVE', false);` dans config.php |

---

## 5. À lancer en production

En SSH, depuis `~/public_html` :

1. Récupérer le code **et passer les 3 migrations dans la foulée** (une seule ligne : cron-trial-check tourne
   toutes les 10 minutes et la nouvelle séquence d'essai part dès le `git pull`) :
   ```
   git pull && /usr/local/bin/php migrations/run.php 2026-12-18-emails-assokit-opposition.sql && /usr/local/bin/php migrations/run.php 2026-12-18-formule-annuelle.sql && /usr/local/bin/php migrations/run.php 2026-12-18-relances-achat.sql
   ```
   Chaque migration doit finir par « … OK, 0 erreur(s) ». (Si un passage du cron tombe entre les deux, rien
   n'est perdu : le journal des e-mails commerciaux, `marketing_envois`, est créé à la volée au premier envoi,
   avec la même définition que la migration, qui reste relançable.)
2. Vérifier les fichiers :
   ```
   for f in relances-achat-helpers.php lecture-seule-date.php marketing-helpers.php desinscription-assokit.php cron-trial-check.php cron-mois-assokit.php cron-coach-ia.php cron_subscriptions.php cron-email-templates.php cli-preavis-lecture-seule.php cli-relances-achat.php cli-formule-annuelle.php annual-billing-helpers.php plan-helpers.php stripe-sync-helpers.php stripe-plan-change-helpers.php stripe-setup-helpers.php stripe-create-payment-intent.php stripe-change-plan.php mon-asso-plan.php mon-asso-paiement.php mon-asso-paiement-success.php mon-asso-annuler-abonnement.php tarifs.php; do /usr/local/bin/php -l $f || echo "ERREUR : $f"; done
   ```
   Aucune ligne « ERREUR » ne doit apparaître.
3. (Migrations : déjà passées à l'étape 1. Relançables sans risque si besoin, dans le même ordre.)
4. Dès le `git pull`, la nouvelle séquence d'essai part toute seule (cron-trial-check est déjà
   planifié), **y compris le J-7 « reconnexion » et l'e-mail d'inactivité de l'essai** (§ 2 bis ; aucune migration
   nouvelle pour eux : ils utilisent les tables déjà créées). Pour voir avant qui les recevrait :
   `/usr/local/bin/php cli-relances-achat.php --simuler-inactivite`. Vérifier l'état : `/usr/local/bin/php cli-relances-achat.php`. La ligne « Horloges » doit
   finir par « OK » : PHP et MariaDB à l'heure de Paris. Sinon, vérifiez
   `/usr/local/bin/php -r 'echo date_default_timezone_get();'` (attendu : Europe/Paris) et
   `SELECT NOW(), @@global.time_zone, @@system_time_zone;` dans phpMyAdmin, et faites-le corriger avant de
   brancher l'e-mail du mois (la fenêtre de 8 h à 19 h et l'accès limité à 0 h sont calculés à l'heure de
   Paris ; le plafond mensuel et les délais comparent l'heure de PHP et celle de MariaDB).
   Vous pouvez relancer « Configurer Stripe automatiquement » sans crainte : tant que la vente à l'année n'a
   pas été préparée (`cli-formule-annuelle.php --preparer-prix`, après la validation des apps), aucun prix
   annuel n'est créé chez Stripe.
5. **E-mail du mois : à brancher APRÈS la validation des apps et la mise à jour de la page
   Confidentialité (§ 7 ci-dessous)**. Dans le cPanel › Tâches cron, ajouter :
   ```
   3,18,33,48 * * * * /usr/local/bin/php /home/pura7044/public_html/cron-mois-assokit.php
   ```
   (toutes les 15 minutes ; le script ne fait rien hors de sa fenêtre, et chaque association n'est
   examinée qu'une fois par mois). Avant le premier envoi, regarder la simulation (§ 3).
   C'est **ce branchement qui met aussi en service l'e-mail « reconnexion » du Démarrage** (§ 2 bis) : rien d'autre à
   faire, et rien ne part avant. Pour brancher l'e-mail du mois sans lui : `cli-relances-achat.php --inactivite-off`
   (mais le J-7 « reconnexion » de l'essai s'arrête aussi).
6. **Préavis de l'accès limité** (une seule fois, quand vous le décidez, **après la validation des deux
   apps** : le jour d'effet, l'accès limité se voit aussi dans l'app) :
   ```
   /usr/local/bin/php cli-preavis-lecture-seule.php --simuler
   /usr/local/bin/php cli-preavis-lecture-seule.php --envoyer --apres-examen
   ```
   Dans la simulation, vérifiez qu'**aucune** ligne « ! Associations de démonstration ou d'examen qui
   passeraient en accès limité » n'apparaît : sinon, passez-les d'abord en Sur-mesure (`--envoyer` est
   refusé tant qu'il en reste). Sans `--apres-examen`, `--envoyer` est refusé.
   La date d'effet est aujourd'hui + 31 jours, à 0 h heure de Paris (`--date=AAAA-MM-JJ` pour une date
   plus tardive ; une date plus proche est refusée) : même lancé le soir, le préavis laisse 30 jours pleins.
   Si la commande s'interrompt, relancez-la le jour même : elle reprend sans doublon. Une reprise est
   refusée s'il reste moins de 31 jours avant la date et que des associations n'ont pas encore reçu le
   préavis : `--annuler`, puis un nouvel `--envoyer --apres-examen`. Rien d'autre à faire : rappel à J-7 et
   activation à la date sont automatiques.
   Le jour d'effet, vous pouvez aussi ajouter `define('AK_DEMARRAGE_READONLY_LIVE', true);` dans
   config.php : cela ne change rien au fonctionnement, mais fait apparaître dans les CGU la phrase qui
   décrit l'accès limité (« consultable et exportable, mais rien ne peut plus y être créé… ») : cgu.php
   la conditionne à cette constante, et ce fichier, affiché dans l'app, n'est pas modifié ici.
7. **Formule annuelle** (après la validation des apps et le texte des CGU, `docs/formule-annuelle.md`) :
   `cli-formule-annuelle.php --preparer-prix`, puis `--activer`. Avant l'ouverture : test une fois en mode
   test Stripe de la montée annuelle avec une carte refusée et une carte 3-D Secure (aucun « Paiement à
   régulariser » ne doit partir).

---

## 6. Fichiers

| Fichier | Rôle |
|---|---|
| `relances-achat-helpers.php` (nouveau) | Textes et règles : gabarit d'e-mail, réglages du J+2, chiffres de l'essai, jauges, activité réelle, e-mail du mois, préavis ; **inactivité** : dernière connexion d'une association (`ak_ra_last_connection`), règles essai et Démarrage (`ak_ra_inactif_essai_motif`, `ak_ra_j7_reconnexion`, `ak_ra_inactif_demarrage_motif`), textes (`ak_ra_inactif_essai_mail`, `ak_ra_inactif_demarrage_mail`) |
| `cron-mois-assokit.php` (nouveau) | E-mail du mois (et sa forme « reconnexion » pour le Démarrage) |
| `cli-preavis-lecture-seule.php` (nouveau) | Préavis de l'accès limité, date d'effet en base |
| `cli-relances-achat.php` (nouveau) | État (dont les e-mails d'inactivité sur 30 jours), pause, reprise, `--simuler-inactivite`, `--inactivite-off` / `--inactivite-on` |
| `lecture-seule-date.php` (nouveau) | Lit la date d'effet en base et active l'accès limité le jour venu (0 h, heure de Paris) |
| `migrations/2026-12-18-relances-achat.sql` (nouveau) | Table `assokit_reglages` |
| `cron-trial-check.php` | Séquence d'essai (J+2, J-7 selon l'usage ou « reconnexion », e-mail d'inactivité, fusion J-0 / fin) et rappel du préavis |
| `marketing-helpers.php` (nouveau) | Garde, désinscription (reportée sur `asso_prospects`), plafond mensuel, chiffres sur une période (`ak_orgs_period_facts`), phrases, garde sans désinscription pour le contrat, démo (`ak_marketing_demo_org_reason`), pause |
| `desinscription-assokit.php` (nouveau) | Page publique de désinscription (lien signé, sans connexion) |
| `plan-helpers.php` | Seconde condition de l'accès limité, **inactive tant qu'aucune date n'est en base** (ajout seulement) |
| `cron-coach-ia.php` | Charge `lecture-seule-date.php` : le coach s'arrête aussi pour les espaces en accès limité le jour venu |
| `plan-controls.php` | **Non modifié** (fichier chargé par l'app) : il charge plan-helpers.php avant de lire l'accès limité |
| `cron-email-templates.php` | Anciens modèles `essai_j7/j3/j0` supprimés (plus appelés) |

---

## 7. Ce qui attend la validation des apps (Apple et Google)

Ces fichiers sont affichés dans l'application : ils ne sont pas modifiés pendant l'examen.

1. **Page Confidentialité, § 3** (`confidentialite.php`, ouverte dans l'app). Aujourd'hui, elle ne
   parle que des e-mails « de fin de période d'essai et des formules disponibles ». **À faire dès la
   validation des apps** : la séquence d'essai, active dès le `git pull`, envoie déjà l'aide J+2 et, à J-7 /
   J-3, les chiffres réels de l'association, montants compris (factures réglées, paiements en ligne), à ses
   propres administrateurs ; et en tout cas **avant** de brancher l'e-mail du mois. Remplacer cette ligne par :

   > **Vous informer par e-mail** pendant votre période d'essai (prise en main, fin de l'essai, formules
   > disponibles) et, au plus une fois par mois, vous adresser le récapitulatif de l'activité de votre
   > association sur Assokit, accompagné le cas échéant d'une présentation de nos formules — *intérêt
   > légitime*. Chaque e-mail contient un lien pour vous désinscrire en un clic ; vous pouvez aussi vous
   > y opposer à contact@assokit.fr. Les e-mails liés à votre compte et à votre contrat (factures,
   > sécurité, évolution des conditions) continuent de vous parvenir. Pour un espace sans formule, nous
   > cessons l'envoi du récapitulatif après six récapitulatifs restés sans connexion à votre espace.
   > Si personne ne s'est connecté à votre espace depuis 7 jours, nous pouvons vous écrire pour vous proposer de
   > vous y reconnecter (au plus une fois pendant l'essai, puis au plus une fois par mois).

   et ajouter au § sur le journal d'activité qu'il sert aussi à savoir si l'association utilise encore
   son espace (date de la dernière connexion d'un administrateur, sur le site ou dans l'app : pour envoyer
   l'e-mail « reconnexion » et pour cesser les récapitulatifs). Le J-7 « reconnexion », actif dès le `git pull`,
   reste un e-mail de l'essai (« vous informer pendant votre période d'essai ») ; ce complément est à faire dès
   la validation des apps, et en tout cas avant de brancher l'e-mail du mois.
2. **Déclarations de confidentialité des stores** (`mobile/store/app-store/confidentialite-app.md`,
   `mobile/store/google-play/securite-des-donnees.md`). L'adresse e-mail est déjà déclarée pour
   « Publicité ou marketing du développeur » (Apple) et « Publicité ou marketing » (Google). Par
   prudence, ajouter la même finalité à « Interaction avec le produit » (le journal d'activité décide
   de l'arrêt du récapitulatif) et à « Autres informations financières » (les chiffres du mois cités
   dans l'e-mail). Déclarer plus n'est jamais reproché. À faire après la validation : sur Google
   Play, la mise à jour du formulaire repasse en examen.
3. **Encart « Ce mois-ci » du tableau de bord** (`dashboard.php`, affiché dans l'app) et **boutons
   « limite atteinte »** sur les messages de quota (messages partagés avec l'app) : prévus au plan,
   non faits ici. Dans l'app, ils devront rester sans prix ni bouton d'achat.
4. **CGU** : appliquer `docs/patch-cgu-formule-annuelle.diff` avant d'ouvrir la vente à l'année, et,
   le jour d'effet de l'accès limité, faire apparaître la phrase de l'accès limité (§ 5, étape 6).

---

## 8. Testé au banc

Banc privé (copie du site et de la base, faux Resend qui capture les e-mails, faux Stripe) :
`/tmp/…/scratchpad/conversion/lot-a/emails/` — `test-emails.php` : simulation complète d'un mois avec les
vrais scripts (75 contrôles, tous bons), dont : textes des e-mails d'essai (« Choisir ma formule », un seul
« sans engagement », dates en toutes lettres), préavis refusé sans `--apres-examen`, refusé tant qu'une démo
est en Démarrage, date à J+31, version sans prix pour une adresse désinscrite, reprise tardive refusée, coach
IA arrêté le jour d'effet, désinscription reportée sur la prospection, aucun e-mail vers une démo ou un compte
d'examen. Aussi : socle (79 contrôles), cron d'essai (14), formule annuelle (59, dont la montée annuelle avec
carte refusée : rien ne change, et l'appel conforme aux règles de Stripe sur les mises à jour en attente).

Application : 4 238 réponses (13 comptes × iPhone et Android × pages et API de l'app) comparées entre le code
d'avant (HEAD) et ce code, migrations passées : **aucune différence**, hors la nouvelle page
`/desinscription-assokit` (inexistante avant ; dans l'app, sans lien, elle affiche seulement « Lien invalide
ou incomplet »). Toutes les pages d'abonnement et de paiement renvoient l'app vers son tableau de bord (302).

Aperçus HTML de chaque modèle, avec les données du banc : `/tmp/…/scratchpad/conversion/lot-a/apercus/`
(16 modèles, dont `preavis-lecture-seule-desinscrit.html`).

Seconde relecture (banc `/tmp/…/scratchpad/correcteur-c3/`, copies privées des bases) : e-mails 84 contrôles,
socle 79, cron d'essai 14, formule annuelle 59, plus un test par correction (`lota/t-c3-essai.php` 7 ;
`annuel/t-c3-annuel.php` 18 ; `annuel/t-c3-page.sh` 2) : facture refusée ou 3-D Secure d'une montée annuelle
sans impayé ; panne passagère de Stripe sans prix mensuel posé sur un annuel ; rappel du préavis avec le délai
réel et première annonce pour qui ne l'a pas reçu ; pied d'opposition sur la version avec offre ; « Votre mois
d'avril » ; ligne annuelle seulement au prix réellement payé ; J+2 avec les exclusions des rappels et jamais
avec un J-7 ; journal créé avant la migration ; aucun prix annuel créé avant `--preparer-prix` ; invitation
annuelle jamais à l'offre fondateur ; réinscription d'une ancienne prospecte ; année « payée d'avance ».
Application, HEAD sans migration contre ce code avec les 3 migrations : 3 159 réponses (13 comptes dont demo@,
apple.review@, les comptes @demo-f et reviewer-ios, × iPhone, Android et navigateur) : app identique hors
`/desinscription-assokit` et un ordre d'affichage aléatoire du tableau de bord (qui varie aussi d'un appel à
l'autre sur HEAD) ; navigateur : seulement des espaces et des règles CSS inutilisées tant que l'annuel est fermé.

**E-mails d'inactivité** (banc `/tmp/…/scratchpad/inactivite/`, copies privées des bases, faux Resend) :
`c3/lota/test-inactivite.php`, 87 contrôles, tous bons, avec les vrais scripts : association inscrite il y a 7 jours et
jamais revenue → un seul e-mail au J-7, forme « reconnexion » ; second passage → rien ; app iPhone ouverte il y a 2 jours,
page vue dans l'app Android, connexion dans l'app, autre administrateur connecté → rien ; incarnation du Fondateur non
comptée ; simple membre non compté ; calendrier (jamais à 9 jours ou moins de la fin, J+2 et rappel du préavis à distance,
e-mail décalé de 1 à 3 jours puis parti) ; J-1 seul les 2 derniers jours ; démo, compte d'examen Apple/Google, désinscrit,
client payant, souscription pendant l'essai, abonnement en retard → rien ; prolongation de l'essai → pas de second e-mail ;
Démarrage : un « reconnexion » (prix lu en base, note de TVA, pied et List-Unsubscribe), rien si un autre e-mail
d'Assokit a moins de 7 jours (essai, préavis), si le plafond du mois est pris, après 6 e-mails sans reconnexion, ou moins
de 10 jours après la fin de l'essai ; un seul par mois, de nouveau le mois suivant ; rien par cron-trial-check ; coupure
par `--inactivite-off`. Après relecture : option « Site internet » payée par carte, par virement ou en retard → ni
« reconnexion » ni récapitulatif Démarrage, ni e-mail d'inactivité pendant l'essai (option terminée → de nouveau
concernée) ; TPE → textes sans dons, cotisations ni membres ; `--simuler-inactivite` : démos absentes, « aucun
destinataire autorisé » pour un désinscrit ou un compte d'examen, mois avec chiffres annoncé comme récapitulatif.
Tests existants relancés (socle 79, cron d'essai 14, t-c3-essai 7, e-mails 84, formule annuelle
59 + 18 + 2) : tous bons. Dans `test-emails.php`, les deux associations « J-7 actif » et « J-7 peu actif » ont reçu une
connexion il y a 2 et 3 jours dans les données de test : sans connexion depuis l'inscription, elles relèvent désormais,
comme voulu, du J-7 « reconnexion ». Application : 3 432 réponses (13 comptes dont demo@, apple.review@, les comptes
@demo-f et reviewer-ios, × iPhone, Android et navigateur, pages et API de l'app) comparées entre HEAD et ce code :
identiques, hors 5 tableaux de bord dont la suggestion « projet qui n'a plus bougé » est tirée au hasard entre deux
projets ex aequo (elle varie aussi d'un appel à l'autre sur HEAD). Aperçus : `/tmp/…/scratchpad/inactivite/apercus/`.

Non vérifié au banc (faux Stripe) : le passage à l'année et la montée annuelle contre le vrai Stripe. À faire
une fois en mode test Stripe avant d'ouvrir la vente à l'année (`docs/formule-annuelle.md`).
