/* ────────────────────────────────────────────────────────────────────
 * Mises à jour OTA (expo-updates) — logique de décision, sans import.
 *
 * Ce fichier ne dépend ni de React Native ni d'expo-updates : App.js lui passe
 * les modules (Updates, SecureStore, minuteries). Toute la logique se teste donc
 * sous node, avec un faux module expo-updates.
 *
 * Règles (app.json › updates.checkAutomatically = "NEVER" : seule cette logique
 * vérifie et télécharge, jamais deux téléchargements en parallèle) :
 *  1. Démarrage à froid : l'écran de lancement reste affiché pendant une
 *     vérification bornée à START_BUDGET_MS. Mise à jour téléchargée à temps →
 *     rechargement immédiat (un seul lancement). Sinon l'app démarre, le
 *     téléchargement continue et la mise à jour attend un moment sûr.
 *  2. Retour au premier plan : au plus une vérification toutes les 15 min. Mise à
 *     jour prête + moment sûr + absence ≥ 5 min → bref écran « Mise à jour
 *     d'Assokit… » puis rechargement. Sinon → bannière non bloquante.
 *  3. Rechargement dû à une mise à jour : jeton à usage unique (≤ 60 s) en
 *     SecureStore pour ne pas redemander Face ID ; démarrage à froid : verrou normal.
 *  4. Jamais de boucle : un même updateId n'est appliqué qu'une fois (mémoire +
 *     SecureStore) et au plus MAX_RELOADS rechargements par fenêtre.
 * ──────────────────────────────────────────────────────────────────── */

const OTA_CFG = {
  START_BUDGET_MS: 4000,          // vérification + téléchargement au démarrage à froid
  FG_MIN_INTERVAL_MS: 15 * 60000, // au plus une vérification toutes les 15 min
  BG_MIN_FOR_AUTO_MS: 5 * 60000,  // absence minimale pour recharger sans demander
  FG_GRACE_MS: 4000,              // une mise à jour prête plus tard que ça après le retour → bannière
  SCREEN_MS: 900,                 // durée de l'écran « Mise à jour d'Assokit… »
  TOKEN_TTL_MS: 60000,            // jeton Face ID : 60 s au plus
  APPLY_WINDOW_MS: 12 * 3600000,  // un même updateId n'est pas réappliqué pendant 12 h
  MAX_RELOADS: 3,                 // garde-fou global : 3 rechargements…
  MAX_RELOADS_WINDOW_MS: 10 * 60000, // …par tranche de 10 min
};

const OTA_KEYS = {
  token: 'ak_ota_unlock',   // jeton Face ID à usage unique
  applied: 'ak_ota_applied', // mises à jour déjà appliquées (anti-boucle)
};

// Onglets et écrans du menu rouverts après un rechargement (ceux qui se relisent seuls)
const RESTORE_TABS = ['accueil', 'projets', 'factures', 'people', 'menu'];
const RESTORE_SCREENS = ['settings', 'agenda', 'messages', 'notifications', 'cotisations', 'subventions', 'members',
  'clients', 'devis', 'stats', 'dashboard', 'subinvoices', 'assemblies', 'attendance', 'broadcasts', 'tickets',
  'coach', 'organization', 'security', 'founder', 'mail'];
// Écrans du menu où l'on saisit (formulaire, réponse) : jamais de rechargement automatique
const EDIT_SCREENS = ['settings', 'security', 'organization', 'fdcreateorg', 'fdsettings', 'fdthread', 'fdctcthread', 'fdorgdetail', 'fdprospects', 'fdblog', 'tickets', 'broadcasts', 'mail', 'messages'];

/* ── Fonctions pures ─────────────────────────────────────────────── */

// OTA actif : build de production (ou preview) avec expo-updates, jamais en développement ni sur le web
function otaEnabled(o) {
  const x = o || {};
  if (x.dev) return false;
  if (x.platform === 'web') return false;
  return !!x.hasModule && x.isEnabled === true;
}

