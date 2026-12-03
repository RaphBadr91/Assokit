<?php
/**
 * ai-report-widget.php — Mention « Contenu généré par IA » et lien « Signaler cette réponse » sous
 * chaque texte produit par l'IA dans les pages du site (et donc dans l'app, qui les affiche).
 *
 * Règles des stores : Google Play (contenu généré par l'IA : signalement possible sans quitter l'app)
 * et Apple 1.2. Une page marque le texte produit par l'IA avec l'attribut data-ai-output="<source>"
 * (sources : voir api/app-ai-report.php) ; ce script, servi une fois par render_foot(), ajoute
 * juste après l'élément (à la fin de la réponse pour l'assistant des projets) la mention et le lien (aussi pour les éléments ajoutés plus tard : réponses
 * du Copilote, suggestions rechargées). Le signalement crée un ticket de support
 * (api/app-ai-report.php, session + jeton CSRF de la session).
 *
 * Sans attribut, l'assistant IA des projets (.ai-msg.assistant) et les documents rédigés d'un projet
 * (#doc-full-<id>) sont repérés par leur balisage (projet.php, projet-mentions.php, non modifiés).
 * Attributs facultatifs : data-ai-noreport (mention seule). Retirer data-ai-output masque la mention
 * (texte IA remplacé par un texte saisi à la main), la remettre la réaffiche.
 */
if (!function_exists('ak_ai_report_assets')) {

function ak_ai_report_assets(): string
{
    static $done = false;
    if ($done) return '';
    $done = true;
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['user_id'])) return '';
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $csrf = json_encode((string) $_SESSION['csrf_token']);
    return <<<HTML
