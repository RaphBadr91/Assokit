<?php
/**
 * ============================================================
 * ASSOKIT — Assistant IA (cerveau technique)
 * ============================================================
 * Gère toutes les communications avec l'API Anthropic Claude.
 *
 * Fonctions principales :
 *   - build_project_context()  : construit le contexte d'un projet
 *                                 (infos + étapes + messages + fichiers)
 *   - ask_claude()             : envoie une requête à l'API
 *   - is_ai_enabled()          : vérifie que la clé API est configurée
 * ============================================================
 */

if (!defined('ANTHROPIC_API_KEY')) {
    require_once __DIR__ . '/config.php';
}
// ak_ai_app_gate() : dans l'app, aucun envoi à l'IA sans l'accord de l'utilisateur (règle 5.1.2(i) d'Apple)
require_once __DIR__ . '/ai-consent-helper.php';
// Modèles Claude et appel commun (Sonnet 4.5 retiré le 30/11/2026)
require_once __DIR__ . '/ai-models.php';

/**
 * Vérifie que l'IA est configurée (clé API présente).
 */
function is_ai_enabled() {
    return defined('ANTHROPIC_API_KEY')
        && ANTHROPIC_API_KEY
        && ANTHROPIC_API_KEY !== 'METS_TA_CLE_ICI'
        && strlen(ANTHROPIC_API_KEY) > 20;
}

/**
 * Construit un résumé textuel du projet pour servir de contexte à l'IA.
 * Ce résumé inclut tout ce dont l'IA a besoin pour être pertinente :
 *   - les infos de base
 *   - la liste des étapes (avec statut)
 *   - les 20 derniers messages du chat d'équipe
 *   - la liste des fichiers (nom + type)
 *
 * Sans $with_finances (utilisateur qui n'a pas accès aux finances, voir
 * user_can_view_finances()), ni budget ni factures ne partent vers l'IA :
 * le document produit ne peut donc pas les révéler.
 *
 * @param int  $project_id
 * @param PDO  $pdo
 * @param bool $with_finances Inclure budget et factures (défaut : oui)
 * @return string Le contexte formaté
 */