// Moment sûr pour recharger : l'utilisateur n'est pas en train de saisir ni d'envoyer
function isSafeMoment(ui) {
  if (!ui) return false;
  if (ui.keyboard || ui.updating) return false;
  const s = ui.shell;
  if (!s) return !!ui.welcome;           // écran d'accueil (avant connexion) : rien à perdre
  if (!s.authed) return false;           // connexion, 2FA, mot de passe provisoire
  if (s.form || s.submitting || s.sending || s.busy) return false;
  if (s.webMode || s.authPage || s.loggingOut) return false;
  if (s.chatOpen || s.mailThread || s.mailDraft || s.aiReport) return false;
  if (s.tab === 'menu' && s.menuScreen && EDIT_SCREENS.indexOf(s.menuScreen) !== -1) return false;
  return true;
}

function shouldCheckOnForeground(o) {
  const x = o || {};
  if (x.inFlight || x.pending) return false;
  if (!x.lastCheckAt) return true;
  return x.now - x.lastCheckAt >= OTA_CFG.FG_MIN_INTERVAL_MS;
}

// 'none' | 'reload' (écran « Mise à jour d'Assokit… ») | 'banner'
function foregroundDecision(o) {
  const x = o || {};
  if (!x.pending) return 'none';
  if (x.appActive === false) return 'none';
  if (x.safe && x.bgMs >= OTA_CFG.BG_MIN_FOR_AUTO_MS && x.sinceActiveMs <= OTA_CFG.FG_GRACE_MS) return 'reload';
  return 'banner';
}

function emptyApplied() { return { ids: {}, reloads: [] }; }

function parseApplied(raw, now) {
  let r = null;
  try { r = raw ? JSON.parse(raw) : null; } catch (e) { r = null; }
  const out = emptyApplied();
  if (!r || typeof r !== 'object') return out;
  const ids = r.ids && typeof r.ids === 'object' ? r.ids : {};
  Object.keys(ids).forEach((k) => {
    const t = Number(ids[k]);
    if (t > 0 && now - t < OTA_CFG.APPLY_WINDOW_MS && t <= now + 60000) out.ids[k] = t;
  });
  (Array.isArray(r.reloads) ? r.reloads : []).forEach((t) => {
    const n = Number(t);
    if (n > 0 && now - n < OTA_CFG.MAX_RELOADS_WINDOW_MS && n <= now + 60000) out.reloads.push(n);
  });
  return out;
}

// Peut-on recharger pour appliquer `id` ? stored : relevé SecureStore déjà lu (parseApplied)
function canApply(id, o) {
  const x = o || {};
  if (!id) return false;
  if (x.runningId && id === x.runningId) return false;          // déjà en cours d'exécution
  if (x.mem && x.mem.has && x.mem.has(id)) return false;        // déjà appliqué dans cette session
  const s = x.stored;
  if (!s) return false;                                          // relevé illisible : on ne recharge pas
  if (s.ids && s.ids[id] && x.now - s.ids[id] < OTA_CFG.APPLY_WINDOW_MS) return false; // appliqué puis abandonné (plantage, retour arrière)
  const recent = (s.reloads || []).filter((t) => x.now - t < OTA_CFG.MAX_RELOADS_WINDOW_MS);
  if (recent.length >= OTA_CFG.MAX_RELOADS) return false;
  return true;
}

function recordApply(stored, id, now) {
  const s = stored || emptyApplied();
  const ids = Object.assign({}, s.ids || {});
  ids[id] = now;
  const reloads = (s.reloads || []).filter((t) => now - t < OTA_CFG.MAX_RELOADS_WINDOW_MS).concat([now]);
  return { ids, reloads };
}

function sanitizeNav(nav) {
  if (!nav || typeof nav !== 'object') return null;
  const tab = RESTORE_TABS.indexOf(nav.tab) !== -1 ? nav.tab : null;
  if (!tab) return null;
  const menuScreen = tab === 'menu' && RESTORE_SCREENS.indexOf(nav.menuScreen) !== -1 ? nav.menuScreen : null;
  return { tab, menuScreen };
}

function makeUnlockToken(o) {
  const x = o || {};
  return JSON.stringify({ v: 1, iat: x.now, exp: x.now + OTA_CFG.TOKEN_TTL_MS, target: x.target || null, nav: sanitizeNav(x.nav) });
}

