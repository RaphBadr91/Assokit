# Formule annuelle : 12 mois payés 10 (« 2 mois offerts »)

Décision du fondateur (18/12/2026) : Essentiel, Pro et Équipe peuvent se payer à l'année, au prix de
**10 mois de la formule**. Aucune remise ni code promo : c'est un second prix Stripe de la même formule.
Ni l'offre fondateur ni le Sur-mesure ne se paient à l'année.

Le prix annuel n'est jamais saisi : il vaut toujours 10 × le prix mensuel HT de la formule
(Pilotage › Plans tarifaires, `asso_plans.price_cents`). Avec la grille actuelle : Essentiel 149,90 € HT/an,
Pro 219,90 € HT/an, Équipe 599,90 € HT/an (TVA non applicable, art. 293 B du CGI, tant que le taux vaut 0).

**La vente à l'année est FERMÉE tant que vous ne l'ouvrez pas** (étape 5). Fermée, rien ne change nulle part :
pages, e-mails et paiements restent exactement mensuels (contrôlé au banc, page par page).

L'application mobile n'est pas concernée : toutes les pages qui parlent de l'annuel (Tarifs, Mon abonnement,
Paiement, Changer de formule, Annuler) sont déjà bloquées dans l'app, et la création d'un abonnement refuse toute
requête venue de l'app.

---

## Mise en production (dans l'ordre, en SSH, depuis `~/public_html`)

1. `git pull`, puis vérifier les fichiers :
   ```
   /usr/local/bin/php -l annual-billing-helpers.php
   /usr/local/bin/php -l cli-formule-annuelle.php
   /usr/local/bin/php -l stripe-create-payment-intent.php
   /usr/local/bin/php -l mon-asso-paiement.php
   /usr/local/bin/php -l mon-asso-plan.php
   ```
2. Base de données (idempotente, relançable sans effet) :
   ```
   /usr/local/bin/php migrations/run.php 2026-12-18-formule-annuelle.sql
   ```
   Elle ajoute `asso_plans.stripe_price_id_yearly` et `asso_subscriptions.billing_cycle`. Rien d'autre.
3. Prix annuels chez Stripe — **aucune action dans le tableau de bord Stripe, aucune clé à saisir** : Assokit les
   crée lui-même avec les clés déjà enregistrées, **la première fois seulement sur demande explicite**, une fois
   l'examen Apple / Google terminé :
   `/usr/local/bin/php cli-formule-annuelle.php --preparer-prix`
   Avant cela, « Configurer Stripe automatiquement » (Cockpit › Configuration Stripe) ne crée **aucun** prix annuel
   (ligne « Formule annuelle : vente à l'année pas encore préparée », simple information) : rien ne change chez
   Stripe ni dans les changements de formule tant que l'annuel n'a pas été préparé.

   Chaque prix est créé sur le produit existant de la formule (`ak_formule_<slug>`), clé
   `ak_formule_<slug>_annuel`, HT. Relancé, rien n'est recréé. Une fois les prix annuels préparés, si vous changez
   un jour le prix mensuel dans Pilotage, relancez « Configurer Stripe automatiquement » : le prix annuel suit (l'ancien est archivé, les
   abonnés déjà en place gardent leur montant). D'ici là, toute souscription annuelle est refusée sans rien
   prélever et vous êtes prévenu par e-mail (jamais de prélèvement à un autre montant que celui affiché).
4. État (lecture seule, à tout moment) : `/usr/local/bin/php cli-formule-annuelle.php`
5. **Une fois l'examen Apple / Google terminé** (cgu.php est affichée dans l'app) :
   - appliquer le texte des conditions générales : `git apply docs/patch-cgu-formule-annuelle.diff`
     (§ 4 et § 8 ; le texte annuel n'apparaît que lorsque la vente à l'année est ouverte) et changer la date
     « Version du … » de cgu.php le jour de l'ouverture ;
   - puis ouvrir la vente : `/usr/local/bin/php cli-formule-annuelle.php --activer`
     (refusé tant qu'un prix annuel manque ou ne correspond pas : rien ne s'ouvre à moitié).

   Pour refermer : `/usr/local/bin/php cli-formule-annuelle.php --desactiver` (les abonnés annuels déjà en place
   restent annuels et gérés normalement).

Aucune nouvelle tâche planifiée : le rappel d'échéance des abonnements annuels est fait par `cron_subscriptions.php`
(déjà installé, chaque jour à 8 h, étape 5).

---

## Ce que voient les associations (vente ouverte)

