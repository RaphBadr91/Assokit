<?php
/**
 * 60 — La collectivité de démonstration « Ville de Démoville » et son agent.
 * ------------------------------------------------------------------
 * Sixième compte de connexion de la démo :
 *
 *   collectivite@demo-f.assokit.fr   Mathilde Renaud   service Vie associative
 *
 * C'est un agent de collectivité : il n'appartient à aucune association
 * (users.org_id vide), il est rattaché à la collectivité fictive « Ville de
 * Démoville » (parent_orgs), qui suit DEMO F et quatre associations fictives.
 * Dans l'application mobile, ce compte ouvre l'écran « Espace collectivité »
 * (api/app-dashboard.php, profile « mairie ») puis l'espace collectivité du
 * site (/mairie-dashboard). Il sert aux captures des stores et à l'examen
 * de l'application : même mot de passe que les autres comptes de la démo.
 *
 * Tout est fictif : « Démoville » n'existe pas, les quatre associations
 * suivies n'ont aucun compte de connexion et toutes les adresses sont en
 * @demo-f.assokit.fr (aucun e-mail ne part, voir demo-guard.php).
 *
 * Ce module est rejoué chaque nuit avec le reste de la démo. Il ne touche
 * qu'à ce qu'il crée :
 *   - la ligne parent_orgs dont la colonne notes vaut exactement DFC_MARQUE
 *     (jamais supprimée : son id reste stable, elle est remise à neuf) ;
 *   - les comptes rattachés à cette collectivité (l'agent de démo est remis
 *     à neuf sur place, les autres sont effacés) ;
 *   - les organisations dont le slug est dans dfc_associations() ET dont
 *     internal_notes vaut exactement DFC_MARQUE_ASSO (jamais supprimées,
 *     leurs données sont effacées puis recréées) ;
 *   - les canaux de suivi (channels.is_mairie_channel) de cette collectivité.
 *
 * Les quatre associations suivies n'ont AUCUN compte de rôle « admin » : les
 * tâches planifiées qui écrivent « à un administrateur » (coach, relances,
 * point du trésorier) les ignorent, comme elles ignorent une association vide.
 *
 * Sans la table parent_orgs (serveur sans l'espace collectivité), le module ne
 * crée rien et le signale par une note : la démo DEMO F n'en dépend pas.
 * ------------------------------------------------------------------
 */

/** Partie locale de l'adresse du compte de démonstration de la collectivité. */
const DFC_LOCAL = 'collectivite';

/** Marque exacte de la collectivité de démo (parent_orgs.notes). Ne jamais changer. */
const DFC_MARQUE = 'DEMO F — collectivité de démonstration (fictive), reconstruite chaque nuit par seed-demo-formation.php. Ne pas modifier.';

/** Marque exacte des associations fictives suivies (organizations.internal_notes). Ne jamais changer. */
const DFC_MARQUE_ASSO = 'DEMO F — association fictive suivie par la collectivité de démonstration « Ville de Démoville ». Aucun compte de connexion. Reconstruite chaque nuit (seed-demo-formation.php). Ne pas facturer.';

/** L'agent de démonstration : [prénom, nom, fonction]. */
function dfc_agent(): array
{
    return ['Mathilde', 'Renaud', 'Chargée de mission — service Vie associative, Ville de Démoville'];
}

/**
 * Associations fictives suivies par la collectivité, en plus de DEMO F.
 * slug => [nom, raison sociale, forme, nombre d'adhérents, dernière connexion (jours),
 *          présidence [prénom, nom], lié depuis (jours),
 *          projets [[nom, lieu, statut, budget, bénéficiaires, avancement %, début (j), fin (j)]],
 *          subventions [[nom, financeur, statut, demandé]],
 *          événements [[jour, heure, durée (h), titre, lieu]],
 *          messages du canal de suivi [[auteur 'agent'|'asso', jour, heure, texte]]]
 * Les slugs ne commencent pas par « demo- » : les anciens scripts de démo
 * (demo-sql/, cron-demo-reset.php) visent « demo-% ».
 */