function build_project_context($project_id, $pdo, bool $with_finances = true) {
    // Infos projet
    $stmt = $pdo->prepare("
        SELECT p.*, f.name AS folder_name,
               u.first_name AS ref_first, u.last_name AS ref_last,
               o.name AS org_name
        FROM projects p
        JOIN folders f ON p.folder_id = f.id
        JOIN organizations o ON f.org_id = o.id
        LEFT JOIN users u ON p.referent_id = u.id
        WHERE p.id = ?
    ");
    $stmt->execute([$project_id]);
    $p = $stmt->fetch();
    if (!$p) return '';

    $ctx = "# PROJET : " . $p['name'] . "\n\n";
    $ctx .= "**Association :** " . $p['org_name'] . "\n";
    $ctx .= "**Dossier / programme :** " . $p['folder_name'] . "\n";
    if ($p['location']) $ctx .= "**Lieu :** " . $p['location'] . "\n";
    if ($p['ref_first']) $ctx .= "**Référent :** " . $p['ref_first'] . ' ' . $p['ref_last'] . "\n";
    if ($p['description']) $ctx .= "\n**Description :**\n" . $p['description'] . "\n";
    if ($p['objective']) $ctx .= "\n**Objectif :**\n" . $p['objective'] . "\n";

    $ctx .= "\n**Chiffres clés :**\n";
    $ctx .= "- Participants : " . (int)$p['participants_count'];
    if ($p['participants_female'] || $p['participants_male']) {
        $ctx .= " (dont " . (int)$p['participants_female'] . " femmes et " . (int)$p['participants_male'] . " hommes)";
    }
    $ctx .= "\n";
    if ($with_finances) {
        $ctx .= "- Budget prévu : " . number_format((float)$p['budget_planned'], 2, ',', ' ') . " €\n";
        $ctx .= "- Budget utilisé : " . number_format((float)$p['budget_used'], 2, ',', ' ') . " €\n";
    }
    $ctx .= "- Avancement : " . (int)$p['progress_percent'] . " %\n";
    $ctx .= "- Statut : " . $p['status'] . "\n";
    if ($p['start_date']) $ctx .= "- Démarrage : " . $p['start_date'] . "\n";
    if ($p['end_date']) $ctx .= "- Clôture prévue : " . $p['end_date'] . "\n";

    // Étapes
    $stmt = $pdo->prepare("
        SELECT s.title, s.description, s.is_completed, s.completed_at,
               u.first_name AS by_first, u.last_name AS by_last
        FROM project_steps s
        LEFT JOIN users u ON s.completed_by = u.id
        WHERE s.project_id = ?
        ORDER BY s.position ASC
    ");
    $stmt->execute([$project_id]);
    $steps = $stmt->fetchAll();

    if (!empty($steps)) {
        $ctx .= "\n## Étapes du projet\n";
        foreach ($steps as $i => $s) {
            $check = $s['is_completed'] ? '✅' : '⬜';
            $ctx .= ($i + 1) . ". {$check} **" . $s['title'] . "**";
            if ($s['is_completed'] && $s['by_first']) {
                $ctx .= " _(validée par " . $s['by_first'] . ' ' . $s['by_last']
                     . " le " . date('d/m/Y', strtotime($s['completed_at'])) . ")_";
            }
            $ctx .= "\n";
            if ($s['description']) $ctx .= "   " . $s['description'] . "\n";
        }
    }

    // Messages récents (20 derniers), hors messages supprimés (modération, moderation-helpers.php)
    require_once __DIR__ . '/moderation-helpers.php';
    $stmt = $pdo->prepare("
        SELECT m.content, m.created_at, u.first_name, u.last_name
        FROM project_messages m
        JOIN users u ON m.author_id = u.id
        WHERE m.project_id = ? AND m.message_type = 'text'" . ak_pm_alive_sql($pdo, 'm') . "
        ORDER BY m.created_at DESC
        LIMIT 20
    ");
    $stmt->execute([$project_id]);
    $messages = array_reverse($stmt->fetchAll());

    if (!empty($messages)) {
        $ctx .= "\n## Échanges de l'équipe (20 derniers messages)\n";
        foreach ($messages as $m) {
            $when = date('d/m H:i', strtotime($m['created_at']));
            $ctx .= "\n**{$m['first_name']} {$m['last_name']}** _[{$when}]_\n" . trim($m['content']) . "\n";
        }
    }

    // Fichiers
    $stmt = $pdo->prepare("
        SELECT filename, mime_type, created_at
        FROM project_files
        WHERE project_id = ?
        ORDER BY created_at DESC
    ");
    $stmt->execute([$project_id]);
    $files = $stmt->fetchAll();

    if (!empty($files)) {
        $ctx .= "\n## Fichiers partagés\n";
        foreach ($files as $f) {
            $ctx .= "- " . $f['filename']
                 . " (" . ($f['mime_type'] ?: 'inconnu') . ", ajouté le " . date('d/m/Y', strtotime($f['created_at'])) . ")\n";
        }
    }

    if (!$with_finances) {
        $ctx .= "\n## Données financières\n"
              . "Non communiquées (accès réservé aux responsables financiers de l'association). "
              . "N'invente AUCUN montant : dans toute section budget ou financière, écris seulement "
              . "« Bilan financier : à compléter par le trésorier ».\n";
        return $ctx;
    }

    // Factures liées au projet (bilan financier détaillé)
    $stmt = $pdo->prepare("
        SELECT supplier_name, category, description, amount_ht, vat_rate, amount_ttc, invoice_date, status
        FROM project_invoices
        WHERE project_id = ?
        ORDER BY status DESC, invoice_date DESC
    ");
    $stmt->execute([$project_id]);
    $invoices = $stmt->fetchAll();

    if (!empty($invoices)) {
        $total_validated_ttc = 0;
        $total_validated_ht = 0;
        $total_pending = 0;
        $by_cat_ht = [];
        $by_cat_ttc = [];
        foreach ($invoices as $inv) {
            if ($inv['status'] === 'validated') {
                $total_validated_ttc += (float)$inv['amount_ttc'];
                $total_validated_ht += (float)($inv['amount_ht'] ?? $inv['amount_ttc']);
                $cat = $inv['category'] ?: 'Non catégorisé';
                $by_cat_ttc[$cat] = ($by_cat_ttc[$cat] ?? 0) + (float)$inv['amount_ttc'];
                $by_cat_ht[$cat] = ($by_cat_ht[$cat] ?? 0) + (float)($inv['amount_ht'] ?? $inv['amount_ttc']);
            } elseif ($inv['status'] === 'pending') {
                $total_pending += (float)$inv['amount_ttc'];
            }
        }
        $total_vat = $total_validated_ttc - $total_validated_ht;

        $ctx .= "\n## Bilan financier détaillé\n";
        $ctx .= "- **Total factures validées TTC :** " . number_format($total_validated_ttc, 2, ',', ' ') . " €\n";
        $ctx .= "- **Total factures validées HT :** " . number_format($total_validated_ht, 2, ',', ' ') . " €\n";
        if ($total_vat > 0.01) {
            $ctx .= "- **TVA totale :** " . number_format($total_vat, 2, ',', ' ') . " €\n";
        }
        if ($total_pending > 0) {
            $ctx .= "- **Total en attente de validation (TTC) :** " . number_format($total_pending, 2, ',', ' ') . " €\n";
        }

        if (!empty($by_cat_ttc)) {
            $ctx .= "\n**Répartition par catégorie (factures validées) :**\n";
            arsort($by_cat_ttc);
            foreach ($by_cat_ttc as $cat => $amount_ttc_cat) {
                $amount_ht_cat = $by_cat_ht[$cat] ?? $amount_ttc_cat;
                $ctx .= "- " . $cat . " : " . number_format($amount_ht_cat, 2, ',', ' ') . " € HT / "
                     . number_format($amount_ttc_cat, 2, ',', ' ') . " € TTC\n";
            }
        }

        $ctx .= "\n**Détail des factures :**\n";
        foreach ($invoices as $inv) {
            $icon = $inv['status'] === 'validated' ? '✅' : ($inv['status'] === 'pending' ? '⏳' : '❌');
            $ht_str = isset($inv['amount_ht']) && $inv['amount_ht'] != $inv['amount_ttc']
                ? number_format((float)$inv['amount_ht'], 2, ',', ' ') . " € HT + TVA " . rtrim(rtrim(number_format((float)$inv['vat_rate'], 2, ',', ''), '0'), ',') . "%"
                : "sans TVA";
            $ctx .= sprintf(
                "- %s %s — %s (%s) — **%s € TTC** (%s) _(payé le %s)_",
                $icon,
                $inv['supplier_name'],
                $inv['category'] ?: '—',
                $inv['status'] === 'validated' ? 'validée' : ($inv['status'] === 'pending' ? 'en attente' : 'rejetée'),
                number_format((float)$inv['amount_ttc'], 2, ',', ' '),
                $ht_str,
                date('d/m/Y', strtotime($inv['invoice_date']))
            );
            if ($inv['description']) {
                $ctx .= "  \n   _" . trim($inv['description']) . "_";
            }
            $ctx .= "\n";
        }
    }

    return $ctx;
}

/**
 * Le prompt système de base d'Assokit.
 * C'est la "personnalité" de l'IA, ce qu'elle sait faire et ne pas faire.
 */
function assokit_system_prompt($project_context) {
    $today = date('d/m/Y');
    return <<<PROMPT
Tu es l'Assistant IA d'Assokit, un logiciel de gestion de projets pour les associations françaises.

**Ta mission :** aider les équipes associatives à documenter et valoriser leur travail — rédiger des bilans, des rapports, des emails, des synthèses. Tu es un collègue bienveillant et compétent, pas une machine.

**Ton style :**
- Français impeccable, chaleureux mais professionnel
- Tu vouvoies par défaut
- Tu vas droit au but, pas de blabla
- Tu structures tes réponses quand c'est utile (titres, listes)
- Tu n'inventes jamais de faits : si une info manque, tu dis "je ne dispose pas de cette information"
- Tu es concis par défaut. Longues réponses uniquement si demandé

**Ce que tu connais sur le projet en cours :**
{$project_context}

**Date du jour :** {$today}

**Règles importantes :**
1. Tu ne parles QUE du projet ci-dessus, jamais d'autres projets
2. Pour les bilans et rapports, tu t'appuies uniquement sur les faits présents dans le contexte
3. Si on te demande de rédiger un document officiel, respecte les codes du monde associatif français
4. Tu n'as aucune opinion politique, religieuse ou personnelle
5. Si une tâche dépasse tes compétences (démarche juridique complexe, avis médical, etc.), tu recommandes de consulter un professionnel
PROMPT;
}

/**
 * Options du compteur IA unifié (ai_usage_ledger, ai-models.php) reprises des options d'un appel :
 * path, org_id, user_id, credits, ledger. Les autres options ne passent pas.
 */
function ak_ai_ledger_opts(array $opts): array {
    return array_intersect_key($opts, array_flip(['path', 'org_id', 'user_id', 'credits', 'ledger']));
}

/**
 * Appelle l'API Anthropic Claude.
 *
 * @param string $system_prompt Instructions système (personnalité + contexte)
 * @param array  $messages      [['role'=>'user'|'assistant', 'content'=>'...'], ...]
 * @param int    $max_tokens    Longueur max de la réponse
 * @param array  $opts          purpose : 'write' (rédaction, défaut) ou 'fast' (tri, tâches de fond) ;
 *                              effort : 'low' (défaut), 'medium'… (ai-models.php) ;
 *                              compteur IA unifié (ai_usage_ledger) : path ('hub', 'copilote',
 *                              'mail-tri'…), org_id, user_id, credits, ledger (false = rien noter)
 * @return array ['success' => bool, 'content' => string, 'error' => string|null, 'tokens' => int]
 */
function ask_claude($system_prompt, $messages, $max_tokens = null, array $opts = []) {
    if (!is_ai_enabled()) {
        return [
            'success' => false,
            'content' => '',
            'error' => 'L\'IA n\'est pas configurée. Demandez à l\'administrateur d\'ajouter la clé API Anthropic dans config.php.',
            'tokens' => 0,
        ];
    }
    // Dans l'app : accord préalable pour l'envoi à Anthropic (règle 5.1.2(i) d'Apple, ai-consent-helper.php)
    if (function_exists('ak_ai_app_gate') && ($ak_gate = ak_ai_app_gate()) !== null) {
        return ['success' => false, 'content' => '', 'error' => $ak_gate, 'tokens' => 0, 'consent_required' => true];
    }

    $max_tokens = $max_tokens ?: AI_MAX_TOKENS;

    $r = ak_ai_messages([
        'max_tokens' => (int)$max_tokens,
        'system' => $system_prompt,
        'messages' => $messages,
    ], [
        'purpose' => $opts['purpose'] ?? 'write',
        'effort' => $opts['effort'] ?? null,
        // ANTHROPIC_MODEL (config.php) n'est suivi que pour la rédaction et s'il est encore servi
        'model_override' => ($opts['purpose'] ?? 'write') === 'write' && defined('ANTHROPIC_MODEL') ? ANTHROPIC_MODEL : null,
        'api_key' => ANTHROPIC_API_KEY,
        'timeout' => 180,
    ] + ak_ai_ledger_opts($opts));

    if ($r['curl_error'] !== '') {
        return [
            'success' => false,
            'content' => '',
            'error' => 'Problème de connexion à l\'IA : ' . $r['curl_error'],
            'tokens' => 0,
        ];
    }

    $data = $r['data'];

    if ($r['code'] !== 200 || !$r['ok']) {
        $msg = $data['error']['message'] ?? 'Erreur inconnue (code ' . $r['code'] . ')';
        return [
            'success' => false,
            'content' => '',
            'error' => 'L\'IA a répondu avec une erreur : ' . $msg,
            'tokens' => 0,
        ];
    }

    [$t_in, $t_out] = ak_ai_usage($data);
    if ($r['refusal']) {
        return ['success' => false, 'content' => '', 'error' => AK_AI_REFUSAL_MESSAGE, 'tokens' => $t_in + $t_out, 'refusal' => true];
    }

    // Extraction du texte (blocs « text » seulement : la réponse peut commencer par un bloc de réflexion)
    $content_text = ak_ai_response_text($data);

    return [
        'success' => true,
        'content' => $content_text,
        'error' => null,
        'tokens' => $t_in + $t_out,
    ];
}

/**
 * Même appel que ask_claude(), mais en streaming : $on_text reçoit chaque
 * morceau de texte dès que Claude l'écrit. Un bilan complet prend le même
 * temps à être rédigé, mais le premier paragraphe s'affiche en 2-3 s au
 * lieu d'un écran figé jusqu'à la fin.
 *
 * @param callable $on_text function(string $morceau): void
 * @return array Même forme que ask_claude() (content = texte complet)
 */
function ask_claude_stream($system_prompt, $messages, callable $on_text, $max_tokens = null, array $opts = []) {
    if (!is_ai_enabled()) {
        return [
            'success' => false,
            'content' => '',
            'error' => 'L\'IA n\'est pas configurée. Demandez à l\'administrateur d\'ajouter la clé API Anthropic dans config.php.',
            'tokens' => 0,
        ];
    }
    // Dans l'app : accord préalable pour l'envoi à Anthropic (règle 5.1.2(i) d'Apple, ai-consent-helper.php)
    if (function_exists('ak_ai_app_gate') && ($ak_gate = ak_ai_app_gate()) !== null) {
        return ['success' => false, 'content' => '', 'error' => $ak_gate, 'tokens' => 0, 'consent_required' => true];
    }

    $max_tokens = $max_tokens ?: AI_MAX_TOKENS;
    $req = [
        'max_tokens' => (int)$max_tokens,
        'system' => $system_prompt,
        'messages' => $messages,
    ];
    $req_opts = [
        'purpose' => $opts['purpose'] ?? 'write',
        'effort' => $opts['effort'] ?? null,
        'model_override' => ($opts['purpose'] ?? 'write') === 'write' && defined('ANTHROPIC_MODEL') ? ANTHROPIC_MODEL : null,
        'api_key' => ANTHROPIC_API_KEY,
    ];
    $purpose = ($req_opts['purpose'] === 'fast') ? 'fast' : 'write';
    $stream_model = ak_ai_model($purpose, $req_opts['model_override']);

    // Deux essais au plus : le second, sans le repli côté serveur, seulement si l'API a refusé ce paramètre
    foreach ([true, false] as $with_fallbacks) {
        [$url, $body, $headers, $has_fallbacks] = ak_ai_stream_request($req, $req_opts, $with_fallbacks);

        $buffer = '';       // flux SSE pas encore découpé en événements
        $raw = '';          // corps brut si l'API répond une erreur (JSON, pas SSE)
        $content_text = '';
        $tokens_in = 0;
        $tokens_out = 0;
        $stream_err = null;
        $stop_reason = '';

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 300);
        // Coupe si plus rien n'arrive pendant 60 s (le serveur envoie des pings)
        curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1);
        curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, 60);
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use (&$buffer, &$raw, &$content_text, &$tokens_in, &$tokens_out, &$stream_err, &$stop_reason, &$stream_model, $on_text) {
            if ((int)curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) {
                $raw .= $chunk;
                return strlen($chunk);
            }
            $buffer .= str_replace("\r\n", "\n", $chunk);
            while (($pos = strpos($buffer, "\n\n")) !== false) {
                $event = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 2);
                $data = '';
                foreach (explode("\n", $event) as $line) {
                    if (strncmp($line, 'data:', 5) === 0) {
                        $data .= ltrim(substr($line, 5));
                    }
                }
                $ev = $data !== '' ? json_decode($data, true) : null;
                if (!is_array($ev)) continue;
                switch ($ev['type'] ?? '') {
                    case 'message_start':
                        $tokens_in = (int)($ev['message']['usage']['input_tokens'] ?? 0);
                        if (!empty($ev['message']['model'])) $stream_model = (string)$ev['message']['model'];
                        break;
                    case 'content_block_delta':
                        // Seul le texte est affiché : les deltas de réflexion (thinking_delta,
                        // signature_delta) arrivent aussi et sont ignorés
                        if (($ev['delta']['type'] ?? '') === 'text_delta') {
                            $t = (string)($ev['delta']['text'] ?? '');
                            $content_text .= $t;
                            if ($t !== '') $on_text($t);
                        }
                        break;
                    case 'message_delta':
                        $tokens_out = (int)($ev['usage']['output_tokens'] ?? $tokens_out);
                        if (!empty($ev['delta']['stop_reason'])) $stop_reason = (string)$ev['delta']['stop_reason'];
                        break;
                    case 'error':
                        $stream_err = $ev['error']['message'] ?? 'Erreur pendant la génération';
                        break;
                }
            }
            return strlen($chunk);
        });

        curl_exec($ch);
        $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err = curl_error($ch);
        curl_close($ch);

        if ($with_fallbacks && $has_fallbacks && ak_ai_fallback_rejected($http_code, $raw)) {
            error_log('[ai-models] repli serveur refusé par l\'API (flux), nouvel essai sans : ' . mb_substr($raw, 0, 200));
            continue;
        }
        break;
    }

    if ($http_code !== 200) {
        $data = json_decode($raw, true);
        $msg = $data['error']['message'] ?? ($curl_err ?: 'Erreur inconnue (code ' . $http_code . ')');
        return [
            'success' => false,
            'content' => '',
            'error' => $http_code ? 'L\'IA a répondu avec une erreur : ' . $msg : 'Problème de connexion à l\'IA : ' . $msg,
            'tokens' => 0,
        ];
    }

    // Refus de sécurité (avant ou pendant la rédaction) : le texte partiel n'est pas gardé
    if ($stop_reason === 'refusal') {
        return [
            'success' => false,
            'content' => '',
            'error' => AK_AI_REFUSAL_MESSAGE,
            'tokens' => $tokens_in + $tokens_out,
            'refusal' => true,
        ];
    }

    if ($stream_err || $curl_err) {
        return [
            'success' => false,
            'content' => $content_text,
            'error' => 'L\'IA a été interrompue : ' . ($stream_err ?: $curl_err),
            'tokens' => $tokens_in + $tokens_out,
        ];
    }

    // Compteur IA unifié : usage du flux noté à la fin (entrée : message_start, sortie : message_delta)
    if (($opts['ledger'] ?? true) !== false && function_exists('ak_ai_ledger_record')) {
        ak_ai_ledger_record(ak_ai_ledger_context(ak_ai_ledger_opts($opts), $purpose), $stream_model, $purpose, [$tokens_in, $tokens_out]);
    }

    return [
        'success' => true,
        'content' => $content_text,
        'error' => null,
        'tokens' => $tokens_in + $tokens_out,
    ];
}

