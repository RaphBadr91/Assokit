# Mise en service des paiements Stripe

Guide pas à pas pour activer le paiement des abonnements Assokit par carte bancaire, Apple Pay, Google Pay et prélèvement SEPA. Aucune compétence technique n’est nécessaire, sauf pour les deux commandes de l’étape 1 sur le serveur.

Formules vendues (grille du 4 décembre 2026) : **Essentiel à 14,99 € HT/mois** (jusqu’à 20 membres), **Pro à 21,99 € HT/mois** (slug technique `assokit`, jusqu’à 500 membres) et **Équipe à 59,99 € HT/mois** (jusqu’à 3 000 membres). Le **Sur-mesure** est sur devis (paiement sur facture ou par virement, jamais par carte). L’**offre fondateur** (clients de la première heure, 14,99 € HT/mois garantis 12 mois, masquée) n’est jamais vendue en ligne : elle se paie sur facture ; elle a son propre prix Stripe (ce n’est plus le prix de Pro), qui ne sert qu’à un éventuel abonnement par carte rattaché. L’option **domaine personnel** n’est **plus vendue** tant que la fonction n’est pas livrée. L’option **Site internet Assokit** (facultative, avec toute formule payante) coûte **60,00 € HT de création, puis 15,00 € HT/mois**, avec un **engagement minimum de 12 mois** à compter de la première mensualité (CGU, article 4 bis) ; ses prix se règlent dans Pilotage › Tarifs & TVA. Tant que RBPS est en franchise de TVA, ces montants sont prélevés tels quels : « TVA non applicable (art. 293 B du CGI) : le prix HT est le prix payé. » (Si la TVA à 20 % s’applique un jour : Essentiel 17,99 € TTC, Pro 26,39 € TTC, Équipe 71,99 € TTC.)

> **Grille du 4 décembre 2026 : Essentiel 14,99 € HT/mois et 20 membres, Pro 21,99 € HT/mois et 500 membres, offre fondateur 14,99 € HT/mois** (avant : Essentiel 19,99 € et 50 membres, Pro et offre fondateur 20,99 €, et 29,99 € encore avant). Les prix viennent de la base (`asso_plans.price_cents` : 1499, 2199, 5999, fondateur 1499) : une base installée avec une ancienne grille est mise à jour par la migration `2026-12-04-grille-1499-2199.sql` (étape 1 bis). Équipe, le Sur-mesure, l’essai Pro de 14 jours et l’option Site internet ne changent pas.

> **Noms des menus Stripe.** Le tableau de bord Stripe change régulièrement ses intitulés. Chaque étape donne le nom du menu **et** un lien direct : en cas de doute, suivez le lien. Pour passer du mode test au mode réel, utilisez l’interrupteur « Mode test » (ou « Environnement de test ») en haut à droite du tableau de bord.

---

## Ce qu’il faut créer et activer dans Stripe

**Réponse courte : rien à créer à la main.** Le bouton **« Configurer Stripe automatiquement »** (Pilotage › Config Stripe, étape 4 ci-dessous) crée ou retrouve tout, en mode test puis en mode réel, sans aucune saisie :

| Ce qui est vendu | Produit Stripe | Prix Stripe (HT, `tax_behavior` exclusif) | Clé de recherche (`lookup_key`) | Où Assokit garde l’identifiant |
|---|---|---|---|---|
| Formule **Essentiel** | `ak_formule_ak-essentiel` | 14,99 € HT, mensuel | `ak_formule_ak-essentiel_mensuel` | Plans tarifaires (`asso_plans.stripe_price_id_monthly`) |
| Formule **Pro** (slug `assokit`) | `ak_formule_assokit` | 21,99 € HT, mensuel | `ak_formule_assokit_mensuel` | idem |
| Formule **Équipe** | `ak_formule_ak-equipe` | 59,99 € HT, mensuel | `ak_formule_ak-equipe_mensuel` | idem |
| **Offre fondateur** (masquée, jamais vendue en ligne) | `ak_formule_fondateur` | 14,99 € HT, mensuel (seulement pour un abonnement par carte rattaché ; aujourd’hui, paiement sur facture) | `ak_formule_fondateur_mensuel` | idem |
| **Sur-mesure** | aucun | aucun prix (sur devis, paiement sur facture) | — | — |
| **Option Site internet** : mensualité | `ak_option_site_internet` | **15,00 € HT, mensuel** | `ak_option_site_internet_mensuel` | Config Stripe (`site_monthly_price_id`) |
| **Option Site internet** : création | `ak_option_site_internet` | **60,00 € HT, paiement unique** | `ak_option_site_internet_creation` | Config Stripe (`site_setup_price_id`) |

- Les montants viennent de la base : formules dans Pilotage › **Plans tarifaires**, option Site internet dans Pilotage › **Tarifs & TVA** (carte « Option Site internet », table `asso_options`). Un montant changé, puis le bouton relancé : un **nouveau** prix Stripe est créé pour les nouvelles commandes, l’ancien est archivé et reste prélevé sur les abonnements en place (prix figés).
- **Webhook : inchangé**, aucun événement à ajouter pour l’option Site internet (son abonnement passe par les mêmes notifications que les formules).
- **Portail client** : le bouton crée aussi une **2e configuration, sans résiliation** (changer de carte et voir ses factures seulement), ouverte à une association dont le site est sous engagement : la résiliation du site se demande depuis Assokit (« Mon abonnement › Option Site internet »), avec effet à la fin de l’engagement.
- **À la main, une seule fois** : les réglages de l’étape 3 (numérotation des factures « au niveau du compte », avec un préfixe différent de « AK- » ; e-mails aux clients ; relances automatiques sur 3 semaines puis « Annuler l’abonnement » ; moyens de paiement).
- **Dernière étape : « Activer les paiements »** (bloc 3). Tant que les paiements ne sont pas activés, ou si les deux prix de l’option manquent, l’option Site internet se commande **par virement** (deux factures : 60,00 € HT de création et 15,00 € HT de première mensualité, puis une facture par mois), que vous marquez payées dans le cockpit.
- **Une fois activé, tout est automatique** : changement de formule, commande de l’option payée par carte (première facture de **75,00 € HT sur 2 lignes** : création + première mensualité), passage de la commande en « payée » et du site « à préparer » dès la notification de Stripe, renouvellements, impayés (15 jours de tolérance, puis site hors ligne), et résiliation programmée à la fin de l’engagement. À vérifier une fois en mode test (étape 5, point 11).

---

## Ce qu’Assokit fait tout seul, et ce qui reste à faire à la main

**Assokit le fait pour vous** (bouton « Configurer Stripe automatiquement ») :

- un produit et un prix mensuel HT (« hors taxes », TVA ajoutée par Stripe si elle s’applique un jour) pour **chaque formule vendue** : Essentiel, Pro et Équipe ; l’identifiant de chaque prix est gardé dans la formule (Pilotage › Plans tarifaires). L’offre fondateur, jamais vendue en ligne, reçoit son propre produit et son propre prix (14,99 € HT) ; le Sur-mesure n’a pas de prix ;
- le produit de l’**option Site internet** (`ak_option_site_internet`) et ses deux prix HT : la mensualité (15,00 € HT) et le prix unique de création (60,00 € HT), aux montants de Pilotage › Tarifs & TVA ; leurs identifiants sont gardés dans la configuration Stripe (`site_monthly_price_id`, `site_setup_price_id`). Sans eux, l’option se commande par virement ;
- le taux de TVA, le jour où vous activez la TVA ;
- le **webhook** (l’adresse à laquelle Stripe prévient Assokit de chaque paiement et de chaque carte enregistrée pendant un essai), abonné aux bons événements, avec son secret de signature ; recliquer sur le bouton après une mise à jour d’Assokit ajoute les nouveaux événements ;
- le **portail client** (la page Stripe où l’association change de carte, voit ses factures et peut résilier), et une **2e configuration sans résiliation**, ouverte quand le site internet d’une association est sous engagement ;
- l’enregistrement du domaine assokit.fr pour **Apple Pay et Google Pay** ;
- les **mentions légales des factures** Stripe, écrites sur chaque client : identité de RBPS (reprise de Paramètres société), mention de TVA, conditions de paiement, pénalités de retard ;
- au passage en mode réel : le nettoyage des essais faits en mode test ;
- quand **Stripe Connect** est activé sur le compte RBPS (section « Paiements reçus par les associations ») : le second webhook, celui des comptes Stripe des associations (`/stripe-connect-webhook`), avec son propre secret.

**Vous le faites une fois** : dans Assokit, Paramètres société (raison sociale, forme, SIREN, adresse de RBPS) ; dans Stripe, activation du compte RBPS, compte bancaire, libellé « ASSOKIT », e-mails aux clients, relances automatiques.

---

## Étape 1 — Mettre à jour le serveur (5 minutes)

Connectez-vous au serveur O2Switch (Terminal du cPanel), puis tapez :

```
cd ~/public_html
git pull
/usr/local/bin/php migrations/run.php 2026-10-28-stripe-mise-en-service.sql
/usr/local/bin/php migrations/run.php 2026-10-29-stripe-souscription-pendant-essai.sql
/usr/local/bin/php migrations/run.php 2026-10-30-paiements-en-ligne-associations.sql
/usr/local/bin/php migrations/run.php 2026-11-09-grille-tarifaire.sql
/usr/local/bin/php migrations/run.php 2026-11-12-site-internet.sql
/usr/local/bin/php migrations/run.php 2026-12-02-pro-20-99.sql
/usr/local/bin/php migrations/run.php 2026-12-04-grille-1499-2199.sql
/usr/local/bin/php migrations/run.php 2026-12-05-conversion-essais.sql
```

Chacune des commandes `migrations/run.php` doit afficher « Terminé : … instruction(s) OK, 0 erreur(s) ». Vous pouvez relancer ces commandes sans risque : elles ne créent que ce qui manque et ne suppriment rien. La seconde permet à une association en essai de souscrire en gardant ses jours d’essai (premier prélèvement à la fin de l’essai) ; tant qu’elle n’est pas passée, « Configurer Stripe automatiquement » affiche ✕ « Base de données prête ». La troisième prépare les paiements en ligne reçus par les associations (section « Paiements reçus par les associations ») ; sans elle, les abonnements fonctionnent quand même (seule la ligne Stripe Connect affiche ⚠). La dernière (`2026-11-12-site-internet.sql`) crée les tables de l’**option Site internet** (prix dans `asso_options`, sites, commandes) ; elle est indépendante de la grille et peut passer avant ou après. Sans elle, l’option n’apparaît nulle part et la ligne « Option Site internet » de la configuration automatique affiche ⚠. L’option est proposée à la vente dès la migration : si vous voulez attendre, décochez « Proposée à la vente » dans Pilotage › Tarifs & TVA. `2026-12-02-pro-20-99.sql` ne vise que l’ancienne grille à 29,99 € et ne change plus rien aujourd’hui. La toute dernière (`2026-12-04-grille-1499-2199.sql`) met une base où une ancienne grille a tourné à la grille du 4 décembre 2026 (Essentiel 14,99 € et 20 membres, Pro 21,99 €, offre fondateur 14,99 €) ; sur une base neuve, elle ne change rien (la grille pose déjà ces valeurs). Lancez-la toujours **après** `2026-11-09-grille-tarifaire.sql` (voir l’ordre complet à l’étape 1 bis).