function dfc_associations(): array
{
    return [
        'df-suivie-omnisports' => ['Club omnisports de Démoville', 'Club omnisports de Démoville', 'Association loi 1901', 64, -1,
            ['Hugo', 'Lambert'], -410,
            [['École multisports 6–11 ans', 'Démoville — gymnase des Tilleuls', 'active', 6200, 48, 55, -95, 120],
             ['Tournoi inter-quartiers', 'Démoville — stade municipal', 'active', 3800, 120, 30, -20, 45]],
            [['Subvention de fonctionnement — saison sportive', 'Ville de Démoville', 'in_review', 5000]],
            [[3, '18:00', 2, 'Entraînement ouvert — école multisports', 'Démoville — gymnase des Tilleuls'],
             [12, '09:30', 7, 'Tournoi inter-quartiers — phase de poules', 'Démoville — stade municipal']],
            [['asso', -6, '10:12', 'Bonjour, le gymnase des Tilleuls est-il disponible le samedi du tournoi inter-quartiers ?'],
             ['agent', -6, '15:40', 'Bonjour, oui : le créneau de 9 h à 17 h vous est réservé. La convention de mise à disposition part cette semaine.'],
             ['asso', -5, '09:05', 'Parfait, merci. Nous attendons environ 120 participants.']]],
        'df-suivie-jardins' => ['Les Jardins partagés de Démoville', 'Association Les Jardins partagés de Démoville', 'Association loi 1901', 38, -3,
            ['Rose', 'Fournier'], -300,
            [['Compost de quartier', 'Démoville — jardin des Acacias', 'active', 2400, 26, 70, -150, 60],
             ['Ateliers jardinage des écoles', 'Démoville — écoles élémentaires', 'active', 3100, 85, 40, -60, 150]],
            [['Appel à projets « Nature en ville »', 'Région Île-de-Démo', 'submitted', 4200]],
            [[5, '14:00', 2, 'Atelier semis — classes de CE2', 'Démoville — jardin des Acacias'],
             [19, '10:00', 3, 'Portes ouvertes du jardin', 'Démoville — jardin des Acacias']],
            [['agent', -9, '11:20', 'Bonjour, pensez à déposer le bilan des ateliers scolaires avant la fin du mois.'],
             ['asso', -8, '08:45', 'Bonjour, c’est noté : le bilan et les photos seront déposés vendredi.']]],
        'df-suivie-musique' => ['École de musique associative de Démoville', 'École de musique associative de Démoville', 'Association loi 1901', 52, -2,
            ['Louise', 'Mathieu'], -520,
            [['Orchestre des jeunes', 'Démoville — salle Berlioz', 'active', 7800, 34, 65, -200, 90],
             ['Scène ouverte de printemps', 'Démoville — parc de la mairie', 'warning', 4500, 200, 20, -15, 110]],
            [['Aide aux pratiques musicales amateurs', 'Département (démo)', 'submitted', 6000]],
            [[8, '19:00', 2, 'Répétition générale — orchestre des jeunes', 'Démoville — salle Berlioz'],
             [26, '20:00', 2, 'Concert des élèves', 'Démoville — salle Berlioz']],
            [['asso', -3, '17:30', 'Bonsoir, pourrions-nous disposer de la salle Berlioz pour le concert des élèves ?'],
             ['agent', -2, '09:15', 'Bonjour, c’est validé. Je vous envoie le planning des salles dans la journée.']]],
        'df-suivie-entraide' => ['Entraide alimentaire de Démoville', 'Association Entraide alimentaire de Démoville', 'Association loi 1901', 23, -47,
            ['Michel', 'Colin'], -150,
            [['Collecte d’hiver', 'Démoville — maison des associations', 'active', 1900, 60, 45, -40, 50]],
            [],
            [[15, '09:00', 4, 'Collecte d’hiver — tri des dons', 'Démoville — maison des associations']],
            [['agent', -12, '10:00', 'Bonjour, la maison des associations sera fermée la semaine prochaine pour travaux : la collecte peut se tenir salle Jean-Moulin.']]],
    ];
}

/** Messages du canal de suivi entre la collectivité et DEMO F : [auteur, jour, heure, texte]. */
function dfc_fil_demo_f(): array
{
    return [
        ['asso',  -7, '09:20', 'Bonjour, nous avons déposé notre demande de subvention de fonctionnement. Souhaitez-vous d’autres pièces ?'],
        ['agent', -7, '14:05', 'Bonjour, le dossier est complet. Il passe en commission le mois prochain, je vous tiens informée.'],
        ['asso',  -4, '11:40', 'Merci. Le forum des associations est bien maintenu en septembre ?'],
        ['agent', -4, '16:10', 'Oui : un stand vous est réservé. Les inscriptions des bénévoles se font auprès du service Vie associative.'],
        ['asso',  -1, '10:30', 'Parfait, nous serons six. Bonne journée !'],
    ];
}