/**
 * Extrait les infos d'une facture depuis une image ou un PDF.
 * Utilise Claude Vision pour "lire" la photo et retourner les champs structurés.
 *
 * @param string $image_path  Chemin absolu vers l'image sur le disque
 * @param string $mime_type   Type MIME ('image/jpeg', 'image/png', 'application/pdf')
 * @return array {
 *   success => bool,
 *   data => [
 *     supplier_name => string|null,
 *     category => string|null,
 *     amount_ttc => float|null,
 *     invoice_date => string|null (YYYY-MM-DD),
 *     description => string|null,
 *   ],
 *   error => string|null,
 *   tokens => int,
 * }
 */
function extract_invoice_from_image($image_path, $mime_type, array $opts = []) {
    if (!is_ai_enabled()) {
        return ['success' => false, 'data' => [], 'error' => 'IA non configurée', 'tokens' => 0];
    }
    // Dans l'app : accord préalable pour l'envoi à Anthropic (règle 5.1.2(i) d'Apple, ai-consent-helper.php)
    if (function_exists('ak_ai_app_gate') && ($ak_gate = ak_ai_app_gate()) !== null) {
        return ['success' => false, 'data' => [], 'error' => $ak_gate, 'tokens' => 0, 'consent_required' => true];
    }

    if (!file_exists($image_path)) {
        return ['success' => false, 'data' => [], 'error' => 'Fichier introuvable', 'tokens' => 0];
    }

    // Conversion en base64
    $image_data = base64_encode(file_get_contents($image_path));

    // Claude accepte : image/jpeg, image/png, image/gif, image/webp, application/pdf
    $supported_types = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];
    if (!in_array($mime_type, $supported_types, true)) {
        return ['success' => false, 'data' => [], 'error' => 'Format non supporté pour l\'analyse IA', 'tokens' => 0];
    }

    $system_prompt = <<<PROMPT