// Jeton lu au lancement (déjà effacé par l'appelant) : valable ≤ 60 s, et seulement si l'app tourne
// bien sur la mise à jour visée (un retour arrière ou un lancement ordinaire redemande Face ID)
function readUnlockToken(raw, now, runningId) {
  const no = { valid: false, nav: null };
  let t = null;
  try { t = raw ? JSON.parse(raw) : null; } catch (e) { return no; }
  if (!t || t.v !== 1) return no;
  const iat = Number(t.iat), exp = Number(t.exp);
  if (!(iat > 0) || !(exp > 0)) return no;
  if (exp - iat > OTA_CFG.TOKEN_TTL_MS || exp < iat) return no;
  if (iat > now + 5000) return no;            // horloge reculée ou jeton forgé dans le futur
  if (now > exp) return no;
  if (t.target && t.target !== 'rollback-to-embedded') {
    if (!runningId || String(runningId).toLowerCase() !== String(t.target).toLowerCase()) return no;
  }
  return { valid: true, nav: sanitizeNav(t.nav) };
}

// Identifiant de la mise à jour téléchargée (ou retour à la version embarquée)
function updateKey(fetchRes, checkRes) {
  const m = (fetchRes && fetchRes.manifest) || (checkRes && checkRes.manifest);
  if (m && m.id) return String(m.id).toLowerCase();
  if ((fetchRes && fetchRes.isRollBackToEmbedded) || (checkRes && checkRes.isRollBackToEmbedded)) return 'rollback-to-embedded';
  return null;
}

const MOIS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
function frDate(d) {
  const x = d instanceof Date ? d : (d ? new Date(d) : null);
  if (!x || isNaN(x.getTime())) return '';
  return x.getDate() + ' ' + MOIS[x.getMonth()] + ' ' + x.getFullYear();
}

// « Version 1.0.1 · mise à jour du 3 décembre 2026 » (+ identifiant court de la mise à jour)
function formatVersionLine(o) {
  const x = o || {};
  const v = 'Version ' + (x.appVersion || '?');
  const date = frDate(x.createdAt);
  if (x.isEmbeddedLaunch === false && x.updateId) {
    return { main: v + (date ? ' · mise à jour du ' + date : ' · mise à jour'), sub: String(x.updateId).slice(0, 8) };
  }
  return { main: v + (date ? ' · version du ' + date : ''), sub: 'version d’origine' };
}

// Course contre la montre : { value } | { error } | { timedOut: true }
function raceTimeout(promise, ms, setTimer, clearTimer) {
  return new Promise((resolve) => {
    let done = false;
    const t = setTimer(() => { if (!done) { done = true; resolve({ timedOut: true }); } }, ms);
    Promise.resolve(promise).then(
      (value) => { if (!done) { done = true; clearTimer(t); resolve({ value }); } },
      (error) => { if (!done) { done = true; clearTimer(t); resolve({ error }); } },
    );
  });
}

// Vérifie puis télécharge : { kind: 'none' | 'ready', id? }. Rejette si le réseau ou le serveur échoue.
async function checkAndFetch(Updates, runningId) {
  const c = await Updates.checkForUpdateAsync();
  if (!c || (!c.isAvailable && !c.isRollBackToEmbedded)) return { kind: 'none', reason: c && c.reason };
  const f = await Updates.fetchUpdateAsync();
  const id = updateKey(f, c);
  // isNew false : déjà téléchargée plus tôt (pas encore lancée) → elle aussi attend un rechargement
  if (f && (f.isNew || f.isRollBackToEmbedded || (id && id !== runningId))) return { kind: id ? 'ready' : 'none', id };
  return { kind: 'none' };
}