/** id de la collectivité de démo (0 si absente). Refuse de continuer s'il y en a plusieurs. */
function dfc_collectivite_id(): int
{
    $q = DF::$pdo->prepare("SELECT id FROM parent_orgs WHERE notes = ? ORDER BY id LIMIT 2");
    $q->execute([DFC_MARQUE]);
    $ids = $q->fetchAll(PDO::FETCH_COLUMN);
    if (count($ids) > 1) throw new RuntimeException('Plusieurs collectivités portent la marque de la démo : arrêt par prudence.');
    return $ids ? (int)$ids[0] : 0;
}

/**
 * ids des associations fictives suivies : slug => id. Une organisation qui porte un de ces
 * slugs sans la marque de la démo n'est pas à nous : on s'arrête sans rien toucher.
 */
function dfc_associations_ids(): array
{
    $ids = [];
    $q = DF::$pdo->prepare("SELECT id, internal_notes FROM organizations WHERE BINARY slug = ? ORDER BY id LIMIT 2");
    foreach (array_keys(dfc_associations()) as $slug) {
        $q->execute([$slug]);
        $l = $q->fetchAll(PDO::FETCH_ASSOC);
        if (!$l) continue;
        if (count($l) > 1 || (string)$l[0]['internal_notes'] !== DFC_MARQUE_ASSO) {
            throw new RuntimeException("L'organisation « $slug » existe sans la marque de la démo : arrêt par prudence.");
        }
        $ids[$slug] = (int)$l[0]['id'];
    }
    return $ids;
}

/** DELETE … WHERE col IN (ids), table et colonne vérifiées. Renvoie le nombre de lignes. */
function dfc_effacer(string $table, string $col, array $ids): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
    if (!$ids || !df_a_colonne($table, $col)) return 0;
    $s = df_sql("DELETE FROM `$table` WHERE `$col` IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
    return $s ? $s->rowCount() : 0;
}

/** ids d'une colonne, table vérifiée. */
function dfc_ids(string $table, string $sql, array $p): array
{
    if (!df_a_table($table)) return [];
    $s = df_sql($sql, $p);
    return $s ? array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN)) : [];
}

/**
 * Efface ce que ce module a créé la veille (et ce que des visiteurs y ont ajouté) :
 * données des associations fictives, canaux de suivi de la collectivité, agents ajoutés.
 */