`2026-12-05-conversion-essais.sql` ajoute la date de conversion des essais (`organizations.trial_converted_at`) et note le début du suivi (`trial_conversion_since`, dans `asso_stripe_config`) : le cockpit fondateur en tire l’entonnoir « essais en cours, carte enregistrée, convertis ce mois-ci, taux de conversion ». Les conversions passées ne sont pas datées : l’entonnoir compte à partir de cette migration (« Suivi depuis le … »). Indépendante des autres, elle se relance sans risque (« 3 instruction(s) OK, 0 erreur(s) », le début du suivi est conservé). Avant elle, rien ne casse : la date n’est simplement pas notée et « Configurer Stripe automatiquement » ne la réclame pas.

Vérifiez ensuite les **tâches planifiées** du cPanel (« Tâches Cron ») ; ces trois lignes doivent exister :

| Fréquence | Commande |
|---|---|
| toutes les 10 minutes | `/usr/local/bin/php /home/pura7044/public_html/cron-trial-check.php` |
| tous les jours à 8 h | `/usr/local/bin/php /home/pura7044/public_html/cron_subscriptions.php` |
| toutes les 5 minutes | `*/5 * * * * /usr/local/bin/php /home/pura7044/public_html/cron-push-notifications.php >/dev/null 2>>/home/pura7044/cron-push-erreurs.log` |

La troisième envoie les notifications push de l'application mobile (iPhone et Android). Sans elle, aucune notification n'arrive sur les téléphones, sans aucun message d'erreur. Elle n'est pas lancée par `cron.php` ; ses erreurs (Expo injoignable, dont « InvalidCredentials » = clé Apple manquante) vont dans le fichier `/home/pura7044/cron-push-erreurs.log`.

La seconde envoie l’e-mail « Fonctionnalités bloquées » 15 jours après un paiement refusé. Elle fonctionne maintenant en ligne de commande, comme les autres.

**Option Site internet** : la tâche `cron.php?job=sites` (échéances mensuelles par virement, impayés et mise hors ligne après la tolérance, résiliations arrivées à échéance, commandes abandonnées) fait partie de `job=all`. Si la tâche `cron.php?job=all` existe déjà dans le cPanel, il n’y a rien à ajouter. Sinon, ajoutez une ligne quotidienne (le jeton est la valeur de `CRON_TOKEN` du `config.php` du serveur, jamais dans le dépôt) :

| Fréquence | Commande |
|---|---|
| tous les jours à 7 h 10 | `wget -q -O - "https://assokit.fr/cron.php?token=VOTRE_JETON&job=sites" >/dev/null 2>&1` |

Elle se lance aussi à la main depuis le cockpit (Tâches planifiées).

### 1 bis — Grille 2026 : mise en service, d’une traite, dans cet ordre

Les associations qui paient aujourd’hui 49,99 € HT passent sur l’**offre fondateur** : 14,99 € HT/mois, leurs fonctions actuelles gardées, prix et fonctions garantis 12 mois. L’ordre ci-dessous garantit qu’aucun client ne subit les plafonds de Pro, même une minute.

Faites les étapes 1 à 6 **à la suite, sans pause**, juste après le `git pull`. Il n’y a pas de mode maintenance à activer : tant que l’étape 5 n’est pas faite, « Mon abonnement » n’affiche pas de prix pour Pro (« Pro : souscription disponible très prochainement, contactez-nous ») et aucun paiement de Pro n’est possible, ni par carte, ni par virement. Aucun client ne peut donc souscrire Pro à l’ancien prix pendant la mise en service.

1. `git pull` (étape 1 ci-dessus).
2. `/usr/local/bin/php migrations/run.php 2026-11-09-grille-tarifaire.sql` puis `/usr/local/bin/php migrations/run.php 2026-12-04-grille-1499-2199.sql` (sans effet sur une base neuve ; sinon elle met l’offre fondateur à 14,99 € avant tout rattachement) : la formule « fondateur » est créée ; la formule `assokit` n’est **pas** encore transformée en Pro tant qu’un vrai client en cours y est rattaché (un ancien client résilié ne compte pas). Les associations de démonstration (« demo… ») passent sur Sur-mesure, pour que la démo et le compte d’examen Apple montrent toutes les fonctions.
3. `/usr/local/bin/php cli-rattacher-fondateur.php` : **liste** les associations concernées, sans rien écrire. Vérifiez la liste.
4. `/usr/local/bin/php cli-rattacher-fondateur.php --apply --email` : les rattache et leur envoie l’annonce. **Mettez toujours `--email`** : cet e-mail (« votre abonnement passe de 49,99 € HT à 14,99 € HT… Prix et fonctions garantis jusqu’au JJ/MM/AAAA. Avant cette date, nous vous écrirons au moins 30 jours à l’avance, et vous pourrez résilier sans frais ») est la seule trace écrite de l’offre, à laquelle renvoient les CGU. Il n’est envoyé qu’aux associations qui payaient bien 49,99 € HT (hors « Offert ») ; les associations **offertes** (abonnement « Offert », ou ancien montant 0 € sans aucune facture de formule) sont rattachées sans facturation (abonnement « Offert ») et ne reçoivent aucun e-mail de prix ; le script signale les autres, à prévenir à la main. La ligne d’abonnement est seulement rattachée : un impayé reste un impayé, une résiliation reste une résiliation. Relancé, le script ne refait rien.
5. Relancez la migration : `/usr/local/bin/php migrations/run.php 2026-11-09-grille-tarifaire.sql`. La formule `assokit` devient **Pro à 21,99 € HT**. Lancez ensuite `/usr/local/bin/php migrations/run.php 2026-11-11-grille-limites-membres.sql`, `/usr/local/bin/php migrations/run.php 2026-12-02-pro-20-99.sql` et `/usr/local/bin/php migrations/run.php 2026-12-04-grille-1499-2199.sql` : sur une base où une ancienne grille avait tourné, elles posent Essentiel à **20 membres** et Équipe à **3 000 membres** (bureau compris), Essentiel à 14,99 €, Pro à 21,99 € et l’offre fondateur à 14,99 €, sans jamais écraser une valeur modifiée depuis dans Pilotage › Plans tarifaires ; relancées, elles ne changent plus rien. Ouvrez ensuite une fois la page /tarifs : elle réécrit le relevé des prix `uploads/offer-price.json`, que lisent les pages sans connexion à la base. La tâche `cron-trial-check.php` (toutes les 10 minutes) le réécrit aussi d’elle-même, et un relevé d’avant le 04/12/2026 (Essentiel à 19,99 €, Pro à 20,99 €) n’est plus repris pour les prix. Si le doute persiste, supprimez simplement ce fichier : sans lui, ces pages affichent les valeurs de référence de la grille (Essentiel 14,99 € et 20 membres, Pro 21,99 € et 500 membres, Équipe 59,99 € et 3 000 membres), et il est réécrit par la prochaine page qui lit la base.
6. **Contrôle** : dans phpMyAdmin, `SELECT slug, price_cents, grille_version, limit_adherents FROM asso_plans WHERE slug IN ('ak-essentiel', 'assokit', 'ak-equipe', 'fondateur');` doit donner `ak-essentiel 1499 202611 20`, `assokit 2199 202611 500`, `ak-equipe 5999 202611 3000`, `fondateur 1499 202611 …`, et `SELECT COUNT(*) FROM organizations WHERE monthly_price_cents IN (2999, 2099, 1999);` doit donner `0` (une association Pro à 20,99 € restée à 2099 est voulue : voir « Hausse de Pro » ci-dessous). Si `grille_version` est vide pour `assokit`, un client y est encore rattaché : relancez l’étape 3 pour le voir, puis 4 et 5.
6 bis. **Articles du blog** (textes enregistrés en base, que le `git pull` ne change pas) : `/usr/local/bin/php cli-maj-prix-articles.php` affiche, article par article, l’avant / après de chaque ancien prix d’Assokit (Pro : 49,99 €, 29,99 €, 20,99 € HT, 35,99 €, 25,19 € TTC ; Essentiel : 19,99 € HT, 23,99 € TTC, « dès 19,99 € » ; « 50 membres » quand Essentiel est cité à côté) sans rien écrire, puis la liste « À RELIRE À LA MAIN » (phrases au passé, prix annuels, montants arrondis comme « 1 € d’écart », phrases sur l’offre fondateur, montants de cotisation ou de don égaux à un ancien prix, campagnes e-mail…). Une phrase listée « À RELIRE » n’est jamais corrigée, même en partie. Si l’avant / après vous convient : `/usr/local/bin/php cli-maj-prix-articles.php --apply` (l’ancien texte est d’abord sauvegardé ; le script affiche un numéro de lot). En cas de problème : `/usr/local/bin/php cli-maj-prix-articles.php --restaurer=LOT` remet les textes d’avant. Les phrases « À RELIRE » se corrigent à la main dans l’éditeur du blog ; les campagnes e-mail signalées, dans Fondateur › Campagnes (`fondateur-campagnes.php`). Relancé, le script ne trouve plus rien à corriger.
7. Seulement ensuite, et quand vous activerez Stripe : « Configurer Stripe automatiquement » (étape 4) crée les trois prix.

Une association déjà abonnée **par carte** (aucune aujourd’hui) est seulement signalée par le script : relancez-le avec `--stripe-prix` une fois Stripe configuré pour que son prélèvement passe au prix de l’offre fondateur (14,99 €) à la prochaine échéance (sans prorata). Une fois `assokit` transformée en Pro, le script ne rattache plus personne, sauf avec `--avant=AAAA-MM-JJ` (date de mise en service de la grille) : il ne rattache alors que les abonnements plus anciens, jamais un nouvel abonné Pro. Il refuse de tourner tant que l’offre fondateur est encore à un ancien prix en base, 29,99 € ou 20,99 € (lancez d’abord `2026-12-04-grille-1499-2199.sql`).

**Hausse de Pro (20,99 € → 21,99 €).** Une association déjà abonnée à Pro à 20,99 € (aucune en production : Pro n’y existe pas encore) voit son ancien montant gardé par les migrations, et `cli-rattacher-fondateur.php` (partie 3) la signale sans lui écrire. Toute hausse s’annonce par e-mail au moins 30 jours avant (CGU, article 4) : écrivez-lui avant sa prochaine facture.

**Essentiel à 20 membres.** Rien n’est supprimé : une association Essentiel qui a plus de 20 membres les garde tous ; seul l’ajout d’un nouveau membre est refusé (« Limite de membres atteinte… », bouton « Passer à Pro (21,99 € HT/mois) »), et passer à Essentiel est refusé tant qu’elle en a plus de 20. Liste : `/usr/local/bin/php migrations/run.php 2026-12-04-verif-essentiel-20-membres.sql` (lecture seule). Pour un abonnement Essentiel **en cours**, la baisse de 50 à 20 membres est une réduction de volume : à annoncer par e-mail 30 jours avant (CGU, article 4).

#### Grille déjà en service à un ancien prix (29,99 € ou 20,99 €)

Si les étapes ci-dessus ont déjà été faites avec une ancienne version de la grille (Pro et offre fondateur à 29,99 €, ou à 20,99 € avec Essentiel à 19,99 € et 50 membres), faites ceci, à la suite, juste après le `git pull` :

