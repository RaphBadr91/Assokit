import React, { useRef, useState, useEffect, useCallback } from 'react';
import {
  SafeAreaView,
  StyleSheet,
  View,
  Text,
  Image,
  TouchableOpacity,
  ActivityIndicator,
  BackHandler,
  Platform,
  StatusBar,
  Modal,
  Pressable,
  Animated,
  Easing,
  AccessibilityInfo,
  ScrollView,
  RefreshControl,
  TextInput,
  Switch,
  KeyboardAvoidingView,
  Alert,
  Linking,
  Share,
  AppState,
  Dimensions,
  TurboModuleRegistry,
  Keyboard,
} from 'react-native';
import { WebView } from 'react-native-webview';
import { LinearGradient } from 'expo-linear-gradient';
import { BlurView } from 'expo-blur';
import { Ionicons } from '@expo/vector-icons';
import * as Notifications from 'expo-notifications';
import * as ImagePicker from 'expo-image-picker';
import * as LocalAuthentication from 'expo-local-authentication';
import * as SecureStore from 'expo-secure-store';
import * as FileSystem from 'expo-file-system/legacy';
import * as Sharing from 'expo-sharing';
import Constants from 'expo-constants';
import { createOtaController, otaEnabled, readUnlockToken, formatVersionLine, OTA_KEYS } from './ota';

// expo-updates et expo-splash-screen sont chargés sans import statique : un binaire sans leur module
// natif (Expo Go, web, ancien build) lèverait une exception dès le chargement du fichier. Absents :
// null, et l'app démarre comme avant, sans mise à jour OTA.
let Updates = null;
try { Updates = require('expo-updates'); } catch (e) { Updates = null; }
let SplashScreen = null;
try { SplashScreen = require('expo-splash-screen'); } catch (e) { SplashScreen = null; }

/* ────────────────────────────────────────────────────────────────────
 * Mises à jour OTA (logique dans ota.js, testée sous node)
 * Build de production uniquement (Updates.isEnabled && !__DEV__) : au démarrage à froid, l'écran
 * de lancement reste affiché ≤ 4 s le temps de vérifier ; mise à jour prête → rechargement immédiat
 * (un seul lancement). Sinon elle s'applique au prochain moment sûr (retour au premier plan, rien
 * en cours de saisie) ou par la bannière « Nouvelle version prête ».
 * ──────────────────────────────────────────────────────────────────── */
const OTA_ACTIVE = (() => {
  try { return otaEnabled({ hasModule: !!Updates, isEnabled: Updates ? Updates.isEnabled : false, dev: __DEV__, platform: Platform.OS }); } catch (e) { return false; }
})();
const OTA_RUNNING_ID = (() => {
  try { return Updates && Updates.updateId ? String(Updates.updateId).toLowerCase() : null; } catch (e) { return null; }
})();
// État de l'interface lu par la logique OTA (moment sûr, onglet à rouvrir, déverrouillage)
const OTA_UI = { welcome: false, keyboard: false, updating: false, shell: null };
const ota = createOtaController({
  Updates,
  store: SecureStore,
  active: OTA_ACTIVE,
  runningId: OTA_RUNNING_ID,
  getUi: () => OTA_UI,
  // Jeton Face ID écrit seulement si la session est réellement connectée (AppShell authed), pas dès
  // qu'un chemin est ouvert : Face ID annulé puis « Se connecter » donne path '/connexion' sans
  // connexion, et un jeton y permettrait l'auto-login avec les identifiants mémorisés sans Face ID.
  isUnlocked: () => !!(OTA_UI.shell && OTA_UI.shell.authed === true),
  getNav: () => (OTA_UI.shell ? { tab: OTA_UI.shell.tab, menuScreen: OTA_UI.shell.menuScreen } : null),
  // Écran natif pendant le rechargement : même vert et même image que l'écran de lancement
  reloadOptions: { backgroundColor: '#059669', image: require('./assets/splash.png'), imageResizeMode: 'cover', imageFullScreen: true, fade: true },
});
if (OTA_ACTIVE && SplashScreen) {
  try { SplashScreen.preventAutoHideAsync().catch(() => {}); } catch (e) {}
}
function hideSplash() {
  if (!SplashScreen) return;
  try { const p = SplashScreen.hideAsync(); if (p && p.catch) p.catch(() => {}); } catch (e) {}
}
function useOtaState() {
  const [s, setS] = useState(() => ota.getState());
  useEffect(() => ota.subscribe(setS), []);
  return s;
}

const BASE = 'https://assokit.fr';

/* ────────────────────────────────────────────────────────────────────
 * Design system — maquette Figma « Assokit V2 »
 * https://www.figma.com/design/T5FqyZHVJKkmwvEZUjeVan
 * Les valeurs ci-dessous sont relevées directement sur les 5 écrans de
 * référence (Accueil, Facture, Cotisations, Subvention, Agenda) : toute
 * la teinte d'encre est verte-neutre, plus le bleu ardoise d'origine.
 * ──────────────────────────────────────────────────────────────────── */
const BRAND = '#059669';
const INK = '#0B1A13';        // titres, montants
const INK_2 = '#45544D';      // libellés de boutons secondaires
const INK_3 = '#8A968F';      // texte désactivé / barré / onglet inactif
const MUTE = '#5F6D66';       // texte secondaire (5,43:1 sur blanc → AA)
const CANVAS = '#F4F8F6';     // fond d'écran
const LINE = '#E7EEEA';       // bordure de carte
const SEP = '#F1F5F4';        // séparateur interne de carte
const SOFT = '#F3F6F5';       // fond du bouton retour
const R_CARD = 20;            // rayon des cartes
const R_BTN = 16;             // rayon des boutons pleine largeur
const R_CHIP = 12;            // rayon des pastilles d'icône
const HEAD_GRAD = ['#0B3B2A', '#0E7A5A', '#12B886'];
const HEAD_STOPS = [0, 0.367, 0.667];
// Ombre de carte Figma : 0 8 20 -4 rgba(10,59,41,.10)
const SH_CARD = { shadowColor: '#0A3B29', shadowOpacity: 0.1, shadowRadius: 14, shadowOffset: { width: 0, height: 6 }, elevation: 3 };
// Ombre de bouton primaire : 0 6 14 -3 rgba(5,150,105,.30)
const SH_BTN = { shadowColor: BRAND, shadowOpacity: 0.3, shadowRadius: 11, shadowOffset: { width: 0, height: 6 }, elevation: 5 };

// Verifie qu'une URL appartient bien au domaine assokit.fr (ou un sous-domaine),
// et non a un domaine piege du type "assokit.fr.attaquant.com" ou "evil-assokit.fr".
function isAssokitUrl(u) {
  try {
    const h = new URL(String(u)).hostname.toLowerCase();
    return h === 'assokit.fr' || h.endsWith('.assokit.fr');
  } catch (e) { return false; }
}

// Page de déconnexion du site : le CHEMIN seul compte (« /deconnexion », « /deconnexion.php?x=1 »,
// « /Deconnexion/ »). « /connexion?next=/deconnexion », « /blog/deconnexion », « /deconnexion-test »
// ou « /connexion-2fa » ne déconnectent pas. Le pathname du polyfill URL de React Native lit
// « https://assokit.fr?next=/deconnexion » comme « /deconnexion » : il est recoupé avec le chemin
// extrait à la main (texte avant ? et #), les deux doivent désigner /deconnexion.
const LOGOUT_PATH_RE = /^\/deconnexion(\.php)?\/?$/i;
function isLogoutUrl(u) {
  if (!isAssokitUrl(u)) return false;
  try {
    const s = String(u);
    const p = new URL(s).pathname;
    const brut = s.replace(/^https?:\/\/[^\/?#]*/i, '').split(/[?#]/)[0];
    return LOGOUT_PATH_RE.test(p) && LOGOUT_PATH_RE.test(brut);
  } catch (e) { return false; }
}

/* ────────────────────────────────────────────────────────────────────
 * Hors ligne et serveur muet (revue Apple 2.1, Google « fonctionnalité minimale ») : jamais
 * d'écran blanc ni de chargement sans fin. Les données des écrans natifs passent par la WebView
 * (fetch injecté, réponse sous une clé « __ak… ») : une réponse qui n'arrive pas (réseau coupé,
 * page rechargée entre-temps, serveur bloqué) laissait le spinner tourner indéfiniment. Chaque
 * demande injectée est donc surveillée (watchKeysOf) : sans réponse au bout de LOAD_TIMEOUT_MS
 * (LOAD_TIMEOUT_LONG_MS pour l'IA, les fichiers et les envois de photo), l'app reçoit à sa place
 * { ok:false, timeout:true, message } et chaque écran sort de son chargement avec un message.
 * ──────────────────────────────────────────────────────────────────── */
const LOAD_TIMEOUT_MS = 30000;
const LOAD_TIMEOUT_LONG_MS = 120000;
const LOAD_SLOW_MS = 20000;
const TIMEOUT_MSG = 'Le service ne répond pas pour le moment. Vérifiez votre connexion internet, puis réessayez.';
// Réponses lentes par nature : rédaction ou analyse par l'IA, lecture d'une photo, fichiers, synchronisation
const LONG_KEYS = ['__akcoachgen', '__akinvai', '__akstatsai', '__akscan', '__akmailact', '__akfdbloggen', '__akfdblogbulk',
  '__aklogosaved', '__akfile', '__akpdf', '__akfdprosact', '__akfddiract', '__akdeleted'];
// Envois de fond dont personne n'attend la réponse à l'écran (ou qui ont déjà leur propre minuteur)
const UNWATCHED_KEYS = ['__aklogout', '__akpushreg', '__aknotifread', '__akcreds', '__aknewpw', '__akloginpage', '__akhook', '__akpwhook', '__akevcaps'];

// Clés de réponse d'un script injecté (fetchJS, postJS, fetchFileJS, scanJS, fetchMergedJS).
// Le corps JSON d'un envoi (texte saisi par l'utilisateur) est retiré avant la recherche : un message
// contenant « { __akkpi: » ne doit pas armer de minuteur.
function watchKeysOf(js) {
  const s = String(js || '');
  if (s.indexOf('fetch(') === -1) return [];
  const code = s.replace(/body:\s*"(?:[^"\\]|\\.)*"/g, '');
  const out = [];
  const re = /(?:\{\s*|\[\s*")(__ak[A-Za-z0-9_]+)(?:\s*:|"\s*\])/g;
  let m;
  while ((m = re.exec(code)) !== null) {
    const k = m[1];
    if (UNWATCHED_KEYS.indexOf(k) === -1 && out.indexOf(k) === -1) out.push(k);
  }
  return out;
}

// Réponse tenant lieu de celle qui n'est pas venue. `error` porte le texte (certains écrans
// l'affichent tel quel : lecture de facture, boîte mail) ; `code` dit « timeout ».
function timeoutPayload(key) {
  if (key === '__akscan') return { success: false, ok: false, timeout: true, code: 'timeout', error: TIMEOUT_MSG, message: TIMEOUT_MSG };
  return { ok: false, timeout: true, code: 'timeout', error: TIMEOUT_MSG, message: TIMEOUT_MSG };
}

/* Échec de chargement d'une page dans la WebView (onError) : 'offline' (pas de réseau, serveur
   injoignable), 'server' (autre échec) ou null (chargement interrompu par l'app elle-même : lien
   ouvert ailleurs, page bloquée par onShouldStartLoadWithRequest, téléchargement, nouvelle navigation).
   iPhone : domain NSURLErrorDomain / WebKitErrorDomain. Android : pas de domain, codes de WebViewClient
   (-2 hôte introuvable, -6 connexion, -7 entrée/sortie, -8 délai) et description « net::ERR_… ». */
// -1200 à -1206 (certificat refusé) : le plus souvent un Wi-Fi public qui attend sa page de connexion
const IOS_OFFLINE_CODES = [-1009, -1001, -1003, -1004, -1005, -1006, -1018, -1019, -1020, -1200, -1201, -1202, -1203, -1204, -1205, -1206];
const ANDROID_OFFLINE_CODES = [-2, -6, -7, -8, -11];
const OFFLINE_DESC_RE = /INTERNET_DISCONNECTED|NAME_NOT_RESOLVED|NETWORK_CHANGED|NETWORK_ACCESS_DENIED|ADDRESS_UNREACHABLE|CONNECTION_(?:REFUSED|RESET|CLOSED|TIMED_OUT|ABORTED|FAILED)|ERR_TIMED_OUT|appears to be offline|hors connexion|connexion Internet semble/i;
function webErrorKind(code, description, domain) {
  const c = Number(code);
  const d = String(description || '');
  const dom = String(domain || '');
  if (/ERR_ABORTED|ERR_UNKNOWN_URL_SCHEME|ERR_BLOCKED_BY_CLIENT|ERR_BLOCKED_BY_RESPONSE/i.test(d)) return null;
  if (dom === 'NSURLErrorDomain' && c === -999) return null;          // navigation annulée par une autre
  if (/WebKitErrorDomain/i.test(dom) && (c === 101 || c === 102 || c === 204)) return null; // bloquée, téléchargement
  if (!dom && (c === -10 || c === -12)) return null;                  // Android : schéma inconnu (intent:, market:…)
  if (dom === 'NSURLErrorDomain' && IOS_OFFLINE_CODES.indexOf(c) !== -1) return 'offline';
  if (!dom && ANDROID_OFFLINE_CODES.indexOf(c) !== -1) return 'offline';
  if (OFFLINE_DESC_RE.test(d)) return 'offline';
  return 'server';
}
// Réponse HTTP d'une page (onHttpError, document principal) : seules les pannes du serveur (5xx)
// remplacent la page ; un 403 ou un 404 garde la page d'erreur du site, qui explique et propose un lien.
function httpErrorKind(status) {
  const s = Number(status);
  return s >= 500 && s <= 599 ? 'server' : null;
}
function netErrorTexts(kind) {
  return kind === 'offline'
    ? { title: 'Pas de connexion internet', text: 'Assokit a besoin d’internet pour afficher vos données. Vérifiez le Wi-Fi ou les données mobiles, puis réessayez.', icon: 'cloud-offline-outline' }
    : { title: 'Le service est momentanément indisponible', text: 'Nos serveurs ne répondent pas pour le moment. Vos données sont conservées. Réessayez dans quelques instants.', icon: 'construct-outline' };
}

/* « Signaler cette réponse » (Google Play : contenu généré par l'IA ; Apple 1.2) : extrait envoyé au
   support, 2 000 caractères au plus (la limite du serveur, api/app-ai-report.php). */
const AI_NOTE = 'Contenu généré par IA, peut contenir des erreurs.';
const AI_REPORT_MAX = 2000;
function aiReportExcerpt(parts) {
  const flat = [];
  const walk = (v) => {
    if (v == null || v === false) return;
    if (Array.isArray(v)) { v.forEach(walk); return; }
    if (typeof v === 'object') { Object.keys(v).forEach((k) => walk(v[k])); return; }
    const s = String(v).replace(/\r\n?/g, '\n').replace(/[ \t]+/g, ' ').replace(/ ?\n ?/g, '\n').trim();
    if (s) flat.push(s);
  };
  walk(parts);
  const t = flat.join('\n').replace(/\n{3,}/g, '\n\n');
  return t.length > AI_REPORT_MAX ? t.slice(0, AI_REPORT_MAX - 1) + '…' : t;
}

/* ────────────────────────────────────────────────────────────────────
 * Zones sûres Android. Avec Expo SDK 57, l'app est « bord à bord » : elle
 * dessine sous la barre d'état et sous la barre de navigation (48 dp en
 * navigation à 3 boutons, environ 16 à 24 dp avec la barre de gestes).
 * SafeAreaView de react-native n'agit que sur iPhone, et
 * StatusBar.backgroundColor n'a plus d'effet.
 *
 * Les marges réelles viennent du module natif de
 * react-native-safe-area-context (dans package.json : il est compilé dans
 * le binaire Android dès le premier build). On ne lit que sa constante
 * initialWindowMetrics, relue au retour au premier plan et quand les
 * dimensions changent ; aucun de ses composants n'est utilisé. Lecture
 * gardée : TurboModuleRegistry.get renvoie null quand le module manque, si
 * bien que le binaire iPhone 1.0.0, qui ne l'a pas, reçoit la même mise à
 * jour OTA sans planter. Sur iPhone ces marges valent 0 (SafeAreaView fait
 * le travail). Sans le module (Expo Go…) : StatusBar.currentHeight en haut
 * et 48 dp en bas, la plus haute barre de navigation.
 * ──────────────────────────────────────────────────────────────────── */
// Valeurs d'attente jusqu'à la première lecture, faite au montage (useSystemInsets) : lue au
// chargement du code, la fenêtre pourrait ne pas être encore mise en page.
const SYS_INSETS = Platform.OS === 'android' ? { top: StatusBar.currentHeight || 24, bottom: 48 } : { top: 0, bottom: 0 };
function readSystemInsets() {
  if (Platform.OS !== 'android') return { top: 0, bottom: 0 };
  const fallback = { top: StatusBar.currentHeight || 24, bottom: 48 };
  try {
    const m = TurboModuleRegistry && TurboModuleRegistry.get ? TurboModuleRegistry.get('RNCSafeAreaContext') : null;
    const c = m && typeof m.getConstants === 'function' ? m.getConstants() : null;
    const i = c && c.initialWindowMetrics ? c.initialWindowMetrics.insets : null;
    if (i && typeof i.top === 'number' && typeof i.bottom === 'number') {
      return { top: Math.round(i.top > 0 ? i.top : fallback.top), bottom: Math.round(Math.max(0, i.bottom)) };
    }
  } catch (e) {}
  return fallback;
}
// Marges du moment, mises à jour quand la fenêtre est prête puis à chaque retour au premier plan
// (l'utilisateur peut passer des gestes aux 3 boutons entre-temps).
function useSystemInsets() {
  const [ins, setIns] = useState(() => ({ top: SYS_INSETS.top, bottom: SYS_INSETS.bottom }));
  useEffect(() => {
    if (Platform.OS !== 'android') return undefined;
    const upd = () => {
      const n = readSystemInsets();
      Object.assign(SYS_INSETS, n);
      setIns((p) => (p.top === n.top && p.bottom === n.bottom ? p : n));
    };
    upd();
    const t = setTimeout(upd, 400); // au tout premier rendu, la fenêtre n'est pas toujours mise en page
    const d = Dimensions.addEventListener('change', upd);
    const a = AppState.addEventListener('change', (st) => { if (st === 'active') upd(); });
    return () => { clearTimeout(t); if (d && d.remove) d.remove(); if (a && a.remove) a.remove(); };
  }, []);
  return ins;
}
// Feuilles du bas (Modal) : sur Android elles s'étendent aussi sous la barre de navigation
function sheetInset(base = 18) {
  return Platform.OS === 'android' ? { paddingBottom: base + SYS_INSETS.bottom } : null;
}

/* iPhone : rien ne se vend ni ne s'essaie dans l'app (règle 3.1.1 d'Apple). Un accès qui
   commencerait dans l'app puis expirerait sans pouvoir être prolongé dans l'app est le motif de refus
   le plus courant pour une app B2B. Sur iPhone, donc : « Créer l'espace de ma structure » ouvre
   /signup en mode DEMANDE (signup.php reconnaît l'agent iOS) : la demande est examinée par l'équipe
   sous 48 h, rien n'est actif avant la validation, un e-mail confirme l'activation, et la page
   « Demande envoyée » remplace la connexion. Ni prix, ni « essai », ni « gratuit », ni pastille
   d'essai, ni carte « Formule ». Android ne change pas (« Créer mon espace », essai immédiat). */
const IOS_SIGNUP_REQUEST = Platform.OS === 'ios';

// Pages de présentation du site (accueil, fonctionnalités, pages « logiciel-… », guides, comparatifs,
// blog, modèles, dépliant) : elles annoncent le prix de la formule Assokit. Règles de paiement de
// Google Play et règle 3.1.1 d'Apple : aucun prix dans l'application. Le serveur les renvoie déjà
// vers /connexion pour l'agent « AssokitApp » (includes-public.php, AK_PUBLIC_APP_PAGES) ; l'app
// ne les charge pas non plus (onShouldStartLoadWithRequest). Restent ouvertes : /signup (demande à
// valider sur iPhone, voir IOS_SIGNUP_REQUEST), /connexion, /mot-de-passe-oublie, /confidentialite, /cgu, /cookies,
// /mentions-legales, /suppression-compte, /retirer-demande (retrait d'une demande d'espace, sans session), /contact.
const MARKETING_URL_RE = /^https?:\/\/(?:www\.)?assokit\.fr(?:\/(?:index\.php)?|\/(?:fonctionnalites|logiciel-[a-z-]+|comptabilite-analytique|alternative-helloasso|guide-association-loi-1901|guide-comptabilite-association|pour-associations|pour-tpe|pour-organismes|a-propos|avis|application|blog|modeles?-[a-z-]+|flyer)(?:\.php)?(?:\/[^?#]*)?)?(?:[?#]|$)/i;

// Pages publiques de paiement des associations (cotiser.php, payer-facture.php, paiement-confirme.php) :
// ouvertes dans le navigateur du téléphone, jamais dans la WebView (onShouldStartLoadWithRequest).
const PAY_PAGE_RE = /^https?:\/\/(?:www\.)?assokit\.fr\/(?:cotiser|don|payer-facture|paiement-confirme)(?:[/?#]|$)/i;

// Partage d'un lien de paiement (facture, campagne de cotisation ou de dons) : le payeur paie dans SON
// navigateur ; rien n'est payé dans l'application.
function sharePayLink(url, label) {
  if (!url) return;
  Share.share({ message: label + ' : ' + url, url }).catch(() => {});
}

const APP_ONLY_CSS = `
(function(){ try {
  if (!document.getElementById('ak-app-only-css')) {
    var s = document.createElement('style');
    s.id = 'ak-app-only-css';
    s.textContent = '.ak-trial-banner{display:none!important}#ak-pwa-banner{display:none!important}.sb-mobile-header{display:none!important}#demo-banner{display:none!important}'
      /* Conformité stores : aucune mention de paiement / abonnement Assokit dans l\'app.
         "/abonnement" en sous-chaîne couvre aussi /mon-asso-abonnement et
         /mon-asso-annuler-abonnement ; l\'ancienne liste ne visait que les
         seconds et laissait passer /abonnement, la page réellement liée
         depuis la barre latérale.
         Ne PAS masquer /mon-asso-facturation ni /facturation-hub : c\'est la
         facturation que l\'association adresse à SES clients, hors sujet Apple. */
      + 'a[href*="/tarifs"],a[href*="/abonnement"],a[href*="/mon-asso-plan"],a[href*="/mon-asso-paiement"],a[href*="/upgrade"],.ak-upsell,.ak-upgrade,.ak-pricing,[data-upsell]{display:none!important}';
    (document.head || document.documentElement).appendChild(s);
  }
} catch(e){} })();
true;
`;

// Style « app-only » du formulaire de connexion (le SITE reste inchangé — logo/police NON touchés)
const LOGIN_CSS = "(function(){ try { if(document.getElementById('ak-login-css')) return true; var s=document.createElement('style'); s.id='ak-login-css'; s.textContent='body{background:radial-gradient(120% 80% at 50% 0%,#E9FBF3 0%,#F3F6F8 45%,#EAF2EE 100%)!important}.login-card{border:1px solid rgba(16,185,129,.12)!important;border-radius:24px!important;box-shadow:0 40px 70px -28px rgba(4,98,74,.35)!important;padding:34px 26px 30px!important}.login-card h1{font-size:27px!important;font-weight:800!important;letter-spacing:-.03em!important}.subtitle{font-size:14px!important}.form-group{margin-bottom:15px!important}.form-group label{font-weight:600!important}.form-group input{padding:15px 16px!important;border-radius:14px!important;border:1.5px solid #E5E7EB!important;font-size:16px!important;background:#F9FAFB!important;transition:all .15s ease!important}.form-group input:focus{border-color:#059669!important;box-shadow:0 0 0 4px rgba(5,150,105,.14)!important;background:#fff!important;outline:none!important}.btn-submit{background:linear-gradient(140deg,#10B981,#059669)!important;border:0!important;border-radius:14px!important;padding:16px!important;font-size:16px!important;font-weight:750!important;box-shadow:0 16px 30px -12px rgba(5,150,105,.65),inset 0 1px 0 rgba(255,255,255,.3)!important;letter-spacing:.01em!important}.forgot-link{color:#059669!important;font-weight:600!important}.footer-note a{color:#059669!important;font-weight:600!important}.error-box{border-radius:12px!important}'; (document.head||document.documentElement).appendChild(s);}catch(e){} return true; })(); true;";

const OPEN_MENU_JS = `
(function(){ try {
  var sb = document.getElementById('sidebar');
  var ov = document.getElementById('overlay') || document.querySelector('.sb-overlay');
  if (sb) sb.classList.add('open');
  if (ov) ov.classList.add('active');
} catch(e){} })();
true;
`;

const FETCH_KPIS_JS = `
(function(){ try {
  fetch('/api/app-dashboard.php', { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'include' })
    .then(function(r){ return r.json(); })
    .then(function(d){ window.ReactNativeWebView.postMessage(JSON.stringify({ __akkpi: d })); })
    .catch(function(){ window.ReactNativeWebView.postMessage(JSON.stringify({ __akkpi: { ok: false } })); });
} catch(e){} })();
true;
`;

const FETCH_PROJECTS_JS = `
(function(){ try {
  fetch('/api/app-projects.php', { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'include' })
    .then(function(r){ return r.json(); })
    .then(function(d){ window.ReactNativeWebView.postMessage(JSON.stringify({ __akprojects: d })); })
    .catch(function(){ window.ReactNativeWebView.postMessage(JSON.stringify({ __akprojects: { ok: false } })); });
} catch(e){} })();
true;
`;

function fetchJS(endpoint, key) {
  return "(function(){ try { fetch('" + endpoint + "', { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'include' })"
    + ".then(function(r){ return r.json(); })"
    + ".then(function(d){ window.ReactNativeWebView.postMessage(JSON.stringify({ " + key + ": d })); })"
    + ".catch(function(){ window.ReactNativeWebView.postMessage(JSON.stringify({ " + key + ": { ok: false } })); });"
    + " } catch(e){} })(); true;";
}

// Plusieurs lectures d'une même liste (un filtre par statut), fusionnées en une réponse
// { ok, <listKey>: [...] sans doublon (id), count } sous la clé `key`. Le premier échec est
// renvoyé tel quel.
function fetchMergedJS(endpoints, key, listKey) {
  return "(function(){ try { Promise.all(" + JSON.stringify(endpoints) + ".map(function(u){"
    + " return fetch(u, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'include' }).then(function(r){ return r.json(); }); }))"
    + ".then(function(all){ var bad=null, seen={}, list=[];"
    + " all.forEach(function(d){ if (!d || d.ok === false) { if (!bad) bad=d || { ok:false }; return; }"
    + "  (d[" + JSON.stringify(listKey) + "] || []).forEach(function(x){ if (x && !seen[x.id]) { seen[x.id]=1; list.push(x); } }); });"
    + " list.sort(function(a,b){ return (b.id||0)-(a.id||0); });"
    + " var o={}; o[" + JSON.stringify(listKey) + "]=list; o.ok=true; o.count=list.length;"
    + " window.ReactNativeWebView.postMessage(JSON.stringify({ " + key + ": bad || o })); })"
    + ".catch(function(){ window.ReactNativeWebView.postMessage(JSON.stringify({ " + key + ": { ok: false } })); });"
    + " } catch(e){} })(); true;";
}

const FETCH_MEMBERS_JS = fetchJS('/api/app-members.php', '__akmembers');
const FETCH_CLIENTS_JS = fetchJS('/api/app-clients.php', '__akclients');
const FETCH_INVOICES_JS = fetchJS('/api/app-invoices.php', '__akinvoices');
const FETCH_CSRF_JS = fetchJS('/api/app-csrf.php', '__akcsrf');

// POST JSON depuis la WebView (meme session/cookies) -> renvoie sous la clé `key`
function postJS(endpoint, payload, key) {
  key = key || '__akwrite';
  const body = JSON.stringify(JSON.stringify(payload)); // littéral JS échappé proprement
  const k = JSON.stringify(key);
  return "(function(){ try {"
    + " fetch('" + endpoint + "', { method:'POST', credentials:'include',"
    + " headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'}, body: " + body + " })"
    + ".then(function(r){ return r.json().catch(function(){ return { ok:false, message:'Réponse invalide.' }; }); })"
    + ".then(function(d){ var o={}; o[" + k + "]=d; window.ReactNativeWebView.postMessage(JSON.stringify(o)); })"
    + ".catch(function(){ var o={}; o[" + k + "]={ ok:false, message:'Connexion impossible.' }; window.ReactNativeWebView.postMessage(JSON.stringify(o)); });"
    + " } catch(e){ var o={}; o[" + k + "]={ ok:false, message:'Erreur.' }; window.ReactNativeWebView.postMessage(JSON.stringify(o)); } })(); true;";
}

// Envoi d'une photo de facture au moteur IA (multipart, dans la WebView = même session)
function scanJS(base64, mime, projectId, csrf) {
  return "(function(){ try {"
    + " var mime=" + JSON.stringify(mime) + ";"
    + " var extMap={ 'image/png':'png','image/jpeg':'jpg','image/jpg':'jpg','image/webp':'webp','image/heic':'heic','image/heif':'heif','application/pdf':'pdf' };"
    + " var ext=extMap[mime] || 'jpg';"
    + " var b64=" + JSON.stringify(base64) + ";"
    + " var bin=atob(b64); var arr=new Uint8Array(bin.length);"
    + " for (var i=0;i<bin.length;i++) arr[i]=bin.charCodeAt(i);"
    + " var blob=new Blob([arr], { type: mime });"
    + " var fd=new FormData();"
    + " fd.append('invoice_file', blob, 'facture.' + ext);"
    + " fd.append('project_id', " + JSON.stringify(String(projectId)) + ");"
    + " fd.append('csrf_token', " + JSON.stringify(csrf) + ");"
    + " fetch('/action-scan-facture.php', { method:'POST', credentials:'include', body: fd })"
    + ".then(function(r){ return r.json().catch(function(){ return { success:false, error:'Réponse invalide.' }; }); })"
    + ".then(function(d){ window.ReactNativeWebView.postMessage(JSON.stringify({ __akscan: d })); })"
    + ".catch(function(){ window.ReactNativeWebView.postMessage(JSON.stringify({ __akscan: { success:false, error:'Analyse impossible.' } })); });"
    + " } catch(e){ window.ReactNativeWebView.postMessage(JSON.stringify({ __akscan: { success:false, error:'Image illisible.' } })); } })(); true;";
}

// Calcul des totaux d'une facture/devis (miroir de ak_asso_line_compute)
function computeTotals(lines) {
  let ht = 0, vat = 0;
  for (const l of lines) {
    const q = parseFloat(String(l.quantity).replace(',', '.')) || 0;
    const u = parseFloat(String(l.unit_price_ht).replace(',', '.')) || 0;
    const r = (l.vat_rate === '' || l.vat_rate == null) ? 0 : (parseFloat(String(l.vat_rate).replace(',', '.')) || 0);
    const lineHt = Math.round(q * u * 100);
    ht += lineHt;
    vat += r > 0 ? Math.round(lineHt * r / 100) : 0;
  }
  return { ht: ht / 100, vat: vat / 100, ttc: (ht + vat) / 100 };
}

function gotoJS(path) {
  // Echappement propre via JSON.stringify (evite la casse sur apostrophe + toute injection JS)
  return "(function(){ try { window.location.href=" + JSON.stringify(BASE + path) + "; } catch(e){} })(); true;";
}

// Capture les identifiants à la connexion (pour "rester connecté" via Face ID)
const CAPTURE_CREDS_JS = "(function(){ try {"
  + " var f=document.querySelector('form');"
  + " if(f && !f.__akhook){ f.__akhook=1; f.addEventListener('submit', function(){ try {"
  + "   var e=document.querySelector('input[type=email],input[name=email]');"
  + "   var p=document.querySelector('input[type=password]');"
  + "   if(e&&p&&e.value&&p.value){ window.ReactNativeWebView.postMessage(JSON.stringify({__akcreds:{email:e.value,password:p.value}})); }"
  + " } catch(x){} }, true); }"
  + " } catch(x){} })(); true;";

/* Lit la page /connexion après une tentative de connexion : le serveur y affiche le
   motif réel du refus (.error-box : identifiants, compte désactivé, association fermée,
   trop de tentatives) ou, pour une association suspendue, l'avis #ak-acces-suspendu
   (la session est alors ouverte). L'app reprend ce texte au lieu d'un message figé.
   « pending » : avis « Votre espace est en cours de validation » (.error-box.is-pending,
   demande de création d'espace pas encore validée) ; l'écran de connexion propose alors
   « Retirer ma demande » (/retirer-demande, Apple 5.1.1 v). « refused » : demande refusée
   (avis « Demande non validée », avec le lien /retirer-demande) ; l'avis natif le propose aussi. */
const LOGIN_PAGE_JS = "(function(){ try {"
  + " var t=function(el){ return el ? String(el.innerText||el.textContent||'').replace(/^[\\s\\u26A0\\uFE0F]+/,'').replace(/\\s+/g,' ').trim() : ''; };"
  + " var s=document.getElementById('ak-acces-suspendu');"
  + " var nb=s ? s.querySelector('.notice-box') : null;"
  + " var eb=document.querySelector('.error-box');"
  + " window.ReactNativeWebView.postMessage(JSON.stringify({__akloginpage:{ suspended: !!s, notice: t(nb), error: s ? '' : t(eb), pending: !s && !!document.querySelector('.error-box.is-pending'), refused: !!(s && s.querySelector('a[href=\"/retirer-demande\"]')) }}));"
  + " } catch(x){} })(); true;";

/* Page « mot de passe provisoire » (/changer-mot-de-passe) : retient le nouveau mot de
   passe au moment de l'envoi, pour que « rester connecté » (Face ID) mémorise celui-là
   et non le mot de passe provisoire qui vient de servir à la connexion. */
const CAPTURE_NEWPW_JS = "(function(){ try {"
  + " var f=document.querySelector('form');"
  + " if(f && !f.__akpwhook){ f.__akpwhook=1; f.addEventListener('submit', function(){ try {"
  + "   var n=document.querySelector('input[name=new_password]');"
  + "   var c=document.querySelector('input[name=confirm_password]');"
  + "   if(n&&n.value&&(!c||c.value===n.value)){ window.ReactNativeWebView.postMessage(JSON.stringify({__aknewpw:{password:n.value}})); }"
  + " } catch(x){} }, true); }"
  + " } catch(x){} })(); true;";

// Re-remplit et soumet le formulaire de connexion (auto-login Face ID)
function autoLoginJS(email, password) {
  return "(function(){ try {"
    + " var e=document.querySelector('input[type=email],input[name=email]');"
    + " var p=document.querySelector('input[type=password]');"
    + " if(e&&p){ e.value=" + JSON.stringify(email) + "; p.value=" + JSON.stringify(password) + ";"
    + " e.dispatchEvent(new Event('input',{bubbles:true})); p.dispatchEvent(new Event('input',{bubbles:true}));"
    + " var f=e.form||document.querySelector('form'); if(f){ if(f.requestSubmit){ f.requestSubmit(); } else { f.submit(); } } }"
    + " } catch(x){} })(); true;";
}

// Récupère un fichier authentifié en base64 (même session que la WebView), pour l'enregistrer ou le
// partager nativement. `accept` : source d'une expression régulière sur le type MIME attendu. Une
// réponse d'un autre type (403 « réservé aux administrateurs », 402 « export inclus déjà utilisé »,
// page d'erreur…) n'est jamais partagée comme un fichier : son texte (sans balises ni liens) est
// renvoyé pour être affiché. Réponse sous `key` : { ok, data, mime, disposition } ou { ok:false, status, message }.
function fetchFileJS(url, key, accept) {
  const k = JSON.stringify(key);
  return "(function(){ var send=function(o){ var w={}; w[" + k + "]=o; window.ReactNativeWebView.postMessage(JSON.stringify(w)); }; try {"
    + " fetch(" + JSON.stringify(url) + ", {credentials:'include'})"
    + ".then(function(r){ var ct=String((r.headers && r.headers.get('content-type'))||''); var cd=String((r.headers && r.headers.get('content-disposition'))||'');"
    + " if (r.ok && new RegExp(" + JSON.stringify(accept) + ", 'i').test(ct)) return r.blob().then(function(b){ return { b:b, ct:ct, cd:cd }; });"
    + " return r.text().then(function(t){ var m='';"
    + "  try { var d=new DOMParser().parseFromString(String(t||''),'text/html'); var ls=d.querySelectorAll('a,script,style,title'); for (var i=0;i<ls.length;i++){ ls[i].parentNode.removeChild(ls[i]); }"
    + "   var bl=d.querySelectorAll('h1,h2,h3,p'), parts=[]; for (var j=0;j<bl.length;j++){ var s=String(bl[j].textContent||'').replace(/\\s+/g,' ').trim(); if (s) parts.push(/[.!?:\\u2026]$/.test(s) ? s : s+'.'); }"
    + "   m=parts.length ? parts.join(' ') : String((d.body&&d.body.textContent)||''); } catch(x){ m=String(t||'').replace(/<[^>]*>/g,' '); }"
    + "  m=m.replace(/[\\uD800-\\uDFFF\\u2600-\\u27BF\\uFE0F]/g,'').replace(/\\s+/g,' ').trim(); if (m.length>300) m=m.slice(0,297)+'…';"
    + "  send({ok:false, status:r.status, message:m}); return null; }); })"
    + ".then(function(x){ if (!x) return; var fr=new FileReader(); fr.onloadend=function(){ var s=String(fr.result||''); var i=s.indexOf('base64,'); send({ok:true, mime:x.ct, disposition:x.cd, data: i>=0 ? s.slice(i+7) : ''}); }; fr.onerror=function(){ send({ok:false}); }; fr.readAsDataURL(x.b); })"
    + ".catch(function(){ send({ok:false}); });"
    + " } catch(x){ send({ok:false}); } })(); true;";
}

// PDF authentifié (bilan analytique…) : partage natif. Seule une réponse PDF est acceptée.
function fetchPdfJS(url) {
  return fetchFileJS(url, '__akpdf', 'pdf');
}

/* Fichiers téléchargés depuis les pages du site (export FEC, Excel, ZIP, agenda…). Sur iPhone, la
   WebView n'enregistre rien d'elle-même : sans onFileDownload, un fichier en pièce jointe s'affichait
   en texte brut (FEC) ou ne faisait rien (xlsx, zip). Type MIME → extension et UTI d'Apple pour la
   feuille de partage (« Enregistrer dans Fichiers »). */
const FILE_TYPES = {
  'application/pdf': { ext: 'pdf', uti: 'com.adobe.pdf' },
  'text/plain': { ext: 'txt', uti: 'public.plain-text' },
  'text/csv': { ext: 'csv', uti: 'public.comma-separated-values-text' },
  'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': { ext: 'xlsx', uti: 'org.openxmlformats.spreadsheetml.sheet' },
  'application/vnd.openxmlformats-officedocument.wordprocessingml.document': { ext: 'docx', uti: 'org.openxmlformats.wordprocessingml.document' },
  'application/vnd.ms-excel': { ext: 'xls', uti: 'com.microsoft.excel.xls' },
  'application/zip': { ext: 'zip', uti: 'public.zip-archive' },
  'application/x-zip-compressed': { ext: 'zip', uti: 'public.zip-archive' },
  'application/json': { ext: 'json', uti: 'public.json' },
  'application/xml': { ext: 'xml', uti: 'public.xml' },
  'text/xml': { ext: 'xml', uti: 'public.xml' },
  'text/calendar': { ext: 'ics', uti: 'public.calendar-event' },
  'image/png': { ext: 'png', uti: 'public.png' },
  'image/jpeg': { ext: 'jpg', uti: 'public.jpeg' },
  'image/svg+xml': { ext: 'svg', uti: 'public.svg-image' },
};
function fileTypeOf(mime, name) {
  const base = String(mime || '').split(';')[0].trim().toLowerCase();
  if (FILE_TYPES[base]) return { mime: base, ...FILE_TYPES[base] };
  const ext = (/\.([A-Za-z0-9]{1,5})$/.exec(String(name || '')) || [])[1];
  const byExt = ext ? Object.keys(FILE_TYPES).find((k) => FILE_TYPES[k].ext === ext.toLowerCase()) : null;
  if (byExt) return { mime: byExt, ...FILE_TYPES[byExt] };
  return { mime: base || 'application/octet-stream', ext: '', uti: 'public.data' };
}
// Nom du fichier : Content-Disposition (filename*= puis filename=), sinon fin de l'adresse.
function downloadFileName(disposition, url, mime) {
  const d = String(disposition || '');
  let n = '';
  let m = /filename\*\s*=\s*(?:UTF-8|utf-8)''([^;]+)/.exec(d);
  if (m) { try { n = decodeURIComponent(m[1].trim().replace(/^"|"$/g, '')); } catch (e) { n = ''; } }
  if (!n) { m = /filename\s*=\s*(?:"([^"]+)"|([^;]+))/i.exec(d); if (m) n = String(m[1] || m[2] || '').trim(); }
  if (!n) {
    const p = /^[a-z]+:\/\/[^/?#]+([^?#]*)/i.exec(String(url || ''));
    try { n = decodeURIComponent(((p && p[1]) || '').split('/').pop() || ''); } catch (e) { n = ''; }
    if (/\.php$/i.test(n)) n = n.replace(/\.php$/i, '');
  }
  n = n.replace(/[\/\\:*?"<>|\u0000-\u001F]/g, '_').replace(/^\.+/, '').slice(0, 120) || 'assokit-export';
  const t = fileTypeOf(mime, n);
  if (t.ext && !/\.[A-Za-z0-9]{1,5}$/.test(n)) n += '.' + t.ext;
  return n;
}

const STATUS_META = {
  warning: { label: 'À suivre', color: '#D97706', bg: '#FFFBEB' },
  active: { label: 'En cours', color: '#059669', bg: '#ECFDF5' },
  done: { label: 'Terminé', color: '#2563EB', bg: '#EFF6FF' },
  // Renvoyés par /api/app-projects.php comme sur le site (sans eux : repli « En cours »)
  draft: { label: 'Brouillon', color: '#64748B', bg: '#F1F5F9' },
  archived: { label: 'Archivé', color: '#64748B', bg: '#F1F5F9' },
};

function fmtEuro(n) {
  n = Number(n) || 0;
  if (n >= 1000) return (n / 1000).toFixed(1).replace('.', ',') + ' k€';
  return Math.round(n) + ' €';
}

// Montant exact à 2 décimales (cotisations, tarifs, confirmations d'encaissement) :
// fmtEuro arrondit et abrège en k€, ce qui afficherait « 13 € » pour un tarif à 12,50 €.
function fmtEuro2(n) {
  return (Number(n) || 0).toFixed(2).replace('.', ',') + ' €';
}

// « 2026-10-11T05:44:00+02:00 » → « 11 oct. 2026 à 05h44 », à l'heure du serveur (celle
// qu'affiche le site), sans dépendre du fuseau ni de l'Intl du téléphone. '' si illisible.
const MOIS_COURTS = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
function fmtDateTimeFr(iso) {
  const m = /^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}))?/.exec(String(iso || ''));
  if (!m) return '';
  const mo = parseInt(m[2], 10);
  if (mo < 1 || mo > 12) return '';
  return parseInt(m[3], 10) + ' ' + MOIS_COURTS[mo - 1] + ' ' + m[1] + (m[4] ? ' à ' + m[4] + 'h' + m[5] : '');
}

// « 2026-10-23 17:27:12 » ou « 23/10/2026 » → « 23/10/2026 »
function fmtDayFr(v) {
  if (!v) return '';
  const str = String(v);
  let m = str.match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (m) return m[3] + '/' + m[2] + '/' + m[1];
  m = str.match(/^\d{2}\/\d{2}\/\d{4}/);
  return m ? m[0] : '';
}

/* Essai de l'association connectée, d'après api/app-dashboard.php :
   trial (bool), trial_ends_at, trial_days_left, plan_label (+ trial_expired si présent).
   Champs absents (ancien serveur) → null : rien n'est affiché.
   Information seulement : aucun lien d'achat ni prix dans l'app (règles des stores).
   Sur iPhone, rien n'est affiché (IOS_SIGNUP_REQUEST) : un compte à rebours d'essai sans moyen de
   prolonger l'accès dans l'app est précisément ce que la règle 3.1.1 d'Apple sanctionne. */
function orgTrialInfo(k) {
  if (IOS_SIGNUP_REQUEST) return null;
  if (!k || typeof k !== 'object') return null;
  const end = fmtDayFr(k.trial_ends_at);
  const raw = k.trial_days_left;
  const left = raw === null || raw === undefined || raw === '' || !Number.isFinite(Number(raw)) ? null : Number(raw);
  const inTrial = k.trial === true || k.trial === 1 || k.trial === '1';
  if (k.trial_expired === true || (inTrial && left !== null && left < 0)) {
    return { expired: true, text: 'Essai terminé' + (end ? ' le ' + end : '') };
  }
  if (!inTrial) return null;
  const pl = String(k.plan_label || '').trim();
  const name = !pl ? 'Essai Pro' : (/essai/i.test(pl) ? pl : 'Essai ' + pl);
  const jx = left === null ? '' : (left <= 0 ? ' · dernier jour' : ' · J-' + left);
  return { expired: false, text: name + (end ? ' jusqu’au ' + end : '') + jx };
}

/* Accord pour les fonctions IA (règle 5.1.2(i) d'Apple) : avant le premier envoi d'un contenu à
   l'IA, une fenêtre native nomme le destinataire (Anthropic, États-Unis) et demande « Accepter » ou
   « Refuser ». Le choix est gardé par compte sur le serveur (api/app-ai-consent.php, lu dans
   api/app-dashboard.php › ai_consent) ; il se change dans Plus › Paramètres › Fonctions IA. Le
   serveur refuse de son côté tout envoi venant de l'app sans accord (ai-consent-helper.php). */
function aiConsentText(what) {
  return 'Pour ' + (what || 'utiliser cette fonction') + ', le contenu concerné est envoyé à Anthropic (États-Unis), '
    + 'notre sous-traitant d’intelligence artificielle, uniquement pour produire ce résultat ; il ne sert pas à entraîner ses modèles.'
    + '\n\nVotre choix vaut pour toutes les fonctions IA de l’application. Vous pourrez le changer dans Plus › Paramètres.';
}
const AI_OFF_TEXT = 'Vous avez refusé l’envoi de contenus à Anthropic, notre sous-traitant d’IA. Pour utiliser cette fonction, activez « Fonctions IA » dans Plus › Paramètres.';

/* Formateurs pour le compteur animé. L'unité est figée sur la valeur CIBLE :
   sans ça, un compteur montant vers 18 400 basculerait de « 900 € » à « 1,0 k€ »
   en pleine animation. */
function euroFormatter(target) {
  return (Number(target) || 0) >= 1000
    ? (n) => (n / 1000).toFixed(1).replace('.', ',') + ' k€'
    : (n) => Math.round(n) + ' €';
}
function intFormatter() {
  return (n) => String(Math.round(n));
}

function greeting() {
  const h = new Date().getHours();
  if (h < 6) return 'Bonne nuit';
  if (h < 18) return 'Bonjour';
  return 'Bonsoir';
}

/* ══════════════════════════════════════════════════════════════════════
 * MOUVEMENT
 * Le mouvement sert la lecture : il dit d'où vient un élément et confirme
 * qu'un appui a été pris en compte. Tout passe par le driver natif (opacité
 * et transform uniquement) pour rester à 60 fps même pendant un défilement.
 * Si l'utilisateur a activé « Réduire les animations », tout est neutralisé
 * et l'interface s'affiche instantanément dans son état final.
 * ═══════════════════════════════════════════════════════════════════════ */

function useReducedMotion() {
  const [reduced, setReduced] = useState(false);
  useEffect(() => {
    let alive = true;
    AccessibilityInfo.isReduceMotionEnabled()
      .then((v) => { if (alive) setReduced(!!v); })
      .catch(() => {});
    const sub = AccessibilityInfo.addEventListener('reduceMotionChanged', (v) => setReduced(!!v));
    return () => { alive = false; if (sub && typeof sub.remove === 'function') sub.remove(); };
  }, []);
  return reduced;
}

/* Apparition : léger fondu + montée de 14 px. `delay` échelonne une série. */
function FadeUp({ delay = 0, still, style, children }) {
  const a = useRef(new Animated.Value(still ? 1 : 0)).current;
  useEffect(() => {
    if (still) { a.setValue(1); return undefined; }
    const anim = Animated.timing(a, {
      toValue: 1, duration: 420, delay, easing: Easing.out(Easing.cubic), useNativeDriver: true,
    });
    anim.start();
    return () => anim.stop();
  }, [a, delay, still]);
  return (
    <Animated.View
      style={[style, { opacity: a, transform: [{ translateY: a.interpolate({ inputRange: [0, 1], outputRange: [14, 0] }) }] }]}
    >
      {children}
    </Animated.View>
  );
}

/* Appui : la cible s'enfonce légèrement puis rebondit. Remplace TouchableOpacity
   là où le retour tactile compte (cartes, tuiles, bouton flottant). */
function Tap({ wrapStyle, style, onPress, disabled, still, scale = 0.96, children, ...rest }) {
  const s = useRef(new Animated.Value(1)).current;
  const to = (v) => {
    if (still) return;
    Animated.spring(s, { toValue: v, useNativeDriver: true, speed: 45, bounciness: 7 }).start();
  };
  return (
    <Animated.View style={[wrapStyle, { transform: [{ scale: s }] }]}>
      <Pressable
        style={style}
        onPress={onPress}
        disabled={disabled}
        onPressIn={() => to(scale)}
        onPressOut={() => to(1)}
        {...rest}
      >
        {children}
      </Pressable>
    </Animated.View>
  );
}

/* Compteur : la valeur monte de 0 jusqu'au chiffre réel en 900 ms.
   Piloté en JS (le texte change à chaque image), donc réservé aux quelques
   chiffres vedettes de l'accueil. */
function CountUp({ value, format, style, still, ...rest }) {
  const target = Number(value) || 0;
  const [n, setN] = useState(still ? target : 0);
  const raf = useRef(null);
  useEffect(() => {
    if (still) { setN(target); return undefined; }
    const D = 900;
    const t0 = Date.now();
    const tick = () => {
      const t = Math.min(1, (Date.now() - t0) / D);
      setN(target * (1 - Math.pow(1 - t, 3))); // easeOutCubic
      raf.current = t < 1 ? requestAnimationFrame(tick) : null;
    };
    raf.current = requestAnimationFrame(tick);
    return () => { if (raf.current) cancelAnimationFrame(raf.current); raf.current = null; };
  }, [target, still]);
  return <Text style={style} {...rest}>{format(n)}</Text>;
}

/* Barre de progression qui se remplit une fois, à l'arrivée sur la fiche.
   `width` n'est pas animable en natif : la valeur reste petite et isolée. */
function ProgressBar({ pct, still, trackStyle, fillStyle }) {
  const w = useRef(new Animated.Value(still ? pct : 0)).current;
  useEffect(() => {
    if (still) { w.setValue(pct); return undefined; }
    const anim = Animated.timing(w, { toValue: pct, duration: 700, delay: 120, easing: Easing.out(Easing.cubic), useNativeDriver: false });
    anim.start();
    return () => anim.stop();
  }, [w, pct, still]);
  return (
    <View style={trackStyle}>
      <Animated.View style={[fillStyle, { width: w.interpolate({ inputRange: [0, 100], outputRange: ['0%', '100%'] }) }]} />
    </View>
  );
}

/* Bouton « + » : le signe pivote en croix quand la feuille de création est
   ouverte, ce qui rend le bouton réversible au lieu d'un simple déclencheur.
   Le conteneur est en `box-none` : il court sur toute la largeur du dock et
   recouvrirait le haut de la barre — seul le disque de 58 px reçoit les appuis. */
function CreateFab({ open, onPress, still }) {
  const r = useRef(new Animated.Value(0)).current;
  const s = useRef(new Animated.Value(1)).current;
  useEffect(() => {
    if (still) { r.setValue(open ? 1 : 0); return undefined; }
    const anim = Animated.spring(r, { toValue: open ? 1 : 0, useNativeDriver: true, speed: 16, bounciness: 9 });
    anim.start();
    return () => anim.stop();
  }, [open, r, still]);
  const to = (v) => { if (!still) Animated.spring(s, { toValue: v, useNativeDriver: true, speed: 45, bounciness: 8 }).start(); };
  return (
    <View style={styles.fabWrap} pointerEvents="box-none">
      <Pressable
        onPress={onPress}
        onPressIn={() => to(0.9)}
        onPressOut={() => to(1)}
        hitSlop={8}
        accessibilityRole="button"
        accessibilityState={{ expanded: !!open }}
        accessibilityLabel={open ? 'Fermer le menu de création' : 'Créer'}
      >
        <Animated.View style={[styles.fab, { transform: [{ scale: s }] }]}>
          <Animated.View style={{ transform: [{ rotate: r.interpolate({ inputRange: [0, 1], outputRange: ['0deg', '135deg'] }) }] }}>
            <Ionicons name="add" size={28} color="#fff" />
          </Animated.View>
        </Animated.View>
      </Pressable>
    </View>
  );
}

/* Onglet actif : l'icône grossit de 12 % — repère périphérique de la position. */
function TabIcon({ name, active, still }) {
  const s = useRef(new Animated.Value(active ? 1 : 0)).current;
  useEffect(() => {
    if (still) { s.setValue(active ? 1 : 0); return undefined; }
    const anim = Animated.spring(s, { toValue: active ? 1 : 0, useNativeDriver: true, speed: 20, bounciness: 13 });
    anim.start();
    return () => anim.stop();
  }, [active, s, still]);
  return (
    <Animated.View style={{ transform: [{ scale: s.interpolate({ inputRange: [0, 1], outputRange: [1, 1.12] }) }] }}>
      <Ionicons name={active ? name : name + '-outline'} size={21} color={active ? BRAND : INK_3} />
    </Animated.View>
  );
}

/* Feuille de création : monte depuis le bas au lieu d'apparaître en fondu. */
function SheetIn({ visible, still, children }) {
  const a = useRef(new Animated.Value(0)).current;
  useEffect(() => {
    if (still) { a.setValue(visible ? 1 : 0); return undefined; }
    const anim = Animated.timing(a, {
      toValue: visible ? 1 : 0,
      duration: visible ? 300 : 170,
      easing: visible ? Easing.out(Easing.cubic) : Easing.in(Easing.quad),
      useNativeDriver: true,
    });
    anim.start();
    return () => anim.stop();
  }, [visible, a, still]);
  return (
    <Animated.View style={{ opacity: a, transform: [{ translateY: a.interpolate({ inputRange: [0, 1], outputRange: [46, 0] }) }] }}>
      {children}
    </Animated.View>
  );
}

/* Squelette de chargement : un bloc gris qui respire, au gabarit du contenu
   à venir. Bien plus lisible qu'un rond qui tourne au milieu de l'écran. */
function Skeleton({ style, still }) {
  const o = useRef(new Animated.Value(0.45)).current;
  useEffect(() => {
    if (still) { o.setValue(0.6); return undefined; }
    const loop = Animated.loop(Animated.sequence([
      Animated.timing(o, { toValue: 0.9, duration: 700, easing: Easing.inOut(Easing.quad), useNativeDriver: true }),
      Animated.timing(o, { toValue: 0.45, duration: 700, easing: Easing.inOut(Easing.quad), useNativeDriver: true }),
    ]));
    loop.start();
    return () => loop.stop();
  }, [o, still]);
  return <Animated.View style={[{ backgroundColor: LINE, borderRadius: 8 }, style, { opacity: o }]} />;
}

Notifications.setNotificationHandler({
  handleNotification: async () => ({
    shouldShowAlert: true,
    shouldShowBanner: true,
    shouldShowList: true,
    shouldPlaySound: true,
    shouldSetBadge: true,
  }),
});

const FEATURES = [
  { icon: 'briefcase', label: 'Projets, adhérents & cotisations' },
  // « reçus fiscaux » retiré (18/10/2026) : Assokit n'émet pas de reçus fiscaux (l'IA rédige seulement
  // la lettre qui accompagne un reçu) ; un écran d'accueil ne doit annoncer que des fonctions réelles.
  { icon: 'document-text', label: 'Devis & factures' },
  { icon: 'stats-chart', label: 'Comptabilité analytique incluse' },
];

/* Barre d'onglets adaptative selon le profil (association vs TPE) */
function tabsFor(profile) {
  const isTpe = profile === 'tpe';
  return [
    { key: 'accueil', label: 'Accueil', icon: 'home' },
    isTpe
      ? { key: 'factures', label: 'Factures', icon: 'receipt' }
      : { key: 'projets', label: 'Projets', icon: 'folder' },
    { key: 'add', label: '', icon: 'add' },
    isTpe
      ? { key: 'people', label: 'Clients', icon: 'briefcase' }
      : { key: 'people', label: 'Membres', icon: 'people' },
    { key: 'menu', label: 'Plus', icon: 'grid' },
  ];
}

/* Pastilles pastel des actions rapides (maquette : fond clair + texte foncé assorti) */
const TINTS = {
  '#2563EB': { bg: '#EFF6FF', fg: '#1D4ED8' },
  '#059669': { bg: '#ECFDF5', fg: '#065F46' },
  '#7C3AED': { bg: '#F5F3FF', fg: '#5B21B6' },
  '#D97706': { bg: '#FFF7ED', fg: '#9A3412' },
  '#0EA5E9': { bg: '#F0F9FF', fg: '#075985' },
};

// `short` : libellé d'une tuile d'accueil (80 px de large) ; `label` reste le titre du menu « Créer ».
const QUICK_ACTIONS_ASSO = [
  { label: 'Nouvelle facture', short: 'Facture', icon: 'receipt', color: '#2563EB', form: 'invoice' },
  { label: 'Nouveau paiement de cotisation', short: 'Cotisation', icon: 'card', color: '#059669', form: 'payment' },
  { label: 'Nouvel événement', short: 'Événement', icon: 'calendar', color: '#7C3AED', form: 'event' },
  { label: 'Nouvelle subvention', short: 'Subvention', icon: 'cash', color: '#D97706', form: 'grant' },
  { label: 'Nouveau projet', short: 'Projet', icon: 'add-circle', color: '#059669', form: 'project' },
  { label: 'Scanner une facture', short: 'Scanner', icon: 'camera', color: '#0EA5E9', form: 'expense' },
  { label: 'Nouvel adhérent', short: 'Adhérent', icon: 'person-add', color: '#D97706', form: 'member' },
  { label: 'Nouveau message', short: 'Message', icon: 'chatbubble-ellipses', color: '#7C3AED', screen: 'messages' },
];

const QUICK_ACTIONS_TPE = [
  { label: 'Nouvelle facture', short: 'Facture', icon: 'receipt', color: '#2563EB', form: 'invoice' },
  { label: 'Nouveau devis', short: 'Devis', icon: 'create', color: '#059669', form: 'quote' },
  { label: 'Nouveau client', short: 'Client', icon: 'person-add', color: '#D97706', form: 'client' },
  { label: 'Nouveau message', short: 'Message', icon: 'chatbubble-ellipses', color: '#7C3AED', screen: 'messages' },
];

const SHORTCUTS_ASSO = [
  { label: 'Projets', icon: 'folder-open', path: '/projets' },
  { label: 'Factures', icon: 'receipt', path: '/mon-asso-factures' },
  { label: 'Agenda', icon: 'calendar', path: '/agenda' },
  { label: 'Messages', icon: 'chatbubbles', path: '/messages' },
];

const SHORTCUTS_TPE = [
  { label: 'Factures', icon: 'receipt', path: '/mon-asso-factures' },
  { label: 'Devis', icon: 'document-text', path: '/mon-asso-devis' },
  { label: 'Clients', icon: 'people', path: '/mon-asso-clients' },
  { label: 'Recettes', icon: 'stats-chart', path: '/mon-asso-stats' },
];

/* Couleurs des statuts de facture (par "kind" renvoye par l'API) */
const INV_KIND = {
  done:  { color: '#065F46', bg: '#D1FAE5' },
  wait:  { color: '#92400E', bg: '#FEF3C7' },
  late:  { color: '#991B1B', bg: '#FEE2E2' },
  draft: { color: '#45544D', bg: '#F1F5F4' },
  off:   { color: '#5F6D66', bg: '#F1F5F4' },
};

/* ================================================================== */
/*  ECRAN D'ACCUEIL (marketing) natif                                  */
/* ================================================================== */
function WelcomeScreen({ onLogin, onSignup, onLegal }) {
  const sys = useSystemInsets();
  return (
    <View style={styles.wBg}>
      <LinearGradient
        colors={['#10C98D', '#059669', '#04624A', '#022E22']}
        locations={[0, 0.42, 0.78, 1]}
        start={{ x: 0.15, y: 0 }}
        end={{ x: 0.85, y: 1 }}
        style={StyleSheet.absoluteFill}
      />
      <View style={[styles.blob, styles.blob1]} />
      <View style={[styles.blob, styles.blob2]} />
      <View style={[styles.blob, styles.blob3]} />
      <StatusBar barStyle="light-content" backgroundColor="transparent" translucent />
      <SafeAreaView style={[styles.wSafe, Platform.OS === 'android' && { paddingTop: sys.top, paddingBottom: 16 + sys.bottom }]}>
        {/* Défilement seulement si l'écran est trop petit (iPhone SE, petits Android) : sinon la mise
            en page reste la même (flexGrow + space-between) et rien ne défile */}
        <ScrollView style={{ flex: 1 }} contentContainerStyle={styles.wScroll} showsVerticalScrollIndicator={false} bounces={false}>
        <View style={styles.wTop}>
          <View style={styles.logoHalo}>
            <View style={styles.logoRing}>
              <LinearGradient colors={['#FFFFFF', '#E9FBF3']} start={{ x: 0.2, y: 0 }} end={{ x: 0.8, y: 1 }} style={styles.logoTile}>
                <View style={styles.logoGloss} />
                <View style={styles.logoDot} />
              </LinearGradient>
            </View>
          </View>
          <Text style={styles.brand}>Assokit</Text>
          <View style={styles.taglinePill}>
            <Text style={styles.tagline}>L'art de mener vos projets</Text>
          </View>
        </View>

        <View style={styles.wFeatures}>
          {FEATURES.map((f, i) => (
            <BlurView key={i} intensity={22} tint="light" style={styles.glassCard}>
              <View style={styles.wFeatureIcon}>
                <Ionicons name={f.icon} size={20} color="#fff" />
              </View>
              <Text style={styles.wFeatureTxt}>{f.label}</Text>
              <Ionicons name="checkmark-circle" size={22} color="#fff" />
            </BlurView>
          ))}
        </View>

        <View style={styles.actions}>
          <TouchableOpacity accessibilityRole="button" style={styles.btnPrimary} onPress={onLogin} activeOpacity={0.9}>
            <Text style={styles.btnPrimaryTxt}>Se connecter</Text>
            <Ionicons name="arrow-forward" size={18} color="#047857" />
          </TouchableOpacity>
          {/* iPhone : une demande de création d'espace, examinée par l'équipe (voir IOS_SIGNUP_REQUEST) */}
          <TouchableOpacity accessibilityRole="button" activeOpacity={0.85} onPress={onSignup} style={styles.btnGlassWrap}>
            <BlurView intensity={18} tint="light" style={styles.btnGlass}>
              <Text style={styles.btnGhostTxt}>{IOS_SIGNUP_REQUEST ? 'Créer l’espace de ma structure' : 'Créer mon espace'}</Text>
            </BlurView>
          </TouchableOpacity>
          <Text style={styles.wFooter}>🇫🇷 Hébergé en France · Conforme RGPD</Text>
          {/* Règles de Google Play et d'Apple : la politique de confidentialité doit être accessible dans l'app.
              Ouverte DANS l'app (onLegal) : la version « app » de la page n'a ni lien Tarifs ni « Essai gratuit »,
              alors que Safari afficherait l'en-tête complet du site (Apple 3.1.1 / 3.1.3 f). */}
          <Text style={styles.wLegal}>
            <Text style={styles.wLegalLink} accessibilityRole="link" onPress={() => (onLegal ? onLegal('/confidentialite') : Linking.openURL(BASE + '/confidentialite').catch(() => {}))}>Confidentialité</Text>
            {'  ·  '}
            <Text style={styles.wLegalLink} accessibilityRole="link" onPress={() => (onLegal ? onLegal('/cgu') : Linking.openURL(BASE + '/cgu').catch(() => {}))}>Conditions générales</Text>
          </Text>
        </View>
        </ScrollView>
      </SafeAreaView>
    </View>
  );
}

/* ================================================================== */
/*  CONNEXION NATIVE (formulaire natif — conforme App Store)           */
/* ================================================================== */
// Libellé et icône du bouton biométrique d'après ce que l'appareil sait faire : un iPhone à
// Touch ID (SE) ne doit pas afficher « Face ID » (règles d'interface d'Apple). types = résultat
// de LocalAuthentication.supportedAuthenticationTypesAsync() (1 empreinte, 2 visage, 3 iris).
function bioButton(types, os) {
  const t = Array.isArray(types) ? types : [];
  const face = t.includes(2);
  const finger = t.includes(1);
  if (os === 'ios') {
    if (face) return { label: 'Se connecter avec Face ID', icon: 'scan' };
    if (finger) return { label: 'Se connecter avec Touch ID', icon: 'finger-print' };
    return { label: 'Se connecter avec la biométrie', icon: 'finger-print' };
  }
  return { label: 'Se connecter avec la biométrie', icon: face && !finger ? 'scan' : 'finger-print' };
}

function NativeLogin({ onSubmit, busy, error, onForgot, onDemo, onBack, onFaceId, hasFaceId, onLegal, onWithdraw }) {
  const [email, setEmail] = useState('');
  const [pass, setPass] = useState('');
  const [show, setShow] = useState(false);
  const [bioTypes, setBioTypes] = useState(null);
  useEffect(() => {
    if (!hasFaceId) return undefined;
    let alive = true;
    LocalAuthentication.supportedAuthenticationTypesAsync()
      .then((types) => { if (alive) setBioTypes(types); })
      .catch(() => { if (alive) setBioTypes([]); });
    return () => { alive = false; };
  }, [hasFaceId]);
  const bio = bioButton(bioTypes, Platform.OS);
  const canSubmit = email.trim().length > 2 && pass.length > 0 && !busy;
  return (
    <View style={styles.lgWrap}>
      <LinearGradient colors={['#E9F7F1', '#F4FAF8', '#E7F5EF']} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={StyleSheet.absoluteFill} />
      <View style={[styles.lgBlob, styles.lgBlob1]} />
      <View style={[styles.lgBlob, styles.lgBlob2]} />
      <StatusBar barStyle="dark-content" />
      <SafeAreaView style={{ flex: 1 }}>
        <TouchableOpacity accessibilityRole="button" style={styles.lgBack} activeOpacity={0.8} onPress={onBack} hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}>
          <Ionicons name="chevron-back" size={20} color="#0B1A13" />
          <Text style={styles.lgBackTxt}>Retour</Text>
        </TouchableOpacity>
        <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={{ flex: 1 }}>
          <ScrollView contentContainerStyle={styles.lgScroll} keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}>
            <View style={styles.lgCard}>
              <View style={styles.lgBrandRow}>
                <Text style={styles.lgBrand}>asso<Text style={styles.lgBrandKit}>kit</Text><Text style={styles.lgBrandDot}>.</Text></Text>
              </View>
              <Text style={styles.lgTagline}>L'art de mener vos projets</Text>

              <Text style={styles.lgTitle}>Bienvenue</Text>
              <Text style={styles.lgSub}>Connectez-vous à votre espace Assokit</Text>

              <Text style={styles.lgLabel}>Email</Text>
              <TextInput
                style={styles.lgInput}
                value={email}
                onChangeText={setEmail}
                placeholder="vous@association.fr"
                placeholderTextColor="#9AA7A1"
                keyboardType="email-address"
                autoCapitalize="none"
                autoCorrect={false}
                textContentType="username"
                returnKeyType="next"
                editable={!busy}
              />

              <Text style={styles.lgLabel}>Mot de passe</Text>
              <View style={styles.lgPassRow}>
                <TextInput
                  style={styles.lgPassInput}
                  value={pass}
                  onChangeText={setPass}
                  placeholder="••••••••"
                  placeholderTextColor="#9AA7A1"
                  secureTextEntry={!show}
                  autoCapitalize="none"
                  autoCorrect={false}
                  textContentType="password"
                  returnKeyType="go"
                  onSubmitEditing={() => canSubmit && onSubmit(email.trim(), pass)}
                  editable={!busy}
                />
                <TouchableOpacity accessibilityRole="button" accessibilityLabel={show ? 'Masquer le mot de passe' : 'Afficher le mot de passe'} onPress={() => setShow((s) => !s)} hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}>
                  <Ionicons name={show ? 'eye-off' : 'eye'} size={20} color="#8A968F" />
                </TouchableOpacity>
              </View>

              {error ? (
                <View style={styles.lgError}>
                  <Ionicons name="alert-circle" size={16} color="#DC2626" />
                  <Text style={styles.lgErrorTxt}>{error}</Text>
                </View>
              ) : null}
              {/* Demande d'espace en cours de validation : le demandeur ne peut pas se connecter, il la
                  retire ici, sans session (règle 5.1.1 v d'Apple : suppression dans l'app) */}
              {error && onWithdraw ? (
                <TouchableOpacity accessibilityRole="button" onPress={onWithdraw} activeOpacity={0.7} style={{ alignSelf: 'center', paddingVertical: 4 }}
                  hitSlop={{ top: 8, bottom: 8, left: 12, right: 12 }}>
                  <Text style={styles.lgWithdraw}>Retirer ma demande</Text>
                </TouchableOpacity>
              ) : null}

              <TouchableOpacity accessibilityRole="button" style={[styles.lgBtn, !canSubmit && styles.lgBtnOff]} activeOpacity={0.9}
                onPress={() => canSubmit && onSubmit(email.trim(), pass)} disabled={!canSubmit}>
                {busy ? <ActivityIndicator color="#fff" /> : <><Text style={styles.lgBtnTxt}>Se connecter</Text><Ionicons name="arrow-forward" size={18} color="#fff" /></>}
              </TouchableOpacity>

              <TouchableOpacity accessibilityRole="button" onPress={onForgot} activeOpacity={0.7} style={{ alignSelf: 'center', paddingVertical: 6 }}>
                <Text style={styles.lgForgot}>Mot de passe oublié ?</Text>
              </TouchableOpacity>

              {hasFaceId ? (
                <TouchableOpacity accessibilityRole="button" style={styles.lgFace} activeOpacity={0.85} onPress={onFaceId}>
                  <Ionicons name={bio.icon} size={19} color="#059669" />
                  {/* Face ID ou Touch ID selon l'iPhone ; sur Android, empreinte ou visage selon le téléphone */}
                  <Text style={styles.lgFaceTxt}>{bio.label}</Text>
                </TouchableOpacity>
              ) : null}

              <View style={styles.lgDivider} />
              {IOS_SIGNUP_REQUEST ? (
                // iPhone : une demande, examinée par l'équipe sous 48 h (voir IOS_SIGNUP_REQUEST)
                <Text style={styles.lgFooter}>
                  Pas encore d’espace ? <Text style={styles.lgLink} onPress={onDemo}>Demander la création de mon espace</Text>
                </Text>
              ) : (
                <Text style={styles.lgFooter}>
                  Pas encore de compte ? <Text style={styles.lgLink} onPress={onDemo}>Créer mon espace</Text>
                </Text>
              )}
            </View>
            <Text style={styles.lgHosted}>🇫🇷 Hébergé en France · Conforme RGPD</Text>
            {onLegal ? (
              // Acceptation des conditions à la connexion (politique Google Play « contenu généré par
              // les utilisateurs », règle 1.2 d'Apple) : les CGU interdisent tout contenu abusif.
              <Text style={styles.lgLegal}>
                En vous connectant, vous acceptez les{' '}
                <Text style={styles.lgLegalLink} accessibilityRole="link" onPress={() => onLegal('/cgu')}>Conditions générales</Text>
                , qui interdisent tout contenu abusif (tolérance zéro), et notre{' '}
                <Text style={styles.lgLegalLink} accessibilityRole="link" onPress={() => onLegal('/confidentialite')}>politique de confidentialité</Text>.
              </Text>
            ) : null}
          </ScrollView>
        </KeyboardAvoidingView>
      </SafeAreaView>
    </View>
  );
}

/* ================================================================== */
/*  EMPREINTE DU CODE EXÉCUTÉ                                          */
/* ================================================================== */
/**
 * Le binaire et le JavaScript peuvent diverger : les mises à jour OTA
 * (runtimeVersion = appVersion) font qu'un build neuf exécute le dernier
 * bundle publié sur son canal, pas forcément celui qu'il embarque. Sans
 * repère à l'écran, impossible de distinguer « la correction n'est pas
 * dans le build » de « le build tourne sur un vieux bundle ».
 *
 * D'où cette ligne discrète en bas des réglages. UI_REV est incrémenté à
 * la main quand l'interface change de façon visible.
 */
const UI_REV = '2026-12-ota';

function BuildStamp() {
  // updateId absent, ou lancement embarqué : c'est le bundle du binaire qui
  // tourne. Sinon, l'app exécute une mise à jour téléchargée — et son identifiant
  // est la seule façon de savoir laquelle.
  // Lire Updates.* plante si le module natif est absent du binaire — ce fut
  // le cas des builds antérieurs au 5 septembre, compilés avant l'ajout
  // d'expo-updates. Cet écran porte la suppression de compte exigée par
  // Apple : il ne doit jamais tomber.
  let canal = 'sans OTA', bundle = 'embarqué';
  let version = { main: 'Version ' + (Constants.nativeAppVersion || '?'), sub: '' };
  try {
    canal = (Updates && Updates.channel) || 'sans canal';
    if (Updates && Updates.isEmbeddedLaunch === false && Updates.updateId) {
      bundle = 'OTA ' + String(Updates.updateId).slice(0, 8);
    }
    version = formatVersionLine({
      appVersion: Constants.nativeAppVersion || (Constants.expoConfig && Constants.expoConfig.version) || '?',
      isEmbeddedLaunch: Updates ? Updates.isEmbeddedLaunch : true,
      createdAt: Updates ? Updates.createdAt : null,
      updateId: Updates ? Updates.updateId : null,
    });
  } catch (e) { /* binaire sans expo-updates */ }

  const ligne = 'v' + (Constants.nativeAppVersion || '?')
    + ' (' + (Constants.nativeBuildVersion || '?') + ')'
    + ' · ' + UI_REV + ' · ' + canal + ' · ' + bundle;

  // « Rechercher une mise à jour » : vérifie, télécharge, recharge (écran « Mise à jour d'Assokit… »)
  const [chk, setChk] = useState('');   // '' | 'busy' | 'latest' | 'error' | 'blocked' | 'unavailable'
  const mounted = useRef(true);
  useEffect(() => () => { mounted.current = false; }, []);
  const onCheck = async () => {
    if (chk === 'busy') return;
    setChk('busy');
    let r = 'error';
    try { r = await ota.checkNow(); } catch (e) { r = 'error'; }
    if (mounted.current) setChk(r === 'reloading' ? 'busy' : r);
  };
  const MSG = {
    latest: 'Vous avez la dernière version.',
    error: 'Vérification impossible. Vérifiez votre connexion internet, puis réessayez.',
    blocked: 'La mise à jour n’a pas pu être installée. Réessayez plus tard.',
    unavailable: 'Les mises à jour automatiques ne sont pas actives sur cette version de test.',
  };

  return (
    <View style={{ marginTop: 22, alignItems: 'center' }}>
      <View accessible accessibilityLabel={version.main + (version.sub ? ', ' + version.sub : '')} style={{ alignItems: 'center' }}>
        <Text style={{ fontSize: 13.5, fontWeight: '600', color: INK_2, textAlign: 'center' }}>{version.main}</Text>
        {version.sub ? <Text selectable style={{ fontSize: 11.5, color: INK_3, marginTop: 2 }}>{version.sub}</Text> : null}
      </View>
      <TouchableOpacity accessibilityRole="button" accessibilityLabel="Rechercher une mise à jour" accessibilityState={{ busy: chk === 'busy' }}
        onPress={onCheck} disabled={chk === 'busy'} activeOpacity={0.8}
        style={{ flexDirection: 'row', alignItems: 'center', gap: 7, marginTop: 10, paddingVertical: 10, paddingHorizontal: 16, borderRadius: 12, borderWidth: 1.5, borderColor: '#A7F3D0', backgroundColor: '#ECFDF5' }}>
        {chk === 'busy' ? <ActivityIndicator size="small" color="#065F46" /> : <Ionicons name="refresh" size={16} color="#065F46" />}
        <Text style={{ fontSize: 13.5, fontWeight: '700', color: '#065F46' }}>{chk === 'busy' ? 'Recherche…' : 'Rechercher une mise à jour'}</Text>
      </TouchableOpacity>
      {MSG[chk] ? <Text accessibilityLiveRegion="polite" style={{ fontSize: 12.5, color: MUTE, marginTop: 8, textAlign: 'center', paddingHorizontal: 12 }}>{MSG[chk]}</Text> : null}
      <View style={{ marginTop: 14 }} accessible accessibilityLabel={'Version : ' + ligne}>
        <Text selectable style={{ fontSize: 11.5, color: INK_3, textAlign: 'center' }}>{ligne}</Text>
      </View>
    </View>
  );
}

/* Rechargement OTA : bref écran « Mise à jour d'Assokit… » puis bannière « Nouvelle version prête ».
   La bannière ne bloque rien (elle se ferme, et la mise à jour s'appliquera au prochain moment sûr). */
function OtaLayer() {
  const s = useOtaState();
  useEffect(() => { OTA_UI.updating = !!s.updating; }, [s.updating]);
  if (s.updating) {
    return (
      <View style={[StyleSheet.absoluteFill, { backgroundColor: '#059669', alignItems: 'center', justifyContent: 'center', zIndex: 2000, elevation: 2000 }]}
        accessible accessibilityLiveRegion="polite" accessibilityLabel="Mise à jour d'Assokit en cours">
        <ActivityIndicator size="large" color="#fff" />
        <Text style={{ color: '#fff', fontSize: 16, fontWeight: '700', marginTop: 16, letterSpacing: 0.2 }}>Mise à jour d’Assokit…</Text>
      </View>
    );
  }
  if (!s.banner) return null;
  return (
    <SafeAreaView pointerEvents="box-none" style={{ position: 'absolute', top: 0, left: 0, right: 0, zIndex: 1500, elevation: 1500 }}>
      <View pointerEvents="box-none" style={{ paddingTop: (Platform.OS === 'android' ? SYS_INSETS.top : 0) + 8, paddingHorizontal: 12 }}>
        <View style={{ flexDirection: 'row', alignItems: 'center', backgroundColor: '#0B3B2A', borderRadius: 14, paddingLeft: 14, paddingRight: 6, paddingVertical: 6, ...SH_CARD }}>
          <Ionicons name="sparkles-outline" size={16} color="#A7F3D0" />
          <Text style={{ flex: 1, color: '#fff', fontSize: 13.5, fontWeight: '600', marginLeft: 8 }} numberOfLines={1}>Nouvelle version prête</Text>
          <TouchableOpacity accessibilityRole="button" accessibilityLabel="Mettre à jour Assokit maintenant" onPress={() => { ota.applyFromBanner(); }}
            activeOpacity={0.85} style={{ backgroundColor: '#10B981', borderRadius: 10, paddingVertical: 8, paddingHorizontal: 12 }}>
            <Text style={{ color: '#fff', fontSize: 13, fontWeight: '800' }}>Mettre à jour</Text>
          </TouchableOpacity>
          <TouchableOpacity accessibilityRole="button" accessibilityLabel="Plus tard" onPress={() => ota.dismissBanner()} hitSlop={8}
            style={{ paddingHorizontal: 8, paddingVertical: 8 }}>
            <Ionicons name="close" size={18} color="#CDEFE0" />
          </TouchableOpacity>
        </View>
      </View>
    </SafeAreaView>
  );
}

/* ================================================================== */
/*  ACCUEIL NATIF (KPIs premium)                                       */
/* ================================================================== */
function NativeHome({ data, loading, onRefresh, onGoto, profile, error, onQuick, onNotifs, notifCount, quickActions, showMail, onMail }) {
  const k = (data && data.kpis) || {};
  const trial = orgTrialInfo(data);
  const isTpe = profile === 'tpe';
  const still = useReducedMotion();

  // Quatre indicateurs, grille 2×2 (maquette : libellé capitales, valeur XXL, sous-titre).
  // `raw` + `fmt` alimentent le compteur animé ; `fmt` est figé sur la valeur cible.
  // Droits du rôle (api/app-dashboard.php) : sans droit finances (can_view_finances) ou facturation
  // (can_access_billing), les montants arrivent à null, et les adhérents aussi pour un suiveur.
  // Une carte à null n'est pas affichée (elle montrait « 0 € ») : la suivante de la liste prend sa
  // place, pour garder la grille pleine. Clé absente (ancien serveur) : la carte reste, comme avant.
  const today = (data && data.today) || [];
  const isFollowerHome = !!data && data.role === 'follower' && !data.is_founder;
  // Fondateur ou super-admin sans association (has_org false) : ni chiffres ni raccourcis d'une
  // association « org 0 », seulement ses notifications ; l'Espace Fondateur est dans « Plus ».
  const noOrgHome = !!data && data.has_org === false && data.profile !== 'mairie';
  const finOk = !!data && data.can_view_finances !== false && k.budget_used !== null;
  const billOk = !!data && data.can_access_billing !== false && k.impayes !== null;
  const has = (v) => v !== null;
  const nEv = k.evenements ?? 0;
  const evSub = nEv + ' événement' + (nEv > 1 ? 's' : '') + ' à venir';
  const card = {
    budget: { label: 'Budget engagé', raw: k.budget_used, fmt: euroFormatter(k.budget_used), sub: 'sur ' + fmtEuro(k.budget_planned) + ' prévus', tone: BRAND, path: '/projets' },
    // k.impayes = factures ÉCHUES non payées (api/app-dashboard.php) : « En retard », le même
    // chiffre que « dont … en retard » de l'écran Factures, dont « À encaisser » compte aussi les non échues.
    retard: { label: 'En retard', raw: k.impayes, fmt: euroFormatter(k.impayes), sub: 'échues, à recouvrer', tone: '#B45309', path: '/mon-asso-factures' },
    encaisse: { label: 'Encaissé ' + new Date().getFullYear(), raw: k.ca_paid, fmt: euroFormatter(k.ca_paid), sub: (k.factures ?? 0) + ' facture' + ((k.factures ?? 0) > 1 ? 's' : ''), tone: BRAND, path: '/mon-asso-factures' },
    clients: { label: 'Clients', raw: k.clients, fmt: intFormatter(), sub: 'au total', tone: INK, path: '/mon-asso-clients' },
    devis: { label: 'Devis en cours', raw: k.devis_encours, fmt: intFormatter(), sub: 'à relancer', tone: INK, path: '/mon-asso-devis' },
    adherents: { label: isTpe ? 'Équipe' : 'Adhérents', raw: k.membres, fmt: intFormatter(), sub: isTpe ? 'comptes actifs' : (k.membres_nouveaux > 0 ? '+' + k.membres_nouveaux + ' en 30 j' : 'actifs'), tone: INK, path: isTpe ? null : '/adherents' },
    projets: { label: isFollowerHome ? 'Projets suivis' : 'Projets actifs', raw: k.projets_actifs, fmt: intFormatter(), sub: evSub, tone: INK, path: '/projets' },
    evenements: { label: 'Événements', raw: k.evenements, fmt: intFormatter(), sub: 'à venir', tone: INK, path: '/agenda' },
    notifs: { label: 'Notifications', raw: notifCount || 0, fmt: intFormatter(), sub: (notifCount || 0) > 1 ? 'non lues' : 'non lue', tone: INK, notifs: true },
    today: { label: 'Aujourd’hui', raw: today.length, fmt: intFormatter(), sub: today.length > 0 ? 'au programme' : 'rien de prévu', tone: INK, path: '/agenda' },
  };
  const order = isTpe
    ? [billOk && has(k.ca_paid) && card.encaisse, billOk && card.retard, billOk && has(k.clients) && card.clients, billOk && has(k.devis_encours) && card.devis,
       has(k.membres) && card.adherents, card.evenements, card.projets, card.notifs]
    : [finOk && card.budget, billOk && card.retard, has(k.membres) && !isFollowerHome && card.adherents, card.projets,
       card.evenements, card.notifs, card.today];
  const cards = noOrgHome ? [card.notifs] : order.filter(Boolean).slice(0, 4);
  // La carte Événements affichée à part : « Projets actifs » n'a plus à répéter leur nombre
  if (cards.indexOf(card.evenements) !== -1) card.projets.sub = 'en cours';
  // Suiveur : pas de messagerie interne (raccourci « Messages » masqué, comme le menu du site).
  // Sans droit Facturation (can_access_billing false) : pas de raccourci vers un écran verrouillé.
  const BILL_PATHS = ['/mon-asso-factures', '/mon-asso-devis', '/mon-asso-clients', '/mon-asso-stats'];
  const keepShortcut = (s) => !(s.path === '/messages' && isFollowerHome)
    && !(BILL_PATHS.indexOf(s.path) !== -1 && data && data.can_access_billing === false);
  let shortcuts = (isTpe ? SHORTCUTS_TPE : SHORTCUTS_ASSO).filter(keepShortcut);
  if (!shortcuts.length) shortcuts = SHORTCUTS_ASSO.filter((s) => s.path !== '/projets' && keepShortcut(s));
  if (noOrgHome) shortcuts = [];
  const actions = (quickActions || []).slice(0, 4);

  return (
    <View style={styles.homeWrap}>
      <ScrollView
        style={styles.homeScroll}
        contentContainerStyle={styles.homeContent}
        showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}
      >
        {/* ── En-tête dégradé (maquette : #0B3B2A → #0E7A5A → #12B886, 140°) ── */}
        <LinearGradient colors={HEAD_GRAD} locations={HEAD_STOPS} start={{ x: 0, y: 0 }} end={{ x: 0.85, y: 1 }} style={styles.fgHead}>
          <View style={styles.fgHeadOrb} pointerEvents="none" />
          <View style={styles.fgOrgRow}>
            <View style={styles.fgOrgLogo}>
              {data && data.org_logo ? (
                <Image source={{ uri: data.org_logo }} style={styles.fgOrgLogoImg} resizeMode="contain" />
              ) : (
                <Text style={styles.fgOrgLogoTxt}>{((data && data.org_initials) || '·').slice(0, 1)}</Text>
              )}
            </View>
            <View style={{ flex: 1, minWidth: 0 }}>
              <Text style={styles.fgOrgName} numberOfLines={1}>{(data && data.org_name) || (noOrgHome ? 'Assokit' : ' ')}</Text>
              <Text style={styles.fgOrgSub} numberOfLines={1}>{noOrgHome ? 'Aucune association rattachée' : isTpe ? 'Entreprise' : 'Association'}</Text>
            </View>
            <TouchableOpacity accessibilityRole="button" accessibilityLabel={'Notifications' + (notifCount > 0 ? ', ' + notifCount + ' non lues' : '')}
              style={styles.fgBell} activeOpacity={0.8} onPress={onNotifs}>
              <Ionicons name="notifications-outline" size={21} color="#fff" />
              {notifCount > 0 ? <View style={styles.fgBellDot} /> : null}
            </TouchableOpacity>
          </View>
          <FadeUp still={still} delay={60}>
            <Text style={styles.fgHello} numberOfLines={1}>
              {greeting()}{data && data.first_name ? ' ' + data.first_name : ''} 👋
            </Text>
          </FadeUp>
          <FadeUp still={still} delay={140}>
            <Text style={styles.fgHeadLine} numberOfLines={2}>{(data && data.head_line) || ' '}</Text>
          </FadeUp>
          {trial ? (
            <View style={styles.fgTrialPill} accessible accessibilityLabel={trial.text}>
              <Ionicons name={trial.expired ? 'alert-circle-outline' : 'hourglass-outline'} size={13} color="#FDE68A" />
              <Text style={styles.fgTrialTxt} numberOfLines={1}>{trial.text}</Text>
            </View>
          ) : null}
          {/* Accès limité (formule Démarrage, api/app-dashboard.php) : information neutre, sans bouton
              ni prix (règle 3.1.1 d'Apple), aussi sur iPhone */}
          {data && data.plan_readonly === true ? (
            <View style={[styles.fgTrialPill, { borderRadius: 12 }]} accessible accessibilityLabel={data.plan_readonly_message || 'Accès limité'}>
              <Ionicons name="lock-closed-outline" size={13} color="#FDE68A" />
              <Text style={[styles.fgTrialTxt, { fontWeight: '600' }]} numberOfLines={3}>{data.plan_readonly_message || 'Votre espace est en accès limité : vos données restent consultables et exportables.'}</Text>
            </View>
          ) : null}
        </LinearGradient>

        {!data ? (
          error ? (
            <View style={styles.homeLoader}>
              <Ionicons name="cloud-offline-outline" size={40} color={MUTE} />
              <Text style={styles.homeLoaderTxt}>Connexion impossible. Vérifiez votre réseau.</Text>
              <TouchableOpacity
                accessibilityRole="button"
                accessibilityLabel="Réessayer le chargement"
                onPress={onRefresh}
                activeOpacity={0.85}
                style={{ marginTop: 14, backgroundColor: BRAND, paddingHorizontal: 22, paddingVertical: 11, borderRadius: 12 }}
              >
                <Text style={{ color: '#fff', fontWeight: '700', fontSize: 14 }}>Réessayer</Text>
              </TouchableOpacity>
            </View>
          ) : (
            /* Squelette au gabarit réel : l'écran se met en place au lieu d'apparaître d'un bloc. */
            <View>
              <View style={styles.fgKpiGrid}>
                {[0, 1].map((r) => (
                  <View key={r} style={styles.fgKpiRow}>
                    {[0, 1].map((c) => (
                      <View key={c} style={styles.fgKpi}>
                        <Skeleton still={still} style={{ width: 74, height: 8 }} />
                        <Skeleton still={still} style={{ width: 104, height: 22, marginTop: 4 }} />
                        <Skeleton still={still} style={{ width: 88, height: 9, marginTop: 4 }} />
                      </View>
                    ))}
                  </View>
                ))}
              </View>
              <Text style={styles.fgSection}>Actions rapides</Text>
              <View style={styles.fgActions}>
                {[0, 1, 2, 3].map((i) => (
                  <View key={i} style={styles.fgAction}>
                    <Skeleton still={still} style={{ width: 36, height: 36, borderRadius: R_CHIP }} />
                    <Skeleton still={still} style={{ width: 46, height: 8 }} />
                  </View>
                ))}
              </View>
              <Text style={styles.fgSection}>Aujourd'hui</Text>
              <View style={styles.fgCard}>
                {[0, 1, 2].map((i) => (
                  <View key={i} style={[styles.fgTodayRow, i > 0 ? styles.fgSep : null]}>
                    <Skeleton still={still} style={{ width: 3, height: 34, borderRadius: 2 }} />
                    <Skeleton still={still} style={{ width: 34, height: 9 }} />
                    <View style={{ flex: 1 }}>
                      <Skeleton still={still} style={{ width: '72%', height: 11 }} />
                      <Skeleton still={still} style={{ width: '48%', height: 9, marginTop: 6 }} />
                    </View>
                  </View>
                ))}
              </View>
            </View>
          )
        ) : (
          <>
            {/* ── KPI 2×2, chevauchant l'en-tête de 28 px. Chaque carte arrive
                   en décalé et son chiffre monte depuis zéro. ── */}
            <View style={styles.fgKpiGrid}>
              {[0, 2].filter((start) => cards.length > start).map((start) => (
                <View key={start} style={styles.fgKpiRow}>
                  {cards.slice(start, start + 2).map((c, j) => (
                    <FadeUp key={c.label} still={still} delay={180 + (start + j) * 70} style={{ flex: 1 }}>
                      {/* wrapStyle flex:1 : la chaîne FadeUp → Tap → carte reste étirable,
                          sinon deux cartes voisines n'auraient plus la même hauteur. */}
                      <Tap accessibilityRole={c.path || c.notifs ? 'button' : 'text'} accessibilityLabel={c.label + ' : ' + c.fmt(c.raw)}
                        wrapStyle={{ flex: 1 }} style={styles.fgKpi} disabled={!c.path && !c.notifs}
                        onPress={c.notifs ? onNotifs : c.path ? () => onGoto(c.path) : undefined}>
                        <Text style={styles.fgKpiLbl} numberOfLines={1}>{c.label.toUpperCase()}</Text>
                        <CountUp still={still} value={c.raw} format={c.fmt} style={[styles.fgKpiVal, { color: c.tone }]}
                          numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7} />
                        <Text style={styles.fgKpiSub} numberOfLines={1}>{c.sub}</Text>
                      </Tap>
                    </FadeUp>
                  ))}
                </View>
              ))}
            </View>

            {showMail ? (
              <FadeUp still={still} delay={400}>
                <Tap accessibilityRole="button" scale={0.97} style={styles.fgMail} onPress={onMail}
                  accessibilityLabel={'Boîte mail' + (data.mail_prio > 0 ? ', ' + data.mail_prio + ' prioritaires' : '') + (data.mail_unread > 0 ? ', ' + data.mail_unread + ' non lus' : '')}>
                  <View style={styles.fgMailIc}>
                    <Ionicons name="mail-unread" size={21} color={BRAND} />
                    {data.mail_unread > 0 ? <View style={styles.fgMailDot}><Text style={styles.fgMailDotTxt}>{data.mail_unread > 99 ? '99+' : data.mail_unread}</Text></View> : null}
                  </View>
                  <View style={{ flex: 1, minWidth: 0 }}>
                    <Text style={styles.fgMailTitle}>Boîte mail</Text>
                    <Text style={styles.fgMailSub} numberOfLines={1}>
                      {data.mail_connected === false ? 'Reliez la boîte Gmail de l’association'
                        : data.mail_prio > 0 ? '⚡ ' + data.mail_prio + ' à traiter en priorité' + (data.mail_unread > 0 ? ' · ' + data.mail_unread + ' non lu' + (data.mail_unread > 1 ? 's' : '') : '')
                        : data.mail_unread > 0 ? data.mail_unread + ' e-mail' + (data.mail_unread > 1 ? 's' : '') + ' non lu' + (data.mail_unread > 1 ? 's' : '') + ' · réponse avec l’IA'
                        : 'Tout est lu · réponse avec l’IA'}
                    </Text>
                  </View>
                  {data.mail_prio > 0 ? <View style={styles.fgMailPrio}><Text style={styles.fgMailPrioTxt}>Urgent</Text></View> : null}
                  <Ionicons name="chevron-forward" size={18} color={INK_3} />
                </Tap>
              </FadeUp>
            ) : null}

            {actions.length > 0 && (
              <>
                <Text style={styles.fgSection}>Actions rapides</Text>
                <View style={styles.fgActions}>
                  {actions.map((a, i) => {
                    const t = TINTS[a.color] || TINTS[BRAND];
                    return (
                      <FadeUp key={a.label} still={still} delay={420 + i * 60} style={{ flex: 1 }}>
                        <Tap accessibilityRole="button" accessibilityLabel={a.label} scale={0.93}
                          wrapStyle={{ flex: 1 }} style={styles.fgAction} onPress={() => onQuick(a)}>
                          <View style={[styles.fgActionIc, { backgroundColor: t.bg }]}>
                            <Ionicons name={a.icon} size={20} color={t.fg} />
                          </View>
                          <Text style={[styles.fgActionTxt, { color: t.fg }]} numberOfLines={1}>{a.short || a.label}</Text>
                        </Tap>
                      </FadeUp>
                    );
                  })}
                </View>
              </>
            )}

            {today.length > 0 && (
              <>
                <Text style={styles.fgSection}>Aujourd'hui</Text>
                <FadeUp still={still} delay={620}>
                  <View style={styles.fgCard}>
                    {today.map((t, i) => (
                      <View key={t.kind + t.id} style={[styles.fgTodayRow, i > 0 ? styles.fgSep : null]}>
                        <View style={[styles.fgTodayBar, { backgroundColor: t.color }]} />
                        <Text style={styles.fgTodayTime}>{t.time}</Text>
                        <View style={{ flex: 1, minWidth: 0 }}>
                          <Text style={styles.fgTodayTitle} numberOfLines={1}>{t.title}</Text>
                          {!!t.sub && <Text style={styles.fgTodaySub} numberOfLines={1}>{t.sub}</Text>}
                        </View>
                      </View>
                    ))}
                  </View>
                </FadeUp>
              </>
            )}

            {noOrgHome ? (
              <Text style={[styles.dMuted, { paddingHorizontal: 20, marginTop: 18, lineHeight: 20 }]}>
                Aucune association n’est rattachée à ce compte. L’Espace Fondateur, vos paramètres et le support sont dans l’onglet « Plus ».
              </Text>
            ) : null}

            {shortcuts.length > 0 && (
              <>
                <Text style={styles.fgSection}>Accès rapide</Text>
                <FadeUp still={still} delay={700}>
                  <View style={styles.fgCard}>
                    {shortcuts.map((s, i) => (
                      <Tap accessibilityRole="button" accessibilityLabel={s.label} key={s.label} scale={0.985}
                        style={[styles.fgLinkRow, i > 0 ? styles.fgSep : null]} onPress={() => onGoto(s.path)}>
                        <View style={styles.fgLinkIc}><Ionicons name={s.icon} size={18} color={BRAND} /></View>
                        <Text style={styles.fgLinkTxt}>{s.label}</Text>
                        <Ionicons name="chevron-forward" size={16} color={INK_3} />
                      </Tap>
                    ))}
                  </View>
                </FadeUp>
              </>
            )}

            {!noOrgHome && (
              <FadeUp still={still} delay={760}>
                <Tap accessibilityRole="button" accessibilityLabel="Ouvrir le tableau de bord complet"
                  style={styles.fgPrimary} onPress={() => onGoto('/dashboard')}>
                  <Ionicons name="grid-outline" size={18} color="#fff" />
                  <Text style={styles.fgPrimaryTxt}>Tableau de bord complet</Text>
                </Tap>
              </FadeUp>
            )}
          </>
        )}
      </ScrollView>
    </View>
  );
}

/* ================================================================== */
/*  ESPACE COLLECTIVITÉ (agent d'une mairie, d'un département…)        */
/* ================================================================== */
/* api/app-dashboard.php renvoie profile « mairie » et mairie { name, type, web_path, message, open }
   pour un agent sans association : l'appli n'a pas d'espace collectivité natif et les écrans
   d'association lui sont fermés (403 'mairie_space'). Écran dédié : la collectivité, le message
   du serveur et, si l'espace est ouvert, le lien vers le site (WebView). Le compte personnel
   (modification, mot de passe, suppression) et la déconnexion restent natifs. */
const MAIRIE_TYPES = { mairie: 'Mairie', departement: 'Département', region: 'Région', drac: 'DRAC', caf: 'CAF', federation: 'Fédération', autre: 'Collectivité' };

function NativeMairieHome({ data, loading, onRefresh, onOpenSpace, onAccount, onNotifs, notifCount, onLogout }) {
  const m = (data && data.mairie) || {};
  const open = m.open !== false;   // clé absente : espace ouvert (le serveur n'envoyait alors que les ouverts)
  const still = useReducedMotion();
  return (
    <View style={styles.homeWrap}>
      <ScrollView style={styles.homeScroll} contentContainerStyle={{ paddingBottom: 40 }} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        <LinearGradient colors={HEAD_GRAD} locations={HEAD_STOPS} start={{ x: 0, y: 0 }} end={{ x: 0.85, y: 1 }} style={styles.fgHead}>
          <View style={styles.fgHeadOrb} pointerEvents="none" />
          <View style={styles.fgOrgRow}>
            <View style={styles.fgOrgLogo}><Ionicons name="business" size={19} color="#fff" /></View>
            <View style={{ flex: 1, minWidth: 0 }}>
              <Text style={styles.fgOrgName} numberOfLines={1}>{m.name || 'Votre collectivité'}</Text>
              <Text style={styles.fgOrgSub} numberOfLines={1}>{(MAIRIE_TYPES[m.type] || 'Collectivité') + ' · espace collectivité'}</Text>
            </View>
            <TouchableOpacity accessibilityRole="button" accessibilityLabel={'Notifications' + (notifCount > 0 ? ', ' + notifCount + ' non lues' : '')}
              style={styles.fgBell} activeOpacity={0.8} onPress={onNotifs}>
              <Ionicons name="notifications-outline" size={21} color="#fff" />
              {notifCount > 0 ? <View style={styles.fgBellDot} /> : null}
            </TouchableOpacity>
          </View>
          <FadeUp still={still} delay={60}>
            <Text style={styles.fgHello} numberOfLines={1}>{greeting()}{data && data.first_name ? ' ' + data.first_name : ''} 👋</Text>
          </FadeUp>
          <FadeUp still={still} delay={140}>
            <Text style={styles.fgHeadLine} numberOfLines={2}>{(data && data.head_line) || ' '}</Text>
          </FadeUp>
        </LinearGradient>

        <FadeUp still={still} delay={200}>
          <View style={[styles.fgCard, styles.mairieCard]} accessible={!open} accessibilityRole={!open ? 'alert' : undefined}>
            <View style={[styles.mairieIc, { backgroundColor: open ? '#ECFDF5' : '#FEF3C7' }]}>
              <Ionicons name={open ? 'globe-outline' : 'pause-circle-outline'} size={22} color={open ? BRAND : '#B45309'} />
            </View>
            <Text style={styles.mairieTitle}>{open ? 'Espace collectivité' : 'Espace indisponible'}</Text>
            <Text style={styles.mairieMsg}>{m.message || (open
              ? 'L’espace collectivité (associations suivies, messagerie, quota) est disponible sur le site.'
              : 'L’espace de votre collectivité n’est pas accessible pour le moment.')}</Text>
            {open ? (
              <Tap accessibilityRole="button" accessibilityLabel="Ouvrir l’espace collectivité" style={[styles.fgPrimary, { marginHorizontal: 0, marginTop: 16 }]}
                onPress={() => onOpenSpace(m.web_path || '/mairie-dashboard')}>
                <Ionicons name="open-outline" size={18} color="#fff" />
                <Text style={styles.fgPrimaryTxt}>Ouvrir l’espace collectivité</Text>
              </Tap>
            ) : null}
          </View>
        </FadeUp>

        <Text style={styles.fgSection}>Mon compte</Text>
        <View style={styles.fgCard}>
          <Tap accessibilityRole="button" accessibilityLabel="Mon compte et sécurité" scale={0.985} style={styles.fgLinkRow} onPress={onAccount}>
            <View style={styles.fgLinkIc}><Ionicons name="person-circle-outline" size={18} color={BRAND} /></View>
            <Text style={styles.fgLinkTxt}>Mon compte et sécurité</Text>
            <Ionicons name="chevron-forward" size={16} color={INK_3} />
          </Tap>
        </View>
        <View style={{ marginHorizontal: 20, marginTop: 16 }}>
          <TouchableOpacity accessibilityRole="button" style={styles.logoutBtn} activeOpacity={0.85} onPress={onLogout}>
            <Ionicons name="log-out-outline" size={19} color="#DC2626" />
            <Text style={styles.logoutTxt}>Se déconnecter</Text>
          </TouchableOpacity>
        </View>
      </ScrollView>
    </View>
  );
}

/* ================================================================== */
/*  PROJETS (liste native)                                             */
/* ================================================================== */
// Chargement de liste : si ça reste bloqué (échec réseau), propose « Réessayer » après 4 s.
function ListLoader({ onRefresh }) {
  const [showRetry, setShowRetry] = useState(false);
  useEffect(() => { const t = setTimeout(() => setShowRetry(true), 4000); return () => clearTimeout(t); }, []);
  return (
    <View style={styles.homeLoader}>
      <ActivityIndicator size="large" color={BRAND} />
      <Text style={styles.homeLoaderTxt}>{showRetry ? 'Connexion lente…' : 'Chargement…'}</Text>
      {showRetry && onRefresh ? (
        <TouchableOpacity accessibilityRole="button" accessibilityLabel="Réessayer" onPress={onRefresh} activeOpacity={0.85}
          style={{ marginTop: 16, backgroundColor: BRAND, paddingHorizontal: 22, paddingVertical: 11, borderRadius: 12 }}>
          <Text style={{ color: '#fff', fontWeight: '700', fontSize: 14 }}>Réessayer</Text>
        </TouchableOpacity>
      ) : null}
    </View>
  );
}

function NativeProjects({ data, loading, onRefresh, onOpen, onNew, onBack }) {
  const projects = (data && data.projects) || [];
  return (
    <View style={styles.projWrap}>
      <View style={styles.projHeader}>
        {onBack && <TouchableOpacity accessibilityRole="button" accessibilityLabel="Retour" onPress={onBack} style={styles.projBack} hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}><Ionicons name="chevron-back" size={26} color={INK} /></TouchableOpacity>}
        <View style={{ flex: 1 }}>
          <Text style={styles.projTitle}>Projets</Text>
          <Text style={styles.projSub}>{projects.length} projet{projects.length > 1 ? 's' : ''}</Text>
        </View>
        <TouchableOpacity accessibilityRole="button" style={[styles.projNewBtn, !onNew && { display: 'none' }]} onPress={onNew} activeOpacity={0.85}>
          <Ionicons name="add" size={19} color="#fff" />
          <Text style={styles.projNewTxt}>Nouveau</Text>
        </TouchableOpacity>
      </View>
      {!data ? (
        <ListLoader onRefresh={onRefresh} />
      ) : projects.length === 0 ? (
        <View style={styles.emptyBox}>
          <Ionicons name="folder-open-outline" size={44} color="#CBD5D1" />
          <Text style={styles.emptyTxt}>Aucun projet</Text>
          <TouchableOpacity accessibilityRole="button" style={[styles.emptyBtn, !onNew && { display: 'none' }]} onPress={onNew} activeOpacity={0.85}>
            <Text style={styles.emptyBtnTxt}>Créer un projet</Text>
          </TouchableOpacity>
        </View>
      ) : (
        <ScrollView
          contentContainerStyle={{ paddingHorizontal: 16, paddingBottom: 20 }}
          showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}
        >
          {projects.map((p) => {
            const sm = STATUS_META[p.status] || STATUS_META.active;
            const pct = Math.max(0, Math.min(100, p.progress || 0));
            return (
              <TouchableOpacity accessibilityRole="button" key={p.id} style={styles.projCard} activeOpacity={0.85} onPress={() => onOpen(p.id)}>
                <View style={[styles.projAccent, { backgroundColor: sm.color }]} />
                <View style={styles.projCardTop}>
                  <View style={{ flex: 1, paddingRight: 10 }}>
                    <Text style={styles.projName} numberOfLines={1}>{p.name}</Text>
                    <Text style={styles.projFolder} numberOfLines={1}>{p.folder}</Text>
                  </View>
                  <View style={[styles.projChip, { backgroundColor: sm.bg }]}>
                    <Text style={[styles.projChipTxt, { color: sm.color }]}>{sm.label}</Text>
                  </View>
                </View>
                <View style={styles.progRow}>
                  <View style={styles.progTrack}>
                    <View style={[styles.progFill, { width: pct + '%', backgroundColor: sm.color }]} />
                  </View>
                  <Text style={styles.progTxt}>{pct}%</Text>
                </View>
              </TouchableOpacity>
            );
          })}
        </ScrollView>
      )}
    </View>
  );
}

/* ================================================================== */
/*  MEMBRES / CLIENTS (liste native)                                   */
/* ================================================================== */
function NativePeople({ mode, data, loading, onRefresh, onOpen, onNew, onBack }) {
  const isClients = mode === 'clients';
  const [q, setQ] = useState('');
  if (data && data.allowed === false) return <GatedScreen title={isClients ? 'Clients' : 'Membres'} message={data.message} onBack={onBack} />;
  const all = data ? (isClients ? (data.clients || []) : (data.members || [])) : null;
  const title = isClients ? 'Clients' : 'Membres';
  const newLabel = isClients ? 'Nouveau' : 'Inviter';
  // Recherche locale (nom, e-mail, ville) : la liste des adhérents arrive désormais complète,
  // sans la limite de 500 qui cachait la fin de l'alphabet des grandes associations.
  const needle = q.trim().toLowerCase();
  const list = all && needle
    ? all.filter((p) => [p.name, p.email, p.city].some((v) => String(v || '').toLowerCase().indexOf(needle) !== -1))
    : all;
  const count = all ? (!isClients && Number.isFinite(Number(data.total)) && data.total !== null ? Number(data.total) : all.length) : 0;

  return (
    <View style={styles.projWrap}>
      <View style={styles.projHeader}>
        {onBack && <TouchableOpacity accessibilityRole="button" accessibilityLabel="Retour" onPress={onBack} style={styles.projBack} hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}><Ionicons name="chevron-back" size={26} color={INK} /></TouchableOpacity>}
        <View style={{ flex: 1 }}>
          <Text style={styles.projTitle}>{title}</Text>
          <Text style={styles.projSub}>{count} {count > 1 ? title.toLowerCase() : title.toLowerCase().replace(/s$/, '')}</Text>
        </View>
        <TouchableOpacity accessibilityRole="button" style={[styles.projNewBtn, !onNew && { display: 'none' }]} onPress={onNew} activeOpacity={0.85}>
          <Ionicons name={isClients ? 'add' : 'person-add'} size={18} color="#fff" />
          <Text style={styles.projNewTxt}>{newLabel}</Text>
        </TouchableOpacity>
      </View>
      {all && all.length > 8 ? (
        <View style={[mailStyles.searchBox, { marginHorizontal: 16, marginTop: 0 }]}>
          <Ionicons name="search" size={16} color={INK_3} />
          <TextInput style={mailStyles.searchInput} value={q} onChangeText={setQ} placeholder={isClients ? 'Rechercher un client' : 'Rechercher un membre'}
            placeholderTextColor={INK_3} returnKeyType="search" autoCorrect={false} accessibilityLabel={isClients ? 'Rechercher un client' : 'Rechercher un membre'} />
          {q ? (
            <TouchableOpacity accessibilityRole="button" accessibilityLabel="Effacer la recherche" onPress={() => setQ('')} hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}>
              <Ionicons name="close-circle" size={18} color="#CBD5D1" />
            </TouchableOpacity>
          ) : null}
        </View>
      ) : null}
      {!list ? (
        <ListLoader onRefresh={onRefresh} />
      ) : list.length === 0 && needle ? (
        <View style={styles.emptyBox}>
          <Ionicons name="search-outline" size={40} color="#CBD5D1" />
          <Text style={styles.emptyTxt}>Aucun résultat pour « {q.trim()} »</Text>
        </View>
      ) : list.length === 0 ? (
        <View style={styles.emptyBox}>
          <Ionicons name={isClients ? 'briefcase-outline' : 'people-outline'} size={44} color="#CBD5D1" />
          <Text style={styles.emptyTxt}>{isClients ? 'Aucun client' : 'Aucun membre'}</Text>
          <TouchableOpacity accessibilityRole="button" style={[styles.emptyBtn, !onNew && { display: 'none' }]} onPress={onNew} activeOpacity={0.85}>
            <Text style={styles.emptyBtnTxt}>{isClients ? 'Ajouter un client' : 'Inviter un membre'}</Text>
          </TouchableOpacity>
        </View>
      ) : (
        <ScrollView
          contentContainerStyle={{ paddingHorizontal: 16, paddingBottom: 20 }}
          showsVerticalScrollIndicator={false}
          keyboardShouldPersistTaps="handled"
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}
        >
          {list.map((p) => (
            <TouchableOpacity accessibilityRole="button" key={p.id} style={styles.personCard} activeOpacity={0.85} onPress={() => onOpen(p.id)}>
              <View style={[styles.personAvatar, { backgroundColor: (p.color || BRAND) }]}>
                <Text style={styles.personAvatarTxt}>{p.initials}</Text>
              </View>
              <View style={{ flex: 1, paddingRight: 8 }}>
                <Text style={styles.personName} numberOfLines={1}>{p.name}</Text>
                <Text style={styles.personSub} numberOfLines={1}>
                  {isClients ? (p.city || p.email || '—') : (p.email || '—')}
                </Text>
              </View>
              {isClients ? (
                <Text style={styles.personRight}>{fmtEuro(p.total_paid)}</Text>
              ) : (
                <View style={styles.personBadges}>
                  <View style={[styles.roleChip, { backgroundColor: '#EEF2F6' }]}>
                    <Text style={styles.roleChipTxt}>{p.role_label}</Text>
                  </View>
                  <View style={[styles.dot, { backgroundColor: p.up_to_date ? '#10B981' : '#F59E0B' }]} />
                </View>
              )}
            </TouchableOpacity>
          ))}
        </ScrollView>
      )}
    </View>
  );
}

/* ================================================================== */
/*  FACTURES (liste native)                                            */
/* ================================================================== */
function NativeInvoices({ data, loading, onRefresh, onOpen, onNew, onBack, aiText, aiLoading, onAnalyze, onMore, moreLoading, aiOff, aiLocked, onAiReport }) {
  if (data && data.allowed === false) return <GatedScreen title="Factures" message={data.message} onBack={onBack} />;
  const list = data ? (data.invoices || []) : null;
  // Totaux calculés par le serveur sur TOUTES les factures (data.totals) ; la somme de la
  // liste reste le repli d'un ancien serveur (liste alors limitée aux 200 plus récentes).
  const st = data && data.totals && typeof data.totals === 'object' ? data.totals : null;
  const t = st
    ? { total: Number(st.total) || 0, paid: Number(st.paid) || 0, pending: Number(st.pending) || 0, overdue: Number(st.overdue) || 0 }
    : (list || []).reduce((a, i) => {
      const v = i.amount || 0; a.total += v;
      if (i.status === 'paid') a.paid += v;
      else if (i.status === 'overdue') a.overdue += v;
      else if (i.status === 'pending') a.pending += v;
      return a;
    }, { total: 0, paid: 0, pending: 0, overdue: 0 });
  // « À encaisser » = en attente + en retard (comme « En attente » du hub web) ;
  // « En retard » = échues seules, le chiffre de la carte « En retard » de l'accueil.
  const unpaid = st && st.unpaid != null ? (Number(st.unpaid) || 0) : t.pending + t.overdue;
  const nb = data && Number.isFinite(Number(data.total_count)) && data.total_count !== null ? Number(data.total_count) : (list ? list.length : 0);
  return (
    <View style={styles.projWrap}>
      <View style={styles.projHeader}>
        {onBack && <TouchableOpacity accessibilityRole="button" accessibilityLabel="Retour" onPress={onBack} style={styles.projBack} hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}><Ionicons name="chevron-back" size={26} color={INK} /></TouchableOpacity>}
        <View style={{ flex: 1 }}>
          <Text style={styles.projTitle}>Factures</Text>
          <Text style={styles.projSub}>{nb} facture{nb > 1 ? 's' : ''}</Text>
        </View>
        <TouchableOpacity accessibilityRole="button" style={[styles.projNewBtn, !onNew && { display: 'none' }]} onPress={onNew} activeOpacity={0.85}>
          <Ionicons name="add" size={19} color="#fff" />
          <Text style={styles.projNewTxt}>Nouvelle</Text>
        </TouchableOpacity>
      </View>
      {!list ? (
        <ListLoader onRefresh={onRefresh} />
      ) : (
        <ScrollView
          contentContainerStyle={{ paddingHorizontal: 16, paddingBottom: 20 }}
          showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}
        >
          <View style={styles.miniKpiRow}>
            <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{fmtEuro(t.total)}</Text><Text style={styles.miniKpiLbl}>Total</Text></View>
            <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{fmtEuro(t.paid)}</Text><Text style={styles.miniKpiLbl}>Encaissé</Text></View>
            <View style={styles.miniKpi}><Text style={[styles.miniKpiVal, { color: unpaid > 0 ? '#B45309' : '#047857' }]}>{fmtEuro(unpaid)}</Text><Text style={styles.miniKpiLbl}>À encaisser</Text></View>
          </View>
          {t.overdue > 0 ? (
            <Text style={[styles.dMuted, { marginTop: -4, marginBottom: 12 }]}>dont {fmtEuro(t.overdue)} en retard (factures échues)</Text>
          ) : null}

          <View style={styles.aiCard}>
            <View style={styles.aiHead}><Ionicons name="sparkles" size={15} color="#7C3AED" /><Text style={styles.aiTitle}>Analyse IA</Text></View>
            {aiText ? <Text style={styles.aiTxt}>{aiText}</Text> : <Text style={styles.aiMuted}>Un conseil de trésorerie personnalisé sur vos factures.</Text>}
            {aiText ? <AiNote text={aiText} source="factures" onReport={onAiReport} style={{ marginTop: 6, marginBottom: 4 }} /> : null}
            {/* aiOff : l'utilisateur a refusé l'envoi à Anthropic (Plus › Paramètres › Fonctions IA)
                aiLocked : assistant IA non inclus dans la formule (kpi.plan_locked) : grisé, message neutre, sans demande d'accord IA */}
            <TouchableOpacity accessibilityRole="button" accessibilityLabel={aiLocked ? 'Non incluse dans votre formule' : undefined} accessibilityHint={!aiLocked && aiOff ? 'Fonctions IA désactivées' : undefined} style={[styles.aiBtn, aiLoading ? { opacity: 0.6 } : null, (aiLocked || aiOff) ? { opacity: 0.45 } : null]} activeOpacity={0.85} onPress={aiLocked ? () => planLockedAlert('Analyse IA') : (aiLoading ? undefined : onAnalyze)}>
              {aiLocked ? <Ionicons name="lock-closed-outline" size={15} color="#7C3AED" /> : aiLoading ? <ActivityIndicator size="small" color="#7C3AED" /> : <Ionicons name="sparkles" size={15} color="#7C3AED" />}
              <Text style={styles.aiBtnTxt}>{aiLocked ? 'Analyser via IA' : aiLoading ? 'Analyse…' : (aiOff ? 'IA désactivée' : (aiText ? 'Actualiser l\'analyse' : 'Analyser via IA'))}</Text>
            </TouchableOpacity>
          </View>

          {list.length === 0 ? (
            <View style={styles.emptyBox}>
              <Ionicons name="receipt-outline" size={44} color="#CBD5D1" />
              <Text style={styles.emptyTxt}>Aucune facture</Text>
              <TouchableOpacity accessibilityRole="button" style={[styles.emptyBtn, !onNew && { display: 'none' }]} onPress={onNew} activeOpacity={0.85}><Text style={styles.emptyBtnTxt}>Créer une facture</Text></TouchableOpacity>
            </View>
          ) : list.map((inv) => {
            const km = INV_KIND[inv.status_kind] || INV_KIND.wait;
            return (
              <TouchableOpacity accessibilityRole="button" key={inv.id} style={styles.invCard} activeOpacity={0.85} onPress={() => onOpen(inv.id)}>
                <View style={{ flex: 1, paddingRight: 10 }}>
                  <Text style={styles.invNum} numberOfLines={1}>{inv.number}</Text>
                  <Text style={styles.invClient} numberOfLines={1}>{inv.client || '—'}{inv.date ? '  ·  ' + inv.date : ''}</Text>
                </View>
                <View style={{ alignItems: 'flex-end' }}>
                  <Text style={styles.invAmount}>{fmtEuro(inv.amount)}</Text>
                  <View style={[styles.projChip, { backgroundColor: km.bg, marginTop: 5 }]}>
                    <Text style={[styles.projChipTxt, { color: km.color }]}>{inv.status_label}</Text>
                  </View>
                </View>
              </TouchableOpacity>
            );
          })}
          {data.has_more === true && onMore ? (
            <TouchableOpacity accessibilityRole="button" style={[styles.dWebBtn, moreLoading ? { opacity: 0.6 } : null]} activeOpacity={0.85}
              disabled={!!moreLoading} onPress={onMore}>
              {moreLoading ? <ActivityIndicator size="small" color={BRAND} /> : <Ionicons name="chevron-down" size={18} color={BRAND} />}
              <Text style={styles.dWebBtnTxt}>{moreLoading ? 'Chargement…' : 'Charger plus (' + list.length + ' sur ' + nb + ')'}</Text>
            </TouchableOpacity>
          ) : null}
        </ScrollView>
      )}
    </View>
  );
}

/* ================================================================== */
/*  FICHES DÉTAIL (natives)                                            */
/* ================================================================== */
function DetailHeader({ title, onBack, onAction, actionIcon, actionLabel }) {
  return (
    <View style={styles.dHeader}>
      <TouchableOpacity accessibilityRole="button" accessibilityLabel="Retour" onPress={onBack} style={styles.dBack} hitSlop={{ top: 12, bottom: 12, left: 12, right: 12 }} activeOpacity={0.7}>
        <Ionicons name="arrow-back" size={20} color={INK} />
      </TouchableOpacity>
      <Text style={styles.dTitle} numberOfLines={1}>{title}</Text>
      {onAction ? (
        <TouchableOpacity accessibilityRole="button" accessibilityLabel={actionLabel || 'Ajouter'} onPress={onAction} style={styles.dHeadAction} hitSlop={{ top: 12, bottom: 12, left: 12, right: 12 }} activeOpacity={0.8}>
          <Ionicons name={actionIcon || 'add'} size={22} color="#fff" />
        </TouchableOpacity>
      ) : (
        <View style={{ width: 34 }} />
      )}
    </View>
  );
}

// Écran verrouillé par le rôle (le serveur a répondu allowed:false — parité avec le site)
function GatedScreen({ title, message, onBack }) {
  return (
    <View style={styles.detailWrap}>
      {onBack ? <DetailHeader title={title} onBack={onBack} /> : null}
      <View style={styles.emptyBox}>
        <Ionicons name="lock-closed" size={40} color="#CBD5D1" />
        <Text style={styles.emptyTxt}>{message || 'Réservé aux administrateurs.'}</Text>
      </View>
    </View>
  );
}

// Chargement d'un écran : au-delà de LOAD_SLOW_MS, un message et « Réessayer » remplacent l'attente
// muette. `data` { ok:false } (échec ou délai dépassé) : l'écran d'erreur, jamais un spinner sans fin.
function DetailLoading({ title, onBack, onRetry, data }) {
  const [slow, setSlow] = useState(false);
  useEffect(() => { const t = setTimeout(() => setSlow(true), LOAD_SLOW_MS); return () => clearTimeout(t); }, []);
  if (data && typeof data === 'object' && data.ok === false) return <DetailError title={title} onBack={onBack} onRetry={onRetry} data={data} />;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title={title} onBack={onBack} />
      <View style={styles.homeLoader}>
        <ActivityIndicator size="large" color={BRAND} />
        {slow ? (
          <>
            <Text style={[styles.homeLoaderTxt, { textAlign: 'center', paddingHorizontal: 28 }]}>Le chargement prend plus de temps que prévu. Vérifiez votre connexion internet.</Text>
            {onRetry ? (
              <TouchableOpacity accessibilityRole="button" onPress={onRetry} activeOpacity={0.85}
                style={{ marginTop: 16, backgroundColor: BRAND, paddingHorizontal: 22, paddingVertical: 11, borderRadius: 12 }}>
                <Text style={{ color: '#fff', fontWeight: '700', fontSize: 14 }}>Réessayer</Text>
              </TouchableOpacity>
            ) : null}
          </>
        ) : null}
      </View>
    </View>
  );
}

// `data` : réponse { ok:false } de l'API. Un refus lié au rôle (error 'role' / 'forbidden',
// allowed:false) affiche le message du serveur, sans « Réessayer » : ce n'est pas le réseau.
function DetailError({ title, onBack, onRetry, data }) {
  const d = data && typeof data === 'object' ? data : {};
  const denied = d.allowed === false || d.error === 'role' || d.error === 'forbidden';
  const gone = d.error === 'not_found';
  const msg = typeof d.message === 'string' && d.message.trim() ? d.message.trim() : '';
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title={title} onBack={onBack} />
      <View style={styles.emptyBox}>
        <Ionicons name={denied ? 'lock-closed' : (gone ? 'search-outline' : 'cloud-offline-outline')} size={denied ? 40 : 44} color="#CBD5D1" />
        <Text style={styles.emptyTxt}>{denied ? (msg || 'Accès réservé.') : (gone ? (msg || 'Introuvable : cet élément a peut-être été supprimé.') : (msg || 'Chargement impossible. Vérifiez votre connexion.'))}</Text>
        {!denied && !gone && onRetry ? <TouchableOpacity accessibilityRole="button" style={styles.emptyBtn} onPress={onRetry} activeOpacity={0.85}><Text style={styles.emptyBtnTxt}>Réessayer</Text></TouchableOpacity> : null}
      </View>
    </View>
  );
}

/* Page du site qui ne charge pas (WebView onError / onHttpError 5xx) : écran natif, jamais la page
   d'erreur du navigateur ni un écran blanc. « Réessayer » recharge ; « Retour » rend la main à l'app. */
function NetErrorScreen({ kind, onRetry, onBack, backLabel }) {
  const t = netErrorTexts(kind);
  return (
    <View style={[styles.homeOverlay, { backgroundColor: CANVAS, alignItems: 'center', justifyContent: 'center', padding: 28 }]}
      accessibilityViewIsModal accessibilityLiveRegion="polite">
      <View style={{ width: 84, height: 84, borderRadius: 42, backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center', borderWidth: 1, borderColor: LINE, marginBottom: 18 }}>
        <Ionicons name={t.icon} size={40} color={MUTE} />
      </View>
      <Text accessibilityRole="header" style={{ fontSize: 19, fontWeight: '800', color: INK, textAlign: 'center', letterSpacing: -0.3 }}>{t.title}</Text>
      <Text style={{ fontSize: 14.5, color: MUTE, textAlign: 'center', lineHeight: 21, marginTop: 8, maxWidth: 360 }}>{t.text}</Text>
      <TouchableOpacity accessibilityRole="button" onPress={onRetry} activeOpacity={0.85}
        style={[{ marginTop: 22, backgroundColor: BRAND, paddingHorizontal: 28, paddingVertical: 13, borderRadius: R_BTN, flexDirection: 'row', alignItems: 'center', gap: 8 }, SH_BTN]}>
        <Ionicons name="refresh" size={18} color="#fff" />
        <Text style={{ color: '#fff', fontWeight: '700', fontSize: 15 }}>Réessayer</Text>
      </TouchableOpacity>
      {onBack ? (
        <TouchableOpacity accessibilityRole="button" onPress={onBack} activeOpacity={0.7} style={{ marginTop: 12, paddingHorizontal: 18, paddingVertical: 10 }}>
          <Text style={{ color: INK_2, fontWeight: '600', fontSize: 14.5 }}>{backLabel || 'Retour'}</Text>
        </TouchableOpacity>
      ) : null}
    </View>
  );
}

/* Mention et lien « Signaler cette réponse » sous un texte produit par l'IA. `light` : sur fond
   coloré (carte du cockpit). Sans `text` (rien d'affiché) ou sans `onReport`, seule la mention reste. */
function AiNote({ text, source, onReport, light, style }) {
  const c = light ? 'rgba(255,255,255,0.82)' : MUTE;
  const canReport = !!onReport && !!text;
  return (
    <View style={[{ flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', marginTop: 10 }, style]}>
      <Ionicons name="information-circle-outline" size={13} color={c} style={{ marginRight: 4 }} />
      <Text style={{ fontSize: 11.5, color: c, marginRight: 10 }}>{AI_NOTE}</Text>
      {canReport ? (
        <Text accessibilityRole="link" accessibilityHint="Envoie ce texte à l’équipe Assokit pour examen"
          onPress={() => onReport(source, aiReportExcerpt(text))} suppressHighlighting
          style={{ fontSize: 11.5, color: c, textDecorationLine: 'underline', fontWeight: '600', paddingVertical: 4 }}>Signaler cette réponse</Text>
      ) : null}
    </View>
  );
}

// Fenêtre « Signaler cette réponse » : motif facultatif, envoi, puis confirmation.
function AiReportSheet({ report, busy, done, onSend, onClose }) {
  const [reason, setReason] = useState('');
  useEffect(() => { if (report) setReason(''); }, [report]);
  const visible = !!report;
  return (
    <Modal visible={visible} transparent animationType="fade" onRequestClose={busy ? () => {} : onClose}>
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={{ flex: 1 }}>
        <Pressable style={styles.sheetBackdrop} onPress={busy ? undefined : onClose}>
          <Pressable style={[styles.sheet, sheetInset()]}>
            <View style={styles.sheetHandle} />
            <Text style={styles.sheetTitle}>Signaler cette réponse</Text>
            {done ? (
              <>
                <View style={{ flexDirection: 'row', alignItems: 'flex-start', gap: 10, paddingVertical: 8 }}>
                  <Ionicons name="checkmark-circle" size={22} color={BRAND} />
                  <Text style={{ flex: 1, fontSize: 14.5, color: INK, lineHeight: 21 }}>{done}</Text>
                </View>
                <TouchableOpacity accessibilityRole="button" style={[styles.dPrimaryBtn, { marginTop: 12 }]} onPress={onClose} activeOpacity={0.85}>
                  <Text style={styles.dPrimaryBtnTxt}>Fermer</Text>
                </TouchableOpacity>
              </>
            ) : (
              <>
                <Text style={{ fontSize: 13.5, color: MUTE, lineHeight: 19, marginBottom: 10 }}>
                  Le texte affiché est envoyé à l’équipe Assokit, qui l’examine (réponse fausse, inappropriée ou choquante).
                </Text>
                {report && report.text ? (
                  <View style={{ backgroundColor: SOFT, borderRadius: 12, padding: 10, maxHeight: 110, marginBottom: 10 }}>
                    <ScrollView><Text style={{ fontSize: 12.5, color: INK_2, lineHeight: 17 }}>{report.text}</Text></ScrollView>
                  </View>
                ) : null}
                <TextInput value={reason} onChangeText={setReason} maxLength={1000} multiline editable={!busy}
                  placeholder="Motif (facultatif) : ce qui ne va pas" placeholderTextColor={INK_3}
                  style={{ borderWidth: 1.5, borderColor: '#E5E7EB', borderRadius: 12, padding: 12, minHeight: 70, fontSize: 15, color: INK, textAlignVertical: 'top', backgroundColor: '#F9FAFB' }} />
                <TouchableOpacity accessibilityRole="button" style={[styles.dPrimaryBtn, { marginTop: 14 }, busy ? { opacity: 0.6 } : null]}
                  disabled={!!busy} onPress={() => onSend(reason)} activeOpacity={0.85}>
                  {busy ? <ActivityIndicator color="#fff" /> : <Ionicons name="flag-outline" size={18} color="#fff" />}
                  <Text style={styles.dPrimaryBtnTxt}>{busy ? 'Envoi…' : 'Envoyer le signalement'}</Text>
                </TouchableOpacity>
                <TouchableOpacity accessibilityRole="button" onPress={busy ? undefined : onClose} style={{ alignSelf: 'center', padding: 12 }} activeOpacity={0.7}>
                  <Text style={{ color: INK_2, fontWeight: '600', fontSize: 14.5 }}>Annuler</Text>
                </TouchableOpacity>
              </>
            )}
          </Pressable>
        </Pressable>
      </KeyboardAvoidingView>
    </Modal>
  );
}

function InfoRow({ icon, label, value, onPress }) {
  if (!value) return null;
  const Row = onPress ? TouchableOpacity : View;
  return (
    <Row style={styles.infoRow} onPress={onPress} activeOpacity={0.7}>
      <View style={styles.infoIcon}><Ionicons name={icon} size={18} color={BRAND} /></View>
      <View style={{ flex: 1 }}>
        <Text style={styles.infoLabel}>{label}</Text>
        <Text style={[styles.infoValue, onPress ? { color: BRAND } : null]}>{value}</Text>
      </View>
      {onPress ? <Ionicons name="chevron-forward" size={16} color="#CBD5D1" /> : null}
    </Row>
  );
}

/* Bloc de texte riche : carte + puces + paragraphes lisibles (au lieu d'un pavé) */
function DescBlock({ label, text, tint }) {
  const raw = String(text || '');
  const lines = raw.split(/\r?\n/).map((l) => l.trim()).filter(Boolean);
  const bulletCount = lines.filter((l) => /^[-–•*·]/.test(l)).length;
  const asBullets = bulletCount >= 2;
  const c = tint || BRAND;
  return (
    <View style={styles.dInfoCard}>
      {/* Étiquette au même registre que les autres titres de section ; la teinte
          `c` ne sert qu'aux puces, où elle porte une distinction de contenu. */}
      <Text style={styles.dEyebrow}>{label}</Text>
      {asBullets ? (
        lines.map((l, i) => {
          const isB = /^[-–•*·]\s?/.test(l);
          const t = l.replace(/^[-–•*·]\s?/, '');
          return isB ? (
            <View key={i} style={styles.dBullet}>
              <View style={[styles.dBulletDot, { backgroundColor: c }]} />
              <Text style={styles.dBulletTxt}>{t}</Text>
            </View>
          ) : (
            <Text key={i} style={styles.dPara}>{t}</Text>
          );
        })
      ) : (
        <Text style={styles.dPara}>{raw}</Text>
      )}
    </View>
  );
}

function NativeProjectDetail({ entry, onBack, onRefresh, onWeb, onAddExpense, onSharePdf, pdfBusy }) {
  const d = entry.data;
  if (d && d.ok === false) return <DetailError title="Projet" onBack={onBack} onRetry={onRefresh} data={d} />;
  if (!d || !d.project) return <DetailLoading title="Projet" onBack={onBack} onRetry={onRefresh} />;
  const p = d.project;
  const bilan = entry.bilan;
  // Bilan refusé à ce rôle (403 'forbidden' : bénévole, membre, suiveur…), comme sur le site
  const bilanLocked = !!bilan && bilan.ok === false && (bilan.error === 'forbidden' || bilan.error === 'role');
  const sm = STATUS_META[p.status] || STATUS_META.active;
  const pct = Math.max(0, Math.min(100, p.progress || 0));
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Projet" onBack={onBack} />
      <ScrollView contentContainerStyle={styles.detailContent} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!entry.loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        <Text style={styles.dName}>{p.name}</Text>
        <Text style={styles.dFolder}>{p.folder}</Text>
        <View style={[styles.projChip, { backgroundColor: sm.bg, alignSelf: 'flex-start', marginTop: 10 }]}>
          <Text style={[styles.projChipTxt, { color: sm.color }]}>{sm.label}</Text>
        </View>

        <View style={styles.dCard}>
          <View style={styles.dCardRow}>
            <Text style={styles.dCardLabel}>Avancement</Text>
            <Text style={styles.dCardStrong}>{pct}%</Text>
          </View>
          <View style={styles.progTrack}><View style={[styles.progFill, { width: pct + '%', backgroundColor: sm.color }]} /></View>
          <Text style={styles.dSteps}>{p.steps_done}/{p.steps_total} étape{p.steps_total > 1 ? 's' : ''} terminée{p.steps_done > 1 ? 's' : ''}</Text>
        </View>

        {/* Sans droit finances, le serveur renvoie les montants à null (can_view_finances:false) :
            la carte Budget reste masquée, comme sur la fiche projet du site. */}
        {p.can_view_finances !== false && Number(p.budget_planned) > 0 && (
          <View style={styles.dCard}>
            <View style={styles.dCardRow}>
              <Text style={styles.dCardLabel}>Budget engagé</Text>
              <Text style={styles.dCardStrong}>{fmtEuro(p.budget_used)} / {fmtEuro(p.budget_planned)}</Text>
            </View>
            {/* La couleur porte l'information : vert tant qu'on est dans l'enveloppe,
                ambre à l'approche, rouge au dépassement. Le violet d'avant ne disait rien. */}
            <View style={styles.progTrack}>
              <View style={[styles.progFill, {
                width: Math.min(100, Number(p.budget_pct) || 0) + '%',
                backgroundColor: p.budget_pct >= 100 ? '#B91C1C' : (p.budget_pct >= 90 ? '#B45309' : BRAND),
              }]} />
            </View>
          </View>
        )}

        {!!p.description && <DescBlock label="Description" text={p.description} />}
        {!!p.objective && <DescBlock label="Objectif" text={p.objective} />}

        {p.referent && (
          <>
            <Text style={styles.dSection}>Référent</Text>
            <View style={styles.personCard}>
              <View style={[styles.personAvatar, { backgroundColor: BRAND }]}><Text style={styles.personAvatarTxt}>{p.referent.initials}</Text></View>
              <Text style={styles.personName}>{p.referent.name}</Text>
            </View>
          </>
        )}

        {d.steps && d.steps.length > 0 && (
          <>
            <Text style={styles.dSection}>Étapes</Text>
            {d.steps.map((s) => {
              // Validation (comme la fiche du site) : « Validée par X · 11 oct. 2026 à 05h44 »,
              // puis le compte-rendu « Ce qui a été fait ». Ancien serveur : clés absentes, rien.
              const when = s.done ? fmtDateTimeFr(s.done_at) : '';
              const by = s.done && typeof s.done_by === 'string' ? s.done_by.trim() : '';
              const note = s.done && typeof s.note === 'string' ? s.note.trim() : '';
              return (
                <View key={s.id} style={styles.stepRow}>
                  <Ionicons name={s.done ? 'checkmark-circle' : 'ellipse-outline'} size={22} color={s.done ? '#10B981' : '#CBD5D1'} />
                  <View style={{ flex: 1, marginLeft: 10 }}>
                    <Text style={[styles.stepTitle, s.done ? styles.stepDone : null]}>{s.title}</Text>
                    {!!s.desc && <Text style={styles.stepDesc}>{s.desc}</Text>}
                    {(!!by || !!when) && (
                      <Text style={styles.stepMeta}>{by ? 'Validée par ' + by + (when ? ' · ' + when : '') : 'Validée le ' + when}</Text>
                    )}
                    {!!note && (
                      <View style={styles.stepNote}>
                        <Text style={styles.stepNoteLbl}>Ce qui a été fait</Text>
                        <Text style={styles.stepNoteTxt}>{note}</Text>
                      </View>
                    )}
                  </View>
                </View>
              );
            })}
          </>
        )}

        <View style={styles.bilanHead}>
          <Text style={styles.dSection}>Bilan analytique</Text>
          <Ionicons name="pie-chart" size={18} color={BRAND} />
        </View>
        {!bilan ? (
          <View style={styles.dCard}><ActivityIndicator color={BRAND} /></View>
        ) : bilanLocked ? (
          <View style={styles.dLockCard}>
            <Ionicons name="lock-closed" size={18} color="#8A968F" />
            <Text style={styles.dLockTxt}>{bilan.message || 'Le bilan analytique est réservé aux administrateurs et coordinateurs de l’association.'}</Text>
          </View>
        ) : bilan.ok === false ? (
          <View style={styles.dCard}><Text style={styles.dMuted}>{bilan.message || 'Bilan indisponible pour le moment. Tirez vers le bas pour réessayer.'}</Text></View>
        ) : bilan.allowed === false ? (
          <View style={styles.dLockCard}>
            <Ionicons name="lock-closed" size={18} color="#8A968F" />
            <Text style={styles.dLockTxt}>{(typeof bilan.message === 'string' && bilan.message.trim()) || 'Cette fonction n’est pas incluse dans votre formule.'}</Text>
          </View>
        ) : (bilan.count || 0) === 0 ? (
          <View style={styles.dCard}><Text style={styles.dMuted}>Aucune dépense enregistrée. Scannez une facture pour l'ajouter au projet.</Text></View>
        ) : (
          <View style={styles.dCard}>
            {(bilan.postes || []).map((po) => (
              <View key={po.code} style={styles.bilanRow}>
                <View style={{ flex: 1, paddingRight: 10 }}>
                  <Text style={styles.bilanLabel} numberOfLines={1}>{po.code} · {po.label}</Text>
                  <Text style={styles.bilanCount}>{po.count} facture{po.count > 1 ? 's' : ''}</Text>
                </View>
                <Text style={styles.bilanAmount}>{fmtEuro(po.total)}</Text>
              </View>
            ))}
            <View style={[styles.bilanRow, styles.bilanTotalRow]}>
              <Text style={styles.dCardLabel}>Total dépenses</Text>
              <Text style={styles.dTotal}>{fmtEuro(bilan.total)}</Text>
            </View>
          </View>
        )}

        {/* Rôle sans accès au bilan (403 du serveur) : ni note ni export PDF, qui serait refusé.
            Un seul bouton : « Bilan du projet » téléchargeait le même document. */}
        {!bilanLocked && (
          <>
            <Text style={styles.bilanNote}><Ionicons name="information-circle-outline" size={13} color="#8A968F" /> Sans factures ni informations saisies, le bilan analytique sera incomplet.</Text>
            <View style={styles.pdfRow}>
              <TouchableOpacity accessibilityRole="button" style={[styles.pdfBtn, pdfBusy ? { opacity: 0.6 } : null]} activeOpacity={0.85} onPress={() => !pdfBusy && onSharePdf('/download-bilan-analytique.php?project=' + p.id)}>
                {pdfBusy ? <ActivityIndicator size="small" color="#4F46E5" /> : <Ionicons name="share-outline" size={17} color="#4F46E5" />}
                <Text style={styles.pdfBtnTxt}>{pdfBusy ? 'Préparation…' : 'Bilan analytique (PDF)'}</Text>
              </TouchableOpacity>
            </View>
          </>
        )}

        {/* Suiveur (onAddExpense absent), projet archivé ou hors de l'équipe du projet (can_add_expense
            false, la règle d'api/app-create-expense.php) : le serveur refuse l'ajout (403) */}
        {onAddExpense && p.status !== 'archived' && p.can_add_expense !== false ? (
          <TouchableOpacity accessibilityRole="button" style={styles.dPrimaryBtn} activeOpacity={0.85} onPress={() => onAddExpense(p.id)}>
            <Ionicons name="camera" size={19} color="#fff" />
            <Text style={styles.dPrimaryBtnTxt}>Scanner une facture</Text>
          </TouchableOpacity>
        ) : null}
        <TouchableOpacity accessibilityRole="button" style={styles.dWebBtn} activeOpacity={0.85} onPress={() => onWeb('/projet/' + p.id)}>
          <Text style={styles.dWebBtnTxt}>Ouvrir la fiche complète</Text>
          <Ionicons name="open-outline" size={18} color={BRAND} />
        </TouchableOpacity>
      </ScrollView>
    </View>
  );
}

function NativeMemberDetail({ entry, onBack, onRefresh, onOpenProject, onWeb }) {
  const d = entry.data;
  if (d && d.ok === false) return <DetailError title="Membre" onBack={onBack} onRetry={onRefresh} data={d} />;
  if (!d || !d.member) return <DetailLoading title="Membre" onBack={onBack} onRetry={onRefresh} />;
  const m = d.member;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Membre" onBack={onBack} />
      <ScrollView contentContainerStyle={styles.detailContent} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!entry.loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        <View style={styles.dHero}>
          <View style={[styles.dHeroAvatar, { backgroundColor: m.color || BRAND }]}><Text style={styles.dHeroAvatarTxt}>{m.initials}</Text></View>
          <Text style={styles.dName}>{m.name}</Text>
          <View style={styles.dChipsRow}>
            <View style={[styles.roleChip, { backgroundColor: '#EEF2F6' }]}><Text style={styles.roleChipTxt}>{m.role_label}</Text></View>
            <View style={[styles.roleChip, { backgroundColor: m.up_to_date ? '#D1FAE5' : '#FEF3C7' }]}>
              <Text style={[styles.roleChipTxt, { color: m.up_to_date ? '#065F46' : '#92400E' }]}>{m.up_to_date ? 'À jour' : 'Cotisation à renouveler'}</Text>
            </View>
          </View>
        </View>

        {d.admin === false ? (
          <View style={styles.dLockCard}>
            <Ionicons name="lock-closed" size={18} color="#8A968F" />
            <Text style={styles.dLockTxt}>Les coordonnées des membres sont réservées aux administrateurs et coordinateurs de l’association.</Text>
          </View>
        ) : (
          <>
            <Text style={styles.dSection}>Contact</Text>
            <View style={styles.dCard}>
              <InfoRow icon="mail" label="Email" value={m.email} onPress={m.email ? () => onWeb('mailto:' + m.email) : null} />
              <InfoRow icon="call" label="Téléphone" value={m.phone} onPress={m.phone ? () => onWeb('tel:' + String(m.phone).replace(/\s+/g, '')) : null} />
              <InfoRow icon="location" label="Ville" value={m.city} />
            </View>

            <Text style={styles.dSection}>Adhésion</Text>
            <View style={styles.dCard}>
              <InfoRow icon="calendar" label="Adhérent depuis" value={m.adhesion_since} />
              <InfoRow icon="time" label="Valide jusqu'au" value={m.adhesion_until} />
              <InfoRow icon="log-in" label="Dernière connexion" value={m.last_login} />
            </View>
          </>
        )}

        {d.projects && d.projects.length > 0 && (
          <>
            <Text style={styles.dSection}>Projets pilotés</Text>
            {d.projects.map((p) => {
              const sm = STATUS_META[p.status] || STATUS_META.active;
              return (
                <TouchableOpacity accessibilityRole="button" key={p.id} style={styles.projCard} activeOpacity={0.85} onPress={() => onOpenProject(p.id)}>
                  <View style={styles.projCardTop}>
                    <View style={{ flex: 1, paddingRight: 10 }}>
                      <Text style={styles.projName} numberOfLines={1}>{p.name}</Text>
                      <Text style={styles.projFolder} numberOfLines={1}>{p.folder}</Text>
                    </View>
                    <View style={[styles.projChip, { backgroundColor: sm.bg }]}><Text style={[styles.projChipTxt, { color: sm.color }]}>{sm.label}</Text></View>
                  </View>
                </TouchableOpacity>
              );
            })}
          </>
        )}

        {d.admin === false ? null : (
          <TouchableOpacity accessibilityRole="button" style={styles.dWebBtn} activeOpacity={0.85} onPress={() => onWeb('/adherent?id=' + m.id)}>
            <Text style={styles.dWebBtnTxt}>Ouvrir la fiche complète</Text>
            <Ionicons name="open-outline" size={18} color={BRAND} />
          </TouchableOpacity>
        )}
      </ScrollView>
    </View>
  );
}

function NativeClientDetail({ entry, onBack, onRefresh, onOpenInvoice, onWeb, onEdit }) {
  const d = entry.data;
  if (d && d.ok === false) return <DetailError title="Client" onBack={onBack} onRetry={onRefresh} data={d} />;
  if (!d || !d.client) return <DetailLoading title="Client" onBack={onBack} onRetry={onRefresh} />;
  const c = d.client;
  const s = d.stats || {};
  // Modifier : droit Facturation (fiche complète renvoyée par le serveur). allowed n'est envoyé
  // que par un serveur qui sait modifier un client (client_id) : un ancien en créerait un nouveau.
  const canEdit = !!onEdit && d.admin !== false && d.allowed === true;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Client" onBack={onBack} onAction={canEdit ? () => onEdit(c) : null} actionIcon="create-outline" actionLabel="Modifier le client" />
      <ScrollView contentContainerStyle={styles.detailContent} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!entry.loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        <View style={styles.dHero}>
          <View style={[styles.dHeroAvatar, { backgroundColor: '#2563EB' }]}><Text style={styles.dHeroAvatarTxt}>{c.initials}</Text></View>
          <Text style={styles.dName}>{c.name}</Text>
          <Text style={styles.dFolder}>{c.type === 'individual' ? 'Particulier' : 'Entreprise'}</Text>
        </View>

        {d.admin === false ? (
          <View style={styles.dLockCard}>
            <Ionicons name="lock-closed" size={18} color="#8A968F" />
            <Text style={styles.dLockTxt}>Le fichier client (coordonnées et facturation) est réservé aux administrateurs.</Text>
          </View>
        ) : (
        <>
        <View style={styles.miniKpiRow}>
          <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{fmtEuro(s.paid)}</Text><Text style={styles.miniKpiLbl}>Encaissé</Text></View>
          <View style={styles.miniKpi}><Text style={[styles.miniKpiVal, { color: '#B45309' }]}>{fmtEuro((s.pending || 0) + (s.overdue || 0))}</Text><Text style={styles.miniKpiLbl}>En attente</Text></View>
          <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.nb || 0}</Text><Text style={styles.miniKpiLbl}>Factures</Text></View>
        </View>

        <Text style={styles.dSection}>Contact</Text>
        <View style={styles.dCard}>
          <InfoRow icon="mail" label="Email" value={c.email} onPress={c.email ? () => onWeb('mailto:' + c.email) : null} />
          <InfoRow icon="call" label="Téléphone" value={c.phone} onPress={c.phone ? () => onWeb('tel:' + String(c.phone).replace(/\s+/g, '')) : null} />
          <InfoRow icon="location" label="Adresse" value={c.address} />
          <InfoRow icon="business" label="SIREN" value={c.siren} />
          <InfoRow icon="pricetag" label="N° TVA" value={c.vat_number} />
        </View>
        </>
        )}

        {d.admin !== false && d.invoices && d.invoices.length > 0 && (
          <>
            <Text style={styles.dSection}>Factures</Text>
            {d.invoices.map((inv) => {
              const km = INV_KIND[inv.status_kind] || INV_KIND.wait;
              return (
                <TouchableOpacity accessibilityRole="button" key={inv.id} style={styles.invCard} activeOpacity={0.85} onPress={() => onOpenInvoice(inv.id)}>
                  <View style={{ flex: 1, paddingRight: 10 }}>
                    <Text style={styles.invNum} numberOfLines={1}>{inv.number}</Text>
                    <Text style={styles.invClient} numberOfLines={1}>{inv.date || '—'}</Text>
                  </View>
                  <View style={{ alignItems: 'flex-end' }}>
                    <Text style={styles.invAmount}>{fmtEuro(inv.amount)}</Text>
                    <View style={[styles.projChip, { backgroundColor: km.bg, marginTop: 5 }]}><Text style={[styles.projChipTxt, { color: km.color }]}>{inv.status_label}</Text></View>
                  </View>
                </TouchableOpacity>
              );
            })}
          </>
        )}

        {canEdit && (
          <TouchableOpacity accessibilityRole="button" style={styles.dWebBtn} activeOpacity={0.85} onPress={() => onEdit(c)}>
            <Ionicons name="create-outline" size={17} color={INK_2} />
            <Text style={styles.dWebBtnTxt}>Modifier le client</Text>
          </TouchableOpacity>
        )}
        {d.admin === false ? null : (
          <TouchableOpacity accessibilityRole="button" style={styles.dWebBtn} activeOpacity={0.85} onPress={() => onWeb('/mon-asso-client-detail?id=' + c.id)}>
            <Text style={styles.dWebBtnTxt}>Ouvrir la fiche complète</Text>
            <Ionicons name="open-outline" size={18} color={BRAND} />
          </TouchableOpacity>
        )}
      </ScrollView>
    </View>
  );
}

// Moyens de règlement de « Marquer comme payée » (ak_asso_payment_methods du site)
const INV_PAY_METHODS = [
  { value: 'virement', label: 'Virement' }, { value: 'cheque', label: 'Chèque' },
  { value: 'especes', label: 'Espèces' }, { value: 'cb', label: 'Carte bancaire' },
  { value: 'prelevement', label: 'Prélèvement' }, { value: 'autre', label: 'Autre' },
];

function NativeInvoiceDetail({ entry, onBack, onRefresh, onWeb, onEdit, onAction, onOpenInvoice, busy }) {
  // Feuilles « Marquer comme payée » (date, moyen, référence) et « Créer un avoir » (motif)
  const [payOpen, setPayOpen] = useState(false);
  const [pay, setPay] = useState({ date: '', method: '', reference: '' });
  const [creditOpen, setCreditOpen] = useState(false);
  const [reason, setReason] = useState('');
  const d = entry.data;
  const isQuote = d && d.invoice && d.invoice.is_quote;
  if (d && d.ok === false) return <DetailError title="Document" onBack={onBack} onRetry={onRefresh} data={d} />;
  if (!d || !d.invoice) return <DetailLoading title={isQuote ? 'Devis' : 'Facture'} onBack={onBack} onRetry={onRefresh} />;
  const inv = d.invoice;
  const km = INV_KIND[inv.status_kind] || INV_KIND.wait;
  // Avoir (invoice_type, absent d'un ancien serveur : facture classique)
  const isCredit = !isQuote && inv.invoice_type === 'credit_note';
  // Facture annulée (ou remboursée) : le serveur refuse de l'envoyer (409) ; un avoir s'envoie toujours
  const closed = !isCredit && (inv.status === 'cancelled' || inv.status === 'refunded');
  const sendLabel = isCredit ? 'Envoyer l’avoir par email'
    : inv.status === 'paid' ? 'Renvoyer une copie par email'
    : inv.status === 'overdue' ? 'Relancer le client par email' : 'Envoyer la facture par email';
  const openPay = () => { setPay({ date: todayFr(), method: '', reference: '' }); setPayOpen(true); };
  const submitPay = () => {
    const iso = dateToIso(pay.date);
    if (iso === null) { Alert.alert('Date du règlement', 'Date invalide : utilisez JJ/MM/AAAA (ex : ' + todayFr() + ').'); return; }
    if (iso && iso > todayISO()) { Alert.alert('Date du règlement', 'La date du règlement ne peut pas être dans le futur.'); return; }
    if (!pay.method) { Alert.alert('Moyen de paiement', 'Choisissez le moyen de paiement reçu.'); return; }
    setPayOpen(false);
    onAction('mark_paid', { paid_at: iso, payment_method: pay.method, reference: pay.reference.trim() });
  };
  const submitCredit = () => {
    setCreditOpen(false);
    onAction('credit_note', { reason: reason.trim() });
  };
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title={isQuote ? 'Devis' : isCredit ? 'Avoir' : 'Facture'} onBack={onBack} />
      <ScrollView contentContainerStyle={styles.detailContent} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!entry.loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        {/* Carte « montant » (nœud 9:8) : numéro, montant 34 px, pastille de statut. */}
        <View style={[styles.dCard, { marginTop: 0, gap: 8 }]}>
          <Text style={styles.dInvNum}>{inv.number}</Text>
          <Text style={styles.dInvAmount}>{fmtEuro2(inv.amount_ttc)}</Text>
          <View style={[styles.projChip, { backgroundColor: km.bg, alignSelf: 'flex-start' }]}>
            <Text style={[styles.projChipTxt, { color: km.color }]}>{inv.status_label}</Text>
          </View>
        </View>

        {/* Lien avoir ⇄ facture d'origine (clés du serveur ; absentes d'un ancien serveur) */}
        {isCredit && !!inv.parent_invoice_number && (
          <TouchableOpacity accessibilityRole="button" style={[styles.dLockCard, { marginTop: 0, marginBottom: 12 }]} activeOpacity={0.85}
            disabled={!(onOpenInvoice && inv.parent_invoice_id)} onPress={() => onOpenInvoice(inv.parent_invoice_id)}>
            <Ionicons name="return-down-back-outline" size={18} color="#8A968F" />
            <Text style={styles.dLockTxt}>Annule la facture {inv.parent_invoice_number}</Text>
            {onOpenInvoice && inv.parent_invoice_id ? <Ionicons name="chevron-forward" size={16} color="#CBD5D1" /> : null}
          </TouchableOpacity>
        )}
        {!isCredit && !isQuote && !!inv.credit_note_number && (
          <TouchableOpacity accessibilityRole="button" style={[styles.dLockCard, { marginTop: 0, marginBottom: 12 }]} activeOpacity={0.85}
            disabled={!(onOpenInvoice && inv.credit_note_id)} onPress={() => onOpenInvoice(inv.credit_note_id)}>
            <Ionicons name="return-down-back-outline" size={18} color="#8A968F" />
            <Text style={styles.dLockTxt}>Annulée par l’avoir {inv.credit_note_number}</Text>
            {onOpenInvoice && inv.credit_note_id ? <Ionicons name="chevron-forward" size={16} color="#CBD5D1" /> : null}
          </TouchableOpacity>
        )}

        {/* Carte d'identité (nœud 9:13) : lignes libellé / valeur séparées d'un filet. */}
        <View style={[styles.dCard, { padding: 0 }]}>
          {[
            { label: 'Client', value: inv.client },
            { label: 'Total HT', value: fmtEuro2(inv.amount_ht) },
            { label: 'TVA', value: fmtEuro2(inv.amount_vat) },
            { label: 'Émise le', value: inv.issued_at },
            { label: isQuote ? 'Valable jusqu\'au' : 'Échéance', value: isCredit ? '' : inv.due_at },
            { label: isCredit ? 'Remboursé le' : 'Payée le', value: isQuote ? '' : inv.paid_at },
          ].filter((r) => !!r.value).map((r, i) => (
            <View key={r.label} style={[styles.dRow, i > 0 ? styles.fgSep : null]}>
              <Text style={styles.dLabel}>{r.label}</Text>
              <Text style={styles.dValue} numberOfLines={1}>{r.value}</Text>
            </View>
          ))}
        </View>

        {d.lines && d.lines.length > 0 && (
          <>
            <Text style={styles.dSection}>Détail</Text>
            <View style={[styles.dCard, { marginTop: 0, padding: 0 }]}>
              {d.lines.map((l, i) => (
                <View key={i} style={[styles.lineRow, { paddingHorizontal: 16 }, i > 0 ? styles.lineSep : null]}>
                  <View style={{ flex: 1, paddingRight: 10 }}>
                    <Text style={styles.lineLabel} numberOfLines={2}>{l.label}</Text>
                    <Text style={styles.lineQty}>{l.qty} × {fmtEuro2(l.unit)}{l.vat ? ' · TVA ' + l.vat + '%' : ''}</Text>
                  </View>
                  <Text style={styles.lineTotal}>{fmtEuro2(l.total)}</Text>
                </View>
              ))}
            </View>
          </>
        )}

        {!!inv.description && <DescBlock label="Note" text={inv.description} tint="#2563EB" />}

        {/* ── Actions natives (envoi, encaissement, conversion) ── */}
        {onAction && (
          <>
            {!isQuote && inv.status !== 'draft' && !closed && (
              <TouchableOpacity accessibilityRole="button" style={[styles.dPrimaryBtn, busy ? { opacity: 0.6 } : null]} activeOpacity={0.85}
                onPress={busy ? undefined : () => onAction('send')}>
                {busy === 'send' ? <ActivityIndicator color="#fff" /> : <Ionicons name="mail" size={18} color="#fff" />}
                <Text style={styles.dPrimaryBtnTxt}>{sendLabel}</Text>
              </TouchableOpacity>
            )}
            {isQuote && (
              <TouchableOpacity accessibilityRole="button" style={[styles.dPrimaryBtn, busy ? { opacity: 0.6 } : null]} activeOpacity={0.85}
                onPress={busy ? undefined : () => onAction('send')}>
                {busy === 'send' ? <ActivityIndicator color="#fff" /> : <Ionicons name="mail" size={18} color="#fff" />}
                <Text style={styles.dPrimaryBtnTxt}>Envoyer le devis par email</Text>
              </TouchableOpacity>
            )}
            {!isQuote && !isCredit && (inv.status === 'pending' || inv.status === 'overdue') && (
              <TouchableOpacity accessibilityRole="button" style={[styles.dActBtn, busy ? { opacity: 0.6 } : null]} activeOpacity={0.85}
                onPress={busy ? undefined : openPay}>
                {busy === 'mark_paid' ? <ActivityIndicator color="#065F46" /> : <Ionicons name="checkmark-circle" size={18} color="#065F46" />}
                <Text style={styles.dActBtnTxt}>Marquer comme payée</Text>
              </TouchableOpacity>
            )}
            {/* Avoir : can_credit_note du serveur (facture émise sans avoir) ; absent = ancien serveur, pas de bouton */}
            {!isQuote && inv.can_credit_note === true && (
              <TouchableOpacity accessibilityRole="button" style={[styles.dDangerBtn, busy ? { opacity: 0.6 } : null]} activeOpacity={0.85}
                onPress={busy ? undefined : () => { setReason(''); setCreditOpen(true); }}>
                {busy === 'credit_note' ? <ActivityIndicator color="#991B1B" /> : <Ionicons name="return-down-back-outline" size={18} color="#991B1B" />}
                <Text style={styles.dDangerBtnTxt}>Créer un avoir</Text>
              </TouchableOpacity>
            )}
            {isQuote && inv.status === 'signed' && (
              <TouchableOpacity accessibilityRole="button" style={[styles.dActBtn, busy ? { opacity: 0.6 } : null]} activeOpacity={0.85}
                onPress={busy ? undefined : () => onAction('convert')}>
                {busy === 'convert' ? <ActivityIndicator color="#065F46" /> : <Ionicons name="swap-horizontal" size={18} color="#065F46" />}
                <Text style={styles.dActBtnTxt}>Convertir en facture</Text>
              </TouchableOpacity>
            )}
          </>
        )}
        {/* Paiement en ligne (Stripe Connect) : état et lien à partager au client (payé dans son navigateur) */}
        {!isQuote && !isCredit && inv.online_status === 'processing' && (
          <View style={[styles.dLockCard, { marginTop: 0, marginBottom: 12 }]}>
            <Ionicons name="time-outline" size={18} color="#B45309" />
            <Text style={styles.dLockTxt}>Prélèvement SEPA en cours de confirmation par la banque</Text>
          </View>
        )}
        {!isQuote && !isCredit && inv.online_status === 'paid' && inv.status === 'paid' && (
          <View style={[styles.dLockCard, { marginTop: 0, marginBottom: 12 }]}>
            <Ionicons name="card-outline" size={18} color="#065F46" />
            <Text style={styles.dLockTxt}>Payée en ligne par le client</Text>
          </View>
        )}
        {!isQuote && !isCredit && !!inv.pay_url && (
          <TouchableOpacity accessibilityRole="button" style={[styles.dWebBtn, { marginBottom: 10 }]} activeOpacity={0.85}
            accessibilityLabel="Partager le lien de paiement en ligne de la facture"
            onPress={() => sharePayLink(inv.pay_url, 'Facture ' + inv.number + ' (' + fmtEuro2(inv.amount_ttc) + '), à régler en ligne')}>
            <Ionicons name="share-outline" size={17} color={INK_2} />
            <Text style={styles.dWebBtnTxt}>Partager le lien de paiement</Text>
          </TouchableOpacity>
        )}
        {/* Paire « Modifier » / « Aperçu client » côte à côte (nœud 9:48). */}
        <View style={{ flexDirection: 'row', gap: 10 }}>
          {(onEdit && (isQuote ? (inv.status !== 'signed' && inv.status !== 'converted' && inv.status !== 'cancelled') : inv.status === 'draft')) && (
            <TouchableOpacity accessibilityRole="button" style={[styles.dWebBtn, { flex: 1 }]} activeOpacity={0.85} onPress={() => onEdit(d, !!isQuote)}>
              <Ionicons name="create-outline" size={17} color={INK_2} />
              <Text style={styles.dWebBtnTxt}>Modifier</Text>
            </TouchableOpacity>
          )}
          {!!inv.public_uuid && (
            <TouchableOpacity accessibilityRole="button" style={[styles.dWebBtn, { flex: 1 }]} activeOpacity={0.85}
              accessibilityLabel={isQuote ? 'Aperçu client du devis' : 'Aperçu client de la facture'}
              onPress={() => onWeb((isQuote ? '/devis/' : '/facture/') + inv.public_uuid)}>
              <Ionicons name="eye-outline" size={17} color={INK_2} />
              <Text style={styles.dWebBtnTxt}>Aperçu client</Text>
            </TouchableOpacity>
          )}
        </View>
      </ScrollView>

      {/* « Marquer comme payée » : mêmes champs que le site (date, moyen, référence) */}
      <Modal visible={payOpen} transparent animationType="slide" onRequestClose={() => setPayOpen(false)}>
        <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
          <Pressable style={styles.sheetBackdrop} onPress={() => setPayOpen(false)}>
            <Pressable style={[styles.sheet, sheetInset()]}>
              <View style={styles.sheetHandle} />
              <Text style={styles.sheetTitle}>Marquer comme payée</Text>
              <Text style={[styles.dMuted, { marginBottom: 14, marginLeft: 4 }]}>
                Facture {inv.number} · {fmtEuro2(inv.amount_ttc)}. Elle passe en « Payée » et les relances s’arrêtent.
              </Text>
              <Field label="Date du règlement" value={pay.date} onChangeText={(v) => setPay((p) => ({ ...p, date: v }))}
                placeholder="JJ/MM/AAAA" keyboardType="numbers-and-punctuation" autoCapitalize="none" />
              <Text style={styles.fLabel}>Moyen de paiement *</Text>
              <View style={{ flexDirection: 'row', flexWrap: 'wrap', marginBottom: 6 }}>
                {INV_PAY_METHODS.map((m) => {
                  const on = pay.method === m.value;
                  return (
                    <TouchableOpacity accessibilityRole="radio" accessibilityState={{ checked: on }} key={m.value}
                      style={[styles.tierChip, on && styles.tierChipOn]} activeOpacity={0.8} onPress={() => setPay((p) => ({ ...p, method: m.value }))}>
                      <Text style={[styles.tierChipTxt, on && styles.tierChipTxtOn]}>{m.label}</Text>
                    </TouchableOpacity>
                  );
                })}
              </View>
              <Field label="Référence (optionnel)" value={pay.reference} onChangeText={(v) => setPay((p) => ({ ...p, reference: v }))}
                placeholder="N° de virement, de chèque…" maxLength={255} />
              <TouchableOpacity accessibilityRole="button" style={[styles.dPrimaryBtn, { marginTop: 4 }, !pay.method ? { opacity: 0.55 } : null]} activeOpacity={0.85} onPress={submitPay}>
                <Ionicons name="checkmark-circle" size={18} color="#fff" />
                <Text style={styles.dPrimaryBtnTxt}>Enregistrer le règlement</Text>
              </TouchableOpacity>
            </Pressable>
          </Pressable>
        </KeyboardAvoidingView>
      </Modal>

      {/* « Créer un avoir » : confirmation + motif facultatif (imprimé sur l'avoir) */}
      <Modal visible={creditOpen} transparent animationType="slide" onRequestClose={() => setCreditOpen(false)}>
        <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
          <Pressable style={styles.sheetBackdrop} onPress={() => setCreditOpen(false)}>
            <Pressable style={[styles.sheet, sheetInset()]}>
              <View style={styles.sheetHandle} />
              <Text style={styles.sheetTitle}>Créer un avoir</Text>
              <Text style={[styles.dMuted, { marginBottom: 14, marginLeft: 4, lineHeight: 19 }]}>
                Une facture émise ne se modifie pas. L’avoir de {fmtEuro2(inv.amount_ttc)} reprend ses lignes en négatif, porte son propre numéro et annule la facture {inv.number}{inv.status === 'paid' ? '' : ', qui n’est alors plus relancée'}.
                {inv.status === 'paid' ? ' Cette facture est payée : l’avoir enregistre le remboursement au client à la date du jour. Effectuez ce remboursement.' : ''}
                {' '}Cette opération est définitive.
              </Text>
              <Field label="Motif (imprimé sur l’avoir, optionnel)" value={reason} onChangeText={setReason}
                placeholder="Ex. : erreur de montant, facture en double…" maxLength={300} />
              <TouchableOpacity accessibilityRole="button" style={[styles.dDangerBtn, { marginTop: 4 }]} activeOpacity={0.85} onPress={submitCredit}>
                <Ionicons name="return-down-back-outline" size={18} color="#991B1B" />
                <Text style={styles.dDangerBtnTxt}>Créer l’avoir</Text>
              </TouchableOpacity>
              <TouchableOpacity accessibilityRole="button" style={{ paddingVertical: 14, alignItems: 'center' }} activeOpacity={0.7} onPress={() => setCreditOpen(false)}>
                <Text style={styles.formLink}>Retour</Text>
              </TouchableOpacity>
            </Pressable>
          </Pressable>
        </KeyboardAvoidingView>
      </Modal>
    </View>
  );
}

/* ================================================================== */
/*  FORMULAIRES DE CRÉATION (natifs)                                   */
/* ================================================================== */
function Field({ label, hint, ...props }) {
  return (
    <View style={{ marginBottom: 14 }}>
      <Text style={styles.fLabel}>{label}</Text>
      <TextInput
        style={styles.fInput}
        placeholderTextColor="#B6C0CC"
        accessibilityLabel={label}
        {...props}
      />
      {!!hint && <Text style={styles.fHint}>{hint}</Text>}
    </View>
  );
}

function Segmented({ options, value, onChange }) {
  return (
    <View style={styles.segWrap}>
      {options.map((o) => {
        const on = value === o.value;
        return (
          <TouchableOpacity accessibilityRole="button" key={o.value} style={[styles.segItem, on ? styles.segItemOn : null]} activeOpacity={0.8} onPress={() => onChange(o.value)}>
            <Text style={[styles.segTxt, on ? styles.segTxtOn : null]}>{o.label}</Text>
          </TouchableOpacity>
        );
      })}
    </View>
  );
}

function FormShell({ title, onBack, onSubmit, submitLabel, submitting, error, children }) {
  return (
    <KeyboardAvoidingView style={styles.detailWrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <DetailHeader title={title} onBack={onBack} />
      <ScrollView contentContainerStyle={styles.formContent} keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}>
        {!!error && (
          <View style={styles.formErr}>
            <Ionicons name="alert-circle" size={18} color="#B91C1C" />
            <Text style={styles.formErrTxt}>{error}</Text>
          </View>
        )}
        {children}
      </ScrollView>
      <View style={styles.formFooter}>
        <TouchableOpacity accessibilityRole="button" style={[styles.dPrimaryBtn, { marginTop: 0 }, submitting ? { opacity: 0.6 } : null]} activeOpacity={0.85} onPress={submitting ? undefined : onSubmit}>
          {submitting ? <ActivityIndicator color="#fff" /> : <Ionicons name="checkmark-circle" size={19} color="#fff" />}
          <Text style={styles.dPrimaryBtnTxt}>{submitting ? 'Enregistrement…' : submitLabel}</Text>
        </TouchableOpacity>
      </View>
    </KeyboardAvoidingView>
  );
}

function MemberForm({ onBack, onSubmit, submitting, error, canAdmin, canCoord }) {
  const [f, setF] = useState({ first_name: '', last_name: '', email: '', phone: '', city: '', role: 'member', send_email: true });
  const set = (k) => (v) => setF((s) => ({ ...s, [k]: v }));
  // Mêmes règles que /api/app-create-member.php : « Coordinateur » pour un admin ou un
  // coordinateur seulement, « Admin » pour un admin (sinon le serveur crée un simple membre).
  const roles = [
    { value: 'member', label: 'Membre' },
    { value: 'referent', label: 'Référent' },
  ];
  if (canCoord || canAdmin) roles.push({ value: 'coordinator', label: 'Coordinateur' });
  if (canAdmin) roles.push({ value: 'admin', label: 'Admin' });
  return (
    <FormShell title="Nouvel adhérent" onBack={onBack} onSubmit={() => onSubmit(f)} submitLabel="Créer l'adhérent" submitting={submitting} error={error}>
      <Field label="Prénom *" value={f.first_name} onChangeText={set('first_name')} autoCapitalize="words" />
      <Field label="Nom *" value={f.last_name} onChangeText={set('last_name')} autoCapitalize="words" />
      <Field label="Email *" value={f.email} onChangeText={set('email')} keyboardType="email-address" autoCapitalize="none" placeholder="prenom.nom@example.com" />
      <Field label="Téléphone" value={f.phone} onChangeText={set('phone')} keyboardType="phone-pad" />
      <Field label="Ville" value={f.city} onChangeText={set('city')} autoCapitalize="words" />
      <Text style={styles.fLabel}>Rôle</Text>
      <Segmented options={roles} value={f.role} onChange={set('role')} />
      <View style={styles.switchRow}>
        <View style={{ flex: 1, paddingRight: 12 }}>
          <Text style={styles.switchLabel}>Envoyer l'email d'invitation</Text>
          <Text style={styles.switchSub}>L'adhérent crée lui-même son mot de passe (lien sécurisé 7 j).</Text>
        </View>
        <Switch value={f.send_email} onValueChange={set('send_email')} trackColor={{ true: BRAND }} accessibilityLabel="Envoyer par email" />
      </View>
    </FormShell>
  );
}

/* Coordonnées d'un client (/api/app-client.php) → champs du formulaire de modification.
   Champs séparés s'ils sont fournis, sinon découpage de l'adresse composée
   (« rue \n complément \n CP ville ») renvoyée par le serveur. */
function clientEditFields(c) {
  const f = {
    client_type: c.type === 'individual' ? 'individual' : 'company',
    display_name: c.name || '', email: c.email || '', phone: c.phone || '',
    address_street: '', address_complement: '', address_zip: '', address_city: c.city || '',
    siren: c.siren || '', vat_number: c.vat_number || '',
  };
  if (c.address_street !== undefined || c.address_zip !== undefined) {
    f.address_street = c.address_street || '';
    f.address_complement = c.address_complement || '';
    f.address_zip = c.address_zip || '';
    if (c.address_city !== undefined) f.address_city = c.address_city || '';
    return f;
  }
  const lines = String(c.address || '').split('\n').map((l) => l.trim()).filter(Boolean);
  const last = lines.length ? lines[lines.length - 1] : '';
  const m = last.match(/^(\d{4,5})\s*(.*)$/);
  if (m) { f.address_zip = m[1]; if (m[2]) f.address_city = m[2]; lines.pop(); }
  else if (last && f.address_city && last === f.address_city) lines.pop();
  f.address_street = lines[0] || '';
  f.address_complement = lines.slice(1).join(', ');
  return f;
}

function ClientForm({ onBack, onSubmit, submitting, error, edit }) {
  // edit : { client } de /api/app-client.php → modification (seuls les champs changés sont envoyés)
  const [initial] = useState(() => (edit && edit.client ? clientEditFields(edit.client) : null));
  const [f, setF] = useState(() => initial || { client_type: 'company', display_name: '', email: '', phone: '', address_city: '', siren: '', vat_number: '' });
  const set = (k) => (v) => setF((s) => ({ ...s, [k]: v }));
  const submit = () => {
    if (!initial) { onSubmit(f); return; }
    if (!f.display_name.trim()) { Alert.alert('Nom du client', 'Le nom du client est obligatoire.'); return; }
    const out = {};
    Object.keys(f).forEach((k) => { if (String(f[k]).trim() !== String(initial[k]).trim()) out[k] = String(f[k]).trim(); });
    // Même contrôle que le serveur, qui refuse un email modifié invalide (ou vidé)
    if ('email' in out && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(out.email)) { Alert.alert('Email', 'Saisissez une adresse email valide.'); return; }
    // Adresse : les champs voyagent ensemble, pour enregistrer exactement ce qui est affiché
    if (['address_street', 'address_complement', 'address_zip', 'address_city'].some((k) => k in out)) {
      ['address_street', 'address_complement', 'address_zip', 'address_city'].forEach((k) => { out[k] = String(f[k]).trim(); });
    }
    if (!Object.keys(out).length) { onBack(); return; }
    onSubmit(out);
  };
  return (
    <FormShell title={initial ? 'Modifier le client' : 'Nouveau client'} onBack={onBack} onSubmit={submit} submitLabel={initial ? 'Enregistrer les modifications' : 'Enregistrer le client'} submitting={submitting} error={error}>
      <Text style={styles.fLabel}>Type</Text>
      <Segmented options={[{ value: 'company', label: 'Entreprise' }, { value: 'individual', label: 'Particulier' }]} value={f.client_type} onChange={set('client_type')} />
      <Field label="Nom / Raison sociale *" value={f.display_name} onChangeText={set('display_name')} autoCapitalize="words" />
      <Field label="Email *" value={f.email} onChangeText={set('email')} keyboardType="email-address" autoCapitalize="none" />
      <Field label="Téléphone" value={f.phone} onChangeText={set('phone')} keyboardType="phone-pad" />
      {initial ? (
        <>
          <Field label="Adresse" value={f.address_street} onChangeText={set('address_street')} autoCapitalize="sentences" placeholder="N° et rue" />
          <Field label="Complément d’adresse" value={f.address_complement} onChangeText={set('address_complement')} autoCapitalize="sentences" placeholder="Bâtiment, étage… (optionnel)" />
          <View style={styles.formRow2}>
            <View style={{ flex: 0.8 }}><Field label="Code postal" value={f.address_zip} onChangeText={set('address_zip')} keyboardType="number-pad" maxLength={10} /></View>
            <View style={{ flex: 1.4, marginLeft: 10 }}><Field label="Ville" value={f.address_city} onChangeText={set('address_city')} autoCapitalize="words" /></View>
          </View>
        </>
      ) : (
        <Field label="Ville" value={f.address_city} onChangeText={set('address_city')} autoCapitalize="words" />
      )}
      {f.client_type === 'company' && (
        <>
          <Field label="SIREN" value={f.siren} onChangeText={set('siren')} keyboardType="number-pad" />
          <Field label="N° TVA" value={f.vat_number} onChangeText={set('vat_number')} autoCapitalize="characters" />
        </>
      )}
    </FormShell>
  );
}

// Sélecteur générique en bottom-sheet (liste d'options {value,label,sub?})
function SheetPicker({ visible, title, options, selected, onPick, onClose }) {
  // Longue liste (tous les adhérents d'une grande association) : champ de recherche
  const [q, setQ] = useState('');
  useEffect(() => { if (!visible) setQ(''); }, [visible]);
  const opts = options || [];
  const many = opts.length > 12;
  const needle = q.trim().toLowerCase();
  const shown = many && needle
    ? opts.filter((o) => (String(o.label || '') + ' ' + String(o.sub || '')).toLowerCase().indexOf(needle) !== -1)
    : opts;
  return (
    <Modal visible={visible} transparent animationType="slide" onRequestClose={onClose}>
      <Pressable style={styles.sheetBackdrop} onPress={onClose}>
        <Pressable style={[styles.sheet, sheetInset(), { maxHeight: '75%' }]}>
          <View style={styles.sheetHandle} />
          <Text style={styles.sheetTitle}>{title}</Text>
          {many ? (
            <View style={[mailStyles.searchBox, { marginHorizontal: 0, marginTop: 0 }]}>
              <Ionicons name="search" size={16} color={INK_3} />
              <TextInput style={mailStyles.searchInput} value={q} onChangeText={setQ} placeholder="Rechercher" placeholderTextColor={INK_3}
                autoCorrect={false} returnKeyType="search" accessibilityLabel={'Rechercher : ' + title} />
            </View>
          ) : null}
          <ScrollView keyboardShouldPersistTaps="handled">
            {many && needle && shown.length === 0 ? <Text style={[styles.dMuted, { paddingVertical: 14 }]}>Aucun résultat.</Text> : null}
            {shown.map((o) => (
              <TouchableOpacity accessibilityRole="button" key={String(o.value)} style={styles.qaRow} activeOpacity={0.7} onPress={() => { onPick(o.value); onClose(); }}>
                <View style={{ flex: 1 }}>
                  <Text style={styles.qaLabel}>{o.label}</Text>
                  {!!o.sub && <Text style={styles.projPersonRole}>{o.sub}</Text>}
                </View>
                {selected === o.value && <Ionicons name="checkmark-circle" size={22} color={BRAND} />}
              </TouchableOpacity>
            ))}
          </ScrollView>
        </Pressable>
      </Pressable>
    </Modal>
  );
}

function todayISO() {
  const d = new Date();
  const p = (n) => (n < 10 ? '0' + n : '' + n);
  return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
}

// Date du jour comme l'affiche toute l'app : JJ/MM/AAAA
function todayFr() {
  return fmtDayFr(todayISO());
}

/* Date saisie dans un formulaire → AAAA-MM-JJ, le seul format que tous les serveurs
   acceptent (les anciens ignoraient en silence un JJ/MM/AAAA). Accepte JJ/MM/AAAA
   (ou JJ.MM.AAAA, JJ-MM-AAAA) et AAAA-MM-JJ. '' si vide, null si illisible ou
   inexistante (31/02/2026). */
function dateToIso(v) {
  const s = String(v == null ? '' : v).trim();
  if (!s) return '';
  let y, mo, d;
  let m = s.match(/^(\d{4})-(\d{1,2})-(\d{1,2})$/);
  if (m) { y = +m[1]; mo = +m[2]; d = +m[3]; }
  else {
    m = s.match(/^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$/);
    if (!m) return null;
    d = +m[1]; mo = +m[2]; y = +m[3];
  }
  if (y < 1900 || y > 2100 || mo < 1 || mo > 12 || d < 1) return null;
  const last = new Date(y, mo, 0).getDate();
  if (d > last) return null;
  return y + '-' + (mo < 10 ? '0' : '') + mo + '-' + (d < 10 ? '0' : '') + d;
}

// ── Enregistrement d'un paiement de cotisation (natif) ────────────────
function CotisationPaymentForm({ onBack, onSubmit, submitting, error, campaigns, members, preCampaign }) {
  const camps = campaigns || [];
  const mbrs = members || [];
  const [campaignId, setCampaignId] = useState(preCampaign || (camps.length === 1 ? camps[0].id : 0));
  const [tierId, setTierId] = useState(0);
  const [adherentId, setAdherentId] = useState(0);
  const [f, setF] = useState({ payer_name: '', payer_email: '', amount: '', reference: '', notes: '', paid_at: todayFr() });
  const [method, setMethod] = useState('bank');
  const [status, setStatus] = useState('paid');
  const [campPicker, setCampPicker] = useState(false);
  const [memPicker, setMemPicker] = useState(false);
  const set = (k) => (v) => setF((s) => ({ ...s, [k]: v }));

  const selCamp = camps.find((c) => c.id === campaignId) || null;
  const selMem = mbrs.find((m) => m.id === adherentId) || null;

  // Les campagnes arrivent en asynchrone après l'ouverture du formulaire :
  // s'il n'y en a qu'une, on la sélectionne automatiquement.
  useEffect(() => {
    if (!campaignId && camps.length === 1) setCampaignId(camps[0].id);
  }, [camps.length]); // eslint-disable-line react-hooks/exhaustive-deps

  // Tarifs de la campagne choisie : sélectionner un tarif pré-remplit le montant.
  const tiers = (selCamp && selCamp.tiers) || [];
  useEffect(() => { setTierId(0); }, [campaignId]);
  const pickTier = (t) => {
    if (tierId === t.id) { setTierId(0); return; }
    setTierId(t.id);
    setF((s) => ({ ...s, amount: String(t.amount) }));
  };

  const pickMember = (id) => {
    setAdherentId(id);
    const m = mbrs.find((x) => x.id === id);
    if (m) setF((s) => ({ ...s, payer_name: m.name || s.payer_name, payer_email: m.email || s.payer_email }));
  };

  const submit = () => {
    if (!campaignId) { Alert.alert('Campagne', 'Sélectionnez la campagne de cotisation concernée.'); return; }
    // Saisie JJ/MM/AAAA, envoyée en AAAA-MM-JJ (lu par tous les serveurs, y compris les anciens)
    const paidAt = dateToIso(f.paid_at);
    if (status === 'paid' && paidAt === null) { Alert.alert('Date du paiement', 'Date invalide : utilisez JJ/MM/AAAA (ex : ' + todayFr() + ').'); return; }
    onSubmit({
      campaign_id: campaignId,
      tier_id: tierId || 0,
      adherent_id: adherentId || 0,
      payer_name: f.payer_name.trim(),
      payer_email: f.payer_email.trim(),
      amount: f.amount,
      payment_method: method,
      status,
      paid_at: paidAt || '',
      reference: f.reference.trim(),
      notes: f.notes.trim(),
    });
  };

  return (
    <FormShell title="Nouveau paiement" onBack={onBack} onSubmit={submit} submitLabel="Enregistrer le paiement" submitting={submitting} error={error}>
      <View style={styles.formCardHead}><Text style={styles.formCardTitle}>Campagne *</Text>
        {camps.length > 0 && <TouchableOpacity accessibilityRole="button" onPress={() => setCampPicker(true)} activeOpacity={0.7}><Text style={styles.formLink}>Choisir</Text></TouchableOpacity>}
      </View>
      <TouchableOpacity accessibilityRole="button" style={[styles.projPickBtn, !camps.length && { opacity: 0.55 }]} activeOpacity={0.8} disabled={!camps.length} onPress={() => setCampPicker(true)}>
        <Ionicons name="pricetag-outline" size={18} color={BRAND} />
        <Text style={styles.projPickTxt}>{selCamp ? (selCamp.name + (selCamp.year ? ' · ' + selCamp.year : '')) : (camps.length ? 'Sélectionner une campagne' : 'Aucune campagne active')}</Text>
      </TouchableOpacity>

      <View style={[styles.formCardHead, { marginTop: 18 }]}><Text style={styles.formCardTitle}>Adhérent</Text>
        {mbrs.length > 0 && <TouchableOpacity accessibilityRole="button" onPress={() => setMemPicker(true)} activeOpacity={0.7}><Text style={styles.formLink}>{selMem ? 'Changer' : 'Choisir'}</Text></TouchableOpacity>}
      </View>
      {selMem ? (
        <View style={styles.pickedClient}>
          <View style={[styles.projPersonAv, { backgroundColor: selMem.color || BRAND }]}><Text style={styles.projPersonAvTxt}>{selMem.initials}</Text></View>
          <View style={{ flex: 1 }}><Text style={styles.pickedName}>{selMem.name}</Text>{!!selMem.email && <Text style={styles.projPersonRole}>{selMem.email}</Text>}</View>
          <TouchableOpacity accessibilityRole="button" accessibilityLabel="Retirer" onPress={() => setAdherentId(0)} hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}><Ionicons name="close-circle" size={22} color="#CBD5D1" /></TouchableOpacity>
        </View>
      ) : (
        <TouchableOpacity accessibilityRole="button" style={[styles.projPickBtn, !mbrs.length && { opacity: 0.55 }]} activeOpacity={0.8} disabled={!mbrs.length} onPress={() => setMemPicker(true)}>
          <Ionicons name="person-outline" size={18} color={BRAND} />
          <Text style={styles.projPickTxt}>{mbrs.length ? 'Rattacher à un adhérent (optionnel)' : 'Saisie libre du payeur'}</Text>
        </TouchableOpacity>
      )}

      {tiers.length > 0 && (
        <>
          <Text style={[styles.fLabel, { marginTop: 18 }]}>Tarif</Text>
          <View style={{ flexDirection: 'row', flexWrap: 'wrap' }}>
            {tiers.map((t) => {
              const on = tierId === t.id;
              return (
                <TouchableOpacity accessibilityRole="button" key={t.id} style={[styles.tierChip, on && styles.tierChipOn]} activeOpacity={0.8} onPress={() => pickTier(t)}>
                  <Text style={[styles.tierChipTxt, on && styles.tierChipTxtOn]}>{t.name} · {fmtEuro2(t.amount)}</Text>
                </TouchableOpacity>
              );
            })}
          </View>
          <Text style={styles.fHint}>Choisir un tarif pré-remplit le montant. Facultatif.</Text>
        </>
      )}

      <View style={{ height: 18 }} />
      <Field label="Nom du payeur *" value={f.payer_name} onChangeText={set('payer_name')} autoCapitalize="words" />
      <Field label="Email du payeur" value={f.payer_email} onChangeText={set('payer_email')} keyboardType="email-address" autoCapitalize="none" />
      <Field label="Montant (€) *" value={f.amount} onChangeText={set('amount')} keyboardType="decimal-pad" placeholder="Ex : 25" />

      <Text style={styles.fLabel}>Méthode</Text>
      <Segmented options={[{ value: 'bank', label: 'Virement' }, { value: 'check', label: 'Chèque' }, { value: 'cash', label: 'Espèces' }, { value: 'other', label: 'Autre' }]} value={method} onChange={setMethod} />
      <View style={{ height: 14 }} />
      <Text style={styles.fLabel}>Statut</Text>
      <Segmented options={[{ value: 'paid', label: 'Payé' }, { value: 'pending', label: 'En attente' }]} value={status} onChange={setStatus} />
      <View style={{ height: 14 }} />
      {status === 'paid' && <Field label="Date du paiement" value={f.paid_at} onChangeText={set('paid_at')} placeholder="JJ/MM/AAAA" keyboardType="numbers-and-punctuation" autoCapitalize="none" hint="Format JJ/MM/AAAA. Vide = aujourd’hui." />}
      <Field label="Référence (n° chèque, virement…)" value={f.reference} onChangeText={set('reference')} />
      <Field label="Notes" value={f.notes} onChangeText={set('notes')} multiline numberOfLines={2} style={[styles.fInput, { height: 74, textAlignVertical: 'top' }]} />

      <SheetPicker visible={campPicker} title="Campagne de cotisation" onClose={() => setCampPicker(false)} selected={campaignId}
        onPick={setCampaignId} options={camps.map((c) => ({ value: c.id, label: c.name, sub: (c.year ? c.year + ' · ' : '') + (c.active ? 'Active' : 'Clôturée') }))} />
      <SheetPicker visible={memPicker} title="Adhérent" onClose={() => setMemPicker(false)} selected={adherentId}
        onPick={pickMember} options={mbrs.map((m) => ({ value: m.id, label: m.name, sub: m.email || m.role_label }))} />
    </FormShell>
  );
}

// ── Nouvelle campagne de cotisation (natif) ───────────────────────────
function CampaignForm({ onBack, onSubmit, submitting, error }) {
  const [f, setF] = useState({ name: '', year: String(new Date().getFullYear()), description: '', opens_at: '', closes_at: '' });
  const [active, setActive] = useState(true);
  // « Ces paiements renouvellent l’adhésion » (comme le site) : '' automatique, '1' oui, '0' non
  const [renews, setRenews] = useState('');
  const [tiers, setTiers] = useState([{ name: '', amount: '' }]);
  const set = (k) => (v) => setF((s) => ({ ...s, [k]: v }));
  const setTier = (i, k, v) => setTiers((s) => s.map((t, j) => (j === i ? { ...t, [k]: v } : t)));
  const addTier = () => setTiers((s) => [...s, { name: '', amount: '' }]);
  const rmTier = (i) => setTiers((s) => s.filter((_, j) => j !== i));

  const submit = () => {
    if (!f.name.trim()) { Alert.alert('Nom', 'Donnez un nom à la campagne (ex : Adhésion 2026).'); return; }
    // JJ/MM/AAAA à l'écran, AAAA-MM-JJ à l'envoi (une date illisible était ignorée en silence)
    const opens = dateToIso(f.opens_at);
    const closes = dateToIso(f.closes_at);
    if (opens === null) { Alert.alert('Ouverture', 'Date invalide : utilisez JJ/MM/AAAA.'); return; }
    if (closes === null) { Alert.alert('Clôture', 'Date invalide : utilisez JJ/MM/AAAA.'); return; }
    if (opens && closes && closes < opens) { Alert.alert('Clôture', 'La date de clôture précède la date d’ouverture.'); return; }
    onSubmit({
      name: f.name.trim(),
      year: f.year.trim(),
      description: f.description.trim(),
      opens_at: opens,
      closes_at: closes,
      is_active: active,
      renews_membership: renews,
      tiers: tiers.filter((t) => t.name.trim()).map((t) => ({ name: t.name.trim(), amount: t.amount })),
    });
  };

  return (
    <FormShell title="Nouvelle campagne" onBack={onBack} onSubmit={submit} submitLabel="Créer la campagne" submitting={submitting} error={error}>
      <Field label="Nom de la campagne *" value={f.name} onChangeText={set('name')} autoCapitalize="sentences" placeholder="Ex : Adhésion 2026" />
      <Field label="Année" value={f.year} onChangeText={set('year')} keyboardType="number-pad" />

      <View style={styles.switchRow}>
        <View style={{ flex: 1, paddingRight: 12 }}>
          <Text style={styles.switchLabel}>Campagne active</Text>
          <Text style={styles.switchSub}>Les adhérents peuvent y cotiser dès maintenant.</Text>
        </View>
        <Switch value={active} onValueChange={setActive} trackColor={{ true: BRAND }} accessibilityLabel="Campagne active" />
      </View>

      <Text style={styles.fLabel}>Ces paiements renouvellent l’adhésion (12 mois)</Text>
      <Segmented options={[{ value: '', label: 'Automatique' }, { value: '1', label: 'Oui' }, { value: '0', label: 'Non' }]} value={renews} onChange={setRenews} />
      <Text style={[styles.fHint, { marginBottom: 14 }]}>
        {renews === '1' ? 'Le payeur est à jour de son adhésion.'
          : renews === '0' ? 'Participation aux frais, billetterie, don… : l’adhésion n’est pas prolongée.'
          : 'Oui si le nom contient « adhésion » ou « cotisation ».'}
      </Text>

      <View style={styles.formRow2}>
        <View style={{ flex: 1 }}><Field label="Ouverture" value={f.opens_at} onChangeText={set('opens_at')} placeholder="JJ/MM/AAAA" keyboardType="numbers-and-punctuation" autoCapitalize="none" /></View>
        <View style={{ width: 12 }} />
        <View style={{ flex: 1 }}><Field label="Clôture" value={f.closes_at} onChangeText={set('closes_at')} placeholder="JJ/MM/AAAA" keyboardType="numbers-and-punctuation" autoCapitalize="none" /></View>
      </View>

      <Text style={[styles.formCardTitle, { marginTop: 6 }]}>Tarifs proposés</Text>
      {tiers.map((t, i) => (
        <View key={i} style={styles.stepEditRow}>
          <TextInput style={[styles.fInput, { flex: 1.6 }]} value={t.name} onChangeText={(v) => setTier(i, 'name', v)}
            placeholder={'Tarif ' + (i + 1) + ' (ex : Adulte)'} placeholderTextColor="#B6C0CC" accessibilityLabel={'Nom du tarif ' + (i + 1)} />
          <TextInput style={[styles.fInput, { width: 92, marginLeft: 8 }]} value={t.amount} onChangeText={(v) => setTier(i, 'amount', v)}
            placeholder="€" placeholderTextColor="#B6C0CC" keyboardType="decimal-pad" accessibilityLabel={'Montant du tarif ' + (i + 1)} />
          {tiers.length > 1 && (
            <TouchableOpacity accessibilityRole="button" accessibilityLabel="Retirer le tarif" onPress={() => rmTier(i)} hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }} style={{ marginLeft: 8 }}>
              <Ionicons name="close-circle" size={22} color="#CBD5D1" />
            </TouchableOpacity>
          )}
        </View>
      ))}
      <TouchableOpacity accessibilityRole="button" style={[styles.addLineBtn, { marginTop: 4 }]} onPress={addTier} activeOpacity={0.8}>
        <Ionicons name="add" size={18} color={BRAND} /><Text style={styles.addLineTxt}>Ajouter un tarif</Text>
      </TouchableOpacity>

      <View style={{ height: 18 }} />
      <Field label="Description" value={f.description} onChangeText={set('description')} multiline numberOfLines={3}
        style={[styles.fInput, { height: 90, textAlignVertical: 'top' }]} hint="Ce que finance la cotisation, conditions…" />
    </FormShell>
  );
}

// ── Nouvel événement d'agenda (natif) ─────────────────────────────────
// `edit` : mêmes champs en modification. Les valeurs viennent de app-event.php,
// qui renvoie des dates déjà découpées pour éviter un nouvel aller-retour.
function EventForm({ onBack, onSubmit, submitting, error, projects, edit }) {
  const projs = projects || [];
  const e = edit || null;
  const [f, setF] = useState({
    title: e ? (e.title || '') : '',
    location: e ? (e.location || '') : '',
    description: e ? (e.description || '') : '',
    start_date: (e && e.start_date) || todayISO(),
    start_time: (e && e.start_time) || '14:00',
    end_date: (e && e.end_date) || (e && e.start_date) || todayISO(),
    end_time: (e && e.end_time) || '16:00',
  });
  const [allDay, setAllDay] = useState(!!(e && e.is_all_day));
  const [type, setType] = useState((e && e.event_type) || 'meeting');
  const [visibility, setVisibility] = useState((e && e.visibility) || 'organization');
  const [projectId, setProjectId] = useState((e && e.project_id) || 0);
  const [projPicker, setProjPicker] = useState(false);
  const set = (k) => (v) => setF((s) => ({ ...s, [k]: v }));
  const selProj = projs.find((p) => p.id === projectId) || null;

  const submit = () => {
    onSubmit({
      title: f.title.trim(),
      location: f.location.trim(),
      description: f.description.trim(),
      event_type: type,
      visibility,
      project_id: projectId || 0,
      is_all_day: allDay,
      start_date: f.start_date.trim(),
      start_time: f.start_time.trim(),
      end_date: f.end_date.trim(),
      end_time: f.end_time.trim(),
    });
  };

  return (
    <FormShell title={e ? 'Modifier l’événement' : 'Nouvel événement'} onBack={onBack} onSubmit={submit}
      submitLabel={e ? 'Enregistrer' : "Ajouter à l'agenda"} submitting={submitting} error={error}>
      <Field label="Titre *" value={f.title} onChangeText={set('title')} autoCapitalize="sentences" placeholder="Ex : Réunion du bureau" />
      <Text style={styles.fLabel}>Type</Text>
      <Segmented options={[{ value: 'meeting', label: 'Réunion' }, { value: 'workshop', label: 'Atelier' }, { value: 'deadline', label: 'Échéance' }, { value: 'other', label: 'Autre' }]} value={type} onChange={setType} />

      <View style={[styles.switchRow, { marginTop: 16 }]}>
        <View style={{ flex: 1, paddingRight: 12 }}>
          <Text style={styles.switchLabel}>Journée entière</Text>
          <Text style={styles.switchSub}>Sans heure précise.</Text>
        </View>
        <Switch value={allDay} onValueChange={setAllDay} trackColor={{ true: BRAND }} accessibilityLabel="Journée entière" />
      </View>

      <View style={styles.formRow2}>
        <View style={{ flex: 1 }}><Field label="Date début *" value={f.start_date} onChangeText={set('start_date')} placeholder="AAAA-MM-JJ" autoCapitalize="none" /></View>
        {!allDay && <View style={{ width: 12 }} />}
        {!allDay && <View style={{ width: 110 }}><Field label="Heure" value={f.start_time} onChangeText={set('start_time')} placeholder="HH:MM" autoCapitalize="none" /></View>}
      </View>
      <View style={styles.formRow2}>
        <View style={{ flex: 1 }}><Field label="Date fin *" value={f.end_date} onChangeText={set('end_date')} placeholder="AAAA-MM-JJ" autoCapitalize="none" /></View>
        {!allDay && <View style={{ width: 12 }} />}
        {!allDay && <View style={{ width: 110 }}><Field label="Heure" value={f.end_time} onChangeText={set('end_time')} placeholder="HH:MM" autoCapitalize="none" /></View>}
      </View>

      <Field label="Lieu" value={f.location} onChangeText={set('location')} autoCapitalize="sentences" placeholder="Ex : Salle des fêtes" />

      <View style={styles.formCardHead}><Text style={styles.formCardTitle}>Projet lié</Text>
        {projs.length > 0 && <TouchableOpacity accessibilityRole="button" onPress={() => setProjPicker(true)} activeOpacity={0.7}><Text style={styles.formLink}>{selProj ? 'Changer' : 'Choisir'}</Text></TouchableOpacity>}
      </View>
      {selProj ? (
        <View style={styles.pickedClient}>
          <View style={{ flex: 1 }}><Text style={styles.pickedName}>{selProj.name}</Text>{!!selProj.folder && <Text style={styles.projPersonRole}>{selProj.folder}</Text>}</View>
          <TouchableOpacity accessibilityRole="button" accessibilityLabel="Retirer" onPress={() => setProjectId(0)} hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}><Ionicons name="close-circle" size={22} color="#CBD5D1" /></TouchableOpacity>
        </View>
      ) : (
        <TouchableOpacity accessibilityRole="button" style={[styles.projPickBtn, !projs.length && { opacity: 0.55 }]} activeOpacity={0.8} disabled={!projs.length} onPress={() => setProjPicker(true)}>
          <Ionicons name="folder-outline" size={18} color={BRAND} />
          <Text style={styles.projPickTxt}>{projs.length ? 'Associer à un projet (optionnel)' : 'Aucun projet'}</Text>
        </TouchableOpacity>
      )}

      <View style={{ height: 18 }} />
      <Text style={styles.fLabel}>Visibilité</Text>
      <Segmented options={[{ value: 'organization', label: 'Organisation' }, { value: 'public', label: 'Public' }]} value={visibility} onChange={setVisibility} />
      <View style={{ height: 14 }} />
      <Field label="Description" value={f.description} onChangeText={set('description')} multiline numberOfLines={3} style={[styles.fInput, { height: 90, textAlignVertical: 'top' }]} />

      <SheetPicker visible={projPicker} title="Projet lié" onClose={() => setProjPicker(false)} selected={projectId}
        onPick={setProjectId} options={projs.map((p) => ({ value: p.id, label: p.name, sub: p.folder }))} />
    </FormShell>
  );
}

// ── Nouvelle demande de subvention (natif) ────────────────────────────
const GRANT_FUNDERS = [
  { value: 'etat', label: 'État' }, { value: 'region', label: 'Région' }, { value: 'departement', label: 'Département' },
  { value: 'commune', label: 'Commune' }, { value: 'epci', label: 'EPCI (intercommunalité)' }, { value: 'caf', label: 'CAF' },
  { value: 'fondation', label: 'Fondation' }, { value: 'entreprise', label: 'Entreprise / mécénat' }, { value: 'europe', label: 'Europe' },
  { value: 'autre', label: 'Autre' },
];
function GrantForm({ onBack, onSubmit, submitting, error, projects }) {
  const projs = projects || [];
  const [f, setF] = useState({ name: '', funder: '', amount_requested: '', amount_granted: '', deadline_apply: '', description: '' });
  const [funderType, setFunderType] = useState('commune');
  const [status, setStatus] = useState('draft');
  const [projectId, setProjectId] = useState(0);
  const [ftPicker, setFtPicker] = useState(false);
  const [projPicker, setProjPicker] = useState(false);
  const [steps, setSteps] = useState(['Constituer le dossier', 'Déposer la demande', 'Relancer le financeur']);
  const setStep = (i, v) => setSteps((s) => s.map((x, j) => (j === i ? v : x)));
  const addStep = () => setSteps((s) => [...s, '']);
  const rmStep = (i) => setSteps((s) => s.filter((_, j) => j !== i));
  const set = (k) => (v) => setF((s) => ({ ...s, [k]: v }));
  const selProj = projs.find((p) => p.id === projectId) || null;
  const selFunder = GRANT_FUNDERS.find((x) => x.value === funderType) || GRANT_FUNDERS[GRANT_FUNDERS.length - 1];

  const submit = () => {
    const deadline = dateToIso(f.deadline_apply);
    if (deadline === null) { Alert.alert('Date limite de dépôt', 'Date invalide : utilisez JJ/MM/AAAA.'); return; }
    onSubmit({
      name: f.name.trim(),
      funder: f.funder.trim(),
      funder_type: funderType,
      status,
      amount_requested: f.amount_requested,
      // « Bilan rendu » est aussi une subvention accordée (même règle que le serveur)
      amount_granted: (status === 'granted' || status === 'reported') ? f.amount_granted : '',
      deadline_apply: deadline,
      project_id: projectId || 0,
      description: f.description.trim(),
      steps: steps.map((s) => s.trim()).filter(Boolean),
    });
  };

  return (
    <FormShell title="Nouvelle subvention" onBack={onBack} onSubmit={submit} submitLabel="Créer la demande" submitting={submitting} error={error}>
      <Field label="Nom de la demande *" value={f.name} onChangeText={set('name')} autoCapitalize="sentences" placeholder="Ex : Fonds de développement 2026" />
      <Field label="Financeur *" value={f.funder} onChangeText={set('funder')} autoCapitalize="words" placeholder="Ex : Mairie de Lyon" />

      <View style={styles.formCardHead}><Text style={styles.formCardTitle}>Type de financeur</Text>
        <TouchableOpacity accessibilityRole="button" onPress={() => setFtPicker(true)} activeOpacity={0.7}><Text style={styles.formLink}>Changer</Text></TouchableOpacity>
      </View>
      <TouchableOpacity accessibilityRole="button" style={styles.projPickBtn} activeOpacity={0.8} onPress={() => setFtPicker(true)}>
        <Ionicons name="business-outline" size={18} color={BRAND} />
        <Text style={styles.projPickTxt}>{selFunder.label}</Text>
      </TouchableOpacity>

      <View style={{ height: 18 }} />
      <Text style={styles.fLabel}>Statut</Text>
      <Segmented options={[{ value: 'draft', label: 'Brouillon' }, { value: 'submitted', label: 'Déposé' }, { value: 'granted', label: 'Accordé' }]} value={status} onChange={setStatus} />
      <View style={{ height: 14 }} />

      <Field label="Montant demandé (€)" value={f.amount_requested} onChangeText={set('amount_requested')} keyboardType="decimal-pad" />
      {(status === 'granted' || status === 'reported') && <Field label="Montant accordé (€)" value={f.amount_granted} onChangeText={set('amount_granted')} keyboardType="decimal-pad" />}
      <Field label="Date limite de dépôt" value={f.deadline_apply} onChangeText={set('deadline_apply')} placeholder="JJ/MM/AAAA" keyboardType="numbers-and-punctuation" autoCapitalize="none" hint="Format JJ/MM/AAAA (optionnel)." />

      <View style={styles.formCardHead}><Text style={styles.formCardTitle}>Projet lié</Text>
        {projs.length > 0 && <TouchableOpacity accessibilityRole="button" onPress={() => setProjPicker(true)} activeOpacity={0.7}><Text style={styles.formLink}>{selProj ? 'Changer' : 'Choisir'}</Text></TouchableOpacity>}
      </View>
      {selProj ? (
        <View style={styles.pickedClient}>
          <View style={{ flex: 1 }}><Text style={styles.pickedName}>{selProj.name}</Text>{!!selProj.folder && <Text style={styles.projPersonRole}>{selProj.folder}</Text>}</View>
          <TouchableOpacity accessibilityRole="button" accessibilityLabel="Retirer" onPress={() => setProjectId(0)} hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}><Ionicons name="close-circle" size={22} color="#CBD5D1" /></TouchableOpacity>
        </View>
      ) : (
        <TouchableOpacity accessibilityRole="button" style={[styles.projPickBtn, !projs.length && { opacity: 0.55 }]} activeOpacity={0.8} disabled={!projs.length} onPress={() => setProjPicker(true)}>
          <Ionicons name="folder-outline" size={18} color={BRAND} />
          <Text style={styles.projPickTxt}>{projs.length ? 'Associer à un projet (optionnel)' : 'Aucun projet'}</Text>
        </TouchableOpacity>
      )}

      <View style={{ height: 18 }} />
      <Text style={styles.formCardTitle}>Étapes du dossier</Text>
      {steps.map((s, i) => (
        <View key={i} style={styles.stepEditRow}>
          <Text style={styles.stepEditIdx}>{i + 1}</Text>
          <TextInput style={[styles.fInput, { flex: 1 }]} value={s} onChangeText={(v) => setStep(i, v)} placeholder={'Étape ' + (i + 1)} placeholderTextColor="#B6C0CC" accessibilityLabel={'Étape ' + (i + 1)} />
          {steps.length > 1 && (
            <TouchableOpacity accessibilityRole="button" accessibilityLabel="Retirer l'étape" onPress={() => rmStep(i)} hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }} style={{ marginLeft: 8 }}>
              <Ionicons name="close-circle" size={22} color="#CBD5D1" />
            </TouchableOpacity>
          )}
        </View>
      ))}
      <TouchableOpacity accessibilityRole="button" style={[styles.addLineBtn, { marginTop: 4 }]} onPress={addStep} activeOpacity={0.8}>
        <Ionicons name="add" size={18} color={BRAND} /><Text style={styles.addLineTxt}>Ajouter une étape</Text>
      </TouchableOpacity>

      <View style={{ height: 18 }} />
      <Field label="Description / objet" value={f.description} onChangeText={set('description')} multiline numberOfLines={3} style={[styles.fInput, { height: 90, textAlignVertical: 'top' }]} />

      <SheetPicker visible={ftPicker} title="Type de financeur" onClose={() => setFtPicker(false)} selected={funderType}
        onPick={setFunderType} options={GRANT_FUNDERS} />
      <SheetPicker visible={projPicker} title="Projet lié" onClose={() => setProjPicker(false)} selected={projectId}
        onPick={setProjectId} options={projs.map((p) => ({ value: p.id, label: p.name, sub: p.folder }))} />
    </FormShell>
  );
}

function BillingForm({ mode, edit, onBack, onSubmit, submitting, error, clients, defaultDueDays }) {
  const isQuote = mode === 'quote';
  const ei = edit && edit.invoice ? edit.invoice : null;
  const [client, setClient] = useState(ei
    ? { id: ei.client_id || 0, client_type: 'company', display_name: ei.client || '', email: ei.client_email || '', phone: '', address_city: '' }
    : { id: 0, client_type: 'company', display_name: '', email: '', phone: '', address_city: '' });
  const [lines, setLines] = useState(edit && edit.lines && edit.lines.length
    ? edit.lines.map((l) => ({ designation: l.label || '', quantity: String(l.qty ?? 1), unit_price_ht: String(l.unit ?? ''), vat_rate: l.vat != null ? String(l.vat) : '' }))
    : [{ designation: '', quantity: '1', unit_price_ht: '', vat_rate: '20' }]);
  const [status, setStatus] = useState(ei ? (ei.status === 'draft' ? 'draft' : (isQuote ? 'sent' : 'pending')) : (isQuote ? 'draft' : 'pending'));
  // Nouvelle facture : délai des paramètres de facturation (default_due_days de
  // /api/app-invoices.php), 30 jours sans cette information (ancien serveur).
  const orgDue = parseInt(defaultDueDays, 10);
  const dueFallback = orgDue >= 0 && orgDue <= 365 ? orgDue : 30;
  // Édition : le délai réel de la pièce. 0 jour (paiement à réception) reste 0 pour une facture ;
  // seul un devis sans durée de validité retombe à 30 jours.
  const eiRaw = ei ? (isQuote ? ei.validity_days : ei.due_days) : null;
  const eiDays = eiRaw === null || eiRaw === undefined || eiRaw === '' ? NaN : Number(eiRaw);
  const [dueDays, setDueDays] = useState(ei
    ? String(isQuote ? (eiDays > 0 ? eiDays : 30) : (Number.isFinite(eiDays) && eiDays >= 0 ? eiDays : 30))
    : String(isQuote ? 30 : dueFallback));
  const dueTouched = useRef(false);
  // Le délai de l'association arrive parfois après l'ouverture du formulaire
  useEffect(() => {
    if (!ei && !isQuote && !dueTouched.current) setDueDays(String(dueFallback));
  }, [dueFallback]); // eslint-disable-line react-hooks/exhaustive-deps
  const [pickerOpen, setPickerOpen] = useState(false);

  const setC = (k) => (v) => setClient((s) => ({ ...s, [k]: v, id: 0 }));
  const setLine = (i, k, v) => setLines((s) => s.map((l, j) => (j === i ? { ...l, [k]: v } : l)));
  const addLine = () => setLines((s) => [...s, { designation: '', quantity: '1', unit_price_ht: '', vat_rate: '20' }]);
  const rmLine = (i) => setLines((s) => (s.length > 1 ? s.filter((_, j) => j !== i) : s));
  const pickClient = (c) => { setClient({ id: c.id, display_name: c.name, email: c.email, client_type: c.type || 'company', phone: '', address_city: c.city || '' }); setPickerOpen(false); };

  const t = computeTotals(lines);
  const submit = () => {
    const payload = { lines, status };
    if (isQuote) payload.validity_days = parseInt(dueDays, 10) || 30;
    else {
      const dd = parseInt(dueDays, 10);
      payload.due_days = Number.isFinite(dd) && dd >= 0 ? dd : dueFallback;
    }
    if (client.id > 0) payload.client_id = client.id;
    else payload.client = { client_type: client.client_type, display_name: client.display_name, email: client.email, phone: client.phone, address_city: client.address_city };
    onSubmit(payload);
  };

  return (
    <FormShell title={ei ? (isQuote ? 'Modifier le devis' : 'Modifier la facture') : (isQuote ? 'Nouveau devis' : 'Nouvelle facture')} onBack={onBack} onSubmit={submit}
      submitLabel={ei ? 'Enregistrer les modifications' : (isQuote ? 'Créer le devis' : 'Créer la facture')} submitting={submitting} error={error}>

      <View style={styles.formCardHead}><Text style={styles.formCardTitle}>Client</Text>
        {clients && clients.length > 0 && (
          <TouchableOpacity accessibilityRole="button" onPress={() => setPickerOpen(true)} activeOpacity={0.7}><Text style={styles.formLink}>Choisir un client</Text></TouchableOpacity>
        )}
      </View>
      {client.id > 0 ? (
        <View style={styles.pickedClient}>
          <View style={{ flex: 1 }}>
            <Text style={styles.pickedName}>{client.display_name}</Text>
            <Text style={styles.pickedMail}>{client.email}</Text>
          </View>
          <TouchableOpacity accessibilityRole="button" accessibilityLabel="Fermer" onPress={() => setClient({ id: 0, client_type: 'company', display_name: '', email: '', phone: '', address_city: '' })} hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}>
            <Ionicons name="close-circle" size={22} color="#CBD5D1" />
          </TouchableOpacity>
        </View>
      ) : (
        <>
          <Segmented options={[{ value: 'company', label: 'Entreprise' }, { value: 'individual', label: 'Particulier' }]} value={client.client_type} onChange={setC('client_type')} />
          <View style={{ height: 12 }} />
          <Field label="Nom du client *" value={client.display_name} onChangeText={setC('display_name')} autoCapitalize="words" />
          <Field label="Email *" value={client.email} onChangeText={setC('email')} keyboardType="email-address" autoCapitalize="none" hint="Un email déjà connu réutilise le client existant." />
        </>
      )}

      <Text style={[styles.formCardTitle, { marginTop: 20 }]}>Lignes</Text>
      {lines.map((l, i) => (
        <View key={i} style={styles.lineCard}>
          <View style={styles.lineCardHead}>
            <Text style={styles.lineCardIdx}>Ligne {i + 1}</Text>
            {lines.length > 1 && (
              <TouchableOpacity accessibilityRole="button" accessibilityLabel="Supprimer" onPress={() => rmLine(i)} hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }}>
                <Ionicons name="trash-outline" size={18} color="#EF4444" />
              </TouchableOpacity>
            )}
          </View>
          <Field label="Désignation *" value={l.designation} onChangeText={(v) => setLine(i, 'designation', v)} />
          <View style={styles.line3}>
            <View style={{ flex: 1 }}><Field label="Qté" value={l.quantity} onChangeText={(v) => setLine(i, 'quantity', v)} keyboardType="decimal-pad" /></View>
            <View style={{ flex: 1.3 }}><Field label="P.U. HT €" value={l.unit_price_ht} onChangeText={(v) => setLine(i, 'unit_price_ht', v)} keyboardType="decimal-pad" /></View>
            <View style={{ flex: 1 }}><Field label="TVA %" value={l.vat_rate} onChangeText={(v) => setLine(i, 'vat_rate', v)} keyboardType="decimal-pad" /></View>
          </View>
        </View>
      ))}
      <TouchableOpacity accessibilityRole="button" style={styles.addLineBtn} onPress={addLine} activeOpacity={0.8}>
        <Ionicons name="add" size={18} color={BRAND} /><Text style={styles.addLineTxt}>Ajouter une ligne</Text>
      </TouchableOpacity>

      <View style={styles.totalsBox}>
        <View style={styles.dCardRow}><Text style={styles.dMuted}>Total HT</Text><Text style={styles.dMuted}>{fmtEuro(t.ht)}</Text></View>
        <View style={[styles.dCardRow, { marginTop: 4 }]}><Text style={styles.dMuted}>TVA</Text><Text style={styles.dMuted}>{fmtEuro(t.vat)}</Text></View>
        <View style={[styles.dCardRow, { marginTop: 8 }]}><Text style={styles.dCardLabel}>Total TTC</Text><Text style={styles.dTotal}>{fmtEuro(t.ttc)}</Text></View>
      </View>

      <View style={{ marginTop: 16 }}><Field label={isQuote ? 'Validité (jours)' : 'Échéance (jours)'} value={dueDays} onChangeText={(v) => { dueTouched.current = true; setDueDays(v); }} keyboardType="number-pad" /></View>

      {/* Un devis se crée toujours en brouillon : « Envoyé » le comptait comme envoyé alors que
          le client n'avait rien reçu. L'envoi réel se fait depuis la fiche du devis. */}
      {isQuote && !ei ? (
        <Text style={[styles.fHint, { marginTop: 4 }]}>Le devis est créé en brouillon : envoyez-le au client depuis sa fiche.</Text>
      ) : (
        <>
          <Text style={[styles.fLabel, { marginTop: 8 }]}>Statut</Text>
          <Segmented
            options={isQuote ? [{ value: 'draft', label: 'Brouillon' }, { value: 'sent', label: 'Envoyé' }] : [{ value: 'pending', label: 'À encaisser' }, { value: 'draft', label: 'Brouillon' }]}
            value={status} onChange={setStatus} />
        </>
      )}

      <Modal visible={pickerOpen} transparent animationType="slide" onRequestClose={() => setPickerOpen(false)}>
        <Pressable style={styles.sheetBackdrop} onPress={() => setPickerOpen(false)}>
          <Pressable style={[styles.sheet, sheetInset(), { maxHeight: '70%' }]}>
            <View style={styles.sheetHandle} />
            <Text style={styles.sheetTitle}>Clients existants</Text>
            <ScrollView>
              {(clients || []).map((c) => (
                <TouchableOpacity accessibilityRole="button" key={c.id} style={styles.qaRow} activeOpacity={0.7} onPress={() => pickClient(c)}>
                  <View style={[styles.personAvatar, { backgroundColor: '#2563EB', width: 40, height: 40, borderRadius: 12, marginRight: 12 }]}><Text style={styles.personAvatarTxt}>{c.initials}</Text></View>
                  <View style={{ flex: 1 }}><Text style={styles.qaLabel}>{c.name}</Text><Text style={styles.pickedMail}>{c.email}</Text></View>
                </TouchableOpacity>
              ))}
            </ScrollView>
          </Pressable>
        </Pressable>
      </Modal>
    </FormShell>
  );
}

const PROJ_REF_ROLES = ['admin', 'coordinator', 'referent'];
// canCreateFolders / canViewFinances : drapeaux de /api/app-folders.php (null = ancien serveur,
// le formulaire garde alors le champ « Nouveau dossier » et le budget).
function ProjectForm({ onBack, onSubmit, submitting, error, folders, members, canCreateFolders, canViewFinances }) {
  const newFolderOk = canCreateFolders !== false;
  const budgetOk = canViewFinances !== false;
  const [name, setName] = useState('');
  const [folderId, setFolderId] = useState(0);
  const [newFolder, setNewFolder] = useState('');
  const [pickerOpen, setPickerOpen] = useState(false);
  const [steps, setSteps] = useState(['Préparation', 'Organisation', 'Réalisation', 'Bilan']);
  const [description, setDescription] = useState('');
  const [budget, setBudget] = useState('');
  const [referentId, setReferentId] = useState(0);
  const [teamIds, setTeamIds] = useState([]);
  const [refPickerOpen, setRefPickerOpen] = useState(false);
  const [teamPickerOpen, setTeamPickerOpen] = useState(false);
  // Recherche dans les listes de personnes (tous les adhérents d'une grande association)
  const [refQ, setRefQ] = useState('');
  const [teamQ, setTeamQ] = useState('');
  useEffect(() => { if (!refPickerOpen) setRefQ(''); }, [refPickerOpen]);
  useEffect(() => { if (!teamPickerOpen) setTeamQ(''); }, [teamPickerOpen]);

  const allMembers = members || [];
  const referents = allMembers.filter((m) => PROJ_REF_ROLES.includes(m.role));
  const findPeople = (list, q) => {
    const needle = list.length > 12 ? q.trim().toLowerCase() : '';
    if (!needle) return list;
    return list.filter((m) => (String(m.name || '') + ' ' + String(m.email || '') + ' ' + String(m.role_label || '')).toLowerCase().indexOf(needle) !== -1);
  };
  const shownReferents = findPeople(referents, refQ);
  const shownTeam = findPeople(allMembers, teamQ);
  const selReferent = allMembers.find((m) => m.id === referentId);
  const toggleTeam = (id) => setTeamIds((t) => (t.includes(id) ? t.filter((x) => x !== id) : [...t, id]));

  const setStep = (i, v) => setSteps((s) => s.map((x, j) => (j === i ? v : x)));
  const addStep = () => setSteps((s) => [...s, '']);
  const rmStep = (i) => setSteps((s) => (s.length > 4 ? s.filter((_, j) => j !== i) : s));
  const selFolder = folders && folders.find((f) => f.id === folderId);

  const submit = () => {
    if (!newFolderOk && !(folderId > 0)) {
      Alert.alert('Dossier', (folders && folders.length) ? 'Choisissez le dossier du projet.' : 'Aucun dossier disponible : demandez à un administrateur d’en créer un.');
      return;
    }
    const payload = {
      name,
      steps: steps.map((t) => ({ title: t })).filter((x) => x.title.trim() !== ''),
      description,
      referent_id: referentId || 0,
      member_ids: teamIds,
    };
    // Budget : seulement pour les droits finances (le serveur l'ignore sinon)
    if (budgetOk) payload.budget_planned = budget;
    if (folderId > 0) payload.folder_id = folderId; else payload.new_folder = newFolder;
    onSubmit(payload);
  };

  return (
    <FormShell title="Nouveau projet" onBack={onBack} onSubmit={submit} submitLabel="Créer le projet" submitting={submitting} error={error}>
      <Field label="Nom du projet *" value={name} onChangeText={setName} autoCapitalize="sentences" />

      <View style={styles.formCardHead}><Text style={styles.formCardTitle}>Dossier</Text>
        {folders && folders.length > 0 && (
          <TouchableOpacity accessibilityRole="button" onPress={() => setPickerOpen(true)} activeOpacity={0.7}><Text style={styles.formLink}>Choisir un dossier</Text></TouchableOpacity>
        )}
      </View>
      {selFolder ? (
        <View style={styles.pickedClient}>
          <View style={{ flex: 1 }}><Text style={styles.pickedName}>{selFolder.name}</Text></View>
          <TouchableOpacity accessibilityRole="button" accessibilityLabel="Fermer" onPress={() => setFolderId(0)} hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}><Ionicons name="close-circle" size={22} color="#CBD5D1" /></TouchableOpacity>
        </View>
      ) : newFolderOk ? (
        <Field label="Nouveau dossier *" value={newFolder} onChangeText={setNewFolder} placeholder="Ex : Événements 2026" autoCapitalize="sentences" hint="Un dossier regroupe vos projets." />
      ) : (
        <TouchableOpacity accessibilityRole="button" style={[styles.projPickBtn, !(folders && folders.length) && { opacity: 0.55 }]} activeOpacity={0.8}
          disabled={!(folders && folders.length)} onPress={() => setPickerOpen(true)}>
          <Ionicons name="folder-outline" size={18} color={BRAND} />
          <Text style={styles.projPickTxt}>{folders && folders.length ? 'Choisir un dossier *' : 'Aucun dossier : un administrateur doit en créer un'}</Text>
        </TouchableOpacity>
      )}

      <Text style={[styles.formCardTitle, { marginTop: 20 }]}>Étapes (4 minimum)</Text>
      {steps.map((s, i) => (
        <View key={i} style={styles.stepEditRow}>
          <Text style={styles.stepEditIdx}>{i + 1}</Text>
          <TextInput style={[styles.fInput, { flex: 1 }]} value={s} onChangeText={(v) => setStep(i, v)} placeholder={'Étape ' + (i + 1)} placeholderTextColor="#B6C0CC" />
          {steps.length > 4 && (
            <TouchableOpacity accessibilityRole="button" accessibilityLabel="Fermer" onPress={() => rmStep(i)} hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }} style={{ marginLeft: 8 }}>
              <Ionicons name="close-circle" size={22} color="#CBD5D1" />
            </TouchableOpacity>
          )}
        </View>
      ))}
      <TouchableOpacity accessibilityRole="button" style={[styles.addLineBtn, { marginTop: 4 }]} onPress={addStep} activeOpacity={0.8}>
        <Ionicons name="add" size={18} color={BRAND} /><Text style={styles.addLineTxt}>Ajouter une étape</Text>
      </TouchableOpacity>

      <View style={{ height: 18 }} />

      {/* Référent du projet */}
      <View style={styles.formCardHead}><Text style={styles.formCardTitle}>Référent du projet</Text>
        {referents.length > 0 && <TouchableOpacity accessibilityRole="button" onPress={() => setRefPickerOpen(true)} activeOpacity={0.7}><Text style={styles.formLink}>{selReferent ? 'Changer' : 'Choisir'}</Text></TouchableOpacity>}
      </View>
      {selReferent ? (
        <View style={styles.pickedClient}>
          <View style={[styles.projPersonAv, { backgroundColor: selReferent.color || BRAND }]}><Text style={styles.projPersonAvTxt}>{selReferent.initials}</Text></View>
          <View style={{ flex: 1 }}><Text style={styles.pickedName}>{selReferent.name}</Text><Text style={styles.projPersonRole}>{selReferent.role_label || 'Référent'}</Text></View>
          <TouchableOpacity accessibilityRole="button" accessibilityLabel="Fermer" onPress={() => setReferentId(0)} hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}><Ionicons name="close-circle" size={22} color="#CBD5D1" /></TouchableOpacity>
        </View>
      ) : (
        <TouchableOpacity accessibilityRole="button" style={[styles.projPickBtn, !referents.length && { opacity: 0.55 }]} activeOpacity={0.8} disabled={!referents.length} onPress={() => setRefPickerOpen(true)}>
          <Ionicons name="star-outline" size={18} color={BRAND} />
          <Text style={styles.projPickTxt}>{referents.length ? 'Désigner un référent' : 'Aucun référent disponible'}</Text>
        </TouchableOpacity>
      )}

      {/* Équipe du projet */}
      <View style={[styles.formCardHead, { marginTop: 20 }]}><Text style={styles.formCardTitle}>Équipe du projet</Text>
        {allMembers.length > 0 && <TouchableOpacity accessibilityRole="button" onPress={() => setTeamPickerOpen(true)} activeOpacity={0.7}><Text style={styles.formLink}>Ajouter</Text></TouchableOpacity>}
      </View>
      {teamIds.length === 0 ? (
        <TouchableOpacity accessibilityRole="button" style={[styles.projPickBtn, !allMembers.length && { opacity: 0.55 }]} activeOpacity={0.8} disabled={!allMembers.length} onPress={() => setTeamPickerOpen(true)}>
          <Ionicons name="people-outline" size={18} color={BRAND} />
          <Text style={styles.projPickTxt}>{allMembers.length ? 'Ajouter des participants' : 'Aucun membre disponible'}</Text>
        </TouchableOpacity>
      ) : (
        <View style={styles.projTeamWrap}>
          {teamIds.map((id) => {
            const m = allMembers.find((x) => x.id === id);
            if (!m) return null;
            return (
              <TouchableOpacity accessibilityRole="button" key={id} style={styles.projTeamChip} activeOpacity={0.8} onPress={() => toggleTeam(id)}>
                <View style={[styles.projTeamAv, { backgroundColor: m.color || BRAND }]}><Text style={styles.projTeamAvTxt}>{m.initials}</Text></View>
                <Text style={styles.projTeamName}>{m.name}</Text>
                <Ionicons name="close" size={15} color="#8A968F" />
              </TouchableOpacity>
            );
          })}
        </View>
      )}

      <View style={{ height: 18 }} />
      <Field label="Description" value={description} onChangeText={setDescription} multiline numberOfLines={3} style={[styles.fInput, { height: 90, textAlignVertical: 'top' }]} />
      {budgetOk && <Field label="Budget prévu (€)" value={budget} onChangeText={setBudget} keyboardType="decimal-pad" />}

      {/* Picker référent */}
      <Modal visible={refPickerOpen} transparent animationType="slide" onRequestClose={() => setRefPickerOpen(false)}>
        <Pressable style={styles.sheetBackdrop} onPress={() => setRefPickerOpen(false)}>
          <Pressable style={[styles.sheet, sheetInset(), { maxHeight: '70%' }]}>
            <View style={styles.sheetHandle} />
            <Text style={styles.sheetTitle}>Référent du projet</Text>
            {referents.length > 12 ? (
              <View style={[mailStyles.searchBox, { marginHorizontal: 0, marginTop: 0 }]}>
                <Ionicons name="search" size={16} color={INK_3} />
                <TextInput style={mailStyles.searchInput} value={refQ} onChangeText={setRefQ} placeholder="Rechercher" placeholderTextColor={INK_3}
                  autoCorrect={false} returnKeyType="search" accessibilityLabel="Rechercher : Référent du projet" />
              </View>
            ) : null}
            <ScrollView keyboardShouldPersistTaps="handled">
              {shownReferents.length === 0 && refQ.trim() ? <Text style={[styles.dMuted, { paddingVertical: 14 }]}>Aucun résultat.</Text> : null}
              {shownReferents.map((m) => (
                <TouchableOpacity accessibilityRole="button" key={m.id} style={styles.qaRow} activeOpacity={0.7} onPress={() => { setReferentId(m.id); setRefPickerOpen(false); }}>
                  <View style={[styles.projPersonAv, { backgroundColor: m.color || BRAND, marginRight: 12 }]}><Text style={styles.projPersonAvTxt}>{m.initials}</Text></View>
                  <View style={{ flex: 1 }}><Text style={styles.qaLabel}>{m.name}</Text><Text style={styles.projPersonRole}>{m.role_label || m.role}</Text></View>
                  {referentId === m.id && <Ionicons name="checkmark-circle" size={22} color={BRAND} />}
                </TouchableOpacity>
              ))}
            </ScrollView>
          </Pressable>
        </Pressable>
      </Modal>

      {/* Picker équipe (multi) */}
      <Modal visible={teamPickerOpen} transparent animationType="slide" onRequestClose={() => setTeamPickerOpen(false)}>
        <Pressable style={styles.sheetBackdrop} onPress={() => setTeamPickerOpen(false)}>
          <Pressable style={[styles.sheet, sheetInset(), { maxHeight: '75%' }]}>
            <View style={styles.sheetHandle} />
            <Text style={styles.sheetTitle}>Équipe du projet</Text>
            {allMembers.length > 12 ? (
              <View style={[mailStyles.searchBox, { marginHorizontal: 0, marginTop: 0 }]}>
                <Ionicons name="search" size={16} color={INK_3} />
                <TextInput style={mailStyles.searchInput} value={teamQ} onChangeText={setTeamQ} placeholder="Rechercher" placeholderTextColor={INK_3}
                  autoCorrect={false} returnKeyType="search" accessibilityLabel="Rechercher : Équipe du projet" />
              </View>
            ) : null}
            <ScrollView keyboardShouldPersistTaps="handled">
              {shownTeam.length === 0 && teamQ.trim() ? <Text style={[styles.dMuted, { paddingVertical: 14 }]}>Aucun résultat.</Text> : null}
              {shownTeam.map((m) => {
                const on = teamIds.includes(m.id);
                return (
                  <TouchableOpacity accessibilityRole="button" key={m.id} style={styles.qaRow} activeOpacity={0.7} onPress={() => toggleTeam(m.id)}>
                    <View style={[styles.projPersonAv, { backgroundColor: m.color || BRAND, marginRight: 12 }]}><Text style={styles.projPersonAvTxt}>{m.initials}</Text></View>
                    <View style={{ flex: 1 }}><Text style={styles.qaLabel}>{m.name}</Text><Text style={styles.projPersonRole}>{m.role_label || m.role}</Text></View>
                    <Ionicons name={on ? 'checkbox' : 'square-outline'} size={22} color={on ? BRAND : '#CBD5D1'} />
                  </TouchableOpacity>
                );
              })}
            </ScrollView>
            <TouchableOpacity accessibilityRole="button" style={styles.projTeamDone} activeOpacity={0.9} onPress={() => setTeamPickerOpen(false)}>
              <Text style={styles.projTeamDoneTxt}>Valider ({teamIds.length})</Text>
            </TouchableOpacity>
          </Pressable>
        </Pressable>
      </Modal>

      <Modal visible={pickerOpen} transparent animationType="slide" onRequestClose={() => setPickerOpen(false)}>
        <Pressable style={styles.sheetBackdrop} onPress={() => setPickerOpen(false)}>
          <Pressable style={[styles.sheet, sheetInset(), { maxHeight: '70%' }]}>
            <View style={styles.sheetHandle} />
            <Text style={styles.sheetTitle}>Dossiers</Text>
            <ScrollView>
              {(folders || []).map((fo) => (
                <TouchableOpacity accessibilityRole="button" key={fo.id} style={styles.qaRow} activeOpacity={0.7} onPress={() => { setFolderId(fo.id); setPickerOpen(false); }}>
                  <View style={[styles.shortcutIcon, { marginRight: 12 }]}><Ionicons name="folder" size={20} color={BRAND} /></View>
                  <Text style={styles.qaLabel}>{fo.name}</Text>
                </TouchableOpacity>
              ))}
            </ScrollView>
          </Pressable>
        </Pressable>
      </Modal>
    </FormShell>
  );
}

const EXPENSE_CATS = ['Matériel', 'Fournitures', 'Alimentation', 'Transport', 'Location', 'Télécom', 'Prestations externes', 'Frais administratifs', 'Autre'];

// teamOnly : des projets ont été retirés de la liste (can_add_expense false : hors de leur équipe)
function ExpenseForm({ onBack, onSubmit, submitting, error, projects, preProject, scanData, scanning, onScan, teamOnly, aiOff, aiLocked, onAiReport }) {
  const [projectId, setProjectId] = useState(preProject || 0);
  const [pickerOpen, setPickerOpen] = useState(false);
  const [supplier, setSupplier] = useState('');
  const [category, setCategory] = useState('');
  const [mode, setMode] = useState('ttc');
  const [vat, setVat] = useState('20');
  const [amount, setAmount] = useState('');
  const [date, setDate] = useState('');
  const [desc, setDesc] = useState('');
  const [tempFile, setTempFile] = useState('');
  const [scanned, setScanned] = useState(false);

  // Applique les données extraites par l'IA
  useEffect(() => {
    if (!scanData) return;
    if (scanData.supplier_name) setSupplier(String(scanData.supplier_name));
    if (scanData.invoice_date) setDate(String(scanData.invoice_date));
    if (scanData.amount_ttc != null) { setAmount(String(scanData.amount_ttc)); setMode('ttc'); }
    if (scanData.vat_rate != null) setVat(String(scanData.vat_rate));
    if (scanData.category) setCategory(String(scanData.category));
    if (scanData.description) setDesc(String(scanData.description));
    if (scanData.temp_file) setTempFile(String(scanData.temp_file));
    setScanned(true);
  }, [scanData]);

  const selProject = projects && projects.find((p) => p.id === projectId);
  const submit = () => {
    onSubmit({
      project_id: projectId, supplier_name: supplier, category, description: desc,
      amount_mode: mode, vat_rate: vat, amount_ttc: mode !== 'ht' ? amount : '', amount_ht: mode === 'ht' ? amount : '',
      invoice_date: date, temp_file: tempFile,
    });
  };

  return (
    <FormShell title="Facture de projet" onBack={onBack} onSubmit={submit} submitLabel="Ajouter au projet" submitting={submitting} error={error}>
      <Text style={styles.fLabel}>Projet</Text>
      <TouchableOpacity accessibilityRole="button" style={styles.selectRow} activeOpacity={0.8} onPress={() => setPickerOpen(true)}>
        <Text style={[styles.selectVal, !selProject ? { color: '#B6C0CC' } : null]}>{selProject ? selProject.name : 'Choisir un projet…'}</Text>
        <Ionicons name="chevron-down" size={18} color={MUTE} />
      </TouchableOpacity>

      {/* aiLocked : lecture automatique non incluse dans la formule : grisée, message neutre, la saisie manuelle reste */}
      <TouchableOpacity accessibilityRole="button" accessibilityLabel={aiLocked ? 'Non incluse dans votre formule' : undefined} style={[styles.scanBtn, aiLocked ? { opacity: 0.45 } : ((!projectId || scanning || aiOff) ? { opacity: 0.5 } : null)]} activeOpacity={0.85}
        onPress={() => { if (aiLocked) { planLockedAlert('Lecture automatique de facture'); return; } if (projectId && !scanning) onScan(projectId); }}>
        {aiLocked ? <Ionicons name="lock-closed-outline" size={20} color={BRAND} /> : scanning ? <ActivityIndicator color={BRAND} /> : <Ionicons name="camera" size={20} color={BRAND} />}
        <Text style={styles.scanBtnTxt}>{scanning ? 'Analyse en cours…' : (scanned ? 'Rescanner une photo' : 'Scanner la facture (IA)')}</Text>
      </TouchableOpacity>
      {aiLocked ? <Text style={styles.fHint}>Lecture automatique non incluse dans votre formule : saisissez la facture ci-dessous.</Text> : null}
      {!aiLocked && !projectId && <Text style={styles.fHint}>Choisissez d'abord un projet pour scanner.</Text>}
      {!aiLocked && aiOff && <Text style={styles.fHint}>Fonctions IA désactivées : saisissez la facture ci-dessous, ou activez-les dans Plus › Paramètres.</Text>}
      {scanned && <Text style={[styles.fHint, { color: BRAND }]}>✓ Champs pré-remplis par l'IA — vérifiez puis validez.</Text>}
      {scanned && scanData ? (
        <AiNote source="scan-facture" onReport={onAiReport} style={{ marginTop: 0, marginBottom: 8 }}
          text={[scanData.supplier_name ? 'Fournisseur : ' + scanData.supplier_name : '', scanData.invoice_date ? 'Date : ' + scanData.invoice_date : '',
            scanData.amount_ttc != null ? 'Montant TTC : ' + scanData.amount_ttc : '', scanData.vat_rate != null ? 'TVA : ' + scanData.vat_rate + ' %' : '',
            scanData.category ? 'Catégorie : ' + scanData.category : '', scanData.description ? 'Description : ' + scanData.description : '']} />
      ) : null}

      <View style={{ height: 8 }} />
      <Field label="Fournisseur *" value={supplier} onChangeText={setSupplier} autoCapitalize="words" />
      <Field label="Date *" value={date} onChangeText={setDate} placeholder="AAAA-MM-JJ" keyboardType="numbers-and-punctuation" />

      <Text style={styles.fLabel}>Montant</Text>
      <Segmented options={[{ value: 'ttc', label: 'TTC' }, { value: 'ht', label: 'HT' }, { value: 'no_vat', label: 'Sans TVA' }]} value={mode} onChange={setMode} />
      <View style={{ height: 12 }} />
      <View style={styles.line3}>
        <View style={{ flex: 1.4 }}><Field label={'Montant ' + (mode === 'ht' ? 'HT' : 'TTC') + ' €'} value={amount} onChangeText={setAmount} keyboardType="decimal-pad" /></View>
        {mode !== 'no_vat' && <View style={{ flex: 1 }}><Field label="TVA %" value={vat} onChangeText={setVat} keyboardType="decimal-pad" /></View>}
      </View>

      <Text style={styles.fLabel}>Catégorie</Text>
      <View style={styles.catWrap}>
        {EXPENSE_CATS.map((c) => (
          <TouchableOpacity accessibilityRole="button" key={c} style={[styles.catChip, category === c ? styles.catChipOn : null]} activeOpacity={0.8} onPress={() => setCategory(c)}>
            <Text style={[styles.catTxt, category === c ? styles.catTxtOn : null]}>{c}</Text>
          </TouchableOpacity>
        ))}
      </View>

      <View style={{ height: 14 }} />
      <Field label="Note" value={desc} onChangeText={setDesc} multiline numberOfLines={2} style={[styles.fInput, { height: 70, textAlignVertical: 'top' }]} />

      <Modal visible={pickerOpen} transparent animationType="slide" onRequestClose={() => setPickerOpen(false)}>
        <Pressable style={styles.sheetBackdrop} onPress={() => setPickerOpen(false)}>
          <Pressable style={[styles.sheet, sheetInset(), { maxHeight: '70%' }]}>
            <View style={styles.sheetHandle} />
            <Text style={styles.sheetTitle}>Projets</Text>
            <ScrollView>
              {(projects || []).map((p) => (
                <TouchableOpacity accessibilityRole="button" key={p.id} style={styles.qaRow} activeOpacity={0.7} onPress={() => { setProjectId(p.id); setPickerOpen(false); }}>
                  <View style={[styles.shortcutIcon, { marginRight: 12 }]}><Ionicons name="folder" size={20} color={BRAND} /></View>
                  <View style={{ flex: 1 }}><Text style={styles.qaLabel}>{p.name}</Text><Text style={styles.pickedMail}>{p.folder}</Text></View>
                </TouchableOpacity>
              ))}
              {(!projects || projects.length === 0) && <Text style={[styles.dMuted, { padding: 16 }]}>{teamOnly ? 'Aucun projet où vous pouvez ajouter une facture : seule l’équipe d’un projet peut le faire.' : 'Aucun projet actif.'}</Text>}
            </ScrollView>
          </Pressable>
        </Pressable>
      </Modal>
    </FormShell>
  );
}

/* ================================================================== */
/*  AGENDA (natif)                                                     */
/* ================================================================== */
// onNew absent (suiveur : can_create false) → aucun bouton de création. onMore : suite de la
// liste quand le serveur la tronque (has_more / next_from).
function NativeAgenda({ data, loading, onRefresh, onOpen, onBack, onNew, onMore, moreLoading }) {
  const events = data ? (data.events || []) : null;
  // Grouper par jour
  const groups = [];
  if (events) {
    let cur = null;
    for (const e of events) {
      if (!cur || cur.key !== e.day_key) { cur = { key: e.day_key, label: e.day_label, items: [] }; groups.push(cur); }
      cur.items.push(e);
    }
  }
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Agenda" onBack={onBack} onAction={onNew} actionIcon="add" />
      {!events ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : events.length === 0 ? (
        <View style={styles.emptyBox}><Ionicons name="calendar-outline" size={44} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucun événement à venir</Text>
          {onNew ? (
            <TouchableOpacity accessibilityRole="button" style={[styles.listNewBtn, { marginTop: 16 }]} activeOpacity={0.85} onPress={onNew}>
              <Ionicons name="add-circle" size={19} color="#fff" /><Text style={styles.listNewTxt}>Nouvel événement</Text>
            </TouchableOpacity>
          ) : null}
        </View>
      ) : (
        <ScrollView contentContainerStyle={styles.detailContent} showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          {onNew ? (
            <TouchableOpacity accessibilityRole="button" style={styles.listNewBtn} activeOpacity={0.85} onPress={onNew}>
              <Ionicons name="add" size={19} color="#fff" /><Text style={styles.listNewTxt}>Nouvel événement</Text>
            </TouchableOpacity>
          ) : null}
          {/* Une carte par jour, l'heure colorée reprend l'accent de l'événement (nœud 18:18). */}
          {groups.map((g) => (
            <View key={g.key} style={{ marginBottom: 20 }}>
              <Text style={styles.agDay}>{g.label}</Text>
              <View style={styles.agGroup}>
                {g.items.map((e, i) => (
                  <TouchableOpacity accessibilityRole="button" key={e.id} style={[styles.agCard, i > 0 ? styles.agSep : null]}
                    activeOpacity={0.85} onPress={() => onOpen(e.id)}>
                    <View style={[styles.agBar, { backgroundColor: e.color }]} />
                    <View style={styles.agTime}><Text style={[styles.agTimeTxt, { color: e.color }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.8}>{e.time}</Text></View>
                    <View style={{ flex: 1, minWidth: 0 }}>
                      <Text style={styles.agTitle} numberOfLines={2}>{e.title}</Text>
                      {(e.location || e.project) ? (
                        <View style={styles.agMeta}>
                          {!!e.location && <Ionicons name="location-outline" size={13} color={MUTE} />}
                          {!!e.location && <Text style={styles.agSub} numberOfLines={1}>{e.location}</Text>}
                          {!!e.project && <Ionicons name="people-outline" size={13} color={MUTE} />}
                          {!!e.project && <Text style={styles.agSub} numberOfLines={1}>{e.project}</Text>}
                        </View>
                      ) : null}
                    </View>
                  </TouchableOpacity>
                ))}
              </View>
            </View>
          ))}
          {data.has_more === true && data.next_from && onMore ? (
            <TouchableOpacity accessibilityRole="button" style={[styles.dWebBtn, { marginTop: 0 }, moreLoading ? { opacity: 0.6 } : null]} activeOpacity={0.85}
              disabled={!!moreLoading} onPress={() => onMore(data.next_from)}>
              {moreLoading ? <ActivityIndicator size="small" color={BRAND} /> : <Ionicons name="chevron-down" size={18} color={BRAND} />}
              <Text style={styles.dWebBtnTxt}>{moreLoading ? 'Chargement…' : 'Afficher plus tard'}</Text>
            </TouchableOpacity>
          ) : null}
        </ScrollView>
      )}
    </View>
  );
}

/* ================================================================== */
/*  RÉGLAGES — SÉCURITÉ & ORGANISATION (natifs)                        */
/* ================================================================== */
function NativeSecurity({ onBack, onSubmit, busy, error, done }) {
  const [f, setF] = useState({ current_password: '', new_password: '', confirm_password: '' });
  const set = (k) => (v) => setF((s) => ({ ...s, [k]: v }));
  const tooShort = f.new_password.length > 0 && f.new_password.length < 8;
  const mismatch = f.confirm_password.length > 0 && f.new_password !== f.confirm_password;
  const ready = f.current_password.length > 0 && f.new_password.length >= 8 && !mismatch;

  return (
    <KeyboardAvoidingView style={styles.detailWrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <DetailHeader title="Sécurité" onBack={onBack} />
      <ScrollView contentContainerStyle={styles.detailContent} keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}>
        <Text style={styles.dSection}>Mot de passe</Text>
        {!!error && (
          <View style={styles.formErr}><Ionicons name="alert-circle" size={18} color="#B91C1C" /><Text style={styles.formErrTxt}>{error}</Text></View>
        )}
        {!!done && (
          <View style={styles.formOk}><Ionicons name="checkmark-circle" size={18} color="#065F46" /><Text style={styles.formOkTxt}>{done}</Text></View>
        )}
        <Field label="Mot de passe actuel" value={f.current_password} onChangeText={set('current_password')}
          secureTextEntry autoCapitalize="none" textContentType="password" />
        <Field label="Nouveau mot de passe" value={f.new_password} onChangeText={set('new_password')}
          secureTextEntry autoCapitalize="none" textContentType="newPassword"
          hint={tooShort ? '8 caractères minimum.' : 'Au moins 8 caractères.'} />
        <Field label="Confirmer le nouveau" value={f.confirm_password} onChangeText={set('confirm_password')}
          secureTextEntry autoCapitalize="none" textContentType="newPassword"
          hint={mismatch ? 'Les deux saisies diffèrent.' : undefined} />
        <TouchableOpacity accessibilityRole="button" style={[styles.dPrimaryBtn, (!ready || busy) ? { opacity: 0.5 } : null]}
          activeOpacity={0.85} disabled={!ready || !!busy} onPress={() => onSubmit(f)}>
          {busy ? <ActivityIndicator color="#fff" /> : <Ionicons name="lock-closed" size={18} color="#fff" />}
          <Text style={styles.dPrimaryBtnTxt}>{busy ? 'Enregistrement…' : 'Changer le mot de passe'}</Text>
        </TouchableOpacity>
        <Text style={styles.fHint}>
          Vous resterez connecté sur cet appareil. Les autres appareils devront utiliser le nouveau mot de passe.
        </Text>
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

const ORG_FIELDS = [
  { key: 'org_name', label: 'Nom de l’organisation', required: true },
  { key: 'legal_name', label: 'Raison sociale' },
  { key: 'legal_form', label: 'Forme juridique', hint: 'Association loi 1901, SAS, SARL…' },
  { key: 'rna_number', label: 'Numéro RNA', hint: 'W suivi de 9 chiffres, pour les associations.' },
  { key: 'siren', label: 'SIREN', keyboardType: 'number-pad' },
  { key: 'siret', label: 'SIRET', keyboardType: 'number-pad' },
];
const BILLING_FIELDS = [
  { key: 'billing_address_street', label: 'Adresse' },
  { key: 'billing_address_complement', label: 'Complément' },
  { key: 'billing_address_zip', label: 'Code postal' },
  { key: 'billing_address_city', label: 'Ville' },
  { key: 'billing_address_country', label: 'Pays', country: true },
  { key: 'billing_email', label: 'Email de facturation', keyboardType: 'email-address', autoCapitalize: 'none' },
  { key: 'billing_phone', label: 'Téléphone de facturation', keyboardType: 'phone-pad' },
];

// Pays de facturation : la liste et les codes du site (parametres.php), qui enregistre un code
// (FR, BE…). Un libellé saisi par une ancienne version de l'app (« France ») est ramené à son
// code ; une valeur inconnue est gardée telle quelle jusqu'à ce qu'un pays soit choisi.
const BILLING_COUNTRIES = [
  ['FR', 'France'], ['BE', 'Belgique'], ['CH', 'Suisse'], ['LU', 'Luxembourg'], ['MC', 'Monaco'], ['CA', 'Canada'],
  ['MA', 'Maroc'], ['DZ', 'Algérie'], ['TN', 'Tunisie'], ['SN', 'Sénégal'], ['DE', 'Allemagne'], ['ES', 'Espagne'],
  ['IT', 'Italie'], ['PT', 'Portugal'], ['GB', 'Royaume-Uni'], ['US', 'États-Unis'],
];
const COUNTRY_ALIASES = { 'royaume uni': 'GB', 'uk': 'GB', 'angleterre': 'GB', 'usa': 'US', 'etats unis': 'US', 'suisse romande': 'CH' };
function countryKey(s) {
  return String(s || '').toLowerCase()
    .replace(/[àâä]/g, 'a').replace(/[éèêë]/g, 'e').replace(/[îï]/g, 'i').replace(/[ôö]/g, 'o').replace(/[ùûü]/g, 'u').replace(/ç/g, 'c')
    .replace(/[-'’.]/g, ' ').replace(/\s+/g, ' ').trim();
}
function countryCode(v) {
  const s = String(v == null ? '' : v).trim();
  if (!s) return '';
  const up = s.toUpperCase();
  if (BILLING_COUNTRIES.some((c) => c[0] === up)) return up;
  const k = countryKey(s);
  const byName = BILLING_COUNTRIES.find((c) => countryKey(c[1]) === k);
  if (byName) return byName[0];
  return COUNTRY_ALIASES[k] || s;
}
function countryLabel(code) {
  const c = BILLING_COUNTRIES.find((x) => x[0] === code);
  return c ? c[1] : String(code || '');
}

function NativeOrgSettings({ data, onBack, onSubmit, busy, error, done, onRetry }) {
  const [f, setF] = useState(null);
  const [countryOpen, setCountryOpen] = useState(false);
  const o = data && data.org;
  useEffect(() => { if (o && !f) setF({ ...o, billing_address_country: countryCode(o.billing_address_country) }); }, [o]);
  if (data && data.allowed === false) return <GatedScreen title="Organisation" message={data.message} onBack={onBack} />;
  if (!data || !f) return <DetailLoading title="Organisation" onBack={onBack} onRetry={onRetry} data={data} />;
  const set = (k) => (v) => setF((s) => ({ ...s, [k]: v }));
  const country = String(f.billing_address_country || '');
  const countryKnown = !country || BILLING_COUNTRIES.some((c) => c[0] === country);

  return (
    <KeyboardAvoidingView style={styles.detailWrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <DetailHeader title="Organisation" onBack={onBack} />
      <ScrollView contentContainerStyle={styles.detailContent} keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}>
        {!!error && (
          <View style={styles.formErr}><Ionicons name="alert-circle" size={18} color="#B91C1C" /><Text style={styles.formErrTxt}>{error}</Text></View>
        )}
        {!!done && (
          <View style={styles.formOk}><Ionicons name="checkmark-circle" size={18} color="#065F46" /><Text style={styles.formOkTxt}>{done}</Text></View>
        )}

        <Text style={styles.dSection}>Identité</Text>
        {ORG_FIELDS.map((x) => (
          <Field key={x.key} label={x.label + (x.required ? ' *' : '')} hint={x.hint}
            value={String(f[x.key] ?? '')} onChangeText={set(x.key)}
            keyboardType={x.keyboardType} autoCapitalize={x.autoCapitalize || 'sentences'} />
        ))}

        <Text style={styles.dSection}>Facturation</Text>
        {BILLING_FIELDS.map((x) => x.country ? (
          <View key={x.key} style={{ marginBottom: 14 }}>
            <Text style={styles.fLabel}>{x.label}</Text>
            <TouchableOpacity accessibilityRole="button" accessibilityLabel={x.label + ' : ' + (country ? countryLabel(country) : 'non renseigné')}
              style={[styles.fInput, { flexDirection: 'row', alignItems: 'center' }]} activeOpacity={0.8} onPress={() => setCountryOpen(true)}>
              <Text style={{ flex: 1, fontSize: 15, color: country ? INK : '#B6C0CC' }} numberOfLines={1}>{country ? countryLabel(country) : 'Choisir un pays'}</Text>
              <Ionicons name="chevron-down" size={18} color={INK_3} />
            </TouchableOpacity>
            {!countryKnown && <Text style={styles.fHint}>« {country} » ne figure pas dans la liste du site : choisissez un pays.</Text>}
          </View>
        ) : (
          <Field key={x.key} label={x.label} value={String(f[x.key] ?? '')} onChangeText={set(x.key)}
            keyboardType={x.keyboardType} autoCapitalize={x.autoCapitalize || 'sentences'} />
        ))}
        <SheetPicker visible={countryOpen} title="Pays" onClose={() => setCountryOpen(false)} selected={country}
          onPick={set('billing_address_country')}
          options={[{ value: '', label: '— Non renseigné —' }].concat(BILLING_COUNTRIES.map((c) => ({ value: c[0], label: c[1] })))} />
        <View style={styles.switchRow}>
          <View style={{ flex: 1 }}>
            <Text style={styles.switchLabel}>Assujettie à la TVA</Text>
            <Text style={styles.switchSub}>Fait apparaître la TVA sur vos factures.</Text>
          </View>
          <Switch value={!!f.vat_subject} onValueChange={set('vat_subject')} trackColor={{ true: BRAND }}
            accessibilityLabel="Assujettie à la TVA" />
        </View>
        {!!f.vat_subject && (
          <Field label="Numéro de TVA" value={String(f.vat_number ?? '')} onChangeText={set('vat_number')} autoCapitalize="characters" />
        )}

        <Text style={styles.dSection}>Couleurs</Text>
        {/* Saisie hexadécimale : un sélecteur natif imposerait une dépendance
            de plus, et le site attend de toute façon un #RRGGBB. */}
        {[
          { key: 'branding_primary_color', label: 'Couleur principale', fallback: '#10B981' },
          { key: 'branding_secondary_color', label: 'Couleur secondaire', fallback: '#6366F1' },
        ].map((c) => {
          const val = String(f[c.key] ?? '');
          const valid = /^#[0-9A-Fa-f]{6}$/.test(val);
          return (
            <View key={c.key} style={styles.colorRow}>
              <View style={[styles.colorSwatch, { backgroundColor: valid ? val : c.fallback }]} />
              <View style={{ flex: 1 }}>
                <Field label={c.label} value={val} onChangeText={set(c.key)} autoCapitalize="characters"
                  hint={valid ? undefined : 'Format attendu : #RRGGBB — sinon ' + c.fallback + ' sera appliqué.'} />
              </View>
            </View>
          );
        })}

        <TouchableOpacity accessibilityRole="button" style={[styles.dPrimaryBtn, busy ? { opacity: 0.6 } : null]}
          activeOpacity={0.85} disabled={!!busy} onPress={() => onSubmit(f)}>
          {busy ? <ActivityIndicator color="#fff" /> : <Ionicons name="checkmark-circle" size={18} color="#fff" />}
          <Text style={styles.dPrimaryBtnTxt}>{busy ? 'Enregistrement…' : 'Enregistrer'}</Text>
        </TouchableOpacity>
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

/* ================================================================== */
/*  TABLEAU DE BORD COMPLET (natif)                                    */
/* ================================================================== */
const DASH_STATUS = [
  { key: 'active', label: 'En cours', color: BRAND },
  { key: 'warning', label: 'À suivre', color: '#B45309' },
  { key: 'completed', label: 'Terminés', color: '#2563EB' },
  { key: 'paused', label: 'En pause', color: INK_3 },
];
const DASH_TONE = {
  warn: { bg: '#FFFBEB', border: '#FDE68A', fg: '#92400E' },
  success: { bg: '#ECFDF5', border: '#A7F3D0', fg: '#065F46' },
  info: { bg: '#EFF6FF', border: '#BFDBFE', fg: '#1D4ED8' },
};

function NativeDashboard({ data, loading, onRefresh, onBack, onOpenProject, onOpenGrant, onGoto }) {
  const still = useReducedMotion();
  if (data && data.ok === false) return <DetailError title="Tableau de bord" onBack={onBack} onRetry={onRefresh} data={data} />;
  if (!data) return <DetailLoading title="Tableau de bord" onBack={onBack} onRetry={onRefresh} />;

  const k = data.kpis || {};
  const days = (data.activity && data.activity.days) || [];
  const peak = Math.max(1, ...days);
  const sc = data.status_counts || {};
  const totalProj = DASH_STATUS.reduce((n, s) => n + (sc[s.key] || 0), 0);
  const actions = data.actions || [];
  const grants = data.grants_urgent || [];
  const projects = data.projects || [];
  const ag = data.next_ag;

  // Suiveur : adhérents à null (non autorisé, comme sur le site) → carte remplacée par l'activité
  const cards = [
    { label: 'Projets actifs', value: String(k.active_projects ?? 0), sub: 'en cours', tone: INK, path: '/projets' },
    k.members === null
      ? { label: 'Activité', value: String((data.activity && data.activity.total) || 0), sub: 'sur 30 jours', tone: INK, path: null }
      : { label: 'Adhérents', value: String(k.members ?? 0), sub: (k.new_members > 0 ? '+' + k.new_members + ' en 30 j' : 'à jour'), tone: INK, path: '/adherents' },
    { label: 'Événements', value: String(k.events ?? 0), sub: 'à venir', tone: INK, path: '/agenda' },
    { label: 'Santé', value: (k.health ?? 0) + '/100', sub: k.health_label || '—', tone: (k.health ?? 0) >= 70 ? BRAND : '#B45309', path: null },
  ];

  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Tableau de bord" onBack={onBack} />
      <ScrollView contentContainerStyle={styles.detailContent} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>

        <View style={{ gap: 12 }}>
          {[0, 2].map((start) => (
            <View key={start} style={styles.fgKpiRow}>
              {cards.slice(start, start + 2).map((c, j) => (
                <FadeUp key={c.label} still={still} delay={60 + (start + j) * 60} style={{ flex: 1 }}>
                  <Tap accessibilityRole={c.path ? 'button' : 'text'} accessibilityLabel={c.label + ' : ' + c.value}
                    wrapStyle={{ flex: 1 }} style={styles.fgKpi} disabled={!c.path}
                    onPress={c.path ? () => onGoto(c.path) : undefined}>
                    <Text style={styles.fgKpiLbl} numberOfLines={1}>{c.label.toUpperCase()}</Text>
                    <Text style={[styles.fgKpiVal, { color: c.tone }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7}>{c.value}</Text>
                    <Text style={styles.fgKpiSub} numberOfLines={1}>{c.sub}</Text>
                  </Tap>
                </FadeUp>
              ))}
            </View>
          ))}
        </View>

        {/* Activité : 30 colonnes, une par jour. Chaque barre est relative au pic
            du mois, sinon une journée calme paraîtrait aussi chargée qu'un pic. */}
        <Text style={styles.dSection}>Activité · 30 jours</Text>
        <FadeUp still={still} delay={200}>
          <View style={[styles.dCard, { marginTop: 0 }]}>
            <View style={styles.dCardRow}>
              <Text style={styles.dCardLabel}>Événements enregistrés</Text>
              <Text style={styles.dTotal}>{data.activity ? data.activity.total : 0}</Text>
            </View>
            <View style={styles.dashBars}>
              {days.map((v, i) => (
                <View key={i} style={[styles.dashBar, {
                  height: Math.max(2, Math.round((v / peak) * 54)),
                  backgroundColor: v === 0 ? LINE : (i >= days.length - 7 ? BRAND : '#A7F3D0'),
                }]} />
              ))}
            </View>
            <View style={styles.dCardRow}>
              <Text style={styles.dashAxis}>il y a 30 j</Text>
              <Text style={styles.dashAxis}>aujourd’hui</Text>
            </View>
          </View>
        </FadeUp>

        {totalProj > 0 && (
          <>
            <Text style={styles.dSection}>Répartition des projets</Text>
            <FadeUp still={still} delay={250}>
              <View style={[styles.dCard, { marginTop: 0 }]}>
                {/* Barre empilée plutôt qu'un anneau : sur 350 px de large, les
                    proportions se comparent mieux à l'horizontale. */}
                <View style={styles.dashStack}>
                  {DASH_STATUS.filter((s) => (sc[s.key] || 0) > 0).map((s) => (
                    <View key={s.key} style={{ flex: sc[s.key], backgroundColor: s.color }} />
                  ))}
                </View>
                <View style={styles.dashLegend}>
                  {DASH_STATUS.map((s) => (
                    <View key={s.key} style={styles.dashLegItem}>
                      <View style={[styles.dashDot, { backgroundColor: s.color }]} />
                      <Text style={styles.dashLegTxt}>{s.label}</Text>
                      <Text style={styles.dashLegNum}>{sc[s.key] || 0}</Text>
                    </View>
                  ))}
                </View>
              </View>
            </FadeUp>
          </>
        )}

        {actions.length > 0 && (
          <>
            <Text style={styles.dSection}>À faire</Text>
            {actions.map((a, i) => {
              const t = DASH_TONE[a.tone] || DASH_TONE.info;
              return (
                <FadeUp key={i} still={still} delay={300 + i * 50}>
                  <Tap accessibilityRole="button" accessibilityLabel={a.title} scale={0.985}
                    style={[styles.dashAct, { backgroundColor: t.bg, borderColor: t.border }]}
                    disabled={!a.id} onPress={a.id ? () => onOpenProject(a.id) : undefined}>
                    <Text style={[styles.dashActTitle, { color: t.fg }]}>{a.title}</Text>
                    <Text style={styles.dashActBody}>{a.body}</Text>
                  </Tap>
                </FadeUp>
              );
            })}
          </>
        )}

        {(!!ag || grants.length > 0) && (
          <>
            <Text style={styles.dSection}>Échéances</Text>
            <View style={[styles.dCard, { marginTop: 0, padding: 0 }]}>
              {!!ag && (
                <View style={styles.dashDue}>
                  <View style={[styles.dashDueBar, { backgroundColor: '#7C3AED' }]} />
                  <View style={{ flex: 1, minWidth: 0 }}>
                    <Text style={styles.dashDueTitle} numberOfLines={1}>{ag.title}</Text>
                    <Text style={styles.dashDueSub} numberOfLines={1}>
                      {[ag.when, ag.location].filter(Boolean).join(' · ')}
                    </Text>
                  </View>
                  <Text style={styles.dashDueDays}>{ag.days <= 0 ? "auj." : 'J−' + ag.days}</Text>
                </View>
              )}
              {grants.map((g, i) => (
                <Tap accessibilityRole="button" accessibilityLabel={g.name} key={g.id} scale={0.99}
                  style={[styles.dashDue, (i > 0 || !!ag) ? styles.fgSep : null]}
                  onPress={() => onOpenGrant(g.id)}>
                  <View style={[styles.dashDueBar, { backgroundColor: g.days < 0 ? '#B91C1C' : (g.days <= 7 ? '#B45309' : BRAND) }]} />
                  <View style={{ flex: 1, minWidth: 0 }}>
                    <Text style={styles.dashDueTitle} numberOfLines={1}>{g.name}</Text>
                    <Text style={styles.dashDueSub} numberOfLines={1}>{g.what} · {g.due}</Text>
                  </View>
                  <Text style={[styles.dashDueDays, g.days < 0 ? { color: '#B91C1C' } : null]}>
                    {g.days < 0 ? 'en retard' : (g.days === 0 ? "auj." : 'J−' + g.days)}
                  </Text>
                </Tap>
              ))}
            </View>
          </>
        )}

        {projects.length > 0 && (
          <>
            <Text style={styles.dSection}>Projets en cours</Text>
            {projects.map((p) => {
              const sm = STATUS_META[p.status] || STATUS_META.active;
              return (
                <Tap accessibilityRole="button" accessibilityLabel={p.name} key={p.id} scale={0.985}
                  style={styles.projCard} onPress={() => onOpenProject(p.id)}>
                  <View style={[styles.projAccent, { backgroundColor: sm.color }]} />
                  <View style={styles.projCardTop}>
                    <View style={{ flex: 1, paddingRight: 10 }}>
                      <Text style={styles.projName} numberOfLines={1}>{p.name}</Text>
                      {!!p.folder && <Text style={styles.projFolder}>{p.folder}</Text>}
                    </View>
                    <View style={[styles.projChip, { backgroundColor: sm.bg }]}>
                      <Text style={[styles.projChipTxt, { color: sm.color }]}>{sm.label}</Text>
                    </View>
                  </View>
                  <View style={styles.progRow}>
                    <View style={styles.progTrack}><View style={[styles.progFill, { width: p.progress + '%', backgroundColor: sm.color }]} /></View>
                    <Text style={styles.progTxt}>{p.progress}%</Text>
                  </View>
                </Tap>
              );
            })}
          </>
        )}
      </ScrollView>
    </View>
  );
}

/* ================================================================== */
/*  MES FACTURES (abonnement Stripe) — natif                           */
/* ================================================================== */
function NativeSubInvoices({ data, loading, onRefresh, onBack, onWeb, trial }) {
  if (data && data.allowed === false) return <GatedScreen title="Mes factures" message={data.message} onBack={onBack} />;
  const list = data ? (data.invoices || []) : null;
  const s = (data && data.stats) || {};
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Mes factures" onBack={onBack} />
      {!list ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 24 }} showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          {trial ? (
            <View style={[styles.setPlanCard, { marginBottom: 14 }]} accessible accessibilityLabel={trial.text}>
              <View style={[styles.setPlanIc, { backgroundColor: trial.expired ? '#FEE2E2' : '#FEF3C7' }]}>
                <Ionicons name={trial.expired ? 'alert-circle-outline' : 'hourglass-outline'} size={18} color={trial.expired ? '#B91C1C' : '#B45309'} />
              </View>
              <View style={{ flex: 1, minWidth: 0 }}>
                <Text style={styles.setPlanLbl}>FORMULE</Text>
                <Text style={styles.setPlanVal}>{trial.text}</Text>
              </View>
            </View>
          ) : null}
          <View style={styles.miniKpiRow}>
            <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{fmtEuro(s.total_paid)}</Text><Text style={styles.miniKpiLbl}>Total payé</Text></View>
            <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.nb_paid || 0}</Text><Text style={styles.miniKpiLbl}>Payées</Text></View>
            <View style={styles.miniKpi}><Text style={[styles.miniKpiVal, { color: s.nb_pending ? '#B45309' : '#047857' }]}>{s.nb_pending || 0}</Text><Text style={styles.miniKpiLbl}>En attente</Text></View>
          </View>
          {list.length === 0 ? (
            <View style={styles.emptyBox}><Ionicons name="receipt-outline" size={40} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucune facture</Text></View>
          ) : list.map((inv, i) => {
            const km = INV_KIND[inv.status_kind] || INV_KIND.wait;
            return (
              <TouchableOpacity accessibilityRole="button" key={i} style={styles.invCard} activeOpacity={inv.pdf ? 0.85 : 1} onPress={() => inv.pdf && onWeb(inv.pdf)}>
                <View style={{ flex: 1, paddingRight: 10 }}>
                  <Text style={styles.invNum} numberOfLines={1}>{inv.number || '—'}</Text>
                  <Text style={styles.invClient} numberOfLines={1}>{inv.date}{inv.period ? '  ·  ' + inv.period : ''}</Text>
                </View>
                <View style={{ alignItems: 'flex-end' }}>
                  <Text style={styles.invAmount}>{fmtEuro(inv.amount)}</Text>
                  <View style={[styles.projChip, { backgroundColor: km.bg, marginTop: 5 }]}><Text style={[styles.projChipTxt, { color: km.color }]}>{inv.status_label}</Text></View>
                </View>
              </TouchableOpacity>
            );
          })}
        </ScrollView>
      )}
    </View>
  );
}

/* ================================================================== */
/*  MESSAGES (canaux + chat natif)                                     */
/* ================================================================== */
const CHAN_ICON = { announce: 'megaphone', private: 'lock-closed', public: 'chatbubbles' };

function NativeChannels({ data, loading, onRefresh, onOpen, onBack }) {
  // Suiveur, ou compte sans association (no_org) : le serveur refuse la messagerie interne
  // (allowed:false + message), comme le site ; agent d'une collectivité : 403 'mairie_space'
  if (data && (data.allowed === false || data.error === 'mairie_space')) return <GatedScreen title="Messages" message={data.message} onBack={onBack} />;
  const list = data ? (data.channels || []) : null;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Messages" onBack={onBack} />
      {!list ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : list.length === 0 ? (
        <View style={styles.emptyBox}><Ionicons name="chatbubbles-outline" size={44} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucun canal</Text></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 24 }} showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          {list.map((c) => (
            <TouchableOpacity accessibilityRole="button" key={c.id} style={styles.chanCard} activeOpacity={0.85} onPress={() => onOpen(c)}>
              <View style={[styles.chanIcon, { backgroundColor: (c.color || BRAND) + '22' }]}>
                <Ionicons name={CHAN_ICON[c.type] || 'chatbubbles'} size={20} color={c.color || BRAND} />
              </View>
              <View style={{ flex: 1 }}>
                <Text style={[styles.chanName, c.unread ? { fontWeight: '800' } : null]} numberOfLines={1}>{c.name}</Text>
                <Text style={[styles.chanSub, c.unread ? { color: BRAND, fontWeight: '600' } : null]}>{c.unread ? 'Nouveaux messages' : (c.count + ' message' + (c.count > 1 ? 's' : ''))}</Text>
              </View>
              {c.unread ? <View style={styles.chanNewPill}><Text style={styles.chanNewTxt}>Nouveau</Text></View> : null}
              <Ionicons name="chevron-forward" size={18} color="#CBD5D1" />
            </TouchableOpacity>
          ))}
        </ScrollView>
      )}
    </View>
  );
}

/* Messages masqués (« Masquer les messages de cette personne ») : liste locale à l'appareil et au
   compte connecté, dans le trousseau (expo-secure-store). { [identifiant de l'auteur]: nom }.
   Rien n'est envoyé au serveur ; l'auteur n'est pas prévenu. Règle 1.2 d'Apple (bloquer). */
function hiddenAuthorsKey(viewerId) { return 'ak_hidden_authors_' + (parseInt(viewerId, 10) || 0); }
async function loadHiddenAuthors(viewerId) {
  try {
    const raw = await SecureStore.getItemAsync(hiddenAuthorsKey(viewerId));
    const o = raw ? JSON.parse(raw) : null;
    return o && typeof o === 'object' && !Array.isArray(o) ? o : {};
  } catch (e) { return {}; }
}
async function saveHiddenAuthors(viewerId, map) {
  try {
    if (map && Object.keys(map).length) await SecureStore.setItemAsync(hiddenAuthorsKey(viewerId), JSON.stringify(map));
    else await SecureStore.deleteItemAsync(hiddenAuthorsKey(viewerId));
  } catch (e) {}
}

function NativeChat({ channel, data, loading, sending, onBack, onSend, onRefresh, sendResult, onMsgAction, msgActBusy }) {
  const [text, setText] = useState('');
  const all = data ? (data.messages || []) : null;
  const scRef = useRef(null);
  const viewerId = data && data.viewer_id ? data.viewer_id : 0;
  const [hidden, setHidden] = useState({});
  const [sel, setSel] = useState(null); // message choisi par appui long
  useEffect(() => {
    let alive = true;
    if (!viewerId) return undefined;
    loadHiddenAuthors(viewerId).then((h) => { if (alive) setHidden(h); });
    return () => { alive = false; };
  }, [viewerId]);
  const isHidden = (id) => !!id && Object.prototype.hasOwnProperty.call(hidden, String(id));
  const msgs = all ? all.filter((m) => m.is_self || !isHidden(m.author_id)) : null;
  const hiddenCount = all && msgs ? all.length - msgs.length : 0;
  const submit = () => { const t = text.trim(); if (!t || sending) return; onSend(channel.id, t); };
  // On ne vide le champ QUE si l'envoi a réussi : en cas d'échec (canal en lecture
  // seule, réseau…) l'utilisateur garde son message et peut réessayer.
  useEffect(() => { if (sendResult && sendResult.ok) setText(''); }, [sendResult]);

  // Appui long sur un message (règle 1.2 d'Apple, contenus des utilisateurs) : signaler, masquer
  // son auteur, supprimer (auteur ou administrateur : can_delete, calculé par le serveur).
  const canMod = !!onMsgAction;
  const report = (m) => {
    setSel(null);
    Alert.alert('Signaler ce message ?',
      'Le message, son auteur et le canal sont transmis à l’équipe Assokit, qui l’examine. Vous suivez le signalement dans Plus › Support.',
      [{ text: 'Annuler', style: 'cancel' }, { text: 'Signaler', style: 'destructive', onPress: () => onMsgAction('report', m) }]);
  };
  const hide = (m) => {
    setSel(null);
    const who = m.author || 'cette personne';
    Alert.alert('Masquer les messages de ' + who + ' ?',
      'Sur cet appareil, vous ne verrez plus ses messages, dans aucun canal. Vous pourrez les réafficher depuis le haut d’un canal.',
      [{ text: 'Annuler', style: 'cancel' }, { text: 'Masquer', style: 'destructive', onPress: () => {
        const next = { ...hidden, [String(m.author_id)]: m.author || '' };
        setHidden(next); saveHiddenAuthors(viewerId, next);
      } }]);
  };
  const remove = (m) => {
    setSel(null);
    Alert.alert('Supprimer ce message ?', 'Il disparaît pour tous les membres du canal.',
      [{ text: 'Annuler', style: 'cancel' }, { text: 'Supprimer', style: 'destructive', onPress: () => onMsgAction('delete', m) }]);
  };
  const unhideAll = () => {
    const names = Object.values(hidden).filter(Boolean);
    Alert.alert('Réafficher les messages masqués ?', names.length ? 'Messages de : ' + names.join(', ') + '.' : '',
      [{ text: 'Annuler', style: 'cancel' }, { text: 'Réafficher', onPress: () => { setHidden({}); saveHiddenAuthors(viewerId, {}); } }]);
  };
  const selOpts = !sel ? [] : [
    !sel.is_self && sel.author_id ? { key: 'report', label: 'Signaler ce message', icon: 'flag-outline', color: '#B45309', run: () => report(sel) } : null,
    !sel.is_self && sel.author_id ? { key: 'hide', label: 'Masquer les messages de ' + (sel.author || 'cette personne'), icon: 'eye-off-outline', color: INK_2, run: () => hide(sel) } : null,
    sel.can_delete ? { key: 'delete', label: 'Supprimer le message', icon: 'trash-outline', color: '#DC2626', run: () => remove(sel) } : null,
  ].filter(Boolean);
  return (
    <KeyboardAvoidingView style={styles.detailWrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={0}>
      <DetailHeader title={channel.name} onBack={onBack} />
      {!msgs ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : (
        <ScrollView ref={scRef} contentContainerStyle={{ padding: 14, paddingBottom: 18 }} showsVerticalScrollIndicator={false}
          onContentSizeChange={() => scRef.current && scRef.current.scrollToEnd({ animated: false })}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          {hiddenCount > 0 ? (
            <TouchableOpacity accessibilityRole="button" style={styles.msgHiddenBar} activeOpacity={0.8} onPress={unhideAll}>
              <Ionicons name="eye-off-outline" size={15} color={MUTE} />
              <Text style={styles.msgHiddenTxt}>{hiddenCount + ' message' + (hiddenCount > 1 ? 's masqués' : ' masqué') + ' · Réafficher'}</Text>
            </TouchableOpacity>
          ) : null}
          {msgs.length === 0 ? (
            <View style={{ alignItems: 'center', paddingTop: 40 }}><Text style={styles.dMuted}>Aucun message. Lancez la discussion !</Text></View>
          ) : msgs.map((m) => (
            <View key={m.id} style={[styles.msgRow, m.is_self ? styles.msgRowSelf : null]}>
              {!m.is_self && <View style={[styles.msgAvatar, { backgroundColor: m.color || BRAND }]}><Text style={styles.msgAvatarTxt}>{m.initials}</Text></View>}
              <View style={[styles.msgBubbleWrap, m.is_self ? { alignItems: 'flex-end' } : null]}>
                {!m.is_self && <Text style={styles.msgAuthor}>{m.author}</Text>}
                {m.reply ? (
                  isHidden(m.reply.author_id) ? (
                    <View style={styles.msgReply}><Text style={styles.msgReplyTxt} numberOfLines={1}>Message masqué</Text></View>
                  ) : (
                    <View style={styles.msgReply}><Text style={styles.msgReplyAuthor} numberOfLines={1}>{m.reply.author}</Text><Text style={styles.msgReplyTxt} numberOfLines={1}>{m.reply.content}</Text></View>
                  )
                ) : null}
                <Pressable
                  onLongPress={canMod && (!m.is_self || m.can_delete) ? () => setSel(m) : undefined}
                  delayLongPress={350}
                  accessibilityHint={canMod && (!m.is_self || m.can_delete) ? (m.is_self ? 'Appui long pour supprimer le message' : 'Appui long pour signaler le message ou masquer son auteur') : undefined}
                  style={({ pressed }) => [styles.msgBubble, m.is_self ? styles.msgBubbleSelf : null, pressed && canMod ? { opacity: 0.75 } : null]}>
                  <Text style={[styles.msgTxt, m.is_self ? { color: '#fff' } : null]}>{m.content}</Text>
                </Pressable>
                <Text style={styles.msgTime}>{m.time}</Text>
              </View>
            </View>
          ))}
        </ScrollView>
      )}
      <Modal visible={!!sel} transparent animationType="slide" onRequestClose={() => setSel(null)}>
        <Pressable style={styles.sheetBackdrop} onPress={() => setSel(null)}>
          <Pressable style={[styles.sheet, sheetInset()]}>
            <View style={styles.sheetHandle} />
            {sel ? <Text style={[styles.dMuted, { marginBottom: 6 }]} numberOfLines={2}>{(sel.is_self ? 'Votre message' : (sel.author || 'Message')) + ' : « ' + String(sel.content || '').replace(/\s+/g, ' ').slice(0, 90) + ' »'}</Text> : null}
            {selOpts.map((o) => (
              <TouchableOpacity accessibilityRole="button" key={o.key} style={styles.qaRow} activeOpacity={0.7} disabled={!!msgActBusy} onPress={o.run}>
                <Ionicons name={o.icon} size={20} color={o.color} />
                <Text style={[styles.qaLabel, { color: o.color, marginLeft: 12 }]}>{o.label}</Text>
              </TouchableOpacity>
            ))}
            <TouchableOpacity accessibilityRole="button" style={styles.qaRow} activeOpacity={0.7} onPress={() => setSel(null)}>
              <Ionicons name="close" size={20} color={MUTE} />
              <Text style={[styles.qaLabel, { color: MUTE, marginLeft: 12 }]}>Annuler</Text>
            </TouchableOpacity>
          </Pressable>
        </Pressable>
      </Modal>
      <View style={styles.composer}>
        <TextInput style={styles.composerInput} value={text} onChangeText={setText} placeholder="Écrire un message…" placeholderTextColor="#8A968F" multiline />
        <TouchableOpacity accessibilityRole="button" accessibilityLabel="Envoyer" style={[styles.composerBtn, (!text.trim() || sending) ? { opacity: 0.5 } : null]} onPress={submit} activeOpacity={0.85}>
          {sending ? <ActivityIndicator color="#fff" size="small" /> : <Ionicons name="send" size={18} color="#fff" />}
        </TouchableOpacity>
      </View>
    </KeyboardAvoidingView>
  );
}

/* ================================================================== */
/*  BOÎTE MAIL (Gmail de l'association) — liste, conversation, réponse  */
/* ================================================================== */
const MAIL_PRIO = {
  urgent: { label: 'Urgent', bg: '#FEE2E2', fg: '#B91C1C' },
  important: { label: 'Important', bg: '#FEF3C7', fg: '#B45309' },
};

function MailPrio({ p }) {
  const m = MAIL_PRIO[p];
  if (!m) return null;
  return <View style={[mailStyles.pill, { backgroundColor: m.bg }]}><Text style={[mailStyles.pillTxt, { color: m.fg }]}>{m.label}</Text></View>;
}

function NativeMailbox({ data, loading, view, onView, onSearch, onOpen, onMore, onSync, syncing, onBack, onConnect }) {
  const [q, setQ] = useState(view.q || '');
  const first = useRef(true);
  useEffect(() => {
    if (first.current) { first.current = false; return; }
    const t = setTimeout(() => onSearch(q.trim()), 380);
    return () => clearTimeout(t);
  }, [q]); // eslint-disable-line

  const acc = data && data.account;
  const counts = (data && data.counts) || {};
  const tabs = [
    { key: 'prio', label: '⚡ Prioritaires', n: counts.prio, red: true },
    { key: 'main', label: 'Principale', n: counts.main },
    { key: 'unread', label: 'Non lus' },
  ].concat(((data && data.categories) || []).map((c) => ({ key: 'cat:' + c.slug, label: c.label, n: c.slug === 'promos' ? 0 : c.unread, color: c.color })))
   .concat([{ key: 'archived', label: 'Archivés' }]);
  const current = view.view === 'cat' ? 'cat:' + view.cat : view.view;

  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Boîte mail" onBack={onBack} onAction={acc ? onSync : null} actionIcon={syncing ? 'hourglass' : 'refresh'} actionLabel="Synchroniser la boîte mail" />
      {!data ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : data.ok === false ? (
        <View style={styles.emptyBox}><Ionicons name="lock-closed-outline" size={44} color="#CBD5D1" /><Text style={styles.emptyTxt}>{(data.error === 'plan_feature' ? (data.message || PLAN_LOCKED_TEXT) : (data.error || data.message)) || 'Boîte mail indisponible.'}</Text></View>
      ) : !acc ? (
        <View style={styles.emptyBox}>
          <Ionicons name="mail-outline" size={48} color={BRAND} />
          <Text style={[styles.emptyTxt, { fontWeight: '700', color: INK }]}>Aucune boîte reliée</Text>
          <Text style={[styles.dMuted, { textAlign: 'center', paddingHorizontal: 30, marginTop: 6 }]}>
            {data.can_connect
              ? 'Google n’autorise pas la connexion depuis une application : reliez la boîte Gmail de l’association depuis le site, dans votre navigateur. Elle apparaîtra ensuite ici.'
              : 'Demandez à un administrateur ou un coordinateur de relier la boîte Gmail de l’association.'}
          </Text>
          {data.can_connect ? (
            <TouchableOpacity style={mailStyles.btnPrimary} activeOpacity={0.85} onPress={() => onConnect(data.connect_url)}>
              <Ionicons name="logo-google" size={16} color="#fff" /><Text style={mailStyles.btnPrimaryTxt}>Relier la boîte sur le site</Text>
            </TouchableOpacity>
          ) : null}
        </View>
      ) : (
        <View style={{ flex: 1 }}>
          {/* alert : le serveur tolère un échec isolé récent (comme le site) ; absent = ancien serveur */}
          {(acc.alert !== undefined ? !!acc.alert : acc.status !== 'active') ? <View style={mailStyles.warn}><Text style={mailStyles.warnTxt}>{acc.error || 'Connexion Gmail interrompue : reconnectez la boîte depuis le site.'}</Text></View> : null}
          <View style={mailStyles.searchBox}>
            <Ionicons name="search" size={16} color={INK_3} />
            <TextInput style={mailStyles.searchInput} value={q} onChangeText={setQ} placeholder="Rechercher (objet, expéditeur…)" placeholderTextColor={INK_3} returnKeyType="search" />
          </View>
          <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ flexGrow: 0 }} contentContainerStyle={{ paddingHorizontal: 12, gap: 6, paddingBottom: 8 }}>
            {tabs.map((t) => {
              const on = t.key === current;
              return (
                <TouchableOpacity key={t.key} activeOpacity={0.8} onPress={() => onView(t.key)} style={[mailStyles.tab, on ? mailStyles.tabOn : null]}>
                  {t.color ? <View style={[mailStyles.dot, { backgroundColor: t.color }]} /> : null}
                  <Text style={[mailStyles.tabTxt, on ? { color: '#fff' } : null]} numberOfLines={1}>{t.label}</Text>
                  {t.n ? <View style={[mailStyles.tabN, t.red ? { backgroundColor: '#DC2626' } : null]}><Text style={mailStyles.tabNTxt}>{t.n}</Text></View> : null}
                </TouchableOpacity>
              );
            })}
          </ScrollView>
          <ScrollView contentContainerStyle={{ paddingBottom: 30 }} showsVerticalScrollIndicator={false}
            refreshControl={<RefreshControl refreshing={!!syncing} onRefresh={onSync} tintColor={BRAND} colors={[BRAND]} />}>
            {(data.threads || []).length === 0 && !loading ? (
              <View style={{ alignItems: 'center', paddingTop: 50 }}>
                <Ionicons name="mail-open-outline" size={40} color="#CBD5D1" />
                <Text style={styles.dMuted}>{current === 'prio' ? 'Rien d’urgent : tout est traité.' : 'Aucun e-mail ici.'}</Text>
              </View>
            ) : (data.threads || []).map((t) => (
              <TouchableOpacity key={t.id} style={mailStyles.row} activeOpacity={0.75} onPress={() => onOpen(t)}>
                <View style={[mailStyles.av, { backgroundColor: t.color }, t.unread ? mailStyles.avUnread : null]}><Text style={mailStyles.avTxt}>{t.initials}</Text></View>
                <View style={{ flex: 1, minWidth: 0 }}>
                  <View style={mailStyles.r1}>
                    <Text style={[mailStyles.from, t.unread ? mailStyles.bold : null]} numberOfLines={1}>{t.from}{t.count > 1 ? '  ' + t.count : ''}</Text>
                    <Text style={mailStyles.date}>{t.date}</Text>
                  </View>
                  <Text style={[mailStyles.subj, t.unread ? mailStyles.bold : null]} numberOfLines={1}>{t.replied ? '↩ ' : ''}{t.subject}</Text>
                  <Text style={mailStyles.snip} numberOfLines={1}>{t.snippet}</Text>
                  {(MAIL_PRIO[t.priority] || (t.category && current !== 'cat:' + view.cat)) ? (
                    <View style={mailStyles.r3}>
                      <MailPrio p={t.priority} />
                      {t.category && view.view !== 'cat' ? <Text style={[mailStyles.cat, { color: t.cat_color || INK_3 }]} numberOfLines={1}>{t.category}</Text> : null}
                      {MAIL_PRIO[t.priority] && t.reason ? <Text style={mailStyles.reason} numberOfLines={1}>{t.reason}</Text> : null}
                    </View>
                  ) : null}
                </View>
              </TouchableOpacity>
            ))}
            {data.more ? (
              <TouchableOpacity style={mailStyles.more} onPress={onMore} activeOpacity={0.8}>
                {loading ? <ActivityIndicator color={BRAND} /> : <Text style={mailStyles.moreTxt}>Afficher les e-mails plus anciens</Text>}
              </TouchableOpacity>
            ) : null}
          </ScrollView>
        </View>
      )}
    </View>
  );
}

const MAIL_TONES = [
  { k: 'auto', l: 'Ton adapté' }, { k: 'formel', l: 'Très formel' }, { k: 'cordial', l: 'Chaleureux' }, { k: 'court', l: 'Bref' },
];

function NativeMailThread({ data, loading, busy, draft, onBack, onReply, onDraft, onAction, onCategory, onRefresh, aiOff, onAiReport }) {
  const [body, setBody] = useState('');
  const [to, setTo] = useState('');
  const [consigne, setConsigne] = useState('');
  const [ton, setTon] = useState('auto');
  const [catOpen, setCatOpen] = useState(false);
  const th = data && data.thread;
  useEffect(() => { if (data && data.reply_to) setTo(data.reply_to); }, [data && data.reply_to]); // eslint-disable-line
  useEffect(() => { if (draft) setBody(draft.text || ''); }, [draft]);
  const send = () => { if (!body.trim() || busy) return; onReply(th.id, to, body); };

  return (
    <KeyboardAvoidingView style={styles.detailWrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <DetailHeader title={th ? th.subject : 'Conversation'} onBack={onBack} />
      {!data ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : data.ok === false ? (
        <View style={styles.emptyBox}><Text style={styles.emptyTxt}>{data.error || data.message || 'Conversation introuvable.'}</Text></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 14, paddingBottom: 30 }} keyboardShouldPersistTaps="handled"
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          <Text style={mailStyles.tSubject}>{th.subject}</Text>
          {MAIL_PRIO[th.priority] ? (
            <View style={[mailStyles.prioBanner, { backgroundColor: MAIL_PRIO[th.priority].bg }]}>
              <Text style={{ color: MAIL_PRIO[th.priority].fg, fontWeight: '700', fontSize: 13 }}>
                ⚡ {th.priority === 'urgent' ? 'À traiter en urgence' : 'Réponse attendue'}{th.reason ? ' — ' + th.reason : ''}
              </Text>
            </View>
          ) : null}
          <View style={mailStyles.tools}>
            <TouchableOpacity style={[mailStyles.chip, { borderLeftColor: th.color || '#94A3B8' }]} onPress={() => setCatOpen(true)} activeOpacity={0.8}>
              <Text style={mailStyles.chipTxt} numberOfLines={1}>{th.category || 'Catégorie'}</Text><Ionicons name="chevron-down" size={14} color={INK_2} />
            </TouchableOpacity>
            <View style={{ flex: 1 }} />
            <TouchableOpacity style={mailStyles.ic} onPress={() => onAction('unread', th.id)} accessibilityLabel="Marquer non lu"><Ionicons name="mail-unread-outline" size={18} color={INK_2} /></TouchableOpacity>
            <TouchableOpacity style={mailStyles.ic} onPress={() => onAction(th.archived ? 'unarchive' : 'archive', th.id)} accessibilityLabel="Archiver"><Ionicons name="archive-outline" size={18} color={INK_2} /></TouchableOpacity>
          </View>

          {(data.messages || []).map((m) => (
            <View key={m.id} style={[mailStyles.msg, m.out ? mailStyles.msgOut : null]}>
              <View style={mailStyles.msgHead}>
                <View style={[mailStyles.avSm, { backgroundColor: m.color }]}><Text style={mailStyles.avTxt}>{m.initials}</Text></View>
                <View style={{ flex: 1 }}>
                  <Text style={mailStyles.msgFrom} numberOfLines={1}>{m.from}</Text>
                  <Text style={mailStyles.msgMeta} numberOfLines={1}>{m.email} · {m.date}</Text>
                  {m.by ? <Text style={mailStyles.msgBy} numberOfLines={1}>Envoyé par {m.by} via Assokit</Text> : null}
                </View>
              </View>
              <Text style={mailStyles.msgTxt} selectable>{m.text}</Text>
              {m.attachments && m.attachments.length ? (
                <Text style={mailStyles.att}>📎 {m.attachments.join(', ')} — à ouvrir depuis le site</Text>
              ) : null}
            </View>
          ))}

          <View style={mailStyles.reply}>
            <View style={mailStyles.replyRow}><Text style={mailStyles.replyLbl}>À</Text>
              <TextInput style={mailStyles.replyTo} value={to} onChangeText={setTo} autoCapitalize="none" keyboardType="email-address" /></View>
            <TextInput style={mailStyles.replyBody} value={body} onChangeText={setBody} multiline placeholder="Votre réponse…" placeholderTextColor={INK_3} textAlignVertical="top" />
            {draft && draft.todo && body.indexOf('[à compléter') !== -1 ? (
              <Text style={mailStyles.todo}>⚠︎ {draft.todo} élément{draft.todo > 1 ? 's' : ''} [à compléter] : remplacez-les avant d’envoyer.</Text>
            ) : null}
            {draft && draft.text ? <AiNote source="mail-brouillon" onReport={onAiReport} text={draft.text} style={{ marginTop: 4, marginBottom: 6 }} /> : null}
            <TextInput style={mailStyles.consigne} value={consigne} onChangeText={setConsigne} placeholder="Consigne pour l’IA (facultatif)" placeholderTextColor={INK_3} />
            <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={mailStyles.tones}>
              {MAIL_TONES.map((o) => (
                <TouchableOpacity key={o.k} style={[mailStyles.tone, ton === o.k ? mailStyles.toneOn : null]} onPress={() => setTon(o.k)} activeOpacity={0.8}>
                  <Text style={[mailStyles.toneTxt, ton === o.k ? mailStyles.toneTxtOn : null]}>{o.l}</Text>
                </TouchableOpacity>
              ))}
            </ScrollView>
            <View style={mailStyles.replyBtns}>
              <TouchableOpacity style={[mailStyles.btnAi, aiOff ? { opacity: 0.45 } : null]} accessibilityHint={aiOff ? 'Fonctions IA désactivées' : undefined} onPress={() => onDraft(th.id, consigne, ton, '')} activeOpacity={0.85} disabled={!!busy}>
                {busy === 'draft' ? <ActivityIndicator color="#fff" size="small" /> : <><Ionicons name="sparkles" size={15} color="#fff" /><Text style={mailStyles.btnPrimaryTxt}>Brouillon IA</Text></>}
              </TouchableOpacity>
              {body.trim() ? (
                <TouchableOpacity style={[mailStyles.btnImprove, aiOff ? { opacity: 0.45 } : null]} accessibilityHint={aiOff ? 'Fonctions IA désactivées' : undefined} onPress={() => onDraft(th.id, consigne, ton, body)} activeOpacity={0.85} disabled={!!busy}>
                  <Ionicons name="color-wand-outline" size={15} color="#6D28D9" /><Text style={mailStyles.btnImproveTxt}>Améliorer</Text>
                </TouchableOpacity>
              ) : null}
            </View>
            <View style={[mailStyles.replyBtns, { paddingTop: 0 }]}>
              <TouchableOpacity style={[mailStyles.btnSend, (!body.trim() || busy) ? { opacity: 0.5 } : null]} onPress={send} activeOpacity={0.85}>
                {busy === 'reply' ? <ActivityIndicator color="#fff" size="small" /> : <><Ionicons name="send" size={15} color="#fff" /><Text style={mailStyles.btnPrimaryTxt}>Envoyer</Text></>}
              </TouchableOpacity>
            </View>
            {data.account && data.account.demo ? <Text style={mailStyles.demoNote}>Démonstration : la réponse est rangée dans le fil, aucun e-mail ne part.</Text> : null}
          </View>
        </ScrollView>
      )}
      <Modal visible={catOpen} transparent animationType="fade" onRequestClose={() => setCatOpen(false)}>
        <Pressable style={mailStyles.modalBg} onPress={() => setCatOpen(false)}>
          <View style={[mailStyles.modalCard, sheetInset()]}>
            <Text style={mailStyles.modalTitle}>Ranger dans…</Text>
            <ScrollView style={{ maxHeight: 420 }}>
              {((data && data.categories) || []).map((c) => (
                <TouchableOpacity key={c.id} style={mailStyles.modalItem} onPress={() => { setCatOpen(false); onCategory(th.id, c.id); }}>
                  <View style={[mailStyles.dot, { backgroundColor: c.color }]} />
                  <Text style={[mailStyles.modalItemTxt, th && th.category_id === c.id ? { fontWeight: '800', color: BRAND } : null]}>{c.label}</Text>
                </TouchableOpacity>
              ))}
            </ScrollView>
          </View>
        </Pressable>
      </Modal>
    </KeyboardAvoidingView>
  );
}

const mailStyles = StyleSheet.create({
  searchBox: { flexDirection: 'row', alignItems: 'center', gap: 8, marginHorizontal: 12, marginTop: 10, marginBottom: 8, backgroundColor: '#fff', borderRadius: 12, borderWidth: 1, borderColor: LINE, paddingHorizontal: 12, height: 42 },
  searchInput: { flex: 1, fontSize: 14, color: INK },
  tab: { flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: '#fff', borderWidth: 1, borderColor: LINE, borderRadius: 999, paddingHorizontal: 12, height: 34 },
  tabOn: { backgroundColor: INK, borderColor: INK },
  tabTxt: { fontSize: 13, fontWeight: '600', color: INK_2, maxWidth: 170 },
  tabN: { backgroundColor: BRAND, borderRadius: 999, minWidth: 20, height: 18, paddingHorizontal: 6, alignItems: 'center', justifyContent: 'center' },
  tabNTxt: { color: '#fff', fontSize: 11, fontWeight: '800' },
  dot: { width: 9, height: 9, borderRadius: 3 },
  row: { flexDirection: 'row', gap: 11, paddingHorizontal: 14, paddingVertical: 11, backgroundColor: '#fff', borderBottomWidth: 1, borderBottomColor: SEP },
  av: { width: 38, height: 38, borderRadius: 19, alignItems: 'center', justifyContent: 'center', marginTop: 2 },
  avUnread: { borderWidth: 2, borderColor: '#10B981' },
  avSm: { width: 32, height: 32, borderRadius: 16, alignItems: 'center', justifyContent: 'center' },
  avTxt: { color: '#fff', fontWeight: '800', fontSize: 12 },
  r1: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  from: { flex: 1, fontSize: 14.5, color: INK_2 },
  bold: { fontWeight: '800', color: INK },
  date: { fontSize: 12, color: INK_3 },
  subj: { fontSize: 14, color: INK, marginTop: 1 },
  snip: { fontSize: 13, color: MUTE, marginTop: 1 },
  r3: { flexDirection: 'row', alignItems: 'center', gap: 6, marginTop: 5 },
  pill: { borderRadius: 6, paddingHorizontal: 6, paddingVertical: 2 },
  pillTxt: { fontSize: 10.5, fontWeight: '800', textTransform: 'uppercase' },
  cat: { fontSize: 11.5, fontWeight: '700', maxWidth: 130 },
  reason: { flex: 1, fontSize: 12, color: '#B91C1C' },
  more: { alignItems: 'center', padding: 16 },
  moreTxt: { color: BRAND, fontWeight: '700', fontSize: 14 },
  warn: { backgroundColor: '#FEF2F2', margin: 12, marginBottom: 0, borderRadius: 10, padding: 10 },
  warnTxt: { color: '#991B1B', fontSize: 13 },
  btnPrimary: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: BRAND, borderRadius: R_BTN, paddingHorizontal: 18, height: 46, marginTop: 18 },
  btnPrimaryTxt: { color: '#fff', fontWeight: '800', fontSize: 14 },
  tSubject: { fontSize: 19, fontWeight: '800', color: INK, marginBottom: 10 },
  prioBanner: { borderRadius: 10, padding: 10, marginBottom: 10 },
  tools: { flexDirection: 'row', alignItems: 'center', gap: 8, marginBottom: 12 },
  chip: { flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: '#fff', borderWidth: 1, borderColor: LINE, borderLeftWidth: 4, borderRadius: 10, paddingHorizontal: 10, height: 36, maxWidth: 220 },
  chipTxt: { fontSize: 13, fontWeight: '700', color: INK, flexShrink: 1 },
  ic: { width: 38, height: 36, borderRadius: 10, borderWidth: 1, borderColor: LINE, backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center' },
  msg: { backgroundColor: '#fff', borderWidth: 1, borderColor: LINE, borderRadius: R_CARD - 6, padding: 13, marginBottom: 10 },
  msgOut: { backgroundColor: '#F4FBF8', borderColor: '#D1FAE5' },
  msgHead: { flexDirection: 'row', alignItems: 'center', gap: 10, marginBottom: 10 },
  msgFrom: { fontSize: 14, fontWeight: '800', color: INK },
  msgMeta: { fontSize: 12, color: MUTE },
  msgBy: { fontSize: 11.5, color: '#047857', fontWeight: '700', marginTop: 2 },
  tones: { paddingHorizontal: 12, paddingTop: 8, gap: 6 },
  tone: { paddingHorizontal: 10, paddingVertical: 6, borderRadius: 999, borderWidth: 1, borderColor: LINE, backgroundColor: '#fff' },
  toneOn: { borderColor: '#8B5CF6', backgroundColor: '#F5F3FF' },
  toneTxt: { fontSize: 12, color: INK_2, fontWeight: '600' },
  toneTxtOn: { color: '#6D28D9' },
  btnImprove: { flex: 1, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, paddingHorizontal: 14, height: 44, borderRadius: 12, borderWidth: 1, borderColor: '#DDD6FE', backgroundColor: '#fff' },
  btnImproveTxt: { color: '#6D28D9', fontWeight: '700', fontSize: 13 },
  todo: { marginHorizontal: 12, marginTop: 8, padding: 8, borderRadius: 9, backgroundColor: '#FFFBEB', borderWidth: 1, borderColor: '#FDE68A', color: '#92400E', fontSize: 12 },
  msgTxt: { fontSize: 14.5, lineHeight: 21, color: '#1F2937' },
  att: { marginTop: 10, fontSize: 12.5, color: INK_2 },
  reply: { backgroundColor: '#fff', borderWidth: 1, borderColor: '#CBD5E1', borderRadius: R_CARD - 6, marginTop: 6, overflow: 'hidden' },
  replyRow: { flexDirection: 'row', alignItems: 'center', borderBottomWidth: 1, borderBottomColor: SEP, paddingHorizontal: 12 },
  replyLbl: { fontSize: 13, color: MUTE, width: 26 },
  replyTo: { flex: 1, fontSize: 14, color: INK, paddingVertical: 10 },
  replyBody: { minHeight: 130, fontSize: 14.5, color: INK, padding: 12 },
  consigne: { marginHorizontal: 12, borderWidth: 1, borderColor: LINE, borderRadius: 10, paddingHorizontal: 10, height: 40, fontSize: 13, color: INK, backgroundColor: SOFT },
  replyBtns: { flexDirection: 'row', gap: 8, padding: 12 },
  btnAi: { flex: 1, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, backgroundColor: '#7C3AED', borderRadius: 12, height: 44 },
  btnSend: { flex: 1, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, backgroundColor: BRAND, borderRadius: 12, height: 44 },
  demoNote: { fontSize: 12, color: MUTE, paddingHorizontal: 12, paddingBottom: 12 },
  modalBg: { flex: 1, backgroundColor: 'rgba(15,23,42,0.45)', justifyContent: 'flex-end' },
  modalCard: { backgroundColor: '#fff', borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: 18, paddingBottom: 34 },
  modalTitle: { fontSize: 16, fontWeight: '800', color: INK, marginBottom: 10 },
  modalItem: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 13, borderBottomWidth: 1, borderBottomColor: SEP },
  modalItemTxt: { fontSize: 15, color: INK },
});

/* ================================================================== */
/*  MENU « PLUS » (hub natif)                                           */
/* ================================================================== */
// admin: true  → visible uniquement pour les admins (mêmes autorisations que le site),
//                affiché avec un petit tag « Admin » pour qu'ils sachent qu'eux seuls le voient.
const MORE_GROUPS = [
  {
    title: 'Association',
    items: [
      { label: 'Adhérents', icon: 'people', nav: { screen: 'members' }, assoOnly: true },
      { label: 'Agenda', icon: 'calendar', nav: { screen: 'agenda' } },
      { label: 'Cotisations', icon: 'card', nav: { screen: 'cotisations' }, manage: true, assoOnly: true },
      { label: 'Subventions', icon: 'cash', nav: { screen: 'subventions' }, manage: true, assoOnly: true },
      { label: 'Assemblées', icon: 'clipboard', nav: { screen: 'assemblies' }, admin: true, assoOnly: true },
      { label: 'Émargement', icon: 'checkbox', nav: { screen: 'attendance' }, manage: true, assoOnly: true },
    ],
  },
  {
    // billing → droit Facturation (can_access_billing du serveur : admin, coordinateur, droit
    // finances), le même périmètre que /mon-asso-factures sur le site
    title: 'Finances',
    billing: true,
    items: [
      { label: 'Factures', icon: 'receipt', nav: { tab: 'factures' }, billing: true },
      { label: 'Devis', icon: 'document-text', nav: { screen: 'devis' }, billing: true },
      { label: 'Clients', icon: 'briefcase', nav: { screen: 'clients' }, billing: true },
      { label: 'Statistiques', icon: 'stats-chart', nav: { screen: 'stats' }, billing: true },
    ],
  },
  {
    title: 'Communication',
    items: [
      // feature : fonction de la formule (kpi.plan_locked) ; non incluse → entrée grisée, message neutre
      { label: 'Boîte mail', icon: 'mail-unread', nav: { screen: 'mail' }, badge: 'mail', mail: true, feature: 'feature_mail_inbox' },
      { label: 'Copilote IA', icon: 'sparkles', nav: { web: '/mon-asso-copilote', ai: 'répondre à vos questions sur votre structure' }, admin: true, feature: 'feature_ai_assistant' },
      { label: 'Messages', icon: 'chatbubbles', nav: { screen: 'messages' }, badge: 'msg', noFollower: true },
      { label: 'Notifications', icon: 'notifications', nav: { screen: 'notifications' }, badge: 'notif', noOrg: true },
      { label: 'Communication', icon: 'mail', nav: { screen: 'broadcasts' }, admin: true },
      { label: 'Coach IA', icon: 'sparkles', nav: { screen: 'coach' }, admin: true },
    ],
  },
  {
    title: 'Compte',
    items: [
      { label: 'Paramètres', icon: 'settings', nav: { screen: 'settings' }, noOrg: true },
      { label: 'Support', icon: 'help-buoy', nav: { screen: 'tickets' }, badge: 'support', noOrg: true },
    ],
  },
];

const FOUNDER_SHORTCUTS = [
  { label: 'Associations', icon: 'business', fk: 'associations' },
  { label: 'Abonnements', icon: 'card', fk: 'billing' },
  { label: 'Support', icon: 'chatbubbles', fk: 'support' },
  { label: 'Statistiques', icon: 'stats-chart', fk: 'stats' },
  { label: 'Blog SEO', icon: 'newspaper', fk: 'blog' },
  { label: 'Pilotage', icon: 'grid', fk: 'cockpit' },
];

/* Fonction absente de la formule de l'association (api/app-dashboard.php › plan_locked) : l'entrée
   reste visible, grisée avec un cadenas ; un appui n'ouvre qu'un message neutre (règle 3.1.1 d'Apple :
   ni prix, ni nom d'une autre formule, ni lien d'achat), sans navigation ni demande d'accord IA. */
const PLAN_LOCKED_TEXT = 'Cette fonction n’est pas incluse dans votre formule.';
function planLockedAlert(label) { Alert.alert(label || 'Fonction non incluse', PLAN_LOCKED_TEXT); }
/* En-tête de Plus : « Formule Pro », « Offre fondateur » (texte seul, sans lien). Le détail entre
   parenthèses (« ancien compte… ») reste dans Paramètres. Vide → null. */
function planHeadText(label) {
  const l = String(label || '').replace(/\s*\(.*\)\s*$/, '').trim();
  if (!l || l === '—') return null;
  return /^(formule|offre|essai)\b/i.test(l) ? l : 'Formule ' + l;
}

// noOrg : compte sans association (Fondateur, super-admin) : seulement Notifications, Paramètres, Support
// locked : clés feature_* non incluses dans la formule ; planLabel : nom de la formule (en-tête)
function NativeMore({ orgName, initials, logo, isFounder, isAdmin, canManage, canMail, canBill, isTpe, isFollower, counts, onNav, onLogout, trial, noOrg, locked, planLabel }) {
  const cnt = counts || {};
  const lockedSet = Array.isArray(locked) ? locked : [];
  const planHead = noOrg ? null : planHeadText(planLabel);
  return (
    <View style={styles.detailWrap}>
      <View style={styles.moreHeader}>
        <View style={styles.moreAvatar}>
          {logo ? <Image source={{ uri: logo }} style={styles.moreAvatarImg} resizeMode="contain" /> : <Text style={styles.moreAvatarTxt}>{initials || '·'}</Text>}
        </View>
        <View style={{ flex: 1 }}>
          <Text style={styles.moreOrg} numberOfLines={1}>{orgName || (noOrg ? 'Assokit' : 'Mon organisation')}</Text>
          {trial ? (
            <Text style={[styles.moreSub, { color: trial.expired ? '#B91C1C' : '#B45309', fontWeight: '700' }]} numberOfLines={1}>{trial.text}</Text>
          ) : <Text style={styles.moreSub} numberOfLines={1}>{noOrg ? 'Aucune association rattachée' : (planHead || 'Tous vos outils')}</Text>}
        </View>
      </View>
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 30 }} showsVerticalScrollIndicator={false}>
        {isFounder && (
          <View style={styles.founderBlock}>
            <TouchableOpacity accessibilityRole="button" style={styles.founderBanner} activeOpacity={0.9} onPress={() => onNav({ screen: 'founder' })}>
              <View style={styles.founderStar}><Ionicons name="star" size={20} color="#78350F" /></View>
              <View style={{ flex: 1 }}>
                <Text style={styles.founderTitle}>Espace Fondateur</Text>
                <Text style={styles.founderSub}>Piloter toute la plateforme Assokit</Text>
              </View>
              <Ionicons name="arrow-forward" size={18} color="#FCD34D" />
            </TouchableOpacity>
            <View style={styles.founderGrid}>
              {FOUNDER_SHORTCUTS.map((it) => (
                <TouchableOpacity accessibilityRole="button" key={it.label} style={styles.founderItem} activeOpacity={0.8} onPress={() => onNav({ founder: it.fk })}>
                  <View style={styles.founderItemIcon}><Ionicons name={it.icon} size={20} color="#B45309" /></View>
                  <Text style={styles.founderItemTxt} numberOfLines={1}>{it.label}</Text>
                </TouchableOpacity>
              ))}
            </View>
          </View>
        )}
        {MORE_GROUPS.map((g) => {
          // Masque les fonctions propres aux associations pour un profil TPE.
          // admin → admins seuls ; manage → admins ET coordinateurs ; billing → droit Facturation
          // (canBill absent : règle d'avant, admins seuls) — mêmes règles que le serveur ;
          // noFollower → masqué aux suiveurs (messagerie interne, comme le menu du site)
          const billOk = canBill === undefined ? isAdmin : !!canBill;
          const items = g.items.filter((it) => (!noOrg || it.noOrg) && (!it.admin || isAdmin) && (!it.manage || isAdmin || canManage) && (!it.billing || billOk) && (!it.mail || canMail) && (!it.assoOnly || !isTpe) && (!it.noFollower || !isFollower));
          if (items.length === 0) return null;
          return (
          <View key={g.title} style={{ marginBottom: 20 }}>
            <View style={styles.moreGroupHead}>
              <Text style={styles.moreGroupTitle}>{g.title}</Text>
              {g.admin && isAdmin ? <View style={styles.adminTag}><Ionicons name="shield-checkmark" size={10} color="#B45309" /><Text style={styles.adminTagTxt}>Admin</Text></View> : null}
            </View>
            <View style={styles.moreGrid}>
              {items.map((it) => {
                const off = !!(it.feature && lockedSet.indexOf(it.feature) !== -1);
                const n = !off && it.badge ? (cnt[it.badge] || 0) : 0;
                return (
                  <TouchableOpacity accessibilityRole="button" key={it.label} style={[styles.moreItem, off && { opacity: 0.55 }]} activeOpacity={0.8}
                    accessibilityLabel={off ? it.label + ', non incluse dans votre formule' : undefined}
                    onPress={() => (off ? planLockedAlert(it.label) : onNav(it.nav))}>
                    {it.admin && isAdmin && !g.admin && !off ? <View style={styles.adminTagCorner}><Text style={styles.adminTagTxt}>Admin</Text></View> : null}
                    <View style={[styles.moreItemIcon, off && { backgroundColor: '#F1F5F4' }]}>
                      <Ionicons name={off ? 'lock-closed-outline' : it.icon} size={22} color={off ? '#8A968F' : BRAND} />
                      {n > 0 && <View style={styles.moreBadge}><Text style={styles.moreBadgeTxt}>{n > 99 ? '99+' : n}</Text></View>}
                    </View>
                    <Text style={[styles.moreItemTxt, off && { color: '#8A968F' }]} numberOfLines={1}>{it.label}</Text>
                  </TouchableOpacity>
                );
              })}
            </View>
          </View>
          );
        })}
        <TouchableOpacity accessibilityRole="button" style={styles.logoutBtn} activeOpacity={0.85} onPress={onLogout}>
          <Ionicons name="log-out-outline" size={19} color="#DC2626" />
          <Text style={styles.logoutTxt}>Se déconnecter</Text>
        </TouchableOpacity>
      </ScrollView>
    </View>
  );
}

/* ================================================================== */
/*  ESPACE FONDATEUR (cockpit natif)                                   */
/* ================================================================== */
/* Plan & essai d'une association : l'app affiche les textes du serveur
   (ak_org_plan_state : plan_label, badge, badge_tone), les mêmes que le
   cockpit web et l'espace de l'association. badge_tone : trial | expired |
   active | suspended | cancelled | pending | gray. Sans ces champs (ancien
   serveur), on retombe sur organizations.status. */
const PLAN_TONE = {
  trial:     { bg: '#FEF3C7', color: '#B45309', icon: 'hourglass-outline', chip: 'ESSAI' },
  expired:   { bg: '#FEE2E2', color: '#B91C1C', icon: 'alert-circle-outline', chip: 'Essai terminé' },
  active:    { bg: '#D1FAE5', color: '#047857', icon: 'checkmark-circle-outline', chip: 'Active' },
  suspended: { bg: '#FEE2E2', color: '#B91C1C', icon: 'pause-circle-outline', chip: 'Suspendue' },
  cancelled: { bg: '#F1F5F4', color: '#5F6D66', icon: 'close-circle-outline', chip: 'Résiliée' },
  pending:   { bg: '#FFEDD5', color: '#C2410C', icon: 'time-outline', chip: 'Paiement' },
  gray:      { bg: '#F1F5F4', color: '#5F6D66', icon: 'ellipse-outline', chip: '—' },
};
function orgTone(o) {
  if (o && o.badge_tone && PLAN_TONE[o.badge_tone]) return o.badge_tone;
  const st = o && o.status;
  return st === 'trial' ? 'trial' : st === 'suspended' ? 'suspended' : st === 'cancelled' ? 'cancelled' : st === 'active' ? 'active' : 'gray';
}
// Pastille de statut d'une association (liste, cockpit, fiche)
// Association refusée par le Fondateur (refusée ET suspendue, comme sur le web) : liste
// (rejected) ou fiche (validation_status). Réactivée ensuite par le Fondateur : son statut
// réel (active, essai) reprend le dessus.
function orgRejected(o) { return !!o && (o.rejected === true || o.validation_status === 'rejected') && o.status === 'suspended'; }
// Réactiver une association refusée : seulement après une confirmation explicite
function confirmReactivate(o, go) {
  if (!orgRejected(o)) { go(); return; }
  Alert.alert('Association refusée', 'Cette association a été refusée. La réactiver quand même ?', [
    { text: 'Annuler', style: 'cancel' },
    { text: 'Réactiver', onPress: go },
  ]);
}
function orgChip(o) {
  if (orgRejected(o)) return { label: 'Refusée', bg: '#FEE2E2', color: '#B91C1C' };
  if (o && o.pending) return { label: 'À valider', bg: '#EDE9FE', color: '#6D28D9' };
  if (o && o.status === 'cancelled') return { label: PLAN_TONE.cancelled.chip, bg: PLAN_TONE.cancelled.bg, color: PLAN_TONE.cancelled.color };
  const tone = orgTone(o);
  const t = PLAN_TONE[tone];
  let label = t.chip;
  if (tone === 'pending' && o.badge) label = o.badge;            // « Paiement en retard » / « en attente »
  if (tone === 'gray') label = (o && o.status) || '—';
  return { label, bg: t.bg, color: t.color };
}
// « ESSAI · fin 23/10/2026 (J-14) » / « Essai terminé le 08/10/2026 », sinon null
function orgTrialLine(o) {
  if (!o) return null;
  if ((o.badge_tone === 'trial' || o.badge_tone === 'expired') && o.badge) return { text: o.badge, tone: o.badge_tone };
  if (o.trial_paused && o.badge) return { text: o.badge, tone: 'suspended' };   // « Essai suspendu · fin prévue le … »
  if (o.badge_tone === undefined && o.status === 'trial') return { text: 'ESSAI' + (o.trial_ends ? ' · fin ' + o.trial_ends : ''), tone: 'trial' };
  return null;
}
function orgPlanLabel(o) { return (o && (o.plan_label || o.plan)) || '—'; }
// Résiliation : l'abonnement Stripe n'a pas pu être annulé (stripe_warning du serveur) → le
// fondateur doit l'annuler lui-même, sinon la carte du client reste prélevée
function fdStripeWarn(text) {
  Alert.alert('⚠️ Abonnement Stripe toujours actif', String(text) + '\n\nL’association est bien résiliée.', [{ text: 'J’ai compris' }]);
}
// Réponse de la résiliation (api/app-founder-action.php) : abonnement Stripe annulé
// (stripe_cancelled) ou encore actif (stripe_warning). Ancien serveur sans ces clés : rien.
function fdResiliated(r) {
  if (!r) return;
  if (r.stripe_warning) { fdStripeWarn(r.stripe_warning); return; }
  if (!Array.isArray(r.stripe_cancelled)) return;
  Alert.alert('Association résiliée', r.stripe_cancelled.length
    ? 'Abonnement Stripe annulé : la carte du client n’est plus prélevée.'
    : 'C’est fait.');
}
function TrialLine({ o, style }) {
  const tl = orgTrialLine(o);
  if (!tl) return null;
  const t = PLAN_TONE[tl.tone] || PLAN_TONE.trial;
  return (
    <View style={[styles.trialLine, { backgroundColor: t.bg }, style]} accessible accessibilityLabel={tl.text}>
      <Ionicons name={t.icon} size={13} color={t.color} />
      <Text style={[styles.trialLineTxt, { color: t.color }]} numberOfLines={1}>{tl.text}</Text>
    </View>
  );
}
function OrgChip({ o }) {
  const c = orgChip(o);
  return <View style={[styles.fcChip, { backgroundColor: c.bg }]}><Text style={[styles.fcChipTxt, { color: c.color }]}>{c.label}</Text></View>;
}
const plural = (n, one, many) => (n > 1 ? many : one);

const FC_MINI = [
  { key: 'orgs', color: '#059669', bg: '#ECFDF5', icon: 'business', label: 'Associations', fmt: (k) => String(k.orgs_total ?? 0), sub: (k) => (k.orgs_active ?? 0) + ' ' + plural(k.orgs_active ?? 0, 'active', 'actives') + ' · ' + (k.orgs_trial ?? 0) + ' ' + plural(k.orgs_trial ?? 0, 'essai', 'essais') },
  { key: 'users', color: '#7C3AED', bg: '#F5F3FF', icon: 'people', label: 'Utilisateurs', fmt: (k) => String(k.users ?? 0), sub: () => 'tous rôles' },
  { key: 'ia', color: '#2563EB', bg: '#EFF6FF', icon: 'sparkles', label: 'Générations IA', fmt: (k) => String(k.ia_nb ?? 0), sub: (k) => (k.ia_credits != null ? String(Number(k.ia_credits) || 0) + ' crédits ce mois-ci' : fmtEuro(k.ia_cost) + ' dépensés') },
];

const FC_TILES = [
  { key: 'associations', icon: 'business', color: '#059669', bg: '#ECFDF5', title: 'Associations', desc: 'Gérer · valider · suspendre' },
  { key: 'billing', icon: 'card', color: '#2563EB', bg: '#EFF6FF', title: 'Abonnements', desc: 'MRR · impayés · relances' },
  { key: 'plans', icon: 'pricetags', color: '#0D9488', bg: '#F0FDFA', title: 'Formules', desc: 'Prix · limites · fonctions' },
  { key: 'support', icon: 'chatbubbles', color: '#7C3AED', bg: '#F5F3FF', title: 'Support', desc: 'Tickets & messages' },
  { key: 'contacts', icon: 'mail', color: '#DB2777', bg: '#FDF2F8', title: 'Contacts', desc: 'Demandes du site · prospects' },
  { key: 'stats', icon: 'stats-chart', color: '#0891B2', bg: '#ECFEFF', title: 'Statistiques', desc: 'Croissance · emails · SMS' },
  { key: 'projects', icon: 'folder-open', color: '#4F46E5', bg: '#EEF2FF', title: 'Projets', desc: 'Toutes les orgs' },
  { key: 'activity', icon: 'pulse', color: '#0284C7', bg: '#F0F9FF', title: 'Activité', desc: 'Journal de la plateforme' },
  { key: 'blog', icon: 'newspaper', color: '#D97706', bg: '#FFFBEB', title: 'Blog SEO', desc: 'Générer & programmer' },
  { key: 'annuaire', icon: 'map', color: '#0369A1', bg: '#F0F9FF', title: 'Annuaire France', desc: 'Assos par région · dept · catégorie' },
  { key: 'prospects', icon: 'rocket', color: '#DB2777', bg: '#FDF2F8', title: 'Prospection', desc: 'Emailing ciblé · relances' },
  { key: 'settings', icon: 'business', color: '#45544D', bg: '#F1F5F4', title: 'Société', desc: 'Infos légales · TVA · IBAN' },
];

function NativeFounder({ data, loading, onRefresh, onBack, hasAsso, onGotoAsso, onLogout, onTile, onNotifs, notifCount, onOpenOrg }) {
  const k = (data && data.kpis) || {};
  const sig = (data && data.signals) || {};
  const orgs = (data && data.orgs) || [];
  const mo = (data && data.month) || {};
  const signals = [];
  if (sig.pending > 0) signals.push({ tone: '#B45309', bg: '#FEF3C7', icon: 'construct', t: sig.pending + ' validation' + (sig.pending > 1 ? 's' : '') + ' en attente', filter: 'pending' });
  // unpaid_nb compte des factures, unpaid_orgs les associations que liste le filtre « Impayés »
  // (ancien serveur sans unpaid_orgs : factures seules)
  if (sig.unpaid_nb > 0) signals.push({ tone: '#B91C1C', bg: '#FEE2E2', icon: 'cash', filter: 'unpaid',
    t: sig.unpaid_nb + ' ' + plural(sig.unpaid_nb, 'facture impayée', 'factures impayées')
      + (sig.unpaid_orgs > 0 ? ' · ' + sig.unpaid_orgs + ' ' + plural(sig.unpaid_orgs, 'asso', 'assos') : '')
      + ' · ' + fmtEuro(sig.unpaid_total) });
  if (sig.expiring > 0) signals.push({ tone: '#B45309', bg: '#FEF3C7', icon: 'hourglass', t: sig.expiring + ' ' + plural(sig.expiring, 'essai se termine', 'essais se terminent') + ' sous 7 jours', filter: 'trial' });
  if (sig.trial_expired > 0) signals.push({ tone: '#B91C1C', bg: '#FEE2E2', icon: 'alert-circle', t: sig.trial_expired + ' ' + plural(sig.trial_expired, 'essai terminé', 'essais terminés') + ' sans formule payante', filter: 'trial' });
  const ctcUnread = sig.contacts_unread || 0;
  if (ctcUnread > 0) signals.push({ tone: '#BE185D', bg: '#FCE7F3', icon: 'mail-unread', t: ctcUnread + ' nouveau' + (ctcUnread > 1 ? 'x' : '') + ' message' + (ctcUnread > 1 ? 's' : '') + ' de contact', screen: 'contacts', filter: 'all' });
  // Tickets support avec un message d'association non lu (retombe à 0 à l'ouverture du fil)
  const supUnread = sig.support_unread || 0;
  if (supUnread > 0) signals.push({ tone: '#1D4ED8', bg: '#DBEAFE', icon: 'chatbubbles', t: supUnread + ' ' + plural(supUnread, 'ticket support à lire', 'tickets support à lire'), screen: 'support', filter: 'open' });

  // Essais exclus du MRR : « payantes » = abonnement payant actif (ancien serveur : actives)
  const active = k.orgs_active ?? 0, trial = k.orgs_trial ?? 0, trialEnded = k.orgs_trial_expired ?? 0;
  const paying = k.orgs_paying ?? active;
  const tot = Math.max(1, active + trial + trialEnded);

  return (
    <View style={[styles.fcWrap, Platform.OS === 'ios' && { top: -Constants.statusBarHeight }]}>
      <StatusBar barStyle="light-content" />
      <ScrollView style={styles.fcScroll} contentContainerStyle={{ paddingBottom: 34 }} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor="#059669" colors={['#059669']} />}>

        {/* Header premium vert + halo doré fondateur — le vert remonte jusqu'en haut (notch) */}
        <View style={styles.fcHeaderWrap}>
          <LinearGradient colors={['#12D3A0', '#0AA57E', '#0E7490']} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }}
            style={[styles.fcHeader, Platform.OS === 'ios' && { paddingTop: Constants.statusBarHeight + 10 }]}>
            <View style={styles.fcOrbGold} />
            <View style={styles.fcOrbDark} />
            <View>
              <View style={styles.fcTopRow}>
                <TouchableOpacity accessibilityRole="button" accessibilityLabel="Retour" style={styles.fcBack} activeOpacity={0.8} onPress={onBack}>
                  <Ionicons name="chevron-back" size={19} color="#EAF2EE" />
                </TouchableOpacity>
                <Text style={styles.fcTopTitle}>Espace Fondateur</Text>
                {hasAsso ? (
                  <TouchableOpacity accessibilityRole="button" style={styles.fcAssoBtn} activeOpacity={0.85} onPress={onGotoAsso}>
                    <Ionicons name="business" size={13} color="#3A2A08" />
                    <Text style={styles.fcAssoTxt}>Mode Asso</Text>
                    <Ionicons name="arrow-forward" size={12} color="#3A2A08" />
                  </TouchableOpacity>
                ) : <View style={{ width: 40 }} />}
              </View>
              <View style={styles.fcHelloRow}>
                <Text style={styles.fcHello}>Bienvenue {data && data.first_name ? data.first_name : ''} 👋</Text>
                <View style={styles.fcSeal}><Text style={styles.fcSealTxt}><Ionicons name="construct" size={10} color="#3A2A08" /> FONDATEUR</Text></View>
              </View>
              <View style={styles.fcSubRow}>
                <View style={styles.fcLive} />
                <Text style={styles.fcSub}>Pilotage de la plateforme Assokit · en direct</Text>
              </View>
            </View>
          </LinearGradient>
        </View>

        {!data ? (
          <View style={[styles.homeLoader, { flex: 1, paddingTop: 50 }]}><ActivityIndicator size="large" color="#059669" /></View>
        ) : (
          <View style={{ paddingHorizontal: 16 }}>
            {/* MRR vedette — verre liquide */}
            <TouchableOpacity accessibilityRole="button" activeOpacity={0.9} onPress={() => onTile('billing', 'all')} style={styles.fcSpotShadow}>
              <BlurView intensity={40} tint="light" style={styles.fcSpot}>
                <View style={styles.fcSpotGloss} />
                <View style={styles.fcSpotTop}>
                  <View style={styles.fcSpotIc}><Ionicons name="cash" size={16} color="#B45309" /></View>
                  <Text style={styles.fcSpotLb}>Revenu mensuel récurrent</Text>
                  <View style={styles.fcSpotChip}><Text style={styles.fcSpotChipTxt}>{paying} {plural(paying, 'payante', 'payantes')}</Text></View>
                </View>
                <Text style={styles.fcSpotVal}>{fmtEuro(k.mrr)}<Text style={styles.fcSpotUnit}> / mois</Text></Text>
                <View style={styles.fcDistTrack}>
                  <View style={[styles.fcDistFill, { flex: active, backgroundColor: '#059669' }]} />
                  <View style={[styles.fcDistFill, { flex: trial, backgroundColor: '#FBBF24' }]} />
                  <View style={[styles.fcDistFill, { flex: trialEnded, backgroundColor: '#F87171' }]} />
                  <View style={{ flex: Math.max(0, tot - active - trial - trialEnded) }} />
                </View>
                <View style={[styles.fcDistMeta, { flexWrap: 'wrap', rowGap: 4 }]}>
                  <Text style={styles.fcDistTxt}><Text style={{ color: '#059669', fontWeight: '800' }}>■</Text> {active} {plural(active, 'active', 'actives')}</Text>
                  <Text style={styles.fcDistTxt}><Text style={{ color: '#FBBF24', fontWeight: '800' }}>■</Text> {trial} {plural(trial, 'essai', 'essais')}</Text>
                  {trialEnded > 0 ? <Text style={styles.fcDistTxt}><Text style={{ color: '#F87171', fontWeight: '800' }}>■</Text> {trialEnded} {plural(trialEnded, 'essai terminé', 'essais terminés')}</Text> : null}
                </View>
                <Text style={styles.fcSpotNote}>Hors essais gratuits</Text>
              </BlurView>
            </TouchableOpacity>

            {/* Notifications + Créer */}
            <View style={styles.fcActions}>
              <TouchableOpacity accessibilityRole="button" style={styles.fcNotif} activeOpacity={0.85} onPress={onNotifs}>
                <Ionicons name="notifications" size={16} color="#45544D" />
                <Text style={styles.fcNotifTxt}>Notifications</Text>
                {notifCount > 0 ? <View style={styles.fcNotifPill}><Text style={styles.fcNotifPillTxt}>{notifCount > 99 ? '99+' : notifCount}</Text></View> : null}
              </TouchableOpacity>
              <TouchableOpacity accessibilityRole="button" style={styles.fcCreate} activeOpacity={0.9} onPress={() => onTile('create')}>
                <Ionicons name="add" size={17} color="#3A2A08" />
                <Text style={styles.fcCreateTxt}>Créer une association</Text>
              </TouchableOpacity>
            </View>

            {/* mini KPIs */}
            <View style={styles.fcMiniRow}>
              {FC_MINI.map((m) => (
                <View key={m.key} style={styles.fcMini}>
                  <View style={[styles.fcMiniIc, { backgroundColor: m.bg }]}><Ionicons name={m.icon} size={15} color={m.color} /></View>
                  <Text style={styles.fcMiniVal}>{m.fmt(k)}</Text>
                  <Text style={styles.fcMiniLb}>{m.label}</Text>
                  <Text style={styles.fcMiniSub} numberOfLines={1}>{m.sub(k)}</Text>
                </View>
              ))}
            </View>

            {/* Ce mois-ci */}
            <View style={styles.fcMonthCard}>
              <Text style={styles.fcMonthTitle}><Ionicons name="calendar-outline" size={13} color="#45544D" /> Ce mois-ci</Text>
              <View style={styles.fcMonthRow}>
                <View style={styles.fcMonthItem}><Text style={[styles.fcMonthVal, { color: '#059669' }]}>+{mo.new_orgs ?? 0}</Text><Text style={styles.fcMonthLb}>nouvelles assos</Text></View>
                <View style={styles.fcMonthSep} />
                <View style={styles.fcMonthItem}><Text style={[styles.fcMonthVal, { color: '#2563EB' }]}>+{mo.new_users ?? 0}</Text><Text style={styles.fcMonthLb}>utilisateurs</Text></View>
                <View style={styles.fcMonthSep} />
                <View style={styles.fcMonthItem}><Text style={[styles.fcMonthVal, { color: '#B45309' }]}>{fmtEuro(mo.ca_paid)}</Text><Text style={styles.fcMonthLb}>encaissé</Text></View>
              </View>
            </View>

            {/* Signaux à traiter */}
            {signals.length > 0 && (
              <>
                <View style={styles.fcSecRow}>
                  <Text style={styles.fcSec}>À TRAITER</Text>
                  <View style={styles.fcSecN}><Text style={styles.fcSecNTxt}>{signals.length}</Text></View>
                </View>
                {signals.map((s, i) => (
                  <TouchableOpacity accessibilityRole="button" key={i} style={styles.fcSignal} activeOpacity={0.85} onPress={() => onTile(s.screen || 'associations', s.filter)}>
                    <View style={[styles.fcSignalIc, { backgroundColor: s.bg }]}><Ionicons name={s.icon} size={16} color={s.tone} /></View>
                    <Text style={styles.fcSignalTxt} numberOfLines={2}>{s.t}</Text>
                    <Ionicons name="chevron-forward" size={16} color="#CBD5D1" />
                  </TouchableOpacity>
                ))}
              </>
            )}

            {/* Centre de contrôle */}
            <Text style={[styles.fcSec, { marginTop: 22, marginBottom: 12 }]}>CENTRE DE CONTRÔLE</Text>
            <View style={styles.fcTiles}>
              {FC_TILES.map((t) => {
                const tileBadge = t.key === 'contacts' ? ctcUnread : t.key === 'support' ? supUnread : 0;
                return (
                <TouchableOpacity accessibilityRole="button" key={t.key} style={styles.fcTile} activeOpacity={0.88} onPress={() => onTile(t.key, t.key === 'billing' ? 'unpaid' : 'all')}>
                  <View style={[styles.fcTileIc, { backgroundColor: t.bg }]}><Ionicons name={t.icon} size={21} color={t.color} /></View>
                  {tileBadge > 0 ? <View style={styles.fcTileBadge}><Text style={styles.fcTileBadgeTxt}>{tileBadge > 99 ? '99+' : tileBadge}</Text></View> : null}
                  <Text style={styles.fcTileTitle}>{t.title}</Text>
                  <Text style={styles.fcTileDesc} numberOfLines={1}>{t.desc}</Text>
                </TouchableOpacity>
                );
              })}
            </View>

            {/* Dernières associations */}
            <Text style={[styles.fcSec, { marginTop: 22, marginBottom: 12 }]}>DERNIÈRES ASSOCIATIONS</Text>
            <View style={styles.fcPanel}>
              {orgs.map((o, i) => (
                <TouchableOpacity accessibilityRole="button" key={o.id} style={[styles.fcOrgRow, i > 0 ? styles.fcOrgBorder : null]} activeOpacity={0.8} onPress={() => (onOpenOrg ? onOpenOrg(o.id) : onTile('associations', 'all'))}>
                  <View style={styles.fcOrgAv}><Text style={styles.fcOrgAvTxt}>{(o.name || '?').slice(0, 2).toUpperCase()}</Text></View>
                  <View style={{ flex: 1, minWidth: 0 }}>
                    <Text style={styles.fcOrgName} numberOfLines={1}>{o.name}</Text>
                    <Text style={styles.fcOrgSub} numberOfLines={1}>{orgPlanLabel(o)} · {o.nb_users} util. · {o.created}</Text>
                    <TrialLine o={o} style={{ marginTop: 5 }} />
                  </View>
                  <OrgChip o={o} />
                </TouchableOpacity>
              ))}
              <TouchableOpacity accessibilityRole="button" style={styles.fcSeeAll} activeOpacity={0.8} onPress={() => onTile('associations', 'all')}>
                <Text style={styles.fcSeeAllTxt}>Voir toutes les associations</Text>
                <Ionicons name="arrow-forward" size={15} color="#059669" />
              </TouchableOpacity>
            </View>

            {onLogout ? (
              <TouchableOpacity accessibilityRole="button" style={styles.fcLogout} activeOpacity={0.85} onPress={onLogout}>
                <Ionicons name="log-out-outline" size={19} color="#DC2626" />
                <Text style={styles.fcLogoutTxt}>Se déconnecter</Text>
              </TouchableOpacity>
            ) : null}
          </View>
        )}
      </ScrollView>
    </View>
  );
}

/* Écran natif : gestion des associations (Fondateur) — aucune page web */
const FC_ORG_FILTERS = [
  { key: 'all', label: 'Toutes' },
  { key: 'pending', label: 'À valider' },
  { key: 'unpaid', label: 'Impayés' },
  { key: 'trial', label: 'Essais' },
];
function NativeFounderOrgs({ data, loading, filter, onFilter, onRefresh, onBack, onAction, onOpen, busyId }) {
  const orgs = data ? (data.orgs || []) : null;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Associations" onBack={onBack} />
      <View style={styles.fcFilters}>
        {FC_ORG_FILTERS.map((f) => (
          <TouchableOpacity accessibilityRole="button" key={f.key} style={[styles.fcFilter, filter === f.key && styles.fcFilterOn]} activeOpacity={0.8} onPress={() => onFilter(f.key)}>
            <Text style={[styles.fcFilterTxt, filter === f.key && styles.fcFilterTxtOn]}>{f.label}</Text>
          </TouchableOpacity>
        ))}
      </View>
      {!orgs ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : orgs.length === 0 ? (
        <View style={styles.emptyBox}><Ionicons name="business-outline" size={42} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucune association</Text></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 24 }} showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          {orgs.map((o) => {
            const busy = busyId === o.id;
            return (
              <View key={o.id} style={styles.fcOrgCard}>
                <TouchableOpacity accessibilityRole="button" style={styles.fcOrgCardTop} activeOpacity={0.7} onPress={() => onOpen && onOpen(o.id)}>
                  <View style={styles.fcOrgAv}><Text style={styles.fcOrgAvTxt}>{o.initials}</Text></View>
                  <View style={{ flex: 1, minWidth: 0 }}>
                    <Text style={styles.fcOrgName} numberOfLines={1}>{o.name}</Text>
                    <Text style={styles.fcOrgSub} numberOfLines={1}>{orgPlanLabel(o)} · {o.nb_users} util. · {o.created}</Text>
                  </View>
                  <OrgChip o={o} />
                  <Ionicons name="chevron-forward" size={16} color="#CBD5D1" style={{ marginLeft: 4 }} />
                </TouchableOpacity>
                <TrialLine o={o} />
                {o.unpaid_nb > 0 && <Text style={styles.fcOrgUnpaid}>⚠︎ {o.unpaid_nb} impayé{o.unpaid_nb > 1 ? 's' : ''} · {fmtEuro(o.unpaid_total)}</Text>}
                <View style={styles.fcOrgActions}>
                  {busy ? <ActivityIndicator size="small" color={BRAND} style={{ paddingVertical: 6 }} /> : o.pending ? (
                    <>
                      <TouchableOpacity accessibilityRole="button" style={[styles.fcAct, styles.fcActGo]} activeOpacity={0.85} onPress={() => onAction(o.id, 'validate')}><Ionicons name="checkmark" size={15} color="#fff" /><Text style={styles.fcActGoTxt}>Valider</Text></TouchableOpacity>
                      <TouchableOpacity accessibilityRole="button" style={[styles.fcAct, styles.fcActNo]} activeOpacity={0.85} onPress={() => onAction(o.id, 'reject')}><Text style={styles.fcActNoTxt}>Refuser</Text></TouchableOpacity>
                    </>
                  ) : (
                    <>
                      {o.status === 'suspended' ? (
                        <TouchableOpacity accessibilityRole="button" style={[styles.fcAct, styles.fcActGo]} activeOpacity={0.85} onPress={() => confirmReactivate(o, () => onAction(o.id, 'activate'))}><Ionicons name="play" size={14} color="#fff" /><Text style={styles.fcActGoTxt}>Réactiver</Text></TouchableOpacity>
                      ) : o.status !== 'cancelled' ? (
                        <TouchableOpacity accessibilityRole="button" style={[styles.fcAct, styles.fcActNo]} activeOpacity={0.85} onPress={() => onAction(o.id, 'suspend')}><Ionicons name="pause" size={14} color="#B91C1C" /><Text style={styles.fcActNoTxt}>Suspendre</Text></TouchableOpacity>
                      ) : null}
                      {(o.is_trial || o.trial_expired) && o.status !== 'cancelled' ? (
                        <TouchableOpacity accessibilityRole="button" accessibilityLabel={'Prolonger l’essai de ' + o.name} style={[styles.fcAct, styles.fcActTrial]} activeOpacity={0.85}
                          onPress={() => Alert.alert('Prolonger l’essai', o.name + (o.badge ? '\n' + o.badge : ''), [
                            { text: 'Annuler', style: 'cancel' },
                            { text: '+7 jours', onPress: () => onAction(o.id, 'extend_trial', { days: 7 }) },
                            { text: '+14 jours', onPress: () => onAction(o.id, 'extend_trial', { days: 14 }) },
                          ])}>
                          <Ionicons name="hourglass-outline" size={14} color="#B45309" /><Text style={styles.fcActTrialTxt}>Prolonger</Text>
                        </TouchableOpacity>
                      ) : null}
                    </>
                  )}
                </View>
              </View>
            );
          })}
        </ScrollView>
      )}
    </View>
  );
}

/* Fondateur — Fiche détaillée d'une association : toutes ses informations (demande d'inscription,
   contact, structure, formulaire, activité ; api/app-founder-org-detail.php), valider / refuser une
   demande en attente, éditer, changer de plan, prolonger l'essai, résilier, note */
// Lignes « libellé / valeur » d'une section de la fiche ; kind tel / mail / url : valeur cliquable
function OdRows({ rows, onWeb }) {
  const list = (rows || []).filter((r) => r && r.value !== undefined && r.value !== null && String(r.value) !== '');
  if (!list.length) return null;
  const href = (r) => r.kind === 'tel' ? 'tel:' + String(r.value).replace(/[^0-9+]/g, '')
    : r.kind === 'mail' ? 'mailto:' + r.value : r.kind === 'url' ? String(r.value) : null;
  return (
    <View style={styles.odPanel}>
      {list.map((r, i) => {
        const h = onWeb ? href(r) : null;
        const Row = h ? TouchableOpacity : View;
        return (
          <Row key={(r.key || r.label) + i} style={[styles.odKv, i > 0 && styles.odMemberBorder]} activeOpacity={0.7}
            onPress={h ? () => onWeb(h) : undefined} accessibilityRole={h ? 'link' : undefined}>
            <Text style={styles.odKvLbl}>{r.label}</Text>
            <Text style={[styles.odKvVal, h ? { color: BRAND } : null]} selectable={!h}>{String(r.value)}</Text>
          </Row>
        );
      })}
    </View>
  );
}
const OD_REVIEW_TONE = {
  request:   { bg: '#FFFBEB', border: '#FDE68A', color: '#92400E', icon: 'phone-portrait-outline' },
  pending:   { bg: '#FFFBEB', border: '#FDE68A', color: '#92400E', icon: 'hourglass-outline' },
  rejected:  { bg: '#FEF2F2', border: '#FECACA', color: '#B91C1C', icon: 'close-circle-outline' },
  withdrawn: { bg: '#F1F5F4', border: '#E2E8E5', color: '#5F6D66', icon: 'arrow-undo-outline' },
};
function NativeFounderOrgDetail({ data, loading, busy, onBack, onRefresh, onEdit, onAction, onWeb }) {
  const o = data ? data.org : null;
  const plans = (data && data.plans) || [];
  const members = (data && data.members) || [];
  const canNote = !!(data && data.can_note);
  // Fiche complète (serveur récent) ; absente d'un ancien serveur : sections masquées
  const fiche = (data && data.fiche) || [];
  const contact = (data && data.contact) || null;
  const signup = (data && data.signup) || null;
  const review = (data && data.review) || null;
  const activity = (data && data.activity) || null;
  // Demande de l'app iPhone en attente : seuls Valider / Refuser (le serveur refuse le reste, 409)
  const locked = !!(review && review.locked);
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [plan, setPlan] = useState('');
  const [note, setNote] = useState('');
  const loadedId = useRef(null);
  const loadedPlan = useRef(null);
  useEffect(() => {
    if (o && loadedId.current !== o.id) {
      loadedId.current = o.id; loadedPlan.current = o.plan || '';
      setName(o.name || ''); setEmail(o.billing_email || ''); setPlan(o.plan || ''); setNote(o.note || '');
    } else if (o && loadedPlan.current !== (o.plan || '')) {
      // Le plan a changé côté serveur (enregistrement, prolongation d'essai) : on suit
      loadedPlan.current = o.plan || ''; setPlan(o.plan || '');
    }
  }, [o]);
  if (!o) return <DetailLoading title="Association" onBack={onBack} onRetry={onRefresh} />;
  const planChanged = plan !== (o.plan || '');
  const dirty = o && (name.trim() !== (o.name || '') || email.trim() !== (o.billing_email || '') || planChanged || note !== (o.note || ''));
  const canSave = name.trim().length > 1 && !busy && dirty;
  const tone = PLAN_TONE[orgTone(o)] || PLAN_TONE.gray;
  const chip = orgChip(o);
  const target = plans.find((p) => p.slug === plan) || null;
  const targetLabel = target ? (target.label || target.name) : plan;
  const trialDays = o.trial_days || 14;
  const inTrial = !!(o.is_trial || o.trial_expired || (o.badge_tone === undefined && o.status === 'trial'));
  // Conséquence d'un changement de formule (ak_org_set_plan côté serveur)
  const planHint = !planChanged || !target ? '' : target.is_trial
    ? (o.is_trial && !o.trial_expired && o.trial_ends
      ? 'Passage en ' + targetLabel + ' : l’essai garde sa fin actuelle (' + o.trial_ends + ').'
      : 'Passage en ' + targetLabel + ' : essai de ' + trialDays + ' jours à partir d’aujourd’hui.')
    : (inTrial
      ? 'L’essai prendra fin : l’association passera en formule ' + targetLabel + ' (active).'
      : 'La formule passera de ' + orgPlanLabel(o) + ' à ' + targetLabel + '.')
      // Offre fondateur : ak_org_set_plan pose la garantie de 12 mois (une garantie déjà posée est gardée)
      + (target.slug === 'fondateur' ? ' Ses fonctions et son prix seront garantis 12 mois à partir d’aujourd’hui (une garantie déjà en place est conservée).' : '');
  const save = () => {
    const payload = { org_id: o.id, action: 'edit', name: name.trim(), billing_email: email.trim(), plan, plan_id: target ? target.id : undefined, note };
    if (!planChanged) { onEdit(payload); return; }
    Alert.alert('Changer de formule ?', planHint, [{ text: 'Annuler', style: 'cancel' }, { text: 'Confirmer', onPress: () => onEdit(payload) }]);
  };
  const extend = (d) => Alert.alert('Prolonger l’essai de ' + d + ' jours ?',
    (o.trial_expired ? 'L’essai est terminé : il reprend aujourd’hui pour ' + d + ' jours.' : 'Nouvelle fin : ' + d + ' jours après le ' + (o.trial_ends || 'la fin actuelle') + '.'),
    [{ text: 'Annuler', style: 'cancel' }, { text: 'Prolonger', onPress: () => onAction(o.id, 'extend_trial', { days: d }) }]);
  // Statut lisible : celui du badge serveur (un essai terminé est « Essai terminé », pas « Suspendue » ;
  // un client payant resté en statut « trial » est « Active »). Sans badge (ancien serveur) : le statut.
  const TONE_STATUS = { cancelled: 'Résiliée', expired: 'Essai terminé', trial: 'En essai', suspended: 'Suspendue', pending: 'Active', active: 'Active' };
  const statusLabel = o.status === 'cancelled' ? 'Résiliée' : orgRejected(o) ? 'Refusée' : o.pending ? 'À valider' : (o.badge_tone && TONE_STATUS[o.badge_tone]) ? TONE_STATUS[o.badge_tone]
    : o.status === 'trial' ? 'En essai' : o.status === 'active' ? 'Active' : o.status === 'suspended' ? 'Suspendue' : o.status;
  // « Essai suspendu · fin prévue le … » : suspendue à la main pendant l'essai (trial_paused)
  const showBadge = !!o.badge && (['trial', 'expired', 'pending'].includes(o.badge_tone) || !!o.trial_paused);
  const withdrawn = !!(review && review.withdrawn);
  const rTone = review ? OD_REVIEW_TONE[review.state] : null;
  const typeLbl = o.org_type === 'tpe' ? 'Entreprise' : o.org_type === 'asso' ? 'Association' : '';
  const validate = () => Alert.alert('Valider la demande ?', review && review.is_request
    ? 'L’essai PRO de ' + trialDays + ' jours démarre maintenant et l’administrateur reçoit l’e-mail « Votre espace Assokit est activé ».'
    : o.name + ' pourra utiliser Assokit.',
    [{ text: 'Annuler', style: 'cancel' }, { text: 'Valider', onPress: () => onAction(o.id, 'validate') }]);
  const reject = () => Alert.alert('Refuser la demande ?', review && review.is_request
    ? 'Le demandeur reçoit un e-mail poli ; l’espace reste fermé. Il pourra retirer sa demande.'
    : o.name + ' sera refusée et suspendue.',
    [{ text: 'Annuler', style: 'cancel' }, { text: 'Refuser', style: 'destructive', onPress: () => onAction(o.id, 'reject') }]);
  // Sections en lecture seule
  const signupRows = signup ? [
    { label: 'Origine', value: signup.source_label },
    { label: 'Demandée le', value: signup.requested },
    { label: 'Espace ouvert le', value: signup.completed },
    { label: 'Formule vue sur le site', value: signup.plan_choice },
    { label: 'Demande n°', value: signup.id },
    { label: 'Statut de la demande', value: signup.status_label },
    { label: 'Adresse IP', value: signup.ip },
    review && review.state === 'validated' && review.at ? { label: 'Validée le', value: review.at + (review.by ? ' par ' + review.by : '') } : null,
    { label: 'Note', value: signup.note },
  ] : (review && review.state === 'validated' && review.at ? [{ label: 'Validée le', value: review.at + (review.by ? ' par ' + review.by : '') }] : []);
  const contactRows = contact ? [
    { label: 'Nom', value: contact.name + (contact.function ? ' · ' + contact.function : '') },
    { label: 'E-mail', value: contact.email, kind: 'mail' },
    { label: 'Téléphone', value: contact.phone, kind: 'tel' },
    { label: 'E-mail confirmé', value: contact.email_verified === true ? 'Oui' : contact.email_verified === false ? 'Pas encore' : '' },
    { label: 'Dernière connexion', value: contact.last_login || (contact.user_id ? 'Jamais' : '') },
    { label: 'Compte créé le', value: contact.account_created },
  ] : [];
  const activityRows = activity ? [
    { label: 'Utilisateurs actifs', value: typeof o.nb_users === 'number' ? String(o.nb_users) : '' },
    { label: 'Dernière activité', value: activity.last_activity || 'Aucune connexion' },
    { label: 'Projets', value: typeof activity.nb_projects === 'number' ? String(activity.nb_projects) : '' },
    { label: 'Application installée', value: (activity.apps || []).length ? activity.apps.join(' et ') : 'Non' },
    activity.unpaid_nb > 0 ? { label: 'Impayés', value: activity.unpaid_nb + ' facture' + (activity.unpaid_nb > 1 ? 's' : '') + ' · ' + fmtEuro(activity.unpaid_total) } : null,
  ] : [];
  // Prix de la formule, espace Fondateur seulement (mêmes textes que le sélecteur : « 21,99 € HT/mois », « Gratuit », « Sur devis ») ; rien pendant un essai
  const curPlan = o.plan_id ? (plans.find((p) => p.id === o.plan_id) || null) : null;
  const priceTxt = o.is_trial || o.trial_expired ? ''
    : curPlan && curPlan.price_text ? curPlan.price_text
    : (o.price_cents > 0 ? fmtEuro2(o.price_cents / 100) + '/mois' : '');
  return (
    <KeyboardAvoidingView style={styles.detailWrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={0}>
      <DetailHeader title={o.org_type === 'tpe' ? 'Entreprise' : 'Association'} onBack={onBack} />
      <ScrollView style={{ flex: 1 }} contentContainerStyle={{ padding: 18, paddingBottom: 40 }} keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>

        <View style={styles.odHead}>
          <View style={styles.fcOrgAv}><Text style={styles.fcOrgAvTxt}>{(o.name || '?').slice(0, 2).toUpperCase()}</Text></View>
          <View style={{ flex: 1, minWidth: 0 }}>
            <Text style={styles.odTitle} numberOfLines={1}>{o.name}</Text>
            <Text style={styles.odMeta}>{typeLbl ? typeLbl + ' · ' : ''}{statusLabel} · {o.nb_users} membre{o.nb_users > 1 ? 's' : ''}{o.created ? ' · créée le ' + o.created : ''}</Text>
          </View>
        </View>

        {/* Validation : demande iPhone ou association à valider (Valider / Refuser), refus, retrait */}
        {review && rTone ? (
          <View style={[styles.odReview, { backgroundColor: rTone.bg, borderColor: rTone.border }]}>
            <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
              <Ionicons name={rTone.icon} size={17} color={rTone.color} />
              <Text style={[styles.odReviewTitle, { color: rTone.color }]}>{review.label}</Text>
            </View>
            {review.state === 'request' ? <Text style={[styles.odReviewTxt, { color: rTone.color }]}>Rien n’est actif tant que la demande n’est pas validée : l’administrateur ne peut pas se connecter, l’essai démarre à la validation.{signup && signup.requested ? ' Demandée le ' + signup.requested + '.' : ''}</Text> : null}
            {review.state === 'withdrawn' ? <Text style={[styles.odReviewTxt, { color: rTone.color }]}>L’espace est fermé et les informations transmises ont été effacées à la demande du demandeur.</Text> : null}
            {review.state === 'rejected' && (review.reason || review.at) ? <Text style={[styles.odReviewTxt, { color: rTone.color }]}>{review.at ? 'Le ' + review.at + '. ' : ''}{review.reason ? 'Motif : ' + review.reason : ''}</Text> : null}
            {review.can_decide ? (
              <View style={[styles.fcOrgActions, { marginTop: 12 }]}>
                {busy ? <ActivityIndicator size="small" color={BRAND} style={{ paddingVertical: 6 }} /> : (
                  <>
                    <TouchableOpacity accessibilityRole="button" style={[styles.fcAct, styles.fcActGo]} activeOpacity={0.85} onPress={validate}><Ionicons name="checkmark" size={15} color="#fff" /><Text style={styles.fcActGoTxt}>Valider</Text></TouchableOpacity>
                    <TouchableOpacity accessibilityRole="button" style={[styles.fcAct, styles.fcActNo]} activeOpacity={0.85} onPress={reject}><Text style={styles.fcActNoTxt}>Refuser</Text></TouchableOpacity>
                  </>
                )}
              </View>
            ) : null}
          </View>
        ) : null}

        {/* Formule actuelle + essai : mêmes textes que le cockpit web (serveur) */}
        <View style={[styles.odPlanCard, { borderColor: tone.bg }]}>
          <View style={{ flexDirection: 'row', alignItems: 'center', gap: 10 }}>
            <View style={[styles.odPlanIc, { backgroundColor: tone.bg }]}><Ionicons name={tone.icon} size={18} color={tone.color} /></View>
            <View style={{ flex: 1, minWidth: 0 }}>
              <Text style={styles.odPlanLbl}>FORMULE ACTUELLE</Text>
              <Text style={styles.odPlanName} numberOfLines={1}>{orgPlanLabel(o)}{priceTxt ? <Text style={styles.odPlanPrice}>{'  ·  ' + priceTxt}</Text> : null}</Text>
            </View>
            <View style={[styles.fcChip, { backgroundColor: chip.bg }]}><Text style={[styles.fcChipTxt, { color: chip.color }]}>{chip.label}</Text></View>
          </View>
          {showBadge ? <Text style={[styles.odPlanBadge, { color: tone.color }]}>{o.badge}</Text>
            : (o.badge_tone === undefined && o.trial_ends ? <Text style={[styles.odPlanBadge, { color: PLAN_TONE.trial.color }]}>ESSAI · fin {o.trial_ends}</Text> : null)}
          {/* Limites et compteurs du mois (api/app-founder-org-detail.php › plan_card, sans prix) */}
          {data.plan_card && Array.isArray(data.plan_card.summary) && data.plan_card.summary.length > 0 ? (
            <Text style={[styles.odHint, { marginTop: 10, marginBottom: 0 }]}>{data.plan_card.summary.join(' · ')}</Text>
          ) : null}
          {data.plan_card && Array.isArray(data.plan_card.usage) && data.plan_card.usage.length > 0 ? (
            <Text style={[styles.odHint, { marginTop: 4, marginBottom: 0 }]}>{data.plan_card.usage.map((u) => u.text).join('\n')}</Text>
          ) : null}
          {data.plan_card && Array.isArray(data.plan_card.states) ? data.plan_card.states.filter((st) => st.tone !== 'trial').map((st, i) => (
            <Text key={'pcs' + i} style={[styles.odHint, { marginTop: 4, marginBottom: 0, fontWeight: '600' }]}>{st.text}</Text>
          )) : null}
          {o.can_extend_trial && !locked ? (
            <View style={styles.odExtendRow}>
              {[7, 14].map((d) => (
                <TouchableOpacity accessibilityRole="button" key={d} style={[styles.odExtendBtn, busy && { opacity: 0.5 }]} activeOpacity={0.85} disabled={!!busy} onPress={() => extend(d)}>
                  <Ionicons name="add-circle-outline" size={16} color="#B45309" />
                  <Text style={styles.odExtendTxt}>Prolonger de {d} j</Text>
                </TouchableOpacity>
              ))}
            </View>
          ) : null}
        </View>

        {signupRows.some((r) => r && r.value) ? (
          <>
            <Text style={[styles.blogLabel, { marginTop: 18 }]}>Demande d’inscription</Text>
            <OdRows rows={signupRows} onWeb={onWeb} />
          </>
        ) : null}
        {contactRows.some((r) => r && r.value) ? (
          <>
            <Text style={[styles.blogLabel, { marginTop: 18 }]}>Contact</Text>
            <OdRows rows={contactRows} onWeb={onWeb} />
          </>
        ) : null}
        {fiche.length > 0 ? (
          <>
            <Text style={[styles.blogLabel, { marginTop: 18 }]}>{o.org_type === 'tpe' ? 'Entreprise' : 'Structure'}</Text>
            <OdRows rows={fiche} onWeb={onWeb} />
          </>
        ) : null}
        {signup && ((signup.details || []).length > 0 || signup.notes) ? (
          <>
            <Text style={[styles.blogLabel, { marginTop: 18 }]}>Formulaire d’inscription</Text>
            {(signup.details || []).length > 0 ? <OdRows rows={signup.details} /> : null}
            {signup.notes ? <View style={[styles.odPanel, { paddingVertical: 12 }]}><Text style={styles.odKvVal} selectable>{signup.notes}</Text></View> : null}
          </>
        ) : null}
        {activityRows.some((r) => r && r.value) ? (
          <>
            <Text style={[styles.blogLabel, { marginTop: 18 }]}>Activité</Text>
            <OdRows rows={activityRows} />
          </>
        ) : null}

        <Text style={[styles.blogLabel, { marginTop: 22 }]}>Nom de l'organisation</Text>
        <TextInput style={styles.blogInput} value={name} onChangeText={setName} placeholder="Nom" placeholderTextColor="#9AA7A1" />
        <Text style={styles.blogLabel}>Email de facturation</Text>
        <TextInput style={styles.blogInput} value={email} onChangeText={setEmail} placeholder="contact@asso.fr" placeholderTextColor="#9AA7A1" keyboardType="email-address" autoCapitalize="none" autoCorrect={false} />

        {plans.length > 0 && !locked && !withdrawn && (
          <>
            <Text style={styles.blogLabel}>Formule</Text>
            {o.plan_known === false && o.plan ? (
              <Text style={styles.odHint}>« {orgPlanLabel(o)} » est un ancien libellé : choisissez une formule ci-dessous pour l’aligner.</Text>
            ) : null}
            <View style={styles.blogCats}>
              {plans.map((p) => {
                const on = plan === p.slug;
                const price = p.price_text || (p.is_trial ? 'Essai' : '');
                return (
                  <TouchableOpacity accessibilityRole="button" accessibilityState={{ selected: on }} key={p.slug} style={[styles.planChip, on && styles.planChipOn]} activeOpacity={0.85} onPress={() => setPlan(p.slug)}>
                    <Text style={[styles.planChipName, on && { color: '#fff' }]}>{p.label || p.name}</Text>
                    {price ? <Text style={[styles.planChipPrice, on && { color: 'rgba(255,255,255,0.85)' }]}>{price}</Text> : null}
                  </TouchableOpacity>
                );
              })}
            </View>
            {planHint ? <Text style={[styles.odHint, { marginTop: 8 }]}>{planHint}</Text> : null}
          </>
        )}

        {canNote && (
          <>
            <Text style={styles.blogLabel}>Note interne <Text style={{ color: '#9AA7A1', fontWeight: '400' }}>(privée)</Text></Text>
            <TextInput style={[styles.blogInput, { height: 90, textAlignVertical: 'top' }]} value={note} onChangeText={setNote} placeholder="Commentaires privés sur cette asso…" placeholderTextColor="#9AA7A1" multiline />
          </>
        )}

        <TouchableOpacity accessibilityRole="button" style={[styles.lgBtn, !canSave && styles.lgBtnOff]} activeOpacity={0.9} disabled={!canSave} onPress={save}>
          {busy ? <ActivityIndicator color="#fff" /> : <><Ionicons name="save" size={17} color="#fff" /><Text style={styles.lgBtnTxt}>Enregistrer</Text></>}
        </TouchableOpacity>

        {/* Actions rapides (aucune pendant une demande iPhone en attente : Valider / Refuser ci-dessus) */}
        {!locked ? (
        <View style={styles.odActions}>
          {o.status === 'suspended' ? (
            <TouchableOpacity accessibilityRole="button" style={[styles.odBtn, { backgroundColor: '#ECFDF5', borderColor: '#A7F3D0' }]} activeOpacity={0.85} onPress={() => confirmReactivate(o, () => onAction(o.id, 'activate'))}>
              <Ionicons name="play" size={16} color="#047857" /><Text style={[styles.odBtnTxt, { color: '#047857' }]}>Réactiver</Text>
            </TouchableOpacity>
          ) : o.status !== 'cancelled' ? (
            <TouchableOpacity accessibilityRole="button" style={[styles.odBtn, { backgroundColor: '#FFFBEB', borderColor: '#FDE68A' }]} activeOpacity={0.85} onPress={() => onAction(o.id, 'suspend')}>
              <Ionicons name="pause" size={16} color="#B45309" /><Text style={[styles.odBtnTxt, { color: '#B45309' }]}>Suspendre</Text>
            </TouchableOpacity>
          ) : null}
          {o.status !== 'cancelled' && (
            <TouchableOpacity accessibilityRole="button" style={[styles.odBtn, { backgroundColor: '#FEF2F2', borderColor: '#FECACA' }]} activeOpacity={0.85}
              onPress={() => Alert.alert('Résilier ?', 'L’association passera en statut « résiliée »' + (inTrial ? ' et son essai prendra fin (formule Démarrage)' : '') + '. Confirmer ?', [{ text: 'Annuler', style: 'cancel' }, { text: 'Résilier', style: 'destructive', onPress: () => onAction(o.id, 'resiliate') }])}>
              <Ionicons name="close-circle" size={16} color="#B91C1C" /><Text style={[styles.odBtnTxt, { color: '#B91C1C' }]}>Résilier</Text>
            </TouchableOpacity>
          )}
        </View>
        ) : null}

        {members.length > 0 && (
          <>
            {/* nb_users : total des membres actifs ; la liste s'arrête à 50 (members_more = le reste) */}
            <Text style={[styles.blogLabel, { marginTop: 22 }]}>Membres ({typeof o.nb_users === 'number' && o.nb_users >= members.length ? o.nb_users : members.length})</Text>
            <View style={styles.odPanel}>
              {members.map((m, i) => (
                <View key={m.id || i} style={[styles.odMember, i > 0 && styles.odMemberBorder]}>
                  <View style={{ flex: 1, minWidth: 0 }}>
                    <Text style={styles.odMemberName} numberOfLines={1}>{m.name}</Text>
                    <Text style={styles.odMemberMail} numberOfLines={1}>{m.email}{m.last_login ? ' · vu le ' + m.last_login : ''}</Text>
                  </View>
                  {m.role === 'admin' && <View style={[styles.fcChip, { backgroundColor: '#EDE9FE' }]}><Text style={[styles.fcChipTxt, { color: '#6D28D9' }]}>Admin</Text></View>}
                  {/* Téléphone perdu : le Fondateur retire la double authentification (action reset_2fa) */}
                  {data.can_reset_2fa === true && m.totp_enabled === true && m.id ? (
                    <TouchableOpacity accessibilityRole="button" accessibilityLabel={'Réinitialiser la double authentification de ' + (m.email || m.name)}
                      style={[styles.od2faBtn, busy && { opacity: 0.5 }]} activeOpacity={0.85} disabled={!!busy}
                      onPress={() => Alert.alert('Réinitialiser la 2FA ?',
                        'Réinitialiser la double authentification de ' + (m.email || m.name) + ' ? À la prochaine connexion, le mot de passe suffira.',
                        [{ text: 'Annuler', style: 'cancel' }, { text: 'Réinitialiser', style: 'destructive', onPress: () => onAction(o.id, 'reset_2fa', { user_id: m.id }) }])}>
                      <Ionicons name="key-outline" size={13} color="#B45309" />
                      <Text style={styles.od2faTxt}>Réinitialiser la 2FA</Text>
                    </TouchableOpacity>
                  ) : null}
                </View>
              ))}
              {o.members_more > 0 && (
                <View style={[styles.odMember, styles.odMemberBorder]}>
                  <Text style={styles.odMemberMail}>+ {o.members_more} autre{o.members_more > 1 ? 's' : ''} membre{o.members_more > 1 ? 's' : ''}</Text>
                </View>
              )}
            </View>
          </>
        )}
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

/* Fondateur — Gestion des formules (natif) : liste + créer/éditer/supprimer.
   Grille de novembre 2026 : Essentiel (ak-essentiel), Pro (assokit), Équipe (ak-equipe), Sur-mesure,
   et les lignes masquées Offre fondateur, Essai Pro (pro-essai) et Démarrage (accès limité).
   Limites et fonctions : la liste vient du serveur (api/app-founder-plans.php › fields, lue dans
   ak_plan_limit_keys / ak_plan_feature_keys de plan-helpers.php, la même que /fondateur-plans) ;
   les listes ci-dessous ne servent que de libellés courts et de repli (ancien serveur).
   Vide = illimité, 0 = bloqué. Écran du Fondateur seulement : les prix n'y sont jamais vus d'un client. */
const PLAN_QUOTAS = [
  { key: 'limit_adherents', label: 'Membres (bureau compris)' }, { key: 'limit_managers', label: 'Gestionnaires' },
  { key: 'limit_users', label: 'Comptes utilisateurs' }, { key: 'limit_invoices_total', label: 'Factures (total)' },
  { key: 'limit_quotes_total', label: 'Devis (total)' }, { key: 'limit_contacts', label: 'Contacts' },
  { key: 'limit_ai_text_per_month', label: 'Crédits IA / mois' }, { key: 'limit_ai_image_per_month', label: 'IA image / mois' },
  { key: 'limit_emails_per_month', label: 'E-mails / mois' }, { key: 'limit_mail_ai_batches_per_month', label: 'Lots de tri IA / mois' },
];
// def : valeur d'une nouvelle formule (colonne en base : 1 pour les fonctions apparues avec la grille)
const PLAN_FEATURES = [
  { key: 'feature_email_diffusion', label: 'Envois groupés d’e-mails', def: true },
  { key: 'feature_advanced_stats', label: 'Prévisions et analytique illimitée' },
  { key: 'feature_recurring_invoices', label: 'Relances automatiques et factures récurrentes' },
  { key: 'feature_signature_quotes', label: 'Devis signés en ligne' },
  { key: 'feature_ai_assistant', label: 'Copilote IA et priorités du jour', def: true },
  { key: 'feature_mail_inbox', label: 'Boîte Gmail intégrée', def: true },
  { key: 'feature_mail_ai_sort', label: 'Tri IA de la boîte mail', def: true },
  { key: 'feature_ai_daily_all', label: 'Priorités IA pour chaque membre', def: true },
  { key: 'feature_anomalies', label: 'Détection des anomalies', def: true },
  { key: 'feature_team_planning', label: 'Planning d’équipe et absences', def: true },
  { key: 'feature_prospection', label: 'Prospection partagée', def: true },
  { key: 'feature_activity_log', label: 'Journal d’activité', def: true },
  { key: 'feature_shared_inbox', label: 'Boîte mail partagée', def: true },
  { key: 'feature_treasurer_digest', label: 'Point du lundi du trésorier', def: true },
  { key: 'feature_priority_support', label: 'Support prioritaire' },
  { key: 'feature_custom_domain', label: 'Domaine personnel (pas encore disponible)' },
  { key: 'feature_dedicated_support', label: 'Interlocuteur unique' },
];
// Liste du serveur (ordre et clés), libellé court local quand la clé est connue ; repli : liste locale
function planFieldList(server, local) {
  if (!Array.isArray(server) || server.length === 0) return local;
  const byKey = {};
  local.forEach((x) => { byKey[x.key] = x; });
  return server.filter((x) => x && typeof x.key === 'string').map((x) => ({
    key: x.key,
    label: (byKey[x.key] && byKey[x.key].label) || String(x.label || x.key),
    def: typeof x.default === 'boolean' ? x.default : !!(byKey[x.key] && byKey[x.key].def),
  }));
}
function blankPlan(quotas, features) {
  const p = { id: 0, slug: '', name: '', tagline: '', price_eur: '', price_label: '', is_custom_quote: false, is_featured: false, is_visible: false, display_order: 0 };
  (quotas || PLAN_QUOTAS).forEach((q) => { p[q.key] = ''; });
  (features || PLAN_FEATURES).forEach((f) => { p[f.key] = !!f.def; });
  return p;
}
// « 500 membres · 10 gest. » pour la liste (limites vides = illimité)
function planLimitsLine(p) {
  const n = (v) => (v === null || v === undefined || v === '' ? null : Number(v));
  const fr = (v) => String(v).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00A0');
  const ad = n(p.limit_adherents), mg = n(p.limit_managers);
  const parts = [];
  if (ad !== null) parts.push(fr(ad) + ' membres');
  if (mg !== null) parts.push(fr(mg) + ' gest.');
  return parts.join(' · ');
}
// Slugs des lignes de la grille (plan-catalog-helpers.php, AK_PLAN_FIXED_SLUGS) : repli si le serveur
// n'envoie pas slug_fixed
const PLAN_GRID_SLUGS = ['ak-essentiel', 'assokit', 'ak-equipe', 'sur-mesure', 'fondateur', 'pro-essai', 'demarrage'];
function NativeFounderPlans({ data, loading, busy, onRefresh, onBack, onSave, onDelete, onToggle }) {
  const plans = data ? (data.plans || []) : null;
  const quotas = planFieldList(data && data.fields && data.fields.limits, PLAN_QUOTAS);
  const features = planFieldList(data && data.fields && data.fields.features, PLAN_FEATURES);
  const [form, setForm] = useState(null); // null = liste ; objet = édition/création
  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }));

  // Édition d'une formule existante
  const openEdit = (p) => {
    const f = { ...blankPlan(quotas, features), ...p };
    quotas.forEach((q) => { f[q.key] = (p[q.key] === null || p[q.key] === undefined) ? '' : String(p[q.key]); });
    f.price_eur = p.price_eur != null ? String(p.price_eur) : '';
    setForm(f);
  };

  // Plans et prix : Fondateur seul (403 forbidden pour un super-admin, comme sur le site)
  if (data && data.ok === false) {
    return <DetailError title="Formules" onBack={onBack} onRetry={onRefresh}
      data={data.error === 'forbidden' ? { ...data, message: 'Réservé au Fondateur.' } : data} />;
  }

  if (form) {
    const isNew = !form.id;
    const slugLocked = !!(form.is_system || form.slug_fixed);
    // Offre fondateur, essai, accès limité : jamais proposés à la souscription (le serveur le force aussi)
    const neverVisible = !!form.never_visible;
    const canSave = form.slug.trim().length > 0 && form.name.trim().length > 0 && !busy;
    return (
      <KeyboardAvoidingView style={styles.detailWrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={0}>
        <DetailHeader title={isNew ? 'Nouvelle formule' : 'Modifier la formule'} onBack={() => setForm(null)} />
        <ScrollView style={{ flex: 1 }} contentContainerStyle={{ padding: 18, paddingBottom: 40 }} keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}>
          <View style={{ flexDirection: 'row', gap: 10 }}>
            <View style={{ flex: 1.3 }}><Text style={styles.blogLabel}>Nom</Text><TextInput style={styles.blogInput} value={form.name} onChangeText={(v) => setF('name', v)} placeholder="Ex : Sur-mesure Réseau" placeholderTextColor="#9AA7A1" /></View>
            <View style={{ flex: 1 }}><Text style={styles.blogLabel}>Slug</Text><TextInput style={[styles.blogInput, slugLocked && { color: '#8A968F' }]} value={form.slug} editable={!slugLocked} onChangeText={(v) => setF('slug', v.toLowerCase().replace(/[^a-z0-9-]/g, ''))} placeholder="sur-mesure-reseau" placeholderTextColor="#9AA7A1" autoCapitalize="none" /></View>
          </View>
          {form.system_hint ? (
            <Text style={styles.odHint}>{form.system_hint}{form.is_system ? ' Son slug ne peut pas changer et elle ne peut pas être supprimée.' : ''}</Text>
          ) : form.is_system ? (
            <Text style={styles.odHint}>{form.is_trial ? 'Formule d’essai attribuée à l’inscription (' + (form.label || form.name) + ').' : 'Accès limité attribué à la fin d’un essai.'} Son slug ne peut pas changer et elle ne peut pas être supprimée.</Text>
          ) : null}
          <Text style={styles.blogLabel}>Accroche</Text>
          <TextInput style={styles.blogInput} value={form.tagline} onChangeText={(v) => setF('tagline', v)} placeholder="Ex : Associations actives et TPE" placeholderTextColor="#9AA7A1" />
          <View style={{ flexDirection: 'row', gap: 10 }}>
            <View style={{ flex: 1 }}><Text style={styles.blogLabel}>Prix (€ HT/mois)</Text><TextInput style={[styles.blogInput, !isNew && form.slug === 'fondateur' && { color: '#8A968F' }]} editable={isNew || form.slug !== 'fondateur'} value={form.price_eur} onChangeText={(v) => setF('price_eur', v.replace(/[^0-9.,]/g, '').replace(',', '.'))} placeholder="0.00" placeholderTextColor="#9AA7A1" keyboardType="decimal-pad" /></View>
            <View style={{ flex: 1 }}><Text style={styles.blogLabel}>Libellé prix</Text><TextInput style={styles.blogInput} value={form.price_label} onChangeText={(v) => setF('price_label', v)} placeholder="Sur devis…" placeholderTextColor="#9AA7A1" /></View>
          </View>

          <Text style={[styles.blogLabel, { marginTop: 16 }]}>Limites <Text style={{ color: '#9AA7A1', fontWeight: '400' }}>(vide = illimité, 0 = bloqué)</Text></Text>
          <Text style={styles.odHint}>Gestionnaires : administrateurs, coordinateurs et référents. Un lot de tri IA = 15 conversations.</Text>
          <View style={styles.plnGrid}>
            {quotas.map((q) => (
              <View key={q.key} style={styles.plnQuota}>
                <Text style={styles.plnQuotaLbl}>{q.label}</Text>
                <TextInput style={styles.plnQuotaInp} value={String(form[q.key] ?? '')} onChangeText={(v) => setF(q.key, v.replace(/[^0-9]/g, ''))} placeholder="∞" placeholderTextColor="#B8C4C0" keyboardType="number-pad" />
              </View>
            ))}
          </View>

          <Text style={[styles.blogLabel, { marginTop: 16 }]}>Fonctions incluses</Text>
          <View style={styles.plnPanel}>
            {features.map((ft, i) => (
              <View key={ft.key} style={[styles.plnFeat, i > 0 && styles.odMemberBorder]}>
                <Text style={styles.plnFeatLbl}>{ft.label}</Text>
                <Switch value={!!form[ft.key]} onValueChange={(v) => setF(ft.key, v)} trackColor={{ true: BRAND, false: '#CBD5D1' }} />
              </View>
            ))}
          </View>

          <Text style={styles.blogLabel}>Ordre d’affichage</Text>
          <TextInput style={styles.blogInput} value={String(form.display_order ?? '')} onChangeText={(v) => setF('display_order', v.replace(/[^0-9]/g, ''))} placeholder="0" placeholderTextColor="#9AA7A1" keyboardType="number-pad" />
          <Text style={styles.odHint}>Les plus petits nombres passent en premier (Mon abonnement, sélecteurs du cockpit).</Text>

          <View style={styles.plnPanel}>
            <View style={styles.plnFeat}><Text style={[styles.plnFeatLbl, neverVisible && { color: '#8A968F' }]}>Proposée à la souscription</Text><Switch value={!neverVisible && !!form.is_visible} disabled={neverVisible} onValueChange={(v) => setF('is_visible', v)} trackColor={{ true: BRAND, false: '#CBD5D1' }} /></View>
            <View style={[styles.plnFeat, styles.odMemberBorder]}><Text style={styles.plnFeatLbl}>Formule mise en avant</Text><Switch value={!!form.is_featured} onValueChange={(v) => setF('is_featured', v)} trackColor={{ true: BRAND, false: '#CBD5D1' }} /></View>
            <View style={[styles.plnFeat, styles.odMemberBorder]}><Text style={styles.plnFeatLbl}>Sur devis (prix masqué)</Text><Switch value={!!form.is_custom_quote} onValueChange={(v) => setF('is_custom_quote', v)} trackColor={{ true: BRAND, false: '#CBD5D1' }} /></View>
          </View>
          <Text style={styles.odHint}>{neverVisible ? 'Cette formule reste toujours masquée : elle ne se souscrit jamais.' : 'La page Tarifs affiche toujours Essentiel, Pro, Équipe et Sur-mesure, avec son propre texte.'}</Text>

          <TouchableOpacity accessibilityRole="button" style={[styles.lgBtn, !canSave && styles.lgBtnOff]} activeOpacity={0.9} disabled={!canSave}
            onPress={() => {
              const payload = { action: isNew ? 'create' : 'update', plan_id: form.id || undefined, slug: form.slug.trim(), name: form.name.trim(), tagline: form.tagline.trim(), price_eur: parseFloat(form.price_eur) || 0, price_label: form.price_label.trim(), is_custom_quote: form.is_custom_quote ? 1 : 0, is_featured: form.is_featured ? 1 : 0, is_visible: form.is_visible && !neverVisible ? 1 : 0, display_order: parseInt(form.display_order, 10) || 0 };
              quotas.forEach((q) => { payload[q.key] = form[q.key] === '' ? '' : parseInt(form[q.key], 10); });
              features.forEach((f) => { payload[f.key] = form[f.key] ? 1 : 0; });
              onSave(payload, () => setForm(null));
            }}>
            {busy ? <ActivityIndicator color="#fff" /> : <><Ionicons name="save" size={17} color="#fff" /><Text style={styles.lgBtnTxt}>{isNew ? 'Créer la formule' : 'Enregistrer'}</Text></>}
          </TouchableOpacity>
          {/* Lignes de la grille (slug figé) : jamais supprimées, on les masque (plan-catalog-helpers.php) */}
          {!isNew && !form.is_system && !form.slug_fixed && (
            <TouchableOpacity accessibilityRole="button" style={{ alignSelf: 'center', paddingVertical: 14 }} activeOpacity={0.7}
              onPress={() => Alert.alert('Supprimer cette formule ?', 'Action définitive (impossible si une association l’utilise).', [{ text: 'Annuler', style: 'cancel' }, { text: 'Supprimer', style: 'destructive', onPress: () => onDelete(form.id, () => setForm(null)) }])}>
              <Text style={{ color: '#DC2626', fontWeight: '700', fontSize: 14 }}>Supprimer la formule</Text>
            </TouchableOpacity>
          )}
        </ScrollView>
      </KeyboardAvoidingView>
    );
  }

  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Formules" onBack={onBack} />
      {!plans ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 28 }} showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          <TouchableOpacity accessibilityRole="button" style={[styles.projNewBtn, { alignSelf: 'flex-start', marginBottom: 14 }]} activeOpacity={0.85} onPress={() => setForm(blankPlan(quotas, features))}>
            <Ionicons name="add" size={18} color="#fff" /><Text style={styles.projNewTxt}>Nouvelle formule</Text>
          </TouchableOpacity>
          {plans.length === 0 ? (
            <View style={styles.emptyBox}><Ionicons name="pricetags-outline" size={40} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucune formule</Text></View>
          ) : plans.map((p) => {
            const shown = p.label || p.name;
            // Ligne de la grille pas encore passée par la migration (grille_version vide) ; ancien serveur : rien
            const notGrid = p.grille === false && (p.slug_fixed === true || PLAN_GRID_SLUGS.indexOf(p.slug) !== -1);
            return (
            <TouchableOpacity accessibilityRole="button" key={p.id} style={styles.plnCard} activeOpacity={0.85} onPress={() => openEdit(p)}>
              <View style={{ flex: 1, minWidth: 0 }}>
                <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                  <Text style={styles.plnName} numberOfLines={1}>{shown}</Text>
                  {notGrid && <View style={[styles.fcChip, { backgroundColor: '#FFEDD5' }]}><Text style={[styles.fcChipTxt, { color: '#C2410C' }]}>Pas encore à la grille</Text></View>}
                  {p.is_trial && <View style={[styles.fcChip, { backgroundColor: PLAN_TONE.trial.bg }]}><Text style={[styles.fcChipTxt, { color: PLAN_TONE.trial.color }]}>ESSAI</Text></View>}
                  {p.is_featured && <View style={[styles.fcChip, { backgroundColor: '#FEF3C7' }]}><Text style={[styles.fcChipTxt, { color: '#B45309' }]}>Mis en avant</Text></View>}
                  {!p.is_visible && <View style={[styles.fcChip, { backgroundColor: '#F1F5F4' }]}><Text style={[styles.fcChipTxt, { color: '#5F6D66' }]}>Masqué</Text></View>}
                </View>
                {p.name && p.name !== shown ? <Text style={styles.plnSub} numberOfLines={1}>nom en base : {p.name}</Text> : null}
                <Text style={styles.plnSub} numberOfLines={1}>{p.slug} · {p.adoption} org{p.adoption > 1 ? 's' : ''}{p.tagline ? ' · ' + p.tagline : ''}</Text>
                {planLimitsLine(p) ? <Text style={styles.plnSub} numberOfLines={1}>{planLimitsLine(p)}</Text> : null}
              </View>
              <View style={{ alignItems: 'flex-end' }}>
                <Text style={styles.plnPrice}>{p.is_trial ? 'Essai' : (p.is_custom_quote || (p.slug === 'sur-mesure' && !(p.price_eur > 0))) ? 'Sur devis' : (p.price_eur > 0 ? fmtEuro2(p.price_eur) + ' HT' : (p.slug === 'demarrage' ? 'Accès limité' : 'Gratuit'))}</Text>
                <Ionicons name="chevron-forward" size={16} color="#CBD5D1" style={{ marginTop: 3 }} />
              </View>
            </TouchableOpacity>
            );
          })}
        </ScrollView>
      )}
    </View>
  );
}

/* Fondateur — Vue globale des projets (lecture seule) */
// Statuts réels des projets (projects.status) : active, warning (« À suivre »), done, draft.
// « En cours » réunit active et warning (deux lectures fusionnées, cf. fetchFdProjects) ;
// in_progress / completed / planned n'existent pas et donnaient des listes toujours vides.
const FC_PROJ_FILTERS = [
  { key: '', label: 'Tous' },
  { key: 'active', label: 'En cours', statuses: ['active', 'warning'] },
  { key: 'done', label: 'Terminés' },
  { key: 'draft', label: 'Brouillons' },
];
function NativeFounderProjects({ data, loading, filter, onFilter, onRefresh, onBack }) {
  const list = data ? (data.projects || []) : null;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Projets · toutes les orgs" onBack={onBack} />
      <View style={styles.fcFilters}>
        {FC_PROJ_FILTERS.map((f) => (
          <TouchableOpacity accessibilityRole="button" key={f.key} style={[styles.fcFilter, filter === f.key && styles.fcFilterOn]} activeOpacity={0.8} onPress={() => onFilter(f.key)}>
            <Text style={[styles.fcFilterTxt, filter === f.key && styles.fcFilterTxtOn]}>{f.label}</Text>
          </TouchableOpacity>
        ))}
      </View>
      {!list ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : list.length === 0 ? (
        <View style={styles.emptyBox}><Ionicons name="folder-open-outline" size={42} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucun projet</Text></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 24 }} showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          <Text style={styles.fdCountLine}>{data.count} projet{data.count > 1 ? 's' : ''}</Text>
          {list.map((p) => (
            <View key={p.id} style={styles.plnCard}>
              <View style={{ flex: 1, minWidth: 0 }}>
                <Text style={styles.plnName} numberOfLines={1}>{p.name}</Text>
                <Text style={styles.plnSub} numberOfLines={1}>{p.org} · {p.created}{p.budget > 0 ? ' · ' + fmtEuro(p.used) + '/' + fmtEuro(p.budget) : ''}</Text>
                <View style={styles.fdProgTrack}><View style={[styles.fdProgFill, { width: Math.max(3, Math.min(100, p.progress)) + '%' }]} /></View>
              </View>
              <View style={{ alignItems: 'flex-end' }}>
                {!!STATUS_META[p.status] && (
                  <View style={[styles.fcChip, { backgroundColor: STATUS_META[p.status].bg, marginBottom: 4 }]}>
                    <Text style={[styles.fcChipTxt, { color: STATUS_META[p.status].color }]}>{STATUS_META[p.status].label}</Text>
                  </View>
                )}
                <Text style={styles.plnPrice}>{p.progress}%</Text>
              </View>
            </View>
          ))}
        </ScrollView>
      )}
    </View>
  );
}

/* Fondateur — Journal d'activité de la plateforme (lecture seule) */
function NativeFounderActivity({ data, loading, onRefresh, onBack }) {
  const list = data ? (data.activity || []) : null;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Activité de la plateforme" onBack={onBack} />
      {!list ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : list.length === 0 ? (
        <View style={styles.emptyBox}><Ionicons name="pulse-outline" size={42} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucune activité récente</Text></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 24 }} showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          {list.map((a, i) => (
            <View key={i} style={styles.actRow}>
              <View style={[styles.actIc, { backgroundColor: a.color + '22' }]}><Text style={{ fontSize: 15 }}>{a.icon}</Text></View>
              <View style={{ flex: 1, minWidth: 0 }}>
                <Text style={styles.actLbl} numberOfLines={1}><Text style={{ color: a.color, fontWeight: '800' }}>{a.label}</Text>{a.org ? ' · ' + a.org : ''}</Text>
                <Text style={styles.actMeta} numberOfLines={1}>{[a.actor, a.detail, a.when].filter(Boolean).join(' · ')}</Text>
              </View>
            </View>
          ))}
        </ScrollView>
      )}
    </View>
  );
}

/* Fondateur — Paramètres société (company_settings) */
const SETTINGS_SECTIONS = [
  { title: 'Identité légale', fields: [['legal_name', 'Raison sociale', 'default'], ['legal_form', 'Forme juridique', 'default'], ['siren', 'SIREN', 'default'], ['siret', 'SIRET', 'default'], ['ape_code', 'Code APE', 'default']] },
  { title: 'TVA', fields: [['vat_subject', 'Assujetti à la TVA', 'switch'], ['vat_number', 'N° TVA intracom.', 'default'], ['vat_rate', 'Taux TVA (%)', 'decimal']] },
  { title: 'Adresse', fields: [['address_street', 'Rue', 'default'], ['address_zip', 'Code postal', 'default'], ['address_city', 'Ville', 'default']] },
  { title: 'Contacts', fields: [['email_billing', 'Email facturation', 'email'], ['email_support', 'Email support', 'email'], ['phone', 'Téléphone', 'phone'], ['website', 'Site web', 'url']] },
  { title: 'Coordonnées bancaires', fields: [['iban', 'IBAN', 'default'], ['bic', 'BIC', 'default'], ['bank_name', 'Banque', 'default']] },
  { title: 'Représentant légal', fields: [['legal_rep_first_name', 'Prénom', 'default'], ['legal_rep_last_name', 'Nom', 'default'], ['legal_rep_role', 'Fonction', 'default']] },
];
function NativeFounderSettings({ data, loading, busy, onRefresh, onBack, onSave }) {
  const [form, setForm] = useState(null);
  const loaded = useRef(false);
  useEffect(() => {
    if (data && data.settings && !loaded.current) { loaded.current = true; setForm({ ...data.settings }); }
  }, [data]);
  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }));
  if (!data || !form) return <DetailLoading title="Paramètres société" onBack={onBack} onRetry={onRefresh} />;
  const kb = { email: 'email-address', phone: 'phone-pad', url: 'url', decimal: 'decimal-pad', default: 'default' };
  return (
    <KeyboardAvoidingView style={styles.detailWrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={0}>
      <DetailHeader title="Paramètres société" onBack={onBack} />
      <ScrollView style={{ flex: 1 }} contentContainerStyle={{ padding: 18, paddingBottom: 40 }} keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        {SETTINGS_SECTIONS.map((sec) => (
          <View key={sec.title} style={{ marginBottom: 8 }}>
            <Text style={styles.setSec}>{sec.title}</Text>
            {sec.fields.map(([key, label, type]) => (
              type === 'switch' ? (
                <View key={key} style={styles.blogSwitchRow}>
                  <Text style={[styles.blogSwitchTitle, { flex: 1 }]}>{label}</Text>
                  <Switch value={!!form[key]} onValueChange={(v) => setF(key, v)} trackColor={{ true: BRAND, false: '#CBD5D1' }} />
                </View>
              ) : (
                <View key={key}>
                  <Text style={styles.blogLabel}>{label}</Text>
                  <TextInput style={styles.blogInput} value={String(form[key] ?? '')} onChangeText={(v) => setF(key, v)}
                    placeholder={label} placeholderTextColor="#9AA7A1" keyboardType={kb[type] || 'default'}
                    autoCapitalize={(type === 'email' || type === 'url') ? 'none' : 'sentences'} autoCorrect={false} />
                </View>
              )
            ))}
          </View>
        ))}
        <TouchableOpacity accessibilityRole="button" style={[styles.lgBtn, busy && styles.lgBtnOff]} activeOpacity={0.9} disabled={busy}
          onPress={() => { const p = { ...form }; p.vat_subject = form.vat_subject ? 1 : 0; onSave(p); }}>
          {busy ? <ActivityIndicator color="#fff" /> : <><Ionicons name="save" size={17} color="#fff" /><Text style={styles.lgBtnTxt}>Enregistrer</Text></>}
        </TouchableOpacity>
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

/* Fondateur — Annuaire national des associations (natif) : Région → Département → Catégorie */
function NativeFounderDirectory({ data, loading, busy, nav, onBack, onRefresh, onOpenRegion, onOpenDept, onBackRoot, onBackRegion, onSetEmail, onToProspect }) {
  const view = data ? data.view : null;
  const catLabels = (data && data.categories) || {};

  const promptEmail = (a) => {
    Alert.prompt
      ? Alert.prompt('Email légitime', 'Adresse contact@ publiée par l\'association (base « intérêt légitime B2B », avec lien de désinscription).', [
          { text: 'Annuler', style: 'cancel' },
          { text: 'Enregistrer', onPress: (val) => { const e = (val || '').trim(); if (e) onSetEmail(a.id, e); } },
        ], 'plain-text', a.email || '')
      : Alert.alert('Ajouter un email', 'La saisie d\'email n\'est pas disponible sur cet appareil.');
  };

  const crumb = () => {
    if (view === 'list') return (nav.dept_name || 'Département') + (nav.category ? ' · ' + (catLabels[nav.category] || nav.category) : '');
    if (view === 'region') return nav.region || 'Région';
    return 'Annuaire France';
  };

  return (
    <View style={[styles.fcWrap, Platform.OS === 'ios' && { top: -Constants.statusBarHeight }]}>
      <StatusBar barStyle="light-content" />
      <View style={styles.fcHeaderWrap}>
        <LinearGradient colors={['#0369A1', '#075985', '#0C4A6E']} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }}
          style={[styles.fcHeader, Platform.OS === 'ios' && { paddingTop: Constants.statusBarHeight + 10 }]}>
          <View style={styles.fcTopRow}>
            <TouchableOpacity accessibilityRole="button" accessibilityLabel="Retour" style={styles.fcBack} activeOpacity={0.8}
              onPress={view === 'list' ? onBackRegion : view === 'region' ? onBackRoot : onBack}>
              <Ionicons name="chevron-back" size={19} color="#EAF2EE" />
            </TouchableOpacity>
            <Text style={styles.fcTopTitle} numberOfLines={1}>Annuaire France</Text>
            <TouchableOpacity accessibilityRole="button" accessibilityLabel="Actualiser" style={{ width: 40, alignItems: 'flex-end' }} activeOpacity={0.8} onPress={onRefresh}>
              <Ionicons name="refresh" size={18} color="#EAF2EE" />
            </TouchableOpacity>
          </View>
          <Text style={[styles.fcSub, { marginTop: 8 }]} numberOfLines={1}><Ionicons name="location-outline" size={12} color="#5F6D66" /> {crumb()}</Text>
        </LinearGradient>
      </View>

      {!data ? (
        <View style={[styles.homeLoader, { flex: 1, paddingTop: 50 }]}><ActivityIndicator size="large" color="#0369A1" /></View>
      ) : (
        <ScrollView style={styles.fcScroll} contentContainerStyle={{ padding: 16, paddingBottom: 40 }}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor="#0369A1" colors={['#0369A1']} />}>

          {/* Vue racine : régions */}
          {view === 'root' && (
            <>
              <View style={styles.dirBanner}>
                <Text style={styles.dirBannerBig}>{(data.total || 0).toLocaleString('fr-FR')}</Text>
                <Text style={styles.dirBannerLbl}>associations · {data.with_email || 0} avec email</Text>
              </View>
              {(!data.regions || !data.regions.length) ? (
                <View style={styles.dirEmpty}>
                  <Ionicons name="cloud-download-outline" size={34} color="#8A968F" />
                  <Text style={styles.dirEmptyT}>Annuaire vide</Text>
                  <Text style={styles.dirEmptyS}>Lance sur le serveur :{"\n"}php founder-annuaire-france.php</Text>
                </View>
              ) : data.regions.map((r) => (
                <TouchableOpacity accessibilityRole="button" key={r.region} style={styles.dirRow} activeOpacity={0.85} onPress={() => onOpenRegion(r.region)}>
                  <View style={[styles.dirIco, { backgroundColor: '#F0F9FF' }]}><Ionicons name="map" size={18} color="#0369A1" /></View>
                  <Text style={styles.dirRowT}>{r.region}</Text>
                  <View style={styles.dirCount}><Text style={styles.dirCountT}>{r.total.toLocaleString('fr-FR')}</Text></View>
                  <Ionicons name="chevron-forward" size={18} color="#CBD5D1" />
                </TouchableOpacity>
              ))}
            </>
          )}

          {/* Vue région : départements */}
          {view === 'region' && (
            (!data.depts || !data.depts.length) ? (
              <View style={styles.dirEmpty}><Text style={styles.dirEmptyS}>Aucun département indexé pour cette région.</Text></View>
            ) : data.depts.map((d) => (
              <View key={d.code} style={styles.dirDeptCard}>
                <TouchableOpacity accessibilityRole="button" style={styles.dirDeptHead} activeOpacity={0.85} onPress={() => onOpenDept(d.code, d.name, '')}>
                  <View style={[styles.dirIco, { backgroundColor: '#EFF6FF' }]}><Text style={styles.dirDeptCode}>{d.code}</Text></View>
                  <View style={{ flex: 1 }}>
                    <Text style={styles.dirRowT}>{d.name}</Text>
                    <Text style={styles.dirRowS}>{d.total.toLocaleString('fr-FR')} associations</Text>
                  </View>
                  <Ionicons name="chevron-forward" size={18} color="#CBD5D1" />
                </TouchableOpacity>
                <View style={styles.dirChips}>
                  {Object.entries(d.by_cat || {}).map(([c, n]) => (
                    <TouchableOpacity accessibilityRole="button" key={c} style={styles.dirChip} activeOpacity={0.8} onPress={() => onOpenDept(d.code, d.name, c)}>
                      <Text style={styles.dirChipT}>{catLabels[c] || c}</Text>
                      <Text style={styles.dirChipN}>{n}</Text>
                    </TouchableOpacity>
                  ))}
                </View>
              </View>
            ))
          )}

          {/* Vue liste : associations */}
          {view === 'list' && (
            <>
              <Text style={styles.dirListCount}>{(data.total || 0).toLocaleString('fr-FR')} associations</Text>
              {(!data.assos || !data.assos.length) ? (
                <View style={styles.dirEmpty}><Text style={styles.dirEmptyS}>Aucune association ici.</Text></View>
              ) : data.assos.map((a) => (
                <View key={a.id} style={styles.dirAsso}>
                  <Text style={styles.dirAssoName}>{a.org}</Text>
                  <Text style={styles.dirAssoMeta}>{a.cat_label} · {a.city} {a.zip}</Text>
                  {a.email ? (
                    <View style={styles.dirEmailRow}><Ionicons name="mail" size={13} color="#047857" /><Text style={styles.dirEmailTxt}>{a.email}</Text></View>
                  ) : null}
                  <View style={styles.dirAssoActions}>
                    <TouchableOpacity accessibilityRole="button" style={styles.dirActBtn} activeOpacity={0.85} disabled={busy} onPress={() => promptEmail(a)}>
                      <Ionicons name="create-outline" size={15} color="#0369A1" />
                      <Text style={styles.dirActTxt}>{a.email ? 'Modifier email' : 'Ajouter email'}</Text>
                    </TouchableOpacity>
                    {a.email ? (
                      <TouchableOpacity accessibilityRole="button" style={[styles.dirActBtn, styles.dirActBtnP]} activeOpacity={0.85} disabled={busy} onPress={() => onToProspect(a.id)}>
                        <Ionicons name="rocket" size={15} color="#fff" />
                        <Text style={[styles.dirActTxt, { color: '#fff' }]}>Prospecter</Text>
                      </TouchableOpacity>
                    ) : null}
                  </View>
                </View>
              ))}
            </>
          )}

          <View style={styles.dirLegal}>
            <Ionicons name="shield-checkmark-outline" size={15} color="#0369A1" />
            <Text style={styles.dirLegalTxt}>Données publiques (RNA/INSEE), sans email. N'ajoute que des adresses contact@ publiées, avec lien de désinscription (RGPD · intérêt légitime B2B).</Text>
          </View>
        </ScrollView>
      )}
    </View>
  );
}

/* Fondateur — Prospection conforme (natif) : import, séquences, suivi */
const PROSPECT_STATUS = {
  new: { label: 'Nouveau', color: '#5F6D66', bg: '#F1F5F4' },
  queued: { label: 'En file', color: '#B45309', bg: '#FEF3C7' },
  contacted: { label: 'Contacté', color: '#2563EB', bg: '#EFF6FF' },
  engaged: { label: 'Engagé', color: '#7C3AED', bg: '#F5F3FF' },
  replied: { label: 'A répondu', color: '#047857', bg: '#D1FAE5' },
  booked: { label: 'RDV pris', color: '#047857', bg: '#D1FAE5' },
  unsubscribed: { label: 'Désinscrit', color: '#8A968F', bg: '#F1F5F4' },
  bounced: { label: 'Rejeté', color: '#B91C1C', bg: '#FEE2E2' },
};
function NativeFounderProspects({ data, loading, busy, onRefresh, onBack, onImport, onQueue, onStatus, onDelete }) {
  const list = data ? (data.prospects || []) : null;
  const st = (data && data.stats) || {};
  const [text, setText] = useState('');
  const [type, setType] = useState('asso');
  const [showImport, setShowImport] = useState(false);
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Prospection" onBack={onBack} />
      {!list ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 30 }} keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>

          {/* Bandeau conformité / état d'envoi */}
          <View style={[styles.prBanner, { backgroundColor: st.sending_enabled ? '#ECFDF5' : '#FFFBEB', borderColor: st.sending_enabled ? '#A7F3D0' : '#FDE68A' }]}>
            <Ionicons name={st.sending_enabled ? 'checkmark-circle' : 'pause-circle'} size={18} color={st.sending_enabled ? '#047857' : '#B45309'} />
            <Text style={[styles.prBannerTxt, { color: st.sending_enabled ? '#047857' : '#B45309' }]}>
              {st.sending_enabled ? `Envoi actif · ${st.sent_today || 0}/${st.daily_cap} aujourd'hui` : 'Envoi en pause (mode test) — à activer après domaine dédié + warm-up'}
            </Text>
          </View>

          {/* Stats */}
          <View style={styles.miniKpiRow}>
            <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{st.total || 0}</Text><Text style={styles.miniKpiLbl}>Prospects</Text></View>
            <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{(st.events && st.events.sent) || 0}</Text><Text style={styles.miniKpiLbl}>Emails</Text></View>
            <View style={styles.miniKpi}><Text style={[styles.miniKpiVal, { color: '#047857' }]}>{(st.by_status && (st.by_status.replied + st.by_status.booked)) || 0}</Text><Text style={styles.miniKpiLbl}>Réponses</Text></View>
          </View>

          {/* Actions */}
          <View style={{ flexDirection: 'row', gap: 10, marginBottom: 14 }}>
            <TouchableOpacity accessibilityRole="button" style={[styles.projNewBtn, { flex: 1, justifyContent: 'center' }]} activeOpacity={0.85} onPress={() => setShowImport((v) => !v)}>
              <Ionicons name="cloud-upload" size={17} color="#fff" /><Text style={styles.projNewTxt}>Importer</Text>
            </TouchableOpacity>
            <TouchableOpacity accessibilityRole="button" style={[styles.odBtn, { flex: 1, justifyContent: 'center', backgroundColor: '#EFF6FF', borderColor: '#BFDBFE' }]} activeOpacity={0.85}
              onPress={() => Alert.alert('Mettre en file ?', 'Les prospects « Nouveau » entreront dans la séquence de relance. (Aucun email tant que l\'envoi n\'est pas activé.)', [{ text: 'Annuler', style: 'cancel' }, { text: 'Mettre en file', onPress: onQueue }])}>
              <Ionicons name="play-forward" size={16} color="#2563EB" /><Text style={[styles.odBtnTxt, { color: '#2563EB' }]}>Lancer la séquence</Text>
            </TouchableOpacity>
          </View>

          {showImport && (
            <View style={styles.prImport}>
              <Text style={styles.blogLabel}>Cible</Text>
              <View style={{ flexDirection: 'row', gap: 8, marginBottom: 8 }}>
                <TouchableOpacity accessibilityRole="button" style={[styles.planChip, type === 'asso' && styles.planChipOn]} onPress={() => setType('asso')}><Text style={[styles.planChipName, type === 'asso' && { color: '#fff' }]}>Associations</Text></TouchableOpacity>
                <TouchableOpacity accessibilityRole="button" style={[styles.planChip, type === 'tpe' && styles.planChipOn]} onPress={() => setType('tpe')}><Text style={[styles.planChipName, type === 'tpe' && { color: '#fff' }]}>TPE / PME</Text></TouchableOpacity>
              </View>
              <Text style={styles.blogLabel}>Contacts <Text style={{ color: '#9AA7A1', fontWeight: '400' }}>(1 par ligne : email ou email;nom;organisation;ville)</Text></Text>
              <TextInput style={[styles.blogInput, { height: 120, textAlignVertical: 'top' }]} value={text} onChangeText={setText} placeholder={"contact@asso-exemple.fr\nemail;Nom;Organisation;Ville"} placeholderTextColor="#9AA7A1" multiline autoCapitalize="none" autoCorrect={false} />
              <Text style={styles.prHint}>⚖️ N'importez que des contacts que vous avez le droit de démarcher (B2B pertinent). Chaque email inclut un lien de désinscription.</Text>
              <TouchableOpacity accessibilityRole="button" style={[styles.lgBtn, (busy || text.trim().length < 5) && styles.lgBtnOff]} activeOpacity={0.9} disabled={busy || text.trim().length < 5}
                onPress={() => onImport(text.trim(), type, () => { setText(''); setShowImport(false); })}>
                {busy ? <ActivityIndicator color="#fff" /> : <><Ionicons name="add-circle" size={17} color="#fff" /><Text style={styles.lgBtnTxt}>Importer les contacts</Text></>}
              </TouchableOpacity>
            </View>
          )}

          {/* Liste */}
          {list.length === 0 ? (
            <View style={styles.emptyBox}><Ionicons name="people-outline" size={40} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucun prospect — importez vos contacts</Text></View>
          ) : list.map((p) => {
            const s = PROSPECT_STATUS[p.status] || PROSPECT_STATUS.new;
            return (
              <View key={p.id} style={styles.plnCard}>
                <View style={{ flex: 1, minWidth: 0 }}>
                  <Text style={styles.plnName} numberOfLines={1}>{p.org || p.name || p.email}</Text>
                  <Text style={styles.plnSub} numberOfLines={1}>{p.email}{p.city ? ' · ' + p.city : ''} · {p.type === 'tpe' ? 'TPE' : 'Asso'}{p.step > 0 ? ' · étape ' + p.step : ''}</Text>
                </View>
                <View style={{ alignItems: 'flex-end', gap: 6 }}>
                  <View style={[styles.fcChip, { backgroundColor: s.bg }]}><Text style={[styles.fcChipTxt, { color: s.color }]}>{s.label}</Text></View>
                  <View style={{ flexDirection: 'row', gap: 10 }}>
                    <TouchableOpacity accessibilityRole="button" onPress={() => onStatus(p.id, 'booked')}><Ionicons name="calendar" size={17} color="#047857" /></TouchableOpacity>
                    <TouchableOpacity accessibilityRole="button" accessibilityLabel="Supprimer" onPress={() => Alert.alert('Supprimer ?', p.email, [{ text: 'Annuler', style: 'cancel' }, { text: 'Supprimer', style: 'destructive', onPress: () => onDelete(p.id) }])}><Ionicons name="trash-outline" size={17} color="#B91C1C" /></TouchableOpacity>
                  </View>
                </View>
              </View>
            );
          })}
        </ScrollView>
      )}
    </View>
  );
}

/* Fondateur — Paiements & Abonnements (natif) */
const FC_BILL_FILTERS = [{ key: 'all', label: 'Toutes' }, { key: 'unpaid', label: 'Impayés' }, { key: 'paid', label: 'Payées' }];
function NativeFounderBilling({ data, loading, filter, onFilter, onRefresh, onBack, onPay, busyId }) {
  const s = (data && data.summary) || {};
  const list = data ? (data.invoices || []) : null;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Paiements" onBack={onBack} />
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 26 }} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        <View style={styles.miniKpiRow}>
          <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{fmtEuro(s.mrr)}</Text><Text style={styles.miniKpiLbl}>MRR hors essais</Text></View>
          <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{fmtEuro(s.ca_paid)}</Text><Text style={styles.miniKpiLbl}>Encaissé</Text></View>
          <View style={styles.miniKpi}><Text style={[styles.miniKpiVal, { color: (s.unpaid_nb > 0) ? '#B91C1C' : INK }]}>{fmtEuro(s.unpaid_total)}</Text><Text style={styles.miniKpiLbl}>Impayés</Text></View>
        </View>
        <View style={styles.fcFilters2}>
          {FC_BILL_FILTERS.map((f) => (
            <TouchableOpacity accessibilityRole="button" key={f.key} style={[styles.fcFilter, filter === f.key && styles.fcFilterOn]} activeOpacity={0.8} onPress={() => onFilter(f.key)}>
              <Text style={[styles.fcFilterTxt, filter === f.key && styles.fcFilterTxtOn]}>{f.label}</Text>
            </TouchableOpacity>
          ))}
        </View>
        {!list ? (
          <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
        ) : list.length === 0 ? (
          <View style={styles.emptyBox}><Ionicons name="card-outline" size={40} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucune facture</Text></View>
        ) : list.map((inv) => {
          const km = INV_KIND[inv.status_kind] || INV_KIND.wait;
          const busy = busyId === inv.id;
          return (
            <View key={inv.id} style={styles.fcInvCard}>
              <View style={{ flexDirection: 'row', alignItems: 'center' }}>
                <View style={{ flex: 1, paddingRight: 10 }}>
                  <Text style={styles.fcOrgName} numberOfLines={1}>{inv.org}</Text>
                  <Text style={styles.fcOrgSub}>{inv.number} · {inv.date}</Text>
                </View>
                <View style={{ alignItems: 'flex-end' }}>
                  <Text style={styles.fcInvAmount}>{fmtEuro(inv.amount)}</Text>
                  <View style={[styles.fcChip, { backgroundColor: km.bg, marginTop: 4 }]}><Text style={[styles.fcChipTxt, { color: km.color }]}>{inv.status_label}</Text></View>
                </View>
              </View>
              {inv.can_pay && (
                <TouchableOpacity accessibilityRole="button" style={styles.fcPayBtn} activeOpacity={0.85} onPress={() => onPay(inv.id)} disabled={busy}>
                  {busy ? <ActivityIndicator size="small" color="#fff" /> : <><Ionicons name="checkmark-circle" size={16} color="#fff" /><Text style={styles.fcPayTxt}>Marquer payée</Text></>}
                </TouchableOpacity>
              )}
            </View>
          );
        })}
      </ScrollView>
    </View>
  );
}

/* Fondateur — Statistiques plateforme (natif) */
function NativeFounderStats({ data, loading, onBack, onRefresh }) {
  const o = (data && data.orgs) || {}, u = (data && data.users) || {}, r = (data && data.revenue) || {}, ia = (data && data.ia) || {};
  const curve = (data && data.curve) || [];
  const maxN = Math.max(1, ...curve.map((c) => c.n));
  const paying = r.paying ?? o.paying;
  const cards = [
    { icon: 'cash', color: '#059669', bg: '#ECFDF5', v: fmtEuro(r.mrr), l: 'MRR', s: paying !== undefined ? paying + ' ' + plural(paying, 'payante', 'payantes') + ' · hors essais' : 'hors essais' },
    { icon: 'trending-up', color: '#0891B2', bg: '#ECFEFF', v: fmtEuro(r.ca_paid), l: 'CA encaissé', s: fmtEuro(r.ca_paid_30) + ' /30j' },
    { icon: 'business', color: '#7C3AED', bg: '#F5F3FF', v: String(o.total ?? 0), l: 'Associations', s: (o.active ?? 0) + ' act. · ' + (o.trial ?? 0) + ' ' + plural(o.trial ?? 0, 'essai', 'essais') },
    { icon: 'hourglass', color: PLAN_TONE.trial.color, bg: PLAN_TONE.trial.bg, v: String(o.trial ?? 0), l: 'Essais en cours', s: (o.expiring ?? 0) + ' ' + plural(o.expiring ?? 0, 'finit', 'finissent') + ' sous 7 j' },
    { icon: 'alert-circle', color: PLAN_TONE.expired.color, bg: PLAN_TONE.expired.bg, v: String(o.trial_expired ?? 0), l: 'Essais terminés', s: 'sans formule payante' },
    { icon: 'people', color: '#2563EB', bg: '#EFF6FF', v: String(u.total ?? 0), l: 'Utilisateurs', s: '+' + (u.new30 ?? 0) + ' /30j' },
    { icon: 'alert-circle', color: '#DC2626', bg: '#FEF2F2', v: fmtEuro(r.unpaid_total), l: 'Impayés', s: (r.unpaid_nb ?? 0) + ' facture' + ((r.unpaid_nb ?? 0) > 1 ? 's' : '') + (r.unpaid_orgs > 0 ? ' · ' + r.unpaid_orgs + ' asso' + (r.unpaid_orgs > 1 ? 's' : '') : '') },
    { icon: 'sparkles', color: '#D97706', bg: '#FFFBEB', v: String(ia.nb ?? 0), l: 'Générations IA', s: ia.credits != null ? String(Number(ia.credits) || 0) + ' crédits ce mois-ci' : fmtEuro(ia.cost) + ' dépensés' },
  ];
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Statistiques" onBack={onBack} />
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 26 }} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        {!data ? <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View> : (
          <>
            <View style={styles.fcStatGrid}>
              {cards.map((c, i) => (
                <View key={i} style={styles.fcStatCard}>
                  <View style={[styles.fcMiniIc, { backgroundColor: c.bg }]}><Ionicons name={c.icon} size={16} color={c.color} /></View>
                  <Text style={styles.fcStatVal}>{c.v}</Text>
                  <Text style={styles.fcStatLb}>{c.l}</Text>
                  <Text style={styles.fcStatSub} numberOfLines={1}>{c.s}</Text>
                </View>
              ))}
            </View>
            {curve.length > 0 && (
              <>
                <Text style={[styles.fcSec, { marginTop: 22, marginBottom: 12, color: '#5F6D66' }]}>NOUVELLES ASSOCIATIONS · 6 MOIS</Text>
                <View style={styles.fcBars}>
                  {curve.map((c, i) => (
                    <View key={i} style={styles.fcBarCol}>
                      <Text style={styles.fcBarVal}>{c.n}</Text>
                      <View style={styles.fcBarTrack}><View style={[styles.fcBarFill, { height: Math.max(4, Math.round((c.n / maxN) * 80)) }]} /></View>
                      <Text style={styles.fcBarLbl}>{(c.ym || '').slice(5)}</Text>
                    </View>
                  ))}
                </View>
              </>
            )}

            <PeriodStat title="Emails envoyés — plateforme" icon="mail" color="#7C3AED" bg="#F5F3FF" data={data.emails} />
            <PeriodStat title="SMS envoyés — plateforme" icon="chatbox" color="#059669" bg="#ECFDF5" data={data.sms} />
          </>
        )}
      </ScrollView>
    </View>
  );
}

function PeriodStat({ title, icon, color, bg, data }) {
  const d = data || {};
  const cells = [['Semaine', d.week], ['Mois', d.month], ['Trimestre', d.quarter], ['Année', d.year]];
  return (
    <View style={styles.periodCard}>
      <View style={styles.periodHead}>
        <View style={[styles.fcMiniIc, { backgroundColor: bg, marginBottom: 0 }]}><Ionicons name={icon} size={15} color={color} /></View>
        <Text style={styles.periodTitle}>{title}</Text>
      </View>
      <View style={styles.periodRow}>
        {cells.map(([lb, v], i) => (
          <View key={i} style={styles.periodCell}>
            <Text style={styles.periodCellLb}>{lb.toUpperCase()}</Text>
            <Text style={[styles.periodCellVal, { color }]}>{v ?? 0}</Text>
          </View>
        ))}
      </View>
    </View>
  );
}

/* Fondateur — Blog SEO auto (natif) + génération IA & programmation */
const BLOG_CATS = [
  { key: 'associations', label: '🏛️ Associations' },
  { key: 'tpe', label: '🛠️ TPE & indépendants' },
  { key: 'comptabilite', label: '📊 Comptabilité' },
  { key: 'juridique', label: '⚖️ Juridique' },
  { key: 'communication', label: '📣 Communication' },
  { key: 'gestion', label: '📋 Gestion' },
];
const BLOG_ART_FILTERS = [{ key: 'all', label: 'Tous' }, { key: 'published', label: 'Publiés' }, { key: 'draft', label: 'Brouillons' }];
const BLOG_QTY = [1, 5, 10, 15, 20];
function NativeFounderBlog({ data, loading, filter, onFilter, onBack, onRefresh, onWeb, onGenerate, onBulk, onProgram, onDeleteTopic, genBusy, genMsg, topicBusy, onClearMsg }) {
  const s = (data && data.stats) || {};
  const list = data ? (data.articles || []) : null;
  const queue = (data && data.queue) || [];
  const [open, setOpen] = useState(false);
  const [qty, setQty] = useState(1);
  const [subject, setSubject] = useState('');
  const [cat, setCat] = useState('associations');
  const [keywords, setKeywords] = useState('');
  const [publishNow, setPublishNow] = useState(false);
  const bulk = qty > 1;
  const canSubmit = subject.trim().length > (bulk ? 2 : 4);
  const close = () => { if (genBusy || topicBusy) return; setOpen(false); setQty(1); setSubject(''); setKeywords(''); setPublishNow(false); if (onClearMsg) onClearMsg(); };

  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Blog SEO" onBack={onBack} />
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 26 }} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        <View style={styles.miniKpiRow}>
          <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.total ?? 0}</Text><Text style={styles.miniKpiLbl}>Articles</Text></View>
          <View style={styles.miniKpi}><Text style={[styles.miniKpiVal, { color: '#047857' }]}>{s.published ?? 0}</Text><Text style={styles.miniKpiLbl}>Publiés</Text></View>
          <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.queue ?? 0}</Text><Text style={styles.miniKpiLbl}>Programmés</Text></View>
        </View>

        <TouchableOpacity accessibilityRole="button" style={styles.blogGenBtn} activeOpacity={0.9} onPress={() => setOpen(true)}>
          <Ionicons name="sparkles" size={18} color="#fff" />
          <Text style={styles.blogGenTxt}>Générer un article IA</Text>
        </TouchableOpacity>

        {queue.length > 0 && (
          <>
            <Text style={[styles.fcSec, { marginTop: 22, marginBottom: 10, color: '#5F6D66' }]}>PROGRAMMÉS · FILE D'ATTENTE</Text>
            {queue.map((t) => (
              <View key={t.id} style={styles.blogQueueRow}>
                <View style={styles.blogQueueIc}><Ionicons name="time" size={15} color="#B45309" /></View>
                <View style={{ flex: 1, minWidth: 0 }}>
                  <Text style={styles.fcOrgName} numberOfLines={2}>{t.title}</Text>
                  <Text style={styles.fcOrgSub}>{[t.category, 'priorité ' + t.priority].filter(Boolean).join(' · ')}</Text>
                </View>
                <TouchableOpacity accessibilityRole="button" accessibilityLabel="Supprimer" hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }} onPress={() => onDeleteTopic(t.id)}>
                  <Ionicons name="trash-outline" size={18} color="#DC2626" />
                </TouchableOpacity>
              </View>
            ))}
          </>
        )}

        <Text style={[styles.fcSec, { marginTop: 22, marginBottom: 10, color: '#5F6D66' }]}>ARTICLES</Text>
        <View style={styles.fcFilters2}>
          {BLOG_ART_FILTERS.map((f) => (
            <TouchableOpacity accessibilityRole="button" key={f.key} style={[styles.fcFilter, filter === f.key && styles.fcFilterOn]} activeOpacity={0.8} onPress={() => onFilter(f.key)}>
              <Text style={[styles.fcFilterTxt, filter === f.key && styles.fcFilterTxtOn]}>{f.label}</Text>
            </TouchableOpacity>
          ))}
        </View>
        {!list ? (
          <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
        ) : list.length === 0 ? (
          <View style={styles.emptyBox}><Ionicons name="newspaper-outline" size={40} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucun article</Text></View>
        ) : list.map((a) => (
          <TouchableOpacity accessibilityRole="button" key={a.id} style={[styles.fcArtCard, { marginTop: 10 }]} activeOpacity={a.url ? 0.85 : 1} onPress={() => a.url && onWeb(a.url)}>
            <View style={[styles.fcArtIc, { backgroundColor: a.published ? '#ECFDF5' : '#F1F5F4' }]}>
              <Ionicons name={a.published ? 'newspaper' : 'document-text-outline'} size={18} color={a.published ? '#059669' : '#8A968F'} />
            </View>
            <View style={{ flex: 1, minWidth: 0 }}>
              <Text style={styles.fcOrgName} numberOfLines={2}>{a.title}</Text>
              <Text style={styles.fcOrgSub} numberOfLines={1}>{[a.category, a.reading ? a.reading + ' min' : ''].filter(Boolean).join(' · ')}</Text>
              <Text style={styles.blogArtDate}><Ionicons name={a.published ? 'calendar-outline' : 'create-outline'} size={11} color="#8A968F" /> {a.published ? ('Publié le ' + (a.pub_date || a.date)) : ('Créé le ' + a.date)}</Text>
            </View>
            <View style={[styles.fcChip, { backgroundColor: a.published ? '#D1FAE5' : '#FEF3C7' }]}>
              <Text style={[styles.fcChipTxt, { color: a.published ? '#047857' : '#B45309' }]}>{a.published ? 'Publié' : 'Brouillon'}</Text>
            </View>
          </TouchableOpacity>
        ))}
      </ScrollView>

      <Modal visible={open} transparent animationType="slide" onRequestClose={close}>
        <View style={styles.blogModalWrap}>
          <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
            <View style={[styles.blogModal, sheetInset(14)]}>
              <View style={styles.blogModalHandle} />
              <View style={styles.blogModalHead}>
                <Text style={styles.blogModalTitle}><Ionicons name="sparkles-outline" size={17} color={INK} /> Génération IA</Text>
                <TouchableOpacity accessibilityRole="button" accessibilityLabel="Fermer" onPress={close} hitSlop={{ top: 10, bottom: 10, left: 10, right: 10 }}><Ionicons name="close" size={22} color="#8A968F" /></TouchableOpacity>
              </View>

              {genBusy ? (
                <View style={styles.blogBusy}>
                  <ActivityIndicator size="large" color={BRAND} />
                  <Text style={styles.blogBusyTxt}>{bulk ? 'Recherche de ' + qty + ' sujets par l\'IA…' : 'Rédaction de l\'article par l\'IA…'}</Text>
                  <Text style={styles.blogBusySub}>{bulk ? 'Les articles seront ensuite rédigés automatiquement.' : 'Cela peut prendre jusqu\'à 2 minutes, ne ferme pas l\'app.'}</Text>
                </View>
              ) : genMsg && genMsg.ok ? (
                <View style={styles.blogBusy}>
                  <View style={styles.blogOkIc}><Ionicons name="checkmark" size={30} color="#fff" /></View>
                  {genMsg.bulk ? (
                    <>
                      <Text style={styles.blogBusyTxt}>{genMsg.added} article{genMsg.added > 1 ? 's' : ''} programmé{genMsg.added > 1 ? 's' : ''} !</Text>
                      <Text style={styles.blogBusySub}>Ils seront rédigés automatiquement par l'IA et apparaîtront en brouillon dans la liste.</Text>
                    </>
                  ) : (
                    <>
                      <Text style={styles.blogBusyTxt}>Article {genMsg.published ? 'publié' : 'créé (brouillon)'} !</Text>
                      <Text style={styles.blogBusySub} numberOfLines={2}>{genMsg.title}</Text>
                    </>
                  )}
                  <View style={{ flexDirection: 'row', gap: 10, marginTop: 16 }}>
                    {genMsg.url ? <TouchableOpacity accessibilityRole="button" style={styles.blogSecBtn} onPress={() => onWeb(genMsg.url)}><Text style={styles.blogSecTxt}>Voir</Text></TouchableOpacity> : null}
                    <TouchableOpacity accessibilityRole="button" style={styles.blogPrimBtn} onPress={close}><Text style={styles.blogPrimTxt}>Terminé</Text></TouchableOpacity>
                  </View>
                </View>
              ) : (
                <ScrollView keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}>
                  {genMsg && !genMsg.ok ? (
                    <View style={styles.lgError}><Ionicons name="alert-circle" size={16} color="#DC2626" /><Text style={styles.lgErrorTxt}>{genMsg.error}</Text></View>
                  ) : null}
                  <Text style={styles.blogLabel}>Nombre d'articles</Text>
                  <View style={styles.blogCats}>
                    {BLOG_QTY.map((q) => (
                      <TouchableOpacity accessibilityRole="button" key={q} style={[styles.blogQty, qty === q && styles.blogQtyOn]} activeOpacity={0.8} onPress={() => setQty(q)}>
                        <Text style={[styles.blogQtyTxt, qty === q && styles.blogQtyTxtOn]}>{q}</Text>
                      </TouchableOpacity>
                    ))}
                  </View>
                  <Text style={styles.blogLabel}>{bulk ? 'Thème (l\'IA trouvera les sujets)' : 'Sujet de l\'article'}</Text>
                  <TextInput style={styles.blogInput} value={subject} onChangeText={setSubject} placeholder={bulk ? 'Ex : financement et subventions des associations' : 'Ex : Comment déclarer une association loi 1901 en 2026'} placeholderTextColor="#9AA7A1" multiline />
                  <Text style={styles.blogLabel}>Catégorie{bulk ? ' (optionnel)' : ''}</Text>
                  <View style={styles.blogCats}>
                    {BLOG_CATS.map((c) => (
                      <TouchableOpacity accessibilityRole="button" key={c.key} style={[styles.blogCat, cat === c.key && styles.blogCatOn]} activeOpacity={0.8} onPress={() => setCat(c.key)}>
                        <Text style={[styles.blogCatTxt, cat === c.key && styles.blogCatTxtOn]}>{c.label}</Text>
                      </TouchableOpacity>
                    ))}
                  </View>
                  {!bulk && (
                    <>
                      <Text style={styles.blogLabel}>Mots-clés SEO <Text style={{ color: '#8A968F', fontWeight: '400' }}>(optionnel)</Text></Text>
                      <TextInput style={styles.blogInput} value={keywords} onChangeText={setKeywords} placeholder="séparés par des virgules" placeholderTextColor="#9AA7A1" autoCapitalize="none" />
                      <View style={styles.blogSwitchRow}>
                        <View style={{ flex: 1 }}>
                          <Text style={styles.blogSwitchTitle}>Publier tout de suite</Text>
                          <Text style={styles.blogSwitchSub}>Sinon, l'article est créé en brouillon</Text>
                        </View>
                        <Switch value={publishNow} onValueChange={setPublishNow} trackColor={{ true: BRAND, false: '#CBD5D1' }} />
                      </View>
                    </>
                  )}

                  {bulk ? (
                    <>
                      <TouchableOpacity accessibilityRole="button" style={[styles.blogGenBtn, { marginTop: 18 }, !canSubmit && { opacity: 0.5 }]} activeOpacity={0.9}
                        disabled={!canSubmit} onPress={() => onBulk({ theme: subject.trim(), count: qty, category: cat })}>
                        <Ionicons name="sparkles" size={18} color="#fff" />
                        <Text style={styles.blogGenTxt}>Créer {qty} articles</Text>
                      </TouchableOpacity>
                      <Text style={styles.blogHint}>L'IA propose {qty} sujets sur ce thème et les met en file : le site rédige ensuite chaque article automatiquement (ils apparaissent en brouillon).</Text>
                    </>
                  ) : (
                    <>
                      <TouchableOpacity accessibilityRole="button" style={[styles.blogGenBtn, { marginTop: 18 }, !canSubmit && { opacity: 0.5 }]} activeOpacity={0.9}
                        disabled={!canSubmit} onPress={() => onGenerate({ topic_title: subject.trim(), category: cat, keywords: keywords.trim(), is_published: publishNow ? 1 : 0 })}>
                        <Ionicons name="sparkles" size={18} color="#fff" />
                        <Text style={styles.blogGenTxt}>Générer maintenant</Text>
                      </TouchableOpacity>
                      <TouchableOpacity accessibilityRole="button" style={[styles.blogProgBtn, !canSubmit && { opacity: 0.5 }]} activeOpacity={0.9}
                        disabled={!canSubmit || topicBusy} onPress={() => { onProgram({ topic_title: subject.trim(), category: cat, keywords: keywords.trim(), priority: 5 }); close(); }}>
                        {topicBusy ? <ActivityIndicator color={BRAND} /> : <><Ionicons name="time" size={17} color={BRAND} /><Text style={styles.blogProgTxt}>Programmer (généré auto plus tard)</Text></>}
                      </TouchableOpacity>
                      <Text style={styles.blogHint}>« Programmer » ajoute le sujet à la file : le site le rédige automatiquement ensuite.</Text>
                    </>
                  )}
                </ScrollView>
              )}
            </View>
          </KeyboardAvoidingView>
        </View>
      </Modal>
    </View>
  );
}

/* Fondateur — Support plateforme (natif) */
const FC_SUP_FILTERS = [{ key: 'open', label: 'Ouverts' }, { key: 'all', label: 'Tous' }];
function NativeFounderSupport({ data, loading, filter, onFilter, onBack, onRefresh, onOpen }) {
  const s = (data && data.summary) || {};
  const list = data ? (data.tickets || []) : null;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Support" onBack={onBack} />
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 26 }} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        <View style={styles.miniKpiRow}>
          <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.open ?? 0}</Text><Text style={styles.miniKpiLbl}>Ouverts</Text></View>
          <View style={styles.miniKpi}><Text style={[styles.miniKpiVal, { color: (s.unread > 0) ? '#DC2626' : INK }]}>{s.unread ?? 0}</Text><Text style={styles.miniKpiLbl}>Non lus</Text></View>
        </View>
        <View style={styles.fcFilters2}>
          {FC_SUP_FILTERS.map((f) => (
            <TouchableOpacity accessibilityRole="button" key={f.key} style={[styles.fcFilter, filter === f.key && styles.fcFilterOn]} activeOpacity={0.8} onPress={() => onFilter(f.key)}>
              <Text style={[styles.fcFilterTxt, filter === f.key && styles.fcFilterTxtOn]}>{f.label}</Text>
            </TouchableOpacity>
          ))}
        </View>
        {!list ? (
          <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
        ) : list.length === 0 ? (
          <View style={styles.emptyBox}><Ionicons name="chatbubbles-outline" size={40} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucun ticket</Text></View>
        ) : list.map((t) => {
          const km = INV_KIND[t.status_kind] || INV_KIND.wait;
          return (
            <TouchableOpacity accessibilityRole="button" key={t.id} style={styles.fcTicketCard} activeOpacity={0.85} onPress={() => onOpen && onOpen(t)}>
              <View style={{ flex: 1, minWidth: 0, paddingRight: 10 }}>
                <Text style={styles.fcOrgName} numberOfLines={1}>{t.title}</Text>
                <Text style={styles.fcOrgSub} numberOfLines={1}>{t.org} · {t.date}</Text>
              </View>
              {t.unread > 0 && <View style={styles.fcUnread}><Text style={styles.fcUnreadTxt}>{t.unread}</Text></View>}
              {/* Support prioritaire (formule Équipe, api/app-founder-support.php) : en tête de file */}
              {t.priority_support === true && <View style={[styles.fcChip, { backgroundColor: '#FEF3C7', marginRight: 6 }]}><Text style={[styles.fcChipTxt, { color: '#B45309' }]}>Prioritaire</Text></View>}
              <View style={[styles.fcChip, { backgroundColor: km.bg }]}><Text style={[styles.fcChipTxt, { color: km.color }]}>{t.status_label}</Text></View>
            </TouchableOpacity>
          );
        })}
      </ScrollView>
    </View>
  );
}

/* Fondateur — Fil d'un ticket support + réponse native */
// onOpenOrg : « Voir l’association » du ticket (ticket.org_id, serveur récent) → sa fiche native
function NativeFounderSupportThread({ data, loading, onBack, onRefresh, onReply, replyBusy, onOpenOrg }) {
  const t = data ? data.ticket : null;
  const msgs = (data && data.messages) || [];
  const [body, setBody] = useState('');
  const send = () => { if (body.trim().length < 2 || replyBusy) return; onReply(t.id, body.trim()); setBody(''); };
  return (
    <KeyboardAvoidingView style={styles.detailWrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={0}>
      <DetailHeader title="Ticket support" onBack={onBack} />
      {!data || !t ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : (
        <>
          <ScrollView style={{ flex: 1 }} contentContainerStyle={{ padding: 16, paddingBottom: 16 }} showsVerticalScrollIndicator={false}
            keyboardShouldPersistTaps="handled"
            refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
            <View style={styles.supHead}>
              <Text style={styles.supTitle}>{t.title}</Text>
              <Text style={styles.supMeta}>{t.org} · {t.category} · {t.date}</Text>
              {t.org_id && onOpenOrg ? (
                <TouchableOpacity accessibilityRole="button" style={[styles.dWebBtn, { marginTop: 12 }]} activeOpacity={0.85} onPress={() => onOpenOrg(t.org_id)}>
                  <Ionicons name="business-outline" size={17} color={INK_2} />
                  <Text style={styles.dWebBtnTxt}>Voir l’association</Text>
                </TouchableOpacity>
              ) : null}
            </View>
            {msgs.map((m) => (
              <View key={m.id} style={[styles.supMsgRow, m.side === 'support' ? styles.supMsgRight : styles.supMsgLeft]}>
                <View style={[styles.supBubble, m.note ? styles.supNote : (m.side === 'support' ? styles.supBubbleMe : styles.supBubbleOrg)]}>
                  {m.note ? <Text style={styles.supNoteLbl}>Note interne</Text> : null}
                  <Text style={[styles.supBody, m.side === 'support' && !m.note ? { color: '#fff' } : null]}>{m.body}</Text>
                  <Text style={[styles.supAt, m.side === 'support' && !m.note ? { color: 'rgba(255,255,255,0.7)' } : null]}>{m.at}</Text>
                </View>
              </View>
            ))}
          </ScrollView>
          {t.closed ? (
            <View style={styles.supClosed}><Text style={styles.supClosedTxt}>Ticket fermé</Text></View>
          ) : (
            <View style={styles.supInputBar}>
              <TextInput style={styles.supInput} value={body} onChangeText={setBody} placeholder="Répondre à l'association…" placeholderTextColor="#9AA7A1" multiline />
              <TouchableOpacity accessibilityRole="button" accessibilityLabel="Envoyer" style={[styles.supSend, (body.trim().length < 2 || replyBusy) && { opacity: 0.5 }]} onPress={send} disabled={body.trim().length < 2 || replyBusy}>
                {replyBusy ? <ActivityIndicator size="small" color="#fff" /> : <Ionicons name="send" size={18} color="#fff" />}
              </TouchableOpacity>
            </View>
          )}
        </>
      )}
    </KeyboardAvoidingView>
  );
}

/* Fondateur — Créer une association / TPE (natif) — parité complète avec le web */
const PAY_MODES = [
  { key: 'free_grant', label: 'Subvention gratuite', sub: 'Accès offert, aucun paiement' },
  { key: 'manual', label: 'Paiement manuel', sub: 'Encaissé hors plateforme' },
  { key: 'wire_transfer', label: 'Virement bancaire', sub: 'En attente du virement' },
  { key: 'stripe', label: 'Stripe (le client paie)', sub: 'Activation après paiement' },
];
const PERIODS = [
  { d: 14, label: '14 j' }, { d: 30, label: '30 j' }, { d: 40, label: '40 j' },
  { d: 90, label: '3 mois' }, { d: 180, label: '6 mois' }, { d: 365, label: '1 an' }, { d: 3650, label: 'Illimité' },
];
const TRIAL_DAYS = 14;   // AK_TRIAL_DAYS côté serveur (repli si le serveur ne l'envoie pas)
function NativeFounderCreateOrg({ plans, busy, result, error, onSubmit, onBack, onCopy, onDone }) {
  const [name, setName] = useState('');
  const [first, setFirst] = useState('');
  const [last, setLast] = useState('');
  const [email, setEmail] = useState('');
  const [planId, setPlanId] = useState(0);
  const [pass, setPass] = useState('');
  const [payMode, setPayMode] = useState('free_grant');
  const [periodDays, setPeriodDays] = useState(30);
  const [sendMail, setSendMail] = useState(true);
  const list = plans || [];
  const chosen = list.find((p) => p.id === planId) || null;
  const isTrialPlan = !!(chosen && chosen.is_trial);
  const pickPlan = (p) => {
    setPlanId(p.id);
    // Essai : durée par défaut = essai standard (14 j) ; autre plan : 30 j
    if (p.is_trial && periodDays === 30) setPeriodDays(TRIAL_DAYS);
    if (!p.is_trial && periodDays === TRIAL_DAYS) setPeriodDays(30);
  };
  const canSubmit = name.trim().length > 1 && first.trim().length > 0 && /\S+@\S+\.\S+/.test(email) && planId > 0 && !busy;

  if (result && result.ok) {
    return (
      <View style={styles.detailWrap}>
        <DetailHeader title="Organisation créée" onBack={onDone} />
        <ScrollView contentContainerStyle={{ padding: 18 }}>
          <View style={styles.blogBusy}>
            <View style={styles.blogOkIc}><Ionicons name="checkmark" size={30} color="#fff" /></View>
            <Text style={styles.blogBusyTxt}>{result.org_name} est créée !</Text>
            <Text style={styles.blogBusySub}>{result.email_sent ? 'Email de bienvenue envoyé.' : 'Transmets ces identifiants au responsable :'}</Text>
          </View>
          {/* Création par un Super Admin : l'association attend la validation du Fondateur (comme le web) */}
          {result.pending_validation === true || result.validation_status === 'pending_founder' ? (
            <View style={styles.pendingCard} accessible accessibilityRole="text"
              accessibilityLabel="En attente de validation par le Fondateur. Une notification lui a été envoyée.">
              <Ionicons name="hourglass-outline" size={18} color="#B45309" />
              <View style={{ flex: 1, minWidth: 0 }}>
                <Text style={styles.pendingTitle}>En attente de validation par le Fondateur</Text>
                <Text style={styles.pendingSub}>Une notification lui a été envoyée. L’association apparaît « À valider » jusqu’à sa validation.</Text>
              </View>
            </View>
          ) : null}
          <View style={styles.credCard}>
            <Text style={styles.credLbl}>Email</Text><Text style={styles.credVal} selectable>{result.email}</Text>
            <View style={styles.credDivider} />
            <Text style={styles.credLbl}>Mot de passe</Text><Text style={styles.credVal} selectable>{result.password}</Text>
          </View>
          <TouchableOpacity accessibilityRole="button" style={styles.lgBtn} activeOpacity={0.9} onPress={() => onCopy(result.email + ' / ' + result.password)}>
            <Ionicons name="copy" size={17} color="#fff" /><Text style={styles.lgBtnTxt}>Copier les identifiants</Text>
          </TouchableOpacity>
          <TouchableOpacity accessibilityRole="button" style={{ alignSelf: 'center', paddingVertical: 14 }} onPress={onDone}><Text style={styles.lgForgot}>Terminé</Text></TouchableOpacity>
        </ScrollView>
      </View>
    );
  }

  return (
    <KeyboardAvoidingView style={styles.detailWrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <DetailHeader title="Nouvelle organisation" onBack={onBack} />
      <ScrollView contentContainerStyle={{ padding: 18, paddingBottom: 40 }} keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}>
        {error ? <View style={styles.lgError}><Ionicons name="alert-circle" size={16} color="#DC2626" /><Text style={styles.lgErrorTxt}>{error}</Text></View> : null}
        <Text style={styles.blogLabel}>Nom de l'association / TPE</Text>
        <TextInput style={styles.blogInput} value={name} onChangeText={setName} placeholder="Ex : Les Amis du Parc" placeholderTextColor="#9AA7A1" />
        <View style={{ flexDirection: 'row', gap: 10 }}>
          <View style={{ flex: 1 }}><Text style={styles.blogLabel}>Prénom</Text><TextInput style={styles.blogInput} value={first} onChangeText={setFirst} placeholder="Prénom" placeholderTextColor="#9AA7A1" /></View>
          <View style={{ flex: 1 }}><Text style={styles.blogLabel}>Nom</Text><TextInput style={styles.blogInput} value={last} onChangeText={setLast} placeholder="Nom" placeholderTextColor="#9AA7A1" /></View>
        </View>
        <Text style={styles.blogLabel}>Email du responsable</Text>
        <TextInput style={styles.blogInput} value={email} onChangeText={setEmail} placeholder="responsable@asso.fr" placeholderTextColor="#9AA7A1" keyboardType="email-address" autoCapitalize="none" autoCorrect={false} />
        <Text style={styles.blogLabel}>Mot de passe <Text style={{ color: '#9AA7A1', fontWeight: '400' }}>(optionnel)</Text></Text>
        <TextInput style={styles.blogInput} value={pass} onChangeText={setPass} placeholder="Laisser vide = généré automatiquement" placeholderTextColor="#9AA7A1" autoCapitalize="none" autoCorrect={false} />

        <Text style={styles.blogLabel}>Formule</Text>
        <View style={styles.blogCats}>
          {list.map((p) => (
            <TouchableOpacity accessibilityRole="button" key={p.id} style={[styles.planChip, planId === p.id && styles.planChipOn]} activeOpacity={0.85} onPress={() => pickPlan(p)}>
              <Text style={[styles.planChipName, planId === p.id && { color: '#fff' }]}>{p.label || p.name}</Text>
              <Text style={[styles.planChipPrice, planId === p.id && { color: 'rgba(255,255,255,0.85)' }]}>{p.price_text || (p.is_trial ? 'Essai' : (p.price > 0 ? fmtEuro2(p.price) + '/mois' : 'Gratuit'))}</Text>
            </TouchableOpacity>
          ))}
        </View>

        <Text style={styles.blogLabel}>Mode de paiement</Text>
        <View style={{ gap: 8 }}>
          {PAY_MODES.map((m) => (
            <TouchableOpacity accessibilityRole="button" key={m.key} style={[styles.payRow, payMode === m.key && styles.payRowOn]} activeOpacity={0.85} onPress={() => setPayMode(m.key)}>
              <Ionicons name={payMode === m.key ? 'radio-button-on' : 'radio-button-off'} size={20} color={payMode === m.key ? BRAND : '#B8C4C0'} />
              <View style={{ flex: 1 }}>
                <Text style={[styles.payLbl, payMode === m.key && { color: BRAND }]}>{m.label}</Text>
                <Text style={styles.paySub}>{m.sub}</Text>
              </View>
            </TouchableOpacity>
          ))}
        </View>

        <Text style={styles.blogLabel}>{isTrialPlan ? 'Durée de l’essai' : 'Durée d\'activation'}</Text>
        <View style={styles.blogCats}>
          {PERIODS.map((pr) => (
            <TouchableOpacity accessibilityRole="button" key={pr.d} style={[styles.planChip, periodDays === pr.d && styles.planChipOn]} activeOpacity={0.85} onPress={() => setPeriodDays(pr.d)}>
              <Text style={[styles.planChipName, periodDays === pr.d && { color: '#fff' }]}>{pr.label}</Text>
            </TouchableOpacity>
          ))}
        </View>

        {/* Option « domaine personnalisé » retirée : la fonction n'existe pas encore (fondateur-domains.php) */}
        <View style={styles.blogSwitchRow}>
          <View style={{ flex: 1 }}><Text style={styles.blogSwitchTitle}>Envoyer l'email de bienvenue</Text><Text style={styles.blogSwitchSub}>Avec les identifiants de connexion</Text></View>
          <Switch value={sendMail} onValueChange={setSendMail} trackColor={{ true: BRAND, false: '#CBD5D1' }} />
        </View>
        <TouchableOpacity accessibilityRole="button" style={[styles.lgBtn, !canSubmit && styles.lgBtnOff]} activeOpacity={0.9} disabled={!canSubmit}
          onPress={() => onSubmit({ org_name: name.trim(), first_name: first.trim(), last_name: last.trim(), billing_email: email.trim(), plan_id: planId, custom_password: pass.trim(), payment_mode: payMode, period_days: periodDays, send_welcome_email: sendMail ? 1 : 0 })}>
          {busy ? <ActivityIndicator color="#fff" /> : <><Ionicons name="add-circle" size={18} color="#fff" /><Text style={styles.lgBtnTxt}>Créer l'organisation</Text></>}
        </TouchableOpacity>
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

/* Fondateur — Demandes de contact (prospects) : liste + réponse par email, natif */
function NativeFounderContacts({ data, loading, onBack, onRefresh, onOpen }) {
  const list = data ? (data.contacts || []) : null;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Demandes de contact" onBack={onBack} />
      {!list ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : list.length === 0 ? (
        <View style={styles.emptyBox}><Ionicons name="mail-outline" size={42} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucune demande</Text></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 24 }} showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          {list.map((c) => (
            <TouchableOpacity accessibilityRole="button" key={c.id} style={styles.ctcCard} activeOpacity={0.85} onPress={() => onOpen(c)}>
              <View style={styles.ctcTop}>
                <View style={[styles.ctcAv, { backgroundColor: c.is_new ? '#EFF6FF' : '#F1F5F4' }]}><Ionicons name="person" size={17} color={c.is_new ? '#2563EB' : '#8A968F'} /></View>
                <View style={{ flex: 1, minWidth: 0 }}>
                  <Text style={styles.fcOrgName} numberOfLines={1}>{c.name}{c.is_new ? '  🔵' : ''}</Text>
                  <Text style={styles.fcOrgSub} numberOfLines={1}>{[c.org, c.date].filter(Boolean).join(' · ')}</Text>
                </View>
                {c.replied ? <View style={[styles.fcChip, { backgroundColor: '#D1FAE5' }]}><Text style={[styles.fcChipTxt, { color: '#047857' }]}>Répondu</Text></View> : null}
              </View>
              {c.subject ? <Text style={styles.ctcSubject} numberOfLines={1}>{c.subject}</Text> : null}
              <Text style={styles.ctcMsg} numberOfLines={2}>{c.message}</Text>
            </TouchableOpacity>
          ))}
        </ScrollView>
      )}
    </View>
  );
}

/* Fondateur — Fil d'échange avec un prospect (double-sens) : messages + réponse email */
function NativeFounderContactThread({ data, loading, onBack, onRefresh, onReply, replyBusy }) {
  const c = data ? data.contact : null;
  const msgs = (data && data.messages) || [];
  const [body, setBody] = useState('');
  const send = () => { if (body.trim().length < 2 || replyBusy) return; onReply(c.id, body.trim()); setBody(''); };
  return (
    <KeyboardAvoidingView style={styles.detailWrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={0}>
      <DetailHeader title="Prospect" onBack={onBack} />
      {!data || !c ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : (
        <>
          <ScrollView style={{ flex: 1 }} contentContainerStyle={{ padding: 16, paddingBottom: 16 }} showsVerticalScrollIndicator={false}
            keyboardShouldPersistTaps="handled"
            refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
            <View style={styles.supHead}>
              <Text style={styles.supTitle}>{c.name}</Text>
              <Text style={styles.supMeta}>{c.email}{c.org ? ' · ' + c.org : ''}{c.subject ? ' · ' + c.subject : ''}</Text>
            </View>
            {msgs.map((m, i) => (
              <View key={i} style={[styles.supMsgRow, m.side === 'out' ? styles.supMsgRight : styles.supMsgLeft]}>
                <View style={[styles.supBubble, m.side === 'out' ? styles.supBubbleMe : styles.supBubbleOrg]}>
                  <Text style={[styles.supBody, m.side === 'out' ? { color: '#fff' } : null]}>{m.body}</Text>
                  <Text style={[styles.supAt, m.side === 'out' ? { color: 'rgba(255,255,255,0.7)' } : null]}>{m.at}</Text>
                </View>
              </View>
            ))}
          </ScrollView>
          <View style={styles.supInputBar}>
            <TextInput style={styles.supInput} value={body} onChangeText={setBody} placeholder="Répondre par email…" placeholderTextColor="#9AA7A1" multiline />
            <TouchableOpacity accessibilityRole="button" accessibilityLabel="Envoyer" style={[styles.supSend, (body.trim().length < 2 || replyBusy) && { opacity: 0.5 }]} onPress={send} disabled={body.trim().length < 2 || replyBusy}>
              {replyBusy ? <ActivityIndicator size="small" color="#fff" /> : <Ionicons name="send" size={18} color="#fff" />}
            </TouchableOpacity>
          </View>
        </>
      )}
    </KeyboardAvoidingView>
  );
}

/* ================================================================== */
/*  DEVIS / STATS / NOTIFS / COTISATIONS / SUBVENTIONS (natifs)        */
/* ================================================================== */
function NativeQuotes({ data, loading, onRefresh, onOpen, onNew, onBack }) {
  if (data && data.allowed === false) return <GatedScreen title="Devis" message={data.message} onBack={onBack} />;
  const list = data ? (data.quotes || []) : null;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Devis" onBack={onBack} />
      {!list ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 24 }} showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          <TouchableOpacity accessibilityRole="button" style={[styles.projNewBtn, { alignSelf: 'flex-start', marginBottom: 14 }, !onNew && { display: 'none' }]} onPress={onNew} activeOpacity={0.85}>
            <Ionicons name="add" size={18} color="#fff" /><Text style={styles.projNewTxt}>Nouveau devis</Text>
          </TouchableOpacity>
          {list.length === 0 ? (
            <View style={styles.emptyBox}><Ionicons name="document-text-outline" size={40} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucun devis</Text></View>
          ) : list.map((q) => {
            const km = INV_KIND[q.status_kind] || INV_KIND.wait;
            return (
              <TouchableOpacity accessibilityRole="button" key={q.id} style={styles.invCard} activeOpacity={0.85} onPress={() => onOpen(q.id)}>
                <View style={{ flex: 1, paddingRight: 10 }}>
                  <Text style={styles.invNum} numberOfLines={1}>{q.number}</Text>
                  <Text style={styles.invClient} numberOfLines={1}>{q.client || '—'}{q.date ? '  ·  ' + q.date : ''}</Text>
                </View>
                <View style={{ alignItems: 'flex-end' }}>
                  <Text style={styles.invAmount}>{fmtEuro(q.amount)}</Text>
                  <View style={[styles.projChip, { backgroundColor: km.bg, marginTop: 5 }]}><Text style={[styles.projChipTxt, { color: km.color }]}>{q.status_label}</Text></View>
                </View>
              </TouchableOpacity>
            );
          })}
        </ScrollView>
      )}
    </View>
  );
}

function NativeStats({ data, loading, onRefresh, onBack, cockpit, cockpitLoading, onCockpit, aiOff, aiLocked, onAiReport }) {
  if (!data) return <DetailLoading title="Cockpit" onBack={onBack} onRetry={onRefresh} />;
  if (data.ok === false && !data.kpis && data.allowed !== false) return <DetailError title="Cockpit" onBack={onBack} onRetry={onRefresh} data={data} />;
  if (data.allowed === false) {
    return (
      <View style={styles.detailWrap}>
        <DetailHeader title="Cockpit" onBack={onBack} />
        <View style={styles.emptyBox}><Ionicons name="lock-closed" size={40} color="#CBD5D1" /><Text style={styles.emptyTxt}>{data.message || 'Réservé aux administrateurs.'}</Text></View>
      </View>
    );
  }
  const k = data.kpis || {};
  const months = data.months || [];
  const maxv = data.month_max || 1;
  const top = data.top_clients || [];
  const cards = [
    { label: 'CA encaissé', value: fmtEuro(k.ca), color: '#047857' },
    { label: 'En attente', value: fmtEuro(k.pending), color: '#B45309' },
    { label: 'Factures', value: String(k.nb_invoices || 0), color: INK },
    { label: 'Conversion devis', value: (k.conversion || 0) + '%', color: '#2563EB' },
  ];
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title={'Cockpit ' + (data.year || '')} onBack={onBack} />
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 28 }} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>

        <LinearGradient colors={['#4F46E5', '#7C3AED']} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={styles.cockpitCard}>
          <View style={styles.cockpitHead}>
            <Ionicons name="sparkles" size={18} color="#fff" />
            <Text style={styles.cockpitTitle}>Directeur financier IA</Text>
            {cockpit && cockpit.health ? <View style={styles.healthPill}><Text style={styles.healthTxt}>{cockpit.health}</Text></View> : null}
          </View>
          {cockpit ? (
            <>
              {!!cockpit.summary && <Text style={styles.cockpitSummary}>{cockpit.summary}</Text>}
              {(cockpit.insights || []).map((s, i) => (
                <View key={i} style={styles.cockpitInsight}><Text style={styles.cockpitBullet}>›</Text><Text style={styles.cockpitInsightTxt}>{s}</Text></View>
              ))}
              {(cockpit.actions || []).length > 0 && (
                <View style={{ marginTop: 12, gap: 8 }}>
                  {cockpit.actions.map((a, i) => (
                    <View key={i} style={styles.cockpitAction}>
                      <Text style={{ fontSize: 20 }}>{a.icon}</Text>
                      <View style={{ flex: 1 }}><Text style={styles.cockpitActTitle}>{a.title}</Text>{!!a.why && <Text style={styles.cockpitActWhy}>{a.why}</Text>}</View>
                    </View>
                  ))}
                </View>
              )}
              <AiNote light source="statistiques" onReport={onAiReport}
                text={[cockpit.health, cockpit.summary, cockpit.insights, (cockpit.actions || []).map((a) => [a.title, a.why])]} />
            </>
          ) : (
            <Text style={styles.cockpitEmpty}>Une analyse complète de votre santé financière et vos actions prioritaires, par l'IA.</Text>
          )}
          {/* aiLocked : assistant IA non inclus dans la formule : grisé, message neutre, sans demande d'accord IA */}
          <TouchableOpacity accessibilityRole="button" accessibilityLabel={aiLocked ? 'Non incluse dans votre formule' : undefined} accessibilityHint={!aiLocked && aiOff ? 'Fonctions IA désactivées' : undefined} style={[styles.cockpitBtn, cockpitLoading ? { opacity: 0.7 } : null, (aiLocked || aiOff) ? { opacity: 0.45 } : null]} activeOpacity={0.85} onPress={aiLocked ? () => planLockedAlert('Cockpit IA') : (cockpitLoading ? undefined : onCockpit)}>
            {aiLocked ? <Ionicons name="lock-closed-outline" size={16} color="#4F46E5" /> : cockpitLoading ? <ActivityIndicator size="small" color="#4F46E5" /> : <Ionicons name="sparkles" size={16} color="#4F46E5" />}
            <Text style={styles.cockpitBtnTxt}>{aiLocked ? 'Générer mon cockpit IA' : cockpitLoading ? 'Analyse en cours…' : (aiOff ? 'IA désactivée' : (cockpit ? 'Actualiser' : 'Générer mon cockpit IA'))}</Text>
          </TouchableOpacity>
        </LinearGradient>

        <View style={styles.statGrid}>
          {cards.map((c) => (
            <View key={c.label} style={styles.statCard}>
              <Text style={[styles.statVal, { color: c.color }]}>{c.value}</Text>
              <Text style={styles.statLbl}>{c.label}</Text>
            </View>
          ))}
        </View>
        {months.length > 0 && (
          <>
            <Text style={styles.dSection}>Encaissé (6 mois)</Text>
            <View style={[styles.dCard, { flexDirection: 'row', alignItems: 'flex-end', justifyContent: 'space-between', height: 150, paddingTop: 20 }]}>
              {months.map((m, i) => (
                <View key={i} style={{ flex: 1, alignItems: 'center' }}>
                  <Text style={styles.barVal}>{m.paid >= 1000 ? Math.round(m.paid / 1000) + 'k' : Math.round(m.paid)}</Text>
                  <View style={[styles.bar, { height: Math.max(4, Math.round((m.paid / maxv) * 80)) }]} />
                  <Text style={styles.barLbl}>{m.label}</Text>
                </View>
              ))}
            </View>
          </>
        )}
        {top.length > 0 && (
          <>
            <Text style={styles.dSection}>Meilleurs clients</Text>
            <View style={styles.dCard}>
              {top.map((c, i) => (
                <View key={i} style={[styles.bilanRow, i > 0 ? { borderTopWidth: 1, borderTopColor: '#F1F5F4' } : null]}>
                  <View style={{ flex: 1, paddingRight: 10 }}>
                    <Text style={styles.bilanLabel} numberOfLines={1}>{c.name}</Text>
                    <Text style={styles.bilanCount}>{c.nb} facture{c.nb > 1 ? 's' : ''}</Text>
                  </View>
                  <Text style={styles.bilanAmount}>{fmtEuro(c.paid)}</Text>
                </View>
              ))}
            </View>
          </>
        )}
      </ScrollView>
    </View>
  );
}

// Cible d'une notification d'après son seul lien, quand le serveur n'en donne pas (serveur d'avant
// les cibles, notification push d'avant la mise à jour) : mêmes règles que notification-targets.php,
// sans la base. Liens du cockpit (/super-admin…) : seulement pour le Fondateur ou un super-admin
// (platform). null : aucune destination, la fiche de la notification s'ouvre.
function notifLinkTarget(link, platform) {
  const path = String(link || '').trim().replace(/^https?:\/\/(www\.)?assokit\.fr/i, '');
  if (!path || path[0] !== '/' || path.indexOf('//') === 0) return null;
  const q = (k) => {
    const m = new RegExp('[?&]' + k + '=([^&#]*)').exec(path);
    if (!m) return '';
    try { return decodeURIComponent(m[1].replace(/\+/g, ' ')); } catch (e) { return m[1]; }
  };
  if (/^\/super-admin(?:[/?#-]|$)/.test(path)) {
    if (!platform) return null;
    if (/^\/super-admin\/associations(?:[/?#]|$)/.test(path)) {
      const id = Number(q('id')) || null;
      return { screen: 'fdorgs', org_id: id, label: id ? 'Voir l’association' : 'Voir les associations' };
    }
    const sp = /^\/super-admin\/support(?:\/(\d+))?(?:[/?#]|$)/.exec(path);
    if (sp) return { screen: 'fdsupport', ticket_id: Number(sp[1] || q('id')) || null, label: 'Ouvrir le ticket' };
    if (/^\/super-admin\/?(?:[?#]|$)/.test(path)) {
      const c = Number(q('contact')) || 0;
      return c ? { screen: 'fdcontacts', contact_id: c, label: 'Voir la demande' } : { screen: 'founder', label: 'Ouvrir le cockpit' };
    }
    return { screen: 'web', path, label: 'Ouvrir dans le cockpit' };
  }
  if (/^\/mairie-/.test(path)) return { screen: 'web', path, label: 'Ouvrir' };
  const pj = /^\/projet\/(\d+)(\/messages)?/.exec(path);
  if (pj) return pj[2] ? { screen: 'web', path: '/projet/' + pj[1] + '/messages', label: 'Ouvrir la discussion du projet' } : { screen: 'project', project_id: Number(pj[1]), label: 'Voir le projet' };
  if (/^\/messages(?:[/?#.]|$)/.test(path)) {
    const slug = q('c'); const id = Number(q('channel')) || 0;
    return (slug || id) ? { screen: 'channel', slug, channel_id: id || null, label: 'Ouvrir la conversation' } : { screen: 'messages', label: 'Ouvrir la messagerie' };
  }
  const tk = /^\/support(?:\/ticket\/(\d+)|[^#]*[?&]id=(\d+))/.exec(path);
  if (tk) return { screen: 'ticket', ticket_id: Number(tk[1] || tk[2]), label: 'Ouvrir le ticket' };
  if (/^\/support(?:[/?#.-]|$)/.test(path)) return { screen: 'menu', menu: 'tickets', label: 'Voir mes demandes de support' };
  if (/^\/notifications(?:[/?#.]|$)/.test(path)) return { screen: 'notifications', label: 'Voir les notifications' };
  // Pages jamais chargées dans l'appli (tarifs, abonnement : onShouldStartLoadWithRequest)
  if (/^\/(tarifs|abonnement|mon-asso-plan|mon-asso-paiement|mon-asso-abonnement|mon-asso-annuler-abonnement)(?:[/?#.]|$)/i.test(path)) return null;
  // Pages publiques de paiement des associations : jamais dans l'application (navigateur)
  if (/^\/(cotiser|don|payer-facture|paiement-confirme)(?:[/?#]|$)/i.test(path)) return null;
  return { screen: 'web', path, label: 'Ouvrir la page' };
}

// platformWeb : notifications de la plateforme non lues (fondateur) qu'un ancien serveur ne met pas
// dans cette liste → lien vers la cloche du cockpit web (/super-admin/notifications), qui les solde.
// Chaque notification s'ouvre (chevron) : écran natif, page du site ou, à défaut, sa fiche
// (NativeNotifDetail) ; un appui long ouvre toujours la fiche (texte entier).
function NativeNotifications({ data, loading, onRefresh, onPress, onDetail, onMarkAllRead, onBack, platformWeb, onPlatformWeb }) {
  const list = data ? (data.items || []) : null;
  const unread = data ? (data.unread || 0) : 0;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Notifications" onBack={onBack} />
      {platformWeb > 0 && onPlatformWeb ? (
        <TouchableOpacity accessibilityRole="button" style={styles.markAllBtn} activeOpacity={0.8} onPress={onPlatformWeb}>
          <Ionicons name="star" size={15} color="#B45309" />
          <Text style={[styles.markAllTxt, { color: '#B45309' }]}>{platformWeb} {platformWeb > 1 ? 'notifications' : 'notification'} de la plateforme</Text>
        </TouchableOpacity>
      ) : null}
      {unread > 0 ? (
        <TouchableOpacity accessibilityRole="button" style={styles.markAllBtn} activeOpacity={0.8} onPress={onMarkAllRead}>
          <Ionicons name="checkmark-done" size={16} color={BRAND} />
          <Text style={styles.markAllTxt}>Tout marquer comme lu ({unread})</Text>
        </TouchableOpacity>
      ) : null}
      {!list ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : list.length === 0 ? (
        <View style={styles.emptyBox}><Ionicons name="notifications-off-outline" size={44} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucune notification</Text></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 24 }} showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          {list.map((n) => (
            <TouchableOpacity accessibilityRole="button" accessibilityHint="Ouvre la notification ; appui long : son texte entier"
              key={n.id} style={[styles.notifCard, !n.read ? styles.notifUnread : null]} activeOpacity={0.85}
              onPress={() => onPress(n)} onLongPress={onDetail ? () => onDetail(n) : undefined}>
              <View style={[styles.notifIcon, !n.read ? { backgroundColor: '#ECFDF5' } : null]}><Ionicons name={n.icon} size={18} color={!n.read ? BRAND : '#8A968F'} /></View>
              <View style={{ flex: 1 }}>
                <Text style={[styles.notifTitle, !n.read ? { fontWeight: '700' } : null]} numberOfLines={2}>{n.title}</Text>
                {!!n.body && <Text style={styles.notifBody} numberOfLines={2}>{n.body}</Text>}
                <Text style={styles.notifAgo}>{n.ago}</Text>
              </View>
              {!n.read ? <View style={styles.chanDot} /> : null}
              <Ionicons name="chevron-forward" size={16} color="#CBD5D1" style={styles.notifChevron} />
            </TouchableOpacity>
          ))}
        </ScrollView>
      )}
    </View>
  );
}

// Fiche d'une notification : titre et texte entiers, date ; bouton « Ouvrir » quand elle mène
// quelque part (cible du serveur, target.open d'une fiche) ; e-mails et téléphones du texte cliquables.
// Affichée quand aucun écran ne correspond (un appui ne reste jamais sans effet), ou par un appui long.
const NOTIF_MAIL_RE = /[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/gi;
const NOTIF_TEL_RE = /(?:\+33\s?|\b0)[1-9](?:[ .-]?\d{2}){4}\b/g;
function NativeNotifDetail({ n, onBack, onOpen, onWeb }) {
  if (!n) return <DetailLoading title="Notification" onBack={onBack} />;
  const t = n.target && typeof n.target === 'object' ? n.target : null;
  const open = !t ? null : t.screen === 'detail' ? (t.open || null) : t;
  const text = String(n.body || '');
  const mails = Array.from(new Set(text.match(NOTIF_MAIL_RE) || [])).slice(0, 3);
  const tels = Array.from(new Set(text.match(NOTIF_TEL_RE) || [])).slice(0, 2);
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Notification" onBack={onBack} />
      <ScrollView contentContainerStyle={styles.detailContent} showsVerticalScrollIndicator={false}>
        <View style={styles.ndHead}>
          <View style={[styles.notifIcon, { backgroundColor: '#ECFDF5' }]}><Ionicons name={n.icon || 'notifications'} size={18} color={BRAND} /></View>
          <View style={{ flex: 1, minWidth: 0 }}>
            <Text style={styles.ndTitle} selectable>{n.title}</Text>
            {n.date || n.ago ? <Text style={styles.ndDate}>{n.date || n.ago}</Text> : null}
            {n.actor ? <Text style={styles.ndDate}>De {n.actor}</Text> : null}
          </View>
        </View>
        {text ? <View style={styles.dCard}><Text style={styles.ndBody} selectable>{text}</Text></View> : null}
        {t && t.note ? (
          <View style={styles.dLockCard}>
            <Ionicons name="information-circle-outline" size={18} color="#8A968F" />
            <Text style={styles.dLockTxt}>{t.note}</Text>
          </View>
        ) : null}
        {mails.length || tels.length ? (
          <View style={styles.dCard}>
            {mails.map((m) => <InfoRow key={m} icon="mail" label="Écrire" value={m} onPress={() => onWeb('mailto:' + m)} />)}
            {tels.map((p) => <InfoRow key={p} icon="call" label="Appeler" value={p} onPress={() => onWeb('tel:' + p.replace(/[^0-9+]/g, ''))} />)}
          </View>
        ) : null}
        {open ? (
          <TouchableOpacity accessibilityRole="button" style={styles.dPrimaryBtn} activeOpacity={0.85} onPress={() => onOpen(open)}>
            <Text style={styles.dPrimaryBtnTxt}>{open.label || 'Ouvrir'}</Text>
            <Ionicons name="arrow-forward" size={18} color="#fff" />
          </TouchableOpacity>
        ) : null}
      </ScrollView>
    </View>
  );
}

function NativeCotisations({ data, loading, onRefresh, onBack, onNew, onNewCampaign, canManage, onOpen }) {
  // Réservé aux administrateurs et coordinateurs (comme /cotisations sur le site)
  if (data && data.allowed === false) return <GatedScreen title="Cotisations" message={data.message} onBack={onBack} />;
  const list = data ? (data.campaigns || []) : null;
  const s = (data && data.stats) || {};
  const hasCampaigns = !!(list && list.length);
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Cotisations" onBack={onBack} onAction={canManage ? (hasCampaigns ? onNew : onNewCampaign) : null} actionIcon="add" />
      {!list ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 24 }} showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          <View style={styles.miniKpiRow}>
            <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{fmtEuro(s.total)}</Text><Text style={styles.miniKpiLbl}>Encaissé</Text></View>
            <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.active || 0}</Text><Text style={styles.miniKpiLbl}>Campagnes actives</Text></View>
          </View>
          {canManage && hasCampaigns && (
            <TouchableOpacity accessibilityRole="button" style={[styles.listNewBtn, styles.afterStats]} activeOpacity={0.85} onPress={onNew}>
              <Ionicons name="add-circle" size={19} color="#fff" /><Text style={styles.listNewTxt}>Enregistrer un paiement</Text>
            </TouchableOpacity>
          )}
          {canManage && hasCampaigns && (
            <TouchableOpacity accessibilityRole="button" style={styles.dWebBtn} activeOpacity={0.85} onPress={onNewCampaign}>
              <Ionicons name="pricetags-outline" size={18} color={BRAND} /><Text style={styles.dWebBtnTxt}>Nouvelle campagne</Text>
            </TouchableOpacity>
          )}
          {list.length === 0 ? (
            <View style={styles.emptyBox}><Ionicons name="card-outline" size={40} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucune campagne</Text>
              <Text style={styles.emptySub}>Créez votre première campagne pour commencer à encaisser les cotisations.</Text>
              {canManage && (
                <TouchableOpacity accessibilityRole="button" style={[styles.listNewBtn, { marginTop: 16, paddingHorizontal: 20 }]} activeOpacity={0.85} onPress={onNewCampaign}>
                  <Ionicons name="add-circle" size={19} color="#fff" /><Text style={styles.listNewTxt}>Créer une campagne</Text>
                </TouchableOpacity>
              )}
            </View>
          ) : list.map((c) => (
            <TouchableOpacity accessibilityRole="button" key={c.id} style={styles.projCard} activeOpacity={onOpen ? 0.85 : 1} onPress={onOpen ? () => onOpen(c.id) : undefined}>
              <View style={styles.projCardTop}>
                <View style={{ flex: 1, paddingRight: 10 }}>
                  <Text style={styles.projName} numberOfLines={1}>{c.name}</Text>
                  <Text style={styles.projFolder}>{c.year} · {c.paid} payé{c.paid > 1 ? 's' : ''} · {c.pending} en attente</Text>
                </View>
                <View style={[styles.projChip, { backgroundColor: c.active ? '#D1FAE5' : '#F1F5F4' }]}>
                  <Text style={[styles.projChipTxt, { color: c.active ? '#065F46' : '#5F6D66' }]}>{c.active ? 'Active' : 'Clôturée'}</Text>
                </View>
              </View>
              <View style={[styles.dCardRow, { marginTop: 10 }]}>
                <Text style={[styles.dTotal, { fontSize: 18 }]}>{fmtEuro(c.total)}</Text>
                {onOpen ? <Ionicons name="chevron-forward" size={18} color="#8A968F" /> : null}
              </View>
            </TouchableOpacity>
          ))}
        </ScrollView>
      )}
    </View>
  );
}

// Date limite de dépôt d'un dossier de la liste : deadline_days (serveur, même règle que le site)
// n'est renseigné que pour un dossier pas encore déposé ; null = rien à afficher (jamais « en
// retard » une fois déposé). Clé absente (ancien serveur) : la date seule, comme avant.
function grantDeadline(g) {
  if (g.deadline_days === undefined) return g.deadline ? { text: 'Échéance ' + g.deadline, color: MUTE } : null;
  const n = g.deadline_days;
  if (n === null || typeof n !== 'number' || !g.deadline) return null;
  const when = n < 0 ? 'Retard ' + Math.abs(n) + 'j' : n === 0 ? 'Aujourd’hui' : 'J-' + n;
  return { text: 'Échéance ' + String(g.deadline).slice(0, 5) + ' · ' + when, color: n < 0 ? '#B91C1C' : n <= 7 ? '#B45309' : MUTE };
}

function NativeGrants({ data, loading, onRefresh, onBack, onNew, canManage, onOpen }) {
  // Dossiers réservés aux gestionnaires : le serveur répond allowed:false (liste vide) aux autres
  if (data && data.allowed === false) return <GatedScreen title="Subventions" message={data.message} onBack={onBack} />;
  const list = data ? (data.grants || []) : null;
  const s = (data && data.stats) || {};
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Subventions" onBack={onBack} onAction={canManage ? onNew : null} actionIcon="add" />
      {!list ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 24 }} showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          <View style={styles.miniKpiRow}>
            <View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{fmtEuro(s.granted)}</Text><Text style={styles.miniKpiLbl}>Accordé</Text></View>
            <View style={styles.miniKpi}><Text style={[styles.miniKpiVal, { color: INK }]}>{fmtEuro(s.requested)}</Text><Text style={styles.miniKpiLbl}>Demandé</Text></View>
            <View style={styles.miniKpi}><Text style={[styles.miniKpiVal, { color: '#B45309' }]}>{s.pending || 0}</Text><Text style={styles.miniKpiLbl}>En cours</Text></View>
          </View>
          {canManage && (
            <TouchableOpacity accessibilityRole="button" style={[styles.listNewBtn, styles.afterStats]} activeOpacity={0.85} onPress={onNew}>
              <Ionicons name="add-circle" size={19} color="#fff" /><Text style={styles.listNewTxt}>Nouvelle demande</Text>
            </TouchableOpacity>
          )}
          {list.length === 0 ? (
            <View style={styles.emptyBox}><Ionicons name="cash-outline" size={40} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucune subvention</Text></View>
          ) : list.map((g) => {
            const km = INV_KIND[g.status_kind] || INV_KIND.wait;
            // « Bilan rendu » reste une subvention accordée (is_granted ; ancien serveur : statut)
            const isGranted = !!(g.is_granted || g.status === 'granted' || g.status === 'reported');
            const showGranted = isGranted && !!g.granted;   // accordée sans montant saisi : le demandé, comme le site
            const dl = grantDeadline(g);
            return (
              <TouchableOpacity accessibilityRole="button" key={g.id} style={styles.projCard} activeOpacity={onOpen ? 0.85 : 1} onPress={onOpen ? () => onOpen(g.id) : undefined}>
                <View style={styles.projCardTop}>
                  <View style={{ flex: 1, paddingRight: 10 }}>
                    <Text style={styles.projName} numberOfLines={2}>{g.name}</Text>
                    <Text style={styles.projFolder} numberOfLines={1}>{[g.funder, g.funder_type].filter(Boolean).join(' · ')}</Text>
                  </View>
                  <View style={[styles.projChip, { backgroundColor: km.bg }]}><Text style={[styles.projChipTxt, { color: km.color }]}>{g.status_label}</Text></View>
                </View>
                <View style={[styles.dCardRow, { marginTop: 12 }]}>
                  <Text style={[styles.dMuted, dl ? { color: dl.color, fontWeight: dl.color !== MUTE ? '700' : '400' } : null]}>{dl ? dl.text : ' '}</Text>
                  <Text style={styles.bilanAmount}>{fmtEuro(showGranted ? g.granted : g.requested)}<Text style={styles.dMuted}>{showGranted ? ' accordé' : g.requested ? ' demandé' : ''}</Text></Text>
                </View>
              </TouchableOpacity>
            );
          })}
        </ScrollView>
      )}
    </View>
  );
}

function NativeEventDetail({ entry, onBack, onRefresh, onEdit, onDelete, busy }) {
  const d = entry.data;
  if (d && d.ok === false) return <DetailError title="Événement" onBack={onBack} onRetry={onRefresh} data={d} />;
  if (!d || !d.event) return <DetailLoading title="Événement" onBack={onBack} onRetry={onRefresh} />;
  const e = d.event;
  const canEdit = d.can_edit !== false;
  const confirmDelete = () => Alert.alert(
    'Supprimer l’événement',
    'Supprimer « ' + e.title + ' » ? Cette suppression est définitive et retire aussi l’événement de Google Agenda s’il y était synchronisé.',
    [{ text: 'Retour', style: 'cancel' }, { text: 'Supprimer', style: 'destructive', onPress: onDelete }]
  );
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Événement" onBack={onBack} />
      <ScrollView contentContainerStyle={styles.detailContent} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!entry.loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        <View style={[styles.projChip, { backgroundColor: e.color + '22', alignSelf: 'flex-start', marginBottom: 10 }]}>
          <Text style={[styles.projChipTxt, { color: e.color }]}>{e.type_label}</Text>
        </View>
        <Text style={styles.dName}>{e.title}</Text>
        <View style={styles.dCard}>
          <InfoRow icon="time" label="Quand" value={e.when} />
          <InfoRow icon="location" label="Lieu" value={e.location} />
          <InfoRow icon="folder" label="Projet" value={e.project} />
        </View>
        {!!e.description && <DescBlock label="Description" text={e.description} />}
        {canEdit && (
          <>
            <TouchableOpacity accessibilityRole="button" style={[styles.dPrimaryBtn, busy ? { opacity: 0.6 } : null]}
              activeOpacity={0.85} disabled={!!busy} onPress={onEdit}>
              <Ionicons name="create-outline" size={18} color="#fff" />
              <Text style={styles.dPrimaryBtnTxt}>Modifier l’événement</Text>
            </TouchableOpacity>
            <TouchableOpacity accessibilityRole="button" style={[styles.dDangerBtn, busy ? { opacity: 0.6 } : null]}
              activeOpacity={0.85} disabled={!!busy} onPress={confirmDelete}>
              {busy === 'delete' ? <ActivityIndicator color="#991B1B" /> : <Ionicons name="trash-outline" size={18} color="#991B1B" />}
              <Text style={styles.dDangerBtnTxt}>Supprimer</Text>
            </TouchableOpacity>
          </>
        )}
      </ScrollView>
    </View>
  );
}

/* ── Détail d'une campagne de cotisation (natif) ─────────────────────── */
function NativeCotisationDetail({ entry, onBack, onRefresh, onAction, onNewPayment, busy }) {
  const still = useReducedMotion();
  const d = entry.data;
  if (d && d.ok === false) return <DetailError title="Campagne" onBack={onBack} onRetry={onRefresh} data={d} />;
  if (!d || !d.campaign) return <DetailLoading title="Campagne" onBack={onBack} onRetry={onRefresh} />;
  const c = d.campaign;
  const s = d.stats || {};
  const tiers = d.tiers || [];
  const payments = d.payments || [];
  const canManage = d.can_manage !== false;

  const confirmAct = (p, act) => {
    const isCancel = act === 'cancel';
    Alert.alert(
      isCancel ? 'Annuler le paiement' : 'Encaissement',
      isCancel
        ? 'Annuler le paiement de ' + p.name + ' ? Il ne sera plus compté dans les encaissements.'
        : 'Confirmer la réception de ' + fmtEuro2(p.amount) + ' de la part de ' + p.name + ' ?',
      [
        { text: 'Retour', style: 'cancel' },
        { text: isCancel ? 'Annuler le paiement' : 'Confirmer', style: isCancel ? 'destructive' : 'default', onPress: () => onAction(p.id, act) },
      ]
    );
  };

  return (
    <View style={styles.detailWrap}>
      <DetailHeader title={c.name} onBack={onBack} onAction={canManage ? onNewPayment : null} actionIcon="add" />
      <ScrollView contentContainerStyle={styles.detailContent} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!entry.loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        <View style={[styles.projChip, { backgroundColor: c.active ? '#D1FAE5' : '#F1F5F4', alignSelf: 'flex-start' }]}>
          <Text style={[styles.projChipTxt, { color: c.active ? '#065F46' : MUTE }]}>{c.active ? '● Campagne active' : 'Clôturée'}{c.year ? ' · ' + c.year : ''}</Text>
        </View>
        {!!c.closes_at && <Text style={[styles.dMuted, { marginTop: 10 }]}>Clôture le {c.closes_at}</Text>}
        {c.renews_membership === false ? (
          <View style={[styles.dLockCard, { marginTop: 12 }]}>
            <Ionicons name="information-circle-outline" size={18} color="#8A968F" />
            <Text style={styles.dLockTxt}>Les paiements de cette campagne ne prolongent pas l’adhésion.</Text>
          </View>
        ) : null}
        {!!c.description && <DescBlock label="Description" text={c.description} tint="#2563EB" />}
        {/* Paiement en ligne (Stripe Connect) : lien public de la campagne à partager (payé dans le navigateur) */}
        {!!c.pay_url && (
          <TouchableOpacity accessibilityRole="button" style={[styles.dWebBtn, { marginTop: 12 }]} activeOpacity={0.85}
            accessibilityLabel={c.kind === 'don' ? 'Partager le lien de la page de dons' : 'Partager le lien de paiement de la campagne'}
            onPress={() => sharePayLink(c.pay_url, c.kind === 'don' ? 'Faire un don en ligne' : c.name + ' : cotisation à régler en ligne')}>
            <Ionicons name="share-outline" size={17} color={INK_2} />
            <Text style={styles.dWebBtnTxt}>{c.kind === 'don' ? 'Partager la page de dons' : 'Partager le lien de paiement'}</Text>
          </TouchableOpacity>
        )}

        {/* Deux cartes statistiques (nœud 10:14) : libellé capitales au-dessus de la valeur. */}
        <FadeUp still={still} delay={80}>
        <View style={styles.miniKpiRow}>
          <View style={styles.miniKpi}>
            <Text style={styles.miniKpiLbl}>Encaissé</Text>
            <Text style={styles.miniKpiVal} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7}>{fmtEuro2(s.amount_paid)}</Text>
            <Text style={styles.fgKpiSub}>{s.count_paid || 0} paiement{(s.count_paid || 0) > 1 ? 's' : ''}</Text>
          </View>
          <View style={styles.miniKpi}>
            <Text style={styles.miniKpiLbl}>En attente</Text>
            <Text style={[styles.miniKpiVal, { color: '#B45309' }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7}>{fmtEuro2(s.amount_pending)}</Text>
            <Text style={styles.fgKpiSub}>{s.count_pending || 0} en attente</Text>
          </View>
        </View>
        </FadeUp>

        {tiers.length > 0 && (
          <>
            <Text style={styles.dSection}>Tarifs proposés</Text>
            <View style={styles.ckTierRow}>
              {tiers.slice(0, 3).map((t, i) => (
                <View key={t.id} style={[styles.ckTier, i === 0 ? styles.ckTierOn : null]}>
                  <Text style={[styles.ckTierName, i === 0 ? styles.ckTierNameOn : null]} numberOfLines={1}>{t.name}</Text>
                  <Text style={[styles.ckTierAmt, i === 0 ? styles.ckTierAmtOn : null]} numberOfLines={1}>{fmtEuro2(t.amount)}</Text>
                </View>
              ))}
            </View>
          </>
        )}

        <Text style={styles.dSection}>Paiements ({payments.length})</Text>
        {payments.length === 0 ? (
          <Text style={styles.dMuted}>Aucun paiement enregistré pour le moment.</Text>
        ) : (
          <View style={[styles.dCard, { marginTop: 0, padding: 0 }]}>
            {payments.map((p, i) => (
              <View key={p.id} style={[styles.ckPayRow, i > 0 ? styles.fgSep : null]}>
                <View style={{ flex: 1, minWidth: 0 }}>
                  <Text style={styles.ckPayName} numberOfLines={1}>{p.name}</Text>
                  <Text style={styles.ckPaySub} numberOfLines={1}>
                    {[p.method_label, p.tier, p.paid_at || p.created_at].filter(Boolean).join(' · ')}
                  </Text>
                  <View style={[styles.ckPayChip, { backgroundColor: p.status_bg }]}>
                    <Text style={[styles.ckPayChipTxt, { color: p.status_color }]}>{p.status_label}</Text>
                  </View>
                </View>
                <Text style={styles.ckPayAmt}>{fmtEuro2(p.amount)}</Text>
                {canManage && p.status === 'pending' && (
                  <TouchableOpacity accessibilityRole="button" accessibilityLabel="Marquer encaissé" style={styles.payAct} activeOpacity={0.8}
                    disabled={!!busy} onPress={() => confirmAct(p, 'mark_paid')}>
                    {busy === p.id ? <ActivityIndicator size="small" color="#065F46" /> : <Ionicons name="checkmark" size={18} color="#065F46" />}
                  </TouchableOpacity>
                )}
                {d.is_admin && p.status !== 'cancelled' && (
                  <TouchableOpacity accessibilityRole="button" accessibilityLabel="Annuler le paiement" style={[styles.payAct, { backgroundColor: '#FEF2F2', borderColor: '#FECACA' }]}
                    activeOpacity={0.8} disabled={!!busy} onPress={() => confirmAct(p, 'cancel')}>
                    {busy === p.id ? <ActivityIndicator size="small" color="#991B1B" /> : <Ionicons name="close" size={18} color="#991B1B" />}
                  </TouchableOpacity>
                )}
              </View>
            ))}
          </View>
        )}

        {canManage && (
          <TouchableOpacity accessibilityRole="button" style={styles.dPrimaryBtn} activeOpacity={0.85} onPress={onNewPayment}>
            <Ionicons name="add-circle" size={18} color="#fff" />
            <Text style={styles.dPrimaryBtnTxt}>Enregistrer un paiement</Text>
          </TouchableOpacity>
        )}
      </ScrollView>
    </View>
  );
}

/* ── Détail d'une subvention (natif) ─────────────────────────────────── */
const GRANT_STATUSES = [
  { value: 'draft', label: 'Brouillon' }, { value: 'submitted', label: 'Déposé' },
  { value: 'in_review', label: 'Instruction' }, { value: 'granted', label: 'Accordé' },
  { value: 'rejected', label: 'Refusé' }, { value: 'reported', label: 'Bilan rendu' },
];
function NativeGrantDetail({ entry, onBack, onRefresh, onAction, busy }) {
  const [stepTitle, setStepTitle] = useState('');
  const [statusOpen, setStatusOpen] = useState(false);
  const [grantedOpen, setGrantedOpen] = useState(false);
  const [grantedAmt, setGrantedAmt] = useState('');
  const still = useReducedMotion();
  const d = entry.data;
  // Non-gestionnaire : 403 { allowed:false, message } du serveur (avant le cas d'erreur générique)
  if (d && d.allowed === false) return <GatedScreen title="Subvention" message={d.message} onBack={onBack} />;
  if (d && d.ok === false) return <DetailError title="Subvention" onBack={onBack} onRetry={onRefresh} data={d} />;
  if (!d || !d.grant) return <DetailLoading title="Subvention" onBack={onBack} onRetry={onRefresh} />;
  const g = d.grant;
  const steps = d.steps || [];
  const activity = d.activity || [];
  const canManage = d.can_manage !== false;
  const km = INV_KIND[g.status_kind] || INV_KIND.wait;
  const doneCount = steps.filter((s) => s.done).length;

  const addStep = () => {
    const t = stepTitle.trim();
    if (!t) return;
    setStepTitle('');
    onAction('add_step', { title: t });
  };

  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Subvention" onBack={onBack} />
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <ScrollView contentContainerStyle={styles.detailContent} keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!entry.loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        <Text style={styles.dBigTitle}>{g.name}</Text>
        <Text style={[styles.dMuted, { marginTop: 8 }]}>{[g.funder, g.funder_type].filter(Boolean).join(' · ')}</Text>
        <View style={[styles.projChip, { backgroundColor: km.bg, alignSelf: 'flex-start', marginTop: 12 }]}>
          <Text style={[styles.projChipTxt, { color: km.color }]}>{g.status_label}</Text>
        </View>

        {/* Demandé / Accordé (nœud 14:13) : la carte « Accordé » reste grise tant qu'il n'y a pas de montant. */}
        <FadeUp still={still} delay={80}>
          <View style={styles.miniKpiRow}>
            <View style={styles.miniKpi}>
              <Text style={styles.miniKpiLbl}>Demandé</Text>
              <Text style={[styles.miniKpiVal, { color: INK, fontSize: 21 }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7}>{g.requested != null ? fmtEuro(g.requested) : '—'}</Text>
            </View>
            <View style={styles.miniKpi}>
              <Text style={styles.miniKpiLbl}>Accordé</Text>
              <Text style={[styles.miniKpiVal, { color: g.granted != null ? BRAND : MUTE, fontSize: 21 }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7}>{g.granted != null ? fmtEuro(g.granted) : '—'}</Text>
            </View>
          </View>
        </FadeUp>

        <Text style={styles.dSection}>Dossier</Text>
        {(() => {
          const rows = [
            { label: 'Date limite de dépôt', value: g.deadline },
            { label: 'Déposé le', value: g.submitted_at },
            { label: 'Décision', value: g.decision_at },
            { label: 'Bilan attendu', value: g.deadline_report },
            { label: 'Projet lié', value: g.project },
            { label: 'CERFA', value: g.cerfa },
            { label: 'Référence', value: g.reference },
            { label: 'Dernière relance', value: g.last_relance },
          ].filter((r) => !!r.value);
          if (!rows.length) return null;
          return (
            <View style={[styles.dCard, { marginTop: 0, padding: 0 }]}>
              {rows.map((r, i) => (
                <View key={r.label} style={[styles.dRow, { paddingVertical: 12 }, i > 0 ? styles.fgSep : null]}>
                  <Text style={styles.dLabel}>{r.label}</Text>
                  <Text style={styles.dValue} numberOfLines={1}>{r.value}</Text>
                </View>
              ))}
            </View>
          );
        })()}
        {!!g.description && <DescBlock label="Objet" text={g.description} tint="#2563EB" />}

        <Text style={styles.dSection}>Étapes {steps.length > 0 ? '(' + doneCount + '/' + steps.length + ')' : ''}</Text>
        {steps.length === 0 ? (
          <Text style={styles.dMuted}>Aucune étape. Ajoutez votre checklist ci-dessous.</Text>
        ) : (
          <>
            {/* Barre de progression (nœud 14:32) puis la checklist en carte. */}
            <ProgressBar still={still} pct={Math.round((doneCount / steps.length) * 100)}
              trackStyle={styles.grProgTrack} fillStyle={styles.grProgFill} />
            <View style={[styles.dCard, { marginTop: 0, padding: 0 }]}>
              {steps.map((s, i) => (
                <TouchableOpacity accessibilityRole="checkbox" accessibilityState={{ checked: !!s.done }} key={s.id}
                  style={[styles.grStepRow, i > 0 ? styles.fgSep : null]}
                  activeOpacity={canManage ? 0.7 : 1} disabled={!canManage || !!busy} onPress={() => onAction('toggle_step', { step_id: s.id })}>
                  <View style={[styles.grStepBox, s.done && styles.grStepBoxOn]}>
                    {s.done ? <Ionicons name="checkmark" size={14} color="#fff" /> : null}
                  </View>
                  <Text style={[styles.grStepTxt, s.done && styles.grStepTxtDone]}>{s.title}</Text>
                  {!!s.done_at && <Text style={styles.grStepDate}>{s.done_at}</Text>}
                </TouchableOpacity>
              ))}
            </View>
          </>
        )}
        {canManage && (
          <View style={[styles.formRow2, { marginTop: 12, alignItems: 'center' }]}>
            <TextInput style={[styles.fInput, { flex: 1 }]} value={stepTitle} onChangeText={setStepTitle}
              placeholder="Ajouter une étape…" placeholderTextColor="#B6C0CC" accessibilityLabel="Nouvelle étape" onSubmitEditing={addStep} returnKeyType="done" />
            <TouchableOpacity accessibilityRole="button" accessibilityLabel="Ajouter l'étape" style={[styles.payAct, { marginLeft: 8 }]}
              activeOpacity={0.8} disabled={!stepTitle.trim() || !!busy} onPress={addStep}>
              <Ionicons name="add" size={22} color="#065F46" />
            </TouchableOpacity>
          </View>
        )}

        {g.archived === true && (
          <>
            <View style={[styles.dLockCard, { marginTop: 22 }]}>
              <Ionicons name="archive-outline" size={18} color="#8A968F" />
              <Text style={styles.dLockTxt}>
                Dossier archivé : il n’apparaît plus dans les demandes en cours.{d.is_admin ? '' : ' Seul un administrateur peut le désarchiver.'}
              </Text>
            </View>
            {d.is_admin && (
              <TouchableOpacity accessibilityRole="button" style={[styles.dActBtn, busy ? { opacity: 0.6 } : null]} activeOpacity={0.85}
                disabled={!!busy} onPress={() => Alert.alert('Désarchiver', 'Rouvrir ce dossier ? Il retrouve son statut d’avant l’archivage et revient dans les demandes en cours.', [
                  { text: 'Retour', style: 'cancel' },
                  { text: 'Désarchiver', onPress: () => onAction('unarchive') },
                ])}>
                {busy === 'unarchive' ? <ActivityIndicator color="#065F46" /> : <Ionicons name="arrow-undo-outline" size={18} color="#065F46" />}
                <Text style={styles.dActBtnTxt}>Désarchiver</Text>
              </TouchableOpacity>
            )}
          </>
        )}

        {canManage && !g.archived && (
          <>
            {/* Trois tuiles d'action (nœud 16:3) : Statut · Relance · Archiver. */}
            <Text style={styles.dSection}>Actions du dossier</Text>
            <View style={[styles.grActRow, busy ? { opacity: 0.6 } : null]}>
              <TouchableOpacity accessibilityRole="button" style={[styles.grAct, { borderColor: '#A7F3D0', backgroundColor: '#ECFDF5' }]} activeOpacity={0.85}
                disabled={!!busy} onPress={() => setStatusOpen(true)}>
                <Ionicons name="flag-outline" size={19} color="#065F46" />
                <Text style={[styles.grActTxt, { color: '#065F46' }]}>Statut</Text>
              </TouchableOpacity>
              <TouchableOpacity accessibilityRole="button" accessibilityLabel="Journaliser une relance"
                style={[styles.grAct, { borderColor: LINE, backgroundColor: '#fff' }]} activeOpacity={0.85}
                disabled={!!busy} onPress={() => Alert.alert('Relance', 'Enregistrer une relance envoyée au financeur ' + (g.contact_email ? '(' + g.contact_email + ')' : '') + ' ?', [
                  { text: 'Retour', style: 'cancel' },
                  { text: 'Enregistrer', onPress: () => onAction('log_relance') },
                ])}>
                {busy === 'log_relance' ? <ActivityIndicator size="small" color={INK_2} /> : <Ionicons name="megaphone-outline" size={19} color={INK_2} />}
                <Text style={[styles.grActTxt, { color: INK_2 }]}>Relance</Text>
              </TouchableOpacity>
              {d.is_admin && (
                <TouchableOpacity accessibilityRole="button" accessibilityLabel="Archiver le dossier"
                  style={[styles.grAct, { borderColor: '#FECACA', backgroundColor: '#FEF2F2' }]} activeOpacity={0.85}
                  disabled={!!busy} onPress={() => Alert.alert('Archiver', 'Archiver ce dossier ? Il n\'apparaîtra plus dans les demandes en cours.', [
                    { text: 'Retour', style: 'cancel' },
                    { text: 'Archiver', style: 'destructive', onPress: () => onAction('archive') },
                  ])}>
                  <Ionicons name="archive-outline" size={19} color="#991B1B" />
                  <Text style={[styles.grActTxt, { color: '#991B1B' }]}>Archiver</Text>
                </TouchableOpacity>
              )}
            </View>
          </>
        )}

        {(!!g.contact_email || !!g.contact_phone) && (
          <>
            <Text style={styles.dSection}>Contact financeur</Text>
            {!!g.contact_name && <View style={styles.dInfoRow}><Text style={styles.dLabel}>Nom</Text><Text style={styles.dValue}>{g.contact_name}</Text></View>}
            {!!g.contact_email && <InfoRow icon="mail" label="Email" value={g.contact_email} onPress={() => Linking.openURL('mailto:' + g.contact_email).catch(() => Alert.alert('E-mail', 'Aucune application de messagerie n’est disponible sur cet appareil.'))} />}
            {!!g.contact_phone && <InfoRow icon="call" label="Téléphone" value={g.contact_phone} onPress={() => Linking.openURL('tel:' + String(g.contact_phone).replace(/\s+/g, '')).catch(() => Alert.alert('Téléphone', 'Les appels ne sont pas disponibles sur cet appareil.'))} />}
          </>
        )}

        {activity.length > 0 && (
          <>
            <Text style={styles.dSection}>Journal</Text>
            {activity.map((a, i) => (
              <View key={i} style={styles.ckPayRow}>
                <View style={{ flex: 1 }}>
                  <Text style={styles.ckPaySub}>{a.label}</Text>
                  <Text style={styles.ckPaySub}>{[a.who, a.when].filter(Boolean).join(' · ')}</Text>
                </View>
              </View>
            ))}
          </>
        )}

        {/* Passer à « Accordé » demande le montant obtenu : sans lui la KPI resterait vide. */}
        <SheetPicker visible={statusOpen} title="Statut du dossier" onClose={() => setStatusOpen(false)} selected={g.status}
          onPick={(v) => {
            if (v === 'granted') {
              setGrantedAmt(g.granted != null ? String(g.granted) : (g.requested != null ? String(g.requested) : ''));
              setStatusOpen(false);
              // iOS refuse d'ouvrir une modale pendant qu'une autre se ferme : on laisse
              // l'animation de fermeture se terminer avant d'afficher la saisie du montant.
              setTimeout(() => setGrantedOpen(true), Platform.OS === 'ios' ? 400 : 0);
              return;
            }
            onAction('set_status', { status: v });
          }} options={GRANT_STATUSES} />

        <Modal visible={grantedOpen} transparent animationType="slide" onRequestClose={() => setGrantedOpen(false)}>
          {/* Le KeyboardAvoidingView doit être DANS la Modal : celle-ci est une vue hôte séparée
              et ne se redimensionne pas au clavier sur iOS (le bouton passait dessous). */}
          <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
            <Pressable style={styles.sheetBackdrop} onPress={() => setGrantedOpen(false)}>
              <Pressable style={[styles.sheet, sheetInset()]}>
                <View style={styles.sheetHandle} />
                <Text style={styles.sheetTitle}>Subvention accordée</Text>
                <Text style={[styles.dMuted, { marginBottom: 14 }]}>Quel montant le financeur a-t-il accordé ?</Text>
                <TextInput style={styles.fInput} value={grantedAmt} onChangeText={setGrantedAmt} keyboardType="decimal-pad"
                  placeholder="Montant en €" placeholderTextColor="#B6C0CC" accessibilityLabel="Montant accordé" returnKeyType="done" />
                <TouchableOpacity accessibilityRole="button" style={styles.dPrimaryBtn} activeOpacity={0.85}
                  onPress={() => { setGrantedOpen(false); onAction('set_status', { status: 'granted', amount_granted: grantedAmt }); }}>
                  <Ionicons name="checkmark-circle" size={18} color="#fff" />
                  <Text style={styles.dPrimaryBtnTxt}>Enregistrer</Text>
                </TouchableOpacity>
                <TouchableOpacity accessibilityRole="button" style={{ paddingVertical: 14, alignItems: 'center' }} activeOpacity={0.7}
                  onPress={() => { setGrantedOpen(false); onAction('set_status', { status: 'granted' }); }}>
                  <Text style={styles.formLink}>Sans préciser le montant</Text>
                </TouchableOpacity>
              </Pressable>
            </Pressable>
          </KeyboardAvoidingView>
        </Modal>
      </ScrollView>
      </KeyboardAvoidingView>
    </View>
  );
}

/* ================================================================== */
/*  ASSEMBLÉES / ÉMARGEMENT / COMMUNICATION / SUPPORT / COACH / RÉGLAGES */
/* ================================================================== */
function GatedList({ title, data, loading, onRefresh, onBack, emptyIcon, emptyLabel, renderStats, renderItem, itemsKey, renderTop }) {
  const allowed = !data || data.allowed !== false;
  const list = data ? (data[itemsKey] || []) : null;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title={title} onBack={onBack} />
      {!data ? (
        <View style={styles.homeLoader}><ActivityIndicator size="large" color={BRAND} /></View>
      ) : !allowed ? (
        <View style={styles.emptyBox}><Ionicons name="lock-closed" size={40} color="#CBD5D1" /><Text style={styles.emptyTxt}>{data.message || 'Accès restreint.'}</Text></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 24 }} showsVerticalScrollIndicator={false}
          refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
          {renderStats ? renderStats(data.stats || {}) : null}
          {renderTop ? renderTop(data) : null}
          {(!list || list.length === 0) ? (
            <View style={styles.emptyBox}><Ionicons name={emptyIcon} size={40} color="#CBD5D1" /><Text style={styles.emptyTxt}>{emptyLabel}</Text></View>
          ) : list.map(renderItem)}
        </ScrollView>
      )}
    </View>
  );
}

// onPress : carte ouvrable ; unread : pastille « non lu » devant le titre
function StatusItemCard({ title, sub, right, kind, statusLabel, onPress, unread, accessibilityLabel }) {
  const km = INV_KIND[kind] || INV_KIND.wait;
  const body = (
    <>
      <View style={styles.projCardTop}>
        <View style={{ flex: 1, paddingRight: 10 }}>
          <View style={{ flexDirection: 'row', alignItems: 'center' }}>
            {unread ? <View style={styles.chanDot} /> : null}
            <Text style={[styles.projName, { flex: 1 }, unread ? { fontWeight: '800' } : null]} numberOfLines={2}>{title}</Text>
          </View>
          {!!sub && <Text style={styles.projFolder} numberOfLines={1}>{sub}</Text>}
        </View>
        {statusLabel ? <View style={[styles.projChip, { backgroundColor: km.bg }]}><Text style={[styles.projChipTxt, { color: km.color }]}>{statusLabel}</Text></View> : right}
        {onPress ? <Ionicons name="chevron-forward" size={16} color="#CBD5D1" style={{ marginLeft: 6, alignSelf: 'center' }} /> : null}
      </View>
      {right && statusLabel ? <View style={{ marginTop: 10, alignItems: 'flex-end' }}>{right}</View> : null}
    </>
  );
  if (!onPress) return <View style={styles.projCard}>{body}</View>;
  return (
    <TouchableOpacity accessibilityRole="button" accessibilityLabel={accessibilityLabel || (title + (unread ? ', non lu' : ''))}
      style={styles.projCard} activeOpacity={0.85} onPress={onPress}>
      {body}
    </TouchableOpacity>
  );
}

function NativeCoach({ data, loading, generating, onGenerate, onRefresh, onBack, aiOff, onAiReport }) {
  if (!data) return <DetailLoading title="Coach IA" onBack={onBack} onRetry={onRefresh} />;
  if (data.ok === false && !data.report && data.allowed !== false) return <DetailError title="Coach IA" onBack={onBack} onRetry={onRefresh} data={data} />;
  if (data.allowed === false) {
    return (<View style={styles.detailWrap}><DetailHeader title="Coach IA" onBack={onBack} />
      <View style={styles.emptyBox}><Ionicons name="lock-closed" size={40} color="#CBD5D1" /><Text style={styles.emptyTxt}>{data.message || 'Réservé aux administrateurs.'}</Text></View></View>);
  }
  const r = data.report;
  return (
    <View style={styles.detailWrap}>
      <DetailHeader title="Coach IA" onBack={onBack} />
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 28 }} showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={!!loading} onRefresh={onRefresh} tintColor={BRAND} colors={[BRAND]} />}>
        {!r ? (
          <View style={styles.emptyBox}><Ionicons name="sparkles" size={44} color="#CBD5D1" /><Text style={styles.emptyTxt}>Aucun rapport encore</Text></View>
        ) : (
          <>
            {!!r.week && <Text style={styles.coachWeek}>Semaine {r.week}</Text>}
            {!!r.summary && <View style={styles.dCard}><Text style={styles.dText}>{r.summary}</Text></View>}
            {r.highlights && r.highlights.length > 0 && (
              <><Text style={styles.dSection}>Points forts</Text>{r.highlights.map((h, i) => (
                <View key={i} style={styles.coachRow}><Ionicons name="checkmark-circle" size={18} color="#10B981" /><Text style={styles.coachRowTxt}>{h}</Text></View>
              ))}</>
            )}
            {r.warnings && r.warnings.length > 0 && (
              <><Text style={styles.dSection}>Vigilance</Text>{r.warnings.map((w, i) => (
                <View key={i} style={styles.coachRow}><Ionicons name="alert-circle" size={18} color="#D97706" /><Text style={styles.coachRowTxt}>{w}</Text></View>
              ))}</>
            )}
            {r.recos && r.recos.length > 0 && (
              <><Text style={styles.dSection}>Actions recommandées</Text>{r.recos.map((a, i) => (
                <View key={i} style={styles.recoCard}>
                  <Text style={styles.recoIcon}>{a.icon}</Text>
                  <View style={{ flex: 1 }}><Text style={styles.recoTitle}>{a.title}</Text>{!!a.why && <Text style={styles.recoWhy}>{a.why}</Text>}</View>
                </View>
              ))}</>
            )}
            <AiNote source="coach" onReport={onAiReport} style={{ marginBottom: 6 }}
              text={[r.summary, r.highlights, r.warnings, (r.recos || []).map((a) => [a.title, a.why])]} />
          </>
        )}
        {/* Accès limité (formule Démarrage, api/app-coach.php) : plus de nouveau rapport, message neutre */}
        {data.can_generate === false ? (
          <View style={styles.dLockCard}>
            <Ionicons name="lock-closed" size={18} color="#8A968F" />
            <Text style={styles.dLockTxt}>{data.notice || 'Votre espace est en accès limité : vos données restent consultables et exportables.'}</Text>
          </View>
        ) : (
        <TouchableOpacity accessibilityRole="button" accessibilityHint={aiOff ? 'Fonctions IA désactivées' : undefined} style={[styles.dPrimaryBtn, generating ? { opacity: 0.6 } : null, aiOff ? { opacity: 0.45 } : null]} activeOpacity={0.85} onPress={generating ? undefined : onGenerate}>
          {generating ? <ActivityIndicator color="#fff" /> : <Ionicons name="sparkles" size={18} color="#fff" />}
          <Text style={styles.dPrimaryBtnTxt}>{generating ? 'Génération…' : (aiOff ? 'Fonctions IA désactivées' : (r ? 'Générer un nouveau rapport' : 'Générer mon rapport'))}</Text>
        </TouchableOpacity>
        )}
      </ScrollView>
    </View>
  );
}

/* Association suspendue (403 'org_suspended' d'une API, ou avis #ak-acces-suspendu de
   /connexion) : l'app ne garde que le compte personnel (paramètres, mot de passe,
   suppression RGPD) et la déconnexion. Aucun lien de paiement (règles des stores). */
function SuspendedScreen({ message, refused, onAccount, onLogout, onRetry, onWithdraw }) {
  return (
    <View style={[styles.detailWrap, { justifyContent: 'center', paddingHorizontal: 24 }]}>
      <View style={{ alignItems: 'center' }} accessible accessibilityRole="alert">
        <View style={[styles.setPlanIc, { width: 58, height: 58, borderRadius: 18, backgroundColor: '#FEE2E2' }]}>
          <Ionicons name="pause-circle-outline" size={32} color="#B91C1C" />
        </View>
        <Text style={[styles.dName, { textAlign: 'center', marginTop: 14 }]}>{refused ? 'Demande non validée' : 'Accès suspendu'}</Text>
        <Text style={[styles.dMuted, { textAlign: 'center', marginTop: 10, fontSize: 14, lineHeight: 21 }]}>
          {message || 'L’accès de votre association à Assokit est suspendu. Vos données sont conservées.'}
        </Text>
      </View>
      {onAccount ? (
        <TouchableOpacity accessibilityRole="button" style={styles.dPrimaryBtn} activeOpacity={0.85} onPress={onAccount}>
          <Ionicons name="person-circle-outline" size={19} color="#fff" />
          <Text style={styles.dPrimaryBtnTxt}>Mon compte</Text>
        </TouchableOpacity>
      ) : null}
      {/* Demande d'espace refusée : retrait et effacement des informations (/retirer-demande) */}
      {onWithdraw ? (
        <TouchableOpacity accessibilityRole="button" style={styles.dWebBtn} activeOpacity={0.85} onPress={onWithdraw}>
          <Ionicons name="trash-outline" size={17} color={BRAND} />
          <Text style={styles.dWebBtnTxt}>Retirer ma demande</Text>
        </TouchableOpacity>
      ) : null}
      {onRetry ? (
        <TouchableOpacity accessibilityRole="button" style={styles.dWebBtn} activeOpacity={0.85} onPress={onRetry}>
          <Ionicons name="refresh" size={17} color={BRAND} />
          <Text style={styles.dWebBtnTxt}>Vérifier à nouveau</Text>
        </TouchableOpacity>
      ) : null}
      <TouchableOpacity accessibilityRole="button" style={[styles.logoutBtn, { marginTop: 10 }]} activeOpacity={0.85} onPress={onLogout}>
        <Ionicons name="log-out-outline" size={19} color="#DC2626" />
        <Text style={styles.logoutTxt}>Se déconnecter</Text>
      </TouchableOpacity>
    </View>
  );
}

/* Carte « Ma formule » (écran Paramètres) : textes préparés par le serveur (api/_app-plan.php,
   app_plan_card). Information seulement : aucun prix, aucun bouton, aucun lien vers une page de
   paiement (règle 3.1.1 d'Apple, règles de Google Play). Cadenas gris pour les limites : ce n'est pas une erreur. */
const PLAN_STATE_TONE = {
  trial: { bg: '#FFFBEB', color: '#92400E', icon: 'hourglass-outline' },
  info:  { bg: '#ECFDF5', color: '#047857', icon: 'shield-checkmark-outline' },
  limit: { bg: '#F1F5F4', color: '#45544D', icon: 'lock-closed-outline' },
};
function PlanCard({ card }) {
  const summary = Array.isArray(card.summary) ? card.summary : [];
  const included = Array.isArray(card.included) ? card.included.filter((x) => typeof x === 'string' && x.trim() !== '') : [];
  const usage = Array.isArray(card.usage) ? card.usage : [];
  // iPhone : rien de l'essai (règle 3.1.1), même si un ancien serveur l'envoie
  const states = (Array.isArray(card.states) ? card.states : []).filter((st) => st && !(IOS_SIGNUP_REQUEST && st.tone === 'trial'));
  const notes = Array.isArray(card.notes) ? card.notes : [];
  return (
    <View style={styles.planCardBox}>
      <View style={{ flexDirection: 'row', alignItems: 'center', gap: 12 }}>
        <View style={[styles.setPlanIc, { backgroundColor: card.readonly ? '#F1F5F4' : '#ECFDF5' }]}>
          <Ionicons name={card.readonly ? 'lock-closed-outline' : 'ribbon-outline'} size={18} color={card.readonly ? '#5F6D66' : BRAND} />
        </View>
        <View style={{ flex: 1, minWidth: 0 }}>
          <Text style={styles.setPlanLbl}>VOTRE FORMULE</Text>
          <Text style={styles.setPlanVal}>{card.name}</Text>
          {card.tagline ? <Text style={styles.planCardSub}>{card.tagline}</Text> : null}
        </View>
      </View>
      {summary.length > 0 ? <Text style={styles.planCardSum}>{summary.join(' · ')}</Text> : null}
      {included.length > 0 ? (
        <Text style={styles.planCardSum} accessible accessibilityLabel={'Fonctions avancées incluses : ' + included.join(', ')}>
          <Text style={{ fontWeight: '700' }}>Fonctions avancées incluses : </Text>{included.join(' · ')}
        </Text>
      ) : null}
      {states.map((st, i) => {
        const t = PLAN_STATE_TONE[st.tone] || PLAN_STATE_TONE.limit;
        return (
          <View key={'s' + i} style={[styles.planCardState, { backgroundColor: t.bg }]} accessible accessibilityLabel={st.text}>
            <Ionicons name={t.icon} size={15} color={t.color} />
            <Text style={[styles.planCardStateTxt, { color: t.color }]}>{st.text}</Text>
          </View>
        );
      })}
      {usage.length > 0 ? (
        <View style={styles.planCardUsage}>
          <Text style={styles.planCardUsageTitle}>Ce mois-ci</Text>
          {usage.map((u) => {
            const pct = u.limit ? Math.max(2, Math.min(100, Math.round((Number(u.used) || 0) * 100 / u.limit))) : 0;
            return (
              <View key={u.key} style={{ marginTop: 8 }} accessible accessibilityLabel={u.text}>
                <Text style={styles.planCardUsageTxt}>{u.text}</Text>
                {u.limit ? (
                  <View style={styles.fdProgTrack}><View style={[styles.fdProgFill, { width: pct + '%' }, u.full ? { backgroundColor: '#8A968F' } : null]} /></View>
                ) : null}
              </View>
            );
          })}
          {notes.map((n, i) => <Text key={'n' + i} style={styles.planCardNote}>{n}</Text>)}
        </View>
      ) : null}
      {card.footer ? <Text style={styles.planCardNote}>{card.footer}</Text> : null}
    </View>
  );
}

function NativeSettings({ data, onBack, onSave, saving, error, onLogo, logoBusy, onDelete, onLogout, onWeb, onNav, plan, onLegal, aiConsent, aiSaving, onAiConsent }) {
  const a = (data && data.account) || null;
  const [f, setF] = useState(null);
  const [delOpen, setDelOpen] = useState(false);
  const [delPw, setDelPw] = useState('');
  useEffect(() => { if (a && !f) setF({ first_name: a.first_name, last_name: a.last_name, email: a.email, phone: a.phone, city: a.city, current_password: '' }); }, [a]);
  // Adresse enregistrée (rechargement après succès) : le mot de passe saisi n'a plus d'usage
  useEffect(() => { setF((s) => (s && s.current_password ? { ...s, current_password: '' } : s)); }, [a && a.email]);
  if (!data || !f) return <DetailLoading title="Paramètres" onBack={onBack} />;
  const set = (k) => (v) => setF((s) => ({ ...s, [k]: v }));
  const org = data.org || {};
  // Changer l'adresse de connexion demande le mot de passe actuel (api/app-update-account.php)
  const emailChanged = String(f.email || '').trim().toLowerCase() !== String(a.email || '').trim().toLowerCase();
  const save = () => {
    const { current_password, ...rest } = f;
    onSave(emailChanged ? { ...rest, current_password } : rest);
  };
  const confirmDelete = () => {
    if (!delPw) return;
    const pw = delPw;
    setDelOpen(false); setDelPw('');
    onDelete(pw);
  };
  return (
    <KeyboardAvoidingView style={styles.detailWrap} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <DetailHeader title="Paramètres" onBack={onBack} />
      <ScrollView contentContainerStyle={{ padding: 18, paddingBottom: 40 }} keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}>
        {/* « Ma formule » (api/app-account.php › plan) : nom, résumé SANS prix, fonctions incluses,
            compteurs du mois, états ; ni prix, ni bouton de paiement, ni « Passer à… », ni badge.
            iPhone (choix du Fondateur, règle 3.1.1 d'Apple) : la carte s'affiche aussi, mais rien de
            l'essai (le serveur et PlanCard retirent l'état « essai » ; orgTrialInfo vaut null).
            Retour en arrière : remettre !IOS_SIGNUP_REQUEST devant les deux conditions ci-dessous.
            Ancien serveur : la simple carte. */}
        {data.plan && data.plan.name ? (
          <PlanCard card={data.plan} />
        ) : plan && (plan.trial || plan.label) ? (
          <View style={styles.setPlanCard} accessible accessibilityLabel={'Formule : ' + (plan.trial ? plan.trial.text : plan.label)}>
            <View style={[styles.setPlanIc, { backgroundColor: plan.trial ? (plan.trial.expired ? '#FEE2E2' : '#FEF3C7') : '#ECFDF5' }]}>
              <Ionicons name={plan.trial ? (plan.trial.expired ? 'alert-circle-outline' : 'hourglass-outline') : 'ribbon-outline'} size={18} color={plan.trial ? (plan.trial.expired ? '#B91C1C' : '#B45309') : BRAND} />
            </View>
            <View style={{ flex: 1, minWidth: 0 }}>
              <Text style={styles.setPlanLbl}>FORMULE</Text>
              <Text style={styles.setPlanVal}>{plan.trial ? plan.trial.text : plan.label}</Text>
            </View>
          </View>
        ) : null}
        {org.is_admin && (
          <>
            <Text style={styles.formCardTitle}>Logo de l'organisation</Text>
            <View style={styles.logoRow}>
              <View style={styles.logoBox}>
                {org.logo ? <Image source={{ uri: org.logo }} style={styles.logoImg} /> : <Ionicons name="image-outline" size={26} color="#CBD5D1" />}
              </View>
              <TouchableOpacity accessibilityRole="button" style={[styles.scanBtn, { flex: 1 }, logoBusy ? { opacity: 0.6 } : null]} activeOpacity={0.85} onPress={logoBusy ? undefined : onLogo}>
                {logoBusy ? <ActivityIndicator color={BRAND} /> : <Ionicons name="cloud-upload" size={18} color="#0369A1" />}
                <Text style={styles.scanBtnTxt}>{logoBusy ? 'Envoi…' : 'Changer le logo'}</Text>
              </TouchableOpacity>
            </View>
          </>
        )}

        <Text style={[styles.formCardTitle, { marginTop: 20 }]}>Mon compte</Text>
        {!!error && <View style={styles.formErr}><Ionicons name="alert-circle" size={18} color="#B91C1C" /><Text style={styles.formErrTxt}>{error}</Text></View>}
        <Field label="Prénom" value={f.first_name} onChangeText={set('first_name')} autoCapitalize="words" />
        <Field label="Nom" value={f.last_name} onChangeText={set('last_name')} autoCapitalize="words" />
        <Field label="Email" value={f.email} onChangeText={set('email')} keyboardType="email-address" autoCapitalize="none" />
        {emailChanged && (
          <Field label="Mot de passe actuel *" value={f.current_password} onChangeText={set('current_password')} secureTextEntry autoCapitalize="none"
            autoCorrect={false} textContentType="password" hint="Requis pour changer l’adresse de connexion. Un lien de confirmation sera envoyé à la nouvelle adresse." />
        )}
        <Field label="Téléphone" value={f.phone} onChangeText={set('phone')} keyboardType="phone-pad" />
        <Field label="Ville" value={f.city} onChangeText={set('city')} autoCapitalize="words" />
        <TouchableOpacity accessibilityRole="button" style={[styles.dPrimaryBtn, saving ? { opacity: 0.6 } : null]} activeOpacity={0.85} onPress={saving ? undefined : save}>
          {saving ? <ActivityIndicator color="#fff" /> : <Ionicons name="checkmark-circle" size={18} color="#fff" />}
          <Text style={styles.dPrimaryBtnTxt}>{saving ? 'Enregistrement…' : 'Enregistrer'}</Text>
        </TouchableOpacity>

        <TouchableOpacity accessibilityRole="button" style={styles.settingsRow} activeOpacity={0.7} onPress={() => onNav('security')}>
          <Ionicons name="lock-closed-outline" size={20} color="#45544D" />
          <Text style={styles.settingsRowTxt}>Sécurité & mot de passe</Text>
          <Ionicons name="chevron-forward" size={18} color="#CBD5D1" />
        </TouchableOpacity>
        {org.is_admin && (
          <TouchableOpacity accessibilityRole="button" style={styles.settingsRow} activeOpacity={0.7} onPress={() => onNav('organization')}>
            <Ionicons name="business-outline" size={20} color="#45544D" />
            <Text style={styles.settingsRowTxt}>Infos de l'organisation</Text>
            <Ionicons name="chevron-forward" size={18} color="#CBD5D1" />
          </TouchableOpacity>
        )}

        {/* Fonctions IA : accord pour l'envoi de contenus à Anthropic (règle 5.1.2(i) d'Apple),
            demandé une fois avant la première fonction IA et modifiable ici à tout moment */}
        {onAiConsent ? (
          <>
            <Text style={[styles.formCardTitle, { marginTop: 20 }]}>Fonctions IA</Text>
            <View style={styles.settingsRow}>
              <Ionicons name="sparkles-outline" size={20} color="#45544D" />
              <Text style={styles.settingsRowTxt}>Utiliser l’IA dans l’application</Text>
              {aiSaving ? <ActivityIndicator color={BRAND} /> : (
                <Switch value={aiConsent === true} onValueChange={(v) => onAiConsent(v)}
                  trackColor={{ true: BRAND, false: '#D5DDD9' }} thumbColor="#fff"
                  accessibilityLabel="Utiliser l’IA dans l’application" />
              )}
            </View>
            <Text style={[styles.fHint, { marginTop: 2 }]}>
              {'Lecture des factures photographiées, analyses, coach et brouillons d’e-mails : le contenu concerné est envoyé à Anthropic (États-Unis), notre sous-traitant d’IA, uniquement pour produire le résultat ; il ne sert pas à entraîner ses modèles. '
                + (aiConsent === true ? 'Activé.' : aiConsent === false ? 'Désactivé : aucun contenu n’est envoyé.' : 'Votre accord sera demandé à la première utilisation.')}
            </Text>
          </>
        ) : null}

        {/* Informations légales : la politique de confidentialité doit être accessible dans l'app
            (Google Play, données utilisateur ; Apple 5.1.1). Pages du site, sans connexion ni prix. */}
        {onLegal ? (
          <>
            <Text style={[styles.formCardTitle, { marginTop: 20 }]}>Informations légales</Text>
            {[
              { path: '/confidentialite', icon: 'shield-checkmark-outline', label: 'Politique de confidentialité' },
              { path: '/suppression-compte', icon: 'trash-outline', label: 'Supprimer mon compte : aide' },
              { path: '/cgu', icon: 'document-text-outline', label: 'Conditions générales' },
            ].map((l) => (
              <TouchableOpacity key={l.path} accessibilityRole="link" style={styles.settingsRow} activeOpacity={0.7} onPress={() => onLegal(l.path)}>
                <Ionicons name={l.icon} size={20} color="#45544D" />
                <Text style={styles.settingsRowTxt}>{l.label}</Text>
                <Ionicons name="chevron-forward" size={18} color="#CBD5D1" />
              </TouchableOpacity>
            ))}
            <View style={{ height: 14 }} />
          </>
        ) : null}

        <TouchableOpacity accessibilityRole="button" style={styles.logoutBtn} activeOpacity={0.85} onPress={onLogout}>
          <Ionicons name="log-out-outline" size={19} color="#DC2626" /><Text style={styles.logoutTxt}>Se déconnecter</Text>
        </TouchableOpacity>
        {a.can_delete ? (
          <TouchableOpacity accessibilityRole="button" style={{ marginTop: 14, alignItems: 'center' }} activeOpacity={0.7} onPress={() => { setDelPw(''); setDelOpen(true); }}>
            <Text style={styles.deleteTxt}>Supprimer mon compte (RGPD)</Text>
          </TouchableOpacity>
        ) : a.delete_blocked_reason ? (
          // Suppression refusée (seul administrateur, compte Fondateur…) : on dit pourquoi au lieu de cacher le lien
          <View style={{ marginTop: 14, alignItems: 'center', paddingHorizontal: 8 }} accessible accessibilityLabel={'Supprimer mon compte (RGPD), indisponible : ' + a.delete_blocked_reason}>
            <Text style={[styles.deleteTxt, { color: INK_3, textDecorationLine: 'none' }]}>Supprimer mon compte (RGPD)</Text>
            <Text style={[styles.fHint, { textAlign: 'center', marginTop: 4 }]}>{a.delete_blocked_reason}</Text>
          </View>
        ) : null}

        <Modal visible={delOpen} transparent animationType="fade" onRequestClose={() => setDelOpen(false)}>
          <Pressable style={[styles.sheetBackdrop, { justifyContent: 'center', padding: 22 }]} onPress={() => setDelOpen(false)}>
            <Pressable style={[styles.sheet, sheetInset(), { borderRadius: R_CARD, paddingTop: 18, paddingBottom: 12 }]}>
              <Text style={styles.sheetTitle}>Supprimer mon compte</Text>
              <Text style={[styles.dMuted, { marginBottom: a.delete_note ? 8 : 14 }]}>Cette action est définitive et anonymise vos données personnelles (RGPD). Saisissez votre mot de passe pour confirmer.</Text>
              {/* Seul compte de l'association (api/app-account.php) : la suppression ferme aussi son espace */}
              {a.delete_note ? <Text style={[styles.dMuted, { marginBottom: 14, color: '#991B1B' }]}>{a.delete_note}</Text> : null}
              <Field label="Mot de passe" value={delPw} onChangeText={setDelPw} secureTextEntry autoCapitalize="none" autoCorrect={false}
                textContentType="password" autoFocus returnKeyType="done" onSubmitEditing={confirmDelete} />
              <TouchableOpacity accessibilityRole="button" style={[styles.dDangerBtn, { marginTop: 4 }, !delPw ? { opacity: 0.5 } : null]} activeOpacity={0.85}
                disabled={!delPw} onPress={confirmDelete}>
                <Ionicons name="trash-outline" size={18} color="#991B1B" />
                <Text style={styles.dDangerBtnTxt}>Supprimer définitivement</Text>
              </TouchableOpacity>
              <TouchableOpacity accessibilityRole="button" style={{ alignItems: 'center', paddingVertical: 12 }} activeOpacity={0.7} onPress={() => setDelOpen(false)}>
                <Text style={styles.formLink}>Annuler</Text>
              </TouchableOpacity>
            </Pressable>
          </Pressable>
        </Modal>

        <BuildStamp />
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

/* ================================================================== */
/*  SHELL (WebView + nav native + accueil natif)                       */
/* ================================================================== */
// Dernière réponse à une notification push déjà traitée (identifiant) : une même réponse, rendue de
// nouveau par getLastNotificationResponseAsync (nouvel abonnement, remontage), n'est jamais rejouée.
let lastPushTap = '';
function AppShell({ startPath, pushToken, autoCreds, restoreNav, onSaveCreds, onClearCreds, onLogout, onExitToWelcome }) {
  const webRef = useRef(null);
  const pushRegistered = useRef(false);
  const founderInit = useRef(false);
  const autoLoginTried = useRef(false);
  const pendingCreds = useRef(null);
  const pwSentRef = useRef('');        // nouveau mot de passe envoyé (Sécurité), pour Face ID
  const acctSentRef = useRef(null);    // { before, email } du dernier envoi de « Mon compte »
  const webReturnRef = useRef(null);   // écran natif à rouvrir au retour d'une page du site
  const pendingLogin = useRef(null);   // identifiants à soumettre dès que /connexion est chargée
  const lastLoadAlert = useRef(0);      // anti-spam des alertes « chargement impossible »
  const logoutTimer = useRef(null);
  const actTimer = useRef(null);
  const actBusyRef = useRef(null);
  const formTimer = useRef(null);
  const finishLogoutRef = useRef(null);
  const loginAttempted = useRef(false);
  const authedRef = useRef(false);
  // Notifications : écran ouvert depuis leur liste ({ screen, id } : son « Retour » y ramène), écran
  // d'où la liste a été ouverte ('founder' : le cockpit), tap sur une notification push en attente de
  // la session, notification à marquer lue dès le jeton CSRF reçu, conversation à ouvrir dès la liste
  // des canaux reçue, ticket d'où la fiche d'une association a été ouverte (son « Retour » y revient)
  const notifReturn = useRef(null);
  const notifsBack = useRef(null);
  const pendingPush = useRef(null);
  const pendingNotifRead = useRef(0);
  const pendingChan = useRef(null);
  const orgFromThread = useRef(0);
  const lastUrl = useRef('');
  const [loginBusy, setLoginBusy] = useState(false);
  const [loginErr, setLoginErr] = useState('');
  // Avis « en cours de validation » lu sur /connexion (LOGIN_PAGE_JS) : « Retirer ma demande » ne
  // s'affiche que tant que le message à l'écran est exactement celui-là
  const [pendingNotice, setPendingNotice] = useState('');
  const [pdfBusy, setPdfBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [canGoBack, setCanGoBack] = useState(false);
  const [active, setActive] = useState('accueil');
  const [quickOpen, setQuickOpen] = useState(false);
  const [authed, setAuthed] = useState(false);
  const [kpi, setKpi] = useState(null);
  const [kpiLoading, setKpiLoading] = useState(false);
  const [kpiError, setKpiError] = useState(false);
  // Juste après la connexion, la première demande de chiffres part parfois
  // avant que la session de la WebView soit posée : elle échoue, et l'accueil
  // affichait « Connexion impossible » pendant deux à trois secondes avant
  // qu'une seconde tentative aboutisse. On réessaie donc une fois en silence
  // et on ne montre l'erreur que si la seconde échoue aussi.
  const kpiRetry = useRef(0);
  const kpiRetryTimer = useRef(null);
  const [projects, setProjects] = useState(null);
  const [projLoading, setProjLoading] = useState(false);
  const [people, setPeople] = useState(null);
  const [peopleLoading, setPeopleLoading] = useState(false);
  const [invoices, setInvoices] = useState(null);
  const [invLoading, setInvLoading] = useState(false);
  // Inscription, ou page légale ouverte depuis l'écran d'accueil : la page web s'affiche d'emblée
  const [webMode, setWebMode] = useState(startPath === '/signup' || startPath === '/confidentialite' || startPath === '/cgu');
  const [stack, setStack] = useState([]); // pile de fiches détail natives
  const [form, setForm] = useState(null); // { type } formulaire natif ouvert
  const [formErr, setFormErr] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [csrf, setCsrf] = useState('');
  const [pickClients, setPickClients] = useState([]);
  const [folders, setFolders] = useState([]);
  const [projMembers, setProjMembers] = useState([]);
  const [actBusy, setActBusy] = useState(null);
  const [pickCampaigns, setPickCampaigns] = useState([]);
  const [pickMembers, setPickMembers] = useState([]);
  const [pickProjects, setPickProjects] = useState([]);
  const [scanData, setScanData] = useState(null);
  const [scanning, setScanning] = useState(false);
  const [expenseProject, setExpenseProject] = useState(0);
  const [paymentCampaign, setPaymentCampaign] = useState(0);
  const [menuScreen, setMenuScreen] = useState(null); // null=hub | 'agenda' | 'messages' | 'subinvoices'
  const [events, setEvents] = useState(null);
  const [eventsLoading, setEventsLoading] = useState(false);
  const [channels, setChannels] = useState(null);
  const [channelsLoading, setChannelsLoading] = useState(false);
  const [openChannel, setOpenChannel] = useState(null);
  // Boîte mail
  const [mail, setMail] = useState(null);
  const [mailLoading, setMailLoading] = useState(false);
  const [mailView, setMailView] = useState({ view: 'main', cat: '', q: '' });
  const [mailOpenId, setMailOpenId] = useState(null);
  const [mailThread, setMailThread] = useState(null);
  const [mailThreadLoading, setMailThreadLoading] = useState(false);
  const [mailBusy, setMailBusy] = useState('');
  const [mailDraft, setMailDraft] = useState(null);
  const mailAppend = useRef(false);
  const mailActKind = useRef('');
  // Synchro « occupée » (busy) : nombre d'attentes déjà faites et minuteur de la prochaine
  const mailSyncTries = useRef(0);
  const mailSyncTimer = useRef(null);
  const mailPage = useRef(1);
  const [chanMsgs, setChanMsgs] = useState(null);
  const [chanLoading, setChanLoading] = useState(false);
  const [sendingMsg, setSendingMsg] = useState(false);
  const lastSendRef = useRef(null);    // dernier envoi { chId, content } : renvoi après acceptation des CGU
  const cguResumeRef = useRef(null);   // envoi en attente pendant la lecture des CGU (page du site)
  const cguFnRef = useRef(null);       // { openChannel, ask } : fonctions définies plus bas, pour leaveWebReturn
  const [msgSendResult, setMsgSendResult] = useState(null); // {ok, seq} — signale à NativeChat le résultat d'envoi
  const msgSendSeq = useRef(0);
  // Appui long sur un message : signaler / supprimer (api/app-message-action.php)
  const [msgActBusy, setMsgActBusy] = useState(false);
  const msgActKind = useRef('');
  // Accord pour les fonctions IA : true, false (refusé) ou null (jamais demandé) — aiConsentText()
  const [aiConsent, setAiConsent] = useState(null);
  const aiConsentRef = useRef(null);
  const aiPending = useRef(null);
  const [aiSaving, setAiSaving] = useState(false);
  const [subInv, setSubInv] = useState(null);
  const [subInvLoading, setSubInvLoading] = useState(false);
  const [quotes, setQuotes] = useState(null);
  const [quotesLoading, setQuotesLoading] = useState(false);
  const [stats, setStats] = useState(null);
  const [statsLoading, setStatsLoading] = useState(false);
  const [notifs, setNotifs] = useState(null);
  const [notifDetail, setNotifDetail] = useState(null);   // notification affichée seule (NativeNotifDetail)
  const [founderData, setFounderData] = useState(null);
  const [founderLoading, setFounderLoading] = useState(false);
  const [fdOrgs, setFdOrgs] = useState(null);
  const [fdOrgsLoading, setFdOrgsLoading] = useState(false);
  const [fdOrgsFilter, setFdOrgsFilter] = useState('all');
  const [fdOrgDetail, setFdOrgDetail] = useState(null);
  const [fdOrgDetailLoading, setFdOrgDetailLoading] = useState(false);
  const [fdOrgEditBusy, setFdOrgEditBusy] = useState(false);
  const fdOrgDetailIdRef = useRef(0);
  const [fdPlansM, setFdPlansM] = useState(null);
  const [fdPlansMLoading, setFdPlansMLoading] = useState(false);
  const [fdPlansMBusy, setFdPlansMBusy] = useState(false);
  const fdPlanCloseRef = useRef(null);
  const [fdProjects, setFdProjects] = useState(null);
  const [fdProjectsLoading, setFdProjectsLoading] = useState(false);
  const [fdProjFilter, setFdProjFilter] = useState('');
  const [fdActivity, setFdActivity] = useState(null);
  const [fdActivityLoading, setFdActivityLoading] = useState(false);
  const [fdSettings, setFdSettings] = useState(null);
  const [fdSettingsLoading, setFdSettingsLoading] = useState(false);
  const [fdSettingsBusy, setFdSettingsBusy] = useState(false);
  const [fdProspects, setFdProspects] = useState(null);
  const [fdProspectsLoading, setFdProspectsLoading] = useState(false);
  const [fdProspectsBusy, setFdProspectsBusy] = useState(false);
  const fdProspectCloseRef = useRef(null);
  const [fdDir, setFdDir] = useState(null);
  const [fdDirLoading, setFdDirLoading] = useState(false);
  const [fdDirBusy, setFdDirBusy] = useState(false);
  const [fdDirNav, setFdDirNav] = useState({ region: '', dept: '', dept_name: '', category: '', page: 1 });
  const [fdBusyId, setFdBusyId] = useState(0);
  const [fdBilling, setFdBilling] = useState(null);
  const [fdBillingLoading, setFdBillingLoading] = useState(false);
  const [fdBillingFilter, setFdBillingFilter] = useState('all');
  const [fdBillBusy, setFdBillBusy] = useState(0);
  const [fdStats, setFdStats] = useState(null);
  const [fdStatsLoading, setFdStatsLoading] = useState(false);
  const [fdBlog, setFdBlog] = useState(null);
  const [fdBlogLoading, setFdBlogLoading] = useState(false);
  const [blogGenBusy, setBlogGenBusy] = useState(false);
  const [blogGenMsg, setBlogGenMsg] = useState(null);
  const [blogTopicBusy, setBlogTopicBusy] = useState(false);
  const [fdBlogFilter, setFdBlogFilter] = useState('all');
  const [fdSupport, setFdSupport] = useState(null);
  const [fdSupportLoading, setFdSupportLoading] = useState(false);
  const [fdSupportFilter, setFdSupportFilter] = useState('open');
  const [fdTicket, setFdTicket] = useState(null);
  const [fdTicketLoading, setFdTicketLoading] = useState(false);
  const [fdReplyBusy, setFdReplyBusy] = useState(false);
  const [fdPlans, setFdPlans] = useState(null);
  const [fdCreateBusy, setFdCreateBusy] = useState(false);
  const [fdCreateResult, setFdCreateResult] = useState(null);
  const [fdCreateErr, setFdCreateErr] = useState('');
  const [fdContacts, setFdContacts] = useState(null);
  const [fdContactsLoading, setFdContactsLoading] = useState(false);
  const [fdCtcReplyBusy, setFdCtcReplyBusy] = useState(false);
  const [fdCtcThread, setFdCtcThread] = useState(null);
  const [fdCtcThreadLoading, setFdCtcThreadLoading] = useState(false);
  const [notifsLoading, setNotifsLoading] = useState(false);
  const [coti, setCoti] = useState(null);
  const [cotiLoading, setCotiLoading] = useState(false);
  const [grantsData, setGrantsData] = useState(null);
  const [grantsLoading, setGrantsLoading] = useState(false);
  const [dashData, setDashData] = useState(null);
  const [dashLoading, setDashLoading] = useState(false);
  const [orgSettings, setOrgSettings] = useState(null);
  const [orgBusy, setOrgBusy] = useState(false);
  const [orgErr, setOrgErr] = useState('');
  const [orgDone, setOrgDone] = useState('');
  const [pwBusy, setPwBusy] = useState(false);
  const [pwErr, setPwErr] = useState('');
  const [pwDone, setPwDone] = useState('');
  const [assemblies, setAssemblies] = useState(null);
  const [attendance, setAttendance] = useState(null);
  const [broadcasts, setBroadcasts] = useState(null);
  const [tickets, setTickets] = useState(null);
  const [coach, setCoach] = useState(null);
  const [coachGen, setCoachGen] = useState(false);
  const [account, setAccount] = useState(null);
  const [settingsBusy, setSettingsBusy] = useState(false);
  const [settingsErr, setSettingsErr] = useState('');
  const [logoBusy, setLogoBusy] = useState(false);
  const [secLoading, setSecLoading] = useState(false);
  const [invAI, setInvAI] = useState(null);
  const [invAILoading, setInvAILoading] = useState(false);
  const [statsCockpit, setStatsCockpit] = useState(null);
  const [statsCockpitLoading, setStatsCockpitLoading] = useState(false);
  const [loggingOut, setLoggingOut] = useState(false);
  // Étape web de la connexion affichée telle quelle : 'password' (mot de passe provisoire à
  // remplacer, /changer-mot-de-passe) ou '2fa' (/connexion-2fa). null sinon.
  const [authPage, setAuthPage] = useState(null);
  const authPageRef = useRef(null);
  // Association suspendue : message du serveur (403 'org_suspended' ou avis de /connexion)
  const [orgSuspended, setOrgSuspended] = useState(null);
  const [orgRefused, setOrgRefused] = useState(false);   // avis de suspension = demande d'espace refusée (LOGIN_PAGE_JS)
  // Droits renvoyés par les listes (null = inconnu ou ancien serveur → comportement d'avant)
  const [evCanCreate, setEvCanCreate] = useState(null);      // app-events.php can_create
  const evCapsAsked = useRef(false);
  const [membersCanAdd, setMembersCanAdd] = useState(null);  // app-members.php can_add
  const [folderRights, setFolderRights] = useState({ create: null, finances: null }); // app-folders.php
  const [invMoreLoading, setInvMoreLoading] = useState(false);
  const [eventsMoreLoading, setEventsMoreLoading] = useState(false);
  // Page du site en échec (onError, onHttpError 5xx) : { kind 'offline'|'server', url, dead }. dead :
  // la WebView n'a plus de page utilisable (les données des écrans natifs passent par elle).
  const [webErr, setWebErr] = useState(null);
  const webErrRef = useRef(null);
  const netErrShown = useRef(false);
  const lastLoadFailed = useRef(false);
  // Rechargement de la WebView (Réessayer, page relancée après un échec ou un plantage du moteur web) :
  // nouvelle instance (key) sur l'adresse voulue ; les scripts injectés entre-temps attendent la page.
  const [webKey, setWebKey] = useState(0);
  const [webSrc, setWebSrc] = useState(BASE + startPath);
  const webDead = useRef(false);
  const reviving = useRef(false);
  const injectQueue = useRef([]);
  const watchTimers = useRef({});
  const onMessageRef = useRef(null);
  const leaveNetErrorRef = useRef(null);
  // « Signaler cette réponse » (texte produit par l'IA) : { source, text } affiché dans AiReportSheet
  const [aiReport, setAiReport] = useState(null);
  const [aiReportBusy, setAiReportBusy] = useState(false);
  const [aiReportDone, setAiReportDone] = useState('');

  const profile = (kpi && kpi.profile) === 'tpe' ? 'tpe' : 'asso';
  const isTpe = profile === 'tpe';
  // Agent d'une collectivité (profile « mairie ») : écran dédié, sans onglets d'association
  const isMairie = !!kpi && kpi.profile === 'mairie';
  const isFounder = !!(kpi && kpi.is_founder);
  // Fondateur ou super-admin sans association (has_org false, api/app-dashboard.php) : aucune création,
  // aucun onglet ni menu d'association ; restent l'Espace Fondateur, les notifications, les
  // paramètres et le support. Clé absente (ancien serveur) : comme avant.
  const noOrg = !!kpi && kpi.has_org === false && !isMairie;
  // Cloche : notif_unread compte déjà les notifications de la plateforme (fondateur, platform_unread) ;
  // un serveur qui les renvoyait à part ne les y comptait pas : le maximum ne compte jamais deux fois.
  const notifCount = kpi ? Math.max(kpi.notif_unread || 0, kpi.platform_unread || 0) : 0;
  const TABS = noOrg ? tabsFor(profile).filter((t) => t.key === 'accueil' || t.key === 'add' || t.key === 'menu') : tabsFor(profile);
  // « Réduire les animations » du système : neutralise tout le mouvement de l'app.
  const stillMotion = useReducedMotion();

  // Rôles (mêmes règles que le serveur, qui renvoie 403 sinon) : on n'affiche pas un bouton
  // qui échouerait après avoir rempli tout le formulaire.
  const isAdminOrg = !!kpi && (kpi.role === 'admin' || !!kpi.is_founder || !!kpi.is_super_admin);
  const canManageOrg = isAdminOrg || (!!kpi && kpi.role === 'coordinator');
  // Suiveur (financeur, partenaire) : pas de messagerie interne, comme sur le site
  const isFollower = !!kpi && kpi.role === 'follower' && !kpi.is_founder;
  const canCreateProjects = !kpi || kpi.can_create_projects !== false; // inconnu (ancien serveur) → on laisse
  // Facturation (factures, devis, clients, statistiques) : can_access_billing du serveur, la règle du
  // site (admin, coordinateur, droit finances). Clé absente = ancien serveur, qui réservait les
  // factures et les clients aux admins et les devis aux gestionnaires : on garde ces règles.
  const billKnown = !!kpi && typeof kpi.can_access_billing === 'boolean';
  const canBill = billKnown ? kpi.can_access_billing : isAdminOrg;
  const canBillQuotes = billKnown ? kpi.can_access_billing : canManageOrg;
  // Ajout d'adhérents : gestionnaires, ou droit « Gérer les adhérents » (can_add de app-members.php)
  const canAddMember = canManageOrg || membersCanAdd === true;
  // Création d'événements : refusée aux suiveurs (can_create de app-events.php)
  const canCreateEvent = evCanCreate !== false;
  const QUICK_ACTIONS = noOrg ? [] : (isTpe ? QUICK_ACTIONS_TPE : QUICK_ACTIONS_ASSO).filter((a) => {
    if (a.form === 'invoice' || a.form === 'client') return canBill;
    if (a.form === 'quote') return canBillQuotes;
    if (a.form === 'member') return canAddMember;
    if (a.form === 'payment' || a.form === 'campaign' || a.form === 'grant') return canManageOrg;
    if (a.form === 'project') return canCreateProjects;
    if (a.form === 'event') return canCreateEvent;
    // Factures de projet : refusées aux suiveurs (403) et hors de l'équipe des projets ; can_add_expense
    // du serveur (au moins un projet ouvert à ce compte), absent d'un ancien serveur
    if (a.form === 'expense') return !isFollower && (!kpi || kpi.can_add_expense !== false);
    if (a.screen === 'messages') return !isFollower;
    return true;
  });
  // Rien à créer (suiveur : ni événement, ni facture de projet, ni message) : pas de « + » ni de
  // feuille « Créer » vide.
  const canQuickCreate = QUICK_ACTIONS.length > 0;

  // Réponse de remplacement { ok:false, timeout } pour une clé restée sans réponse (voir watchKeysOf)
  const deliverTimeout = useCallback((k) => {
    const fn = onMessageRef.current;
    if (fn) { try { fn({ nativeEvent: { data: JSON.stringify({ [k]: timeoutPayload(k) }) } }); } catch (e) {} }
  }, []);
  // Toutes les demandes en cours échouent d'un coup (page du site perdue) : aucun écran ne reste à charger
  const failAllWatched = useCallback(() => {
    const t = watchTimers.current;
    const keys = Object.keys(t);
    keys.forEach((k) => { clearTimeout(t[k]); delete t[k]; });
    injectQueue.current = [];
    keys.forEach((k) => deliverTimeout(k));
  }, [deliverTimeout]);
  // Recharge la WebView sur `url` (adresse du site) ou, à défaut, sur l'accueil / la page de départ
  const reloadWeb = useCallback((url) => {
    const ok = url && isAssokitUrl(url) && !isLogoutUrl(url) && !MARKETING_URL_RE.test(url) && !PAY_PAGE_RE.test(url);
    reviving.current = true;
    setWebSrc(ok ? url : BASE + (authedRef.current ? '/dashboard' : startPath));
    setWebKey((n) => n + 1);
  }, [startPath]);

  const inject = useCallback((js) => {
    // Chaque demande injectée attend sa réponse un temps borné (LOAD_TIMEOUT_MS ; IA, fichiers et envois :
    // LOAD_TIMEOUT_LONG_MS), puis l'écran reçoit { ok:false, timeout } : jamais de chargement sans fin
    const long = /method:'POST'/.test(js);
    watchKeysOf(js).forEach((k) => {
      const t = watchTimers.current;
      if (t[k]) clearTimeout(t[k]);
      t[k] = setTimeout(() => { delete t[k]; deliverTimeout(k); }, (long || LONG_KEYS.indexOf(k) !== -1) ? LOAD_TIMEOUT_LONG_MS : LOAD_TIMEOUT_MS);
    });
    if (webDead.current) {
      // La page du site n'a pas chargé : le script part dès qu'une page est de nouveau là (une seule relance)
      if (injectQueue.current.length < 40) injectQueue.current.push(js);
      if (!reviving.current && !webErrRef.current) reloadWeb(authedRef.current ? BASE + '/dashboard' : null);
      return;
    }
    if (webRef.current) webRef.current.injectJavaScript(js);
  }, [deliverTimeout, reloadWeb]);

  const fetchKpis = useCallback((silencieux) => {
    if (!silencieux) kpiRetry.current = 0;
    setKpiLoading(true);
    setKpiError(false);
    inject(FETCH_KPIS_JS);
  }, [inject]);

  // onMessage n'a pas fetchKpis dans ses dépendances : on passe par une
  // référence pour ne pas rejouer une version périmée de la fonction.
  const fetchKpisRef = useRef(fetchKpis);
  useEffect(() => { fetchKpisRef.current = fetchKpis; }, [fetchKpis]);
  const kpiRef = useRef(null);
  useEffect(() => { kpiRef.current = kpi; }, [kpi]);

  const fetchProjects = useCallback(() => {
    setProjLoading(true);
    inject(FETCH_PROJECTS_JS);
  }, [inject]);

  const fetchPeople = useCallback((tpe) => {
    setPeopleLoading(true);
    setPeople(null);
    inject(tpe ? FETCH_CLIENTS_JS : FETCH_MEMBERS_JS);
  }, [inject]);

  const fetchInvoices = useCallback(() => {
    setInvLoading(true);
    inject(FETCH_INVOICES_JS);
  }, [inject]);

  // --- Pile de fiches détail natives ---------------------------------
  const fetchDetail = useCallback((type, id) => {
    inject(fetchJS('/api/app-' + type + '.php?id=' + id, '__akdetail'));
  }, [inject]);

  const pushDetail = useCallback((type, id) => {
    setStack((s) => [...s, { type, id, data: null, loading: true, bilan: null }]);
    fetchDetail(type, id);
    if (type === 'project') inject(fetchJS('/api/app-project-bilan.php?id=' + id, '__akbilan'));
  }, [fetchDetail, inject]);

  const popDetail = useCallback(() => {
    setStack((s) => s.slice(0, -1));
  }, []);

  const clearDetail = useCallback(() => setStack([]), []);
  const closeForm = useCallback(() => { setForm(null); setFormErr(''); setSubmitting(false); }, []);

  const refreshDetail = useCallback(() => {
    setStack((s) => {
      if (!s.length) return s;
      const top = s[s.length - 1];
      fetchDetail(top.type, top.id);
      // Fiche projet : le bilan analytique se relit aussi (facture ajoutée, bilan indisponible…)
      if (top.type === 'project') inject(fetchJS('/api/app-project-bilan.php?id=' + top.id, '__akbilan'));
      const cp = s.slice();
      cp[cp.length - 1] = { ...top, loading: true };
      return cp;
    });
  }, [fetchDetail, inject]);

  // --- Formulaires natifs (création) ---------------------------------
  const CREATE_ENDPOINTS = {
    member:  '/api/app-create-member.php',
    client:  '/api/app-create-client.php',
    invoice: '/api/app-create-invoice.php',
    quote:   '/api/app-create-quote.php',
    project: '/api/app-create-project.php',
    expense: '/api/app-create-expense.php',
    payment:  '/api/app-create-cotisation-payment.php',
    campaign: '/api/app-create-campaign.php',
    event:   '/api/app-create-event.php',
    grant:   '/api/app-create-grant.php',
  };

  const openForm = useCallback((type, preId = 0, editData = null) => {
    setQuickOpen(false);
    // Un paiement ouvert depuis une fiche campagne garde la fiche dessous : fermer le
    // formulaire (ou revenir en arrière) ramène sur la campagne, pas sur la liste.
    // Idem pour la modification d'un client : sa fiche reste dessous et se recharge après l'envoi.
    if (!(type === 'payment' && preId) && !(type === 'client' && editData)) clearDetail();
    setWebMode(false);
    setFormErr('');
    setForm({ type, edit: editData });
    inject(FETCH_CSRF_JS);
    if (type === 'invoice' || type === 'quote') inject(fetchJS('/api/app-clients.php', '__akpick'));
    // Délai de paiement par défaut de l'association (default_due_days de la liste des factures)
    if (type === 'invoice' && !editData && !invoices) inject(FETCH_INVOICES_JS);
    if (type === 'project') { inject(fetchJS('/api/app-folders.php', '__akfolders')); inject(fetchJS('/api/app-members.php', '__akprojmembers')); }
    if (type === 'payment') {
      setPaymentCampaign(preId || 0);   // ouvert depuis une fiche campagne : elle est pré-sélectionnée
      inject(fetchJS('/api/app-cotisations.php', '__akpickcampaigns'));
      inject(fetchJS('/api/app-members.php', '__akpickmembers'));
    }
    if (type === 'event' || type === 'grant') { inject(fetchJS('/api/app-projects.php', '__akpickprojects')); }
    if (type === 'expense') {
      setScanData(null);
      setScanning(false);
      setExpenseProject(preId || 0);
      if (!projects) inject(FETCH_PROJECTS_JS);
    }
  }, [inject, clearDetail, projects, invoices]);

  // Capture/sélection d'une photo + envoi à l'IA (scan de facture)
  const runScan = useCallback(async (source, projectId) => {
    try {
      const opts = { mediaTypes: ['images'], base64: true, quality: 0.5 };
      let res;
      if (source === 'camera') {
        const perm = await ImagePicker.requestCameraPermissionsAsync();
        if (!perm.granted) { setFormErr('Autorisez l\'appareil photo pour scanner.'); return; }
        res = await ImagePicker.launchCameraAsync(opts);
      } else {
        const perm = await ImagePicker.requestMediaLibraryPermissionsAsync();
        if (!perm.granted) { setFormErr('Autorisez l\'accès aux photos pour scanner.'); return; }
        res = await ImagePicker.launchImageLibraryAsync(opts);
      }
      if (res.canceled || !res.assets || !res.assets[0] || !res.assets[0].base64) return;
      if (!csrf) { setFormErr('Session en préparation, réessayez.'); inject(FETCH_CSRF_JS); return; }
      setScanning(true);
      setFormErr('');
      // MIME réel (une image galerie PNG/HEIC ne doit pas être étiquetée JPEG)
      const asset = res.assets[0];
      const scanMime = (asset.mimeType && /^image\//.test(asset.mimeType)) ? asset.mimeType : 'image/jpeg';
      inject(scanJS(asset.base64, scanMime, projectId, csrf));
    } catch (e) {
      setScanning(false);
      setFormErr('Impossible d\'ouvrir la caméra / photothèque.');
    }
  }, [csrf, inject]);

  const pickAndScan = useCallback((projectId) => {
    Alert.alert('Scanner une facture', 'Choisissez la source de la photo', [
      { text: 'Prendre une photo', onPress: () => runScan('camera', projectId) },
      { text: 'Galerie', onPress: () => runScan('library', projectId) },
      { text: 'Annuler', style: 'cancel' },
    ]);
  }, [runScan]);

  const onAddExpense = useCallback((projectId) => { openForm('expense', projectId); }, [openForm]);

  // --- Actions natives sur une fiche (envoi, encaissement, conversion, étapes) ---
  // `busy` porte l'action en cours (ou l'id de la ligne) pour l'indicateur de chargement.
  const runAction = useCallback((endpoint, payload, busyKey) => {
    if (!csrf) { Alert.alert('Un instant', 'Session en préparation, réessayez dans un instant.'); inject(FETCH_CSRF_JS); return; }
    setActBusy(busyKey);
    inject(postJS(endpoint, { ...payload, csrf }, '__akact'));
    // Filet de sécurité : si la réponse n'arrive jamais (WebView rechargée en plein vol),
    // le bouton se débloque au lieu de rester en chargement indéfiniment.
    if (actTimer.current) clearTimeout(actTimer.current);
    actTimer.current = setTimeout(() => {
      actTimer.current = null;
      if (actBusyRef.current === null) return;   // effet de bord hors updater (updater = fonction pure)
      setActBusy(null);
      Alert.alert('Action interrompue', 'Aucune réponse du serveur. Vérifie ta connexion et réessaie.');
    }, 20000);
  }, [csrf, inject]);

  // --- Écrans du menu « Plus » (natifs) ------------------------------
  const fetchEvents = useCallback(() => { setEventsLoading(true); inject(fetchJS('/api/app-events.php', '__akevents')); }, [inject]);
  // Suite de l'agenda quand le serveur tronque la liste (has_more → ?from=next_from)
  const fetchEventsMore = useCallback((from) => {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(String(from || ''))) return;
    setEventsMoreLoading(true);
    inject(fetchJS('/api/app-events.php?from=' + from, '__akeventsmore'));
  }, [inject]);
  // Factures suivantes (pagination ?p= de app-invoices.php)
  const fetchInvoicesMore = useCallback(() => {
    const next = (invoices && Number(invoices.page) > 0 ? Number(invoices.page) : 1) + 1;
    setInvMoreLoading(true);
    inject(fetchJS('/api/app-invoices.php?p=' + next, '__akinvmore'));
  }, [inject, invoices]);
  const mailUrl = (v, p) => ('/api/app-mail.php?view=' + encodeURIComponent(v.view) + '&cat=' + encodeURIComponent(v.cat || '')
    + '&q=' + encodeURIComponent(v.q || '') + '&p=' + p).replace(/'/g, '%27');
  const fetchMail = useCallback((v, p) => {
    const page = p || 1; mailPage.current = page; mailAppend.current = page > 1;
    setMailLoading(true); inject(fetchJS(mailUrl(v, page), '__akmail'));
  }, [inject]); // eslint-disable-line
  const fetchMailThread = useCallback((id) => { setMailThreadLoading(true); inject(fetchJS('/api/app-mail.php?thread=' + (+id), '__akmailthread')); }, [inject]);
  const mailAct = useCallback((kind, payload) => {
    if (!csrf) { inject(FETCH_CSRF_JS); Alert.alert('Un instant', 'Session en préparation, réessayez dans un instant.'); return; }
    mailActKind.current = kind; setMailBusy(kind);
    inject(postJS('/boite-mail-action', { ...payload, csrf_token: csrf }, '__akmailact'));
  }, [csrf, inject]);
  const mailSetView = useCallback((key) => {
    const v = key.indexOf('cat:') === 0 ? { view: 'cat', cat: key.slice(4), q: mailView.q } : { view: key, cat: '', q: mailView.q };
    setMailView(v); fetchMail(v, 1);
  }, [mailView, fetchMail]);
  const mailSearch = useCallback((q) => { const v = { ...mailView, q }; setMailView(v); fetchMail(v, 1); }, [mailView, fetchMail]);
  const mailOpen = useCallback((t) => {
    setMailOpenId(t.id); setMailThread(null); setMailDraft(null); fetchMailThread(t.id);
    setMail((m) => m ? { ...m, threads: (m.threads || []).map((x) => x.id === t.id ? { ...x, unread: false } : x) } : m);
    if (t.unread) setKpi((k) => k ? { ...k, mail_unread: Math.max(0, (k.mail_unread || 0) - 1) } : k);
  }, [fetchMailThread]);
  const mailClose = useCallback(() => { setMailOpenId(null); setMailThread(null); fetchMail(mailView, 1); }, [mailView, fetchMail]);

  const fetchChannels = useCallback(() => { setChannelsLoading(true); inject(fetchJS('/api/app-channels.php', '__akchannels')); }, [inject]);
  const fetchSubInv = useCallback(() => { setSubInvLoading(true); inject(fetchJS('/api/app-subscription-invoices.php', '__aksubinv')); }, [inject]);
  const fetchChanMsgs = useCallback((chId) => { setChanLoading(true); inject(fetchJS('/api/app-channel-messages.php?channel_id=' + chId, '__akchanmsgs')); }, [inject]);
  const fetchQuotes = useCallback(() => { setQuotesLoading(true); inject(fetchJS('/api/app-quotes.php', '__akquotes')); }, [inject]);
  const fetchStats = useCallback(() => { setStatsLoading(true); inject(fetchJS('/api/app-stats.php', '__akstats')); }, [inject]);
  const fetchNotifs = useCallback(() => { setNotifsLoading(true); inject(fetchJS('/api/app-notifications.php', '__aknotifs')); }, [inject]);
  const fetchFounder = useCallback(() => { setFounderLoading(true); inject(fetchJS('/api/app-founder.php', '__akfounder')); }, [inject]);
  const fetchFdOrgs = useCallback((filter) => {
    setFdOrgsLoading(true);
    inject(fetchJS('/api/app-founder-orgs.php?filter=' + encodeURIComponent(filter || 'all'), '__akfdorgs'));
  }, [inject]);
  const openFdOrgs = useCallback((filter) => {
    const f = filter || 'all';
    notifReturn.current = null;
    setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null);
    setFdOrgs(null); setFdOrgsFilter(f); setMenuScreen('fdorgs'); fetchFdOrgs(f);
  }, [clearDetail, closeForm, fetchFdOrgs]);
  const doFounderAction = useCallback((orgId, action, extra) => {
    if (!csrf) { inject(FETCH_CSRF_JS); return; }
    setFdBusyId(orgId);
    inject(postJS('/api/app-founder-action.php', { ...(extra || {}), org_id: orgId, action, csrf }, '__akfdaction'));
  }, [csrf, inject]);
  const fetchFdOrgDetail = useCallback((id) => { setFdOrgDetailLoading(true); inject(fetchJS('/api/app-founder-org-detail.php?id=' + id, '__akfdorgdet')); }, [inject]);
  const openFdOrgDetail = useCallback((id) => {
    orgFromThread.current = 0;
    setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null);
    fdOrgDetailIdRef.current = id; setFdOrgDetail(null); setMenuScreen('fdorgdetail'); fetchFdOrgDetail(id);
  }, [clearDetail, closeForm, fetchFdOrgDetail]);
  const doOrgEdit = useCallback((payload) => {
    if (!csrf) { inject(FETCH_CSRF_JS); return; }
    setFdOrgEditBusy(true);
    inject(postJS('/api/app-founder-action.php', { ...payload, csrf }, '__akfdorgedit'));
  }, [csrf, inject]);
  // Fondateur : gestion des plans tarifaires
  const fetchFdPlansM = useCallback(() => { setFdPlansMLoading(true); inject(fetchJS('/api/app-founder-plans.php', '__akfdplansm')); }, [inject]);
  const openFdPlansM = useCallback(() => { setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null); setFdPlansM(null); setMenuScreen('fdplans'); fetchFdPlansM(); }, [clearDetail, closeForm, fetchFdPlansM]);
  const doPlanSave = useCallback((payload, cb) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } fdPlanCloseRef.current = cb || null; setFdPlansMBusy(true); inject(postJS('/api/app-founder-plans.php', { ...payload, csrf }, '__akfdplanact')); }, [csrf, inject]);
  const doPlanDelete = useCallback((id, cb) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } fdPlanCloseRef.current = cb || null; setFdPlansMBusy(true); inject(postJS('/api/app-founder-plans.php', { action: 'delete', plan_id: id, csrf }, '__akfdplanact')); }, [csrf, inject]);
  // Fondateur : projets globaux + activité (lecture seule)
  const fetchFdProjects = useCallback((f) => {
    setFdProjectsLoading(true);
    // Filtre à plusieurs statuts (« En cours » = active + warning) : une lecture par statut, fusionnées
    const flt = FC_PROJ_FILTERS.find((x) => x.key === (f || ''));
    if (flt && flt.statuses) inject(fetchMergedJS(flt.statuses.map((s) => '/api/app-founder-projects.php?status=' + encodeURIComponent(s)), '__akfdproj', 'projects'));
    else inject(fetchJS('/api/app-founder-projects.php?status=' + encodeURIComponent(f || ''), '__akfdproj'));
  }, [inject]);
  const openFdProjects = useCallback(() => { setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null); setFdProjects(null); setFdProjFilter(''); setMenuScreen('fdprojects'); fetchFdProjects(''); }, [clearDetail, closeForm, fetchFdProjects]);
  const fetchFdActivity = useCallback(() => { setFdActivityLoading(true); inject(fetchJS('/api/app-founder-activity.php', '__akfdactiv')); }, [inject]);
  const openFdActivity = useCallback(() => { setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null); setFdActivity(null); setMenuScreen('fdactivity'); fetchFdActivity(); }, [clearDetail, closeForm, fetchFdActivity]);
  const fetchFdSettings = useCallback(() => { setFdSettingsLoading(true); inject(fetchJS('/api/app-founder-settings.php', '__akfdset')); }, [inject]);
  const openFdSettings = useCallback(() => { setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null); setFdSettings(null); setMenuScreen('fdsettings'); fetchFdSettings(); }, [clearDetail, closeForm, fetchFdSettings]);
  const doSaveSettings = useCallback((payload) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } setFdSettingsBusy(true); inject(postJS('/api/app-founder-settings.php', { ...payload, csrf }, '__akfdsetsave')); }, [csrf, inject]);
  // Fondateur : prospection
  const fetchFdProspects = useCallback(() => { setFdProspectsLoading(true); inject(fetchJS('/api/app-founder-prospects.php', '__akfdpros')); }, [inject]);
  const openFdProspects = useCallback(() => { setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null); setFdProspects(null); setMenuScreen('fdprospects'); fetchFdProspects(); }, [clearDetail, closeForm, fetchFdProspects]);
  const doProspectImport = useCallback((text, type, cb) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } fdProspectCloseRef.current = cb || null; setFdProspectsBusy(true); inject(postJS('/api/app-founder-prospects.php', { action: 'import', text, type, csrf }, '__akfdprosact')); }, [csrf, inject]);
  const doProspectQueue = useCallback(() => { if (!csrf) { inject(FETCH_CSRF_JS); return; } inject(postJS('/api/app-founder-prospects.php', { action: 'queue', csrf }, '__akfdprosact')); }, [csrf, inject]);
  const doProspectStatus = useCallback((id, status) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } inject(postJS('/api/app-founder-prospects.php', { action: 'status', id, status, csrf }, '__akfdprosact')); }, [csrf, inject]);
  const doProspectDelete = useCallback((id) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } inject(postJS('/api/app-founder-prospects.php', { action: 'delete', id, csrf }, '__akfdprosact')); }, [csrf, inject]);

  // --- Annuaire national des associations (Fondateur) ---
  const fetchFdDir = useCallback((params) => {
    setFdDirLoading(true);
    const qs = params && Object.keys(params).length
      ? '?' + Object.entries(params).map(([k, v]) => k + '=' + encodeURIComponent(v)).join('&')
      : '';
    inject(fetchJS('/api/app-founder-directory.php' + qs, '__akfddir'));
  }, [inject]);
  const openFdDirectory = useCallback(() => {
    setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null);
    setFdDir(null); setFdDirNav({ region: '', dept: '', dept_name: '', category: '', page: 1 });
    setMenuScreen('fddir'); fetchFdDir({});
  }, [clearDetail, closeForm, fetchFdDir]);
  const dirOpenRegion = useCallback((region) => { setFdDirNav({ region, dept: '', dept_name: '', category: '', page: 1 }); setFdDir(null); fetchFdDir({ region }); }, [fetchFdDir]);
  const dirOpenDept = useCallback((dept, dept_name, category) => { setFdDirNav((n) => ({ ...n, dept, dept_name, category: category || '', page: 1 })); setFdDir(null); fetchFdDir({ dept, category: category || '', page: 1 }); }, [fetchFdDir]);
  const dirBackRoot = useCallback(() => { setFdDirNav({ region: '', dept: '', dept_name: '', category: '', page: 1 }); setFdDir(null); fetchFdDir({}); }, [fetchFdDir]);
  const dirBackRegion = useCallback(() => { setFdDirNav((n) => ({ ...n, dept: '', dept_name: '', category: '', page: 1 })); setFdDir(null); fetchFdDir({ region: fdDirNav.region }); }, [fetchFdDir, fdDirNav.region]);
  const doDirSetEmail = useCallback((id, email) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } setFdDirBusy(true); inject(postJS('/api/app-founder-directory.php', { action: 'set_email', id, email, csrf }, '__akfddiract')); }, [csrf, inject]);
  const doDirToProspect = useCallback((id) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } setFdDirBusy(true); inject(postJS('/api/app-founder-directory.php', { action: 'to_prospect', id, csrf }, '__akfddiract')); }, [csrf, inject]);
  // Fondateur : pages natives dédiées (paiements, stats, blog, support)
  const fetchFdBilling = useCallback((filter) => { setFdBillingLoading(true); inject(fetchJS('/api/app-founder-billing.php?filter=' + encodeURIComponent(filter || 'all'), '__akfdbill')); }, [inject]);
  const openFdBilling = useCallback((filter) => { const f = filter || 'all'; setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null); setFdBilling(null); setFdBillingFilter(f); setMenuScreen('fdbilling'); fetchFdBilling(f); }, [clearDetail, closeForm, fetchFdBilling]);
  const doFounderPay = useCallback((invId) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } setFdBillBusy(invId); inject(postJS('/api/app-founder-billing-action.php', { invoice_id: invId, action: 'mark_paid', csrf }, '__akfdpay')); }, [csrf, inject]);
  const fetchFdStats = useCallback(() => { setFdStatsLoading(true); inject(fetchJS('/api/app-founder-stats.php', '__akfdstats')); }, [inject]);
  const openFdStats = useCallback(() => { setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null); setFdStats(null); setMenuScreen('fdstats'); fetchFdStats(); }, [clearDetail, closeForm, fetchFdStats]);
  const fetchFdBlog = useCallback((filter) => { setFdBlogLoading(true); inject(fetchJS('/api/app-founder-blog.php?filter=' + encodeURIComponent(filter || 'all'), '__akfdblog')); }, [inject]);
  const openFdBlog = useCallback(() => { setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null); setFdBlog(null); setBlogGenMsg(null); setFdBlogFilter('all'); setMenuScreen('fdblog'); fetchFdBlog('all'); }, [clearDetail, closeForm, fetchFdBlog]);
  const doBlogGenerate = useCallback((payload) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } setBlogGenBusy(true); setBlogGenMsg(null); inject(postJS('/api/app-founder-blog-generate.php', { ...payload, csrf }, '__akfdbloggen')); }, [csrf, inject]);
  const doBlogBulk = useCallback((payload) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } setBlogGenBusy(true); setBlogGenMsg(null); inject(postJS('/api/app-founder-blog-bulk.php', { ...payload, csrf }, '__akfdblogbulk')); }, [csrf, inject]);
  const doBlogProgram = useCallback((payload) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } setBlogTopicBusy(true); inject(postJS('/api/app-founder-blog-topic.php', { action: 'add', ...payload, csrf }, '__akfdblogtopic')); }, [csrf, inject]);
  const doBlogDeleteTopic = useCallback((id) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } inject(postJS('/api/app-founder-blog-topic.php', { action: 'delete', id, csrf }, '__akfdblogtopic')); }, [csrf, inject]);
  const fetchFdSupport = useCallback((filter) => { setFdSupportLoading(true); inject(fetchJS('/api/app-founder-support.php?filter=' + encodeURIComponent(filter || 'open'), '__akfdsup')); }, [inject]);
  const openFdSupport = useCallback((filter) => { const f = filter || 'open'; notifReturn.current = null; setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null); setFdSupport(null); setFdSupportFilter(f); setMenuScreen('fdsupport'); fetchFdSupport(f); }, [clearDetail, closeForm, fetchFdSupport]);
  const fetchFdThread = useCallback((id) => { setFdTicketLoading(true); inject(fetchJS('/api/app-founder-support-thread.php?id=' + id, '__akfdthread')); }, [inject]);
  const openFdThread = useCallback((ticket) => { setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setFdTicket(null); setMenuScreen('fdthread'); fetchFdThread(ticket.id); }, [clearDetail, closeForm, fetchFdThread]);
  const doSupportReply = useCallback((ticketId, body) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } setFdReplyBusy(true); inject(postJS('/api/app-founder-support-reply.php', { ticket_id: ticketId, body, csrf }, '__akfdreply')); }, [csrf, inject]);
  const fetchFdPlans = useCallback(() => { inject(fetchJS('/api/app-founder-create-org.php', '__akfdplans')); }, [inject]);
  const openFdCreateOrg = useCallback(() => { setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null); setFdCreateResult(null); setFdCreateErr(''); setMenuScreen('fdcreateorg'); if (!fdPlans) fetchFdPlans(); }, [clearDetail, closeForm, fetchFdPlans, fdPlans]);
  const doCreateOrg = useCallback((payload) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } setFdCreateBusy(true); setFdCreateErr(''); inject(postJS('/api/app-founder-create-org.php', { ...payload, csrf }, '__akfdcreate')); }, [csrf, inject]);
  const fetchFdContacts = useCallback(() => { setFdContactsLoading(true); inject(fetchJS('/api/app-founder-contacts.php', '__akfdcontacts')); }, [inject]);
  const openFdContacts = useCallback(() => { notifReturn.current = null; setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null); setFdContacts(null); setMenuScreen('fdcontacts'); fetchFdContacts(); }, [clearDetail, closeForm, fetchFdContacts]);
  const fetchFdCtcThread = useCallback((id) => { setFdCtcThreadLoading(true); inject(fetchJS('/api/app-founder-contact-thread.php?id=' + id, '__akfdctcthread')); }, [inject]);
  const openFdCtcThread = useCallback((contact) => { setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setFdCtcThread(null); setMenuScreen('fdctcthread'); fetchFdCtcThread(contact.id); }, [clearDetail, closeForm, fetchFdCtcThread]);
  const doContactReply = useCallback((contactId, body) => { if (!csrf) { inject(FETCH_CSRF_JS); return; } setFdCtcReplyBusy(true); inject(postJS('/api/app-founder-contact-reply.php', { contact_id: contactId, body, csrf }, '__akfdctcreply')); }, [csrf, inject]);
  const fetchCoti = useCallback(() => { setCotiLoading(true); inject(fetchJS('/api/app-cotisations.php', '__akcoti')); }, [inject]);
  const fetchGrants = useCallback(() => { setGrantsLoading(true); inject(fetchJS('/api/app-grants.php', '__akgrants')); }, [inject]);
  const fetchDash = useCallback(() => { setDashLoading(true); inject(fetchJS('/api/app-dashboard-full.php', '__akdash')); }, [inject]);
  const fetchOrgSettings = useCallback(() => { inject(fetchJS('/api/app-org-settings.php', '__akorgset')); }, [inject]);
  const saveOrgSettings = useCallback((f) => {
    if (!csrf) { setOrgErr('Session en préparation, réessayez.'); inject(FETCH_CSRF_JS); return; }
    setOrgErr(''); setOrgDone(''); setOrgBusy(true);
    inject(postJS('/api/app-update-org.php', { ...f, csrf }, '__akorgsaved'));
  }, [csrf, inject]);
  const changePassword = useCallback((f) => {
    if (!csrf) { setPwErr('Session en préparation, réessayez.'); inject(FETCH_CSRF_JS); return; }
    setPwErr(''); setPwDone(''); setPwBusy(true);
    pwSentRef.current = String((f && f.new_password) || '');
    inject(postJS('/api/app-change-password.php', { ...f, csrf }, '__akpwsaved'));
  }, [csrf, inject]);

  // Identifiants mémorisés pour Face ID (SecureStore ak_email / ak_pass) : ils suivent un
  // changement de mot de passe ou d'e-mail fait dans l'app. Sinon la connexion automatique
  // suivante envoie les anciens (« Email ou mot de passe incorrect. », un échec de plus
  // au compteur anti-force brute). Seulement s'ils sont ceux de ce compte (fromEmail).
  const followCreds = useCallback(async (fromEmail, patch) => {
    try {
      const em = await SecureStore.getItemAsync('ak_email');
      const pw = await SecureStore.getItemAsync('ak_pass');
      if (!em || !pw) return;   // rien de mémorisé sur cet appareil
      if (fromEmail && String(em).trim().toLowerCase() !== String(fromEmail).trim().toLowerCase()) return;
      if (onSaveCreds) await onSaveCreds({ email: patch.email || em, password: patch.password || pw });
    } catch (e) {}
  }, [onSaveCreds]);
  const fetchAssemblies = useCallback(() => { setSecLoading(true); inject(fetchJS('/api/app-assemblies.php', '__akassemblies')); }, [inject]);
  const fetchAttendance = useCallback(() => { setSecLoading(true); inject(fetchJS('/api/app-attendance.php', '__akattendance')); }, [inject]);
  const fetchBroadcasts = useCallback(() => { setSecLoading(true); inject(fetchJS('/api/app-broadcasts.php', '__akbroadcasts')); }, [inject]);
  const fetchTickets = useCallback(() => { setSecLoading(true); inject(fetchJS('/api/app-tickets.php', '__aktickets')); }, [inject]);
  // Support de l'association : le fil d'un ticket (lecture, réponse) et la création se font sur
  // les pages du site, comme sur ordinateur. Ouvrir le fil marque les réponses du support comme
  // lues (support-ticket.php) ; au retour, la liste et le badge Support sont relus.
  const openSupportWeb = useCallback((path, ticket) => {
    if (ticket && ticket.unread) {
      setTickets((d) => (d && Array.isArray(d.items)) ? { ...d, items: d.items.map((x) => x.id === ticket.id ? { ...x, unread: false } : x) } : d);
      setKpi((k) => (k && k.support_unread > 0) ? { ...k, support_unread: k.support_unread - 1 } : k);
    }
    clearDetail(); closeForm(); setOpenChannel(null); setMenuScreen(null); setWebMode(true);
    webReturnRef.current = 'tickets';
    inject(gotoJS(path));
  }, [clearDetail, closeForm, inject]);
  const fetchCoach = useCallback(() => { setSecLoading(true); inject(fetchJS('/api/app-coach.php', '__akcoach')); }, [inject]);
  const fetchAccount = useCallback(() => { inject(fetchJS('/api/app-account.php', '__akaccount')); }, [inject]);

  const openMenuScreen = useCallback((screen) => {
    notifReturn.current = null;   // navigation ordinaire : plus de retour vers la liste des notifications
    setActive('menu'); setWebMode(false); clearDetail(); closeForm(); setOpenChannel(null); setMenuScreen(screen);
    if (screen === 'agenda') fetchEvents();
    else if (screen === 'messages') { setChannels(null); fetchChannels(); }
    else if (screen === 'mail') { setMail(null); setMailOpenId(null); setMailThread(null); fetchMail(mailView, 1); inject(FETCH_CSRF_JS); }
    else if (screen === 'subinvoices') fetchSubInv();
    else if (screen === 'devis') fetchQuotes();
    else if (screen === 'stats') fetchStats();
    else if (screen === 'notifications') { fetchNotifs(); inject(FETCH_CSRF_JS); }
    else if (screen === 'founder') { setFounderData(null); fetchFounder(); }
    else if (screen === 'cotisations') fetchCoti();
    else if (screen === 'subventions') fetchGrants();
    else if (screen === 'dashboard') fetchDash();
    else if (screen === 'organization') { setOrgErr(''); setOrgDone(''); setOrgSettings(null); fetchOrgSettings(); inject(FETCH_CSRF_JS); }
    else if (screen === 'security') { setPwErr(''); setPwDone(''); inject(FETCH_CSRF_JS); }
    else if (screen === 'members') { setPeople(null); fetchPeople(false); }
    else if (screen === 'clients') { setPeople(null); fetchPeople(true); }
    else if (screen === 'assemblies') fetchAssemblies();
    else if (screen === 'attendance') fetchAttendance();
    else if (screen === 'broadcasts') fetchBroadcasts();
    else if (screen === 'tickets') fetchTickets();
    else if (screen === 'coach') fetchCoach();
    else if (screen === 'settings') { setSettingsErr(''); setAccount(null); fetchAccount(); inject(FETCH_CSRF_JS); }
  }, [clearDetail, closeForm, fetchEvents, fetchChannels, fetchSubInv, fetchQuotes, fetchStats, fetchNotifs, fetchFounder, fetchCoti, fetchGrants, fetchDash, fetchOrgSettings, fetchPeople, fetchAssemblies, fetchAttendance, fetchBroadcasts, fetchTickets, fetchCoach, fetchAccount, fetchMail, mailView, inject]);

  // Rechargement dû à une mise à jour OTA : une fois la session reprise, on rouvre l'onglet (et
  // l'écran du menu) où se trouvait l'utilisateur. Une seule fois.
  const navRestored = useRef(false);
  useEffect(() => {
    if (!authed || navRestored.current || !restoreNav) return;
    navRestored.current = true;
    const t = restoreNav.tab;
    if (t === 'menu' && restoreNav.menuScreen) openMenuScreen(restoreNav.menuScreen);
    else if (t === 'menu') { setActive('menu'); setMenuScreen(null); }
    else if (t === 'projets' || t === 'factures' || t === 'people') { setMenuScreen(null); setActive(t); }
  }, [authed, restoreNav, openMenuScreen]);

  // Retour d'une page du site ouverte depuis un écran natif (fil d'un ticket support) : on
  // revient sur cet écran, relu, et l'accueil (badge Support) est relu lui aussi.
  const leaveWebReturn = useCallback(() => {
    const s = webReturnRef.current;
    webReturnRef.current = null;
    if (!s) return false;
    openMenuScreen(s);
    fetchKpis(true);
    // Retour de la lecture des CGU demandée à l'envoi d'un message : le canal se rouvre et la
    // demande d'acceptation revient, avec le message en attente
    const pend = cguResumeRef.current;
    cguResumeRef.current = null;
    if (s === 'messages' && pend && pend.channel && cguFnRef.current) {
      cguFnRef.current.openChannel(pend.channel);
      setTimeout(() => { if (cguFnRef.current) cguFnRef.current.ask(pend); }, 400);
    }
    return true;
  }, [openMenuScreen, fetchKpis]);
  // Toute autre sortie du mode web (onglet, déconnexion…) oublie l'écran de retour
  useEffect(() => { if (!webMode) { webReturnRef.current = null; cguResumeRef.current = null; } }, [webMode]);

  const onFounderTile = useCallback((key, filter) => {
    if (key === 'associations') openFdOrgs(filter || 'all');
    else if (key === 'create') openFdCreateOrg();
    else if (key === 'billing') openFdBilling(filter || 'all');
    else if (key === 'plans') openFdPlansM();
    else if (key === 'projects') openFdProjects();
    else if (key === 'activity') openFdActivity();
    else if (key === 'settings') openFdSettings();
    else if (key === 'prospects') openFdProspects();
    else if (key === 'annuaire') openFdDirectory();
    else if (key === 'support') openFdSupport('open');
    else if (key === 'stats') openFdStats();
    else if (key === 'blog') openFdBlog();
    else if (key === 'contacts') openFdContacts();
  }, [openFdOrgs, openFdCreateOrg, openFdBilling, openFdPlansM, openFdProjects, openFdActivity, openFdSettings, openFdProspects, openFdSupport, openFdStats, openFdBlog, openFdContacts]);

  const onAnalyzeInvoices = useCallback(() => { setInvAILoading(true); inject(fetchJS('/api/app-invoices-ai.php', '__akinvai')); }, [inject]);
  const onCockpit = useCallback(() => { setStatsCockpitLoading(true); inject(fetchJS('/api/app-stats-ai.php', '__akstatsai')); }, [inject]);
  const backToHub = useCallback(() => { clearDetail(); closeForm(); setWebMode(false); setActive('menu'); setMenuScreen(null); }, [clearDetail, closeForm]);

  const openChannelFn = useCallback((c) => {
    setOpenChannel(c); setChanMsgs(null); fetchChanMsgs(c.id);
    // Ouvrir un canal solde les notifications de CE canal seulement (channel_id) ; les badges
    // reviennent de la réponse (__aknotifread), qui a les vrais compteurs. type 'message' ne sert
    // qu'à un ancien serveur sans channel_id (le serveur actuel lit channel_id en priorité).
    setChannels((d) => (d && Array.isArray(d.channels)) ? { ...d, channels: d.channels.map((x) => x.id === c.id ? { ...x, unread: false } : x) } : d);
    if (csrf) inject(postJS('/api/app-notif-read.php', { channel_id: c.id, type: 'message', csrf }, '__aknotifread'));
  }, [fetchChanMsgs, csrf, inject]);

  // --- Notifications : une cible → son écran (liste, notification push, « Ouvrir » de la fiche) ---
  // La cible vient du serveur (target, notification-targets.php : mêmes règles pour la liste et les
  // push) ; à défaut (serveur ou push d'avant la mise à jour), du lien (notifLinkTarget). Depuis la
  // liste, l'écran ouvert y ramène (notifReturn). Un écran du cockpit n'est jamais proposé à un compte
  // qui n'est ni Fondateur ni super-admin (le serveur ne lui en donne pas ; ses API refusent aussi).
  const backToNotifs = useCallback(() => { openMenuScreen('notifications'); }, [openMenuScreen]);
  const fromNotifs = (screen, id) => {
    const r = notifReturn.current;
    return !!r && r.screen === screen && (!r.id || !id || r.id === id);
  };
  // Fiche native de la notification : titre et texte entiers, date, « Ouvrir » (NativeNotifDetail)
  const showNotifDetail = useCallback((n) => {
    clearDetail(); closeForm(); setOpenChannel(null); setWebMode(false); setActive('menu');
    setNotifDetail(n); setMenuScreen('notifdetail');
  }, [clearDetail, closeForm]);
  // Page du site dans l'appli ; depuis la liste, « Retour » y revient (leaveWebReturn)
  const openNotifWeb = useCallback((path, back) => {
    if (/^https?:\/\//i.test(path) && !isAssokitUrl(path)) { Linking.openURL(path).catch(() => {}); return; }
    clearDetail(); closeForm(); setOpenChannel(null); setMenuScreen(null); setWebMode(true);
    webReturnRef.current = back ? 'notifications' : null;
    inject(gotoJS(String(path).replace(/^https?:\/\/(www\.)?assokit\.fr/i, '') || '/dashboard'));
  }, [clearDetail, closeForm, inject]);

  // from : 'list' (liste ou fiche de la notification : Retour = la liste) | 'push'. false : cible inconnue.
  const openNotifTarget = useCallback((t, from) => {
    if (!t || typeof t !== 'object') return false;
    const back = from === 'list';
    const mark = (screen, id) => { if (back) notifReturn.current = { screen, id: id || 0 }; };
    // Fiche native par-dessus la liste (son Retour y ramène) ; depuis une push, par-dessus l'onglet
    const pushOver = (type, id, tab) => {
      clearDetail(); closeForm(); setOpenChannel(null); setWebMode(false);
      if (back) { setActive('menu'); setMenuScreen('notifications'); } else { setMenuScreen(null); setActive(tab); }
      pushDetail(type, id);
    };
    switch (t.screen) {
      case 'fdorgs':
        if (t.org_id) { openFdOrgDetail(Number(t.org_id)); mark('fdorgdetail', Number(t.org_id)); } else { openFdOrgs('all'); mark('fdorgs'); }
        return true;
      case 'fdsupport':
        if (t.ticket_id) { openFdThread({ id: Number(t.ticket_id) }); mark('fdthread', Number(t.ticket_id)); } else { openFdSupport('open'); mark('fdsupport'); }
        return true;
      case 'fdcontacts':
        if (t.contact_id) { openFdCtcThread({ id: Number(t.contact_id) }); mark('fdctcthread', Number(t.contact_id)); } else { openFdContacts(); mark('fdcontacts'); }
        return true;
      case 'founder': openMenuScreen('founder'); return true;
      case 'project': if (!t.project_id) return false; pushOver('project', Number(t.project_id), 'projets'); return true;
      case 'item': if (!t.kind || !t.id) return false; pushOver(String(t.kind), Number(t.id), 'menu'); return true;
      case 'channel':
        // Conversation du canal ; nom inconnu (lien seul) : ouverte dès la liste des canaux reçue (__akchannels)
        openMenuScreen('messages'); mark('messages');
        if (t.channel_id && t.name) { pendingChan.current = null; openChannelFn({ id: Number(t.channel_id), name: String(t.name), slug: String(t.slug || '') }); }
        else pendingChan.current = { slug: String(t.slug || ''), id: Number(t.channel_id) || 0 };
        return true;
      case 'messages': openMenuScreen('messages'); mark('messages'); return true;
      case 'notifications': openMenuScreen('notifications'); return true;
      case 'menu': if (!t.menu) return false; openMenuScreen(String(t.menu)); mark(String(t.menu)); return true;
      case 'tab': clearDetail(); closeForm(); setOpenChannel(null); setMenuScreen(null); setWebMode(false); setActive(String(t.tab || 'accueil')); return true;
      case 'ticket':
        if (!t.ticket_id) return false;
        openSupportWeb('/support/ticket/' + Number(t.ticket_id));
        if (back) webReturnRef.current = 'notifications';
        return true;
      case 'web': if (!t.path) return false; openNotifWeb(String(t.path), back); return true;
      default: return false;
    }
  }, [openFdOrgDetail, openFdOrgs, openFdThread, openFdSupport, openFdCtcThread, openFdContacts, openMenuScreen, openChannelFn, openSupportWeb, openNotifWeb, pushDetail, clearDetail, closeForm]);

  // Une notification (liste ou push) : l'écran de sa cible, sinon sa fiche — jamais rien
  const openNotif = useCallback((n, from) => {
    if (!n) return;
    const k = kpiRef.current;
    const platform = !!(k && (k.is_founder || k.is_super_admin)) || n.source === 'platform';
    const t = n.target && typeof n.target === 'object' ? n.target : notifLinkTarget(n.link, platform);
    if (t && t.screen !== 'detail' && openNotifTarget(t, from)) return;
    showNotifDetail({ ...n, target: t });
  }, [openNotifTarget, showNotifDetail]);

  // Marquer lue (id « p<N> » d'une notification de la plateforme : reconnu par api/app-notif-read.php) ;
  // sans jeton CSRF encore : dès qu'il arrive
  const markNotifRead = useCallback((id) => {
    if (!id) return;
    if (csrf) inject(postJS('/api/app-notif-read.php', { id, csrf }, '__aknotifread'));
    else { pendingNotifRead.current = id; inject(FETCH_CSRF_JS); }
  }, [csrf, inject]);
  useEffect(() => {
    if (!csrf || !pendingNotifRead.current) return;
    const id = pendingNotifRead.current;
    pendingNotifRead.current = 0;
    inject(postJS('/api/app-notif-read.php', { id, csrf }, '__aknotifread'));
  }, [csrf, inject]);

  // Tap sur une notification push : le même routeur que la liste. Données (cron-push-notifications.php) :
  // url, notif_id (marquée lue ici) et target ; une push d'avant la mise à jour n'a que url (ou link).
  // Un seul abonnement : le routeur est lu par une référence (pushRouteRef) ; une réponse n'est traitée
  // qu'une fois (lastPushTap), même rendue de nouveau par getLastNotificationResponseAsync.
  const pushRouteRef = useRef(null);
  useEffect(() => {
    const consume = (resp) => {
      const req = resp && resp.notification && resp.notification.request;
      const content = (req && req.content) || {};
      const data = content.data || {};
      const ident = (req && req.identifier) || '';
      if (ident && ident === lastPushTap) return;
      if (ident) lastPushTap = ident;
      const target = data.target && typeof data.target === 'object' ? data.target : null;
      const link = String(data.link || data.url || '');
      if (!target && !link) return;
      // Le Fondateur n'atterrit plus sur son cockpit par-dessus l'écran de la notification
      founderInit.current = true;
      pendingPush.current = { id: Number(data.notif_id) || 0, link, target, title: String(content.title || ''), body: String(content.body || '') };
      if (pushRouteRef.current) pushRouteRef.current();
      try { if (Notifications.clearLastNotificationResponseAsync) Notifications.clearLastNotificationResponseAsync().catch(() => {}); } catch (e) {}
    };
    const sub = Notifications.addNotificationResponseReceivedListener(consume);
    // App demarree a froid par un tap sur notification :
    Notifications.getLastNotificationResponseAsync().then((r) => { if (r) consume(r); }).catch(() => {});
    return () => { try { sub.remove(); } catch (e) {} };
  }, []);

  // Push en attente : ouverte dès la session prête ; un lien du cockpit sans cible (push d'avant la
  // mise à jour) attend aussi l'accueil, qui dit si le compte est Fondateur
  const runPendingPush = useCallback(() => {
    const p = pendingPush.current;
    if (!p || !authed) return;
    if (!p.target && /^(https?:\/\/(www\.)?assokit\.fr)?\/super-admin/i.test(p.link) && !kpiRef.current) return;
    pendingPush.current = null;
    if (p.id) markNotifRead(p.id);
    openNotif({ id: p.id, source: 'user', link: p.link, target: p.target, title: p.title, body: p.body, icon: 'notifications', read: true }, 'push');
  }, [authed, markNotifRead, openNotif]);
  useEffect(() => { pushRouteRef.current = runPendingPush; }, [runPendingPush]);
  useEffect(() => { if (authed) runPendingPush(); }, [authed, kpi, runPendingPush]);

  // Lue : compteurs mis à jour tout de suite (la réponse __aknotifread apporte les vrais)
  const readNotif = useCallback((n) => {
    if (!n || n.read) return;
    const isPlatform = n.source === 'platform';
    setNotifs((prev) => prev ? { ...prev, unread: Math.max(0, (prev.unread || 0) - 1), platform_unread: isPlatform && prev.platform_unread > 0 ? prev.platform_unread - 1 : prev.platform_unread, items: (prev.items || []).map((it) => it.id === n.id ? { ...it, read: true } : it) } : prev);
    if (isPlatform) {
      // Notification de la plateforme : comptée dans notif_unread (et platform_unread) seulement
      setKpi((k) => k ? { ...k, notif_unread: Math.max(0, (k.notif_unread || 0) - 1), platform_unread: Math.max(0, (k.platform_unread || 0) - 1) } : k);
    } else {
      // Badge Messages (msg_unread) : notifications de message et de mention seulement, comme le serveur
      // (une inscription, le radar ou un projet ne le changent pas ; le badge Support compte les tickets)
      const isMsg = n.type ? (n.type === 'message' || n.type === 'mention') : (n.icon === 'chatbubble' || n.icon === 'at');
      setKpi((k) => k ? { ...k, notif_unread: Math.max(0, (k.notif_unread || 0) - 1), msg_unread: isMsg ? Math.max(0, (k.msg_unread || 0) - 1) : k.msg_unread } : k);
    }
    markNotifRead(n.id);
  }, [markNotifRead]);

  const onNotifPress = useCallback((n) => {
    if (!n) return;
    readNotif(n);
    openNotif(n, 'list');
  }, [readNotif, openNotif]);

  // Retour de la fiche d'une association : au ticket d'où elle a été ouverte, à la liste des
  // notifications, sinon à la liste des associations
  const orgDetailBack = () => {
    if (orgFromThread.current) { const id = orgFromThread.current; orgFromThread.current = 0; openFdThread({ id }); return; }
    if (fromNotifs('fdorgdetail', fdOrgDetailIdRef.current)) { backToNotifs(); return; }
    openFdOrgs(fdOrgsFilter);
  };
  // Retour d'un écran du menu : vers la liste des notifications s'il a été ouvert depuis elle
  const menuBack = () => { if (fromNotifs(menuScreen)) backToNotifs(); else setMenuScreen(null); };

  const onMarkAllRead = useCallback(() => {
    // Liste avec les notifications de la plateforme (platform_unread présent) : « all » les solde aussi
    const merged = !!notifs && notifs.platform_unread !== undefined;
    setNotifs((prev) => prev ? { ...prev, unread: 0, platform_unread: merged ? 0 : prev.platform_unread, items: (prev.items || []).map((it) => ({ ...it, read: true })) } : prev);
    setKpi((k) => k ? { ...k, notif_unread: 0, msg_unread: 0, platform_unread: merged ? 0 : k.platform_unread } : k);
    if (csrf) inject(postJS('/api/app-notif-read.php', { all: true, csrf }, '__aknotifread'));
  }, [csrf, inject, notifs]);

  // acceptCgu : renvoi après « J'accepte » (refus cgu_required, voir askCgu)
  const sendMessage = useCallback((chId, content, acceptCgu) => {
    if (!csrf) { inject(FETCH_CSRF_JS); return; }
    lastSendRef.current = { chId, content };
    setSendingMsg(true);
    const payload = { channel_id: chId, content, csrf };
    if (acceptCgu) payload.accept_cgu = true;
    inject(postJS('/api/app-send-message.php', payload, '__akmsgsent'));
  }, [csrf, inject]);

  // Conditions générales (tolérance zéro) pas encore acceptées par ce compte (membre invité, par
  // exemple) : le serveur refuse l'envoi (cgu_required). On montre les conditions et on renvoie
  // le message avec accept_cgu: true quand la personne accepte (politique Google Play « contenu
  // généré par les utilisateurs », règle 1.2 d'Apple).
  // (fonction simple, pas useCallback : openWeb, défini plus bas, est relu à chaque rendu)
  const askCgu = (pending) => {
    if (!pending || !pending.chId) return;
    Alert.alert('Conditions générales',
      'Avant d’écrire, acceptez les Conditions générales d’utilisation d’Assokit : aucun contenu abusif, haineux, harcelant ou illégal n’est toléré (tolérance zéro). Un tel contenu est retiré et son auteur peut être exclu.',
      [
        { text: 'Annuler', style: 'cancel' },
        { text: 'Lire', onPress: () => {
          // Retour de la page : réouverture du canal et nouvelle demande (leaveWebReturn)
          cguResumeRef.current = pending;
          openWeb('/cgu');
          webReturnRef.current = 'messages';
        } },
        { text: 'J’accepte', onPress: () => sendMessage(pending.chId, pending.content, true) },
      ]);
  };
  cguFnRef.current = { openChannel: openChannelFn, ask: askCgu };

  // Modération d'un message (règle 1.2 d'Apple) : « report » ouvre un ticket de support pré-rempli,
  // « delete » supprime le message (auteur ou administrateur, mêmes règles que le site).
  const msgAction = useCallback((action, m) => {
    if (!m || !m.id) return;
    if (!csrf) { inject(FETCH_CSRF_JS); Alert.alert('Un instant', 'Session en préparation, réessayez dans un instant.'); return; }
    msgActKind.current = action;
    setMsgActBusy(true);
    inject(postJS('/api/app-message-action.php', { action, message_id: m.id, csrf }, '__akmsgact'));
  }, [csrf, inject]);

  // Fonctions IA : rien ne part chez Anthropic sans l'accord de l'utilisateur (règle 5.1.2(i) d'Apple)
  useEffect(() => { aiConsentRef.current = aiConsent; }, [aiConsent]);
  useEffect(() => {
    if (kpi && kpi.ai_consent !== undefined && !aiSaving) setAiConsent(kpi.ai_consent === true ? true : (kpi.ai_consent === false ? false : null));
  }, [kpi]); // eslint-disable-line react-hooks/exhaustive-deps
  const saveAiConsent = useCallback((yes, then) => {
    if (!csrf) { inject(FETCH_CSRF_JS); Alert.alert('Un instant', 'Session en préparation, réessayez dans un instant.'); return; }
    aiPending.current = yes && then ? then : null;
    setAiSaving(true);
    inject(postJS('/api/app-ai-consent.php', { consent: !!yes, csrf }, '__akaiconsent'));
  }, [csrf, inject]);
  const askAiConsent = useCallback((what, then) => {
    Alert.alert('Fonctions IA', aiConsentText(what), [
      { text: 'Refuser', style: 'cancel', onPress: () => saveAiConsent(false) },
      { text: 'Accepter', onPress: () => saveAiConsent(true, then) },
    ], { cancelable: false });
  }, [saveAiConsent]);
  const withAi = useCallback((what, run) => {
    if (aiConsentRef.current === true) { run(); return; }
    if (aiConsentRef.current === false) {
      Alert.alert('Fonctions IA désactivées', AI_OFF_TEXT, [
        { text: 'Fermer', style: 'cancel' },
        { text: 'Paramètres', onPress: () => openMenuScreen('settings') },
      ]);
      return;
    }
    askAiConsent(what, run);
  }, [askAiConsent, openMenuScreen]);
  const aiOff = aiConsent === false;
  // Assistant IA non inclus dans la formule (api/app-dashboard.php › plan_locked, [] sans la grille ou avec un
  // ancien serveur) : boutons IA grisés, appui → message neutre, sans demande d'accord IA (aucun nom de formule)
  const aiLocked = !!(kpi && Array.isArray(kpi.plan_locked) && kpi.plan_locked.indexOf('feature_ai_assistant') !== -1);

  const onMoreNav = useCallback((nav) => {
    if (!nav) return;
    if (nav.founder) { if (nav.founder === 'cockpit') openMenuScreen('founder'); else onFounderTile(nav.founder); return; }
    if (nav.screen) { if (nav.screen === 'notifications') notifsBack.current = null; openMenuScreen(nav.screen); return; }
    if (nav.tab) {
      clearDetail(); closeForm(); setMenuScreen(null);
      if (nav.tab === 'factures') { setActive('factures'); setWebMode(false); return; }
      if (nav.tab === 'people') { setActive('people'); setWebMode(false); return; }
      setActive(nav.tab); setWebMode(false); return;
    }
    if (nav.web) {
      const go = () => { clearDetail(); closeForm(); setWebMode(true); inject(gotoJS(nav.web)); };
      // Pages IA du site (Copilote) : même accord que les écrans natifs (règle 5.1.2(i) d'Apple)
      if (nav.ai) withAi(nav.ai, go); else go();
    }
  }, [openMenuScreen, onFounderTile, clearDetail, closeForm, inject, withAi]);

  const saveAccount = useCallback((f) => {
    if (!csrf) { setSettingsErr('Session en préparation, réessayez.'); inject(FETCH_CSRF_JS); return; }
    setSettingsErr(''); setSettingsBusy(true);
    acctSentRef.current = { before: (account && account.account && account.account.email) || '', email: String((f && f.email) || '').trim() };
    inject(postJS('/api/app-update-account.php', { ...f, csrf }, '__akaccountsaved'));
  }, [csrf, inject, account]);

  const uploadLogo = useCallback(async () => {
    try {
      const perm = await ImagePicker.requestMediaLibraryPermissionsAsync();
      if (!perm.granted) { setSettingsErr('Autorisez l\'accès aux photos.'); return; }
      const res = await ImagePicker.launchImageLibraryAsync({ mediaTypes: ['images'], base64: true, quality: 0.7 });
      if (res.canceled || !res.assets || !res.assets[0] || !res.assets[0].base64) return;
      if (!csrf) { inject(FETCH_CSRF_JS); return; }
      setLogoBusy(true);
      inject(postJS('/api/app-upload-logo.php', { image: res.assets[0].base64, mime: (res.assets[0].mimeType && /^image\//.test(res.assets[0].mimeType)) ? res.assets[0].mimeType : 'image/jpeg', csrf }, '__aklogosaved'));
    } catch (e) { setLogoBusy(false); setSettingsErr('Impossible d\'ouvrir la photothèque.'); }
  }, [csrf, inject]);

  const generateCoach = useCallback(() => {
    if (!csrf) { inject(FETCH_CSRF_JS); return; }
    setCoachGen(true);
    inject(postJS('/api/app-coach-generate.php', { csrf }, '__akcoachgen'));
  }, [csrf, inject]);

  // La confirmation (avec le mot de passe actuel) est demandée par l'écran Paramètres ;
  // le serveur vérifie current_password quand il est envoyé.
  const deleteAccount = useCallback((password) => {
    if (!csrf) { inject(FETCH_CSRF_JS); Alert.alert('Un instant', 'Session en préparation, réessayez dans un instant.'); return; }
    const payload = { confirm: 'SUPPRIMER', csrf };
    if (typeof password === 'string') payload.current_password = password;
    inject(postJS('/api/app-delete-account.php', payload, '__akdeleted'));
  }, [csrf, inject]);

  const submitForm = useCallback((type, data) => {
    if (!csrf) { setFormErr('Session en cours de préparation, réessayez dans un instant.'); inject(FETCH_CSRF_JS); return; }
    setFormErr('');
    setSubmitting(true);
    const editing = form && form.edit && (type === 'invoice' || type === 'quote' || type === 'event' || type === 'client');
    let endpoint = CREATE_ENDPOINTS[type];
    let extra = {};
    if (editing) {
      if (type === 'quote') { endpoint = '/api/app-update-quote.php'; extra = { quote_id: form.edit.invoice.id }; }
      else if (type === 'invoice') { endpoint = '/api/app-update-invoice.php'; extra = { invoice_id: form.edit.invoice.id }; }
      else if (type === 'client') { extra = { client_id: form.edit.client.id }; }   // même endpoint, avec client_id
      else { endpoint = '/api/app-event-action.php'; extra = { action: 'update', event_id: form.edit.id }; }
    }
    inject(postJS(endpoint, { ...data, ...extra, csrf }));
    // Même filet que runAction : sans réponse, le formulaire se débloque au lieu de rester
    // figé (le retour matériel Android est volontairement neutralisé pendant l'envoi).
    if (formTimer.current) clearTimeout(formTimer.current);
    formTimer.current = setTimeout(() => {
      formTimer.current = null;
      setSubmitting(false);
      setFormErr('Aucune réponse du serveur. Vérifie ta connexion et réessaie.');
    }, 20000);
  }, [csrf, inject, form]);

  useEffect(() => {
    if (webMode || !authed) return;
    if (active === 'accueil') fetchKpis();
    else if (active === 'projets') fetchProjects();
    else if (active === 'factures') fetchInvoices();
    else if (active === 'people') fetchPeople(isTpe);
  }, [active, authed, webMode, isTpe, fetchKpis, fetchProjects, fetchInvoices, fetchPeople]);

  useEffect(() => {
    if (authed && !csrf) inject(FETCH_CSRF_JS);
  }, [authed, csrf, inject]);

  // Agent d'une collectivité : pas de menu « Plus » d'association. Un écran du compte refermé
  // (paramètres, notifications) ramène à son accueil, pas à ce menu.
  useEffect(() => {
    if (isMairie && active === 'menu' && !menuScreen) setActive('accueil');
    if (isMairie) setQuickOpen(false);
  }, [isMairie, active, menuScreen]);
  // Compte sans association : un onglet d'association resté ouvert ramène à l'accueil
  useEffect(() => {
    if (noOrg && ['projets', 'people', 'factures'].includes(active)) setActive('accueil');
  }, [noOrg, active]);

  // Droits connus après coup (rôle de suiveur, can_create des événements) : une feuille « Créer »
  // déjà ouverte et devenue vide se referme.
  useEffect(() => {
    if (!canQuickCreate) setQuickOpen(false);
  }, [canQuickCreate]);

  // Le Fondateur atterrit directement sur son cockpit natif (une seule fois au lancement)
  useEffect(() => {
    if (authed && kpi && kpi.is_founder && !founderInit.current) {
      founderInit.current = true;
      openMenuScreen('founder');
    }
  }, [authed, kpi, openMenuScreen]);

  // Suiveur : le droit de créer un événement (can_create de app-events.php) est demandé une
  // fois au lancement, pour masquer « Nouvel événement » du menu Créer avant toute visite de
  // l'agenda. ?to= limite la réponse aux événements du jour.
  useEffect(() => {
    if (authed && kpi && kpi.role === 'follower' && evCanCreate === null && !evCapsAsked.current) {
      evCapsAsked.current = true;
      inject(fetchJS('/api/app-events.php?to=' + todayISO(), '__akevcaps'));
    }
  }, [authed, kpi, evCanCreate, inject]);

  // Enregistre le token de notifications push une fois connecté
  useEffect(() => {
    if (authed && csrf && pushToken && !pushRegistered.current) {
      pushRegistered.current = true;
      inject(postJS('/api/app-register-push.php', { token: pushToken, platform: Platform.OS, csrf }, '__akpushreg'));
    }
  }, [authed, csrf, pushToken, inject]);
  // Toute sortie de session (déconnexion par une page du site, session perdue, étape 2FA ou mot de
  // passe provisoire) : le jeton est renvoyé à la connexion suivante (un autre compte peut se
  // connecter sur ce téléphone). Renvoyer le même jeton au même compte ne change rien côté serveur.
  useEffect(() => { if (!authed) pushRegistered.current = false; }, [authed]);
  // Et de nouveau à chaque retour au premier plan : jeton retiré côté serveur entre-temps (purge
  // nocturne de la démo, déconnexion sur un autre téléphone, envoi précédent échoué). Sans effet
  // sinon : le serveur garde le même jeton, le même compte et son curseur (aucun historique renvoyé).
  useEffect(() => {
    if (!(authed && csrf && pushToken)) return undefined;
    const sub = AppState.addEventListener('change', (st) => {
      if (st === 'active') inject(postJS('/api/app-register-push.php', { token: pushToken, platform: Platform.OS, csrf }, '__akpushreg'));
    });
    return () => { try { sub.remove(); } catch (e) {} };
  }, [authed, csrf, pushToken, inject]);

  // Mémorise les identifiants (pour Face ID) une fois la connexion réussie
  useEffect(() => {
    if (authed && pendingCreds.current) {
      if (onSaveCreds) onSaveCreds(pendingCreds.current);
      pendingCreds.current = null;
      autoLoginTried.current = false;
    }
  }, [authed, onSaveCreds]);

  // Fichier en pièce jointe demandé par une page du site (export FEC, Excel, ZIP, agenda…). Sur
  // iPhone, la WebView annule la navigation et le signale ici (onFileDownload) : le fichier est relu
  // avec la session de la WebView, puis proposé dans la feuille de partage (« Enregistrer dans
  // Fichiers »). Android garde son gestionnaire de téléchargements.
  const [fileBusy, setFileBusy] = useState(false);
  const dlUrl = useRef('');
  const onFileDownload = useCallback(({ nativeEvent }) => {
    const u = (nativeEvent && nativeEvent.downloadUrl) || '';
    if (!u) return;
    if (!isAssokitUrl(u)) { Linking.openURL(u).catch(() => {}); return; }
    dlUrl.current = u;
    setFileBusy(true);
    inject(fetchFileJS(u, '__akfile', '^(?!\\s*text/html)'));
  }, [inject]);
  const shareDownloadedFile = useCallback(async (f) => {
    try {
      const name = downloadFileName(f.disposition, dlUrl.current, f.mime);
      const t = fileTypeOf(f.mime, name);
      const uri = FileSystem.cacheDirectory + name;
      await FileSystem.writeAsStringAsync(uri, f.data, { encoding: FileSystem.EncodingType.Base64 });
      if (await Sharing.isAvailableAsync()) {
        await Sharing.shareAsync(uri, { mimeType: t.mime, UTI: t.uti, dialogTitle: name });
      } else {
        Alert.alert('Téléchargement', 'Le partage n’est pas disponible sur cet appareil.');
      }
    } catch (e) {
      Alert.alert('Téléchargement', 'Impossible d’enregistrer le fichier.');
    }
  }, []);

  // Partage/téléchargement d'un PDF authentifié
  const sharePdf = useCallback((url) => {
    setPdfBusy(true);
    inject(fetchPdfJS(url));
  }, [inject]);

  const sharePdfData = useCallback(async (base64) => {
    try {
      const uri = FileSystem.cacheDirectory + 'assokit-bilan-analytique.pdf';
      await FileSystem.writeAsStringAsync(uri, base64, { encoding: FileSystem.EncodingType.Base64 });
      if (await Sharing.isAvailableAsync()) {
        await Sharing.shareAsync(uri, { mimeType: 'application/pdf', UTI: 'com.adobe.pdf', dialogTitle: 'Bilan analytique' });
      } else {
        Alert.alert('PDF', 'Le partage n\'est pas disponible sur cet appareil.');
      }
    } catch (e) {
      Alert.alert('PDF', 'Impossible d\'ouvrir le document.');
    }
  }, []);

  useEffect(() => {
    if (Platform.OS !== 'android') return;
    const onBack = () => {
      // Écran « Pas de connexion internet » / « Service indisponible » : même effet que son bouton Retour
      if (netErrShown.current && leaveNetErrorRef.current) { leaveNetErrorRef.current(); return true; }
      if (quickOpen) { setQuickOpen(false); return true; }
      // Mot de passe provisoire : on ne quitte la page qu'en le changeant ou en se déconnectant
      if (authPage === 'password') return true;
      if (authPage === '2fa') { leaveAuthPage(); return true; }
      if (form) { if (submitting) return true; closeForm(); return true; } // pas de fermeture pendant l'envoi (double création)
      if (stack.length) { popDetail(); return true; }
      if (webMode && leaveWebReturn()) return true;
      if (webMode && canGoBack && webRef.current) { webRef.current.goBack(); return true; }
      if (webMode) { setWebMode(false); return true; }
      // Notifications : fiche → liste ; écran ouvert depuis la liste → la liste ; liste ouverte du cockpit → le cockpit
      if (active === 'menu' && menuScreen === 'notifdetail') { setMenuScreen('notifications'); return true; }
      if (active === 'menu' && menuScreen === 'fdorgdetail') { orgDetailBack(); return true; }
      if (active === 'menu' && menuScreen && fromNotifs(menuScreen)) { backToNotifs(); return true; }
      if (active === 'menu' && menuScreen === 'notifications' && notifsBack.current === 'founder') { openMenuScreen('founder'); return true; }
      if (active === 'menu' && openChannel) { setOpenChannel(null); return true; }
      if (active === 'menu' && menuScreen === 'mail' && mailOpenId) { mailClose(); return true; }
      // Écrans du cockpit Fondateur (fd…) : retour vers le cockpit, comme les boutons de l'interface
      if (active === 'menu' && menuScreen) { setMenuScreen(String(menuScreen).indexOf('fd') === 0 ? 'founder' : null); return true; }
      if (active !== 'accueil') { setActive('accueil'); return true; }
      onExitToWelcome();
      return true;
    };
    const sub = BackHandler.addEventListener('hardwareBackPress', onBack);
    return () => sub.remove();
    // eslint-disable-next-line
  }, [canGoBack, quickOpen, active, webMode, stack.length, form, submitting, menuScreen, openChannel, mailOpenId, mailClose, popDetail, closeForm, onExitToWelcome, authPage, leaveWebReturn, backToNotifs, openMenuScreen, openFdThread, openFdOrgs, fdOrgsFilter]);

  // Quitte l'étape web de la connexion (2FA abandonnée) : retour à l'écran de connexion natif
  const leaveAuthPage = () => {
    authPageRef.current = null; setAuthPage(null); setWebMode(false);
    inject(gotoJS('/connexion'));
  };

  const onNav = (nav) => {
    setCanGoBack(nav.canGoBack);
    const u = nav.url || '';
    lastUrl.current = u;
    // Étapes web de la connexion : mot de passe provisoire à remplacer (must_change_password),
    // code de double authentification. Le site les gère : la page reste affichée (webMode),
    // sans l'accueil natif ni la barre d'onglets, jusqu'à ce que la WebView la quitte.
    const step = !isAssokitUrl(u) ? null
      : (/\/changer-mot-de-passe/.test(u) ? 'password' : (/\/connexion-2fa/.test(u) ? '2fa' : null));
    if (step) {
      if (authPageRef.current !== step) { authPageRef.current = step; setAuthPage(step); }
      loginAttempted.current = false;
      pendingLogin.current = null;
      setLoginBusy(false); setLoginErr('');
      setWebMode(true);
      setAuthed(false);
      return;
    }
    if (authPageRef.current) {
      // Étape terminée : la suite (accueil, ou écran de connexion) redevient native
      authPageRef.current = null; setAuthPage(null); setWebMode(false);
    }
    const isLogin = /\/(connexion(?!-2fa)|signup|deconnexion|login|mot-de-passe|verifier-email)/.test(u);
    // Pages publiques ouvertes sans être connecté (liens CGU / confidentialité de /signup, aide à la
    // suppression de compte, retrait d'une demande d'espace, contact) : elles ne disent rien de la
    // session, l'état reste celui d'avant. Leur lien « Retour à la connexion » mène à /connexion, qui
    // rend la main à l'écran de connexion natif (isLogin ci-dessus).
    const isPublicInfo = /\/(confidentialite|cgu|cookies|mentions-legales|suppression-compte|retirer-demande|contact)(\.php)?\/?([?#]|$)/.test(u);
    if (isLogin) {
      setAuthed(false);
      // Le motif d'un refus de connexion est lu sur la page une fois chargée (onLoadEnd → LOGIN_PAGE_JS).
      // /connexion atteinte depuis une page du site (« Retour à la connexion » de « Demande envoyée »,
      // lien « Se connecter » de /signup) : l'écran de connexion natif reprend la main.
      if (webMode && /\/connexion(\.php)?\/?([?#]|$)/.test(u)) setWebMode(false);
    } else if (isPublicInfo) {
      // rien
    } else if (isAssokitUrl(u)) {
      setAuthed(true);
      loginAttempted.current = false;
      setLoginBusy(false);
      setLoginErr('');
    }
  };

  // Connexion native : remplit + soumet le formulaire web (même session/cookies)
  const submitLogin = useCallback((email, password) => {
    pendingCreds.current = { email, password };
    loginAttempted.current = true;
    setLoginErr('');
    setLoginBusy(true);
    // Le formulaire web doit être chargé pour que l'injection trouve les champs : si la WebView
    // charge encore (ou n'est pas sur /connexion), on mémorise et on soumet dans onLoadEnd.
    // La page du code de double authentification (/connexion-2fa) n'a pas de champs à remplir
    const onLoginPage = /\/connexion(\.php)?\/?([?#]|$)/.test(lastUrl.current || '');
    if (loading || !onLoginPage) {
      pendingLogin.current = { email, password };
      if (!onLoginPage) inject(gotoJS('/connexion'));
    } else {
      inject(autoLoginJS(email, password));
    }
    setTimeout(() => {
      if (!authedRef.current && loginAttempted.current) {
        loginAttempted.current = false;
        pendingLogin.current = null;
        setLoginBusy(false);
        setLoginErr('Connexion impossible. Vérifie ta connexion et réessaie.');
      }
    }, 12000);
  }, [inject, loading]);

  useEffect(() => { authedRef.current = authed; if (authed) { setLoginBusy(false); setLoginErr(''); } }, [authed]);

  // Miroir de l'état « action en cours » pour les effets de bord hors updater React
  useEffect(() => { actBusyRef.current = actBusy; }, [actBusy]);

  // Aucun minuteur ne doit survivre au démontage (déconnexion, suppression de compte) :
  // sinon une alerte surgit sur l'écran d'accueil et on écrit dans un composant démonté.
  useEffect(() => () => {
    if (actTimer.current) clearTimeout(actTimer.current);
    if (formTimer.current) clearTimeout(formTimer.current);
    if (logoutTimer.current) clearTimeout(logoutTimer.current);
    if (kpiRetryTimer.current) clearTimeout(kpiRetryTimer.current);
    if (mailSyncTimer.current) clearTimeout(mailSyncTimer.current);
    const wt = watchTimers.current;
    Object.keys(wt).forEach((k) => clearTimeout(wt[k]));
    watchTimers.current = {};
  }, []);

  const onMessage = (e) => {
    try {
      const msg = JSON.parse(e.nativeEvent.data);
      // Réponse arrivée : son minuteur de délai (inject) s'arrête
      if (msg && typeof msg === 'object') {
        Object.keys(msg).forEach((k) => {
          const t = watchTimers.current[k];
          if (t) { clearTimeout(t); delete watchTimers.current[k]; }
        });
      }
      // Session serveur perdue (401 'auth' sur n'importe quel appel) : on ne laisse pas l'app « vide »,
      // on repasse sur l'écran de connexion (l'auto-login biométrique se relance).
      const failKeys = msg && typeof msg === 'object' ? Object.keys(msg).filter((k) => k.indexOf('__ak') === 0 && msg[k] && typeof msg[k] === 'object' && msg[k].ok === false) : [];
      const authLostKey = failKeys.find((k) => msg[k].error === 'auth');
      if (authLostKey) {
        setCsrf(''); setAuthed(false); setWebMode(false); setLoggingOut(false);
        setOrgSuspended(null); authPageRef.current = null; setAuthPage(null);
        autoLoginTried.current = false;
        // Jeton push renvoyé à la prochaine connexion (une autre personne peut se connecter ici)
        pushRegistered.current = false;
        // Compte désactivé, association fermée… : le serveur dit pourquoi, l'écran de connexion l'affiche
        const lostMsg = msg[authLostKey].message;
        if (typeof lostMsg === 'string' && lostMsg.trim()) setLoginErr(lostMsg.trim());
        inject(gotoJS('/connexion'));
        return;
      }
      // Enregistrement du jeton push refusé (réseau, serveur) : retenté au prochain retour dans l'app
      if (msg && msg.__akpushreg && msg.__akpushreg.ok === false) pushRegistered.current = false;
      // Mot de passe provisoire à remplacer (403 'must_change_password') : la page du site
      // s'affiche, seule, jusqu'au changement (cf. onNav). Une seule fois pour une salve d'appels.
      const pwKey = failKeys.find((k) => msg[k].error === 'must_change_password');
      if (pwKey && !authPageRef.current) {
        authPageRef.current = 'password'; setAuthPage('password');
        setQuickOpen(false); clearDetail(); closeForm(); setOpenChannel(null); setMenuScreen(null);
        setAuthed(false); setWebMode(true);
        inject(gotoJS('/changer-mot-de-passe'));
        // Texte propre à l'app : celui du serveur renvoie vers « Paramètres › Mot de passe », que
        // cet écran n'offre pas (la page à remplir est déjà ouverte).
        Alert.alert('Mot de passe provisoire', 'Votre mot de passe est provisoire : choisissez-en un nouveau sur cette page pour continuer.');
      }
      // Association suspendue (403 'org_suspended') : avis natif, seuls le compte personnel et la
      // déconnexion restent accessibles (comme sur le site)
      const suspKey = failKeys.find((k) => msg[k].error === 'org_suspended');
      if (suspKey) {
        setOrgSuspended(msg[suspKey].message || 'L’accès de votre association à Assokit est suspendu. Vos données sont conservées.');
        setQuickOpen(false);
      }
      // Échec de chargement d'un écran de données (réseau/serveur) : on prévient (au plus une fois / 5 s)
      // au lieu d'afficher silencieusement un écran vide ; le tirer-pour-rafraîchir relance.
      const DATA_KEYS = ['__akevents', '__akchannels', '__akchanmsgs', '__aksubinv', '__akquotes', '__akstats', '__aknotifs', '__akfounder', '__akfdorgs', '__akfdorgdet', '__akfdproj', '__akfdactiv', '__akfdpros', '__akfddir', '__akfdset', '__akfdplansm', '__akfdbill', '__akfdstats', '__akfdblog', '__akfdsup', '__akfdthread', '__akfdcontacts', '__akfdctcthread', '__akfdplans', '__akcoti', '__akgrants', '__akdash', '__akorgset', '__akassemblies', '__akattendance', '__akbroadcasts', '__aktickets', '__akcoach', '__akaccount', '__akmail'];
      // Agent d'une collectivité (403 'mairie_space') : jamais d'alerte. Sur le chargement d'un écran
      // d'association, retour à son accueil (espace collectivité), relu sur le serveur s'il n'est pas
      // encore affiché ; sur une écriture de fond (lecture d'une notification, jeton push…), rien.
      const mairieKey = failKeys.find((k) => msg[k].error === 'mairie_space');
      const SCREEN_KEYS = DATA_KEYS.concat(['__akprojects', '__akmembers', '__akclients', '__akinvoices', '__akdetail']);
      if (mairieKey && SCREEN_KEYS.indexOf(mairieKey) !== -1) {
        setQuickOpen(false); clearDetail(); closeForm(); setOpenChannel(null); setMenuScreen(null); setActive('accueil'); setWebMode(false);
        if (!(kpiRef.current && kpiRef.current.profile === 'mairie')) fetchKpisRef.current(true);
      }
      const blocked = !!(pwKey || suspKey || mairieKey);
      // Fonction non incluse, limite ou crédits de la formule, accès limité (403 plan_feature, plan_limit,
      // ai_quota, readonly, ou locked:true) : l'écran affiche le message neutre, ce n'est pas une panne
      const PLAN_CODES = ['plan_feature', 'plan_limit', 'ai_quota', 'readonly'];
      const planRefusal = (r) => !!r && (r.locked === true || PLAN_CODES.indexOf(r.code) !== -1 || PLAN_CODES.indexOf(r.error) !== -1);
      const failedKey = blocked ? null : DATA_KEYS.find((k) => msg[k] && msg[k].ok === false && !planRefusal(msg[k]));
      if (failedKey && Date.now() - (lastLoadAlert.current || 0) > 5000) {
        lastLoadAlert.current = Date.now();
        Alert.alert('Chargement impossible', (msg[failedKey].message) || 'Vérifie ta connexion, puis tire vers le bas pour rafraîchir.');
      }
      // Les fetch injectes renvoient { ok:false } en cas d'echec reseau/session.
      // On NE stocke PAS cet objet comme donnee (sinon ecrans a "0 EUR" trompeurs) :
      // on coupe le loader, on marque l'erreur, et on conserve d'eventuelles donnees deja chargees.
      if (msg && msg.__akkpi) {
        if (msg.__akkpi.ok === false) {
          if (kpiRetry.current < 1) {
            // Première panne : on reste sur le squelette de chargement plutôt
            // que d'accuser le réseau, et on retente une fois.
            kpiRetry.current += 1;
            clearTimeout(kpiRetryTimer.current);
            kpiRetryTimer.current = setTimeout(() => { fetchKpisRef.current(true); }, 1200);
          } else {
            setKpiLoading(false);
            setKpiError(true);
          }
        } else {
          kpiRetry.current = 0;
          setKpi(msg.__akkpi); setKpiError(false); setKpiLoading(false);
          setOrgSuspended(null);   // accueil chargé : l'association n'est (plus) suspendue
        }
      }
      if (msg && msg.__akprojects) {
        if (msg.__akprojects.ok === false) { setProjLoading(false); }
        else { setProjects(msg.__akprojects); setProjLoading(false); }
      }
      if (msg && msg.__akmembers) {
        if (msg.__akmembers.ok === false) { setPeopleLoading(false); }
        else { setPeople(msg.__akmembers); setPeopleLoading(false); }
      }
      // Droit d'ajouter un adhérent (can_add), quelle que soit la liste qui l'a rapporté
      ['__akmembers', '__akprojmembers', '__akpickmembers'].forEach((k) => {
        if (msg && msg[k] && typeof msg[k].can_add === 'boolean') setMembersCanAdd(msg[k].can_add);
      });
      if (msg && msg.__akclients) {
        if (msg.__akclients.ok === false) { setPeopleLoading(false); }
        else { setPeople(msg.__akclients); setPeopleLoading(false); }
      }
      if (msg && msg.__akinvoices) {
        if (msg.__akinvoices.ok === false) { setInvLoading(false); }
        else { setInvoices(msg.__akinvoices); setInvLoading(false); }
      }
      if (msg && msg.__akinvmore) {
        setInvMoreLoading(false);
        const d = msg.__akinvmore;
        if (d.ok === false || !Array.isArray(d.invoices)) {
          if (!blocked) Alert.alert('Chargement impossible', 'Vérifie ta connexion, puis réessaie.');
        } else {
          // Page suivante ajoutée à la liste (sans doublon si une facture a été créée entre-temps)
          setInvoices((prev) => {
            const base = prev && Array.isArray(prev.invoices) ? prev.invoices : [];
            const seen = new Set(base.map((i) => i.id));
            return { ...(prev || {}), ...d, invoices: base.concat(d.invoices.filter((i) => !seen.has(i.id))) };
          });
        }
      }
      if (msg && msg.__akdetail) {
        setStack((s) => {
          if (!s.length) return s;
          const cp = s.slice();
          const top = cp[cp.length - 1];
          const dd = msg.__akdetail;
          // Réponse périmée (l'utilisateur a ouvert une autre fiche entre-temps) : on l'ignore
          const ent = dd && dd.ok !== false ? (dd.invoice || dd.project || dd.member || dd.client || dd.event || dd.campaign || dd.grant || null) : null;
          if (ent && ent.id != null && top.id != null && String(ent.id) !== String(top.id)) return s;
          cp[cp.length - 1] = { ...top, data: dd, loading: false };
          return cp;
        });
      }
      if (msg && msg.__akcsrf && msg.__akcsrf.ok) setCsrf(msg.__akcsrf.csrf);
      if (msg && msg.__akpick && msg.__akpick.ok) setPickClients(msg.__akpick.clients || []);
      if (msg && msg.__akfolders && msg.__akfolders.ok) {
        const fo = msg.__akfolders;
        setFolders(fo.folders || []);
        setFolderRights({
          create: typeof fo.can_create_folders === 'boolean' ? fo.can_create_folders : null,
          finances: typeof fo.can_view_finances === 'boolean' ? fo.can_view_finances : null,
        });
      }
      if (msg && msg.__akprojmembers && msg.__akprojmembers.ok) setProjMembers(msg.__akprojmembers.members || []);
      if (msg && msg.__akpickcampaigns && msg.__akpickcampaigns.ok) setPickCampaigns(msg.__akpickcampaigns.campaigns || []);
      if (msg && msg.__akpickmembers && msg.__akpickmembers.ok) setPickMembers(msg.__akpickmembers.members || []);
      if (msg && msg.__akpickprojects && msg.__akpickprojects.ok) setPickProjects(msg.__akpickprojects.projects || []);
      if (msg && msg.__akbilan) {
        setStack((s) => {
          if (!s.length) return s;
          const cp = s.slice();
          cp[cp.length - 1] = { ...cp[cp.length - 1], bilan: msg.__akbilan };
          return cp;
        });
      }
      // « Signaler cette réponse » : ticket de support créé (api/app-ai-report.php)
      if (msg && msg.__akaireport) {
        setAiReportBusy(false);
        const r = msg.__akaireport;
        if (r.ok) setAiReportDone((typeof r.message === 'string' && r.message.trim()) || 'Merci, notre équipe va examiner cette réponse.');
        else if (r.error !== 'auth') Alert.alert('Signalement non envoyé', (typeof r.message === 'string' && r.message.trim()) || 'Envoi impossible pour le moment. Réessayez dans un instant.');
      }
      if (msg && msg.__akscan) {
        setScanning(false);
        if (msg.__akscan.success) setScanData(msg.__akscan);
        else setFormErr(msg.__akscan.error || 'La facture n\'a pas pu être analysée.');
      }
      if (msg && msg.__akevents) {
        setEvents(msg.__akevents); setEventsLoading(false);
        if (typeof msg.__akevents.can_create === 'boolean') setEvCanCreate(msg.__akevents.can_create);
      }
      if (msg && msg.__akevcaps && typeof msg.__akevcaps.can_create === 'boolean') setEvCanCreate(msg.__akevcaps.can_create);
      if (msg && msg.__akeventsmore) {
        setEventsMoreLoading(false);
        const d = msg.__akeventsmore;
        if (d.ok === false || !Array.isArray(d.events)) {
          if (!blocked) Alert.alert('Chargement impossible', 'Vérifie ta connexion, puis réessaie.');
        } else {
          setEvents((prev) => {
            const base = prev && Array.isArray(prev.events) ? prev.events : [];
            const seen = new Set(base.map((e) => e.id));
            const added = d.events.filter((e) => !seen.has(e.id));
            // Rien de nouveau (plus de 300 événements le même jour) : on arrête là
            return { ...(prev || {}), ...d, events: base.concat(added), has_more: added.length > 0 && d.has_more === true };
          });
        }
      }
      // Page /connexion lue après chargement (LOGIN_PAGE_JS)
      if (msg && msg.__akloginpage) {
        const lp = msg.__akloginpage;
        setPendingNotice(!lp.suspended && lp.pending && lp.error ? String(lp.error) : '');
        if (lp.suspended) {
          // Identifiants acceptés, association suspendue : la session est ouverte, on affiche l'avis
          loginAttempted.current = false; pendingLogin.current = null;
          setLoginBusy(false); setLoginErr('');
          setOrgSuspended(lp.notice || 'L’accès de votre association à Assokit est suspendu. Vos données sont conservées.');
          setOrgRefused(!!lp.refused);
        } else {
          setOrgSuspended(null); setOrgRefused(false);
          if (lp.error) {
            loginAttempted.current = false;
            setLoginBusy(false); setLoginErr(String(lp.error));
          } else if (loginAttempted.current) {
            loginAttempted.current = false;
            setLoginBusy(false); setLoginErr('Email ou mot de passe incorrect.');
          }
        }
      }
      // Nouveau mot de passe choisi sur /changer-mot-de-passe : c'est lui que « rester connecté » retiendra
      if (msg && msg.__aknewpw && msg.__aknewpw.password) {
        const em = (pendingCreds.current && pendingCreds.current.email) || (autoCreds && autoCreds.email) || '';
        if (em) pendingCreds.current = { email: em, password: msg.__aknewpw.password };
      }
      if (msg && msg.__akchannels) {
        setChannels(msg.__akchannels); setChannelsLoading(false);
        // Conversation demandée par une notification (lien ?c=<slug>, ancien ?channel=<id>) ; introuvable
        // (canal privé, archivé) : la liste des canaux reste affichée
        const pc = pendingChan.current;
        if (pc) {
          pendingChan.current = null;
          const c = ((msg.__akchannels && msg.__akchannels.channels) || []).find((x) => (pc.id && x.id === pc.id) || (pc.slug && x.slug === pc.slug));
          if (c) openChannelFn(c);
        }
      }
      if (msg && msg.__akchanmsgs) { setChanMsgs(msg.__akchanmsgs); setChanLoading(false); }
      if (msg && msg.__akmail) {
        const d = msg.__akmail;
        setMailLoading(false);
        setMail((prev) => (mailAppend.current && prev && d.ok && prev.threads) ? { ...d, threads: prev.threads.concat(d.threads || []) } : d);
      }
      if (msg && msg.__akmailthread) { setMailThread(msg.__akmailthread); setMailThreadLoading(false); }
      if (msg && msg.__akmailact) {
        const r = msg.__akmailact, kind = mailActKind.current;
        setMailBusy('');
        if (!r.ok) {
          Alert.alert('Boîte mail', r.error || r.message || 'Action impossible.');
        } else if (kind === 'draft') {
          setMailDraft({ text: r.text || '', todo: r.todo || 0, n: Date.now() });
        } else if (kind === 'reply') {
          setMailDraft({ text: '', n: Date.now() });
          if (r.simulated) Alert.alert('Démonstration', 'Réponse rangée dans le fil : aucun e-mail n’est parti.');
          setMailOpenId((id) => { if (id) fetchMailThread(id); return id; });
        } else if (kind === 'category') {
          setMailOpenId((id) => { if (id) fetchMailThread(id); return id; });
        } else if (kind === 'sync') {
          if (r.more) { mailAct('sync', { action: 'sync' }); return; }
          // Une autre synchro de cette boîte tourne (tâche planifiée, collègue) : on attend
          // qu'elle finisse (4 s, 10 fois au plus) avant de recharger la liste, comme le site
          if (r.busy && mailSyncTries.current < 10) {
            mailSyncTries.current += 1;
            setMailBusy('sync');
            if (mailSyncTimer.current) clearTimeout(mailSyncTimer.current);
            mailSyncTimer.current = setTimeout(() => { mailSyncTimer.current = null; mailAct('sync', { action: 'sync' }); }, 4000);
            return;
          }
          mailSyncTries.current = 0;
          fetchMail(mailView, 1);
          if (typeof r.unread === 'number') setKpi((k) => k ? { ...k, mail_unread: r.unread } : k);
        } else {
          setMailOpenId(null); setMailThread(null); fetchMail(mailView, 1);
        }
      }
      if (msg && msg.__aksubinv) { setSubInv(msg.__aksubinv); setSubInvLoading(false); }
      if (msg && msg.__akquotes) { setQuotes(msg.__akquotes); setQuotesLoading(false); }
      if (msg && msg.__akstats) { setStats(msg.__akstats); setStatsLoading(false); }
      if (msg && msg.__aknotifs) { setNotifs(msg.__aknotifs); setNotifsLoading(false); }
      if (msg && msg.__akfounder) { setFounderData(msg.__akfounder); setFounderLoading(false); }
      if (msg && msg.__akfdorgs) { setFdOrgs(msg.__akfdorgs); setFdOrgsLoading(false); }
      if (msg && msg.__akfdaction) {
        setFdBusyId(0);
        const r = msg.__akfdaction;
        if (r.ok) {
          fetchFdOrgs(fdOrgsFilter); fetchFounder();
          if (r.action === 'extend_trial') Alert.alert('Essai prolongé', r.trial_ends ? 'Nouvelle fin d’essai : ' + r.trial_ends + '.' : 'C’est fait.');
          else if (r.action === 'resiliate') fdResiliated(r);
          else if (r.action === 'validate' && r.review && r.review.message) Alert.alert('Espace activé', r.review.message);   // demande de l'app iPhone
          else if (r.notice) Alert.alert('Association réactivée', r.notice);
        } else { Alert.alert('Action impossible', r.message || 'Réessaie dans un instant.'); }
      }
      if (msg && msg.__akfdorgdet) {
        const d = msg.__akfdorgdet;
        setFdOrgDetailLoading(false);
        // Échec (association supprimée, accès refusé : le message du serveur s'affiche) : retour d'où
        // l'on venait ; réponse d'une fiche quittée entre-temps pour une autre : ignorée
        if (d.ok === false) { if (fromNotifs('fdorgdetail')) backToNotifs(); else setMenuScreen('founder'); }
        else if (!(d.org && fdOrgDetailIdRef.current && Number(d.org.id) !== Number(fdOrgDetailIdRef.current))) setFdOrgDetail(d);
      }
      if (msg && msg.__akfdorgedit) {
        setFdOrgEditBusy(false);
        const r = msg.__akfdorgedit;
        if (r.ok) {
          if (fdOrgDetailIdRef.current) fetchFdOrgDetail(fdOrgDetailIdRef.current);
          if (r.action !== 'reset_2fa') { fetchFdOrgs(fdOrgsFilter); fetchFounder(); }
          if (r.action === 'extend_trial') Alert.alert('Essai prolongé', r.trial_ends ? 'Nouvelle fin d’essai : ' + r.trial_ends + '.' : 'C’est fait.');
          else if (r.action === 'resiliate') fdResiliated(r);
          else if (r.action === 'reset_2fa') Alert.alert('Double authentification réinitialisée', 'À la prochaine connexion, le mot de passe suffira ; elle pourra être réactivée dans Paramètres › Sécurité.');
          else if (r.plan_changed) Alert.alert('Formule mise à jour', (r.from || '—') + ' → ' + (r.to || '—') + (r.state && r.state.badge && (r.state.badge_tone === 'trial' || r.state.badge_tone === 'expired') ? '\n' + r.state.badge : '') + (r.warning ? '\n\n⚠️ ' + r.warning : ''));
          else if (r.action === 'validate' && r.review && r.review.message) Alert.alert('Espace activé', r.review.message);   // demande de l'app iPhone
          else if (r.notice) Alert.alert('Association réactivée', r.notice);
        } else { Alert.alert('Action impossible', r.message || 'Réessaie dans un instant.'); }
      }
      if (msg && msg.__akfdproj) { setFdProjects(msg.__akfdproj); setFdProjectsLoading(false); }
      if (msg && msg.__akfdactiv) { setFdActivity(msg.__akfdactiv); setFdActivityLoading(false); }
      if (msg && msg.__akfdpros) { setFdProspects(msg.__akfdpros); setFdProspectsLoading(false); }
      if (msg && msg.__akfdprosact) {
        setFdProspectsBusy(false);
        const r = msg.__akfdprosact;
        if (r && r.ok) {
          fetchFdProspects();
          if (fdProspectCloseRef.current) { fdProspectCloseRef.current(); fdProspectCloseRef.current = null; }
          if (r.added !== undefined) Alert.alert('Import terminé', r.added + ' ajouté(s), ' + r.skipped + ' ignoré(s) (doublons/invalides).');
        } else { Alert.alert('Opération impossible', (r && r.message) || 'Réessaie.'); }
      }
      if (msg && msg.__akfddir) { setFdDir(msg.__akfddir); setFdDirLoading(false); }
      if (msg && msg.__akfddiract) {
        setFdDirBusy(false);
        const r = msg.__akfddiract;
        if (r && r.ok) {
          if (r.promoted !== undefined) Alert.alert(r.promoted ? 'Ajouté à la prospection' : 'Déjà présent', r.promoted ? 'L\'association est dans la file de prospection conforme.' : 'Cette association était déjà dans la prospection.');
          // rafraîchit la liste courante
          if (fdDirNav.dept) fetchFdDir({ dept: fdDirNav.dept, category: fdDirNav.category || '', page: fdDirNav.page || 1 });
        } else { Alert.alert('Opération impossible', (r && r.message) || 'Réessaie.'); }
      }
      if (msg && msg.__akfdset) { setFdSettingsLoading(false); if (msg.__akfdset.ok === false) setMenuScreen('founder'); else setFdSettings(msg.__akfdset); }
      if (msg && msg.__akfdsetsave) {
        setFdSettingsBusy(false);
        if (msg.__akfdsetsave.ok) Alert.alert('Enregistré', 'Paramètres société mis à jour.');
        else Alert.alert('Erreur', msg.__akfdsetsave.message || 'Enregistrement impossible.');
      }
      if (msg && msg.__akfdplansm) { setFdPlansM(msg.__akfdplansm); setFdPlansMLoading(false); }
      if (msg && msg.__akfdplanact) {
        setFdPlansMBusy(false);
        const r = msg.__akfdplanact;
        if (r && r.ok) {
          // Les listes de limites et de fonctions (fields) restent celles de la dernière lecture
          if (r.plans) setFdPlansM((prev) => ({ ok: true, plans: r.plans, fields: (r.fields || (prev && prev.fields)) || undefined }));
          if (fdPlanCloseRef.current) { fdPlanCloseRef.current(); fdPlanCloseRef.current = null; }
          // Prix modifié sur une formule déjà reliée à Stripe : configuration à relancer sur le site
          if (r.warning) Alert.alert('Formule enregistrée', String(r.warning));
        } else if (r && r.error === 'forbidden') {
          Alert.alert('Formules', 'Réservé au Fondateur.');
        } else { Alert.alert('Opération impossible', (r && r.message) || 'Réessaie dans un instant.'); }
      }
      if (msg && msg.__akfdbill) { setFdBilling(msg.__akfdbill); setFdBillingLoading(false); }
      if (msg && msg.__akfdpay) {
        setFdBillBusy(0);
        const r = msg.__akfdpay;
        if (r.ok) {
          fetchFdBilling(fdBillingFilter); fetchFounder();
          // Paiement enregistré mais e-mail de confirmation non parti : prévenir le client soi-même
          if (r.warning) Alert.alert('E-mail non envoyé', String(r.warning));
        } else { Alert.alert('Action impossible', (r && r.message) || 'Réessaie dans un instant.'); }
      }
      if (msg && msg.__akfdstats) { setFdStats(msg.__akfdstats); setFdStatsLoading(false); }
      if (msg && msg.__akfdblog) { setFdBlog(msg.__akfdblog); setFdBlogLoading(false); }
      if (msg && msg.__akfdbloggen) {
        setBlogGenBusy(false);
        const r = msg.__akfdbloggen;
        if (r && r.ok) { setBlogGenMsg({ ok: true, title: r.title, url: r.url, published: r.published }); fetchFdBlog(fdBlogFilter); }
        else { setBlogGenMsg({ ok: false, error: (r && r.message) || 'Génération impossible.' }); }
      }
      if (msg && msg.__akfdblogbulk) {
        setBlogGenBusy(false);
        const r = msg.__akfdblogbulk;
        if (r && r.ok) { setBlogGenMsg({ ok: true, bulk: true, added: r.added, requested: r.requested }); fetchFdBlog(fdBlogFilter); }
        else { setBlogGenMsg({ ok: false, error: (r && r.message) || 'Génération impossible.' }); }
      }
      if (msg && msg.__akfdblogtopic) {
        setBlogTopicBusy(false);
        const r = msg.__akfdblogtopic;
        if (r && r.ok) { fetchFdBlog(fdBlogFilter); }
        else { Alert.alert('Programmation', (r && r.message) || 'Action impossible.'); }
      }
      if (msg && msg.__akfdsup) { setFdSupport(msg.__akfdsup); setFdSupportLoading(false); }
      if (msg && msg.__akfdthread) { setFdTicketLoading(false); if (msg.__akfdthread.ok === false) { if (fromNotifs('fdthread')) backToNotifs(); else setMenuScreen('founder'); } else setFdTicket(msg.__akfdthread); }
      if (msg && msg.__akfdreply) {
        setFdReplyBusy(false);
        const r = msg.__akfdreply;
        if (r && r.ok) { fetchFdThread(r.ticket_id); }
        else { Alert.alert('Support', (r && r.message) || 'Envoi impossible.'); }
      }
      if (msg && msg.__akfdcontacts) { setFdContacts(msg.__akfdcontacts); setFdContactsLoading(false); }
      if (msg && msg.__akfdctcthread) { setFdCtcThreadLoading(false); if (msg.__akfdctcthread.ok === false) { if (fromNotifs('fdctcthread')) backToNotifs(); else setMenuScreen('founder'); } else setFdCtcThread(msg.__akfdctcthread); }
      if (msg && msg.__akfdctcreply) {
        setFdCtcReplyBusy(false);
        const r = msg.__akfdctcreply;
        if (r && r.ok) { fetchFdCtcThread(r.contact_id); }
        else { Alert.alert('Contact', (r && r.message) || 'Envoi impossible.'); }
      }
      if (msg && msg.__akfdplans) {
        setFdPlans((msg.__akfdplans && msg.__akfdplans.plans) || []);
        if (msg.__akfdplans.ok === false) setFdCreateErr('Plans indisponibles : tire pour rafraîchir puis réessaie.');
      }
      if (msg && msg.__akfdcreate) {
        setFdCreateBusy(false);
        const r = msg.__akfdcreate;
        if (r && r.ok) { setFdCreateResult(r); fetchFounder(); }
        else { setFdCreateErr((r && r.message) || 'Création impossible.'); }
      }
      if (msg && msg.__aknotifread && msg.__aknotifread.ok) {
        const r = msg.__aknotifread;
        // platform_unread (fondateur) : absent d'un ancien serveur → valeur gardée
        // support_unread : compté sur les tickets (comme l'accueil) par un serveur qui renvoie aussi
        // platform_unread ; un ancien serveur le comptait sur des notifications jamais créées (0) et
        // faisait disparaître puis revenir le badge → on garde alors la valeur de l'accueil.
        const fresh = typeof r.platform_unread === 'number';
        setKpi((k) => k ? { ...k, notif_unread: r.notif_unread, msg_unread: r.msg_unread,
          support_unread: fresh && typeof r.support_unread === 'number' ? r.support_unread : k.support_unread,
          platform_unread: fresh ? r.platform_unread : k.platform_unread } : k);
      }
      if (msg && msg.__akcoti) { setCoti(msg.__akcoti); setCotiLoading(false); }
      if (msg && msg.__akgrants) { setGrantsData(msg.__akgrants); setGrantsLoading(false); }
      if (msg && msg.__akdash) { setDashData(msg.__akdash); setDashLoading(false); }
      if (msg && msg.__akassemblies) { setAssemblies(msg.__akassemblies); setSecLoading(false); }
      if (msg && msg.__akattendance) { setAttendance(msg.__akattendance); setSecLoading(false); }
      if (msg && msg.__akbroadcasts) { setBroadcasts(msg.__akbroadcasts); setSecLoading(false); }
      if (msg && msg.__aktickets) { setTickets(msg.__aktickets); setSecLoading(false); }
      // Relecture en échec (réseau) : le rapport déjà affiché (celui qui vient d'être généré) reste
      if (msg && msg.__akcoach) { setCoach((prev) => (msg.__akcoach.ok === false && prev && prev.report) ? prev : msg.__akcoach); setSecLoading(false); }
      if (msg && msg.__akcreds && msg.__akcreds.email && msg.__akcreds.password) { pendingCreds.current = msg.__akcreds; }
      if (msg && msg.__aklogout) { if (finishLogoutRef.current) finishLogoutRef.current(); }
      if (msg && msg.__akact) {
        if (actTimer.current) { clearTimeout(actTimer.current); actTimer.current = null; }
        setActBusy(null);
        const r = msg.__akact;
        if (r.ok) {
          fetchKpis();
          const t = detailTopRef.current && detailTopRef.current.type;
          if (t === 'invoice') fetchInvoices();
          else if (t === 'quote') fetchQuotes();
          else if (t === 'cotisation') fetchCoti();
          else if (t === 'grant') fetchGrants();
          else if (t === 'event') fetchEvents();
          if (r.message) Alert.alert('C\'est fait ✅', r.message);
          if (r.deleted) {
            // L'objet n'existe plus : recharger sa fiche renverrait une erreur.
            popDetail();
          } else if (r.invoice_id) {
            // Devis converti : on empile la facture créée. On NE rafraîchit PAS le devis en même
            // temps, sinon deux réponses de détail se croisent sur le sommet de pile.
            fetchInvoices(); fetchQuotes();
            pushDetail('invoice', r.invoice_id);
          } else if (r.archived) {
            popDetail();               // dossier archivé : il quitte la liste, on ferme la fiche
          } else {
            refreshDetail();           // la fiche se recharge avec le nouvel état
          }
        } else {
          Alert.alert('Action impossible', r.message || 'Réessayez dans un instant.');
        }
      }
      if (msg && msg.__akfile) {
        setFileBusy(false);
        const f = msg.__akfile;
        if (f.ok && f.data) shareDownloadedFile(f);
        else Alert.alert('Téléchargement', (typeof f.message === 'string' && f.message.trim()) ? f.message.trim() : 'Impossible de récupérer le fichier.');
      }
      if (msg && msg.__akpdf) {
        setPdfBusy(false);
        if (msg.__akpdf.ok && msg.__akpdf.data) sharePdfData(msg.__akpdf.data);
        // Réponse du serveur qui n'est pas un PDF (accès réservé, export déjà utilisé…) : son motif
        else Alert.alert('PDF', (typeof msg.__akpdf.message === 'string' && msg.__akpdf.message.trim()) ? msg.__akpdf.message.trim() : 'Impossible de récupérer le document.');
      }
      if (msg && msg.__akinvai) {
        // allowed:false (rôle sans accès à la facturation) : le motif du serveur, pas un texte vide
        const ia = msg.__akinvai;
        setInvAI(ia.ok
          ? (ia.allowed === false ? (ia.message || 'Réservé aux administrateurs et coordinateurs.') : (ia.analysis || 'Analyse indisponible.'))
          : (ia.message || 'Analyse indisponible.'));
        setInvAILoading(false);
      }
      if (msg && msg.__akstatsai) { setStatsCockpit(msg.__akstatsai && msg.__akstatsai.ok ? (msg.__akstatsai.cockpit || null) : null); setStatsCockpitLoading(false); }
      if (msg && msg.__akaccount) {
        // Échec de chargement : on ne laisse pas l'écran Compte en chargement infini → retour au menu (alerte déjà affichée)
        if (msg.__akaccount.ok === false) { setMenuScreen(null); } else setAccount(msg.__akaccount);
      }
      if (msg && msg.__akorgset) { setOrgSettings(msg.__akorgset); }
      if (msg && msg.__akorgsaved) {
        setOrgBusy(false);
        if (msg.__akorgsaved.ok) { setOrgDone(msg.__akorgsaved.message || 'Organisation mise à jour.'); fetchKpis(); }
        else setOrgErr(msg.__akorgsaved.message || 'Enregistrement impossible.');
      }
      if (msg && msg.__akpwsaved) {
        setPwBusy(false);
        if (msg.__akpwsaved.ok) {
          setPwDone(msg.__akpwsaved.message || 'Mot de passe mis à jour.');
          // Face ID : le nouveau mot de passe remplace l'ancien dans les identifiants mémorisés
          const npw = pwSentRef.current;
          if (npw) followCreds((account && account.account && account.account.email) || '', { password: npw });
        } else setPwErr(msg.__akpwsaved.message || 'Changement impossible.');
        pwSentRef.current = '';
      }
      if (msg && msg.__akaccountsaved) {
        setSettingsBusy(false);
        if (msg.__akaccountsaved.ok) {
          // E-mail de connexion modifié (email_changed ; ancien serveur : comparaison avec l'envoi) :
          // Face ID se connectera avec la nouvelle adresse
          const sent = acctSentRef.current;
          const changed = msg.__akaccountsaved.email_changed === true
            || (msg.__akaccountsaved.email_changed === undefined && !!sent && !!sent.before && !!sent.email && sent.before.toLowerCase() !== sent.email.toLowerCase());
          if (changed && sent && sent.email) followCreds(sent.before, { email: sent.email });
          Alert.alert('Enregistré', msg.__akaccountsaved.message || 'Profil mis à jour.'); fetchAccount();
        } else setSettingsErr(msg.__akaccountsaved.message || 'Erreur.');
        acctSentRef.current = null;
      }
      if (msg && msg.__aklogosaved) {
        setLogoBusy(false);
        if (msg.__aklogosaved.ok) { Alert.alert('Logo mis à jour ✅'); fetchAccount(); fetchKpis(); }
        else setSettingsErr(msg.__aklogosaved.message || 'Logo non enregistré.');
      }
      if (msg && msg.__akcoachgen) {
        setCoachGen(false);
        if (msg.__akcoachgen.ok) {
          const rep = msg.__akcoachgen.report || {};
          setCoach({ ok: true, allowed: true, report: rep });
          // Rapport sans semaine (le serveur la renvoie vide) : on relit le rapport enregistré,
          // qui la porte, pour que la ligne « Semaine … » ne disparaisse pas
          if (!rep.week) fetchCoach();
        } else Alert.alert('Coach IA', msg.__akcoachgen.message || 'Génération impossible.');
      }
      if (msg && msg.__akdeleted) {
        if (msg.__akdeleted.ok) { if (onClearCreds) onClearCreds(); Alert.alert('Compte supprimé', msg.__akdeleted.message || 'À bientôt.'); onExitToWelcome(); }
        else Alert.alert('Suppression', msg.__akdeleted.message || 'Erreur.');
      }
      if (msg && msg.__akaiconsent) {
        setAiSaving(false);
        const r = msg.__akaiconsent;
        const run = aiPending.current; aiPending.current = null;
        if (r.ok) {
          const v = r.consent === true ? true : (r.consent === false ? false : null);
          setAiConsent(v); aiConsentRef.current = v;
          setKpi((k) => (k ? { ...k, ai_consent: v } : k));
          if (v === true && run) run();
        } else {
          Alert.alert('Choix non enregistré', r.message || 'Réessayez dans un instant.');
        }
      }
      if (msg && msg.__akmsgact) {
        setMsgActBusy(false);
        const r = msg.__akmsgact;
        const kind = msgActKind.current;
        if (r.ok) {
          if (kind === 'delete' && openChannel) fetchChanMsgs(openChannel.id);
          Alert.alert(kind === 'delete' ? 'Message supprimé' : 'Message signalé', r.message || '');
        } else {
          Alert.alert(kind === 'delete' ? 'Suppression impossible' : 'Signalement impossible', r.message || 'Réessayez dans un instant.');
        }
      }
      if (msg && msg.__akmsgsent) {
        setSendingMsg(false);
        const r = msg.__akmsgsent;
        setMsgSendResult({ ok: !!r.ok, seq: (msgSendSeq.current += 1) });
        if (r.ok) {
          if (openChannel) fetchChanMsgs(openChannel.id);
        } else if (r.error === 'cgu_required' && lastSendRef.current) {
          askCgu({ ...lastSendRef.current, channel: openChannel });
        } else {
          Alert.alert('Message non envoyé', r.message || 'Réessayez dans un instant. Votre message a été conservé.');
        }
      }
      if (msg && msg.__akwrite) {
        if (formTimer.current) { clearTimeout(formTimer.current); formTimer.current = null; }
        setSubmitting(false);
        const w = msg.__akwrite;
        if (w.ok) {
          const created = form && form.type;
          // form.edit : { invoice, lines } pour une facture ou un devis, l'événement lui-même sinon
          const editId = (form && form.edit && form.edit.invoice) ? form.edit.invoice.id : 0;
          const editEventId = (created === 'event' && form.edit && form.edit.id) ? form.edit.id : 0;
          const editClientId = (created === 'client' && form.edit && form.edit.client) ? form.edit.client.id : 0;
          closeForm();
          Alert.alert('C\'est fait ✅', w.message || 'Enregistré avec succès.');
          // Rafraîchir les données concernées
          fetchKpis();
          if (created === 'member') fetchPeople(false);
          else if (created === 'client') {
            fetchPeople(true);
            // Fiche du client restée sous le formulaire : elle se recharge avec les nouvelles coordonnées
            const top = detailTopRef.current;
            if (editClientId && top && top.type === 'client' && String(top.id) === String(editClientId)) refreshDetail();
          }
          else if (created === 'invoice') { fetchInvoices(); if (editId) pushDetail('invoice', editId); }
          else if (created === 'quote') { fetchQuotes(); if (editId) pushDetail('quote', editId); }
          else if (created === 'project') fetchProjects();
          else if (created === 'expense') { fetchProjects(); if (expenseProject) pushDetail('project', expenseProject); }
          else if (created === 'payment') {
            fetchCoti(); setActive('menu'); setMenuScreen('cotisations');
            if (paymentCampaign) {
              // La fiche campagne est restée sous le formulaire : on la rafraîchit au lieu de
              // l'empiler une 2e fois (sinon le retour réaffichait des données d'avant le paiement).
              const top = detailTopRef.current;
              if (top && top.type === 'cotisation' && String(top.id) === String(paymentCampaign)) refreshDetail();
              else pushDetail('cotisation', paymentCampaign);
            }
          }
          else if (created === 'campaign') {
            fetchCoti(); setActive('menu'); setMenuScreen('cotisations');
            if (w.id) pushDetail('cotisation', w.id);   // on ouvre la campagne créée
          }
          else if (created === 'event') {
            fetchEvents(); setActive('menu'); setMenuScreen('agenda');
            // On ouvre la fiche : un événement lointain peut être hors de la première page de l'agenda
            const evId = w.id || editEventId;
            if (evId) pushDetail('event', evId);
          }
          else if (created === 'grant') {
            fetchGrants(); setActive('menu'); setMenuScreen('subventions');
            if (w.id) pushDetail('grant', w.id);   // on ouvre le dossier créé (étapes prêtes à cocher)
          }
        } else {
          setFormErr(w.message || 'Une erreur est survenue.');
        }
      }
    } catch (err) {}
  };
  onMessageRef.current = onMessage;

  // ── Page du site qui ne charge pas (WebView) ─────────────────────────
  const raiseNetErr = (err) => { webErrRef.current = err; setWebErr(err); };
  const clearNetErr = () => { webErrRef.current = null; setWebErr(null); };
  const onWebError = (e) => {
    const ne = (e && e.nativeEvent) || {};
    const kind = webErrorKind(ne.code, ne.description, ne.domain);
    // Chargement interrompu par l'app elle-même : la page en cours reste affichée
    if (!kind) { if (e && typeof e.preventDefault === 'function') e.preventDefault(); return; }
    lastLoadFailed.current = true;
    webDead.current = true; reviving.current = false;
    // Connexion en cours : le bouton ne reste pas sur « Connexion… » derrière l'avis
    pendingLogin.current = null; loginAttempted.current = false; setLoginBusy(false);
    raiseNetErr({ kind, url: ne.url || lastUrl.current || '', dead: true });
    failAllWatched();
  };
  // Panne du serveur (5xx) sur une page du site : même écran natif (la page reste chargée derrière)
  const onWebHttpError = (e) => {
    const ne = (e && e.nativeEvent) || {};
    const kind = httpErrorKind(ne.statusCode);
    if (!kind || (ne.url && !isAssokitUrl(ne.url))) return;
    if (loginAttempted.current) { pendingLogin.current = null; loginAttempted.current = false; setLoginBusy(false); }
    raiseNetErr({ kind, url: ne.url || lastUrl.current || '', dead: false });
  };
  const onWebLoadOk = () => {
    webDead.current = false; reviving.current = false;
    if (webErrRef.current && webErrRef.current.dead) clearNetErr();
    const q = injectQueue.current; injectQueue.current = [];
    q.forEach((js) => { if (webRef.current) webRef.current.injectJavaScript(js); });
  };
  // Moteur web arrêté par le système (mémoire) : Android fermerait l'app sans ce gestionnaire
  // (onRenderProcessGone) ; iPhone laisserait une page blanche (onContentProcessDidTerminate).
  const onWebCrash = () => { webDead.current = true; injectQueue.current = []; reloadWeb(lastUrl.current); };
  const retryNetError = () => { const u = webErrRef.current && webErrRef.current.url; clearNetErr(); reloadWeb(u); };
  const leaveNetError = () => {
    clearNetErr();
    if (!authedRef.current) { if (onExitToWelcome) onExitToWelcome(); return; }
    setWebMode(false);
  };
  leaveNetErrorRef.current = leaveNetError;

  // ── « Signaler cette réponse » (contenu produit par l'IA) ─────────────
  const openAiReport = (source, text) => {
    if (!text) return;
    setAiReportDone(''); setAiReportBusy(false);
    setAiReport({ source: source || 'autre', text });
  };
  const sendAiReport = (reason) => {
    if (!aiReport || aiReportBusy) return;
    if (!csrf) { inject(FETCH_CSRF_JS); Alert.alert('Un instant', 'Session en préparation, réessayez dans un instant.'); return; }
    setAiReportBusy(true);
    inject(postJS('/api/app-ai-report.php', { source: aiReport.source, excerpt: aiReport.text, reason: String(reason || '').trim().slice(0, 1000), csrf }, '__akaireport'));
  };
  const closeAiReport = () => { if (aiReportBusy) return; setAiReport(null); setAiReportDone(''); };

  const goTab = (tab) => {
    if (tab.key === 'add') { if (canQuickCreate) setQuickOpen(true); return; }
    notifReturn.current = null;
    clearDetail();
    closeForm();
    if (tab.key === 'menu') { setActive('menu'); setWebMode(false); setMenuScreen(null); setOpenChannel(null); return; }
    // Onglets natifs : accueil / projets / factures / people
    setMenuScreen(null);
    setActive(tab.key);
    setWebMode(false);
  };

  const onQuick = (a) => {
    if (a.form) { openForm(a.form); return; }
    if (a.screen) { setQuickOpen(false); clearDetail(); openMenuScreen(a.screen); return; }
    setQuickOpen(false);
    clearDetail();
    setWebMode(true);
    inject(gotoJS(a.path));
  };

  const onGoto = (path) => {
    clearDetail();
    closeForm();
    if (path === '/projets') { setMenuScreen(null); setActive('projets'); setWebMode(false); return; }
    if (path === '/adherents' && !isTpe) { setMenuScreen(null); setActive('people'); setWebMode(false); return; }
    if (path === '/mon-asso-clients' && isTpe) { setMenuScreen(null); setActive('people'); setWebMode(false); return; }
    if (path === '/mon-asso-factures') { setMenuScreen(null); setActive('factures'); setWebMode(false); return; }
    if (path === '/mon-asso-devis') { openMenuScreen('devis'); return; }
    if (path === '/mon-asso-stats') { openMenuScreen('stats'); return; }
    if (path === '/dashboard') { openMenuScreen('dashboard'); return; }
    if (path === '/agenda') { openMenuScreen('agenda'); return; }
    if (path === '/messages') { openMenuScreen('messages'); return; }
    setWebMode(true);
    inject(gotoJS(path));
  };

  // Ouvre une page web depuis une fiche détail (PDF, édition, mailto…)
  const openWeb = (path) => {
    // mailto:/tel: -> deleguer a l'OS (la WebView Android ne sait pas les ouvrir)
    if (/^(mailto:|tel:)/.test(path)) {
      Linking.openURL(path).catch(() => {});
      return;
    }
    // Lien externe (hors assokit.fr) -> ouvrir dans le navigateur systeme
    if (/^https?:\/\//.test(path) && !isAssokitUrl(path)) {
      Linking.openURL(path).catch(() => {});
      return;
    }
    clearDetail();
    closeForm();
    setMenuScreen(null);
    setWebMode(true);
    if (/^https?:\/\//.test(path)) {
      inject("(function(){ try { window.location.href=" + JSON.stringify(path) + "; } catch(e){} })(); true;");
    } else {
      inject(gotoJS(path));
    }
  };

  // Déconnexion propre : on ferme la session côté serveur en arrière-plan,
  // on efface TOUT (identifiants mémorisés + état auto-login) puis on revient
  // à l'écran d'accueil natif (jamais le site à l'écran, jamais de re-connexion auto).
  const doLogout = useCallback(() => {
    // Empêche tout ré-atterrissage automatique (fondateur / auto-login) pendant le démontage
    autoLoginTried.current = true;
    founderInit.current = true;
    // IMPORTANT : on NE bascule PAS authed=false ici. Sinon tous les écrans natifs
    // disparaissent et la WebView (qui charge /deconnexion.php) apparaît en clair
    // → c'est ce "flash de page web fondateur" que tu voyais. On couvre plutôt tout
    // avec un voile natif "Déconnexion…" pendant qu'on ferme la session côté serveur.
    setLoggingOut(true);
    setMenuScreen(null); setOpenChannel(null); clearDetail(); closeForm(); setWebMode(false);
    // Déconnexion serveur via fetch (même session) : on attend la réponse (ou 3 s max) AVANT le
    // démontage, sinon le cookie pouvait rester valide → auto-connexion sans mot de passe.
    // Le jeton push de CET appareil est retiré (sans jeton : rien sur iPhone ; sur Android, le
    // serveur retire les jetons Android du compte, réenregistrés à leur prochain lancement).
    inject(fetchJS('/deconnexion.php' + (pushToken ? '?push_token=' + encodeURIComponent(pushToken) : ''), '__aklogout'));
    if (logoutTimer.current) clearTimeout(logoutTimer.current);
    logoutTimer.current = setTimeout(() => finishLogoutRef.current && finishLogoutRef.current(), 3000);
  }, [inject, clearDetail, closeForm, pushToken]);

  // Teardown complet côté racine : efface SecureStore + autoCreds + retour Welcome.
  // (onLogout fait clearCreds + setAutoCreds(null) + setPath(null) ; fallback si absent)
  const finishLogout = useCallback(() => {
    if (logoutTimer.current) { clearTimeout(logoutTimer.current); logoutTimer.current = null; }
    if (onLogout) onLogout();
    else { if (onClearCreds) onClearCreds(); if (onExitToWelcome) onExitToWelcome(); }
  }, [onLogout, onClearCreds, onExitToWelcome]);
  useEffect(() => { finishLogoutRef.current = finishLogout; }, [finishLogout]);

  const openProject = (id) => pushDetail('project', id);
  const openInvoice = (id) => pushDetail('invoice', id);
  const openPerson = (id) => pushDetail(isTpe ? 'client' : 'member', id);

  const detailTop = stack.length ? stack[stack.length - 1] : null;
  const detailTopRef = useRef(null);
  useEffect(() => { detailTopRef.current = detailTop; }, [detailTop]);
  const showForm = !!form && authed;
  const showMenu = active === 'menu' && authed && !webMode && !detailTop && !showForm;
  const showHome = active === 'accueil' && authed && !webMode && !detailTop && !showForm;
  const showProjects = active === 'projets' && authed && !webMode && !detailTop && !showForm;
  const showInvoices = active === 'factures' && authed && !webMode && !detailTop && !showForm;
  const showPeople = active === 'people' && authed && !webMode && !detailTop && !showForm;
  const showDetail = !!detailTop && authed && !webMode && !showForm;
  const showWeb = !showHome && !showProjects && !showInvoices && !showPeople && !showDetail && !showForm && !showMenu;
  // Association suspendue : seuls les écrans natifs du compte personnel restent ouverts
  const suspendAllowed = authed && !webMode && !detailTop && !showForm && active === 'menu' && (menuScreen === 'settings' || menuScreen === 'security');
  const showSuspended = !!orgSuspended && !authPage && !loggingOut && !suspendAllowed;
  // Page du site en échec : l'avis natif couvre tout quand la WebView est perdue (les écrans natifs en
  // dépendent), ou quand la page en panne est celle qu'on regarde (ou la connexion)
  const showNetErr = !!webErr && !loggingOut && (webErr.dead || showWeb || !authed);
  netErrShown.current = showNetErr;

  // Mises à jour OTA : ce que fait l'utilisateur en ce moment (ota.js › isSafeMoment). Formulaire
  // ouvert, message en cours, envoi, page du site affichée… : jamais de rechargement automatique.
  const otaBusy = !!(submitting || loginBusy || actBusy || settingsBusy || orgBusy || pwBusy || logoBusy || fileBusy || pdfBusy
    || scanning || msgActBusy || aiSaving || aiReportBusy || fdReplyBusy || fdCtcReplyBusy || fdOrgEditBusy || fdCreateBusy
    || blogGenBusy || blogTopicBusy || mailBusy || coachGen || fdDirBusy || fdProspectsBusy || fdPlansMBusy || fdSettingsBusy
    || fdBillBusy || fdBusyId);
  useEffect(() => {
    OTA_UI.shell = {
      authed, tab: active, menuScreen, form: !!form, submitting: !!submitting, sending: !!sendingMsg, busy: otaBusy,
      webMode: !!webMode || showWeb, authPage: !!authPage, loggingOut: !!loggingOut, chatOpen: !!openChannel,
      mailThread: !!mailOpenId, mailDraft: !!mailDraft, aiReport: !!aiReport,
    };
  });
  useEffect(() => () => { OTA_UI.shell = null; }, []);

  // Zone de statut : sur l'accueil elle prolonge le dégradé vert de l'en-tête.
  // Deux SafeAreaView superposées — la première (flex: 0) ne couvre que l'encoche,
  // la seconde le reste. Sans ça, iOS laissait un bandeau blanc au-dessus du
  // dégradé et Android gardait le vert pâle de l'ancienne maquette.
  // Android (bord à bord, Expo SDK 57) : ces SafeAreaView n'y font rien et StatusBar.backgroundColor
  // n'a plus d'effet. La zone de la barre d'état est donc une bande de la teinte voulue (vert foncé
  // sur l'accueil, sinon icônes blanches sur fond blanc), et le bas réserve la hauteur de la barre de
  // navigation (useSystemInsets) : onglets, boutons « Enregistrer » et zone de saisie restent au-dessus.
  const topTint = showHome ? HEAD_GRAD[0] : '#fff';
  const sys = useSystemInsets();
  const isAndroid = Platform.OS === 'android';
  return (
    <>
    <SafeAreaView style={{ flex: 0, backgroundColor: topTint }} />
    <SafeAreaView style={[styles.safe, isAndroid && { paddingTop: 0, paddingBottom: sys.bottom }]}>
      {isAndroid && <View style={{ height: sys.top, backgroundColor: topTint }} />}
      <StatusBar barStyle={showHome ? 'light-content' : 'dark-content'} backgroundColor={topTint} />
      <View style={styles.webWrap}>
        <WebView
          key={'web' + webKey}
          ref={webRef}
          source={{ uri: webSrc }}
          onLoadStart={() => {
            setLoading(true);
            lastLoadFailed.current = false;
            // Nouvelle page : l'avis d'une panne serveur (5xx) de la page précédente n'a plus lieu d'être
            if (webErrRef.current && !webErrRef.current.dead) clearNetErr();
          }}
          onLoad={onWebLoadOk}
          onError={onWebError}
          onHttpError={onWebHttpError}
          renderError={(domain, code, desc) => <NetErrorScreen kind={webErrorKind(code, desc, domain) || 'server'} onRetry={retryNetError} />}
          onRenderProcessGone={onWebCrash}
          onContentProcessDidTerminate={onWebCrash}
          onLoadEnd={() => {
            setLoading(false);
            // Chargement en échec : ni connexion automatique ni lecture de page (l'avis natif est affiché)
            if (lastLoadFailed.current) { lastLoadFailed.current = false; return; }
            const u = lastUrl.current || '';
            if (/\/(connexion|login|signup|mot-de-passe|verifier-email)/.test(u)) {
              inject(LOGIN_CSS);
            }
            if (/\/changer-mot-de-passe/.test(u)) inject(CAPTURE_NEWPW_JS);
            // Pas sur /connexion-2fa : ni capture ni connexion automatique sur la page du code
            if (/\/(connexion(?!-2fa)|login)/.test(u)) {
              inject(CAPTURE_CREDS_JS);
              if (pendingLogin.current) {
                const c = pendingLogin.current; pendingLogin.current = null;
                inject(autoLoginJS(c.email, c.password));
              } else {
                // Page /connexion chargée sans soumission en attente : on lit le motif d'un refus
                // (ou l'avis de suspension) affiché par le serveur
                if (/\/connexion(\.php)?\/?([?#]|$)/.test(u)) inject(LOGIN_PAGE_JS);
                if (autoCreds && !autoLoginTried.current) { autoLoginTried.current = true; inject(autoLoginJS(autoCreds.email, autoCreds.password)); }
              }
            }
            if (!webMode && authed && active === 'accueil') fetchKpis();
          }}
          onNavigationStateChange={onNav}
          onMessage={onMessage}
          allowsBackForwardNavigationGestures
          pullToRefreshEnabled
          domStorageEnabled
          javaScriptEnabled
          sharedCookiesEnabled
          originWhitelist={['https://*']}
          onShouldStartLoadWithRequest={(req) => {
            const u = (req && req.url) || '';
            // Schemas non-http (mailto:, tel:, geo:…) -> deleguer a l'OS
            if (/^(mailto:|tel:|sms:|geo:|maps:)/i.test(u)) { Linking.openURL(u).catch(() => {}); return false; }
            // Déconnexion demandée par une page du site (« Se déconnecter » de changer-mot-de-passe et de
            // l'avis de droits, « Annuler » du code 2FA…) : même chemin que le bouton natif. doLogout
            // envoie le jeton push de CE téléphone, qui ne reçoit plus les notifications du compte ;
            // la page chargée sans jeton ne retirait rien sur iPhone.
            // Chemin seul, ancré (isLogoutUrl) : « /connexion?next=/deconnexion » ou « /blog/deconnexion »
            // ne déconnectent pas
            if (isLogoutUrl(u)) { if (!loggingOut) doLogout(); return false; }
            // Lien externe (hors assokit.fr) -> navigateur systeme, pas dans la WebView applicative
            if (/^https?:\/\//i.test(u) && !isAssokitUrl(u)) { Linking.openURL(u).catch(() => {}); return false; }
            // Paiements en ligne reçus par les associations (cotisations, dons, factures : Stripe Connect) :
            // jamais payés dans l'application (Apple 3.1.1 / 3.2.2, Google Play) -> navigateur du téléphone.
            // Le serveur ne crée de toute façon aucune page de paiement pour l'agent « AssokitApp ».
            if (PAY_PAGE_RE.test(u)) { Linking.openURL(u).catch(() => {}); return false; }
            // /signup reste ouverte sur iPhone : signup.php y sert la demande de création d'espace
            // (IOS_SIGNUP_REQUEST), sans essai ni prix.
            // Conformité stores (Apple 3.1.1 / Google) : on ne charge JAMAIS une page
            // de tarifs / d'abonnement Assokit dans l'app -> redirection vers le dashboard.
            // /abonnement manquait : la page existe, elle est liée depuis la barre
            // latérale, et elle redirige côté serveur vers /mon-asso-plan — on la
            // bloque en amont plutôt que de compter sur l'interception d'une
            // redirection 302, que la WebView ne signale pas toujours.
            // /mon-asso-paiement couvre aussi /mon-asso-paiement-success (limite de mot).
            // /mon-asso-facturation reste autorisée : c'est la facturation de
            // l'association à ses propres clients, pas un achat Assokit.
            if (/\/(tarifs|abonnement|mon-asso-plan|mon-asso-paiement|mon-asso-abonnement|mon-asso-annuler-abonnement)(\b|\/|\?|$)/i.test(u)) {
              inject(gotoJS('/dashboard'));
              return false;
            }
            // Pages de présentation (prix de l'offre) : jamais dans l'app (MARKETING_URL_RE). Le
            // tableau de bord renvoie lui-même vers /connexion quand personne n'est connecté.
            if (MARKETING_URL_RE.test(u)) {
              inject(gotoJS('/dashboard'));
              return false;
            }
            return true;
          }}
          onFileDownload={onFileDownload}
          setSupportMultipleWindows={false}
          applicationNameForUserAgent="AssokitApp/1.0"
          injectedJavaScript={APP_ONLY_CSS}
          style={styles.web}
        />
        {fileBusy ? (
          // Fichier demandé par une page du site, en cours de récupération (onFileDownload)
          <View pointerEvents="none" style={{ position: 'absolute', left: 0, right: 0, bottom: 28, alignItems: 'center' }}>
            <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: 'rgba(11,26,19,0.85)', borderRadius: 18, paddingVertical: 9, paddingHorizontal: 14 }}>
              <ActivityIndicator size="small" color="#fff" />
              <Text style={{ color: '#fff', fontSize: 13, fontWeight: '600' }}>Préparation du fichier…</Text>
            </View>
          </View>
        ) : null}
        {showHome && (
          <View style={styles.homeOverlay}>
            {isMairie ? (
              <NativeMairieHome data={kpi} loading={kpiLoading} onRefresh={fetchKpis} notifCount={notifCount}
                onNotifs={() => { notifsBack.current = null; openMenuScreen('notifications'); }} onAccount={() => openMenuScreen('settings')} onLogout={doLogout}
                onOpenSpace={(p) => { clearDetail(); closeForm(); setMenuScreen(null); setWebMode(true); inject(gotoJS(/^\/[A-Za-z0-9]/.test(String(p)) ? p : '/mairie-dashboard')); }} />
            ) : (
              <NativeHome data={kpi} loading={kpiLoading} onRefresh={fetchKpis} onGoto={onGoto} profile={profile} error={kpiError}
                onQuick={onQuick} quickActions={QUICK_ACTIONS} onNotifs={() => { notifsBack.current = null; openMenuScreen('notifications'); }}
                notifCount={notifCount}
                showMail={!!kpi && (kpi.mail_access === true || (kpi.mail_access === undefined && canManageOrg)) && kpi.mail_locked !== true}
                onMail={() => openMenuScreen('mail')} />
            )}
          </View>
        )}
        {showProjects && (
          <View style={styles.homeOverlay}>
            <NativeProjects data={projects} loading={projLoading} onRefresh={fetchProjects} onOpen={openProject} onNew={() => openForm('project')}
              onBack={TABS.some((t) => t.key === 'projets') ? undefined : backToHub} />
          </View>
        )}
        {showInvoices && (
          <View style={styles.homeOverlay}>
            <NativeInvoices data={invoices} loading={invLoading} onRefresh={fetchInvoices} onOpen={openInvoice} onNew={canBill ? () => openForm('invoice') : undefined}
              onBack={TABS.some((t) => t.key === 'factures') ? undefined : backToHub}
              aiText={invAI} aiLoading={invAILoading} onAnalyze={() => withAi('analyser vos factures', onAnalyzeInvoices)} aiOff={aiOff} aiLocked={aiLocked} onAiReport={openAiReport}
              onMore={fetchInvoicesMore} moreLoading={invMoreLoading} />
          </View>
        )}
        {showPeople && (
          <View style={styles.homeOverlay}>
            <NativePeople
              mode={isTpe ? 'clients' : 'members'}
              data={people}
              loading={peopleLoading}
              onRefresh={() => fetchPeople(isTpe)}
              onOpen={openPerson}
              onNew={(isTpe ? canBill : canAddMember) ? () => openForm(isTpe ? 'client' : 'member') : undefined}
            />
          </View>
        )}
        {showForm && (
          <View style={styles.homeOverlay}>
            {form.type === 'member' && (
              <MemberForm onBack={closeForm} onSubmit={(d) => submitForm('member', d)} submitting={submitting} error={formErr} canAdmin={(kpi && kpi.role) === 'admin'} canCoord={canManageOrg} />
            )}
            {form.type === 'client' && (
              <ClientForm edit={form.edit} onBack={closeForm} onSubmit={(d) => submitForm('client', d)} submitting={submitting} error={formErr} />
            )}
            {(form.type === 'invoice' || form.type === 'quote') && (
              <BillingForm mode={form.type} edit={form.edit} onBack={closeForm} onSubmit={(d) => submitForm(form.type, d)} submitting={submitting} error={formErr} clients={pickClients}
                defaultDueDays={invoices && invoices.default_due_days} />
            )}
            {form.type === 'project' && (
              <ProjectForm onBack={closeForm} onSubmit={(d) => submitForm('project', d)} submitting={submitting} error={formErr} folders={folders} members={projMembers}
                canCreateFolders={folderRights.create} canViewFinances={folderRights.finances} />
            )}
            {form.type === 'expense' && (
              <ExpenseForm onBack={closeForm} onSubmit={(d) => submitForm('expense', d)} submitting={submitting} error={formErr}
                projects={((projects && projects.projects) || []).filter((pr) => pr.can_add_expense !== false)}
                teamOnly={((projects && projects.projects) || []).some((pr) => pr.can_add_expense === false)} preProject={expenseProject}
                scanData={scanData} scanning={scanning} onScan={(pid) => withAi('lire la facture photographiée', () => pickAndScan(pid))} aiOff={aiOff} aiLocked={aiLocked} onAiReport={openAiReport} />
            )}
            {form.type === 'campaign' && (
              <CampaignForm onBack={closeForm} onSubmit={(d) => submitForm('campaign', d)} submitting={submitting} error={formErr} />
            )}
            {form.type === 'payment' && (
              <CotisationPaymentForm onBack={closeForm} onSubmit={(d) => submitForm('payment', d)} submitting={submitting} error={formErr}
                campaigns={pickCampaigns} members={pickMembers} preCampaign={paymentCampaign} />
            )}
            {form.type === 'event' && (
              <EventForm onBack={closeForm} onSubmit={(d) => submitForm('event', d)} submitting={submitting} error={formErr}
                projects={pickProjects} edit={form.edit} />
            )}
            {form.type === 'grant' && (
              <GrantForm onBack={closeForm} onSubmit={(d) => submitForm('grant', d)} submitting={submitting} error={formErr} projects={pickProjects} />
            )}
          </View>
        )}
        {showMenu && (
          <View style={styles.homeOverlay}>
            {menuScreen === 'agenda' ? (
              <NativeAgenda data={events} loading={eventsLoading} onRefresh={fetchEvents} onOpen={(id) => pushDetail('event', id)}
                onNew={canCreateEvent ? () => openForm('event') : undefined} onBack={menuBack}
                onMore={fetchEventsMore} moreLoading={eventsMoreLoading} />
            ) : menuScreen === 'subinvoices' ? (
              <NativeSubInvoices data={subInv} loading={subInvLoading} onRefresh={fetchSubInv} onBack={menuBack} onWeb={openWeb} trial={orgTrialInfo(kpi)} />
            ) : menuScreen === 'devis' ? (
              <NativeQuotes data={quotes} loading={quotesLoading} onRefresh={fetchQuotes} onOpen={(id) => pushDetail('quote', id)} onNew={canBillQuotes ? () => openForm('quote') : undefined} onBack={menuBack} />
            ) : menuScreen === 'stats' ? (
              <NativeStats data={stats} loading={statsLoading} onRefresh={fetchStats} onBack={menuBack}
                cockpit={statsCockpit} cockpitLoading={statsCockpitLoading} onCockpit={() => withAi('analyser vos chiffres', onCockpit)} aiOff={aiOff} aiLocked={aiLocked} onAiReport={openAiReport} />
            ) : menuScreen === 'members' ? (
              <NativePeople mode="members" data={people} loading={peopleLoading} onRefresh={() => fetchPeople(false)}
                onOpen={(id) => pushDetail('member', id)} onNew={canAddMember ? () => openForm('member') : undefined} onBack={menuBack} />
            ) : menuScreen === 'clients' ? (
              <NativePeople mode="clients" data={people} loading={peopleLoading} onRefresh={() => fetchPeople(true)}
                onOpen={(id) => pushDetail('client', id)} onNew={canBill ? () => openForm('client') : undefined} onBack={menuBack} />
            ) : menuScreen === 'notifications' ? (
              <NativeNotifications data={notifs} loading={notifsLoading} onRefresh={fetchNotifs} onPress={onNotifPress} onMarkAllRead={onMarkAllRead}
                onDetail={(n) => { readNotif(n); showNotifDetail(n); }}
                onBack={() => { if (notifsBack.current === 'founder') openMenuScreen('founder'); else setMenuScreen(null); }}
                platformWeb={notifs && notifs.ok !== false && notifs.platform_unread === undefined && kpi ? (kpi.platform_unread || 0) : 0}
                onPlatformWeb={() => openWeb('/super-admin/notifications')} />
            ) : menuScreen === 'notifdetail' ? (
              <NativeNotifDetail n={notifDetail} onBack={() => setMenuScreen('notifications')} onWeb={openWeb}
                onOpen={(t) => { if (!openNotifTarget(t, 'list')) Alert.alert('Notification', 'Cet élément ne s’ouvre pas dans l’application.'); }} />
            ) : menuScreen === 'cotisations' ? (
              <NativeCotisations data={coti} loading={cotiLoading} onRefresh={fetchCoti} onBack={menuBack}
                onNew={() => openForm('payment')} onNewCampaign={() => openForm('campaign')} canManage={canManageOrg} onOpen={(id) => pushDetail('cotisation', id)} />
            ) : menuScreen === 'organization' ? (
              <NativeOrgSettings data={orgSettings} onBack={() => openMenuScreen('settings')} onSubmit={saveOrgSettings} onRetry={() => { setOrgSettings(null); fetchOrgSettings(); }}
                busy={orgBusy} error={orgErr} done={orgDone} />
            ) : menuScreen === 'security' ? (
              <NativeSecurity onBack={() => openMenuScreen('settings')} onSubmit={changePassword}
                busy={pwBusy} error={pwErr} done={pwDone} />
            ) : menuScreen === 'dashboard' ? (
              <NativeDashboard data={dashData} loading={dashLoading} onRefresh={fetchDash} onBack={menuBack}
                onOpenProject={(id) => pushDetail('project', id)} onOpenGrant={(id) => pushDetail('grant', id)} onGoto={onGoto} />
            ) : menuScreen === 'subventions' ? (
              <NativeGrants data={grantsData} loading={grantsLoading} onRefresh={fetchGrants} onBack={menuBack}
                onNew={() => openForm('grant')} canManage={canManageOrg} onOpen={(id) => pushDetail('grant', id)} />
            ) : menuScreen === 'assemblies' ? (
              <GatedList title="Assemblées" data={assemblies} loading={secLoading} onRefresh={fetchAssemblies} onBack={menuBack}
                itemsKey="items" emptyIcon="clipboard-outline" emptyLabel="Aucune assemblée"
                renderStats={(s) => (<View style={styles.miniKpiRow}><View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.total || 0}</Text><Text style={styles.miniKpiLbl}>Total</Text></View><View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.upcoming || 0}</Text><Text style={styles.miniKpiLbl}>À venir</Text></View></View>)}
                renderItem={(it) => (<StatusItemCard key={it.id} title={it.title} sub={[it.type, it.date, it.location].filter(Boolean).join(' · ')} statusLabel={it.status_label} kind={it.status_kind} />)} />
            ) : menuScreen === 'attendance' ? (
              <GatedList title="Émargement" data={attendance} loading={secLoading} onRefresh={fetchAttendance} onBack={menuBack}
                itemsKey="items" emptyIcon="checkbox-outline" emptyLabel="Aucune session"
                renderStats={(s) => (<View style={styles.miniKpiRow}><View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.open || 0}</Text><Text style={styles.miniKpiLbl}>Ouvertes</Text></View><View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.records || 0}</Text><Text style={styles.miniKpiLbl}>Signatures</Text></View></View>)}
                renderItem={(it) => (<StatusItemCard key={it.id} title={it.title} sub={[it.date, it.location, it.nb_signed + ' signature' + (it.nb_signed > 1 ? 's' : '')].filter(Boolean).join(' · ')} statusLabel={it.is_open ? 'Ouverte' : 'Fermée'} kind={it.is_open ? 'done' : 'off'} />)} />
            ) : menuScreen === 'broadcasts' ? (
              <GatedList title="Communication" data={broadcasts} loading={secLoading} onRefresh={fetchBroadcasts} onBack={menuBack}
                itemsKey="items" emptyIcon="mail-outline" emptyLabel="Aucune diffusion"
                renderStats={(s) => (<View style={styles.miniKpiRow}><View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.sent || 0}</Text><Text style={styles.miniKpiLbl}>Envoyées</Text></View><View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.nb || 0}</Text><Text style={styles.miniKpiLbl}>Total</Text></View></View>)}
                renderTop={(d) => (d && d.email_quota && d.email_quota.text ? (
                  // Volume d'e-mails groupés du mois (formule) : information neutre, sans prix ni bouton
                  <View style={[styles.dLockCard, { marginTop: 4, marginBottom: 12 }]} accessible accessibilityLabel={d.email_quota.text}>
                    <Ionicons name={d.email_quota.full ? 'lock-closed-outline' : 'mail-outline'} size={18} color="#5F6D66" />
                    <View style={{ flex: 1 }}>
                      <Text style={[styles.dLockTxt, { fontWeight: '700', color: INK }]}>{d.email_quota.text}</Text>
                      {d.email_quota.note ? <Text style={[styles.dLockTxt, { marginTop: 4, fontSize: 12 }]}>{d.email_quota.note}</Text> : null}
                    </View>
                  </View>
                ) : null)}
                renderItem={(it) => (<StatusItemCard key={it.id} title={it.subject} sub={[it.date, it.nb_sent ? it.nb_sent + ' envoyé' + (it.nb_sent > 1 ? 's' : '') : ''].filter(Boolean).join(' · ')} statusLabel={it.status_label} kind={it.status_kind} />)} />
            ) : menuScreen === 'tickets' ? (
              <GatedList title="Support" data={tickets} loading={secLoading} onRefresh={fetchTickets} onBack={menuBack}
                itemsKey="items" emptyIcon="help-buoy-outline" emptyLabel="Aucun ticket"
                renderStats={(s) => (<View style={styles.miniKpiRow}><View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.open || 0}</Text><Text style={styles.miniKpiLbl}>Ouverts</Text></View><View style={styles.miniKpi}><Text style={styles.miniKpiVal}>{s.nb || 0}</Text><Text style={styles.miniKpiLbl}>Total</Text></View></View>)}
                renderTop={() => (
                  <TouchableOpacity accessibilityRole="button" style={[styles.dPrimaryBtn, { marginTop: 0, marginBottom: 14 }]} activeOpacity={0.85} onPress={() => openSupportWeb('/support/nouveau')}>
                    <Ionicons name="create-outline" size={18} color="#fff" />
                    <Text style={styles.dPrimaryBtnTxt}>Écrire au support</Text>
                  </TouchableOpacity>
                )}
                renderItem={(it) => (<StatusItemCard key={it.id} title={it.title} sub={it.unread ? (it.date ? it.date + ' · ' : '') + 'Nouvelle réponse du support' : it.date}
                  statusLabel={it.status_label} kind={it.status_kind} unread={!!it.unread}
                  onPress={() => openSupportWeb('/support/ticket/' + it.id, it)} />)} />
            ) : menuScreen === 'coach' ? (
              <NativeCoach data={coach} loading={secLoading} generating={coachGen} onGenerate={() => withAi('rédiger le bilan du coach', generateCoach)} aiOff={aiOff} onAiReport={openAiReport} onRefresh={fetchCoach} onBack={menuBack} />
            ) : menuScreen === 'settings' ? (
              <NativeSettings data={account} onBack={menuBack} onSave={saveAccount} saving={settingsBusy} error={settingsErr}
                onLogo={uploadLogo} logoBusy={logoBusy} onDelete={deleteAccount} onWeb={openWeb} onNav={openMenuScreen}
                onLegal={(p) => { openWeb(p); webReturnRef.current = 'settings'; }}
                onLogout={doLogout} plan={kpi ? { label: kpi.plan_label || '', trial: orgTrialInfo(kpi) } : null}
                aiConsent={aiConsent} aiSaving={aiSaving}
                onAiConsent={(v) => (v ? askAiConsent('lire une facture, analyser vos chiffres ou rédiger un texte', null) : saveAiConsent(false))} />
            ) : menuScreen === 'mail' ? (
              mailOpenId ? (
                <NativeMailThread data={mailThread} loading={mailThreadLoading} busy={mailBusy} draft={mailDraft}
                  onBack={mailClose} onRefresh={() => fetchMailThread(mailOpenId)}
                  onReply={(id, to, body) => mailAct('reply', { action: 'reply', thread_id: id, to, body })}
                  onDraft={(id, consigne, ton, texte) => withAi('rédiger ce brouillon de réponse', () => mailAct('draft', { action: 'draft', thread_id: id, consigne, ton: ton || 'auto', improve: texte ? 1 : 0, body: texte || '' }))}
                  aiOff={aiOff} onAiReport={openAiReport}
                  onAction={(act, id) => mailAct(act, { action: act, thread_id: id })}
                  onCategory={(id, cid) => mailAct('category', { action: 'category', thread_id: id, category_id: cid })} />
              ) : (
                <NativeMailbox data={mail} loading={mailLoading} view={mailView} syncing={mailBusy === 'sync'}
                  onView={mailSetView} onSearch={mailSearch} onOpen={mailOpen}
                  onMore={() => fetchMail(mailView, mailPage.current + 1)}
                  onSync={() => {
                    if (mailSyncTimer.current) { clearTimeout(mailSyncTimer.current); mailSyncTimer.current = null; }
                    mailSyncTries.current = 0; mailAct('sync', { action: 'sync' });
                  }}
                  onConnect={(url) => Linking.openURL(url).catch(() => Alert.alert('Boîte mail', 'Impossible d’ouvrir le navigateur pour connecter la boîte.'))}
                  onBack={menuBack} />
              )
            ) : menuScreen === 'messages' ? (
              openChannel ? (
                <NativeChat channel={openChannel} data={chanMsgs} loading={chanLoading} sending={sendingMsg} sendResult={msgSendResult}
                  onBack={() => { if (fromNotifs('messages')) backToNotifs(); else setOpenChannel(null); }} onSend={sendMessage} onRefresh={() => fetchChanMsgs(openChannel.id)}
                  onMsgAction={msgAction} msgActBusy={msgActBusy} />
              ) : (
                <NativeChannels data={channels} loading={channelsLoading} onRefresh={fetchChannels} onOpen={openChannelFn} onBack={menuBack} />
              )
            ) : menuScreen === 'founder' ? (
              <NativeFounder data={founderData} loading={founderLoading} onRefresh={fetchFounder}
                onBack={() => { setMenuScreen(null); setActive('accueil'); }}
                hasAsso={!!(kpi && kpi.org_name)} onGotoAsso={() => { setMenuScreen(null); setActive('accueil'); }}
                onLogout={doLogout} onTile={onFounderTile} onNotifs={() => { openMenuScreen('notifications'); notifsBack.current = 'founder'; }}
                notifCount={notifCount} onOpenOrg={openFdOrgDetail} />
            ) : menuScreen === 'fdorgs' ? (
              <NativeFounderOrgs data={fdOrgs} loading={fdOrgsLoading} filter={fdOrgsFilter}
                onFilter={(f) => { setFdOrgs(null); setFdOrgsFilter(f); fetchFdOrgs(f); }}
                onRefresh={() => fetchFdOrgs(fdOrgsFilter)} onBack={() => (fromNotifs('fdorgs') ? backToNotifs() : openMenuScreen('founder'))}
                onAction={doFounderAction} onOpen={openFdOrgDetail} busyId={fdBusyId} />
            ) : menuScreen === 'fdorgdetail' ? (
              <NativeFounderOrgDetail data={fdOrgDetail} loading={fdOrgDetailLoading} busy={fdOrgEditBusy}
                onBack={orgDetailBack} onRefresh={() => fdOrgDetailIdRef.current && fetchFdOrgDetail(fdOrgDetailIdRef.current)}
                onEdit={doOrgEdit} onAction={(id, action, extra) => doOrgEdit({ ...(extra || {}), org_id: id, action })} onWeb={openWeb} />
            ) : menuScreen === 'fdbilling' ? (
              <NativeFounderBilling data={fdBilling} loading={fdBillingLoading} filter={fdBillingFilter}
                onFilter={(f) => { setFdBilling(null); setFdBillingFilter(f); fetchFdBilling(f); }}
                onRefresh={() => fetchFdBilling(fdBillingFilter)} onBack={() => openMenuScreen('founder')}
                onPay={doFounderPay} busyId={fdBillBusy} />
            ) : menuScreen === 'fdstats' ? (
              <NativeFounderStats data={fdStats} loading={fdStatsLoading} onRefresh={fetchFdStats} onBack={() => openMenuScreen('founder')} />
            ) : menuScreen === 'fdblog' ? (
              <NativeFounderBlog data={fdBlog} loading={fdBlogLoading} onRefresh={() => fetchFdBlog(fdBlogFilter)} onBack={() => openMenuScreen('founder')} onWeb={openWeb}
                filter={fdBlogFilter} onFilter={(f) => { setFdBlogFilter(f); setFdBlog(null); fetchFdBlog(f); }}
                onGenerate={doBlogGenerate} onBulk={doBlogBulk} onProgram={doBlogProgram} onDeleteTopic={doBlogDeleteTopic}
                genBusy={blogGenBusy} genMsg={blogGenMsg} topicBusy={blogTopicBusy} onClearMsg={() => setBlogGenMsg(null)} />
            ) : menuScreen === 'fdsupport' ? (
              <NativeFounderSupport data={fdSupport} loading={fdSupportLoading} filter={fdSupportFilter}
                onFilter={(f) => { setFdSupport(null); setFdSupportFilter(f); fetchFdSupport(f); }}
                onRefresh={() => fetchFdSupport(fdSupportFilter)} onBack={() => (fromNotifs('fdsupport') ? backToNotifs() : openMenuScreen('founder'))}
                onOpen={(t) => openFdThread(t)} />
            ) : menuScreen === 'fdthread' ? (
              <NativeFounderSupportThread data={fdTicket} loading={fdTicketLoading} onRefresh={() => fdTicket && fetchFdThread(fdTicket.ticket.id)}
                onBack={() => (fromNotifs('fdthread') ? backToNotifs() : openFdSupport(fdSupportFilter))} onReply={doSupportReply} replyBusy={fdReplyBusy}
                onOpenOrg={(oid) => { const tid = fdTicket && fdTicket.ticket ? fdTicket.ticket.id : 0; openFdOrgDetail(oid); orgFromThread.current = tid; }} />
            ) : menuScreen === 'fdplans' ? (
              <NativeFounderPlans data={fdPlansM} loading={fdPlansMLoading} busy={fdPlansMBusy}
                onRefresh={fetchFdPlansM} onBack={() => openMenuScreen('founder')}
                onSave={doPlanSave} onDelete={doPlanDelete} />
            ) : menuScreen === 'fdprojects' ? (
              <NativeFounderProjects data={fdProjects} loading={fdProjectsLoading} filter={fdProjFilter}
                onFilter={(f) => { setFdProjects(null); setFdProjFilter(f); fetchFdProjects(f); }}
                onRefresh={() => fetchFdProjects(fdProjFilter)} onBack={() => openMenuScreen('founder')} />
            ) : menuScreen === 'fdactivity' ? (
              <NativeFounderActivity data={fdActivity} loading={fdActivityLoading}
                onRefresh={fetchFdActivity} onBack={() => openMenuScreen('founder')} />
            ) : menuScreen === 'fdsettings' ? (
              <NativeFounderSettings data={fdSettings} loading={fdSettingsLoading} busy={fdSettingsBusy}
                onRefresh={fetchFdSettings} onBack={() => openMenuScreen('founder')} onSave={doSaveSettings} />
            ) : menuScreen === 'fdprospects' ? (
              <NativeFounderProspects data={fdProspects} loading={fdProspectsLoading} busy={fdProspectsBusy}
                onRefresh={fetchFdProspects} onBack={() => openMenuScreen('founder')}
                onImport={doProspectImport} onQueue={doProspectQueue} onStatus={doProspectStatus} onDelete={doProspectDelete} />
            ) : menuScreen === 'fddir' ? (
              <NativeFounderDirectory data={fdDir} loading={fdDirLoading} busy={fdDirBusy} nav={fdDirNav}
                onBack={() => openMenuScreen('founder')} onRefresh={() => {
                  if (fdDirNav.dept) fetchFdDir({ dept: fdDirNav.dept, category: fdDirNav.category || '', page: fdDirNav.page || 1 });
                  else if (fdDirNav.region) fetchFdDir({ region: fdDirNav.region });
                  else fetchFdDir({});
                }}
                onOpenRegion={dirOpenRegion} onOpenDept={dirOpenDept} onBackRoot={dirBackRoot} onBackRegion={dirBackRegion}
                onSetEmail={doDirSetEmail} onToProspect={doDirToProspect} />
            ) : menuScreen === 'fdcreateorg' ? (
              <NativeFounderCreateOrg plans={fdPlans} busy={fdCreateBusy} result={fdCreateResult} error={fdCreateErr}
                onSubmit={doCreateOrg} onBack={() => openMenuScreen('founder')}
                onCopy={(txt) => Alert.alert('Identifiants', txt + '\n\n(Maintiens appuyé sur le texte pour le copier.)')}
                onDone={() => { setFdCreateResult(null); openFdOrgs('all'); }} />
            ) : menuScreen === 'fdcontacts' ? (
              <NativeFounderContacts data={fdContacts} loading={fdContactsLoading} onRefresh={fetchFdContacts} onBack={() => (fromNotifs('fdcontacts') ? backToNotifs() : openMenuScreen('founder'))} onOpen={openFdCtcThread} />
            ) : menuScreen === 'fdctcthread' ? (
              <NativeFounderContactThread data={fdCtcThread} loading={fdCtcThreadLoading} onRefresh={() => fdCtcThread && fetchFdCtcThread(fdCtcThread.contact.id)}
                onBack={() => (fromNotifs('fdctcthread') ? backToNotifs() : openFdContacts())} onReply={doContactReply} replyBusy={fdCtcReplyBusy} />
            ) : (
              <NativeMore
                orgName={kpi && kpi.org_name}
                initials={kpi && kpi.org_initials}
                logo={kpi && kpi.org_logo}
                canManage={canManageOrg}
                canBill={canBill}
                canMail={!!kpi && (kpi.mail_access === true || (kpi.mail_access === undefined && canManageOrg))}
                isFounder={!!(kpi && kpi.is_founder)}
                isAdmin={!!(kpi && (kpi.role === 'admin' || kpi.is_founder))}
                isTpe={isTpe}
                isFollower={isFollower}
                counts={{ msg: kpi && kpi.msg_unread, support: kpi && kpi.support_unread, notif: notifCount, mail: kpi && kpi.mail_unread }}
                onNav={onMoreNav}
                onLogout={doLogout}
                trial={orgTrialInfo(kpi)}
                noOrg={noOrg}
                locked={kpi && Array.isArray(kpi.plan_locked) ? kpi.plan_locked : []}
                planLabel={kpi && !kpi.trial ? kpi.plan_label : ''}
              />
            )}
          </View>
        )}
        {showDetail && (
          <View style={styles.homeOverlay}>
            {detailTop.type === 'project' && (
              <NativeProjectDetail entry={detailTop} onBack={popDetail} onRefresh={refreshDetail} onWeb={openWeb} onAddExpense={isFollower ? undefined : onAddExpense} onSharePdf={sharePdf} pdfBusy={pdfBusy} />
            )}
            {detailTop.type === 'member' && (
              <NativeMemberDetail entry={detailTop} onBack={popDetail} onRefresh={refreshDetail} onOpenProject={(id) => pushDetail('project', id)} onWeb={openWeb} />
            )}
            {detailTop.type === 'client' && (
              <NativeClientDetail entry={detailTop} onBack={popDetail} onRefresh={refreshDetail} onOpenInvoice={(id) => pushDetail('invoice', id)} onWeb={openWeb}
                onEdit={canBill ? (c) => openForm('client', 0, { client: c }) : undefined} />
            )}
            {detailTop.type === 'invoice' && (
              <NativeInvoiceDetail entry={detailTop} onBack={popDetail} onRefresh={refreshDetail} onWeb={openWeb} busy={actBusy}
                onEdit={(dd, q) => openForm(q ? 'quote' : 'invoice', 0, { invoice: dd.invoice, lines: dd.lines })}
                onOpenInvoice={(id) => pushDetail('invoice', id)}
                onAction={canBill ? (act, extra) => runAction('/api/app-invoice-action.php', { ...(extra || {}), invoice_id: detailTop.id, action: act }, act) : null} />
            )}
            {detailTop.type === 'quote' && (
              <NativeInvoiceDetail entry={detailTop} onBack={popDetail} onRefresh={refreshDetail} onWeb={openWeb} busy={actBusy}
                onEdit={(dd, q) => openForm(q ? 'quote' : 'invoice', 0, { invoice: dd.invoice, lines: dd.lines })}
                onAction={canBillQuotes ? (act) => runAction('/api/app-quote-action.php', { quote_id: detailTop.id, action: act }, act) : null} />
            )}
            {detailTop.type === 'event' && (
              <NativeEventDetail entry={detailTop} onBack={popDetail} onRefresh={refreshDetail} busy={actBusy}
                onEdit={() => openForm('event', 0, (detailTop.data && detailTop.data.event) || null)}
                onDelete={() => runAction('/api/app-event-action.php', { event_id: detailTop.id, action: 'delete' }, 'delete')} />
            )}
            {detailTop.type === 'cotisation' && (
              <NativeCotisationDetail entry={detailTop} onBack={popDetail} onRefresh={refreshDetail} busy={actBusy}
                onNewPayment={() => openForm('payment', detailTop.id)}
                onAction={(paymentId, act) => runAction('/api/app-cotisation-action.php', { payment_id: paymentId, action: act }, paymentId)} />
            )}
            {detailTop.type === 'grant' && (
              <NativeGrantDetail key={detailTop.id} entry={detailTop} onBack={popDetail} onRefresh={refreshDetail} busy={actBusy}
                onAction={(act, extra) => runAction('/api/app-grant-action.php', { grant_id: detailTop.id, action: act, ...(extra || {}) }, act)} />
            )}
          </View>
        )}
        {loading && showWeb && (
          <View style={styles.loader} pointerEvents="none">
            <ActivityIndicator size="large" color={BRAND} />
          </View>
        )}
        {showWeb && webMode && authPage === 'password' ? (
          // Mot de passe provisoire : pas de retour vers l'app avant le changement
          <TouchableOpacity accessibilityRole="button" style={styles.floatBack} activeOpacity={0.85} onPress={doLogout}>
            <Ionicons name="log-out-outline" size={18} color="#DC2626" />
            <Text style={[styles.floatBackTxt, { color: '#DC2626', marginLeft: 4 }]}>Se déconnecter</Text>
          </TouchableOpacity>
        ) : showWeb && webMode && authPage === '2fa' ? (
          <TouchableOpacity accessibilityRole="button" style={styles.floatBack} activeOpacity={0.85} onPress={leaveAuthPage}>
            <Ionicons name="chevron-back" size={20} color={INK} />
            <Text style={styles.floatBackTxt}>Retour</Text>
          </TouchableOpacity>
        ) : showWeb && webMode ? (
          <TouchableOpacity accessibilityRole="button" style={styles.floatBack} activeOpacity={0.85}
            onPress={() => { if (leaveWebReturn()) return; if (canGoBack && webRef.current) webRef.current.goBack(); else { setWebMode(false); setMenuScreen(null); } }}>
            <Ionicons name="chevron-back" size={20} color={INK} />
            <Text style={styles.floatBackTxt}>Retour</Text>
          </TouchableOpacity>
        ) : null}
        {!authed && !webMode && (
          <View style={styles.homeOverlay}>
            <NativeLogin
              onSubmit={submitLogin}
              busy={loginBusy}
              error={loginErr}
              onBack={onExitToWelcome}
              onForgot={() => { setLoginErr(''); openWeb('/mot-de-passe-oublie'); }}
              onDemo={() => { setLoginErr(''); openWeb('/signup'); }}
              onLegal={(p) => { setLoginErr(''); openWeb(p); }}
              onWithdraw={loginErr && loginErr === pendingNotice ? () => { setLoginErr(''); setPendingNotice(''); openWeb('/retirer-demande'); } : null}
              hasFaceId={!!autoCreds}
              onFaceId={async () => {
                // Le bouton « Face ID » redemande Face ID (ou l'empreinte) avant d'utiliser les identifiants
                // mémorisés ; sans biométrie configurée, même règle qu'au lancement (verrou de l'appareil).
                if (!autoCreds) return;
                let ok = false;
                try {
                  const hasHw = await LocalAuthentication.hasHardwareAsync();
                  const enrolled = await LocalAuthentication.isEnrolledAsync();
                  if (hasHw && enrolled) {
                    const r = await LocalAuthentication.authenticateAsync({ promptMessage: 'Se connecter à Assokit', fallbackLabel: 'Code', cancelLabel: 'Annuler' });
                    ok = !!r.success;
                  } else ok = true;
                } catch (e) { ok = false; }
                if (ok) submitLogin(autoCreds.email, autoCreds.password);
              }}
            />
          </View>
        )}
        {showSuspended && (
          <View style={styles.homeOverlay}>
            <SuspendedScreen message={orgSuspended} refused={orgRefused}
              onWithdraw={orgRefused ? () => { setOrgSuspended(null); setOrgRefused(false); openWeb('/retirer-demande'); } : null}
              onAccount={() => { if (!authed) setAuthed(true); openMenuScreen('settings'); }}
              onRetry={() => {
                setOrgSuspended(null);
                if (authed) { setMenuScreen(null); setActive('accueil'); fetchKpis(); }
                else inject(gotoJS('/connexion'));
              }}
              onLogout={doLogout} />
          </View>
        )}
        {showNetErr ? (
          <NetErrorScreen kind={webErr.kind} onRetry={retryNetError} onBack={leaveNetError}
            backLabel={authed ? 'Retour à l’application' : 'Retour à l’accueil'} />
        ) : null}
      </View>

      {authed && isFounder && !showNetErr && !['founder', 'fdorgs', 'fdorgdetail', 'fdbilling', 'fdplans', 'fdprojects', 'fdactivity', 'fdsettings', 'fdprospects', 'fddir', 'fdstats', 'fdblog', 'fdsupport', 'fdthread', 'fdcreateorg', 'fdcontacts', 'fdctcthread'].includes(menuScreen) && !webMode && (
        <TouchableOpacity accessibilityRole="button"
          style={styles.founderStrip}
          activeOpacity={0.9}
          onPress={() => { setOpenChannel(null); openMenuScreen('founder'); }}
        >
          <View style={styles.founderStripStar}><Ionicons name="star" size={15} color="#78350F" /></View>
          <Text style={styles.founderStripTxt}>Mode Fondateur</Text>
          <Text style={styles.founderStripHint}>Revenir au pilotage</Text>
          <Ionicons name="chevron-forward" size={16} color="#FCD34D" />
        </TouchableOpacity>
      )}

      {/* Barre d'onglets + bouton « + » FLOTTANT : le « + » est un frère de la barre,
          posé par-dessus son bord supérieur (maquette 22:2). S'il était un enfant de
          la barre, celle-ci le rognerait — c'est le défaut corrigé sur la maquette. */}
      {/* Agent d'une collectivité : ni onglets ni « Créer » (écrans d'association fermés, 403 'mairie_space') */}
      {authed && !orgSuspended && !isMairie && !showNetErr && !['fdctcthread', 'fdthread', 'fdorgdetail', 'fdplans', 'fdsettings', 'fdprospects', 'fddir'].includes(menuScreen) && (
      <View style={[styles.tabDock, isAndroid && sys.bottom > 0 && { marginBottom: 8 }]}>
        <View style={styles.tabBar}>
          {TABS.map((tab) => {
            if (tab.key === 'add') return canQuickCreate ? <View key={tab.key} style={styles.tabSpacer} /> : null;
            const isActive = active === tab.key;
            const tabBadge = tab.key === 'menu' ? notifCount : 0;
            return (
              <TouchableOpacity key={tab.key} style={styles.tab} onPress={() => goTab(tab)} activeOpacity={0.7}
                accessibilityRole="tab" accessibilityState={{ selected: isActive }}
                accessibilityLabel={tab.label + (tabBadge > 0 ? ', ' + tabBadge + ' non lus' : '')}>
                <View>
                  <TabIcon name={tab.icon} active={isActive} still={stillMotion} />
                  {tabBadge > 0 && <View style={styles.tabBadge}><Text style={styles.tabBadgeTxt}>{tabBadge > 99 ? '99+' : tabBadge}</Text></View>}
                </View>
                <Text style={[styles.tabLabel, isActive ? styles.tabLabelOn : null]}>{tab.label}</Text>
              </TouchableOpacity>
            );
          })}
        </View>
        {canQuickCreate && <CreateFab open={quickOpen} still={stillMotion} onPress={() => setQuickOpen((v) => !v)} />}
      </View>
      )}

      <Modal visible={quickOpen} transparent animationType="fade" onRequestClose={() => setQuickOpen(false)}>
        <Pressable style={styles.sheetBackdrop} onPress={() => setQuickOpen(false)}>
          <SheetIn visible={quickOpen} still={stillMotion}>
            <Pressable style={[styles.sheet, sheetInset()]}>
              <View style={styles.sheetHandle} />
              <Text style={styles.sheetTitle}>Créer</Text>
              {QUICK_ACTIONS.map((a, i) => (
                <FadeUp key={a.label} still={stillMotion} delay={90 + i * 45}>
                  <Tap accessibilityRole="button" accessibilityLabel={a.label} scale={0.985}
                    style={styles.qaRow} onPress={() => onQuick(a)}>
                    <View style={[styles.qaIcon, { backgroundColor: a.color + '18' }]}>
                      <Ionicons name={a.icon} size={22} color={a.color} />
                    </View>
                    <Text style={styles.qaLabel}>{a.label}</Text>
                    <Ionicons name="chevron-forward" size={18} color="#CBD5D1" />
                  </Tap>
                </FadeUp>
              ))}
            </Pressable>
          </SheetIn>
        </Pressable>
      </Modal>

      <AiReportSheet report={aiReport} busy={aiReportBusy} done={aiReportDone} onSend={sendAiReport} onClose={closeAiReport} />

      {loggingOut && (
        <View style={styles.logoutVeil} pointerEvents="auto">
          <ActivityIndicator size="large" color="#fff" />
          <Text style={styles.logoutVeilTxt}>Déconnexion…</Text>
        </View>
      )}
    </SafeAreaView>
    </>
  );
}

async function saveCreds(c) {
  try { await SecureStore.setItemAsync('ak_email', c.email); await SecureStore.setItemAsync('ak_pass', c.password); } catch (e) {}
}
async function clearCreds() {
  try { await SecureStore.deleteItemAsync('ak_email'); await SecureStore.deleteItemAsync('ak_pass'); } catch (e) {}
}

export default function App() {
  const [path, setPath] = useState(null);
  const [pushToken, setPushToken] = useState(null);
  const [autoCreds, setAutoCreds] = useState(null);
  const [ready, setReady] = useState(false);
  // Démarrage à froid : vérification OTA (≤ 4 s, écran de lancement affiché) avant Face ID.
  // Hors production (développement, Expo Go, web) : rien à attendre.
  const [booted, setBooted] = useState(!OTA_ACTIVE);
  // Onglet / écran du menu à rouvrir après un rechargement dû à une mise à jour
  const [restoreNav, setRestoreNav] = useState(null);
  useEffect(() => {
    if (!OTA_ACTIVE) { hideSplash(); return undefined; }
    let done = false;
    const finish = () => { if (done) return; done = true; hideSplash(); setBooted(true); };
    // Filet de sécurité : jamais d'écran de lancement bloqué (rechargement qui n'aboutit pas…)
    const safety = setTimeout(finish, 9000);
    ota.boot().then((r) => { if (!r || r.action !== 'reloading') finish(); }, finish);
    return () => clearTimeout(safety);
  }, []);
  // Retour au premier plan, clavier ouvert : lus par la logique OTA (moment sûr)
  useEffect(() => {
    const subs = [
      AppState.addEventListener('change', (st) => { try { ota.onAppState(st); } catch (e) {} }),
      Keyboard.addListener('keyboardDidShow', () => { OTA_UI.keyboard = true; }),
      Keyboard.addListener('keyboardDidHide', () => { OTA_UI.keyboard = false; }),
    ];
    // Mise à jour signalée prête par le module natif (équivalent de useUpdates().isUpdatePending)
    try {
      if (OTA_ACTIVE && Updates && Updates.addUpdatesStateChangeListener) {
        subs.push(Updates.addUpdatesStateChangeListener((ev) => {
          const c = ev && ev.context;
          const pid = c && ((c.downloadedManifest && c.downloadedManifest.id) || (c.downloadedUpdate && c.downloadedUpdate.updateId));
          if (c && c.isUpdatePending && pid) ota.onNativePending(pid);
        }));
      }
    } catch (e) {}
    return () => subs.forEach((s) => { try { s.remove(); } catch (e) {} });
  }, []);
  useEffect(() => { OTA_UI.welcome = ready && !path; }, [ready, path]);
  // Identifiants (re)mémorisés : connexion réussie, mot de passe ou e-mail changé dans l'app.
  // Ceux du Face ID de cette session suivent aussi (reconnexion après une session expirée).
  const onSaveCreds = useCallback((c) => {
    setAutoCreds((a) => (a && c && c.email && c.password ? { email: c.email, password: c.password } : a));
    return saveCreds(c);
  }, []);

  // Au lancement : si des identifiants sont mémorisés, déverrouiller par Face ID puis auto-login
  useEffect(() => {
    if (!booted) return;
    (async () => {
      // Rechargement dû à une mise à jour OTA alors que l'app était déverrouillée : jeton à usage
      // unique (≤ 60 s, voir ota.js), effacé AVANT d'être pris en compte. Effacement impossible,
      // jeton périmé ou absent (démarrage à froid) : Face ID est demandé comme d'habitude.
      let otaUnlock = null;
      try {
        const raw = await SecureStore.getItemAsync(OTA_KEYS.token);
        if (raw !== null && raw !== undefined) {
          await SecureStore.deleteItemAsync(OTA_KEYS.token);
          const t = readUnlockToken(raw, Date.now(), OTA_RUNNING_ID);
          if (t.valid) otaUnlock = t;
        }
      } catch (e) { otaUnlock = null; }
      try {
        const em = await SecureStore.getItemAsync('ak_email');
        const pw = await SecureStore.getItemAsync('ak_pass');
        if (em && pw) {
          // Fail-closed : on n'auto-connecte que si la biometrie reussit,
          // ou si l'appareil n'a pas de biometrie (SecureStore reste protege
          // par le verrou d'appareil). Toute erreur => on refuse l'auto-login.
          let ok = false;
          if (otaUnlock) {
            ok = true;
          } else {
            try {
              const hasHw = await LocalAuthentication.hasHardwareAsync();
              const enrolled = await LocalAuthentication.isEnrolledAsync();
              if (hasHw && enrolled) {
                const r = await LocalAuthentication.authenticateAsync({ promptMessage: 'Déverrouiller Assokit', fallbackLabel: 'Code', cancelLabel: 'Annuler' });
                ok = !!r.success;
              } else {
                ok = true;
              }
            } catch (e) { ok = false; }
          }
          if (ok) {
            if (otaUnlock && otaUnlock.nav) setRestoreNav(otaUnlock.nav);
            setAutoCreds({ email: em, password: pw }); setPath('/connexion');
          }
        }
      } catch (e) {}
      setReady(true);
    })();
  }, [booted]);

  // Permission des notifications : demandée une fois l'accueil passé (et après Face ID au
  // lancement), plus en même temps que la demande Face ID. Déjà accordée : pas de nouvelle demande.
  const pushAsked = useRef(false);
  useEffect(() => {
    if (!ready || !path || pushAsked.current) return;
    pushAsked.current = true;
    (async () => {
      try {
        if (Platform.OS === 'android') {
          await Notifications.setNotificationChannelAsync('default', {
            name: 'Assokit',
            importance: Notifications.AndroidImportance.DEFAULT,
            lightColor: BRAND,
          });
        }
        let { status } = await Notifications.getPermissionsAsync();
        if (status !== 'granted') status = (await Notifications.requestPermissionsAsync()).status;
        if (status !== 'granted') return;
        const projectId =
          Constants?.expoConfig?.extra?.eas?.projectId ??
          Constants?.easConfig?.projectId;
        const token = (await Notifications.getExpoPushTokenAsync(projectId ? { projectId } : undefined)).data;
        if (token) setPushToken(token);
      } catch (e) {}
    })();
  }, [ready, path]);

  let screen;
  if (!ready) {
    screen = <View style={{ flex: 1, backgroundColor: '#059669', alignItems: 'center', justifyContent: 'center' }}><ActivityIndicator size="large" color="#fff" /></View>;
  } else if (!path) {
    screen = <WelcomeScreen onLogin={() => setPath('/connexion')} onSignup={() => setPath('/signup')} onLegal={(p) => setPath(p)} />;
  } else {
    screen = (
      <AppShell
        startPath={path}
        pushToken={pushToken}
        autoCreds={autoCreds}
        restoreNav={restoreNav}
        onSaveCreds={onSaveCreds}
        onClearCreds={clearCreds}
        onLogout={async () => { await clearCreds(); setAutoCreds(null); setRestoreNav(null); setPath(null); }}
        onExitToWelcome={() => { setRestoreNav(null); setPath(null); }}
      />
    );
  }
  return (
    <View style={{ flex: 1 }}>
      {screen}
      <OtaLayer />
    </View>
  );
}

const styles = StyleSheet.create({
  // Android bord à bord (SDK 57) : SafeAreaView n'y fait rien ; AppShell remplace ce paddingTop par une
  // bande teintée de la hauteur de la barre d'état et ajoute la barre de navigation en bas (useSystemInsets)
  safe: { flex: 1, backgroundColor: '#fff', paddingTop: Platform.OS === 'android' ? (StatusBar.currentHeight || 24) : 0 },
  webWrap: { flex: 1, backgroundColor: '#fff' },
  logoutVeil: { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, backgroundColor: '#059669', alignItems: 'center', justifyContent: 'center', zIndex: 999, elevation: 999 },
  logoutVeilTxt: { color: '#fff', fontSize: 15, fontWeight: '700', marginTop: 14, letterSpacing: 0.3 },
  web: { flex: 1, backgroundColor: '#ffffff' },
  loader: { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, alignItems: 'center', justifyContent: 'center', backgroundColor: 'rgba(255,255,255,0.65)' },
  homeOverlay: { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, backgroundColor: CANVAS },

  /* ── Accueil « Figma V2 » ────────────────────────────────────────────
     Relevé sur le nœud 2:2 : en-tête dégradé 214 px, grille KPI 2×2 en
     chevauchement de 28 px, tuiles d'action 80 px, fil « Aujourd'hui ». */
  homeWrap: { flex: 1, backgroundColor: CANVAS },
  fgHead: { paddingTop: 16, paddingBottom: 46, paddingHorizontal: 20, overflow: 'hidden' },
  fgHeadOrb: { position: 'absolute', width: 300, height: 300, borderRadius: 150, top: -140, left: 200, backgroundColor: 'rgba(255,255,255,0.07)' },
  fgOrgRow: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  fgOrgLogo: { width: 38, height: 38, borderRadius: 12, backgroundColor: 'rgba(255,255,255,0.18)', borderWidth: 1, borderColor: 'rgba(255,255,255,0.35)', alignItems: 'center', justifyContent: 'center', overflow: 'hidden' },
  fgOrgLogoImg: { width: 30, height: 30 },
  fgOrgLogoTxt: { color: '#fff', fontSize: 19, fontWeight: '800' },
  fgOrgName: { color: '#fff', fontSize: 15, fontWeight: '700' },
  fgOrgSub: { color: '#D7F5E8', fontSize: 11.5, marginTop: 1 },
  fgTrialPill: { flexDirection: 'row', alignItems: 'center', gap: 6, alignSelf: 'flex-start', maxWidth: '100%', marginTop: 10, backgroundColor: 'rgba(255,255,255,0.14)', borderRadius: 999, paddingHorizontal: 10, paddingVertical: 5, borderWidth: 1, borderColor: 'rgba(253,230,138,0.45)' },
  fgTrialTxt: { color: '#FEF3C7', fontSize: 12, fontWeight: '700', flexShrink: 1 },
  fgBell: { width: 38, height: 38, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  fgBellDot: { position: 'absolute', top: 7, right: 7, width: 9, height: 9, borderRadius: 5, backgroundColor: '#FCA5A5', borderWidth: 1.5, borderColor: '#0E7A5A' },
  fgHello: { color: '#fff', fontSize: 26, fontWeight: '800', letterSpacing: -0.5, marginTop: 22 },
  fgHeadLine: { color: '#CDEFE0', fontSize: 12.5, marginTop: 6, lineHeight: 17 },

  fgKpiGrid: { marginTop: -28, paddingHorizontal: 20, gap: 12 },
  fgKpiRow: { flexDirection: 'row', gap: 12 },
  fgKpi: { flex: 1, backgroundColor: '#fff', borderRadius: R_CARD, borderWidth: 1, borderColor: LINE, padding: 16, gap: 6, ...SH_CARD },
  fgKpiLbl: { fontSize: 9.5, fontWeight: '700', color: MUTE, letterSpacing: 0.6 },
  fgKpiVal: { fontSize: 23, fontWeight: '800', letterSpacing: -0.4 },
  fgKpiSub: { fontSize: 11, color: MUTE },
  fgMail: { flexDirection: 'row', alignItems: 'center', gap: 12, marginHorizontal: 20, marginTop: 14, padding: 14, backgroundColor: '#fff', borderRadius: R_CARD, borderWidth: 1, borderColor: LINE },
  fgMailIc: { width: 42, height: 42, borderRadius: R_CHIP, backgroundColor: '#ECFDF5', alignItems: 'center', justifyContent: 'center' },
  fgMailDot: { position: 'absolute', top: -5, right: -7, minWidth: 18, height: 18, paddingHorizontal: 4, borderRadius: 9, backgroundColor: '#DC2626', alignItems: 'center', justifyContent: 'center', borderWidth: 2, borderColor: '#fff' },
  fgMailDotTxt: { color: '#fff', fontSize: 10, fontWeight: '800' },
  fgMailTitle: { fontSize: 15, fontWeight: '800', color: INK },
  fgMailSub: { fontSize: 12.5, color: MUTE, marginTop: 2 },
  fgMailPrio: { backgroundColor: '#FEE2E2', borderRadius: 999, paddingHorizontal: 8, paddingVertical: 3 },
  fgMailPrioTxt: { color: '#B91C1C', fontSize: 11, fontWeight: '800' },

  fgSection: { fontSize: 10, fontWeight: '700', color: MUTE, letterSpacing: 0.7, textTransform: 'uppercase', marginTop: 22, marginBottom: 10, marginHorizontal: 20 },
  fgActions: { flexDirection: 'row', paddingHorizontal: 20, gap: 10 },
  fgAction: { flex: 1, backgroundColor: '#fff', borderRadius: 18, borderWidth: 1, borderColor: LINE, paddingVertical: 13, alignItems: 'center', gap: 7 },
  fgActionIc: { width: 36, height: 36, borderRadius: R_CHIP, alignItems: 'center', justifyContent: 'center' },
  fgActionTxt: { fontSize: 10.5, fontWeight: '600' },

  fgCard: { marginHorizontal: 20, backgroundColor: '#fff', borderRadius: R_CARD, borderWidth: 1, borderColor: LINE, overflow: 'hidden' },
  fgSep: { borderTopWidth: 1, borderTopColor: SEP },
  fgTodayRow: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: 14, paddingVertical: 13 },
  fgTodayBar: { width: 3, height: 34, borderRadius: 2 },
  fgTodayTime: { width: 38, fontSize: 11.5, fontWeight: '700', color: MUTE },
  fgTodayTitle: { fontSize: 14, fontWeight: '600', color: INK },
  fgTodaySub: { fontSize: 11.5, color: MUTE, marginTop: 3 },
  fgLinkRow: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: 14, paddingVertical: 13 },
  fgLinkIc: { width: 34, height: 34, borderRadius: 11, backgroundColor: '#ECFDF5', alignItems: 'center', justifyContent: 'center' },
  fgLinkTxt: { flex: 1, fontSize: 14, fontWeight: '600', color: INK },
  fgPrimary: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, marginTop: 22, marginHorizontal: 20, paddingVertical: 15, borderRadius: R_BTN, backgroundColor: BRAND, ...SH_BTN },
  fgPrimaryTxt: { fontSize: 15, fontWeight: '700', color: '#fff' },
  mairieCard: { marginTop: -28, padding: 18, overflow: 'visible', ...SH_CARD },
  mairieIc: { width: 44, height: 44, borderRadius: 14, alignItems: 'center', justifyContent: 'center' },
  mairieTitle: { fontSize: 16, fontWeight: '800', color: INK, marginTop: 12 },
  mairieMsg: { fontSize: 13.5, lineHeight: 20, color: MUTE, marginTop: 6 },

  /* Accueil natif */
  homeAurora: { flex: 1, backgroundColor: CANVAS },
  homeScroll: { flex: 1, backgroundColor: 'transparent' },
  homeContent: { paddingBottom: 110 }, // dégage la barre d'onglets flottante (66 px + marges)
  hHeaderWrap: { borderBottomLeftRadius: 30, borderBottomRightRadius: 30, overflow: 'hidden', shadowColor: '#2B3A33', shadowOpacity: 0.10, shadowRadius: 20, shadowOffset: { width: 0, height: 10 }, elevation: 6 },
  hHeader: { paddingTop: 28, paddingBottom: 54, paddingHorizontal: 22, position: 'relative', overflow: 'hidden', backgroundColor: 'rgba(255,255,255,0.5)', borderBottomWidth: 1, borderBottomColor: 'rgba(255,255,255,0.6)' },
  hOrb1: { position: 'absolute', top: -60, right: -40, width: 190, height: 190, borderRadius: 95, backgroundColor: 'rgba(45,212,191,0.18)' },
  hOrb2: { position: 'absolute', bottom: -70, left: -50, width: 170, height: 170, borderRadius: 85, backgroundColor: 'rgba(129,140,248,0.20)' },
  hHeaderRow: { flexDirection: 'row', alignItems: 'center' },
  hHello: { color: '#45544D', fontSize: 16, fontWeight: '500' },
  hName: { color: '#0B1A13', fontSize: 27, fontWeight: '800', letterSpacing: -0.5, marginTop: 2 },
  hOrgPill: { flexDirection: 'row', alignItems: 'center', gap: 7, marginTop: 10, alignSelf: 'flex-start', backgroundColor: 'rgba(255,255,255,0.62)', borderRadius: 999, paddingVertical: 5, paddingHorizontal: 11, borderWidth: 1, borderColor: 'rgba(15,23,42,0.06)', maxWidth: '92%' },
  hOrgDot: { width: 7, height: 7, borderRadius: 4, backgroundColor: '#059669' },
  hOrg: { color: '#0B1A13', fontSize: 13, fontWeight: '600', flexShrink: 1 },
  hAvatar: { width: 54, height: 54, borderRadius: 17, backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center', borderWidth: 1, borderColor: 'rgba(15,23,42,0.06)', shadowColor: '#0B1A13', shadowOpacity: 0.12, shadowRadius: 12, shadowOffset: { width: 0, height: 6 }, elevation: 4 },
  hAvatarTxt: { color: '#059669', fontSize: 18, fontWeight: '800' },
  hAvatarImg: { width: 42, height: 42, borderRadius: 11 },

  homeLoader: { paddingTop: 60, alignItems: 'center' },
  homeLoaderTxt: { color: MUTE, marginTop: 12, fontSize: 14 },

  /* Carte vedette — verre liquide */
  spotShadow: { marginHorizontal: 16, marginTop: -34, borderRadius: 24, shadowColor: '#025138', shadowOpacity: 0.20, shadowRadius: 24, shadowOffset: { width: 0, height: 14 }, elevation: 9 },
  spotCard: { borderRadius: 24, padding: 18, overflow: 'hidden', backgroundColor: 'rgba(255,255,255,0.72)', borderWidth: 1, borderColor: 'rgba(255,255,255,0.9)' },
  spotGloss: { position: 'absolute', top: 0, left: 0, right: 0, height: 46, backgroundColor: 'rgba(255,255,255,0.35)' },
  spotTopRow: { flexDirection: 'row', alignItems: 'center', gap: 9 },
  spotIconWrap: { width: 30, height: 30, borderRadius: 10, backgroundColor: '#D1FAE5', alignItems: 'center', justifyContent: 'center' },
  spotLabel: { flex: 1, fontSize: 12.5, fontWeight: '700', color: '#065F46', letterSpacing: 0.2 },
  spotChip: { backgroundColor: 'rgba(5,150,105,0.12)', borderRadius: 999, paddingHorizontal: 9, paddingVertical: 4 },
  spotChipTxt: { fontSize: 10.5, fontWeight: '700', color: '#047857' },
  spotValue: { fontSize: 34, fontWeight: '800', color: '#052E23', letterSpacing: -1, marginTop: 12 },
  spotBarTrack: { height: 9, borderRadius: 6, backgroundColor: 'rgba(6,95,70,0.10)', marginTop: 14, overflow: 'hidden' },
  spotBarFill: { height: 9, borderRadius: 6 },
  spotBarMeta: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginTop: 8 },
  spotBarPct: { fontSize: 13, fontWeight: '800', color: '#047857' },
  spotBarLabel: { fontSize: 12, fontWeight: '500', color: '#5F6D66' },

  kpiGrid: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'space-between', paddingHorizontal: 16, marginTop: 18 },
  kpiShadow: { width: '48%', marginBottom: 14, borderRadius: 24, shadowColor: '#0B3B2A', shadowOpacity: 0.09, shadowRadius: 22, shadowOffset: { width: 0, height: 12 }, elevation: 4 },
  kpiCard: { borderRadius: 24, padding: 16, overflow: 'hidden', backgroundColor: 'rgba(255,255,255,0.86)', borderWidth: 1, borderColor: 'rgba(255,255,255,0.95)' },
  kpiGloss: { position: 'absolute', top: 0, left: 0, right: 0, height: 40, backgroundColor: 'rgba(255,255,255,0.45)' },
  kpiTop: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
  kpiIcon: { width: 42, height: 42, borderRadius: 13, alignItems: 'center', justifyContent: 'center', shadowColor: '#0B3B2A', shadowOpacity: 0.08, shadowRadius: 6, shadowOffset: { width: 0, height: 3 }, elevation: 2 },
  kpiDot: { width: 8, height: 8, borderRadius: 5 },
  kpiValue: { fontSize: 30, fontWeight: '800', color: INK, marginTop: 14, letterSpacing: -0.5 },
  kpiLabel: { fontSize: 14, fontWeight: '700', color: '#2B3A33', marginTop: 2 },
  kpiSub: { fontSize: 12, color: '#5F6D66', marginTop: 3, fontWeight: '500' },

  sectionTitle: { fontSize: 10, fontWeight: '700', color: MUTE, marginTop: 22, marginBottom: 10, marginHorizontal: 20, textTransform: 'uppercase', letterSpacing: 0.7 },
  shortcuts: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'space-between', paddingHorizontal: 16 },
  shortcut: { width: '48%', backgroundColor: 'rgba(255,255,255,0.72)', borderRadius: 18, paddingVertical: 15, paddingHorizontal: 13, marginBottom: 12, flexDirection: 'row', alignItems: 'center', borderWidth: 1, borderColor: 'rgba(255,255,255,0.9)', shadowColor: '#0B3B2A', shadowOpacity: 0.06, shadowRadius: 16, shadowOffset: { width: 0, height: 8 }, elevation: 2 },
  shortcutIcon: { width: 38, height: 38, borderRadius: 11, backgroundColor: 'rgba(236,253,245,0.9)', alignItems: 'center', justifyContent: 'center', marginRight: 10, borderWidth: 1, borderColor: '#D1FAE5' },
  shortcutTxt: { flex: 1, fontSize: 14, fontWeight: '600', color: INK },

  openFullShadow: { marginTop: 10, marginHorizontal: 16, borderRadius: 16, shadowColor: '#047857', shadowOpacity: 0.32, shadowRadius: 16, shadowOffset: { width: 0, height: 8 }, elevation: 4 },
  openFull: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, paddingVertical: 16, borderRadius: 16 },
  openFullTxt: { fontSize: 15, fontWeight: '750', color: '#fff' },

  /* Projets natifs */
  projWrap: { flex: 1, backgroundColor: CANVAS },
  projHeader: { flexDirection: 'row', alignItems: 'center', paddingHorizontal: 20, paddingTop: 18, paddingBottom: 12 },
  projTitle: { fontSize: 26, fontWeight: '800', color: INK, letterSpacing: -0.4 },
  projSub: { fontSize: 13.5, color: MUTE, marginTop: 2 },
  projNewBtn: { flexDirection: 'row', alignItems: 'center', gap: 5, backgroundColor: BRAND, paddingVertical: 10, paddingHorizontal: 14, borderRadius: 12, shadowColor: BRAND, shadowOpacity: 0.3, shadowRadius: 8, shadowOffset: { width: 0, height: 4 }, elevation: 4 },
  projNewTxt: { color: '#fff', fontSize: 14, fontWeight: '700' },
  projCard: { backgroundColor: '#fff', borderRadius: R_CARD, padding: 16, paddingLeft: 20, marginBottom: 12, borderWidth: 1, borderColor: LINE, ...SH_CARD, position: 'relative', overflow: 'hidden' },
  projAccent: { position: 'absolute', top: 0, bottom: 0, left: 0, width: 4 },
  projCardTop: { flexDirection: 'row', alignItems: 'flex-start' },
  projName: { fontSize: 16, fontWeight: '700', color: INK },
  projFolder: { fontSize: 13, color: MUTE, marginTop: 2 },
  projChip: { paddingVertical: 6, paddingHorizontal: 11, borderRadius: 999 },
  projChipTxt: { fontSize: 11.5, fontWeight: '700' },
  progRow: { flexDirection: 'row', alignItems: 'center', marginTop: 14, gap: 10 },
  progTrack: { flex: 1, height: 7, borderRadius: 4, backgroundColor: '#EEF2F6', overflow: 'hidden' },
  progFill: { height: 7, borderRadius: 4 },
  progTxt: { fontSize: 12.5, fontWeight: '700', color: '#5F6D66', width: 38, textAlign: 'right' },
  /* Membres / Clients */
  personCard: { backgroundColor: '#fff', borderRadius: R_CARD, padding: 14, marginBottom: 10, flexDirection: 'row', alignItems: 'center', borderWidth: 1, borderColor: LINE, ...SH_CARD },
  personAvatar: { width: 46, height: 46, borderRadius: 14, alignItems: 'center', justifyContent: 'center', marginRight: 13 },
  personAvatarTxt: { color: '#fff', fontSize: 16, fontWeight: '800' },
  personName: { fontSize: 15.5, fontWeight: '700', color: INK },
  personSub: { fontSize: 13, color: MUTE, marginTop: 2 },
  personRight: { fontSize: 15, fontWeight: '800', color: '#047857' },
  personBadges: { alignItems: 'flex-end', gap: 6 },
  roleChip: { paddingVertical: 4, paddingHorizontal: 9, borderRadius: 20 },
  roleChipTxt: { fontSize: 11, fontWeight: '700', color: '#45544D' },
  dot: { width: 8, height: 8, borderRadius: 4 },

  /* Factures */
  invCard: { backgroundColor: '#fff', borderRadius: R_CARD, padding: 15, marginBottom: 10, flexDirection: 'row', alignItems: 'center', borderWidth: 1, borderColor: LINE, ...SH_CARD },
  invNum: { fontSize: 15.5, fontWeight: '700', color: INK },
  invClient: { fontSize: 13, color: MUTE, marginTop: 3 },
  invAmount: { fontSize: 16.5, fontWeight: '800', color: INK },

  /* Fiches détail natives */
  /* ── Fiches détail « Figma V2 » (nœuds 9:2, 10:2, 14:2, 18:2) ──────── */
  detailWrap: { flex: 1, backgroundColor: CANVAS },
  dHeader: { flexDirection: 'row', alignItems: 'center', paddingHorizontal: 16, paddingTop: 8, paddingBottom: 12, backgroundColor: '#fff', borderBottomWidth: 1, borderBottomColor: LINE, zIndex: 2 },
  dBack: { width: 38, height: 38, borderRadius: R_CHIP, backgroundColor: SOFT, alignItems: 'center', justifyContent: 'center' },
  dHeadAction: { width: 38, height: 38, borderRadius: R_CHIP, backgroundColor: BRAND, alignItems: 'center', justifyContent: 'center' },
  dTitle: { flex: 1, textAlign: 'center', fontSize: 17, fontWeight: '700', color: INK },
  detailContent: { padding: 20, paddingBottom: 40 },
  dName: { fontSize: 24, fontWeight: '800', color: INK, letterSpacing: -0.4 },
  dFolder: { fontSize: 12.5, color: MUTE, marginTop: 4 },
  dCard: { backgroundColor: '#fff', borderRadius: R_CARD, borderWidth: 1, borderColor: LINE, padding: 16, marginTop: 14, ...SH_CARD },
  dCardRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
  dBigTitle: { fontSize: 21, fontWeight: '800', color: INK, letterSpacing: -0.4, lineHeight: 27 },
  dInfoRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', paddingVertical: 12, borderTopWidth: 1, borderTopColor: SEP },
  dLabel: { fontSize: 13, color: MUTE, fontWeight: '500', flex: 1, paddingRight: 12 },
  dValue: { fontSize: 13.5, color: INK, fontWeight: '600', textAlign: 'right', flexShrink: 1 },
  dRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', gap: 12, paddingHorizontal: 16, paddingVertical: 13 },
  dInvNum: { fontSize: 12, fontWeight: '700', color: MUTE, letterSpacing: 0.4 },
  dInvAmount: { fontSize: 34, fontWeight: '800', color: INK, letterSpacing: -1 },
  dCardLabel: { fontSize: 14, fontWeight: '600', color: '#45544D' },
  dCardStrong: { fontSize: 14.5, fontWeight: '800', color: INK },
  dSteps: { fontSize: 12.5, color: MUTE, marginTop: 8 },
  dSection: { fontSize: 10, fontWeight: '700', color: MUTE, marginTop: 22, marginBottom: 10, textTransform: 'uppercase', letterSpacing: 0.7 },
  dLockCard: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: '#F1F5F4', borderRadius: 16, padding: 16, marginTop: 18, borderWidth: 1, borderColor: '#E7EEEA' },
  dLockTxt: { flex: 1, fontSize: 13, lineHeight: 19, color: '#5F6D66', fontWeight: '500' },
  dText: { fontSize: 14.5, color: '#45544D', lineHeight: 21, marginTop: 8 },
  /* Bloc description riche */
  dInfoCard: { backgroundColor: '#fff', borderRadius: 18, padding: 18, marginTop: 14, borderWidth: 1, borderColor: 'rgba(255,255,255,0.9)', shadowColor: '#0B1A13', shadowOpacity: 0.05, shadowRadius: 14, shadowOffset: { width: 0, height: 7 }, elevation: 2 },
  dEyebrow: { fontSize: 10, fontWeight: '700', color: MUTE, textTransform: 'uppercase', letterSpacing: 0.7, marginBottom: 10 },
  dPara: { fontSize: 15, color: '#45544D', lineHeight: 23, marginBottom: 4 },
  dBullet: { flexDirection: 'row', alignItems: 'flex-start', marginBottom: 11 },
  dBulletDot: { width: 7, height: 7, borderRadius: 4, marginTop: 8, marginRight: 12 },
  dBulletTxt: { flex: 1, fontSize: 14.5, color: '#45544D', lineHeight: 22 },
  stepRow: { flexDirection: 'row', alignItems: 'flex-start', backgroundColor: '#fff', borderRadius: 14, padding: 14, marginTop: 8 },
  stepTitle: { fontSize: 14.5, fontWeight: '600', color: INK },
  stepDone: { color: '#8A968F', textDecorationLine: 'line-through' },
  stepDesc: { fontSize: 13, color: MUTE, marginTop: 3 },
  stepMeta: { fontSize: 12, color: '#5F6D66', marginTop: 5, fontWeight: '500' },
  stepNote: { marginTop: 8, backgroundColor: '#F1F8F4', borderRadius: 10, borderLeftWidth: 3, borderLeftColor: '#10B981', paddingVertical: 8, paddingHorizontal: 10 },
  stepNoteLbl: { fontSize: 11, fontWeight: '800', color: '#047857', textTransform: 'uppercase', letterSpacing: 0.4, marginBottom: 3 },
  stepNoteTxt: { fontSize: 13, lineHeight: 18, color: INK },
  dHero: { alignItems: 'center', paddingTop: 6, paddingBottom: 4 },
  dHeroAvatar: { width: 76, height: 76, borderRadius: 24, alignItems: 'center', justifyContent: 'center', marginBottom: 12 },
  dHeroAvatarTxt: { color: '#fff', fontSize: 28, fontWeight: '800' },
  dChipsRow: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'center', gap: 8, marginTop: 10 },
  infoRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 9 },
  infoIcon: { width: 34, height: 34, borderRadius: 10, backgroundColor: '#ECFDF5', alignItems: 'center', justifyContent: 'center', marginRight: 12 },
  infoLabel: { fontSize: 12, color: MUTE },
  infoValue: { fontSize: 14.5, fontWeight: '600', color: INK, marginTop: 1 },
  /* Deux cartes statistiques côte à côte (169 px, libellé capitales + valeur 20/21 px) */
  miniKpiRow: { flexDirection: 'row', gap: 12, marginTop: 16 },
  miniKpi: { flex: 1, backgroundColor: '#fff', borderRadius: R_CARD, borderWidth: 1, borderColor: LINE, paddingHorizontal: 16, paddingVertical: 15, gap: 5, ...SH_CARD },
  miniKpiVal: { fontSize: 20, fontWeight: '800', color: BRAND, letterSpacing: -0.4 },
  miniKpiLbl: { fontSize: 9.5, fontWeight: '700', color: MUTE, letterSpacing: 0.6, textTransform: 'uppercase' },
  dTotal: { fontSize: 20, fontWeight: '800', color: INK },
  dMuted: { fontSize: 12.5, color: MUTE },
  lineRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 13 },
  lineSep: { borderTopWidth: 1, borderTopColor: SEP },
  lineLabel: { fontSize: 13.5, fontWeight: '600', color: INK },
  lineQty: { fontSize: 11.5, color: MUTE, marginTop: 3 },
  lineTotal: { fontSize: 13.5, fontWeight: '700', color: INK },
  /* Boutons d'action (nœuds 9:39 / 9:44 / 9:49) : plein vert, contour menthe, contour neutre. */
  dWebBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 7, marginTop: 10, paddingVertical: 14, borderRadius: R_BTN, borderWidth: 1.5, borderColor: LINE, backgroundColor: '#fff' },
  dWebBtnTxt: { fontSize: 13.5, fontWeight: '600', color: INK_2 },
  dPrimaryBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, marginTop: 20, paddingVertical: 15, borderRadius: R_BTN, backgroundColor: BRAND, ...SH_BTN },
  dPrimaryBtnTxt: { fontSize: 15, fontWeight: '700', color: '#fff' },
  dActBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, marginTop: 10, paddingVertical: 15, borderRadius: R_BTN, borderWidth: 1.5, borderColor: '#A7F3D0', backgroundColor: '#ECFDF5' },
  dActBtnTxt: { fontSize: 15, fontWeight: '700', color: '#065F46' },
  dDangerBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, marginTop: 10, paddingVertical: 14, borderRadius: R_BTN, borderWidth: 1.5, borderColor: '#FECACA', backgroundColor: '#FEF2F2' },
  dDangerBtnTxt: { fontSize: 14, fontWeight: '700', color: '#991B1B' },
  /* Lignes de paiement (nœud 10:36) et étapes de dossier (nœud 14:35). */
  ckPayRow: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingHorizontal: 14, paddingVertical: 12 },
  ckPayName: { fontSize: 13.5, fontWeight: '700', color: INK },
  ckPaySub: { fontSize: 11, color: MUTE, marginTop: 4 },
  ckPayAmt: { fontSize: 14, fontWeight: '800', color: INK, fontVariant: ['tabular-nums'] },
  ckPayChip: { alignSelf: 'flex-start', marginTop: 4, paddingHorizontal: 8, paddingVertical: 4, borderRadius: 999 },
  ckPayChipTxt: { fontSize: 10, fontWeight: '700' },
  payAct: { width: 36, height: 36, borderRadius: R_CHIP, alignItems: 'center', justifyContent: 'center', backgroundColor: '#ECFDF5', borderWidth: 1, borderColor: '#A7F3D0' },
  grStepRow: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: 16, paddingVertical: 13 },
  grStepBox: { width: 22, height: 22, borderRadius: 7, borderWidth: 1.6, borderColor: '#CBD5D1', backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center' },
  grStepBoxOn: { backgroundColor: BRAND, borderColor: BRAND },
  grStepTxt: { flex: 1, fontSize: 14, color: INK, fontWeight: '600' },
  grStepTxtDone: { color: INK_3, textDecorationLine: 'line-through', fontWeight: '500' },
  grStepDate: { fontSize: 11, color: INK_3 },
  /* Barre de progression des étapes (nœud 14:32) : 6 px, r3. */
  grProgTrack: { height: 6, borderRadius: 3, backgroundColor: LINE, overflow: 'hidden', marginBottom: 10 },
  grProgFill: { height: 6, borderRadius: 3, backgroundColor: BRAND },
  /* Tuiles d'action du dossier (nœud 16:3) : 3 colonnes, icône au-dessus du libellé. */
  grActRow: { flexDirection: 'row', gap: 9, marginTop: 2 },
  grAct: { flex: 1, alignItems: 'center', gap: 6, paddingVertical: 12, borderRadius: R_BTN, borderWidth: 1.5 },
  grActTxt: { fontSize: 12, fontWeight: '700' },
  /* Tarifs de campagne (nœud 10:25) : 3 colonnes, le 1er tarif est mis en avant. */
  ckTierRow: { flexDirection: 'row', gap: 8 },
  ckTier: { flex: 1, alignItems: 'center', gap: 3, paddingHorizontal: 13, paddingVertical: 10, borderRadius: 14, borderWidth: 1, borderColor: LINE, backgroundColor: '#fff' },
  ckTierOn: { borderWidth: 1.8, borderColor: BRAND, backgroundColor: '#ECFDF5' },
  ckTierName: { fontSize: 12, fontWeight: '600', color: INK_2 },
  ckTierNameOn: { color: '#065F46' },
  ckTierAmt: { fontSize: 14.5, fontWeight: '800', color: INK },
  ckTierAmtOn: { color: BRAND },
  tierChip: { paddingHorizontal: 12, paddingVertical: 9, borderRadius: 11, borderWidth: 1.5, borderColor: '#E7EEEA', backgroundColor: '#fff', marginRight: 8, marginBottom: 8 },
  tierChipOn: { borderColor: BRAND, backgroundColor: '#ECFDF5' },
  tierChipTxt: { fontSize: 13, fontWeight: '700', color: '#5F6D66' },
  tierChipTxtOn: { color: BRAND },

  /* Formulaires natifs */
  formContent: { padding: 18, paddingBottom: 30 },
  formFooter: { padding: 14, paddingBottom: Platform.OS === 'ios' ? 26 : 24, backgroundColor: '#fff', borderTopWidth: 1, borderTopColor: '#EEF2F6' },
  formOk: { flexDirection: 'row', alignItems: 'center', gap: 9, backgroundColor: '#ECFDF5', borderWidth: 1, borderColor: '#A7F3D0', borderRadius: 14, padding: 13, marginBottom: 14 },
  formOkTxt: { flex: 1, fontSize: 13.5, color: '#065F46', fontWeight: '600' },
  colorRow: { flexDirection: 'row', alignItems: 'flex-start', gap: 12 },
  colorSwatch: { width: 44, height: 44, borderRadius: 12, borderWidth: 1, borderColor: LINE, marginTop: 24 },
  formErr: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: '#FEF2F2', borderWidth: 1, borderColor: '#FECACA', borderRadius: 12, padding: 12, marginBottom: 14 },
  formErrTxt: { flex: 1, color: '#B91C1C', fontSize: 13.5, fontWeight: '500' },
  fLabel: { fontSize: 13, fontWeight: '600', color: '#45544D', marginBottom: 6 },
  fInput: { backgroundColor: '#fff', borderWidth: 1.5, borderColor: '#E7EEEA', borderRadius: 12, paddingHorizontal: 14, paddingVertical: Platform.OS === 'ios' ? 13 : 10, fontSize: 15, color: INK },
  fHint: { fontSize: 11.5, color: MUTE, marginTop: 5 },
  segWrap: { flexDirection: 'row', backgroundColor: '#EEF2F6', borderRadius: 12, padding: 4, gap: 4 },
  segItem: { flex: 1, paddingVertical: 9, borderRadius: 9, alignItems: 'center' },
  segItemOn: { backgroundColor: '#fff', shadowColor: '#0B1A13', shadowOpacity: 0.08, shadowRadius: 6, shadowOffset: { width: 0, height: 2 }, elevation: 2 },
  segTxt: { fontSize: 13, fontWeight: '600', color: '#5F6D66' },
  segTxtOn: { color: BRAND },
  switchRow: { flexDirection: 'row', alignItems: 'center', backgroundColor: '#F4F8F6', borderRadius: 12, padding: 14, marginTop: 16 },
  switchLabel: { fontSize: 14, fontWeight: '600', color: INK },
  switchSub: { fontSize: 12, color: MUTE, marginTop: 3, lineHeight: 16 },
  formCardHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 10 },
  formCardTitle: { fontSize: 15, fontWeight: '700', color: INK, marginBottom: 10 },
  formLink: { fontSize: 13.5, fontWeight: '600', color: BRAND },
  pickedClient: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: '#F0FDF9', borderWidth: 1, borderColor: '#D1FAE5', borderRadius: 12, padding: 14 },
  pickedName: { fontSize: 15, fontWeight: '700', color: INK },
  projPickBtn: { flexDirection: 'row', alignItems: 'center', gap: 9, backgroundColor: '#F4F8F6', borderWidth: 1, borderColor: '#E7EEEA', borderRadius: 12, paddingVertical: 14, paddingHorizontal: 15 },
  projPickTxt: { fontSize: 14.5, fontWeight: '600', color: '#5F6D66' },
  projPersonAv: { width: 38, height: 38, borderRadius: 11, alignItems: 'center', justifyContent: 'center' },
  projPersonAvTxt: { color: '#fff', fontSize: 13, fontWeight: '800' },
  projPersonRole: { fontSize: 12, color: '#8A968F', marginTop: 1 },
  projTeamWrap: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  projTeamChip: { flexDirection: 'row', alignItems: 'center', gap: 7, backgroundColor: '#F0FDF9', borderWidth: 1, borderColor: '#D1FAE5', borderRadius: 999, paddingLeft: 4, paddingRight: 11, paddingVertical: 4 },
  projTeamAv: { width: 26, height: 26, borderRadius: 13, alignItems: 'center', justifyContent: 'center' },
  projTeamAvTxt: { color: '#fff', fontSize: 10.5, fontWeight: '800' },
  projTeamName: { fontSize: 13, fontWeight: '700', color: INK },
  projTeamDone: { backgroundColor: BRAND, borderRadius: 13, paddingVertical: 15, alignItems: 'center', marginTop: 10 },
  projTeamDoneTxt: { color: '#fff', fontSize: 15, fontWeight: '800' },
  pickedMail: { fontSize: 12.5, color: MUTE, marginTop: 2 },
  lineCard: { backgroundColor: '#fff', borderWidth: 1, borderColor: '#EEF2F6', borderRadius: 14, padding: 14, marginBottom: 12 },
  lineCardHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 10 },
  lineCardIdx: { fontSize: 12.5, fontWeight: '700', color: MUTE },
  line3: { flexDirection: 'row', gap: 8 },
  addLineBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, paddingVertical: 12, borderRadius: 12, borderWidth: 1.5, borderStyle: 'dashed', borderColor: '#CBD5D1' },
  addLineTxt: { fontSize: 14, fontWeight: '600', color: BRAND },
  totalsBox: { backgroundColor: '#fff', borderRadius: 14, padding: 16, marginTop: 14, borderWidth: 1, borderColor: '#EEF2F6' },
  stepEditRow: { flexDirection: 'row', alignItems: 'center', marginBottom: 10 },
  stepEditIdx: { width: 24, fontSize: 14, fontWeight: '700', color: MUTE, textAlign: 'center', marginRight: 6 },
  selectRow: { flexDirection: 'row', alignItems: 'center', backgroundColor: '#fff', borderWidth: 1.5, borderColor: '#E7EEEA', borderRadius: 12, paddingHorizontal: 14, paddingVertical: 14, marginBottom: 12 },
  selectVal: { flex: 1, fontSize: 15, color: INK, fontWeight: '600' },
  scanBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, paddingVertical: 15, borderRadius: 14, borderWidth: 1.5, borderColor: '#BAE6FD', backgroundColor: '#F0F9FF' },
  scanBtnTxt: { fontSize: 15, fontWeight: '700', color: '#0369A1' },
  catWrap: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  catChip: { paddingVertical: 8, paddingHorizontal: 13, borderRadius: 20, backgroundColor: '#EEF2F6' },
  catChipOn: { backgroundColor: BRAND },
  catTxt: { fontSize: 13, fontWeight: '600', color: '#5F6D66' },
  catTxtOn: { color: '#fff' },
  bilanHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  bilanRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 10 },
  bilanLabel: { fontSize: 13.5, fontWeight: '600', color: INK },
  bilanCount: { fontSize: 12, color: MUTE, marginTop: 2 },
  bilanAmount: { fontSize: 14.5, fontWeight: '700', color: INK },
  bilanTotalRow: { borderTopWidth: 1, borderTopColor: '#EEF2F6', marginTop: 4, paddingTop: 12, justifyContent: 'space-between' },
  upsellCard: { alignItems: 'center', backgroundColor: '#FFFBEB', borderWidth: 1, borderColor: '#FDE68A', borderRadius: 16, padding: 18, marginTop: 6 },
  upsellTxt: { fontSize: 13.5, color: '#92400E', textAlign: 'center', marginTop: 8, lineHeight: 19 },
  upsellBtn: { marginTop: 12, backgroundColor: '#D97706', paddingVertical: 10, paddingHorizontal: 20, borderRadius: 12 },
  upsellBtnTxt: { color: '#fff', fontSize: 14, fontWeight: '700' },

  /* Agenda */
  /* Agenda (nœud 18:18) : titre de jour en capitales, carte par jour, barre d'accent 3×42. */
  /* Tableau de bord natif */
  dashBars: { flexDirection: 'row', alignItems: 'flex-end', gap: 2, height: 54, marginTop: 14, marginBottom: 8 },
  dashBar: { flex: 1, borderRadius: 2, minWidth: 2 },
  dashAxis: { fontSize: 10.5, color: INK_3 },
  dashStack: { flexDirection: 'row', height: 12, borderRadius: 6, overflow: 'hidden', backgroundColor: LINE },
  dashLegend: { marginTop: 14, gap: 9 },
  dashLegItem: { flexDirection: 'row', alignItems: 'center', gap: 9 },
  dashDot: { width: 9, height: 9, borderRadius: 5 },
  dashLegTxt: { flex: 1, fontSize: 13, color: MUTE, fontWeight: '500' },
  dashLegNum: { fontSize: 13.5, fontWeight: '700', color: INK, fontVariant: ['tabular-nums'] },
  dashAct: { borderRadius: R_BTN, borderWidth: 1, padding: 14, marginBottom: 10 },
  dashActTitle: { fontSize: 14, fontWeight: '700' },
  dashActBody: { fontSize: 12.5, color: MUTE, marginTop: 4, lineHeight: 18 },
  dashDue: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: 14, paddingVertical: 13 },
  dashDueBar: { width: 3, height: 34, borderRadius: 2 },
  dashDueTitle: { fontSize: 13.5, fontWeight: '700', color: INK },
  dashDueSub: { fontSize: 11.5, color: MUTE, marginTop: 3 },
  dashDueDays: { fontSize: 11.5, fontWeight: '700', color: MUTE, fontVariant: ['tabular-nums'] },

  agDay: { fontSize: 10, fontWeight: '700', color: MUTE, letterSpacing: 0.7, textTransform: 'uppercase', marginBottom: 10 },
  agGroup: { backgroundColor: '#fff', borderRadius: R_CARD, borderWidth: 1, borderColor: LINE, overflow: 'hidden' },
  agCard: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: 14, paddingVertical: 13 },
  agSep: { borderTopWidth: 1, borderTopColor: SEP },
  agBar: { width: 3, height: 42, borderRadius: 2 },
  agTime: { width: 56 }, // « Journée » (événement sur la journée) tient sur une ligne
  agTimeTxt: { fontSize: 12, fontWeight: '800' },
  agTitle: { fontSize: 14.5, fontWeight: '700', color: INK },
  agMeta: { flexDirection: 'row', alignItems: 'center', gap: 6, marginTop: 5 },
  agSub: { fontSize: 11.5, color: MUTE },

  /* Canaux */
  chanCard: { flexDirection: 'row', alignItems: 'center', backgroundColor: '#fff', borderRadius: 15, padding: 14, marginBottom: 10, borderWidth: 1, borderColor: '#EFF3F1', shadowColor: '#0B3B2A', shadowOpacity: 0.05, shadowRadius: 12, shadowOffset: { width: 0, height: 5 }, elevation: 2 },
  chanIcon: { width: 44, height: 44, borderRadius: 13, alignItems: 'center', justifyContent: 'center', marginRight: 13 },
  chanName: { fontSize: 15.5, fontWeight: '700', color: INK },
  chanSub: { fontSize: 12.5, color: MUTE, marginTop: 2 },
  chanDot: { width: 10, height: 10, borderRadius: 5, backgroundColor: BRAND, marginRight: 8 },

  /* Chat */
  msgRow: { flexDirection: 'row', alignItems: 'flex-end', marginBottom: 12 },
  msgRowSelf: { justifyContent: 'flex-end' },
  msgAvatar: { width: 32, height: 32, borderRadius: 10, alignItems: 'center', justifyContent: 'center', marginRight: 8 },
  msgAvatarTxt: { color: '#fff', fontSize: 12, fontWeight: '800' },
  msgBubbleWrap: { maxWidth: '78%' },
  msgAuthor: { fontSize: 12, fontWeight: '700', color: '#45544D', marginBottom: 3, marginLeft: 4 },
  msgReply: { borderLeftWidth: 3, borderLeftColor: '#CBD5D1', paddingLeft: 8, marginBottom: 4, marginLeft: 4 },
  msgReplyAuthor: { fontSize: 11.5, fontWeight: '700', color: '#5F6D66' },
  msgReplyTxt: { fontSize: 11.5, color: MUTE },
  msgBubble: { backgroundColor: '#fff', borderRadius: 16, paddingVertical: 10, paddingHorizontal: 13, shadowColor: '#0B1A13', shadowOpacity: 0.05, shadowRadius: 6, shadowOffset: { width: 0, height: 2 }, elevation: 1 },
  msgBubbleSelf: { backgroundColor: BRAND },
  msgTxt: { fontSize: 14.5, color: INK, lineHeight: 20 },
  msgTime: { fontSize: 10.5, color: '#B6C0CC', marginTop: 3, marginHorizontal: 4 },
  // Bandeau « N messages masqués · Réafficher » (NativeChat, appui long → Masquer)
  msgHiddenBar: { flexDirection: 'row', alignItems: 'center', alignSelf: 'center', gap: 6, backgroundColor: '#F1F5F4', borderRadius: 14, paddingVertical: 7, paddingHorizontal: 12, marginBottom: 12 },
  msgHiddenTxt: { fontSize: 12.5, color: MUTE, fontWeight: '600' },
  composer: { flexDirection: 'row', alignItems: 'flex-end', padding: 10, paddingBottom: Platform.OS === 'ios' ? 24 : 10, backgroundColor: '#fff', borderTopWidth: 1, borderTopColor: '#EEF2F6', gap: 8 },
  composerInput: { flex: 1, maxHeight: 110, backgroundColor: '#F1F5F4', borderRadius: 20, paddingHorizontal: 16, paddingTop: Platform.OS === 'ios' ? 11 : 8, paddingBottom: Platform.OS === 'ios' ? 11 : 8, fontSize: 15, color: INK },
  composerBtn: { width: 44, height: 44, borderRadius: 22, backgroundColor: BRAND, alignItems: 'center', justifyContent: 'center' },

  /* Menu Plus (hub) */
  moreHeader: { flexDirection: 'row', alignItems: 'center', padding: 18, paddingTop: 22, backgroundColor: '#fff', borderBottomWidth: 1, borderBottomColor: '#EEF2F6' },
  moreAvatar: { width: 54, height: 54, borderRadius: 17, backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center', marginRight: 14, borderWidth: 1, borderColor: 'rgba(15,23,42,0.06)', shadowColor: '#0B1A13', shadowOpacity: 0.10, shadowRadius: 10, shadowOffset: { width: 0, height: 5 }, elevation: 3 },
  moreAvatarImg: { width: 42, height: 42, borderRadius: 11 },
  moreAvatarTxt: { fontSize: 19, fontWeight: '800', color: BRAND },
  moreOrg: { fontSize: 18, fontWeight: '800', color: INK },
  moreSub: { fontSize: 13, color: MUTE, marginTop: 2 },
  moreGroupTitle: { fontSize: 11, fontWeight: '700', color: '#8A968F', marginLeft: 2, textTransform: 'uppercase', letterSpacing: 0.6 },
  moreGroupHead: { flexDirection: 'row', alignItems: 'center', gap: 8, marginBottom: 10 },
  adminTag: { flexDirection: 'row', alignItems: 'center', gap: 3, backgroundColor: '#FEF3C7', borderColor: '#FDE68A', borderWidth: 1, borderRadius: 999, paddingHorizontal: 7, paddingVertical: 2 },
  adminTagCorner: { position: 'absolute', top: 6, right: 6, backgroundColor: '#FEF3C7', borderColor: '#FDE68A', borderWidth: 1, borderRadius: 6, paddingHorizontal: 5, paddingVertical: 1, zIndex: 2 },
  adminTagTxt: { fontSize: 9, fontWeight: '800', color: '#B45309', letterSpacing: 0.2 },
  moreGrid: { flexDirection: 'row', flexWrap: 'wrap', gap: 10 },
  moreItem: { width: '31%', backgroundColor: '#fff', borderRadius: 16, paddingVertical: 16, paddingHorizontal: 6, alignItems: 'center', borderWidth: 1, borderColor: '#EFF3F1', shadowColor: '#0B3B2A', shadowOpacity: 0.05, shadowRadius: 12, shadowOffset: { width: 0, height: 5 }, elevation: 2 },
  moreItemIcon: { width: 44, height: 44, borderRadius: 13, backgroundColor: '#ECFDF5', alignItems: 'center', justifyContent: 'center', marginBottom: 8, borderWidth: 1, borderColor: '#D1FAE5' },
  moreItemTxt: { fontSize: 12, fontWeight: '600', color: INK, textAlign: 'center' },
  founderBlock: { marginBottom: 22 },
  founderBanner: { flexDirection: 'row', alignItems: 'center', gap: 13, backgroundColor: '#1F1804', borderRadius: 18, borderWidth: 1, borderColor: 'rgba(252,211,77,0.35)', paddingVertical: 15, paddingHorizontal: 16, marginBottom: 12 },
  founderStar: { width: 40, height: 40, borderRadius: 12, backgroundColor: '#FCD34D', alignItems: 'center', justifyContent: 'center' },
  founderTitle: { fontSize: 15.5, fontWeight: '800', color: '#FCD34D', letterSpacing: 0.2 },
  founderSub: { fontSize: 12, color: '#D6C79A', marginTop: 2 },
  founderGrid: { flexDirection: 'row', flexWrap: 'wrap', gap: 10 },
  founderItem: { width: '31%', backgroundColor: '#FFFBEB', borderRadius: 16, borderWidth: 1, borderColor: '#FDE68A', paddingVertical: 15, paddingHorizontal: 6, alignItems: 'center' },
  founderItemIcon: { width: 42, height: 42, borderRadius: 12, backgroundColor: '#FEF3C7', alignItems: 'center', justifyContent: 'center', marginBottom: 7 },
  founderItemTxt: { fontSize: 11.5, fontWeight: '700', color: '#92400E', textAlign: 'center' },
  markAllBtn: { flexDirection: 'row', alignItems: 'center', gap: 7, alignSelf: 'flex-end', marginHorizontal: 16, marginTop: 4, marginBottom: -4, paddingVertical: 8, paddingHorizontal: 12, borderRadius: 10, backgroundColor: '#ECFDF5', borderWidth: 1, borderColor: '#A7F3D0' },
  markAllTxt: { fontSize: 12.5, fontWeight: '700', color: BRAND },
  chanNewPill: { backgroundColor: BRAND, borderRadius: 999, paddingHorizontal: 9, paddingVertical: 3, marginRight: 4 },
  chanNewTxt: { color: '#fff', fontSize: 10.5, fontWeight: '800' },
  moreBadge: { position: 'absolute', top: -5, right: -8, minWidth: 18, height: 18, borderRadius: 9, backgroundColor: '#EF4444', alignItems: 'center', justifyContent: 'center', paddingHorizontal: 4, borderWidth: 2, borderColor: '#fff' },
  moreBadgeTxt: { color: '#fff', fontSize: 10, fontWeight: '800' },
  tabBadge: { position: 'absolute', top: -6, right: -10, minWidth: 17, height: 17, borderRadius: 9, backgroundColor: '#EF4444', alignItems: 'center', justifyContent: 'center', paddingHorizontal: 4, borderWidth: 1.5, borderColor: '#fff' },
  tabBadgeTxt: { color: '#fff', fontSize: 9.5, fontWeight: '800' },
  logoutBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, marginTop: 6, paddingVertical: 14, borderRadius: 14, borderWidth: 1.5, borderColor: '#FECACA', backgroundColor: '#FEF2F2' },
  logoutTxt: { fontSize: 15, fontWeight: '700', color: '#DC2626' },

  /* Stats */
  statGrid: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'space-between' },
  statCard: { width: '48%', backgroundColor: '#fff', borderRadius: 16, padding: 16, marginBottom: 12, shadowColor: '#0B1A13', shadowOpacity: 0.05, shadowRadius: 10, shadowOffset: { width: 0, height: 4 }, elevation: 2 },
  statVal: { fontSize: 22, fontWeight: '800', letterSpacing: -0.4 },
  statLbl: { fontSize: 12.5, color: MUTE, marginTop: 4 },
  bar: { width: 22, borderRadius: 6, backgroundColor: BRAND, marginTop: 6 },
  barVal: { fontSize: 10, color: '#5F6D66', fontWeight: '600' },
  barLbl: { fontSize: 10.5, color: MUTE, marginTop: 6 },

  /* Notifications */
  notifCard: { flexDirection: 'row', alignItems: 'flex-start', backgroundColor: '#fff', borderRadius: 15, padding: 14, marginBottom: 9, borderWidth: 1, borderColor: '#EFF3F1', shadowColor: '#0B3B2A', shadowOpacity: 0.045, shadowRadius: 12, shadowOffset: { width: 0, height: 5 }, elevation: 1 },
  notifUnread: { backgroundColor: '#F7FFFC', borderWidth: 1, borderColor: '#D1FAE5' },
  notifIcon: { width: 36, height: 36, borderRadius: 11, backgroundColor: '#F1F5F4', alignItems: 'center', justifyContent: 'center', marginRight: 12 },
  notifTitle: { fontSize: 14, fontWeight: '600', color: INK, lineHeight: 19 },
  notifBody: { fontSize: 12.5, color: '#5F6D66', marginTop: 2 },
  notifAgo: { fontSize: 11, color: MUTE, marginTop: 4 },
  notifChevron: { alignSelf: 'center', marginLeft: 6 },
  ndHead: { flexDirection: 'row', alignItems: 'flex-start', gap: 2 },
  ndTitle: { fontSize: 17, fontWeight: '800', color: INK, lineHeight: 23 },
  ndDate: { fontSize: 12, color: MUTE, marginTop: 4 },
  ndBody: { fontSize: 14.5, color: INK_2, lineHeight: 21 },

  /* Coach IA */
  coachWeek: { fontSize: 13, fontWeight: '700', color: BRAND, marginBottom: 10 },
  coachRow: { flexDirection: 'row', alignItems: 'flex-start', gap: 9, backgroundColor: '#fff', borderRadius: 12, padding: 13, marginBottom: 8 },
  coachRowTxt: { flex: 1, fontSize: 14, color: '#45544D', lineHeight: 20 },
  recoCard: { flexDirection: 'row', alignItems: 'flex-start', gap: 12, backgroundColor: '#F0FDF9', borderWidth: 1, borderColor: '#D1FAE5', borderRadius: 14, padding: 14, marginBottom: 10 },
  recoIcon: { fontSize: 22 },
  recoTitle: { fontSize: 14.5, fontWeight: '700', color: INK },
  recoWhy: { fontSize: 13, color: '#45544D', marginTop: 3, lineHeight: 18 },

  /* Réglages */
  logoRow: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  logoBox: { width: 64, height: 64, borderRadius: 16, backgroundColor: '#F1F5F4', alignItems: 'center', justifyContent: 'center', overflow: 'hidden' },
  logoImg: { width: 64, height: 64, borderRadius: 16 },
  settingsRow: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: '#fff', borderRadius: 12, padding: 15, marginTop: 10, shadowColor: '#0B1A13', shadowOpacity: 0.04, shadowRadius: 8, shadowOffset: { width: 0, height: 3 }, elevation: 1 },
  planCardBox: { backgroundColor: '#fff', borderRadius: 14, padding: 14, marginBottom: 18, borderWidth: 1, borderColor: '#E7EDEA' },
  planCardSub: { fontSize: 12.5, color: '#5F6D66', marginTop: 2 },
  planCardSum: { fontSize: 13, color: '#45544D', lineHeight: 19, marginTop: 10 },
  planCardState: { flexDirection: 'row', alignItems: 'flex-start', gap: 8, borderRadius: 10, paddingHorizontal: 10, paddingVertical: 8, marginTop: 10 },
  planCardStateTxt: { flex: 1, fontSize: 12.5, lineHeight: 18, fontWeight: '600' },
  planCardUsage: { marginTop: 12, paddingTop: 10, borderTopWidth: 1, borderTopColor: '#EEF2F0' },
  planCardUsageTitle: { fontSize: 10.5, fontWeight: '800', color: '#8A9A92', letterSpacing: 0.6, textTransform: 'uppercase' },
  planCardUsageTxt: { fontSize: 13, color: INK, fontWeight: '600', marginBottom: 4 },
  planCardNote: { fontSize: 11.5, color: '#8A968F', lineHeight: 16, marginTop: 8 },
  setPlanCard: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: '#fff', borderRadius: 14, padding: 14, marginBottom: 18, borderWidth: 1, borderColor: '#E7EDEA' },
  setPlanIc: { width: 36, height: 36, borderRadius: 11, alignItems: 'center', justifyContent: 'center' },
  setPlanLbl: { fontSize: 10.5, fontWeight: '800', color: '#8A9A92', letterSpacing: 0.6 },
  setPlanVal: { fontSize: 14.5, fontWeight: '700', color: INK, marginTop: 2 },
  settingsRowTxt: { flex: 1, fontSize: 14.5, fontWeight: '600', color: INK },
  deleteTxt: { fontSize: 13.5, color: '#DC2626', fontWeight: '600', textDecorationLine: 'underline' },

  /* Back arrow sur les écrans d'onglet */
  projBack: { width: 34, height: 34, alignItems: 'center', justifyContent: 'center', marginLeft: -6, marginRight: 2 },

  /* Carte Analyse IA (factures) */
  aiCard: { backgroundColor: '#F5F3FF', borderWidth: 1, borderColor: '#DDD6FE', borderRadius: 16, padding: 15, marginTop: 14, marginBottom: 6 },
  aiHead: { flexDirection: 'row', alignItems: 'center', gap: 6, marginBottom: 8 },
  aiTitle: { fontSize: 13, fontWeight: '800', color: '#6D28D9', letterSpacing: 0.2 },
  aiTxt: { fontSize: 14, color: '#45544D', lineHeight: 20 },
  aiMuted: { fontSize: 13, color: '#7C6FAE' },
  aiBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 7, marginTop: 12, paddingVertical: 11, borderRadius: 12, backgroundColor: '#EDE9FE' },
  aiBtnTxt: { fontSize: 14, fontWeight: '700', color: '#6D28D9' },

  /* Cockpit IA (stats) */
  cockpitCard: { borderRadius: 20, padding: 18, marginBottom: 18 },
  cockpitHead: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  cockpitTitle: { flex: 1, fontSize: 15.5, fontWeight: '800', color: '#fff' },
  healthPill: { backgroundColor: 'rgba(255,255,255,0.22)', paddingVertical: 4, paddingHorizontal: 11, borderRadius: 20 },
  healthTxt: { color: '#fff', fontSize: 12.5, fontWeight: '800' },
  cockpitSummary: { color: 'rgba(255,255,255,0.95)', fontSize: 14, lineHeight: 20, marginTop: 12 },
  cockpitInsight: { flexDirection: 'row', alignItems: 'flex-start', gap: 8, marginTop: 8 },
  cockpitBullet: { color: 'rgba(255,255,255,0.7)', fontSize: 15, fontWeight: '800', lineHeight: 19 },
  cockpitInsightTxt: { flex: 1, color: 'rgba(255,255,255,0.9)', fontSize: 13.5, lineHeight: 19 },
  cockpitAction: { flexDirection: 'row', alignItems: 'flex-start', gap: 10, backgroundColor: 'rgba(255,255,255,0.14)', borderRadius: 13, padding: 12 },
  cockpitActTitle: { color: '#fff', fontSize: 14, fontWeight: '700' },
  cockpitActWhy: { color: 'rgba(255,255,255,0.82)', fontSize: 12.5, marginTop: 2, lineHeight: 17 },
  cockpitEmpty: { color: 'rgba(255,255,255,0.9)', fontSize: 13.5, lineHeight: 19, marginTop: 10 },
  cockpitBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, marginTop: 16, paddingVertical: 13, borderRadius: 13, backgroundColor: '#fff' },
  cockpitBtnTxt: { fontSize: 14.5, fontWeight: '800', color: '#4F46E5' },

  /* Boutons Bilan PDF */
  bilanNote: { fontSize: 12.5, color: '#8A968F', marginTop: 12, lineHeight: 17 },
  pdfRow: { flexDirection: 'row', gap: 10, marginTop: 12 },
  pdfBtn: { flex: 1, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, paddingVertical: 13, borderRadius: 13, borderWidth: 1.5, borderColor: '#DDD6FE', backgroundColor: '#F5F3FF' },
  pdfBtnTxt: { fontSize: 12.5, fontWeight: '700', color: '#4F46E5' },

  /* Bouton retour flottant (pages web / PDF) */
  floatBack: { position: 'absolute', top: 10, left: 12, flexDirection: 'row', alignItems: 'center', gap: 2, backgroundColor: 'rgba(255,255,255,0.96)', borderRadius: 22, paddingVertical: 8, paddingLeft: 8, paddingRight: 14, shadowColor: '#0B1A13', shadowOpacity: 0.16, shadowRadius: 10, shadowOffset: { width: 0, height: 4 }, elevation: 6 },
  floatBackTxt: { fontSize: 14.5, fontWeight: '700', color: INK },

  emptyBox: { alignItems: 'center', paddingTop: 70, paddingHorizontal: 30 },
  emptyTxt: { color: '#5F6D66', fontSize: 15, marginTop: 14, fontWeight: '500' },
  emptySub: { color: '#8A968F', fontSize: 13, marginTop: 8, textAlign: 'center', lineHeight: 19 },
  formRow2: { flexDirection: 'row', alignItems: 'flex-start' },
  listNewBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, backgroundColor: BRAND, borderRadius: R_BTN, paddingVertical: 14, marginBottom: 20, ...SH_BTN },
  // Bouton posé juste sous une rangée de cartes statistiques : sans cette marge
  // il touche les cartes, dont l'ombre déborde par-dessus.
  afterStats: { marginTop: 18 },
  listNewTxt: { color: '#fff', fontSize: 15, fontWeight: '700' },
  emptyBtn: { marginTop: 18, backgroundColor: BRAND, paddingVertical: 12, paddingHorizontal: 22, borderRadius: 12 },
  emptyBtnTxt: { color: '#fff', fontSize: 14.5, fontWeight: '700' },

  /* Tab bar */
  /* Barre d'onglets (nœud 3:40) : 358×66, r26, blanc 92 %, bordure #E7EEEA,
     ombre 0 10 26 -6 rgba(10,59,41,.16). Le dock ne rogne pas : le « + » déborde. */
  // Dock de 84 px : la barre (66) est calée en bas, le « + » (58) démarre à top:0.
  // 84 − 66 = 18 px de débordement, exactement l'écart de la maquette — et comme le
  // bouton reste DANS les limites du dock, aucun rognage possible (iOS comme Android).
  tabDock: { height: 84, justifyContent: 'flex-end', marginBottom: Platform.OS === 'ios' ? 6 : 18 },
  tabBar: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', height: 66, marginHorizontal: 16, borderRadius: 26, paddingVertical: 11, backgroundColor: 'rgba(255,255,255,0.96)', borderWidth: 1, borderColor: LINE, shadowColor: '#0A3B29', shadowOpacity: 0.16, shadowRadius: 18, shadowOffset: { width: 0, height: 10 }, elevation: 14 },
  tab: { width: 70, alignItems: 'center', justifyContent: 'center', gap: 4 },
  tabSpacer: { width: 64, height: 44 },
  tabLabel: { fontSize: 9.5, fontWeight: '500', color: INK_3 },
  tabLabelOn: { fontWeight: '700', color: BRAND },
  /* Bouton « + » (nœud 22:2) : 58×58, anneau blanc 4 px, chevauche le haut de la barre. */
  fabWrap: { position: 'absolute', left: 0, right: 0, top: 0, alignItems: 'center' },
  fab: { width: 58, height: 58, borderRadius: 29, backgroundColor: BRAND, alignItems: 'center', justifyContent: 'center', borderWidth: 4, borderColor: '#fff', shadowColor: '#057352', shadowOpacity: 0.38, shadowRadius: 12, shadowOffset: { width: 0, height: 8 }, elevation: 10 },
  founderStrip: { flexDirection: 'row', alignItems: 'center', gap: 9, backgroundColor: '#1F1804', borderTopWidth: 1, borderTopColor: 'rgba(252,211,77,0.35)', paddingHorizontal: 16, paddingVertical: 11 },
  founderStripStar: { width: 26, height: 26, borderRadius: 8, backgroundColor: '#FCD34D', alignItems: 'center', justifyContent: 'center' },
  founderStripTxt: { fontSize: 13.5, fontWeight: '800', color: '#FCD34D', letterSpacing: 0.2 },
  founderStripHint: { flex: 1, fontSize: 11.5, color: '#B8A76E', marginLeft: 2 },
  fdWrap: { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, backgroundColor: '#0B0F0D' },
  fdTop: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingHorizontal: 14, paddingVertical: 10 },
  fdBack: { width: 36, height: 36, borderRadius: 11, backgroundColor: '#18211C', alignItems: 'center', justifyContent: 'center' },
  fdTopTitle: { fontSize: 15, fontWeight: '700', color: '#EAF2EE' },
  fdAssoBtn: { flexDirection: 'row', alignItems: 'center', gap: 5, backgroundColor: '#FCD34D', borderRadius: 999, paddingHorizontal: 12, paddingVertical: 8 },
  fdAssoTxt: { fontSize: 12, fontWeight: '800', color: '#0B0F0D', letterSpacing: 0.2 },
  fdHelloRow: { flexDirection: 'row', alignItems: 'center', gap: 10, flexWrap: 'wrap' },
  fdHello: { fontSize: 24, fontWeight: '800', color: '#EAF2EE', letterSpacing: -0.5 },
  fdSeal: { backgroundColor: '#FCD34D', borderRadius: 999, paddingHorizontal: 10, paddingVertical: 4 },
  fdSealTxt: { fontSize: 10.5, fontWeight: '800', color: '#3A2A08' },
  fdHelloSub: { fontSize: 12.5, color: '#8A9A92', marginTop: 6, marginBottom: 16 },
  fdKpis: { flexDirection: 'row', flexWrap: 'wrap', gap: 12 },
  fdKpi: { width: '47.5%', flexGrow: 1, backgroundColor: '#131A16', borderRadius: 16, borderWidth: 1, borderColor: 'rgba(255,255,255,0.07)', padding: 15, overflow: 'hidden' },
  fdKpiGlow: { position: 'absolute', top: 0, left: 0, right: 0, height: 3 },
  fdKpiTop: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  fdKpiLabel: { fontSize: 10.5, fontWeight: '700', letterSpacing: 0.4, color: '#8A9A92', textTransform: 'uppercase' },
  fdKpiIcon: { width: 28, height: 28, borderRadius: 9, alignItems: 'center', justifyContent: 'center' },
  fdKpiVal: { fontSize: 25, fontWeight: '800', letterSpacing: -0.8, marginTop: 10 },
  fdKpiSub: { fontSize: 11, color: '#8A9A92', marginTop: 5 },
  fdPanel: { backgroundColor: '#131A16', borderRadius: 16, borderWidth: 1, borderColor: 'rgba(255,255,255,0.07)', padding: 6, marginTop: 8 },
  fdPanelTitle: { fontSize: 12.5, fontWeight: '700', color: '#EAF2EE', paddingHorizontal: 10, paddingTop: 10, paddingBottom: 6 },
  fdSignal: { flexDirection: 'row', alignItems: 'center', gap: 11, paddingVertical: 11, paddingHorizontal: 10 },
  fdSignalIcon: { width: 32, height: 32, borderRadius: 9, alignItems: 'center', justifyContent: 'center' },
  fdSignalTxt: { flex: 1, fontSize: 13, fontWeight: '600', color: '#EAF2EE' },
  fdSectionTitle: { fontSize: 14, fontWeight: '750', color: '#EAF2EE', marginTop: 22, marginBottom: 10 },
  fdOrgRow: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 12, paddingHorizontal: 10 },
  fdOrgBorder: { borderTopWidth: 1, borderTopColor: 'rgba(255,255,255,0.05)' },
  fdOrgName: { fontSize: 14, fontWeight: '650', color: '#EAF2EE' },
  fdOrgSub: { fontSize: 11.5, color: '#8A9A92', marginTop: 2 },
  fdChip: { borderRadius: 999, paddingHorizontal: 10, paddingVertical: 3 },
  fdChipTxt: { fontSize: 11, fontWeight: '700' },
  fdShortcuts: { flexDirection: 'row', flexWrap: 'wrap', gap: 12 },
  fdShortcut: { width: '30%', flexGrow: 1, backgroundColor: '#131A16', borderRadius: 14, borderWidth: 1, borderColor: 'rgba(252,211,77,0.18)', paddingVertical: 15, alignItems: 'center' },
  fdShortcutIcon: { width: 40, height: 40, borderRadius: 12, backgroundColor: 'rgba(252,211,77,0.12)', alignItems: 'center', justifyContent: 'center', marginBottom: 8 },
  fdShortcutTxt: { fontSize: 11.5, fontWeight: '700', color: '#EAF2EE', textAlign: 'center' },
  fdLogout: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 9, marginTop: 24, paddingVertical: 15, borderRadius: 14, backgroundColor: 'rgba(220,38,38,0.10)', borderWidth: 1, borderColor: 'rgba(248,113,113,0.28)' },
  fdLogoutTxt: { fontSize: 15, fontWeight: '700', color: '#FCA5A5' },

  /* ===== Cockpit Fondateur — clair & premium ===== */
  fcWrap: { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, backgroundColor: '#EEF3FA' },
  fcScroll: { flex: 1, backgroundColor: '#EEF3FA' },
  // Annuaire national (fondateur)
  dirBanner: { backgroundColor: '#0369A1', borderRadius: 18, padding: 18, marginBottom: 16, alignItems: 'center' },
  dirBannerBig: { color: '#fff', fontSize: 30, fontWeight: '800' },
  dirBannerLbl: { color: '#BAE6FD', fontSize: 13, marginTop: 2, fontWeight: '600' },
  dirRow: { flexDirection: 'row', alignItems: 'center', backgroundColor: '#fff', borderRadius: 14, padding: 14, marginBottom: 10, shadowColor: '#0B1A13', shadowOpacity: 0.05, shadowRadius: 8, shadowOffset: { width: 0, height: 3 }, elevation: 2 },
  dirIco: { width: 38, height: 38, borderRadius: 11, alignItems: 'center', justifyContent: 'center', marginRight: 12 },
  dirRowT: { flex: 1, fontSize: 15, fontWeight: '700', color: '#0B1A13' },
  dirRowS: { fontSize: 12, color: '#5F6D66', marginTop: 2 },
  dirCount: { backgroundColor: '#F0F9FF', borderRadius: 20, paddingHorizontal: 11, paddingVertical: 4, marginRight: 6 },
  dirCountT: { color: '#0369A1', fontWeight: '800', fontSize: 13 },
  dirDeptCard: { backgroundColor: '#fff', borderRadius: 14, padding: 12, marginBottom: 12, shadowColor: '#0B1A13', shadowOpacity: 0.05, shadowRadius: 8, shadowOffset: { width: 0, height: 3 }, elevation: 2 },
  dirDeptHead: { flexDirection: 'row', alignItems: 'center' },
  dirDeptCode: { color: '#2563EB', fontWeight: '800', fontSize: 14 },
  dirChips: { flexDirection: 'row', flexWrap: 'wrap', gap: 7, marginTop: 11 },
  dirChip: { flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: '#F1F5F4', borderRadius: 20, paddingHorizontal: 11, paddingVertical: 6 },
  dirChipT: { fontSize: 12, color: '#45544D', fontWeight: '600' },
  dirChipN: { fontSize: 11, color: '#0369A1', fontWeight: '800' },
  dirListCount: { fontSize: 13, color: '#5F6D66', fontWeight: '700', marginBottom: 10 },
  dirAsso: { backgroundColor: '#fff', borderRadius: 14, padding: 14, marginBottom: 10, shadowColor: '#0B1A13', shadowOpacity: 0.05, shadowRadius: 8, shadowOffset: { width: 0, height: 3 }, elevation: 2 },
  dirAssoName: { fontSize: 14.5, fontWeight: '700', color: '#0B1A13' },
  dirAssoMeta: { fontSize: 12, color: '#5F6D66', marginTop: 3 },
  dirEmailRow: { flexDirection: 'row', alignItems: 'center', gap: 6, marginTop: 7 },
  dirEmailTxt: { fontSize: 12.5, color: '#047857', fontWeight: '600' },
  dirAssoActions: { flexDirection: 'row', gap: 9, marginTop: 12 },
  dirActBtn: { flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: '#F0F9FF', borderRadius: 10, paddingHorizontal: 12, paddingVertical: 8 },
  dirActBtnP: { backgroundColor: '#0369A1' },
  dirActTxt: { fontSize: 12.5, fontWeight: '700', color: '#0369A1' },
  dirEmpty: { alignItems: 'center', paddingVertical: 44, gap: 8 },
  dirEmptyT: { fontSize: 16, fontWeight: '700', color: '#45544D' },
  dirEmptyS: { fontSize: 13, color: '#5F6D66', textAlign: 'center', lineHeight: 19 },
  dirLegal: { flexDirection: 'row', gap: 9, backgroundColor: '#EFF6FF', borderRadius: 12, padding: 13, marginTop: 16, alignItems: 'flex-start' },
  dirLegalTxt: { flex: 1, fontSize: 11.5, color: '#45544D', lineHeight: 17 },
  fcHeaderWrap: { borderBottomLeftRadius: 30, borderBottomRightRadius: 30, overflow: 'hidden', shadowColor: '#047857', shadowOpacity: 0.3, shadowRadius: 22, shadowOffset: { width: 0, height: 12 }, elevation: 8 },
  fcHeader: { paddingTop: 8, paddingHorizontal: 16, paddingBottom: 52, position: 'relative', overflow: 'hidden' },
  fcOrbGold: { position: 'absolute', top: -50, right: -30, width: 180, height: 180, borderRadius: 90, backgroundColor: 'rgba(252,211,77,0.18)' },
  fcOrbDark: { position: 'absolute', bottom: -70, left: -50, width: 170, height: 170, borderRadius: 85, backgroundColor: 'rgba(2,49,34,0.4)' },
  fcTopRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 14 },
  fcBack: { width: 34, height: 34, borderRadius: 11, backgroundColor: 'rgba(255,255,255,0.16)', borderWidth: 1, borderColor: 'rgba(255,255,255,0.2)', alignItems: 'center', justifyContent: 'center' },
  fcTopTitle: { fontSize: 13, fontWeight: '800', color: '#EAF2EE', letterSpacing: 0.3 },
  fcAssoBtn: { flexDirection: 'row', alignItems: 'center', gap: 5, backgroundColor: '#FCD34D', borderRadius: 999, paddingHorizontal: 11, paddingVertical: 7 },
  fcAssoTxt: { fontSize: 11.5, fontWeight: '900', color: '#3A2A08' },
  fcHelloRow: { flexDirection: 'row', alignItems: 'center', gap: 9, flexWrap: 'wrap' },
  fcHello: { fontSize: 24, fontWeight: '800', color: '#fff', letterSpacing: -0.5 },
  fcSeal: { backgroundColor: '#FCD34D', borderRadius: 999, paddingHorizontal: 9, paddingVertical: 4 },
  fcSealTxt: { fontSize: 10, fontWeight: '900', color: '#3A2A08' },
  fcSubRow: { flexDirection: 'row', alignItems: 'center', gap: 7, marginTop: 8 },
  fcLive: { width: 7, height: 7, borderRadius: 4, backgroundColor: '#6EE7B7' },
  fcSub: { fontSize: 12, color: 'rgba(255,255,255,0.9)', fontWeight: '500' },

  fcSpotShadow: { marginTop: -34, borderRadius: 22, shadowColor: '#025138', shadowOpacity: 0.22, shadowRadius: 22, shadowOffset: { width: 0, height: 14 }, elevation: 9 },
  fcSpot: { borderRadius: 22, padding: 17, overflow: 'hidden', backgroundColor: 'rgba(255,255,255,0.78)', borderWidth: 1, borderColor: 'rgba(255,255,255,0.9)' },
  fcSpotGloss: { position: 'absolute', top: 0, left: 0, right: 0, height: 44, backgroundColor: 'rgba(255,255,255,0.35)' },
  fcSpotTop: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  fcSpotIc: { width: 30, height: 30, borderRadius: 10, backgroundColor: '#FEF3C7', alignItems: 'center', justifyContent: 'center' },
  fcSpotLb: { flex: 1, fontSize: 12, fontWeight: '800', color: '#7C5410', letterSpacing: 0.2 },
  fcSpotChip: { backgroundColor: 'rgba(5,150,105,0.12)', borderRadius: 999, paddingHorizontal: 9, paddingVertical: 4 },
  fcSpotChipTxt: { fontSize: 10.5, fontWeight: '800', color: '#047857' },
  fcSpotVal: { fontSize: 33, fontWeight: '800', color: '#052E23', letterSpacing: -1, marginTop: 11 },
  fcSpotUnit: { fontSize: 16, fontWeight: '700', color: '#7C8A83' },
  fcDistTrack: { flexDirection: 'row', height: 9, borderRadius: 6, backgroundColor: 'rgba(6,95,70,0.1)', marginTop: 14, overflow: 'hidden' },
  fcDistFill: { height: 9 },
  fcDistMeta: { flexDirection: 'row', gap: 16, marginTop: 8 },
  fcDistTxt: { fontSize: 11.5, color: '#45544D', fontWeight: '600' },

  fcActions: { flexDirection: 'row', gap: 10, marginTop: 14 },
  fcNotif: { flexDirection: 'row', alignItems: 'center', gap: 7, backgroundColor: '#fff', borderRadius: 14, paddingHorizontal: 13, paddingVertical: 13, borderWidth: 1, borderColor: '#E7EDEA' },
  fcNotifTxt: { fontSize: 13, fontWeight: '700', color: '#45544D' },
  fcNotifPill: { backgroundColor: '#EF4444', borderRadius: 999, paddingHorizontal: 6, paddingVertical: 1, minWidth: 18, alignItems: 'center' },
  fcNotifPillTxt: { color: '#fff', fontSize: 10, fontWeight: '900' },
  fcCreate: { flex: 1, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, backgroundColor: '#FCD34D', borderRadius: 14, paddingVertical: 13, shadowColor: '#B45309', shadowOpacity: 0.25, shadowRadius: 12, shadowOffset: { width: 0, height: 6 }, elevation: 3 },
  fcCreateTxt: { fontSize: 13.5, fontWeight: '900', color: '#3A2A08' },

  fcMiniRow: { flexDirection: 'row', gap: 10, marginTop: 12 },
  fcMini: { flex: 1, backgroundColor: '#fff', borderRadius: 17, padding: 13, borderWidth: 1, borderColor: '#E7EDEA', shadowColor: '#0B3B2A', shadowOpacity: 0.05, shadowRadius: 12, shadowOffset: { width: 0, height: 6 }, elevation: 2 },
  fcMiniIc: { width: 30, height: 30, borderRadius: 9, alignItems: 'center', justifyContent: 'center', marginBottom: 9 },
  fcMiniVal: { fontSize: 21, fontWeight: '800', color: INK, letterSpacing: -0.5 },
  fcMiniLb: { fontSize: 11.5, fontWeight: '700', color: '#45544D', marginTop: 1 },
  fcMiniSub: { fontSize: 9.5, color: '#8A9A92', marginTop: 2 },
  fcMonthCard: { backgroundColor: '#fff', borderRadius: 17, padding: 15, marginTop: 12, borderWidth: 1, borderColor: '#E7EDEA', shadowColor: '#0B3B2A', shadowOpacity: 0.05, shadowRadius: 12, shadowOffset: { width: 0, height: 6 }, elevation: 2 },
  fcMonthTitle: { fontSize: 12.5, fontWeight: '800', color: '#45544D', marginBottom: 12 },
  fcMonthRow: { flexDirection: 'row', alignItems: 'center' },
  fcMonthItem: { flex: 1, alignItems: 'center' },
  fcMonthVal: { fontSize: 20, fontWeight: '800', letterSpacing: -0.5 },
  fcMonthLb: { fontSize: 10, color: '#8A9A92', marginTop: 2, fontWeight: '600', textAlign: 'center' },
  fcMonthSep: { width: 1, height: 30, backgroundColor: '#EEF2F1' },

  fcSecRow: { flexDirection: 'row', alignItems: 'center', gap: 8, marginTop: 22, marginBottom: 10 },
  fcSec: { fontSize: 11.5, fontWeight: '800', color: '#8A9A92', letterSpacing: 0.7 },
  fcSecN: { backgroundColor: '#FEE2E2', borderRadius: 999, paddingHorizontal: 7, paddingVertical: 1 },
  fcSecNTxt: { fontSize: 10, fontWeight: '900', color: '#DC2626' },
  fcSignal: { flexDirection: 'row', alignItems: 'center', gap: 11, backgroundColor: '#fff', borderRadius: 14, padding: 12, marginBottom: 8, borderWidth: 1, borderColor: '#E7EDEA' },
  fcSignalIc: { width: 34, height: 34, borderRadius: 10, alignItems: 'center', justifyContent: 'center' },
  fcSignalTxt: { flex: 1, fontSize: 13, fontWeight: '700', color: '#2B3A33' },

  fcTiles: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'space-between' },
  fcTile: { width: '48%', backgroundColor: '#fff', borderRadius: 18, padding: 15, marginBottom: 12, borderWidth: 1, borderColor: '#E7EDEA', shadowColor: '#0B3B2A', shadowOpacity: 0.06, shadowRadius: 14, shadowOffset: { width: 0, height: 7 }, elevation: 2 },
  fcTileIc: { width: 44, height: 44, borderRadius: 13, alignItems: 'center', justifyContent: 'center', marginBottom: 12 },
  fcTileBadge: { position: 'absolute', top: 12, right: 12, minWidth: 20, height: 20, borderRadius: 10, backgroundColor: '#EF4444', alignItems: 'center', justifyContent: 'center', paddingHorizontal: 5, borderWidth: 1.5, borderColor: '#fff' },
  fcTileBadgeTxt: { color: '#fff', fontSize: 11, fontWeight: '800' },
  fcTileTitle: { fontSize: 14.5, fontWeight: '800', color: INK },
  fcTileDesc: { fontSize: 11, color: '#8A9A92', marginTop: 2 },

  fcPanel: { backgroundColor: '#fff', borderRadius: 18, padding: 6, borderWidth: 1, borderColor: '#E7EDEA', shadowColor: '#0B3B2A', shadowOpacity: 0.05, shadowRadius: 14, shadowOffset: { width: 0, height: 7 }, elevation: 2 },
  fcOrgRow: { flexDirection: 'row', alignItems: 'center', gap: 11, paddingVertical: 11, paddingHorizontal: 10 },
  fcOrgBorder: { borderTopWidth: 1, borderTopColor: '#F1F5F4' },
  fcOrgAv: { width: 36, height: 36, borderRadius: 11, backgroundColor: '#ECFDF5', alignItems: 'center', justifyContent: 'center' },
  fcOrgAvTxt: { fontSize: 12.5, fontWeight: '800', color: '#047857' },
  fcOrgName: { fontSize: 14, fontWeight: '800', color: INK },
  fcOrgSub: { fontSize: 11, color: '#8A9A92', marginTop: 1 },
  fcChip: { borderRadius: 999, paddingHorizontal: 9, paddingVertical: 4 },
  fcChipTxt: { fontSize: 10.5, fontWeight: '800' },
  trialLine: { flexDirection: 'row', alignItems: 'center', gap: 6, alignSelf: 'flex-start', maxWidth: '100%', borderRadius: 8, paddingHorizontal: 8, paddingVertical: 4, marginTop: 10 },
  trialLineTxt: { fontSize: 11.5, fontWeight: '800', flexShrink: 1 },
  fcActTrial: { flex: 1, backgroundColor: '#FFFBEB', borderWidth: 1, borderColor: '#FDE68A' },
  fcActTrialTxt: { fontSize: 13, fontWeight: '800', color: '#B45309' },
  fcSpotNote: { fontSize: 10.5, color: '#8A9A92', marginTop: 6 },
  odPlanCard: { backgroundColor: '#fff', borderRadius: 16, borderWidth: 1.5, padding: 14, marginTop: 6, marginBottom: 4 },
  odPlanIc: { width: 36, height: 36, borderRadius: 11, alignItems: 'center', justifyContent: 'center' },
  odPlanLbl: { fontSize: 10.5, fontWeight: '800', color: '#8A9A92', letterSpacing: 0.6 },
  odPlanName: { fontSize: 16, fontWeight: '800', color: INK, marginTop: 1 },
  odPlanPrice: { fontSize: 13, fontWeight: '600', color: '#5F6D66' },
  odPlanBadge: { fontSize: 13, fontWeight: '800', marginTop: 10 },
  odExtendRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 8, marginTop: 12 },
  odExtendBtn: { flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: '#FFFBEB', borderWidth: 1.5, borderColor: '#FDE68A', borderRadius: 11, paddingVertical: 9, paddingHorizontal: 12 },
  odExtendTxt: { fontSize: 13, fontWeight: '800', color: '#B45309' },
  odHint: { fontSize: 12.5, color: '#5F6D66', lineHeight: 18, marginBottom: 8 },
  fcSeeAll: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, paddingVertical: 12, marginTop: 2 },
  fcSeeAllTxt: { fontSize: 13, fontWeight: '800', color: '#059669' },
  fcLogout: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 9, marginTop: 22, paddingVertical: 15, borderRadius: 14, backgroundColor: '#FEF2F2', borderWidth: 1, borderColor: '#FECACA' },
  fcLogoutTxt: { fontSize: 15, fontWeight: '800', color: '#DC2626' },

  /* Associations natives — filtres + actions */
  fcFilters: { flexDirection: 'row', gap: 8, paddingHorizontal: 16, paddingTop: 10, paddingBottom: 4, flexWrap: 'wrap' },
  fcFilter: { backgroundColor: '#fff', borderRadius: 999, paddingHorizontal: 14, paddingVertical: 8, borderWidth: 1, borderColor: '#E7EEEA' },
  fcFilterOn: { backgroundColor: '#059669', borderColor: '#059669' },
  fcFilterTxt: { fontSize: 12.5, fontWeight: '700', color: '#5F6D66' },
  fcFilterTxtOn: { color: '#fff' },
  fcOrgCard: { backgroundColor: '#fff', borderRadius: 16, padding: 14, marginBottom: 12, borderWidth: 1, borderColor: '#E7EDEA', shadowColor: '#0B3B2A', shadowOpacity: 0.05, shadowRadius: 12, shadowOffset: { width: 0, height: 6 }, elevation: 2 },
  fcOrgCardTop: { flexDirection: 'row', alignItems: 'center', gap: 11 },
  fcOrgUnpaid: { fontSize: 11.5, fontWeight: '700', color: '#B91C1C', marginTop: 10 },
  fcOrgActions: { flexDirection: 'row', gap: 9, marginTop: 12 },
  fcAct: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, borderRadius: 11, paddingVertical: 10, paddingHorizontal: 16 },
  fcActGo: { flex: 1, backgroundColor: '#059669' },
  fcActGoTxt: { fontSize: 13, fontWeight: '800', color: '#fff' },
  fcActNo: { flex: 1, backgroundColor: '#FEF2F2', borderWidth: 1, borderColor: '#FECACA' },
  fcActNoTxt: { fontSize: 13, fontWeight: '800', color: '#B91C1C' },
  fcBlogTile: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: '#fff', borderRadius: 18, padding: 15, marginTop: 2, borderWidth: 1, borderColor: '#E7EDEA', shadowColor: '#0B3B2A', shadowOpacity: 0.06, shadowRadius: 14, shadowOffset: { width: 0, height: 7 }, elevation: 2 },
  fcBlogIc: { width: 44, height: 44, borderRadius: 13, backgroundColor: '#FFFBEB', alignItems: 'center', justifyContent: 'center' },

  /* Fondateur — pages natives (paiements / stats / blog / support) */
  fcFilters2: { flexDirection: 'row', gap: 8, marginTop: 14, marginBottom: 6, flexWrap: 'wrap' },
  fcInvCard: { backgroundColor: '#fff', borderRadius: 15, padding: 14, marginTop: 11, borderWidth: 1, borderColor: '#E7EDEA', shadowColor: '#0B3B2A', shadowOpacity: 0.04, shadowRadius: 10, shadowOffset: { width: 0, height: 5 }, elevation: 1 },
  fcInvAmount: { fontSize: 16, fontWeight: '800', color: INK },
  fcPayBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 7, backgroundColor: '#059669', borderRadius: 11, paddingVertical: 11, marginTop: 12 },
  fcPayTxt: { color: '#fff', fontSize: 13.5, fontWeight: '800' },
  fcStatGrid: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'space-between' },
  fcStatCard: { width: '48%', backgroundColor: '#fff', borderRadius: 16, padding: 14, marginBottom: 12, borderWidth: 1, borderColor: '#E7EDEA', shadowColor: '#0B3B2A', shadowOpacity: 0.05, shadowRadius: 12, shadowOffset: { width: 0, height: 6 }, elevation: 2 },
  fcStatVal: { fontSize: 22, fontWeight: '800', color: INK, marginTop: 11, letterSpacing: -0.5 },
  fcStatLb: { fontSize: 12.5, fontWeight: '700', color: '#45544D', marginTop: 2 },
  fcStatSub: { fontSize: 10.5, color: '#8A9A92', marginTop: 2 },
  fcBars: { flexDirection: 'row', alignItems: 'flex-end', justifyContent: 'space-between', backgroundColor: '#fff', borderRadius: 16, padding: 16, borderWidth: 1, borderColor: '#E7EDEA' },
  fcBarCol: { flex: 1, alignItems: 'center', gap: 6 },
  fcBarVal: { fontSize: 11, fontWeight: '800', color: '#45544D' },
  fcBarTrack: { height: 80, justifyContent: 'flex-end' },
  fcBarFill: { width: 18, borderRadius: 6, backgroundColor: '#059669' },
  fcBarLbl: { fontSize: 9.5, color: '#8A968F', fontWeight: '600' },
  fcArtCard: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: '#fff', borderRadius: 15, padding: 13, marginTop: 11, borderWidth: 1, borderColor: '#E7EDEA' },
  fcArtIc: { width: 40, height: 40, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  fcTicketCard: { flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: '#fff', borderRadius: 15, padding: 14, marginTop: 11, borderWidth: 1, borderColor: '#E7EDEA' },
  fcUnread: { backgroundColor: '#EF4444', borderRadius: 999, minWidth: 20, paddingHorizontal: 6, paddingVertical: 1, alignItems: 'center' },
  fcUnreadTxt: { color: '#fff', fontSize: 10.5, fontWeight: '900' },

  /* Blog — génération IA & programmation */
  blogGenBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, backgroundColor: '#7C3AED', borderRadius: 14, paddingVertical: 15, marginTop: 16, shadowColor: '#6D28D9', shadowOpacity: 0.3, shadowRadius: 14, shadowOffset: { width: 0, height: 7 }, elevation: 3 },
  blogGenTxt: { color: '#fff', fontSize: 15, fontWeight: '800' },
  blogQueueRow: { flexDirection: 'row', alignItems: 'center', gap: 11, backgroundColor: '#fff', borderRadius: 14, padding: 13, marginBottom: 9, borderWidth: 1, borderColor: '#F1E4C7' },
  blogQueueIc: { width: 34, height: 34, borderRadius: 10, backgroundColor: '#FEF3C7', alignItems: 'center', justifyContent: 'center' },
  blogModalWrap: { flex: 1, backgroundColor: 'rgba(15,23,42,0.45)', justifyContent: 'flex-end' },
  blogModal: { backgroundColor: '#fff', borderTopLeftRadius: 26, borderTopRightRadius: 26, padding: 20, paddingBottom: 30, maxHeight: '90%' },
  blogModalHandle: { width: 42, height: 5, borderRadius: 3, backgroundColor: '#E7EEEA', alignSelf: 'center', marginBottom: 14 },
  blogModalHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 14 },
  blogModalTitle: { fontSize: 19, fontWeight: '800', color: INK },
  blogBusy: { alignItems: 'center', paddingVertical: 30 },
  blogBusyTxt: { fontSize: 16, fontWeight: '800', color: INK, marginTop: 16, textAlign: 'center' },
  blogBusySub: { fontSize: 13, color: '#5F6D66', marginTop: 6, textAlign: 'center', paddingHorizontal: 20, lineHeight: 18 },
  blogOkIc: { width: 56, height: 56, borderRadius: 28, backgroundColor: '#059669', alignItems: 'center', justifyContent: 'center' },
  blogSecBtn: { paddingVertical: 13, paddingHorizontal: 22, borderRadius: 12, borderWidth: 1, borderColor: '#E7EEEA' },
  blogSecTxt: { fontSize: 15, fontWeight: '700', color: '#45544D' },
  blogPrimBtn: { paddingVertical: 13, paddingHorizontal: 28, borderRadius: 12, backgroundColor: BRAND },
  blogPrimTxt: { fontSize: 15, fontWeight: '800', color: '#fff' },
  blogLabel: { fontSize: 14, fontWeight: '700', color: '#45544D', marginTop: 12, marginBottom: 8 },
  blogInput: { backgroundColor: '#F4F8F6', borderWidth: 1, borderColor: '#E7EEEA', borderRadius: 13, paddingHorizontal: 14, paddingVertical: 12, fontSize: 15, color: INK, minHeight: 48 },
  blogCats: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  blogCat: { backgroundColor: '#F1F5F4', borderRadius: 999, paddingHorizontal: 13, paddingVertical: 9, borderWidth: 1, borderColor: '#E7EEEA' },
  blogCatOn: { backgroundColor: '#EDE9FE', borderColor: '#7C3AED' },
  blogCatTxt: { fontSize: 12.5, fontWeight: '600', color: '#5F6D66' },
  blogCatTxtOn: { color: '#6D28D9', fontWeight: '800' },
  blogSwitchRow: { flexDirection: 'row', alignItems: 'center', gap: 12, marginTop: 18, backgroundColor: '#F4F8F6', borderRadius: 13, padding: 14, borderWidth: 1, borderColor: '#E7EDEA' },
  blogSwitchTitle: { fontSize: 14.5, fontWeight: '700', color: INK },
  blogSwitchSub: { fontSize: 12, color: '#8A968F', marginTop: 2 },
  blogProgBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, borderRadius: 14, paddingVertical: 14, marginTop: 10, borderWidth: 1.5, borderColor: '#D1FAE5', backgroundColor: '#F0FDF9' },
  blogProgTxt: { color: BRAND, fontSize: 14.5, fontWeight: '800' },
  blogHint: { fontSize: 12, color: '#8A968F', marginTop: 12, lineHeight: 17, textAlign: 'center' },
  blogArtDate: { fontSize: 11, color: '#8A968F', marginTop: 4, fontWeight: '600' },
  blogQty: { minWidth: 50, alignItems: 'center', backgroundColor: '#F1F5F4', borderRadius: 12, paddingVertical: 11, paddingHorizontal: 14, borderWidth: 1.5, borderColor: '#E7EEEA' },
  blogQtyOn: { backgroundColor: '#7C3AED', borderColor: '#7C3AED' },
  blogQtyTxt: { fontSize: 16, fontWeight: '800', color: '#5F6D66' },
  blogQtyTxtOn: { color: '#fff' },

  /* Créer org — plans + identifiants */
  planChip: { backgroundColor: '#F4F8F6', borderRadius: 14, paddingHorizontal: 14, paddingVertical: 11, borderWidth: 1.5, borderColor: '#E7EEEA' },
  planChipOn: { backgroundColor: BRAND, borderColor: BRAND },
  planChipName: { fontSize: 13.5, fontWeight: '800', color: INK },
  planChipPrice: { fontSize: 11, color: '#5F6D66', marginTop: 1 },
  payRow: { flexDirection: 'row', alignItems: 'center', gap: 11, backgroundColor: '#F4F8F6', borderRadius: 13, padding: 13, borderWidth: 1.5, borderColor: '#E7EEEA' },
  payRowOn: { backgroundColor: '#ECFDF5', borderColor: BRAND },
  payLbl: { fontSize: 14, fontWeight: '700', color: INK },
  paySub: { fontSize: 12, color: '#5F6D66', marginTop: 1 },
  odHead: { flexDirection: 'row', alignItems: 'center', gap: 12, marginBottom: 8 },
  odTitle: { fontSize: 19, fontWeight: '800', color: INK },
  odMeta: { fontSize: 12.5, color: '#5F6D66', marginTop: 2 },
  odActions: { flexDirection: 'row', flexWrap: 'wrap', gap: 10, marginTop: 14 },
  odBtn: { flexDirection: 'row', alignItems: 'center', gap: 7, paddingVertical: 11, paddingHorizontal: 16, borderRadius: 12, borderWidth: 1.5 },
  odBtnTxt: { fontSize: 13.5, fontWeight: '700' },
  odPanel: { backgroundColor: '#fff', borderRadius: 14, borderWidth: 1, borderColor: '#E7EDEA', paddingHorizontal: 14 },
  odKv: { paddingVertical: 10 },
  odKvLbl: { fontSize: 11.5, fontWeight: '600', color: '#8A968F' },
  odKvVal: { fontSize: 14, fontWeight: '600', color: INK, marginTop: 2, lineHeight: 19 },
  odReview: { borderRadius: 14, borderWidth: 1.5, padding: 14, marginTop: 8, marginBottom: 6 },
  odReviewTitle: { fontSize: 14.5, fontWeight: '800', flex: 1 },
  odReviewTxt: { fontSize: 12.5, lineHeight: 18, marginTop: 6 },
  odMember: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 12 },
  odMemberBorder: { borderTopWidth: 1, borderTopColor: '#F1F5F4' },
  odMemberName: { fontSize: 14, fontWeight: '700', color: INK },
  odMemberMail: { fontSize: 12, color: '#8A968F', marginTop: 1 },
  plnCard: { flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: '#fff', borderRadius: 14, padding: 15, marginBottom: 10, borderWidth: 1, borderColor: '#E7EDEA' },
  plnName: { fontSize: 15, fontWeight: '800', color: INK },
  plnSub: { fontSize: 12, color: '#8A968F', marginTop: 2 },
  plnPrice: { fontSize: 14, fontWeight: '800', color: BRAND },
  plnGrid: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  plnQuota: { width: '48%', backgroundColor: '#F4F8F6', borderRadius: 11, padding: 10, borderWidth: 1, borderColor: '#E7EDEA' },
  plnQuotaLbl: { fontSize: 11.5, color: '#5F6D66', marginBottom: 4 },
  plnQuotaInp: { fontSize: 15, fontWeight: '700', color: INK, padding: 0 },
  plnPanel: { backgroundColor: '#fff', borderRadius: 14, borderWidth: 1, borderColor: '#E7EDEA', paddingHorizontal: 14, marginTop: 10 },
  plnFeat: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingVertical: 11 },
  plnFeatLbl: { fontSize: 14, color: INK, flex: 1 },
  fdCountLine: { fontSize: 12.5, color: '#8A968F', marginBottom: 10, fontWeight: '600' },
  fdProgTrack: { height: 5, borderRadius: 3, backgroundColor: '#EEF2F6', marginTop: 8, overflow: 'hidden' },
  fdProgFill: { height: '100%', borderRadius: 3, backgroundColor: BRAND },
  actRow: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 11, borderBottomWidth: 1, borderBottomColor: '#F1F5F4' },
  actIc: { width: 36, height: 36, borderRadius: 11, alignItems: 'center', justifyContent: 'center' },
  actLbl: { fontSize: 14, color: INK, fontWeight: '600' },
  actMeta: { fontSize: 12, color: '#8A968F', marginTop: 2 },
  setSec: { fontSize: 12, fontWeight: '800', color: '#8A968F', letterSpacing: 0.6, textTransform: 'uppercase', marginTop: 16, marginBottom: 4 },
  prBanner: { flexDirection: 'row', alignItems: 'center', gap: 8, borderWidth: 1, borderRadius: 12, padding: 12, marginBottom: 14 },
  prBannerTxt: { flex: 1, fontSize: 12.5, fontWeight: '600', lineHeight: 17 },
  prImport: { backgroundColor: '#fff', borderRadius: 14, borderWidth: 1, borderColor: '#E7EDEA', padding: 14, marginBottom: 16 },
  prHint: { fontSize: 11.5, color: '#8A968F', lineHeight: 16, marginTop: 6, marginBottom: 10 },
  credCard: { backgroundColor: '#F4F8F6', borderRadius: 16, padding: 16, marginTop: 16, borderWidth: 1, borderColor: '#E7EEEA' },
  credLbl: { fontSize: 12, fontWeight: '700', color: '#8A968F', textTransform: 'uppercase', letterSpacing: 0.4 },
  credVal: { fontSize: 16, fontWeight: '800', color: INK, marginTop: 3 },
  credDivider: { height: 1, backgroundColor: '#E7EDEA', marginVertical: 12 },
  pendingCard: { flexDirection: 'row', alignItems: 'flex-start', gap: 10, backgroundColor: '#FFFBEB', borderRadius: 14, padding: 14, marginTop: 14, borderWidth: 1, borderColor: '#FDE68A' },
  pendingTitle: { fontSize: 14, fontWeight: '800', color: '#92400E' },
  pendingSub: { fontSize: 12.5, lineHeight: 18, color: '#78350F', marginTop: 3 },
  od2faBtn: { flexDirection: 'row', alignItems: 'center', gap: 4, paddingVertical: 6, paddingHorizontal: 9, borderRadius: 9, backgroundColor: '#FFFBEB', borderWidth: 1, borderColor: '#FDE68A' },
  od2faTxt: { fontSize: 11.5, fontWeight: '700', color: '#B45309' },

  /* Support thread */
  supHead: { marginBottom: 14 },
  supTitle: { fontSize: 17, fontWeight: '800', color: INK },
  supMeta: { fontSize: 12, color: '#8A968F', marginTop: 3 },
  supMsgRow: { marginBottom: 10, flexDirection: 'row' },
  supMsgLeft: { justifyContent: 'flex-start' },
  supMsgRight: { justifyContent: 'flex-end' },
  supBubble: { maxWidth: '82%', borderRadius: 16, padding: 12 },
  supBubbleMe: { backgroundColor: BRAND, borderBottomRightRadius: 5 },
  supBubbleOrg: { backgroundColor: '#F1F5F4', borderBottomLeftRadius: 5 },
  supNote: { backgroundColor: '#FEF3C7', borderWidth: 1, borderColor: '#FDE68A' },
  supNoteLbl: { fontSize: 10, fontWeight: '800', color: '#B45309', marginBottom: 3, textTransform: 'uppercase' },
  supBody: { fontSize: 14.5, color: '#2B3A33', lineHeight: 20 },
  supAt: { fontSize: 10.5, color: '#8A968F', marginTop: 5, alignSelf: 'flex-end' },
  supClosed: { padding: 16, alignItems: 'center', borderTopWidth: 1, borderTopColor: '#EEF2F1' },
  supClosedTxt: { fontSize: 13, color: '#8A968F', fontWeight: '600' },
  supInputBar: { flexDirection: 'row', alignItems: 'flex-end', gap: 10, padding: 12, borderTopWidth: 1, borderTopColor: '#EEF2F1', backgroundColor: '#fff' },
  supInput: { flex: 1, maxHeight: 110, backgroundColor: '#F1F5F4', borderRadius: 20, paddingHorizontal: 16, paddingVertical: 11, fontSize: 15, color: INK },
  supSend: { width: 44, height: 44, borderRadius: 22, backgroundColor: BRAND, alignItems: 'center', justifyContent: 'center' },

  /* Contacts / prospects */
  ctcCard: { backgroundColor: '#fff', borderRadius: 15, padding: 14, marginBottom: 11, borderWidth: 1, borderColor: '#E7EDEA' },
  ctcTop: { flexDirection: 'row', alignItems: 'center', gap: 11 },
  ctcAv: { width: 38, height: 38, borderRadius: 11, alignItems: 'center', justifyContent: 'center' },
  ctcSubject: { fontSize: 13, fontWeight: '700', color: '#45544D', marginTop: 10 },
  ctcMsg: { fontSize: 13, color: '#5F6D66', marginTop: 4, lineHeight: 18 },
  ctcDetailMeta: { fontSize: 13, color: '#5F6D66', marginTop: 2 },
  ctcDetailSubject: { fontSize: 15, fontWeight: '800', color: INK, marginTop: 12 },
  ctcDetailBox: { backgroundColor: '#F4F8F6', borderRadius: 13, padding: 14, marginTop: 10, borderWidth: 1, borderColor: '#EEF2F1' },
  ctcDetailMsg: { fontSize: 14.5, color: '#2B3A33', lineHeight: 21 },

  /* Emails / SMS — périodes */
  periodCard: { backgroundColor: '#fff', borderRadius: 17, padding: 15, marginTop: 16, borderWidth: 1, borderColor: '#E7EDEA', shadowColor: '#0B3B2A', shadowOpacity: 0.05, shadowRadius: 12, shadowOffset: { width: 0, height: 6 }, elevation: 2 },
  periodHead: { flexDirection: 'row', alignItems: 'center', gap: 9, marginBottom: 13 },
  periodTitle: { fontSize: 13.5, fontWeight: '800', color: INK },
  periodRow: { flexDirection: 'row', gap: 8 },
  periodCell: { flex: 1, backgroundColor: '#F4F8F6', borderRadius: 12, paddingVertical: 12, alignItems: 'center', borderWidth: 1, borderColor: '#EEF2F1' },
  periodCellLb: { fontSize: 9, fontWeight: '700', color: '#8A968F', letterSpacing: 0.4 },
  periodCellVal: { fontSize: 22, fontWeight: '800', marginTop: 5, letterSpacing: -0.5 },

  /* Quick actions sheet */
  sheetBackdrop: { flex: 1, backgroundColor: 'rgba(15,23,42,0.45)', justifyContent: 'flex-end' },
  sheet: { backgroundColor: '#fff', borderTopLeftRadius: 24, borderTopRightRadius: 24, paddingHorizontal: 18, paddingTop: 10, paddingBottom: 34 },
  sheetHandle: { alignSelf: 'center', width: 40, height: 5, borderRadius: 3, backgroundColor: '#E7EEEA', marginBottom: 12 },
  sheetTitle: { fontSize: 18, fontWeight: '700', color: INK, marginBottom: 8, marginLeft: 4 },
  qaRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 13 },
  qaIcon: { width: 44, height: 44, borderRadius: 12, alignItems: 'center', justifyContent: 'center', marginRight: 14 },
  qaLabel: { flex: 1, fontSize: 16, fontWeight: '600', color: INK },

  /* Welcome — Liquid Glass */
  wBg: { flex: 1, backgroundColor: '#059669', overflow: 'hidden' },
  blob: { position: 'absolute', borderRadius: 9999 },
  blob1: { width: 380, height: 380, top: -110, right: -110, backgroundColor: 'rgba(255,255,255,0.10)' },
  blob2: { width: 320, height: 320, bottom: 20, left: -120, backgroundColor: 'rgba(16,201,141,0.22)' },
  blob3: { width: 240, height: 240, top: 200, right: 150, backgroundColor: 'rgba(255,255,255,0.06)' },
  wSafe: { flex: 1, paddingTop: Platform.OS === 'android' ? (StatusBar.currentHeight || 24) : 0, paddingBottom: Platform.OS === 'android' ? 16 : 0 },
  wScroll: { flexGrow: 1, justifyContent: 'space-between', paddingHorizontal: 24 },
  wTop: { alignItems: 'center', marginTop: 40 },
  logoHalo: { width: 116, height: 116, borderRadius: 34, alignItems: 'center', justifyContent: 'center', backgroundColor: 'rgba(255,255,255,0.10)', borderWidth: 1, borderColor: 'rgba(255,255,255,0.18)', marginBottom: 22 },
  logoRing: { width: 88, height: 88, borderRadius: 26, padding: 3, backgroundColor: 'rgba(255,255,255,0.55)', shadowColor: '#000', shadowOpacity: 0.28, shadowRadius: 26, shadowOffset: { width: 0, height: 14 }, elevation: 12 },
  logoTile: { flex: 1, borderRadius: 23, alignItems: 'center', justifyContent: 'center', overflow: 'hidden' },
  logoGloss: { position: 'absolute', top: 0, left: 0, right: 0, height: '48%', backgroundColor: 'rgba(255,255,255,0.55)', borderTopLeftRadius: 23, borderTopRightRadius: 23 },
  logoDot: { position: 'absolute', right: 18, bottom: 18, width: 22, height: 22, borderRadius: 11, backgroundColor: BRAND, shadowColor: BRAND, shadowOpacity: 0.5, shadowRadius: 6, shadowOffset: { width: 0, height: 2 } },
  brand: { color: '#fff', fontSize: 44, fontWeight: '800', letterSpacing: -0.8, textShadowColor: 'rgba(0,0,0,0.18)', textShadowOffset: { width: 0, height: 3 }, textShadowRadius: 12 },
  taglinePill: { marginTop: 10, paddingHorizontal: 14, paddingVertical: 6, borderRadius: 20, backgroundColor: 'rgba(255,255,255,0.14)', borderWidth: 1, borderColor: 'rgba(255,255,255,0.18)' },
  tagline: { color: 'rgba(255,255,255,0.95)', fontSize: 14.5, fontWeight: '500' },
  wFeatures: { marginVertical: 10 },
  glassCard: { flexDirection: 'row', alignItems: 'center', borderRadius: 18, paddingVertical: 16, paddingHorizontal: 16, marginBottom: 12, overflow: 'hidden', borderWidth: 1, borderColor: 'rgba(255,255,255,0.30)' },
  wFeatureIcon: { width: 40, height: 40, borderRadius: 12, backgroundColor: 'rgba(255,255,255,0.22)', alignItems: 'center', justifyContent: 'center', marginRight: 14 },
  wFeatureTxt: { color: '#fff', fontSize: 15.5, fontWeight: '600', flex: 1 },
  actions: { marginBottom: 20 },
  btnPrimary: { backgroundColor: '#fff', borderRadius: 16, paddingVertical: 17, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, shadowColor: '#000', shadowOpacity: 0.18, shadowRadius: 16, shadowOffset: { width: 0, height: 8 }, elevation: 5 },
  btnPrimaryTxt: { color: '#047857', fontSize: 17, fontWeight: '800' },
  btnGlassWrap: { marginTop: 12, borderRadius: 16, overflow: 'hidden' },
  btnGlass: { paddingVertical: 16, alignItems: 'center', borderWidth: 1.5, borderColor: 'rgba(255,255,255,0.45)', borderRadius: 16, overflow: 'hidden' },
  btnGhostTxt: { color: '#fff', fontSize: 16, fontWeight: '700' },
  wFooter: { color: 'rgba(255,255,255,0.9)', fontSize: 12.5, textAlign: 'center', marginTop: 18 },
  wLegal: { color: 'rgba(255,255,255,0.75)', fontSize: 12, textAlign: 'center', marginTop: 10 },
  wLegalLink: { color: 'rgba(255,255,255,0.92)', textDecorationLine: 'underline' },

  /* ===== Connexion native ===== */
  lgWrap: { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, backgroundColor: '#EAF6F1', overflow: 'hidden' },
  lgBlob: { position: 'absolute', borderRadius: 300 },
  lgBlob1: { width: 320, height: 320, backgroundColor: 'rgba(12,203,143,0.12)', top: -120, right: -90 },
  lgBlob2: { width: 300, height: 300, backgroundColor: 'rgba(5,150,105,0.10)', bottom: -110, left: -100 },
  lgBack: { flexDirection: 'row', alignItems: 'center', gap: 3, alignSelf: 'flex-start', backgroundColor: 'rgba(255,255,255,0.8)', borderRadius: 999, paddingVertical: 8, paddingHorizontal: 14, marginTop: 6, marginLeft: 16 },
  lgBackTxt: { fontSize: 15, fontWeight: '700', color: '#0B1A13' },
  lgScroll: { flexGrow: 1, justifyContent: 'center', padding: 20, paddingBottom: 40 },
  lgCard: { backgroundColor: '#fff', borderRadius: 26, padding: 24, shadowColor: '#0B3B2A', shadowOpacity: 0.1, shadowRadius: 30, shadowOffset: { width: 0, height: 16 }, elevation: 6, borderWidth: 1, borderColor: 'rgba(255,255,255,0.9)' },
  lgBrandRow: { alignItems: 'center' },
  lgBrand: { fontSize: 27, fontWeight: '800', color: '#111827', letterSpacing: -0.5 },
  lgBrandKit: { color: '#059669' },
  lgBrandDot: { color: '#059669' },
  lgTagline: { fontSize: 13.5, color: '#8A968F', textAlign: 'center', marginTop: 4, marginBottom: 22 },
  lgTitle: { fontSize: 30, fontWeight: '800', color: '#0B1A13', letterSpacing: -0.6 },
  lgSub: { fontSize: 14.5, color: '#5F6D66', marginTop: 4, marginBottom: 22 },
  lgLabel: { fontSize: 14, fontWeight: '700', color: '#45544D', marginBottom: 8, marginTop: 4 },
  lgInput: { backgroundColor: '#F4F8F6', borderWidth: 1, borderColor: '#E7EEEA', borderRadius: 14, paddingHorizontal: 15, paddingVertical: 14, fontSize: 15.5, color: '#0B1A13', marginBottom: 16 },
  lgPassRow: { flexDirection: 'row', alignItems: 'center', backgroundColor: '#F4F8F6', borderWidth: 1, borderColor: '#E7EEEA', borderRadius: 14, paddingHorizontal: 15, marginBottom: 6 },
  lgPassInput: { flex: 1, paddingVertical: 14, fontSize: 15.5, color: '#0B1A13' },
  lgError: { flexDirection: 'row', alignItems: 'center', gap: 7, backgroundColor: '#FEF2F2', borderRadius: 11, padding: 11, marginTop: 12, borderWidth: 1, borderColor: '#FECACA' },
  lgErrorTxt: { flex: 1, fontSize: 13, color: '#B91C1C', fontWeight: '600' },
  lgBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, backgroundColor: '#059669', borderRadius: 14, paddingVertical: 16, marginTop: 18, shadowColor: '#047857', shadowOpacity: 0.3, shadowRadius: 16, shadowOffset: { width: 0, height: 8 }, elevation: 4 },
  lgBtnOff: { opacity: 0.55 },
  lgBtnTxt: { color: '#fff', fontSize: 16, fontWeight: '800' },
  lgForgot: { color: '#059669', fontSize: 14, fontWeight: '700', marginTop: 12 },
  lgWithdraw: { color: '#5F6D66', fontSize: 13, fontWeight: '600', textDecorationLine: 'underline', marginTop: 10 },
  lgFace: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, marginTop: 6, paddingVertical: 13, borderRadius: 13, borderWidth: 1, borderColor: '#D1FAE5', backgroundColor: '#F0FDF9' },
  lgFaceTxt: { color: '#059669', fontSize: 14.5, fontWeight: '700' },
  lgDivider: { height: 1, backgroundColor: '#EEF2F1', marginVertical: 18 },
  lgFooter: { fontSize: 13.5, color: '#5F6D66', textAlign: 'center' },
  lgLink: { color: '#059669', fontWeight: '800' },
  lgHosted: { fontSize: 12.5, color: '#5F6D66', textAlign: 'center', marginTop: 18 },
  lgLegal: { fontSize: 12, color: '#8A968F', textAlign: 'center', marginTop: 10 },
  lgLegalLink: { color: '#45544D', textDecorationLine: 'underline' },
});