function dfc_purger(int $collectivite, array $assos): int
{
    $n = 0;
    $in = fn(array $a) => implode(',', array_fill(0, count($a), '?'));

    // Canaux de suivi de la collectivité (DEMO F comprise si la purge principale ne les a pas vus)
    $canaux = $collectivite > 0 && df_a_colonne('channels', 'is_mairie_channel') && df_a_colonne('channels', 'parent_org_id')
        ? dfc_ids('channels', "SELECT id FROM channels WHERE parent_org_id = ? AND is_mairie_channel = 1", [$collectivite]) : [];
    $orgs = array_values($assos);
    if ($orgs) {
        $canaux = array_merge($canaux, dfc_ids('channels', "SELECT id FROM channels WHERE org_id IN (" . $in($orgs) . ")", $orgs));
        $projets = dfc_ids('projects', "SELECT p.id FROM projects p JOIN folders f ON f.id = p.folder_id WHERE f.org_id IN (" . $in($orgs) . ")", $orgs);
        $events  = dfc_ids('events', "SELECT id FROM events WHERE org_id IN (" . $in($orgs) . ")", $orgs);
        $grants  = dfc_ids('grants', "SELECT id FROM grants WHERE org_id IN (" . $in($orgs) . ")", $orgs);
        $users   = dfc_ids('users', "SELECT id FROM users WHERE org_id IN (" . $in($orgs) . ")", $orgs);
        foreach ([['project_steps', 'project_id', $projets], ['project_members', 'project_id', $projets],
                  ['project_updates', 'project_id', $projets], ['project_messages', 'project_id', $projets],
                  ['project_activity_log', 'project_id', $projets], ['projects', 'id', $projets],
                  ['folders', 'org_id', $orgs],
                  ['event_participants', 'event_id', $events], ['events', 'org_id', $orgs],
                  ['grant_steps', 'grant_id', $grants], ['grant_activity_log', 'grant_id', $grants], ['grants', 'org_id', $orgs],
                  ['asso_subscriptions', 'org_id', $orgs], ['today_suggestions', 'org_id', $orgs],
                  ['coach_reports', 'org_id', $orgs], ['org_feature_usage', 'org_id', $orgs],
                  ['user_notifications', 'user_id', $users], ['users', 'id', $users]] as [$t, $c, $ids]) {
            $n += dfc_effacer($t, $c, $ids);
        }
    }
    foreach (['channel_ai_reports', 'channel_reads', 'channel_messages', 'channel_members'] as $t) $n += dfc_effacer($t, 'channel_id', $canaux);
    $n += dfc_effacer('channels', 'id', $canaux);

    // Agents ajoutés à la collectivité de démo pendant la journée : seul le compte de démo reste
    if ($collectivite > 0 && df_a_colonne('users', 'parent_org_id')) {
        $autres = dfc_ids('users', "SELECT id FROM users WHERE parent_org_id = ? AND LOWER(email) <> ?",
                          [$collectivite, DFC_LOCAL . '@' . DF_DOMAINE]);
        foreach (['user_notifications', 'user_password_tokens', 'asso_push_tokens', 'channel_members'] as $t) $n += dfc_effacer($t, 'user_id', $autres);
        $n += dfc_effacer('users', 'id', $autres);
    }
    // E-mailings et tickets de la collectivité de démo
    foreach (['mairie_campaign_recipients' => "SELECT r.id FROM mairie_campaign_recipients r JOIN mairie_campaigns c ON c.id = r.campaign_id WHERE c.parent_org_id = ?",
              'mairie_campaigns' => "SELECT id FROM mairie_campaigns WHERE parent_org_id = ?"] as $t => $sql) {
        if ($collectivite > 0 && df_a_table($t) && df_a_table('mairie_campaigns') && df_a_colonne('mairie_campaigns', 'parent_org_id')) {
            $n += dfc_effacer($t, 'id', dfc_ids($t, $sql, [$collectivite]));
        }
    }
    return $n;
}