1. `/usr/local/bin/php migrations/run.php 2026-12-04-grille-1499-2199.sql` : Essentiel passe à `1499` et 20 membres, Pro (`assokit`) à `2199`, l’offre fondateur à `1499` ; l’ancien montant mensuel des associations sur l’offre fondateur (2999 ou 2099) ou sur Essentiel (1999) passe à 1499, l’ancienne table `subscriptions` suit (14,99 ; 21,99 pour les essais). Une association déjà abonnée à Pro à 20,99 € garde son montant (hausse : voir « Hausse de Pro » ci-dessus). Les factures déjà émises ne sont jamais modifiées. Relancée, la migration ne change plus rien.
2. `/usr/local/bin/php cli-rattacher-fondateur.php` : la partie 2 « Associations déjà rattachées à l’offre fondateur à un ancien prix » **liste** les associations concernées, sans rien écrire.
3. `/usr/local/bin/php cli-rattacher-fondateur.php --apply --email` : leur montant est aligné sur 14,99 € (si la migration ne l’a pas déjà fait), une note datée est ajoutée à leur abonnement, et chacune reçoit **une seule fois** l’e-mail « Bonne nouvelle : votre abonnement Assokit baisse à 14,99 € HT » (« passe de 20,99 € HT à 14,99 € HT », ou de 29,99 €, selon l’annonce qu’elle avait reçue), avec la date de garantie inchangée. Relancé, le script n’envoie plus rien. Sa partie 3 liste aussi les associations sur Pro ou sur l’offre fondateur dont la **dernière facture** est à un ancien prix plus élevé, sans annonce reçue : avec `--apply --email`, chacune reçoit **une seule fois** l’e-mail de baisse. Une dernière facture Pro à 20,99 € (hausse) est seulement signalée.
4. Ouvrez une fois https://assokit.fr/tarifs : le relevé `uploads/offer-price.json` (pages sans connexion à la base) passe à la nouvelle grille. Sans cela, la tâche `cron-trial-check.php` le réécrit d’elle-même dans les 10 minutes ; d’ici là, ces pages affichent déjà la grille de référence (un relevé d’avant le 04/12/2026 n’est plus repris pour les prix).
4 bis. Articles du blog : `/usr/local/bin/php cli-maj-prix-articles.php` (simulation : relisez l’avant / après et la liste « À RELIRE À LA MAIN »), puis `/usr/local/bin/php cli-maj-prix-articles.php --apply`. En cas de problème : `--restaurer=LOT` (numéro de lot affiché par `--apply`). Voir le point 6 bis ci-dessus.
5. Si Stripe est déjà configuré : « Configurer Stripe automatiquement » crée les prix à 14,99 € (Essentiel) et 21,99 € (Pro), et le prix à part de l’offre fondateur (`ak_formule_fondateur_mensuel`, 14,99 €), et archive les anciens (les abonnements par carte déjà en place les gardent : relancez `cli-rattacher-fondateur.php --apply --stripe-prix` pour ceux de l’offre fondateur). D’ici là, un paiement par carte est refusé sans rien prélever (prix Stripe différent du prix affiché).
6. **Contrôle** : mêmes requêtes qu’au point 6 ci-dessus.

#### Formule historique enregistrée sous le slug « pro » (production, relevé du 2 décembre 2026)

Toute la grille appelle la formule historique à 49,99 € par son slug technique `assokit`. En production, elle s’appelle `pro` (formule n° 2) et il n’y a aucune ligne `assokit`. Symptômes : `cli-rattacher-fondateur.php` s’arrête sur « Ligne « fondateur » ou « assokit » absente », `cli-maj-prix-articles.php` sur « La grille … n’est pas en base », /tarifs affiche le prix de Pro de secours (pas celui de la base), et les fenêtres « Débloquez… » proposent Équipe à 59,99 € là où Pro suffit. La première exécution de la grille a aussi masqué la ligne `pro` **en la marquant** `grille_version = 202611` (étape 6d), et l’offre fondateur a été créée sans copie de la ligne historique (étape 6a, volumes d’Équipe).

La migration `2026-12-03-formule-historique-pro.sql` remet la base dans l’état prévu : la ligne `pro` (49,99 €) reprend le slug `assokit` et perd sa marque `grille_version` (elle reste masquée, avec son prix, ses limites, ses fonctions et ses abonnés) ; l’offre fondateur reçoit **au moins** les limites et les fonctions de la ligne historique (la plus grande des deux valeurs, jamais une baisse), tant que personne n’y est rattaché. L’ancien libellé `organizations.plan = 'pro'` n’est pas touché : il est déjà lu comme Pro.

Dans cet ordre, depuis `~/public_html`, après le `git pull` (procédure éprouvée sur un banc qui reproduit la production) :

1. `/usr/local/bin/php migrations/run.php 2026-12-03-formule-historique-pro.sql` (« Terminé : 13 instruction(s) OK, 0 erreur(s) »).
2. `/usr/local/bin/php migrations/run.php 2026-12-04-grille-1499-2199.sql` (« Terminé : 43 instruction(s) OK, 0 erreur(s) ») : l’offre fondateur passe de 2099 à **1499** ; Essentiel (`ak-essentiel`) de 1999 à **1499** et de 50 à **20 membres**. Sans cette étape, le script de l’étape 3 refuse de tourner (« L’offre fondateur est encore à 20,99 € HT en base »).
2 bis. `/usr/local/bin/php migrations/run.php 2026-12-04-verif-essentiel-20-membres.sql` (lecture seule) : associations sur Essentiel ou en essai qui ont plus de 20 membres. Rien n’est supprimé (voir « Essentiel à 20 membres » ci-dessus) ; un abonnement Essentiel en cours listé ici est à prévenir 30 jours avant.
3. `/usr/local/bin/php cli-rattacher-fondateur.php` : **liste** sans rien écrire. Pour chaque association, une ligne « → payante : 14,99 € HT/mois, e-mail « 49,99 € HT → 14,99 € HT » » ou « → OFFERTE : rattachée sans facturation (abonnement « Offert »), aucun e-mail de prix ». Attendu : les 4 associations à 49,99 € (dont Latitude91, n° 1) « payante », les 2 associations à 0 € « OFFERTE ». Une association **offerte** = abonnement « Offert », ou ancien montant 0 € (ou vide) sans aucune facture de formule. Si la liste diffère, arrêtez-vous et vérifiez. Partie 4 : l’ancienne Essentiel à 29,99 € (liste seulement).
4. `/usr/local/bin/php cli-rattacher-fondateur.php --apply --email` : les 6 passent sur l’offre fondateur (fonctions actuelles gardées, garantie 12 mois) ; les 4 payantes passent à 14,99 € HT (ancien montant 4999 → 1499) et reçoivent **une fois** l’e-mail « de 49,99 € HT à 14,99 € HT » ; les 2 offertes passent en « Offert » (jamais facturées, hors MRR) et ne reçoivent **aucun** e-mail. Fin attendue : « 6 association(s) traitée(s) (dont 2 offerte(s), sans facturation), 0 échec(s). Relancez maintenant la migration 2026-11-09 : assokit deviendra Pro. »
5. `/usr/local/bin/php migrations/run.php 2026-11-09-grille-tarifaire.sql` (« 32 instruction(s) OK ») : `assokit` devient **Pro, 21,99 € HT, 500 membres, visible**.
5 bis. **Seulement si Stripe est déjà configuré** (Pilotage › Config Stripe : clés enregistrées) : cliquez sur « Configurer Stripe automatiquement ». La ligne Pro garde sinon l’identifiant de prix Stripe de l’ancienne formule à 49,99 € : un paiement de Pro par carte serait refusé (sans rien prélever) tant que ce n’est pas fait. Le bouton crée les prix `ak_formule_ak-essentiel_mensuel` (14,99 €), `ak_formule_assokit_mensuel` (21,99 €), `ak_formule_ak-equipe_mensuel` (59,99 €) et le prix à part de l’offre fondateur `ak_formule_fondateur_mensuel` (14,99 €). Stripe pas encore configuré : rien à faire ici (l’étape 4 de ce guide le fera le jour venu).
6. `/usr/local/bin/php migrations/run.php 2026-11-11-grille-limites-membres.sql` (17), `/usr/local/bin/php migrations/run.php 2026-12-02-pro-20-99.sql` (26) puis `/usr/local/bin/php migrations/run.php 2026-12-04-grille-1499-2199.sql` (43). Les deux premières ne changent plus rien (Essentiel est déjà à 20 membres, aucune ligne n’est à 2999). La relance de `2026-12-04` est **nécessaire** : maintenant que Pro est à 21,99 € en base, elle met à 21,99 le prix annoncé des essais dans l’ancienne table `subscriptions` (29,99 ou 20,99 avant ; rien n’est facturé, aucun e-mail). Seule une nouvelle relance ne change plus rien. Elles se relancent sans risque.
7. `/usr/local/bin/php cli-rattacher-fondateur.php` : « La ligne assokit est déjà devenue Pro » ; parties 2 et 3 : rien ; partie 4 : l’ancienne Essentiel (liste seulement) ; fin : « Rien à appliquer ».
8. Articles du blog : `/usr/local/bin/php migrations/run.php 2026-11-09-grille-site-blog.sql` (article « Créer une association » : « dès 19,99 € » devient « dès 14,99 € »), puis `/usr/local/bin/php cli-maj-prix-articles.php` (simulation : relisez l’avant / après et la liste « À RELIRE À LA MAIN » ; une phrase listée n’est jamais corrigée, même en partie), puis `--apply` (point 6 bis).
9. Ouvrez une fois https://assokit.fr/tarifs (la ligne « Seulement 7 € de plus qu’Essentiel » est calculée). **Contrôle** : `SELECT id, slug, price_cents, grille_version, is_visible, limit_adherents FROM asso_plans WHERE id IN (2, 10, 11);` → `2 | assokit | 2199 | 202611 | 1 | 500`, `10 | fondateur | 1499 | 202611 | 0 | …` et `11 | ak-essentiel | 1499 | 202611 | 1 | 20`. Si Stripe est configuré, `SELECT id, stripe_price_id_monthly FROM asso_plans WHERE id IN (2, 10, 11);` : trois identifiants **différents** (l’offre fondateur a son propre prix, même si son montant est celui d’Essentiel).

Si Stripe est configuré plus tard : la ligne Pro garde l’identifiant de prix Stripe de l’ancienne formule à 49,99 € (s’il y en avait un) ; « Configurer Stripe automatiquement » le remplace par un prix à 21,99 €. D’ici là, un paiement par carte de Pro est refusé sans rien prélever (prix Stripe différent).

**Tri IA de la boîte mail de l’offre fondateur** : 500 lots par mois (7 500 conversations), comme sur une installation normale (étape 6a de la grille). La ligne historique n’avait pas de plafond, seulement parce que la colonne n’existait pas avant la grille ; ce plafond n’est pas recopié (l’offre aurait sinon plus que Sur-mesure, 1 000 lots). Au-delà, le tri continue par règles : la fonction n’est pas retirée. Pour lever le plafond : Pilotage › Plans tarifaires › Offre fondateur.

**Ancienne formule « Essentiel » à 29,99 € HT** (formule n° 8, masquée, 1 abonnement actif) : rien n’est changé automatiquement. L’association garde sa formule, ses fonctions et son prix ; si son abonnement est payé sur facture avec une échéance, le renouvellement continue de la facturer 29,99 € HT. La partie 4 de `cli-rattacher-fondateur.php` la liste (paiement, échéance, dernière facture). Or Pro coûte désormais moins cher (21,99 €). Le plus juste : la passer sur l’**offre fondateur** à 14,99 € HT (cockpit › Abonnements › Plan ; la garantie de 12 mois est posée d’office), car l’ancienne Essentiel a gardé toutes les fonctions apparues avec la grille, que Pro n’a pas (tri IA de la boîte mail, anomalies, planning…) ; ou sur Pro si elle n’utilise que les fonctions de Pro ; et la prévenir par un e-mail personnel. Si elle est offerte, passez seulement son abonnement en « Offert ».