<style>
.ak-ai-foot{display:flex;flex-wrap:wrap;align-items:center;gap:2px 10px;margin:6px 0 2px;font-size:11.5px;line-height:1.4;color:#64748B;font-family:inherit}
.akcop-log .ak-ai-foot,#cop-log .ak-ai-foot{align-self:flex-start;margin-top:-4px;padding-left:4px}
.ai-msg-content>.ak-ai-foot{white-space:normal;margin-top:8px}
.ak-ai-rep{background:none;border:0;padding:4px 0;margin:0;font:inherit;font-weight:600;color:#475569;text-decoration:underline;cursor:pointer}
.ak-ai-rep:hover{color:#0F172A}
#ak-ai-dlg{position:fixed;inset:0;z-index:100000;display:none;align-items:flex-end;justify-content:center;background:rgba(15,23,42,.45);padding:16px}
#ak-ai-dlg.open{display:flex}
@media (min-width:640px){#ak-ai-dlg{align-items:center}}
#ak-ai-dlg .ak-ai-box{width:100%;max-width:440px;background:#fff;border-radius:16px;padding:18px;box-shadow:0 24px 60px rgba(15,23,42,.3);font-family:inherit;color:#0F172A}
#ak-ai-dlg h3{margin:0 0 6px;font-size:17px}
#ak-ai-dlg p{margin:0 0 10px;font-size:13.5px;color:#475569;line-height:1.45}
#ak-ai-dlg .ak-ai-ex{max-height:110px;overflow:auto;background:#F3F6F5;border-radius:10px;padding:8px 10px;font-size:12.5px;color:#334155;white-space:pre-wrap;margin-bottom:10px}
#ak-ai-dlg textarea{width:100%;box-sizing:border-box;min-height:70px;border:1.5px solid #E5E7EB;border-radius:10px;padding:10px;font:inherit;font-size:15px}
#ak-ai-dlg .ak-ai-acts{display:flex;gap:8px;justify-content:flex-end;margin-top:12px}
#ak-ai-dlg button{border:0;border-radius:10px;padding:10px 16px;font:inherit;font-size:14px;font-weight:600;cursor:pointer}
#ak-ai-dlg .ak-ai-send{background:#059669;color:#fff}
#ak-ai-dlg .ak-ai-cancel{background:#F1F5F9;color:#334155}
#ak-ai-dlg .ak-ai-msg{font-size:14px;line-height:1.5;margin:6px 0 0}
</style>
<script>
(function(){
  if (window.akAiReport) return;
  var CSRF = {$csrf};
  var NOTE = 'Contenu généré par IA, peut contenir des erreurs.';
  var MAX = 2000;
  function textOf(el){
    if (!el) return '';
    // La mention peut être DANS l'élément (assistant des projets) : masquée le temps de la lecture
    var f = el.__akFoot && el.contains(el.__akFoot) ? el.__akFoot : null, d0 = f ? f.style.display : '';
    if (f) f.style.display = 'none';
    var t = (el.tagName === 'TEXTAREA' || el.tagName === 'INPUT') ? (el.value || '') : (el.innerText || el.textContent || '');
    if (f) f.style.display = d0;
    t = String(t).replace(/\\r\\n?/g, '\\n').replace(/[ \\t]+/g, ' ').replace(/\\n{3,}/g, '\\n\\n').trim();
    return t.length > MAX ? t.slice(0, MAX - 1) + '…' : t;
  }
  var dlg = null, cur = null;
  function close(){ if (dlg && !dlg.__busy) { dlg.classList.remove('open'); cur = null; } }
  function build(){
    dlg = document.createElement('div'); dlg.id = 'ak-ai-dlg'; dlg.setAttribute('role', 'dialog'); dlg.setAttribute('aria-modal', 'true');
    dlg.innerHTML = '<div class="ak-ai-box"><h3>Signaler cette réponse</h3>'
      + '<div class="ak-ai-form"><p>Le texte affiché est envoyé à l’équipe Assokit, qui l’examine (réponse fausse, inappropriée ou choquante).</p>'
      + '<div class="ak-ai-ex"></div><textarea maxlength="1000" placeholder="Motif (facultatif) : ce qui ne va pas"></textarea>'
      + '<div class="ak-ai-acts"><button type="button" class="ak-ai-cancel">Annuler</button><button type="button" class="ak-ai-send">Envoyer le signalement</button></div></div>'
      + '<div class="ak-ai-done" hidden><p class="ak-ai-msg" role="status"></p><div class="ak-ai-acts"><button type="button" class="ak-ai-cancel">Fermer</button></div></div></div>';
    document.body.appendChild(dlg);
    dlg.addEventListener('click', function(e){ if (e.target === dlg || e.target.classList.contains('ak-ai-cancel')) close(); });
    document.addEventListener('keydown', function(e){ if (e.key === 'Escape') close(); });
    dlg.querySelector('.ak-ai-send').addEventListener('click', send);
  }
  function send(){
    if (!cur || dlg.__busy) return;
    var btn = dlg.querySelector('.ak-ai-send');
    dlg.__busy = true; btn.disabled = true; btn.textContent = 'Envoi…';
    var done = function(ok, msg){
      dlg.__busy = false; btn.disabled = false; btn.textContent = 'Envoyer le signalement';
      if (ok) {
        dlg.querySelector('.ak-ai-form').hidden = true;
        var d = dlg.querySelector('.ak-ai-done'); d.hidden = false;
        d.querySelector('.ak-ai-msg').textContent = msg;
      } else { alert(msg); }
    };
    fetch('/api/app-ai-report.php', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify({ csrf: CSRF, source: cur.source, excerpt: cur.text, reason: dlg.querySelector('textarea').value.trim(), page: location.pathname }) })
      .then(function(r){ return r.json().catch(function(){ return null; }); })
      .then(function(d){
        if (d && d.ok) done(true, d.message || 'Merci, notre équipe va examiner cette réponse.');
        else done(false, (d && d.message) || 'Signalement non envoyé pour le moment. Réessayez dans un instant.');
      })
      .catch(function(){ done(false, 'Pas de connexion internet : le signalement n’est pas parti. Réessayez.'); });
  }
  window.akAiReport = function(source, text){
    text = String(text || '').trim();
    if (!text) return;
    if (!dlg) build();
    cur = { source: source || 'autre', text: text.length > MAX ? text.slice(0, MAX - 1) + '…' : text };
    dlg.querySelector('.ak-ai-form').hidden = false;
    dlg.querySelector('.ak-ai-done').hidden = true;
    dlg.querySelector('.ak-ai-ex').textContent = cur.text;
    dlg.querySelector('textarea').value = '';
    dlg.classList.add('open');
  };
  // Pages qui ne portent pas l'attribut (assistant IA et documents des projets) : repérées par leur balisage
  var AUTO = [['.ai-msg.assistant .ai-msg-content', 'projet'], ['[id^="doc-full-"]', 'document']];
  var seen = [];
  function enhance(){
    for (var a = 0; a < AUTO.length; a++) {
      var found = document.querySelectorAll(AUTO[a][0]);
      for (var j = 0; j < found.length; j++) if (!found[j].hasAttribute('data-ai-output')) found[j].setAttribute('data-ai-output', AUTO[a][1]);
    }
    // Attribut retiré (ex. brouillon IA remplacé par un texte saisi à la main) : mention masquée, réaffichée s'il revient
    for (var s = 0; s < seen.length; s++) seen[s].__akFoot.style.display = seen[s].hasAttribute('data-ai-output') ? '' : 'none';
    var els = document.querySelectorAll('[data-ai-output]');
    for (var i = 0; i < els.length; i++) (function(el){
      if (el.__akAi) return;
      el.__akAi = 1;
      seen.push(el);
      var f = document.createElement('div');
      f.className = 'ak-ai-foot';
      f.innerHTML = '<span>' + NOTE + '</span>' + (el.hasAttribute('data-ai-noreport') ? '' : '<button type="button" class="ak-ai-rep">Signaler cette réponse</button>');
      var b = f.querySelector('.ak-ai-rep');
      if (b) b.addEventListener('click', function(){ window.akAiReport(el.getAttribute('data-ai-output'), textOf(el)); });
      el.__akFoot = f;
      // Réponse de l'assistant des projets : .ai-msg est une rangée flex (avatar + réponse en flex:1 ;
      // min-width:0). Un frère ajouté dans cette rangée écrasait la réponse à une largeur nulle : la
      // mention va donc à la fin de la réponse elle-même.
      var p = el.parentNode;
      if (p && p.classList && p.classList.contains('ai-msg') && el.classList.contains('ai-msg-content')) el.appendChild(f);
      else el.insertAdjacentElement('afterend', f);
    })(els[i]);
  }
  var t = null;
  function later(){ if (t) return; t = setTimeout(function(){ t = null; enhance(); }, 60); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', enhance); else enhance();
  if (window.MutationObserver) new MutationObserver(later).observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-ai-output'] });
})();
</script>
HTML;
}

}