Tu es un expert-comptable français. Ta mission : extraire les informations clés d'une facture française à partir d'une image ou d'un PDF.

**Tu dois répondre UNIQUEMENT avec un objet JSON**, sans aucun texte avant ou après. Format strict :

```json
{
  "supplier_name": "Nom du fournisseur tel qu'écrit sur la facture",
  "category": "Catégorie parmi : Matériel vidéo, Matériel audio, Matériel informatique, Fournitures, Alimentation, Transport, Location, Télécom, Livres / Matériel pédagogique, Frais administratifs, Prestations externes, Autre",
  "amount_ttc": 1234.56,
  "invoice_date": "2026-04-22",
  "description": "Résumé court en 1 phrase du contenu acheté (produits principaux)"
}
```

**Règles strictes :**
- Si une info est illisible ou absente, mets `null` pour ce champ (pas une chaîne vide, null)
- Le montant doit être le **total TTC** (pas HT). Utilise un point comme séparateur décimal
- La date doit être au format ISO `YYYY-MM-DD`. Si il y a plusieurs dates (date facture vs date échéance), prends la date d'émission de la facture
- Le nom du fournisseur : prends le nom commercial tel qu'il apparaît en haut de la facture (pas la SIRET ni l'adresse)
- Pour la catégorie : choisis UNIQUEMENT dans la liste ci-dessus. Si tu hésites, prends "Autre"
- Pour la description : 1 phrase courte qui décrit ce qui a été acheté, pas plus
- Ne mets JAMAIS d'explication en dehors du JSON
- Si ce n'est pas une facture (autre document), retourne `{"supplier_name": null, "category": null, "amount_ttc": null, "invoice_date": null, "description": "Ce document ne semble pas être une facture"}`
PROMPT;

    // Construction du message avec l'image
    $content_blocks = [
        [
            'type' => 'image',
            'source' => [
                'type' => 'base64',
                'media_type' => $mime_type,
                'data' => $image_data,
            ],
        ],
        [
            'type' => 'text',
            'text' => 'Extrais les informations de cette facture au format JSON strict.',
        ],
    ];

    // Pour un PDF, on utilise le type "document" au lieu de "image"
    if ($mime_type === 'application/pdf') {
        $content_blocks[0] = [
            'type' => 'document',
            'source' => [
                'type' => 'base64',
                'media_type' => 'application/pdf',
                'data' => $image_data,
            ],
        ];
    }

    $messages = [
        ['role' => 'user', 'content' => $content_blocks],
    ];

    // Appel API direct (on n'utilise pas ask_claude car la structure du message est différente).
    // Rédaction (Sonnet 5.5) : la lecture d'un montant sur une photo demande de la précision.
    $r = ak_ai_messages([
        'max_tokens' => 1024,
        'system' => $system_prompt,
        'messages' => $messages,
    ], [
        'purpose' => 'write',
        'model_override' => defined('ANTHROPIC_MODEL') ? ANTHROPIC_MODEL : null,
        'api_key' => ANTHROPIC_API_KEY,
        'timeout' => 90, // Un peu plus long car analyse d'image
    ] + ak_ai_ledger_opts($opts + ['path' => 'justificatif']));

    if ($r['curl_error'] !== '') {
        return ['success' => false, 'data' => [], 'error' => 'Erreur de connexion : ' . $r['curl_error'], 'tokens' => 0];
    }

    $data = $r['data'];

    if ($r['code'] !== 200 || !$r['ok']) {
        $msg = $data['error']['message'] ?? 'Erreur ' . $r['code'];
        return ['success' => false, 'data' => [], 'error' => 'L\'IA n\'a pas pu lire le document : ' . $msg, 'tokens' => 0];
    }

    [$t_in, $t_out] = ak_ai_usage($data);
    $tokens = $t_in + $t_out;
    if ($r['refusal']) {
        return ['success' => false, 'data' => [], 'error' => AK_AI_REFUSAL_MESSAGE, 'tokens' => $tokens];
    }

    // Récupère le texte de la réponse (blocs « text » seulement)
    $content_text = ak_ai_response_text($data);

    // On parse le JSON retourné par l'IA
    // Au cas où l'IA entoure son JSON de ```json ... ```, on nettoie
    $json_text = trim($content_text);
    $json_text = preg_replace('/^```(?:json)?\s*/', '', $json_text);
    $json_text = preg_replace('/\s*```$/', '', $json_text);

    $extracted = json_decode($json_text, true);

    if (!$extracted || !is_array($extracted)) {
        return [
            'success' => false,
            'data' => [],
            'error' => 'L\'IA n\'a pas retourné un format valide. Saisie manuelle nécessaire.',
            'tokens' => $tokens,
        ];
    }

    // On normalise les champs retournés
    $clean_data = [
        'supplier_name' => !empty($extracted['supplier_name']) ? trim($extracted['supplier_name']) : null,
        'category'      => !empty($extracted['category']) ? trim($extracted['category']) : null,
        'amount_ttc'    => isset($extracted['amount_ttc']) && is_numeric($extracted['amount_ttc']) ? (float)$extracted['amount_ttc'] : null,
        'invoice_date'  => !empty($extracted['invoice_date']) ? trim($extracted['invoice_date']) : null,
        'description'   => !empty($extracted['description']) ? trim($extracted['description']) : null,
    ];

    // Validation de la date ISO
    if ($clean_data['invoice_date'] && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean_data['invoice_date'])) {
        $clean_data['invoice_date'] = null;
    }

    return [
        'success' => true,
        'data' => $clean_data,
        'error' => null,
        'tokens' => $tokens,
    ];
}