function df_seed_collectivite(): void
{
    $pdo = DF::$pdo;
    if (!df_a_table('parent_orgs') || !df_a_colonne('users', 'parent_org_id') || !df_a_colonne('organizations', 'parent_org_id')) {
        DF::$rapport['notes'][] = 'Espace collectivité absent de ce serveur (table parent_orgs) : le compte '
            . DFC_LOCAL . '@' . DF_DOMAINE . ' n\'a pas été créé.';
        return;
    }
    [$prenom, $nom, $fonction] = dfc_agent();
    $email = DFC_LOCAL . '@' . DF_DOMAINE;

    $collectivite = dfc_collectivite_id();
    $assos = dfc_associations_ids();
    dfc_purger($collectivite, $assos);

    // ---------------- La collectivité ----------------
    $champs = [
        'name' => 'Ville de Démoville', 'type' => 'mairie', 'siret' => null,
        'contact_first_name' => $prenom, 'contact_last_name' => $nom,
        'contact_email' => 'vie-associative@' . DF_DOMAINE, 'contact_phone' => df_tel(4821, false),
        'address_street' => '1 place de l’Hôtel-de-Ville', 'address_zip' => '91300', 'address_city' => 'Démoville',
        'address_complement' => null, 'department' => null, 'region' => 'Île-de-Démo', 'logo_path' => null,
        'requested_quota' => 10, 'validated_quota' => 10, 'status' => 'active',
        'validated_at' => df_jh(-600, '10:00'), 'notes' => DFC_MARQUE, 'updated_at' => df_jh(-2, '09:00'),
    ];
    if ($collectivite > 0) {
        df_maj('parent_orgs', $champs, 'id = ?', [$collectivite]);
    } else {
        $collectivite = (int)df_ins('parent_orgs', $champs + ['created_at' => df_jh(-600, '10:00')]);
        if ($collectivite <= 0) throw new RuntimeException('Création de la collectivité de démonstration impossible.');
    }

    // ---------------- L'agent (compte de connexion) ----------------
    // Rôle « agent » et non « admin » de la collectivité : il consulte et écrit aux associations,
    // mais ne peut ni renommer la collectivité ni inviter ou retirer des agents (compte partagé).
    $ligne = df_user_ligne($prenom, $nom, $email, 'admin', 'external', [
        'org_id' => null, 'parent_org_id' => $collectivite, 'parent_org_role' => 'agent',
        'password_hash' => password_hash(DF_MOT_DE_PASSE, PASSWORD_BCRYPT),
        'city' => 'Démoville', 'adhesion_date' => null, 'adhesion_valid_until' => null,
        'organization_name' => 'Ville de Démoville', 'notes_admin' => $fonction,
        'created_at' => df_jh(-600, '10:30'), 'last_login_at' => df_jh(-1, '17:10'),
        'deleted_by_user_id' => null, 'contract_start_date' => null, 'contract_end_date' => null,
    ]);
    foreach (array_keys($ligne) as $k) if (strpos($k, 'can_') === 0) $ligne[$k] = 0;
    $q = $pdo->prepare("SELECT id, org_id, parent_org_id FROM users WHERE email = ? LIMIT 1");
    $q->execute([$email]);
    $deja = $q->fetch(PDO::FETCH_ASSOC);
    if ($deja && ((int)$deja['org_id'] > 0 || (!empty($deja['parent_org_id']) && (int)$deja['parent_org_id'] !== $collectivite))) {
        throw new RuntimeException("$email existe déjà avec un autre rattachement : arrêt par prudence.");
    }
    if ($deja) {
        // Remis à neuf sur place : son id ne change pas, les sessions ouvertes restent valides
        $agent = (int)$deja['id'];
        df_maj('users', $ligne, 'id = ?', [$agent]);
        DF::$rapport['inseres']['users'] = (DF::$rapport['inseres']['users'] ?? 0) + 1;
    } else {
        $agent = (int)df_ins('users', $ligne);
    }
    if ($agent <= 0) throw new RuntimeException("Création du compte $email impossible.");
    DF::$u['collectivite'] = $agent;
    df_maj('parent_orgs', ['created_by' => $agent, 'validated_by' => $agent], 'id = ?', [$collectivite]);

    // ---------------- Les associations fictives suivies ----------------
    $plan = function_exists('df_plan_complet') ? df_plan_complet() : null;
    $hash = password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT);   // figurants : jamais de connexion
    $prenoms = df_prenoms();
    $noms = df_noms();
    $suivies = [];   // id => [nom, président (id), fil]
    $rang = 0;
    foreach (dfc_associations() as $slug => [$nomAsso, $raison, $forme, $nb, $connexion, $pres, $lie, $projets, $subventions, $events, $fil]) {
        $rang++;
        $court = substr($slug, strlen('df-suivie-'));
        $org = [
            'name' => $nomAsso, 'legal_name' => $raison, 'slug' => $slug, 'subdomain_slug' => $slug,
            'status' => 'active', 'validation_status' => 'validated', 'plan' => df_plan_libelle(), 'monthly_price_cents' => 0,
            'validated_at' => df_jh($lie - 30, '09:00'), 'rejection_reason' => null, 'suspended_reason' => null,
            'trial_ends_at' => null, 'notified_trial_j7' => 1, 'notified_trial_j3' => 1, 'notified_trial_j0' => 1,
            'current_period_start' => df_mois(0, 1), 'current_period_end' => '2099-12-31',
            'legal_form' => $forme, 'siren' => null, 'siret' => null, 'rna_number' => null, 'vat_subject' => 0, 'vat_number' => null,
            'billing_address_street' => null, 'billing_address_complement' => null, 'billing_address_zip' => '91300',
            'billing_address_city' => 'Démoville', 'billing_address_country' => 'FR',
            'billing_email' => 'contact.' . $court . '@' . DF_DOMAINE, 'billing_phone' => df_tel(5100 + $rang * 53, false),
            'president_first_name' => $pres[0], 'president_last_name' => $pres[1], 'president_role' => 'Président·e',
            'hide_assokit_branding' => 0, 'deleted_at' => null, 'deletion_reason' => null, 'deleted_by_user_id' => null,
            'stripe_customer_id' => null, 'logo_path' => null,
            'internal_notes' => DFC_MARQUE_ASSO, 'notes_superadmin' => 'Démo — association fictive, reset nocturne automatique.',
            'parent_org_id' => $collectivite, 'parent_org_linked_at' => df_jh($lie, '10:00'),
        ];
        if (isset($assos[$slug])) {
            $oid = $assos[$slug];
            df_maj('organizations', $org, 'id = ?', [$oid]);
        } else {
            $oid = (int)df_ins('organizations', $org + ['created_at' => df_jh($lie - 30, '09:00')]);
            if ($oid <= 0) { df_erreur("association fictive $slug : création impossible"); continue; }
        }
        if ($plan) {
            df_ins('asso_subscriptions', [
                'org_id' => $oid, 'plan_id' => (int)$plan['id'], 'status' => 'active', 'payment_mode' => 'stripe',
                'stripe_subscription_id' => null, 'started_at' => df_jh($lie - 30, '09:00'),
                'current_period_end' => date('Y-m-t 23:59:59', DF::$t0), 'grace_period_end' => null,
                'cancel_at_period_end' => 0, 'cancelled_at' => null,
                'notes' => 'Démo DEMO F — association fictive suivie, abonnement fictif reconstruit chaque nuit.',
                'created_at' => df_jh($lie - 30, '09:00'), 'updated_at' => df_jh(-30, '09:00'),
            ]);
        }

        // Présidence (rôle « coordinator » : aucun compte « admin », voir l'en-tête) puis adhérents
        $vus = [$pres[0] . $pres[1] => true];
        $president = (int)df_ins('users', df_user_ligne($pres[0], $pres[1], df_email($pres[0], $pres[1], '.' . $court), 'coordinator', 'volunteer', [
            'org_id' => $oid, 'password_hash' => $hash, 'city' => 'Démoville', 'notes_admin' => 'Président·e',
            'adhesion_date' => df_j($lie - 30), 'adhesion_valid_until' => df_fin_adhesion(),
            'created_at' => df_jh($lie - 30, '09:30'), 'last_login_at' => df_jh($connexion, '18:05'),
        ]));
        for ($i = 1; $i < $nb; $i++) {
            do { $p = df_choix($prenoms); $n = df_choix($noms); } while (isset($vus[$p . $n]));
            $vus[$p . $n] = true;
            $debut = -df_entre(30, 700);
            df_ins('users', df_user_ligne($p, $n, df_email($p, $n, '.' . $court), 'member', 'volunteer', [
                'org_id' => $oid, 'password_hash' => $hash, 'city' => 'Démoville',
                'adhesion_date' => df_j($debut), 'adhesion_valid_until' => df_fin_adhesion(),
                'created_at' => df_jh($debut, '10:00'), 'last_login_at' => null,
            ]));
        }
        df_maj('organizations', ['created_by_user_id' => $president ?: null], 'id = ?', [$oid]);

        // Un dossier, ses projets
        $fid = df_ins('folders', [
            'org_id' => $oid, 'name' => 'Actions ' . df_annee(), 'color_theme' => 'emerald', 'icon' => 'users', 'description' => null,
            'created_by' => $president ?: null, 'created_at' => df_jh($lie, '11:00'), 'archived_at' => null,
            'archived_by_user_id' => null, 'archived_with_active_projects' => 0,
        ]);
        foreach ($fid ? $projets : [] as [$np, $lieu, $statut, $budget, $benef, $progres, $debut, $fin]) {
            df_ins('projects', [
                'folder_id' => $fid, 'name' => $np, 'location' => $lieu, 'description' => 'Action portée par ' . $nomAsso . '.',
                'objective' => null, 'referent_id' => $president ?: null, 'budget_planned' => $budget, 'budget_used' => 0,
                'progress_percent' => $progres, 'participants_count' => $benef,
                'participants_female' => (int)round($benef * 0.52), 'participants_male' => $benef - (int)round($benef * 0.52),
                'status' => $statut, 'start_date' => df_j($debut), 'end_date' => df_j($fin),
                'created_at' => df_jh($debut - 10, '11:30'), 'updated_at' => df_jh(-df_entre(1, 6), '17:00'),
                'archived_at' => null, 'archived_by_user_id' => null, 'archived_via_folder' => 0,
            ]);
        }
        foreach ($subventions as $k => [$ns, $financeur, $statut, $demande]) {
            df_ins('grants', [
                'org_id' => $oid, 'project_id' => null, 'name' => $ns, 'funder' => $financeur,
                'funder_type' => strpos($financeur, 'Ville') === 0 ? 'commune' : (strpos($financeur, 'Région') === 0 ? 'region' : 'departement'),
                'description' => 'Dossier porté par ' . $nomAsso . '.', 'amount_requested' => $demande, 'amount_granted' => null,
                'currency' => 'EUR', 'status' => $statut, 'deadline_apply' => df_j(-20), 'submitted_at' => df_j(-25 - $k),
                'decision_at' => null, 'deadline_report' => null, 'reported_at' => null,
                'contact_email' => 'instruction.' . $court . '@example.org',
                'created_by' => $president ?: null, 'created_at' => df_jh(-40, '10:00'), 'archived_at' => null,
            ]);
        }
        foreach ($events as [$j, $h, $duree, $titre, $lieu]) {
            $debutEv = df_jh($j, $h);
            df_ins('events', [
                'org_id' => $oid, 'project_id' => null, 'created_by' => $president ?: null, 'title' => $titre, 'description' => null,
                'rsvp_token' => null, 'rsvp_enabled' => 0, 'location' => $lieu, 'event_type' => 'workshop', 'color_theme' => 'green',
                'starts_at' => $debutEv, 'ends_at' => date('Y-m-d H:i:s', strtotime($debutEv) + 3600 * $duree), 'is_all_day' => 0,
                'visibility' => 'organization', 'sync_origin' => 'assokit', 'google_calendar_id' => null, 'google_event_id' => null,
                'synced_at' => null, 'created_at' => df_jh(-10, '09:00'), 'updated_at' => df_jh(-10, '09:00'), 'deleted_at' => null,
            ]);
        }
        $suivies[$oid] = [$nomAsso, $president, $fil, [], $lie];
    }

    // ---------------- DEMO F, suivie elle aussi ----------------
    df_maj('organizations', ['parent_org_id' => $collectivite, 'parent_org_linked_at' => df_jh(-380, '10:00')], 'id = ?', [DF::$org]);
    $suivies[DF::$org] = ['DEMO F', DF::$u['admin'] ?? 0, dfc_fil_demo_f(), [DF::$u['admin'] ?? 0], -380];

    // ---------------- Canaux de suivi (un par association) ----------------
    // Mêmes valeurs que ensure_mairie_channel_for_org() (includes-mairie-channels.php)
    if (df_a_colonne('channels', 'is_mairie_channel') && df_a_colonne('channels', 'parent_org_id')) {
        foreach ($suivies as $oid => [$nomAsso, $porteParole, $fil, $membres, $lie]) {
            $pos = (int)df_val("SELECT COALESCE(MAX(position), 0) + 1 FROM channels WHERE org_id = ?", [$oid]);
            $cid = df_ins('channels', [
                'org_id' => $oid, 'parent_org_id' => $collectivite, 'created_by' => $agent,
                'name' => 'Suivi · Ville de Démoville', 'slug' => 'mairie-' . $collectivite,
                'description' => 'Conversation entre ' . $nomAsso . ' et Ville de Démoville.',
                'icon' => '🏛️', 'color_theme' => 'amber', 'type' => 'private', 'is_mairie_channel' => 1,
                'position' => $pos, 'is_archived' => 0, 'created_at' => df_jh($lie, '10:00'), 'updated_at' => df_jh($lie, '10:00'),
            ]);
            if (!$cid) continue;
            df_ins('channel_members', ['channel_id' => $cid, 'user_id' => $agent, 'role' => 'moderator', 'joined_at' => df_jh($lie, '10:00')]);
            foreach (array_filter($membres) as $m) {
                df_ins('channel_members', ['channel_id' => $cid, 'user_id' => $m, 'role' => 'member', 'joined_at' => df_jh($lie, '10:00')]);
            }
            $dernier = null;
            foreach ($fil as [$auteur, $j, $h, $texte]) {
                $qui = $auteur === 'agent' ? $agent : $porteParole;
                if (!$qui) continue;
                $quand = df_passe($j, $h);
                $mid = df_ins('channel_messages', [
                    'channel_id' => $cid, 'user_id' => $qui, 'content' => $texte, 'is_edited' => 0, 'is_pinned' => 0,
                    'reply_to_message_id' => null, 'created_at' => $quand, 'updated_at' => $quand, 'deleted_at' => null,
                ]);
                if ($mid) $dernier = [$mid, $quand];
            }
            if ($dernier) {
                df_maj('channels', ['updated_at' => $dernier[1]], 'id = ?', [$cid]);
                // Tout est lu : les compteurs « non lus » des comptes de DEMO F ne changent pas
                foreach (array_merge([$agent], array_filter($membres)) as $m) {
                    df_ins('channel_reads', ['channel_id' => $cid, 'user_id' => $m, 'last_read_message_id' => $dernier[0],
                                             'last_read_at' => date('Y-m-d H:i:s', min(time() - 60, strtotime($dernier[1]) + 600))]);
                }
            }
        }
    }

    // ---------------- Contrôle : le compte doit s'ouvrir ----------------
    $p = dfc_controle();
    if ($p) throw new RuntimeException('compte collectivité : ' . implode(' ; ', $p));
}