### 1 ter — Point du lundi du trésorier (formule Équipe) : tâche cron à ajouter

Ajoutez dans le cPanel (« Tâches Cron ») la ligne suivante, chaque lundi à 7 h 40 :

| Fréquence | Commande |
|---|---|
| `40 7 * * 1` (le lundi à 7 h 40) | `/usr/local/bin/php /home/pura7044/public_html/cron-point-tresorier.php` |

La page Tarifs n’annonce « un point envoyé au trésorier chaque lundi matin » qu’après un premier envoi réussi un lundi (journal `cron_runs`) : tant que cette tâche n’est pas installée, la promesse n’apparaît pas.

### 1 quater — Accès limité de Démarrage : seulement après le préavis de 30 jours

La migration ne change **rien** pour les comptes Démarrage existants (anciens comptes gratuits, essais terminés) : ni lecture seule, ni limites à zéro. Pour mettre l’accès limité en service :

1. envoyez aux comptes Démarrage l’e-mail de préavis (CGU § 12 : 30 jours avant) ;
2. 30 jours plus tard, ajoutez dans `config.php` (sur le serveur, jamais dans le dépôt) la ligne `define('AK_DEMARRAGE_READONLY_LIVE', true);`.

À partir de là : l’espace des comptes Démarrage devient consultable et exportable seulement, les pages de cotisation déjà diffusées restent ouvertes 60 jours, et la page Tarifs comme les CGU l’annoncent.

---

## Étape 2 — Créer et activer le compte Stripe de RBPS