- **/tarifs** : sous chaque prix, « ou 149,90 € HT/an · 2 mois offerts » ; deux phrases de FAQ.
- **Mon abonnement** (pendant l'essai ou sans abonnement) : bascule « Au mois / À l'année (2 mois offerts) »
  au-dessus des formules ; à l'année, prix annuels et « 12 mois pour le prix de 10 ».
- **Paiement** : bascule « Paiement mensuel / Paiement annuel », récapitulatif de l'année, « 2 mois offerts
  (43,98 € HT d'économie par an) » pour Pro, mentions : renouvellement chaque année, résiliation à tout moment avec
  effet à la fin de l'année payée, aucun remboursement au prorata, rappel par e-mail au moins un mois avant chaque
  échéance.
- **Pendant l'essai**, exactement comme au mois : « 0 € aujourd'hui », la carte ou le mandat SEPA est enregistré,
  l'année est prélevée le jour de la fin de l'essai ; annulation sans frais d'ici là.
- **Abonné annuel** : « Équipe · 599,90 € HT/an », « Annuel », « Total annuel », « Prélèvement annuel via
  Stripe », prochaine échéance dans un an. Changer de formule garde l'annuel : montée tout de suite (la différence
  pour les mois restants est facturée aussitôt, au prorata), baisse à la fin de l'année payée. Si la carte est
  refusée ou demande une authentification (3-D Secure) au moment de la montée, **rien ne change** : la montée attend
  le paiement de la facture (23 h au plus, page de paiement Stripe ouverte aussitôt), jamais d'impayé pour une
  montée volontaire : la facture refusée ou en attente de 3-D Secure (invoice.payment_failed /
  payment_action_required, motif « subscription_update ») est seulement enregistrée, sans « retard de paiement »,
  sans tolérance ni e-mail d'impayé à l'association ; le Fondateur reçoit une alerte avec le lien de paiement. Même
  règle pour `--passer-annuel`. Une erreur passagère de Stripe pendant un changement de formule est refusée
  (« réessayez ») : jamais le prix mensuel posé sur un abonnement annuel.
- **E-mails** : confirmation de souscription, « abonnement actif », rappel J-3 du premier prélèvement disent
  « chaque année » ; **rappel d'échéance** entre 60 et 32 jours avant chaque renouvellement (date, montant,
  comment ne pas renouveler ; mention de l'article L215-1 du Code de la consommation), un seul par échéance,
  jamais à une association de démonstration ou d'examen. C'est un e-mail lié au contrat : il part même à une adresse
  désinscrite des offres.

## Passer un abonné mensuel à l'annuel (à sa demande)

« Mon abonnement » propose aux abonnés mensuels par carte d'Essentiel, Pro ou Équipe (jamais à l'offre fondateur ni au Sur-mesure) : « Envie de payer à l'année ? écrivez-nous ». Pour le faire :

```
/usr/local/bin/php cli-formule-annuelle.php --passer-annuel=<n° de l'association>              # aperçu, rien n'est fait
/usr/local/bin/php cli-formule-annuelle.php --passer-annuel=<n° de l'association> --confirmer
```

Stripe facture tout de suite l'année, moins la part non utilisée du mois en cours ; la nouvelle échéance est dans un
an. Si la carte est refusée ou demande une confirmation, **rien ne change** (l'abonnement reste mensuel) et le script
donne le lien de paiement à transmettre à l'association.

**À tester une fois en mode test Stripe avant d'ouvrir la vente à l'année** (et donc avant de proposer ce passage
aux abonnés) : un abonné mensuel de test, `--passer-annuel=N` puis `--confirmer`, avec une carte de test qui passe
(4242 4242 4242 4242) puis une carte qui demande l'authentification (4000 0027 6000 3184). Le banc privé ne peut pas
le vérifier : son faux Stripe n'applique pas les règles de Stripe. Détail technique : la mise à jour « en attente »
(`payment_behavior=pending_if_incomplete`) n'accepte que les éléments et le prorata ; les métadonnées sont posées
par un second appel une fois le passage fait.

Abonné par **prélèvement SEPA** (refusé par le script, le prélèvement se confirme en plusieurs jours) : tableau de
bord Stripe › Clients › le client › l'abonnement › **Mettre à jour l'abonnement** › remplacer le prix
« … HT / mois » par le prix « … HT / an (12 mois payés 10) » de la même formule › laisser le **calcul au prorata**
activé et choisir de **facturer immédiatement** › Mettre à jour. Assokit note l'annuel tout seul (webhook).

## Limites connues

- Le cockpit (MRR) compte un abonné annuel au prix mensuel de sa formule : l'abonné annuel rapporte en réalité
  10/12 de ce montant par mois.
- Les clients payés sur facture ou par virement, l'offre fondateur et le Sur-mesure restent mensuels.
- L'option Site internet reste un abonnement mensuel séparé (12 mois d'engagement), indépendant de la formule.
- Faire relire par un juriste : le texte des conditions générales (patch ci-dessus) et le rappel d'échéance
  (reconduction tacite, art. L215-1 à L215-3 du Code de la consommation, applicables aux non-professionnels).