/**
 * Contrôle en lecture seule du compte de démonstration de la collectivité.
 * Renvoie la liste des problèmes (vide = le compte s'ouvre et son espace n'est pas vide).
 * Appelé à la fin du module et par demo-formation/verifier-collectivite.php.
 */
function dfc_controle(): array
{
    $pdo = DF::$pdo;
    $email = DFC_LOCAL . '@' . DF_DOMAINE;
    if (!df_a_table('parent_orgs')) return ["table parent_orgs absente : pas d'espace collectivité sur ce serveur"];
    $q = $pdo->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
    $q->execute([$email]);
    $u = $q->fetch(PDO::FETCH_ASSOC);
    if (!$u) return ["$email n'existe pas"];
    $p = [];
    if (!password_verify(DF_MOT_DE_PASSE, (string)$u['password_hash'])) $p[] = 'mot de passe différent';
    if (empty($u['is_active']))             $p[] = 'désactivé';
    if (!empty($u['deleted_at']))           $p[] = 'supprimé';
    if (!empty($u['totp_enabled']))         $p[] = '2FA active';
    if (!empty($u['must_change_password'])) $p[] = 'changement de mot de passe imposé';
    if ((int)($u['org_id'] ?? 0) > 0)       $p[] = 'rattaché à une association';
    if (array_key_exists('email_verified_at', $u) && empty($u['email_verified_at'])) $p[] = 'e-mail non vérifié';
    if (array_key_exists('cgu_accepted_at', $u) && empty($u['cgu_accepted_at']))     $p[] = 'conditions générales non acceptées';
    if (!empty($u['is_founder']) || !empty($u['is_super_admin']) || !empty($u['is_platform_admin'])) $p[] = 'droits de plateforme';
    $q = $pdo->prepare("SELECT * FROM parent_orgs WHERE id = ? LIMIT 1");
    $q->execute([(int)($u['parent_org_id'] ?? 0)]);
    $c = $q->fetch(PDO::FETCH_ASSOC);
    if (!$c) return array_merge($p, ['aucune collectivité de rattachement']);
    if ((string)$c['notes'] !== DFC_MARQUE)  $p[] = 'rattaché à une collectivité qui n\'est pas celle de la démo';
    if ((string)$c['status'] !== 'active')   $p[] = "collectivité au statut {$c['status']} (espace fermé)";
    if (($u['parent_org_role'] ?? '') !== 'agent') $p[] = 'rôle ' . ($u['parent_org_role'] ?? 'vide') . ' au lieu de agent';
    $n = (int)df_val("SELECT COUNT(*) FROM organizations WHERE parent_org_id = ? AND deleted_at IS NULL", [(int)$c['id']]);
    if ($n < 2) $p[] = "$n association suivie : l'espace sera vide";
    $s = $pdo->prepare("SELECT parent_org_id FROM organizations WHERE slug = ?");
    $s->execute([DF_SLUG]);
    if ((int)$s->fetchColumn() !== (int)$c['id']) $p[] = 'DEMO F n\'est pas suivie par la collectivité de démonstration';
    return $p;
}