1. Créez le compte sur [stripe.com](https://stripe.com) avec une adresse e-mail de RBPS, puis activez la **double authentification** (Paramètres › Votre compte › Sécurité).
2. Cliquez sur **« Activer les paiements »** (bandeau en haut du tableau de bord, ou [dashboard.stripe.com/account/onboarding](https://dashboard.stripe.com/account/onboarding)) et renseignez :
   - le type d’entreprise et la raison sociale **exacte** de RBPS, le **SIREN**, l’adresse du siège ;
   - le représentant légal (pièce d’identité demandée par Stripe) ;
   - l’activité : « logiciel en ligne par abonnement pour associations et TPE », site **https://assokit.fr** (CGU, tarifs, mentions légales et contact doivent être accessibles) ;
   - le **compte bancaire (IBAN) professionnel** qui recevra les virements de Stripe.
3. **Paramètres › Détails publics** (ou « Informations publiques », [dashboard.stripe.com/settings/public](https://dashboard.stripe.com/settings/public)) :
   - nom public : **Assokit** ;
   - **libellé de relevé bancaire : ASSOKIT** (c’est ce que les associations verront sur leur relevé) ;
   - e-mail et téléphone du support, adresse du site.
4. **Paramètres › Image de marque** ([dashboard.stripe.com/settings/branding](https://dashboard.stripe.com/settings/branding)) : logo, icône et couleur verte Assokit (#059669). Ils apparaissent sur les factures, les reçus, la page de paiement des factures et le portail client.

---

## Étape 3 — Réglages Stripe à faire une fois (dans les deux modes)

Ces réglages se font **en mode test, puis de nouveau en mode réel** (Stripe garde des réglages séparés pour certains d’entre eux, notamment le portail client et les e-mails).

### 3.1 Factures (mentions légales)

**D’abord dans Assokit** : Pilotage › **Paramètres société** (https://assokit.fr/fondateur-cockpit/societe) : raison sociale **exacte** de RBPS, forme juridique, SIREN (ou SIRET), RCS s’il y a lieu, adresse du siège. Assokit écrit ces informations dans le **pied de facture de chaque client Stripe**, avec :
« TVA non applicable, art. 293 B du CGI » (tant que la TVA est désactivée), « Paiement à réception, par prélèvement automatique : pas d’escompte pour paiement anticipé », « pénalités de retard : trois fois le taux d’intérêt légal » et « indemnité forfaitaire de 40 € pour frais de recouvrement ».
Le pied posé sur un client **remplace** celui du compte Stripe (il ne s’y ajoute pas) : c’est pourquoi tout y figure. Après une modification des Paramètres société, recliquez sur « Configurer Stripe automatiquement » : la ligne « Mentions des factures » remet à jour tous les clients.

**Puis dans Stripe**, **Paramètres › Facturation › Factures** (modèle de facture, [dashboard.stripe.com/settings/billing/invoice](https://dashboard.stripe.com/settings/billing/invoice)) :

- **Numérotation** : choisissez la numérotation « au niveau du compte » (une seule suite pour tous les clients). Gardez un préfixe différent de « AK- », qui est celui des factures émises par Assokit pour les paiements par virement.
- **Langue** : français.
- **Pied de page par défaut** : vous pouvez y mettre les mêmes mentions (il ne sert que pour une facture faite à la main dans Stripe pour un client sans pied ; les clients créés par Assokit ont le leur).
- **Stripe Tax** (« Taxes », calcul automatique) : **inutile, ne l’activez pas**. Assokit calcule la TVA lui-même.

> À vérifier sur la première facture de test : le pied de la facture PDF doit montrer la raison sociale et le SIREN de RBPS. Si ce n’est pas le cas, prévenez le développeur.

**Société pas encore immatriculée** (ou société étrangère, par exemple RBPSLIMITESS LTD) : **les paiements ne sont pas bloqués**. « Configurer Stripe automatiquement » affiche au pire ⚠ « Mentions des factures » (« Raison sociale ou numéro d’immatriculation absents : les paiements fonctionnent quand même ; les factures portent ce qui est renseigné »), jamais ✕. Renseignez dès maintenant la raison sociale et l’adresse dans Paramètres société : elles figurent sur les factures. Dès que la société a un numéro (SIREN, ou numéro d’immatriculation étranger, comme celui de Companies House), saisissez-le : un SIREN ou un SIRET s’écrit « SIREN … » ; un numéro sans ville RCS, ou d’une société dont le pays n’est pas la France, s’écrit « Immatriculation : … » sur les factures. Aucun identifiant n’est jamais inventé. Puis relancez « Configurer Stripe automatiquement » : la ligne « Mentions des factures » remet à jour le pied de facture de tous les clients.

### 3.2 E-mails envoyés aux clients

**Paramètres › E-mails clients** (ou « E-mails », [dashboard.stripe.com/settings/emails](https://dashboard.stripe.com/settings/emails)) — activez :

- **Paiements réussis** (reçu envoyé à chaque prélèvement) ;
- **Factures et avoirs** si proposé ;
- **Prélèvements SEPA** (notifications de prélèvement et de mandat : obligatoires pour le SEPA).

**Paramètres › Facturation › Abonnements et e-mails** (ou « Gestion des recouvrements », [dashboard.stripe.com/settings/billing/automatic](https://dashboard.stripe.com/settings/billing/automatic)) — activez :

- l’e-mail envoyé **quand un paiement par carte échoue**, avec le lien pour mettre à jour la carte ;
- l’e-mail envoyé **quand une banque demande une confirmation 3-D Secure** (lien de confirmation hébergé par Stripe) ;
- l’e-mail avant **l’expiration d’une carte**.

Assokit envoie de son côté : pour une souscription pendant l’essai, « Votre abonnement Assokit est souscrit » (aucun prélèvement aujourd’hui, date et montant du premier prélèvement), un rappel « Premier prélèvement … le JJ/MM/AAAA » 3 jours avant la fin de l’essai (pas de rappel en plus si elle a souscrit dans ces 3 jours : l’e-mail de confirmation donne déjà la date et le montant), et « Annulation de votre abonnement Assokit enregistrée » si l’association annule avant ; puis l’e-mail « Votre abonnement Assokit est actif » au premier paiement, l’e-mail « Paiement à régulariser » le jour d’un refus, « Fonctionnalités bloquées » 15 jours plus tard, la **confirmation de résiliation** (avec la date de fin d’accès) et « Votre abonnement Assokit est arrêté » si Stripe abandonne après ses relances. Vous recevez une alerte (e-mail + cloche du cockpit) à chaque nouvel abonnement, refus, résiliation, arrêt, remboursement ou litige.

### 3.3 Relances automatiques

Sur la même page (**Abonnements et e-mails** › « Gérer les paiements ayant échoué » / « Relances intelligentes ») :

- relances automatiques (« Smart Retries ») sur **3 semaines** : plus longtemps que les 15 jours de tolérance qu’Assokit annonce à l’association ;
- après la dernière tentative : **« Annuler l’abonnement »**, et laisser la facture « en souffrance » (pas « irrécouvrable »). L’association reçoit « Votre abonnement Assokit est arrêté », garde l’accès complet jusqu’à la fin de sa tolérance si elle n’est pas finie, puis passe au plan Démarrage (accès limité, données conservées) ; elle peut reprendre Assokit quand elle veut.
- **la dernière facture impayée** : elle n’est plus due (Assokit l’affiche « Annulée », sans lien de paiement). Annulez-la dans Stripe par un **avoir** : Facturation › Factures › la facture › « Créer un avoir » (montant total). Vous recevez une alerte « Abonnement Stripe arrêté » qui le rappelle.

### 3.4 Moyens de paiement

**Paramètres › Moyens de paiement** ([dashboard.stripe.com/settings/payment_methods](https://dashboard.stripe.com/settings/payment_methods)) :

- **activés** : Cartes, Apple Pay, Google Pay, **Prélèvement SEPA** (Stripe peut demander quelques informations pour le SEPA) ;
- **désactivés** : Klarna, Link et les autres moyens qui ne conviennent pas à un abonnement.

Si le prélèvement SEPA n’est pas activé, Assokit ne le propose simplement pas (la liste de contrôle l’indique).

> Le **portail client**, le **webhook** et les **domaines Apple Pay / Google Pay** n’ont **pas** à être réglés à la main : le bouton d’Assokit s’en charge.

### 3.5 Conditions générales

Relisez la page **https://assokit.fr/cgu** (version du 12/11/2026) avant d’activer les paiements réels : § 4 (moyens de paiement, mandat SEPA, souscription pendant l’essai avec premier prélèvement automatique à la fin de l’essai et annulation sans frais avant, renouvellement à la date anniversaire, paiement refusé, absence de droit de rétractation), **§ 4 bis (option Site internet : durée minimale de 12 mois à compter de la première mensualité, résiliation avec effet à la fin de l’engagement, frais de création non remboursables une fois le site préparé, impayé, rôle d’hébergeur)** et § 8 (résiliation, « sans engagement » sauf l’option Site internet). Le § 4 bis est à faire relire par un juriste avant l’ouverture commerciale de l’option. Faites-la valider par votre conseil si besoin. Comme le prévoit le § 12, prévenez par e-mail les associations déjà inscrites de la nouvelle version (Pilotage › Campagnes e-mail).

---

## Étape 4 — Brancher Assokit en mode test

1. Dans Stripe, mode test activé : **Développeurs › Clés API** ([dashboard.stripe.com/test/apikeys](https://dashboard.stripe.com/test/apikeys)). Copiez la **clé publiable** (`pk_test_…`) et la **clé secrète** (`sk_test_…`, bouton « Révéler la clé »).
2. Ouvrez **https://assokit.fr/fondateur-stripe-config** (Pilotage › tuile « Config Stripe » ; confirmez votre identité si le cockpit le demande).
3. Bloc **« 1. Clés API Stripe »** : collez les deux clés, cliquez sur **« Enregistrer les clés »**. Les clés ne sont jamais réaffichées ; un champ laissé vide garde la clé déjà enregistrée.
4. Bloc **« 2. Configurer Stripe automatiquement »** : cliquez sur le bouton. Une liste s’affiche :
   - ✓ : fait ;
   - ⚠ : facultatif ou à vérifier (par exemple le prélèvement SEPA pas encore activé) ;
   - ✕ : à corriger — la ligne 👉 dit quoi faire, puis recliquez sur le bouton.
   Vous pouvez recliquer autant de fois que vous voulez : rien n’est créé en double.
5. Bloc **« 3. Activer les paiements »** : indiquez d’abord les **associations de test** (leurs numéros, séparés par des virgules ; le numéro figure dans le cockpit, Associations › la fiche). Laissé vide, ce sont les associations du Fondateur. Puis cliquez sur **« Activer les paiements »**. En mode test, aucun vrai prélèvement n’a lieu, et **seules les associations de test** voient le paiement (avec un bandeau « MODE TEST ») : les vraies associations voient « Le paiement en ligne ouvre très bientôt », personne ne peut s’offrir un abonnement avec une carte de test.

---

## Étape 5 — Tout essayer en mode test

Créez une **association de test** avec une adresse e-mail à vous (page d’inscription du site) : elle démarre avec l’essai Pro de 14 jours. Ajoutez son numéro dans le bloc 3 (associations de test). Puis, connecté avec ce compte (dans un navigateur, pas dans l’application mobile, qui n’affiche jamais le paiement) : pour toutes les cartes de test, n’importe quelle date future, n’importe quel code à 3 chiffres.

1. **Activer pendant l’essai** (le cas le plus courant) : **Mon abonnement › choisissez Pro** (ou Essentiel, ou Équipe). La page s’intitule **« Activer mon abonnement »** ; les trois formules sont en haut (prix lus en base, celle choisie surlignée, une formule trop petite grisée avec sa raison). Le récapitulatif dit « Aujourd’hui : 0 € », « Premier prélèvement le JJ/MM/AAAA : 21,99 € », « Sans engagement, annulable à tout moment depuis Mon abonnement », « Rappel par e-mail 3 jours avant le premier prélèvement » (seulement si la fin d’essai est à plus de 3 jours), « Paiement sécurisé par Stripe », et « Vous gardez vos … » (membres, factures, devis réellement enregistrés). Le bouton est **« Activer mon abonnement · 0 € aujourd’hui »**. Un membre qui n’est pas administrateur voit seulement « Demandez à l’administrateur de votre association d’activer l’abonnement. », sans prix. Enregistrez la carte **4242 4242 4242 4242** (ou, onglet « Prélèvement SEPA », l’IBAN de test **FR14 2004 1010 0505 0001 3M02 606**). Vérifiez :
   - la page « C’est fait : carte enregistrée. » : 0 € aujourd’hui, « Premier prélèvement le JJ/MM/AAAA : 21,99 € », « Rappel par e-mail 3 jours avant » (si le prélèvement est à plus de 3 jours), « Annulable à tout moment depuis Mon abonnement » ;
   - l’e-mail « Votre abonnement Assokit est souscrit » : 0 € aujourd’hui, date et montant, « Nous vous enverrons un rappel par e-mail 3 jours avant ce premier prélèvement » (même règle des 3 jours), « Sans engagement : annulez à tout moment depuis « Mon abonnement », sans frais avant le JJ/MM/AAAA » ;
   - 3 jours avant la fin de l’essai : l’e-mail de rappel « Premier prélèvement … le … » (tâche `cron-trial-check.php`) ;
   - annulation : Mon abonnement › « Annuler mon abonnement (sans frais) » arrête l’abonnement Stripe, rien n’est prélevé (point 4) ;
   - **Mon abonnement** : « Essai gratuit jusqu’au … · abonnement souscrit · premier prélèvement le … », « Carte enregistrée », « Changer ma CB », « Annuler mon abonnement (sans frais) », et la carte de la formule choisie marquée « ✓ Formule choisie » (les autres proposent « Passer à … », « À la fin de l’essai, sans frais d’ici là ») ;
   - le cockpit (Associations › la fiche) : badge **« ESSAI · carte enregistrée · 1er prélèvement le … »** ;
   - dans Stripe › Facturation › Abonnements : l’abonnement est **« Essai »** jusqu’à la date de fin d’essai, avec une facture à 0 € (elle n’apparaît pas dans « Mes factures »).
2. **Fin de l’essai et premier prélèvement** : Stripe prélève tout seul le jour de la fin de l’essai, et Assokit passe alors l’association en abonnement actif (e-mail « Votre abonnement Assokit est actif »). Pour l’essayer sans attendre 14 jours, utilisez une **horloge de test** Stripe :
   1. Stripe (mode test) › **Facturation › Horloges de test** ([dashboard.stripe.com/test/test-clocks](https://dashboard.stripe.com/test/test-clocks)) › « Nouvelle simulation » (heure de départ : maintenant). Copiez son identifiant `clock_…` ;
   2. Assokit › Configuration Stripe › bloc 3 › **« Horloge de test Stripe »** : collez l’identifiant, puis « Enregistrer » ;
   3. créez une **nouvelle** association de test (un client Stripe déjà créé ne peut pas être rattaché à une horloge ; 3 clients au plus par horloge), ajoutez-la aux associations de test et souscrivez comme au point 1 ;
   4. dans Stripe, ouvrez l’horloge et **avancez-la** au-delà de la date de fin d’essai (de 15 jours, par exemple) : Stripe émet la première facture et prélève la carte. Dans Assokit, l’association passe en abonnement actif et la facture « Payée » apparaît dans « Mon abonnement › Mes factures ».

   À la fin de vos essais, videz le champ « Horloge de test » : les nouveaux clients suivent de nouveau l’heure réelle. Sans horloge, vous pouvez aussi terminer l’essai d’un abonnement dans Stripe › Facturation › Abonnements › l’abonnement (action « Terminer l’essai maintenant », ou « Mettre à jour l’abonnement » › fin de l’essai : maintenant, selon la version du tableau de bord).
3. **Premier prélèvement refusé** : souscrivez pendant l’essai avec la carte **4000 0000 0000 0341** (acceptée à l’enregistrement, refusée au prélèvement), puis terminez l’essai (point 2). Assokit passe l’association « en retard de paiement » (15 jours de tolérance, accès complet) et envoie « Paiement à régulariser » ; « Changer ma CB » avec la carte 4242 4242 4242 4242 relance le paiement et l’abonnement devient actif.
4. **Annulation pendant l’essai** : sur une association qui a souscrit, Mon abonnement › « Annuler mon abonnement (sans frais) » › « Annuler sans frais ». L’abonnement Stripe est arrêté tout de suite (rien n’est prélevé), l’e-mail « Annulation de votre abonnement Assokit enregistrée » arrive, et l’essai continue jusqu’à sa date puis se termine normalement (« Votre essai a pris fin »). Même résultat si l’association résilie depuis le portail Stripe (« Changer ma CB » › Annuler l’abonnement) : l’abonnement s’arrête à la fin de l’essai, sans prélèvement.
5. **Paiement immédiat (après l’essai)** : depuis le cockpit, laissez se terminer (ou terminez) l’essai d’une association de test, puis Mon abonnement › Pro. La page s’intitule « Réactiver mon abonnement » et affiche « Payer 21,99 € HT/mois » : le premier mois est prélevé tout de suite (jamais « 0 € aujourd’hui »). C’est aussi le cas pendant les 48 dernières heures de l’essai.

   | Carte | Résultat attendu |
   |---|---|
   | **4242 4242 4242 4242** | paiement accepté : « Paiement confirmé », abonnement actif |
   | **4000 0025 0000 3155** | fenêtre **3-D Secure** : cliquez « Réussir » (accepté) ou « Échouer » (refusé, aucun montant prélevé) |
   | **4000 0000 0000 9995** | carte **refusée** (fonds insuffisants) : message d’erreur, aucun montant prélevé |

6. **Prélèvement SEPA** : onglet « Prélèvement SEPA », titulaire au choix, IBAN de test **FR14 2004 1010 0505 0001 3M02 606** (accepté après un délai). Après l’essai, la page indique « Prélèvement SEPA en cours de vérification », « Mon abonnement » aussi, et aucun second paiement n’est proposé. Pendant l’essai, le mandat est seulement enregistré : le prélèvement a lieu à la fin de l’essai, et l’essai ne se termine pas tant que la banque n’a pas répondu. En mode test, la confirmation arrive en quelques minutes.
7. Vérifiez sur le compte de test abonné :
   - **Mon abonnement** : « Abonnement actif · Renouvellement automatique », la facture « Payée » avec son PDF ;
   - **Changer ma CB** : ouvre le portail Stripe (en français) ;
   - **Annuler mon abonnement** : « Résiliation programmée » jusqu’à la fin du mois payé, et l’e-mail de confirmation de résiliation est arrivé ;
   - l’e-mail « Votre abonnement Assokit est actif » est arrivé ;
   - la facture PDF porte bien les mentions de RBPS (étape 3.1).
8. Vérifiez côté fondateur :
   - **Configuration Stripe › Activité récente** : les paiements apparaissent, avec la date de la dernière notification reçue de Stripe ;
   - **Cockpit › Associations** : la fiche de l’association de test est sur Assokit, payée par carte ;
   - dans Stripe : **Paiements**, **Abonnements** (menu Facturation) et **Développeurs › Webhooks** (les événements doivent être en « 200 OK »).
9. **Changer de formule** sur une association de test abonnée par carte (Mon abonnement › « Changer de formule ») :
   - **montée** (Pro → Équipe) : la page de confirmation dit « Le changement est immédiat… les jours restants sont facturés au prorata sur votre prochaine facture ». Après « Confirmer », « Mon abonnement » affiche Équipe tout de suite ; dans Stripe, l’abonnement porte le prix d’Équipe et une ligne de prorata attend la prochaine facture ;
   - **baisse** (Équipe → Essentiel) : « Vous gardez la formule Équipe jusqu’au … ». « Mon abonnement » affiche le bandeau « Changement de formule prévu : passage à Essentiel le … » avec « Annuler ce changement ». Dans Stripe, le prix d’Essentiel est déjà posé (sans prorata) : il sera prélevé à la prochaine échéance. Avancez l’horloge de test au-delà de l’échéance : l’association passe sur Essentiel (e-mail « Votre formule Assokit est maintenant Essentiel ») ;
   - une baisse est refusée si l’association a plus de membres ou de gestionnaires que la nouvelle formule n’en permet (le message le dit).
10. (Facultatif) Échec d’une échéance mensuelle : sur une association déjà abonnée, **Changer ma CB** et enregistrez la carte **4000 0000 0000 0341**. Puis, dans Stripe › Facturation › Abonnements › l’abonnement, utilisez « Actions › Facturer maintenant » (ou avancez l’horloge de test d’un mois) : le prélèvement est refusé, Assokit passe l’association « en retard de paiement » (15 jours de tolérance) et envoie l’e-mail « Paiement à régulariser ». Remettez la carte 4242 4242 4242 4242 avec Changer ma CB : le paiement est relancé et l’abonnement redevient actif.
11. **Option Site internet** (association de test abonnée à une formule payante, ou en essai avec une formule déjà souscrite ; la ligne « Option Site internet » de la configuration automatique doit être ✓) :
   1. **Commande par carte** : Mon abonnement › carte « Site internet » › « Commander mon site » : choisissez l’adresse, cochez les conditions (lien vers l’article 4 bis des CGU), « Commander et payer par carte », puis carte **4242 4242 4242 4242**. Vérifiez dans Stripe › Facturation › Abonnements : un **second** abonnement sur le même client, avec une **première facture de 75,00 € HT sur 2 lignes** (création 60,00 € HT + première mensualité 15,00 € HT) et la métadonnée `ak_kind=site` ; dans Assokit : la commande passe « payée » sans action de votre part, l’e-mail de confirmation arrive, et le site apparaît « à préparer » dans le cockpit (page des sites, `/fondateur-sites`). La formule de l’association n’a pas changé.
   2. **Portail pendant l’engagement** : « Changer ma CB » (Mon abonnement) : tant que le site est sous engagement, le portail Stripe ne propose pas de résilier (2e configuration) ; la formule se résilie toujours depuis « Mon abonnement ».
   3. **Résiliation sous engagement** : page de l’option › Résiliation : la date d’effet affichée est la **fin de l’engagement** (12 mois après le premier paiement). Dans Stripe, l’abonnement du site porte une annulation programmée à cette date (`cancel_at`) ; « Annuler la résiliation » la retire.
   4. **Impayé** : changez la carte pour **4000 0000 0000 0341**, puis avancez l’horloge de test d’un mois : la commande passe « en retard », l’e-mail « paiement à régulariser » arrive ; au-delà de 15 jours, le site est mis hors ligne (tâche `sites`). Remettez la carte 4242 4242 4242 4242 : le paiement est relancé, la commande redevient active et le site revient en ligne.
   5. **Par virement** : avec les paiements en pause (ou une association hors de la liste de test), la même commande émet deux factures (60,00 € HT et 15,00 € HT) ; « Marquer payé » dans le cockpit passe la commande en « payée » et le site « à préparer ».

---

## Étape 6 — Passer en mode réel

1. Dans Stripe, **désactivez le mode test**, puis **Développeurs › Clés API** ([dashboard.stripe.com/apikeys](https://dashboard.stripe.com/apikeys)) : copiez `pk_live_…` et `sk_live_…`.
2. Sur **https://assokit.fr/fondateur-stripe-config**, bloc 1 : collez **les deux** clés réelles, « Enregistrer les clés ». Les paiements passent automatiquement **en pause** (les réglages du mode test ne valent rien avec les clés réelles).
3. Bloc 2 : **« Configurer Stripe automatiquement »**. Toutes les lignes doivent être ✓. La ligne « Données des essais en mode test » indique combien d’abonnements et de factures de test ont été retirés : les associations de test repassent au plan Démarrage, et un identifiant client de test est remplacé tout seul au prochain paiement. Recliquer plus tard sur ce bouton (après un changement de prix, par exemple) ne touche jamais aux vrais paiements, y compris un prélèvement SEPA en cours de vérification.
4. Bloc 3 : **« Activer les paiements »**. C’est en ligne : **toutes** les associations peuvent payer pour de vrai (la liste des associations de test ne sert qu’en mode test).
5. Refaites en mode réel les réglages de l’étape 3 qui sont propres à chaque mode (e-mails clients, relances).
6. Facultatif : en mode test, **Développeurs › Webhooks**, supprimez le webhook de test. S’il reste, ses notifications sont reconnues et ignorées par Assokit.

> Faites un premier vrai paiement avec une carte à vous sur une association de test, puis remboursez-le dans Stripe (voir plus bas) et résiliez l’abonnement.

---

## Ce qui se passe pour les associations

- **Essai gratuit de 14 jours** à l’inscription, sans carte. Rappels par e-mail à J-7, J-3, J-1 et le dernier jour, avec le lien « Choisir ma formule » (pas pour une association qui a déjà souscrit).
- **Souscription pendant l’essai** : l’association **garde tous ses jours d’essai**. Elle enregistre sa carte (ou son mandat SEPA, Apple Pay, Google Pay) sans rien payer ; le premier mois est prélevé **automatiquement le jour de la fin de l’essai**, puis chaque mois à cette date. Elle reçoit « Votre abonnement Assokit est souscrit », puis, 3 jours avant, « Premier prélèvement … le … » (sauf si elle a souscrit dans ces 3 jours). Le cockpit et l’application Fondateur affichent « ESSAI · carte enregistrée · 1er prélèvement le … ». Elle peut **annuler sans frais** avant cette date (Mon abonnement, ou portail Stripe) : rien n’est prélevé et l’essai se termine normalement. Une fois la date passée, le temps que Stripe prélève (« premier prélèvement en cours »), l’annulation sans frais n’est plus proposée ; elle pourra résilier dès que le prélèvement aura abouti (effet à la fin du mois payé). Le jour du prélèvement : payé → abonnement actif (« Votre abonnement Assokit est actif ») ; refusé → « en retard de paiement », comme une échéance refusée (15 jours de tolérance). Dans les 48 dernières heures de l’essai, ou après, le premier mois est prélevé tout de suite.
- **Vous prolongez l’essai** d’une association qui a souscrit (cockpit, application, ou nouvelle date de fin d’essai dans Pilotage › Abonnements) : le premier prélèvement est déplacé à la nouvelle date chez Stripe. Si Stripe ne répond pas, rien n’est changé et un message vous demande de réessayer. **Vous la passez sur une autre formule** depuis le cockpit : sa souscription Stripe est annulée (rien n’est prélevé).
- **Vous suspendez (« Abus »…) ou refusez une association qui a souscrit pendant son essai** : sa souscription est annulée chez Stripe, rien n’est prélevé ; elle reçoit « Votre abonnement Assokit est annulé : aucun prélèvement ». Si Stripe ne répond pas à ce moment-là, le cockpit (ou l’application) vous le dit : annulez l’abonnement dans Stripe avant la fin de l’essai. Sinon, à la fin de l’essai, Assokit l’arrête de lui-même, ne démarre aucun abonnement et vous envoie « Premier prélèvement à rembourser » s’il a été prélevé.
- **Fin de l’essai sans souscription** : l’association passe en accès limité (Démarrage), ses données sont conservées ; elle reçoit « Votre essai a pris fin » et peut choisir une formule à tout moment.
- **Changer de formule** (Mon abonnement › « Changer de formule », page `/stripe-change-plan`) :
  - abonnement **par carte** : une **montée** (vers une formule plus chère) prend effet tout de suite ; Stripe facture les jours restants au prorata sur la prochaine facture. Une **baisse** prend effet à la fin du mois payé : le nouveau prix est posé chez Stripe sans prorata, la formule actuelle reste jusqu’à l’échéance, puis Assokit applique la nouvelle à la nouvelle période (notification de Stripe) ;
  - souscription **pendant l’essai** : la formule choisie est remplacée chez Stripe, rien n’est prélevé avant la fin de l’essai ;
  - paiement **sur facture ou par virement** (ou Stripe pas encore activé) : une baisse est programmée et appliquée par le renouvellement mensuel (cron `renouvellements`), avant la facture ; une montée crée une demande au support (ticket « Changement de formule ») et vous recevez un e-mail : appliquez-la depuis le cockpit (Plan) et ajustez la facture ;
  - une baisse programmée s’annule d’un clic (« Annuler ce changement ») ; elle est oubliée si l’association résilie.
- **Offre fondateur** : « Mon abonnement » affiche « Prix et fonctions garantis jusqu’au … ». Si l’association change de formule, la garantie prend fin (la page le dit avant la confirmation). Prélevée par carte, elle utilise le prix Stripe de Pro : la synchronisation ne la remplace jamais par Pro d’après le prix.
- **Prélèvement SEPA** : la banque confirme en quelques jours ouvrés. Pendant ce temps l’essai ne se termine pas et aucun second paiement n’est possible ; l’abonnement s’active tout seul à la confirmation.
- **Chaque mois** : Stripe prélève la carte ou le compte enregistré et envoie le reçu ; la facture apparaît dans « Mon abonnement › Mes factures ».
- **Paiement refusé** : l’association reçoit un e-mail et voit « Régularisez sous N jours » (15 jours de tolérance, accès complet). « Régulariser » ouvre la facture Stripe à payer ; changer de carte dans le portail relance aussitôt le paiement. Après 15 jours sans paiement, l’Assistant IA et la diffusion d’e-mails sont bloqués (le reste de l’espace reste accessible). Si Stripe abandonne après ses relances (3 semaines), l’abonnement est arrêté : e-mail « Votre abonnement Assokit est arrêté », accès complet jusqu’à la fin de la tolérance si elle n’est pas finie, puis plan Démarrage.
- **Résiliation** (« Annuler mon abonnement » ou portail Stripe) : confirmée par e-mail avec la date de fin d’accès ; effet à la fin du mois payé, puis plan Démarrage. Aucun remboursement automatique (pas de « satisfait ou remboursé »).
- **Paiement impossible** (la page de paiement l’explique, avec « Nous contacter ») : association suspendue par vous pour un autre motif que la fin de l’essai ou un impayé (« Abus »…) ; association déjà abonnée sur facture ou par virement (pour passer à la carte, arrêtez d’abord la facturation manuelle à la fin de la période payée) ; association fermée.
- **Association fermée ou supprimée** depuis le cockpit (ou l’application) : ses abonnements Stripe, y compris un premier paiement encore en attente, sont arrêtés. Si un prélèvement SEPA est malgré tout confirmé ensuite, Assokit arrête l’abonnement et vous alerte pour rembourser.
- **Option domaine personnel** : plus vendue tant que la fonction n’est pas livrée (aucun prix créé, aucun bouton). Le jour où elle l’est, définissez `AK_CUSTOM_DOMAIN_LIVE` : elle redevient proposée à 10 € HT/mois sur Pro, comprise dans les formules qui l’incluent (case « domaine » de la formule), jamais sur Essentiel. Une option déjà prélevée continue d’apparaître et d’être facturée.
- **Option Site internet** (Mon abonnement › « Site internet », page `/mon-asso-plan-site`) : un administrateur la commande avec une formule payante (pas pendant un essai sans formule choisie), choisit l’adresse `assokit.fr/site/<identifiant>` et accepte l’article 4 bis des CGU. Par carte, Stripe prélève tout de suite la création et la première mensualité (75,00 € HT), puis 15,00 € HT chaque mois sur un abonnement distinct de la formule ; par virement, deux factures, puis une par mois. Une fois payée, vous préparez le site (en incarnant l’administrateur, dans la page « Site internet » de son espace), puis vous le mettez en ligne depuis le cockpit (page des sites, `/fondateur-sites`) ; l’association le modifie et le republie ensuite elle-même. Engagement de 12 mois à compter de la première mensualité : une résiliation demandée avant prend effet à la fin de l’engagement. Impayé : 15 jours de tolérance, puis site hors ligne (contenu conservé), remis en ligne au paiement. Si la formule s’arrête, l’option continue (site en ligne, plus modifiable en accès limité). Une suspension manuelle de l’association retire le site du public mais ne change pas la facturation de l’option : arrêtez-la vous-même si besoin. Rien de tout cela n’apparaît dans l’application mobile.
- **Application mobile** : aucun prix ni paiement n’y apparaît (règles d’Apple et de Google) ; tout se fait sur le site.

---

## Paiements reçus par les associations (Stripe Connect)

Chaque association peut faire payer en ligne **ses** factures, **ses** cotisations et **ses** dons (carte, Apple Pay, Google Pay, prélèvement SEPA). Elle relie **son propre compte Stripe** depuis Assokit (menu Finances › **Paiements en ligne**). L’argent va directement sur le compte de l’association : il ne transite jamais par RBPS, les frais Stripe sont à sa charge, et Assokit ne prend aucune commission (CGU § 11 bis). Assokit est un intermédiaire technique, pas un prestataire de paiement.

### A. Activer Stripe Connect sur le compte RBPS (une seule fois, à la main)

Stripe ne permet pas de le faire par l’API. Faites-le d’abord en **mode test**, puis refaites-le en **mode réel**.

1. Tableau de bord Stripe › **Connect** (menu de gauche, ou [dashboard.stripe.com/connect](https://dashboard.stripe.com/connect)) › **Commencer**.
2. Type de plateforme : **« Plateforme »** (des utilisateurs reçoivent des paiements de leurs propres clients). Comptes : **« Standard »** (l’association a son propre tableau de bord Stripe, gère ses remboursements et ses litiges, et Stripe lui facture ses frais).
3. **Profil de la plateforme** : activité « Logiciel » (logiciel de gestion pour associations et petites entreprises), site https://assokit.fr, description courte : « Les associations clientes d’Assokit reçoivent les cotisations, dons et paiements de factures de leurs membres et clients sur leur propre compte Stripe. Assokit ne détient aucun fonds et ne prend aucune commission. »
4. **Image de marque Connect** (Paramètres › Connect › Image de marque) : nom « Assokit », icône et couleur (vert #059669). C’est ce que l’association voit pendant son inscription sur Stripe.
5. En **mode réel**, Stripe examine le profil de la plateforme avant d’ouvrir Connect (quelques jours). Tant que ce n’est pas fait, la ligne Stripe Connect reste ⚠.
6. Clé **restreinte** (rk_…) : ajoutez les droits d’écriture « Comptes connectés » (Accounts), « Liens de compte » et « Sessions Checkout ». Avec la clé secrète standard (sk_…), rien à faire.

### B. Brancher Assokit

1. Étape 1 faite (migration `2026-10-30-paiements-en-ligne-associations.sql`).
2. Configuration Stripe › **« Configurer Stripe automatiquement »** : la ligne « Paiements des associations (Stripe Connect) » doit être ✓ (webhook `https://assokit.fr/stripe-connect-webhook` créé, 9 événements, secret enregistré). **Déjà configuré avant le 30/10/2026 (8 événements) ?** Relancez « Configurer Stripe automatiquement » une fois : le webhook reçoit aussi la décision de la banque sur les litiges (`charge.dispute.closed`). Si elle reste ⚠ « Stripe Connect n’est pas encore activé », refaites la partie A dans le bon mode.
3. Bloc **4. Paiements reçus par les associations** › **« Ouvrir les paiements en ligne aux associations »**. Le bouton « Mettre en pause » retire tous les boutons « Payer en ligne » (les paiements déjà faits restent enregistrés et les notifications de Stripe continuent d’être traitées).
4. Le même bloc montre les associations reliées (« ✓ Encaisse », « ⚠ Inscription à terminer », « ⏳ Vérification Stripe », « ✕ Déconnecté ») et les montants encaissés ce mois-ci et au total.

En **mode test**, comme pour les abonnements, seules les associations de test (bloc 3) voient le paiement en ligne. Les espaces de démonstration (DEMO F et démos commerciales) ne peuvent jamais relier de compte en mode réel.

### C. Tout essayer en mode test

Avec une association de test, dans le navigateur (jamais dans l’application) :

1. **Paiements en ligne › « Connecter mon compte Stripe »** : la page d’inscription de Stripe s’ouvre ; en mode test, Stripe propose de **passer** les vérifications (bouton « Utiliser des données de test »). Au retour, la page affiche « ✓ Paiements en ligne actifs ». Cochez Factures, Cotisations, Dons et Prélèvement SEPA, puis « Enregistrer ».
2. **Facture** : créez une facture, envoyez-la (l’e-mail contient « Payer en ligne… » et le lien ; le PDF a un QR code « Payer en ligne »). Ouvrez le lien, « Payer … en ligne », carte **4242 4242 4242 4242**. Retour sur « Paiement confirmé — merci ! » ; la facture est « Payée » (règlement « Carte bancaire », référence pi_…), les relances s’arrêtent, l’association reçoit « 💳 Paiement en ligne reçu » (cloche et e-mail), le client reçoit « Reçu de paiement ».
3. **Cotisation** : Cotisations › la campagne › bloc « Paiement en ligne par carte » : copiez le lien (ou le QR code), ouvrez-le, choisissez un tarif, payez. Le paiement apparaît « 💳 CB (Stripe) » dans la campagne avec les frais Stripe. Avec le **lien personnel** d’un adhérent (même bloc, ou e-mail de relance de cotisation), son adhésion est prolongée.
4. **Don** : créez une campagne de type « Dons » ; la page `/don/…` propose un montant libre (1 € minimum, 10 000 € maximum).
5. **Prélèvement SEPA** : IBAN de test **FR1420041010050500013M02606** (accepté) ou **FR8420041010050500013M02607** (rejeté) : la facture affiche « Prélèvement SEPA en cours » puis passe « Payée » (ou « rejeté », avec un e-mail au payeur et à l’association).
6. **Remboursement** : dans le tableau de bord Stripe de l’association, remboursez un paiement. Une cotisation passe « Remboursé » ; une facture repasse « à payer » (établissez un avoir si la vente est annulée) ; l’association reçoit « ↩ Paiement en ligne remboursé ». Un remboursement **partiel** d’une cotisation ou d’un don ajoute une ligne négative dans la campagne (totaux et export FEC au montant net) ; celui d’une facture laisse la facture payée (avoir partiel à établir).
7. **Litige** : carte de test **4000 0000 0000 0259** (contestation automatique). L’association reçoit « ⚠ Paiement en ligne contesté », puis, à la décision de la banque, « ✓ Litige gagné » (rien ne change) ou « ⚠ Litige perdu » (le paiement est annulé comme un remboursement total : facture de nouveau « à payer », cotisation « Remboursé »).

Les paiements faits en mode test sont enregistrés comme de vrais paiements dans les associations de test (factures payées, cotisations) : faites ces essais avec des factures et des campagnes de test, puis annulez-les. Les comptes Stripe de test des associations ne servent pas en mode réel : au passage en mode réel, chaque association relie de nouveau son compte (« Connecter mon compte Stripe »).

### D. Ce que voient les associations et leurs payeurs

- **Paiements en ligne** (administrateur ou trésorier) : relier / reprendre l’inscription / état du compte (paiements, versements, informations demandées par Stripe) / choisir ce qui se paie en ligne / se déconnecter / derniers paiements avec les frais Stripe. Guide à leur transmettre : **https://assokit.fr/aide/paiements-en-ligne** (page publique, aussi liée depuis « Paiements en ligne » et depuis chaque campagne ; son texte est `docs/paiements-en-ligne-associations.md`). Une structure de type **TPE / entreprise** ne voit ni les campagnes de dons ni la case « Dons » (une entreprise ne reçoit pas de dons).
- **Payeur** : page Stripe aux couleurs d’Assokit, au nom de l’association ; reçu « Reçu de paiement » envoyé au nom de l’association (ce n’est pas un reçu fiscal).
- **Application mobile** : jamais de paiement dans l’application (règles d’Apple et de Google). Les pages de paiement s’ouvrent dans le navigateur du téléphone ; les fiches facture et campagne proposent « Partager le lien de paiement ». La page « Paiements en ligne » y est en lecture seule.
- **Comptabilité (export FEC)** : un paiement en ligne est compté comme un règlement manuel (512 / 411 pour une facture, 512 / 756 pour une cotisation, 512 / **754100 Dons manuels** pour un don) ; les frais Stripe de chaque paiement sont passés en **627800 Frais et commissions bancaires**. Le compte 512 suit les paiements bruts moins les frais ; les virements de Stripe vers la banque arrivent plus tard (rapprochement à faire par le comptable). À valider avec un expert-comptable.
- **Remboursements et litiges** : l’association les gère dans **son** tableau de bord Stripe ; Assokit se met à jour (cotisation « Remboursé », facture de nouveau « à payer », alerte en cas de contestation, puis litige gagné ou perdu). RBPS n’intervient pas. Stripe n’envoie pas toujours ses notifications dans l’ordre : un remboursement ou un litige arrivé avant le paiement lui-même est appliqué après lui (Assokit relit le paiement chez Stripe, sinon répond « à renvoyer » et Stripe réessaie).
- **Prélèvement SEPA en cours** (quelques jours ouvrés) : pas de relance de la facture ni de rappel de cotisation, pas de second paiement (page de la facture, lien personnel, carte « Renouveler ma cotisation »). La page Relances affiche « ⏳ Prélèvement SEPA en cours ».
- **Une seule page de paiement ouverte** par facture (et par cotisation d’un même adhérent) : en ouvrir une nouvelle ferme l’ancienne chez Stripe ; marquer la facture payée à la main, l’annuler par un avoir ou « Déconnecter » ferme aussi les pages encore ouvertes. Si Stripe ne répond pas à ce moment-là, une page déjà ouverte reste valable une heure au plus : un paiement fait d’ici là est enregistré (et signalé « à rembourser » si la facture était déjà réglée).
- **Compte Stripe de l’association** : un « Connecter » (double clic, onglet resté ouvert) ou une panne passagère de Stripe ne remplace jamais un compte relié. Un nouveau compte n’est créé que si Stripe dit l’ancien inaccessible (accès retiré, compte supprimé) ; ses prélèvements SEPA encore en attente sont alors clos et listés à l’association (« à vérifier dans votre tableau de bord Stripe »), et ses derniers événements (remboursement, litige d’un paiement déjà fait) sont encore appliqués.

### E. Anciennes clés Stripe saisies par des associations

L’ancienne page « Configuration des paiements » permettait à une association de coller ses propres clés Stripe : ce n’est plus possible, et elles ne servent à rien. Elles restent en base tant que vous ne les effacez pas. Pour les effacer (recommandé, après accord), dans phpMyAdmin :

```
UPDATE org_payment_settings SET stripe_secret_key = NULL, stripe_webhook_secret = NULL, stripe_publishable_key = NULL, stripe_enabled = 0;
```

---

## Voir les paiements

- **Assokit › Configuration Stripe › Activité récente** : derniers paiements (payés, à régulariser, refusés) et notifications Stripe en échec.
- **Alertes** : un e-mail et une notification dans le cockpit à chaque nouvel abonnement, refus de paiement, résiliation, remboursement, litige, double abonnement ou option domaine.
- **Stripe** : Paiements, Facturation › Abonnements, Facturation › Factures, Clients. Les virements vers votre compte bancaire : Soldes (ou « Virements »).

## Remboursements, litiges et annulations

- **Rembourser** : Stripe › Paiements › le paiement › « Rembourser ». Assokit vous envoie une alerte mais ne change pas l’abonnement : si vous voulez aussi l’arrêter, annulez-le (ci-dessous).
- **Arrêter un abonnement tout de suite** : Stripe › Facturation › Abonnements › l’abonnement › « Annuler l’abonnement » › « Immédiatement ». Assokit passe l’association au plan Démarrage. Fermer ou supprimer l’association depuis le cockpit annule aussi son abonnement Stripe.
- **Litige** (contestation auprès de la banque) : alerte « Contestation de paiement » ; répondez dans Stripe › Paiements › Litiges avant la date limite.
- **Changer une association de formule depuis le cockpit** ne touche pas Stripe : si le cockpit affiche « Abonnement Stripe … toujours actif », annulez-le dans Stripe.

## Prix et TVA

- **Prix de l’offre fondateur** : 14,99 € HT, garanti 12 mois aux associations rattachées (il ne se modifie pas dans Pilotage › Plans tarifaires). Ce n’est plus le prix de Pro : « Configurer Stripe automatiquement » lui donne son propre produit et son propre prix Stripe (`ak_formule_fondateur`), jamais proposés à la vente ; aujourd’hui, l’offre se paie sur facture.
- **Changer le prix** : modifiez-le dans Pilotage › **Plans tarifaires**, puis cliquez **tout de suite** sur « Configurer Stripe automatiquement ». Tant que ce n’est pas fait, le paiement en ligne est refusé (« momentanément indisponible », aucun montant prélevé) et vous recevez l’alerte « Paiement bloqué : prix Stripe à mettre à jour » : jamais un montant prélevé différent de celui affiché. Un nouveau prix Stripe est créé pour les **nouveaux** abonnements, l’ancien est archivé : les associations déjà abonnées gardent leur montant (Stripe ne change jamais le prix d’un abonnement en cours ; pour le leur appliquer, prévenez-les 30 jours avant, CGU § 4).
- **Prix de l’option Site internet** : Pilotage › **Tarifs & TVA**, carte « Option Site internet » (frais de création et mensualité HT, case « Proposée à la vente »). Relancez ensuite « Configurer Stripe automatiquement » : nouveaux prix Stripe pour les nouvelles commandes ; les commandes passées gardent leur prix (figé sur chaque commande). Décocher « Proposée à la vente » retire l’option de toutes les pages (Tarifs, accueil, Mon abonnement) sans toucher aux sites en cours. Les prix peuvent aussi être saisis à la main (Config Stripe › Réglages avancés › Option Site internet : un prix mensuel et un prix unique, vérifiés chez Stripe).
- **Le jour où RBPS devient assujettie à la TVA** : la TVA est due sur **toutes** les ventes à partir de la date d’assujettissement, abonnements déjà en cours compris. Aucune facture sans TVA ne doit être émise après cette date.
  1. Assokit › Paramètres société : cochez « Société assujettie à la TVA » et saisissez le numéro de TVA de RBPS (il s’ajoute aux mentions des factures) ; ajoutez-le aussi dans Stripe (Paramètres › Détails de l’entreprise) ;
  2. Assokit › Configuration Stripe › bloc TVA : **« Activer la TVA »**, puis « Configurer Stripe automatiquement ». La mention « TVA non applicable, art. 293 B du CGI » est retirée du pied de facture de **tous** les clients Stripe (le message de confirmation donne le nombre de clients mis à jour) ;
  3. abonnements **déjà en cours** (Assokit n’applique la TVA automatiquement qu’aux nouveaux) : dans Stripe › Facturation › Abonnements › chaque abonnement › « Mettre à jour l’abonnement » › ajoutez le taux « TVA 20 % » (créé par Assokit), sans prorata, avant leur prochaine échéance. Cela vaut aussi pour les abonnements « Essai » souscrits pendant l’essai et pas encore prélevés (le message de confirmation donne leur nombre) : les pages de ces associations affichent le montant que Stripe prélèvera vraiment (« TTC » seulement si leur abonnement porte la TVA). Même chose pour les abonnements de l’option Site internet. Deux choix commerciaux : garder le prix HT (le montant prélevé augmente de 20 % : prévenez chaque association 30 jours avant, CGU § 4) ou garder le montant prélevé (baissez alors le prix HT de ces abonnements). Demandez à votre comptable lequel retenir.

## À prévoir : facturation électronique

La réforme de la facturation électronique impose aux TPE et micro-entreprises d’**émettre** des factures électroniques à partir du **1er septembre 2027** pour leurs clients assujettis à la TVA (voir docs/FACTURATION-ELECTRONIQUE.md). Les factures PDF de Stripe devront alors passer par une plateforme agréée (PA). À vérifier avec votre comptable avant cette date : quelles associations clientes sont concernées, et quelle plateforme choisir.

---

## En cas de problème

| Ce que vous voyez | Que faire |
|---|---|
| ✕ « Base de données prête » | Refaites l’étape 1 (commande `migrations/run.php`), puis recliquez. |
| ✕ « Clés API » | Recopiez les deux clés depuis Développeurs › Clés API, du même mode (test ou réel). |
| ✕ « Compte Stripe activé » (mode réel) | Terminez l’activation du compte dans Stripe (étape 2). |
| ✕ « Webhook » | En mode réel, ouvrez la page en **https://assokit.fr** (sans www) et recliquez. |
| ⚠ « Prélèvement SEPA » | Activez-le dans Paramètres › Moyens de paiement, puis recliquez. |
| ⚠ « Mentions des factures » | Complétez Paramètres société (raison sociale, SIREN, adresse), puis recliquez. |
| ⚠ « Option Site internet » | Migration `2026-11-12-site-internet.sql` à passer, ou prix de l’option absents de Tarifs & TVA : corrigez, puis recliquez. D’ici là, l’option se commande par virement. |
| Alerte « Paiement bloqué : prix Stripe à mettre à jour » | Le prix a changé dans Plans tarifaires : recliquez sur « Configurer Stripe automatiquement ». |
| Une association voit « Le paiement en ligne ouvre très bientôt » | Stripe est en mode test et elle n’est pas dans la liste des associations de test (bloc 3) ; en mode réel, tout le monde peut payer. |
| ⚠ « Domaine Apple Pay / Google Pay » | La carte reste proposée. Si Stripe demande un fichier de vérification Apple, téléchargez-le depuis Paramètres › Domaines des moyens de paiement et déposez-le dans `~/public_html/.well-known/` (il n’est pas dans le dépôt : `git pull` ne l’apporte pas). |
| ⚠ « Paiements des associations (Stripe Connect) » | Activez Connect dans Stripe (section « Paiements reçus par les associations », partie A), dans le mode affiché, puis recliquez. Les abonnements n’en dépendent pas. |
| Une association voit « Le paiement en ligne ouvre très bientôt » sur Paiements en ligne | Bloc 4 fermé, migration 2026-10-30 manquante, webhook Connect absent, ou mode test et association hors de la liste de test. |
| Un payeur a payé, mais la facture ou la cotisation n’est pas à jour | La page « Paiement confirmé » l’enregistre ; sinon la notification de Stripe (webhook Connect). Regardez Activité récente (notifications en échec) et, dans Stripe, Développeurs › Webhooks › le webhook « Stripe Connect ». |
| « Notification(s) en échec » dans Activité récente | Stripe renvoie automatiquement pendant 3 jours. Si cela dure, regardez le détail dans Développeurs › Webhooks et contactez le développeur. |
| Une association dit avoir payé mais reste « en essai » | Sa page « Paiement confirmé » active l’abonnement ; sinon la notification de Stripe le fait. Vérifiez Activité récente, puis Développeurs › Webhooks. |
| « ESSAI · carte enregistrée · prélèvement en cours » après la fin de l’essai | Normal pendant environ une heure (Stripe prélève peu après la fin de l’essai ; quelques jours ouvrés pour un prélèvement SEPA). Sans nouvelle de Stripe, Assokit relit l’abonnement toutes les 10 minutes ; si rien ne se passe pendant 3 jours, l’essai se termine normalement : regardez l’abonnement dans Stripe. |

## Récapitulatif des commandes serveur

```
cd ~/public_html
git pull
/usr/local/bin/php migrations/run.php 2026-10-28-stripe-mise-en-service.sql
/usr/local/bin/php migrations/run.php 2026-10-29-stripe-souscription-pendant-essai.sql
/usr/local/bin/php migrations/run.php 2026-10-30-paiements-en-ligne-associations.sql
/usr/local/bin/php migrations/run.php 2026-11-09-grille-tarifaire.sql
/usr/local/bin/php migrations/run.php 2026-12-02-pro-20-99.sql   # ancienne grille (29,99 €) : ne change plus rien aujourd'hui
/usr/local/bin/php migrations/run.php 2026-12-03-formule-historique-pro.sql   # formule historique enregistrée sous « pro » : redevient « assokit » ; sinon sans effet
/usr/local/bin/php migrations/run.php 2026-12-04-grille-1499-2199.sql   # grille du 04/12/2026 : Essentiel 14,99 € / 20 membres, fondateur 14,99 € (avant le rattachement)
/usr/local/bin/php migrations/run.php 2026-12-04-verif-essentiel-20-membres.sql   # lecture seule : Essentiel ou essais au-delà de 20 membres
/usr/local/bin/php cli-rattacher-fondateur.php            # liste, puis :
/usr/local/bin/php cli-rattacher-fondateur.php --apply --email   # rattache les clients à 49,99 € (e-mail « 49,99 € HT → 14,99 € HT ») ; ceux déjà rattachés à 29,99 € ou 20,99 € passent à 14,99 € (e-mail une fois)
/usr/local/bin/php migrations/run.php 2026-11-09-grille-tarifaire.sql   # assokit devient Pro à 21,99 €
/usr/local/bin/php migrations/run.php 2026-11-11-grille-limites-membres.sql
/usr/local/bin/php migrations/run.php 2026-11-12-site-internet.sql
/usr/local/bin/php migrations/run.php 2026-12-02-pro-20-99.sql   # relance sans risque : ne change plus rien
/usr/local/bin/php migrations/run.php 2026-12-04-grille-1499-2199.sql   # relance NÉCESSAIRE : essais de l'ancienne table subscriptions à 21,99 (une nouvelle relance ne change plus rien)
/usr/local/bin/php migrations/run.php 2026-11-09-grille-site-blog.sql   # article « Créer une association » : ancienne formule Démarrage
/usr/local/bin/php migrations/run.php 2026-12-05-conversion-essais.sql   # date de conversion des essais (entonnoir du cockpit) ; relance sans risque
/usr/local/bin/php cli-maj-prix-articles.php              # articles du blog : SIMULATION, relire l'avant / après et « À RELIRE À LA MAIN »
/usr/local/bin/php cli-maj-prix-articles.php --apply      # corrige (sauvegarde d'abord ; en cas de problème : --restaurer=LOT)
# puis ouvrez une fois https://assokit.fr/tarifs (réécrit uploads/offer-price.json, prix de l'option compris ;
#   sinon cron-trial-check.php le fait dans les 10 minutes)
# puis Config Stripe › « Configurer Stripe automatiquement » (formules + option Site internet) › « Activer les paiements »
# contrôle : assokit 2199 et grille_version = 202611, fondateur 1499, ak-essentiel 1499 et limit_adherents = 20,
#            ak-equipe 5999 et limit_adherents = 3000 (étape 1 bis, point 6)
```

Tâches planifiées : `cron-trial-check.php` toutes les 10 minutes, `cron_subscriptions.php` chaque jour à 8 h et `cron-point-tresorier.php` le lundi à 7 h 40, avec `/usr/local/bin/php` (voir l’étape 1 et 1 ter) ; `cron.php?job=all` (ou `job=sites`) chaque jour pour l’option Site internet.