/* ── Contrôleur ──────────────────────────────────────────────────── */
// deps : { Updates, store, active, runningId, getUi, isUnlocked, getNav, reloadOptions,
//          now, setTimer, clearTimer, onChange }
function createOtaController(deps) {
  const d = deps || {};
  const now = d.now || (() => Date.now());
  const setTimer = d.setTimer || setTimeout;
  const clearTimer = d.clearTimer || clearTimeout;
  const runningId = d.runningId ? String(d.runningId).toLowerCase() : null;
  const listeners = new Set();
  const st = {
    phase: 'idle', pendingId: null, banner: false, updating: false, lastCheckAt: 0,
    appState: 'active', bgSince: 0, lastBgMs: 0, activeSince: now(), lastError: null, reloads: 0,
  };
  const mem = new Set();
  let inFlight = null;

  function snapshot() { return { phase: st.phase, pendingId: st.pendingId, banner: st.banner, updating: st.updating, lastCheckAt: st.lastCheckAt, lastError: st.lastError, reloads: st.reloads }; }
  function set(patch) {
    Object.assign(st, patch);
    const s = snapshot();
    listeners.forEach((fn) => { try { fn(s); } catch (e) {} });
    if (d.onChange) { try { d.onChange(s); } catch (e) {} }
  }
  function wait(ms) { return new Promise((r) => setTimer(r, ms)); }

  function runCheck() {
    if (inFlight) return inFlight;
    st.lastCheckAt = now();
    set({ phase: 'checking' });
    inFlight = checkAndFetch(d.Updates, runningId).then(
      (r) => {
        inFlight = null;
        if (r.kind === 'ready') set({ phase: 'ready', pendingId: r.id });
        else set({ phase: st.pendingId ? 'ready' : 'idle' });
        return r;
      },
      (e) => {
        inFlight = null;
        set({ phase: st.pendingId ? 'ready' : 'idle', lastError: String((e && e.message) || e) });
        return { kind: 'error', error: e };
      },
    );
    return inFlight;
  }

  async function readStored() {
    try { return parseApplied(await d.store.getItemAsync(OTA_KEYS.applied), now()); } catch (e) { return null; }
  }

  // Recharge sur la mise à jour en attente. screen : écran « Mise à jour d'Assokit… » ;
  // token : jeton Face ID (seulement si l'app est déverrouillée à cet instant)
  let applyLock = false;
  async function apply(opts) {
    const o = opts || {};
    const id = st.pendingId;
    if (!id || st.updating || st.phase === 'applying' || applyLock) return false;
    applyLock = true;   // verrou synchrone : deux appuis rapides ne lancent qu'un seul apply()
    const stored = await readStored();
    if (!canApply(id, { runningId, mem, stored, now: now() })) { applyLock = false; set({ banner: false }); return false; }
    // Relevé écrit AVANT le rechargement ; s'il ne s'écrit pas, on ne recharge pas (anti-boucle fail-closed)
    try { await d.store.setItemAsync(OTA_KEYS.applied, JSON.stringify(recordApply(stored, id, now()))); } catch (e) { applyLock = false; return false; }
    mem.add(id);
    set({ phase: 'applying', banner: false, updating: !!o.screen });
    if (o.screen) await wait(OTA_CFG.SCREEN_MS);
    let tokenWritten = false;
    if (o.token && d.isUnlocked && d.isUnlocked()) {
      try {
        await d.store.setItemAsync(OTA_KEYS.token, makeUnlockToken({ now: now(), target: id, nav: d.getNav ? d.getNav() : null }));
        tokenWritten = true;
      } catch (e) {}
    }
    try {
      st.reloads += 1;
      await d.Updates.reloadAsync(d.reloadOptions ? { reloadScreenOptions: d.reloadOptions } : undefined);
      return true;
    } catch (e) {
      if (tokenWritten) { try { await d.store.deleteItemAsync(OTA_KEYS.token); } catch (e2) {} }
      applyLock = false;
      set({ phase: 'idle', updating: false, banner: false, lastError: String((e && e.message) || e) });
      return false;
    }
  }

  function evaluate() {
    if (!st.pendingId || st.updating || st.phase === 'applying') return 'none';
    const ui = d.getUi ? d.getUi() : null;
    const decision = foregroundDecision({
      pending: true, safe: isSafeMoment(ui), bgMs: st.lastBgMs,
      sinceActiveMs: now() - st.activeSince, appActive: st.appState === 'active',
    });
    if (decision === 'reload') apply({ screen: true, token: true });
    else if (decision === 'banner' && !st.banner) set({ banner: true });
    return decision;
  }

  // Démarrage à froid : { action: 'reloading' | 'continue', reason }
  async function boot() {
    if (!d.active) return { action: 'continue', reason: 'inactive' };
    // Lancement qui suit tout juste notre propre rechargement (≤ 2 min) : on tourne déjà sur la
    // dernière version, inutile de refaire attendre l'écran de lancement
    const stored = await readStored();
    if (stored && runningId && stored.ids[runningId] && now() - stored.ids[runningId] < 120000) {
      st.lastCheckAt = now();
      return { action: 'continue', reason: 'just-updated' };
    }
    const p = runCheck();
    const r = await raceTimeout(p, OTA_CFG.START_BUDGET_MS, setTimer, clearTimer);
    if (r.timedOut) {
      // Le téléchargement continue ; prêt plus tard → moment sûr (retour au premier plan) ou bannière
      p.then((res) => { if (res && res.kind === 'ready') evaluate(); });
      return { action: 'continue', reason: 'timeout' };
    }
    const res = r.value || { kind: 'error' };
    if (res.kind === 'ready') {
      const ok = await apply({ screen: false, token: false });
      return ok ? { action: 'reloading', reason: 'update', id: res.id } : { action: 'continue', reason: 'blocked' };
    }
    return { action: 'continue', reason: res.kind };
  }

  function onAppState(next) {
    const prev = st.appState;
    st.appState = next;
    if (next === 'background') { if (!st.bgSince) st.bgSince = now(); return 'none'; }
    if (next !== 'active' || prev === 'active') return 'none';
    st.activeSince = now();
    st.lastBgMs = st.bgSince ? now() - st.bgSince : 0;
    st.bgSince = 0;
    if (!d.active) return 'none';
    if (st.pendingId) return evaluate();
    if (shouldCheckOnForeground({ now: now(), lastCheckAt: st.lastCheckAt, inFlight: !!inFlight, pending: !!st.pendingId })) {
      runCheck().then((res) => { if (res && res.kind === 'ready') evaluate(); });
      return 'checking';
    }
    return 'none';
  }

  // Bouton « Rechercher une mise à jour » : 'unavailable' | 'latest' | 'error' | 'blocked' | 'reloading'
  async function checkNow() {
    if (!d.active) return 'unavailable';
    if (!st.pendingId) {
      const r = await runCheck();
      if (r.kind === 'error') return 'error';
      if (r.kind !== 'ready') return 'latest';
    }
    const ok = await apply({ screen: true, token: true });
    return ok ? 'reloading' : 'blocked';
  }

  // Bouton de la bannière
  function applyFromBanner() { return apply({ screen: true, token: true }); }
  function dismissBanner() { if (st.banner) set({ banner: false }); }
  // Mise à jour signalée prête par le module natif (useUpdates().isUpdatePending)
  function onNativePending(id) {
    const k = id ? String(id).toLowerCase() : null;
    // Pendant notre propre vérification, c'est elle qui conclut (pas de bannière furtive au démarrage)
    if (!d.active || !k || k === runningId || st.pendingId === k || inFlight || st.phase === 'applying') return;
    set({ pendingId: k, phase: 'ready' });
    evaluate();
  }

  return {
    boot, onAppState, checkNow, applyFromBanner, dismissBanner, onNativePending,
    getState: snapshot,
    subscribe(fn) { listeners.add(fn); return () => listeners.delete(fn); },
    _debug: { st, mem },
  };
}

module.exports = {
  OTA_CFG, OTA_KEYS, EDIT_SCREENS, RESTORE_SCREENS,
  otaEnabled, isSafeMoment, shouldCheckOnForeground, foregroundDecision, canApply, recordApply,
  parseApplied, emptyApplied, sanitizeNav, makeUnlockToken, readUnlockToken, updateKey, formatVersionLine, frDate,
  raceTimeout, checkAndFetch, createOtaController,
};