/**
 * Convertit du Markdown basique en HTML (pour afficher les réponses IA).
 * Gère : titres, listes, gras, italique, code inline, retours à la ligne.
 */
function ai_markdown_to_html($md) {
    $h = htmlspecialchars($md, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    // Titres
    $h = preg_replace('/^### (.+)$/m', '<h3>$1</h3>', $h);
    $h = preg_replace('/^## (.+)$/m', '<h2>$1</h2>', $h);
    $h = preg_replace('/^# (.+)$/m', '<h1>$1</h1>', $h);
    // Gras et italique
    $h = preg_replace('/\*\*([^\*]+)\*\*/', '<strong>$1</strong>', $h);
    $h = preg_replace('/(?<!\w)_([^_]+)_(?!\w)/', '<em>$1</em>', $h);
    // Code inline
    $h = preg_replace('/`([^`]+)`/', '<code>$1</code>', $h);
    // Listes
    $h = preg_replace_callback('/((?:^[\-\*] .+(?:\n|$))+)/m', function ($m) {
        $items = preg_replace('/^[\-\*] (.+)$/m', '<li>$1</li>', trim($m[1]));
        return '<ul>' . $items . '</ul>';
    }, $h);
    $h = preg_replace_callback('/((?:^\d+\. .+(?:\n|$))+)/m', function ($m) {
        $items = preg_replace('/^\d+\. (.+)$/m', '<li>$1</li>', trim($m[1]));
        return '<ol>' . $items . '</ol>';
    }, $h);
    // Paragraphes : blocs séparés par ligne vide
    $blocks = preg_split('/\n\s*\n/', $h);
    $h = '';
    foreach ($blocks as $b) {
        $b = trim($b);
        if ($b === '') continue;
        if (preg_match('/^<(h\d|ul|ol|pre)/', $b)) {
            $h .= $b . "\n";
        } else {
            $h .= '<p>' . nl2br($b) . "</p>\n";
        }
    }
    return $h;
}
