#!/usr/bin/env node
/**
 * compose-page-produit.js — les deux ressources créatives de la page produit App Store d'Assokit (iOS 27).
 * ------------------------------------------------------------------------------------------------------------
 *   EN-TÊTE                 3840 × 1646 px, zone sûre 1646 × 661 à (1097, 493)   → ../en-tete-3840x1646.png
 *   RÉSULTATS DE RECHERCHE  3840 × 2560 px, zone sûre 2168 × 1030 à (836, 765)   → ../recherche-3840x2560.png
 * PNG RVB 8 bits, type de couleur 2, bloc sRGB, sans couche alpha.
 *
 *   node compose-page-produit.js                     → les deux images, puis les contrôles dans ../controle/
 *   node compose-page-produit.js --sans-controle     → les deux images seulement
 *   node compose-page-produit.js --sortie <dossier>  → écrit ailleurs que dans le dossier parent
 *
 * EN-TÊTE : la marque seule. Symbole en relief, mot-symbole officiel (tracés du logo blanc de la charte) et
 *   signature « Toute votre gestion. Un seul espace. » centrés dans la zone sûre. Aucun appareil, aucune capture.
 * RECHERCHE : le titre de l'aperçu 1 à gauche, l'écran d'accueil réel à droite, dans un cadre neutre vu de face
 *   (ni île, ni boutons, ni lignes d'antenne, ni reflet). L'écran est la capture brute
 *   ../../apercus-v2-sans-legende/01-accueil.png, réduite en Lanczos : rien n'y est redessiné.
 *
 * Fabrication en deux couches, pour qu'aucun dégradé ne fasse de bandes :
 *   1. le FOND (dégradé vert forêt, halos, plateaux concentriques) est calculé ici en nombres flottants ;
 *   2. le PREMIER PLAN (logo, textes, cadre, écran) est rendu par Chromium sur fond transparent ;
 *   puis les deux sont fusionnés, tramés (bruit triangulaire d'un niveau) et arrondis sur 8 bits.
 *
 * Le script S'ARRÊTE, sans rien écrire, si : la police Geist ne s'est pas chargée ; un caractère manque dans
 * Geist ; un texte contient un mot interdit ; le logo, la signature ou le titre sortent de leur zone sûre ou
 * s'approchent de son bord (56 px en en-tête, 60 px en recherche) ; le cadre dépasse x 896 – 2944 ; la rangée
 * des quatre chiffres clés sort de la zone sûre ; le titre est à moins de 100 px du cadre ; le titre serait
 * trop petit une fois l'image réduite à 384 px ; l'écran n'est pas la copie exacte de la capture réduite ;
 * un dégradé s'écarte du calcul ; le PNG n'a pas le format attendu.
 *
 * Dépendance : playwright (Chromium). Tout le reste vient du dépôt : police Geist (assets/app-store/),
 * logo blanc (assets/brand/svg/), capture brute et aperçus (mobile/store/app-store/).
 */
'use strict';
const fs = require('fs');
const os = require('os');
const path = require('path');
const zlib = require('zlib');
const crypto = require('crypto');
const { pathToFileURL } = require('url');

const ICI = __dirname;
const DEPOT = path.resolve(ICI, '../../../../..');
const APP_STORE = path.resolve(ICI, '../..');
const GEIST = process.env.GEIST_WOFF2 || path.join(DEPOT, 'assets/app-store/geist-variable.woff2');
const LOGO_BLANC = path.join(DEPOT, 'assets/brand/svg/assokit-logo-blanc.svg');
const BRUT = path.join(APP_STORE, 'apercus-v2-sans-legende/01-accueil.png');
const APERCUS = path.join(APP_STORE, 'apercus-v2');

function charge(nom, pistes) {
  for (const p of [nom, ...pistes]) { try { return require(p); } catch (_) { /* suivante */ } }
  throw new Error(`Module introuvable : ${nom} (npm install ${nom}, ou NODE_PATH)`);
}

// ---- Formats (règles relevées chez Apple le 13 décembre 2026) ------------------------------------------------
const FORMATS = {
  entete: { L: 3840, H: 1646, zs: { x: 1097, y: 493, w: 1646, h: 661 }, fichier: 'en-tete-3840x1646.png' },
  recherche: { L: 3840, H: 2560, zs: { x: 836, y: 765, w: 2168, h: 1030 }, fichier: 'recherche-3840x2560.png' },
};

// ---- Identité (aperçus « Signature+ », teinte forêt ; charte assets/brand/README.md) ---------------------------
const ACCENT = '#6EE7B7';
const TEXTES = {
  signature: ['Toute votre gestion.', 'Un seul espace.'],   // promesse de la page d'accueil du site, sans « Zéro complexité. »
  titre: ['Votre association', 'en un coup d’œil'],         // titre de l'aperçu 1 (apostrophe courbe U+2019, œ U+0153)
};
// Rien de ce qui suit ne doit apparaître dans un texte ajouté à l'image.
const INTERDITS = [/\bIA\b/, /intelligence artificielle/i, /gratuit/i, /offert/i, /essai/i, /abonnement/i, /prix/i, /tarif/i, /€/,
  /n°\s*1/i, /meilleur/i, /élu/i, /récompens/i, /app store/i, /apple/i, /iphone/i, /https?:|www\.|\.fr\b|\.com\b/i, /©/, /['"]/, /\.\.\./];

// ---- Recherche : cotes de la composition -----------------------------------------------------------------------
const RECHERCHE = {
  corps: 136,            // titre, Geist 700 ; le plus grand corps qui laisse 100 px entre le titre et le cadre
  margeTitre: 60,        // du bord gauche de la zone sûre au titre
  ecran: 820,            // largeur de l'écran dans le cadre (px)
  margeCadre: 60,        // du cadre au bord droit de la zone sûre
  ecartMin: 100,         // entre le titre et le cadre
  capitale384: 9,        // hauteur minimale d'une capitale du titre (px) quand l'image est réduite à 384 px de large
  // Rangée des quatre chiffres clés dans la capture brute (px de capture, mesurés le 13/12/2026) : du haut de
  // « Budget engagé » au bas de « Projets actifs ». À remesurer après toute recapture de l'écran d'accueil.
  chiffresCles: { haut: 624, bas: 1248 },
  empreinteBrut: 'e812ac91273365874fef9ab7df05207c389e319c429f4158b64aba5ad520e1a5',
};
const MARGE_ENTETE = 56;  // du logo et de la signature au bord de la zone sûre

// ---- FOND : calcul en flottants ----------------------------------------------------------------------------------
const hex = (h) => [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16));
const lisse = (a, b, x) => { const t = Math.min(1, Math.max(0, (x - a) / (b - a))); return t * t * (3 - 2 * t); };

const FONDS = {
  entete: {
    base: [[0, '#0C4532'], [.46, '#093524'], [1, '#05221A']],
    halos: [                                   // [cx, cy, rx, ry, couleur, alpha au centre]
      [1920, 823, 1500, 760, '#10B981', .15],
      [3840, 1778, 1700, 900, '#34D399', .16],
      [0, -132, 1700, 900, '#34D399', .14],
    ],
    plateaux: { cx: 1920, cy: 823, rayons: [960, 1270, 1600, 1950, 2320], fondu: .26 },
  },
  recherche: {
    base: [[0, '#0C4532'], [.44, '#093524'], [1, '#05221A']],
    halos: [
      [1920, 1280, 1700, 1050, '#10B981', .15],
      [1920, -150, 2300, 900, '#34D399', .13],
    ],
    plateaux: { cx: 1920, cy: 1280, rayons: [1300, 1680, 2080, 2500], fondu: .24 },
  },
};
// Plateaux concentriques : l'écho du point de la marque, en relief doux (zone auxiliaire seulement).
// Chaque disque teinte d'émeraude ce qu'il recouvre, avec une arête claire et une ombre de contact : le centre
// est le plus lumineux. Le plus petit rayon dépasse de 40 px au moins le coin le plus éloigné de la zone sûre :
// aucune arête ne traverse la zone sûre.
const PLATEAU = { voile: ['#10B981', .055], arete: .12, areteLargeur: 3, ombre: ['#010D08', .27], ombrePortee: 44 };

function fond(nom) {
  const { L, H, zs } = FORMATS[nom], F = FONDS[nom];
  const P = F.plateaux, rayons = [...P.rayons].sort((a, b) => b - a);
  const coin = Math.max(...[[zs.x, zs.y], [zs.x + zs.w, zs.y], [zs.x, zs.y + zs.h], [zs.x + zs.w, zs.y + zs.h]].map(([x, y]) => Math.hypot(x - P.cx, y - P.cy)));
  if (Math.min(...rayons) < coin + 40) throw new Error(`${nom} : un plateau passerait dans la zone sûre (rayon ${Math.min(...rayons)}, coin à ${coin.toFixed(1)} px)`);
  const base = F.base.map(([t, c]) => [t, hex(c)]);
  const halos = F.halos.map(([cx, cy, rx, ry, c, a]) => ({ cx, cy, rx, ry, c: hex(c), a }));
  const voile = hex(PLATEAU.voile[0]), ombre = hex(PLATEAU.ombre[0]);
  const a0 = hex('#D1FAE5'), a1 = hex('#FFFFFF'), a2 = hex('#6EE7B7');
  const out = new Float32Array(L * H * 3);
  for (let y = 0; y < H; y++) {
    const ty = (y + .5) / H;
    // dégradé vertical
    let k = 0; while (k < base.length - 2 && ty > base[k + 1][0]) k++;
    const u = Math.min(1, Math.max(0, (ty - base[k][0]) / (base[k + 1][0] - base[k][0])));
    const b0 = base[k][1], b1 = base[k + 1][1];
    const br = b0[0] + (b1[0] - b0[0]) * u, bg = b0[1] + (b1[1] - b0[1]) * u, bb = b0[2] + (b1[2] - b0[2]) * u;
    // les plateaux s'estompent vers le haut et le bas : bandes calmes sous la barre d'état et en bas d'image
    const m = .22 + .78 * lisse(0, P.fondu, ty) * lisse(0, P.fondu, 1 - ty);
    // couleur de l'arête : menthe claire en haut, blanche au centre, émeraude en bas
    const ta = Math.min(1, Math.max(0, (y - (P.cy - 900)) / 1800));
    const ar = ta < .5 ? a0.map((v, i) => v + (a1[i] - v) * ta * 2) : a1.map((v, i) => v + (a2[i] - v) * (ta - .5) * 2);
    for (let x = 0; x < L; x++) {
      let r = br, g = bg, b = bb;
      for (const h of halos) {
        const dx = (x + .5 - h.cx) / h.rx, dy = (y + .5 - h.cy) / h.ry, t2 = dx * dx + dy * dy;
        if (t2 < 1) { const q = 1 - t2, a = h.a * q * q; r += (h.c[0] - r) * a; g += (h.c[1] - g) * a; b += (h.c[2] - b) * a; }
      }
      const d = Math.hypot(x + .5 - P.cx, y + .5 - P.cy);
      for (const R of rayons) {
        const e = d - R;                                        // > 0 : hors du disque
        if (e > 0) {                                            // ombre de contact, juste à l'extérieur
          const a = PLATEAU.ombre[1] * m * Math.exp(-e / PLATEAU.ombrePortee) * Math.min(1, e + .5);
          if (a > .0005) { r += (ombre[0] - r) * a; g += (ombre[1] - g) * a; b += (ombre[2] - b) * a; }
        }
        const dedans = Math.min(1, Math.max(0, .5 - e));
        if (dedans > 0) {
          const a = PLATEAU.voile[1] * m * dedans; r += (voile[0] - r) * a; g += (voile[1] - g) * a; b += (voile[2] - b) * a;
          const f = Math.min(1, Math.max(0, PLATEAU.areteLargeur / 2 + .5 - Math.abs(e + PLATEAU.areteLargeur / 2)));
          if (f > 0) { const a2_ = PLATEAU.arete * m * f; r += (ar[0] - r) * a2_; g += (ar[1] - g) * a2_; b += (ar[2] - b) * a2_; }
        }
      }
      const o = (y * L + x) * 3; out[o] = r; out[o + 1] = g; out[o + 2] = b;
    }
  }
  return out;
}

// ---- PNG -----------------------------------------------------------------------------------------------------------
const CRC = (() => { const t = new Int32Array(256); for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; t[n] = c; } return t; })();
function crc32(buf) { let c = -1; for (let i = 0; i < buf.length; i++) c = CRC[(c ^ buf[i]) & 255] ^ (c >>> 8); return (c ^ -1) >>> 0; }
function bloc(type, data) {
  const lg = Buffer.alloc(4); lg.writeUInt32BE(data.length);
  const corps = Buffer.concat([Buffer.from(type, 'ascii'), data]);
  const crc = Buffer.alloc(4); crc.writeUInt32BE(crc32(corps));
  return Buffer.concat([lg, corps, crc]);
}
function blocsPng(png) {
  if (png.readUInt32BE(0) !== 0x89504E47 || png.readUInt32BE(4) !== 0x0D0A1A0A) throw new Error('Ce fichier n\'est pas un PNG');
  const blocs = []; let o = 8;
  while (o < png.length) {
    const lg = png.readUInt32BE(o), type = png.toString('ascii', o + 4, o + 8), data = png.subarray(o + 8, o + 8 + lg);
    if (crc32(png.subarray(o + 4, o + 8 + lg)) !== png.readUInt32BE(o + 8 + lg)) throw new Error(`PNG abîmé (bloc ${type})`);
    blocs.push({ type, data }); o += 12 + lg;
  }
  return blocs;
}
function lirePng(png) {
  const blocs = blocsPng(png), ihdr = blocs.find((b) => b.type === 'IHDR').data;
  const w = ihdr.readUInt32BE(0), h = ihdr.readUInt32BE(4), prof = ihdr[8], coul = ihdr[9];
  if (prof !== 8 || (coul !== 6 && coul !== 2) || ihdr[12] !== 0) throw new Error(`PNG inattendu (profondeur ${prof}, type ${coul}, entrelacement ${ihdr[12]})`);
  const n = coul === 6 ? 4 : 3, pas = w * n;
  const brut = zlib.inflateSync(Buffer.concat(blocs.filter((b) => b.type === 'IDAT').map((b) => b.data)));
  if (brut.length !== h * (pas + 1)) throw new Error('PNG inattendu (taille des données)');
  const pix = Buffer.alloc(h * pas);
  for (let y = 0; y < h; y++) {
    const f = brut[y * (pas + 1)], s = y * (pas + 1) + 1, d = y * pas;
    for (let i = 0; i < pas; i++) {
      const a = i >= n ? pix[d + i - n] : 0, b = y ? pix[d + i - pas] : 0, c = y && i >= n ? pix[d + i - pas - n] : 0;
      let v = brut[s + i];
      if (f === 1) v += a; else if (f === 2) v += b; else if (f === 3) v += (a + b) >> 1;
      else if (f === 4) { const p = a + b - c, pa = Math.abs(p - a), pb = Math.abs(p - b), pc = Math.abs(p - c); v += pa <= pb && pa <= pc ? a : pb <= pc ? b : c; }
      pix[d + i] = v;
    }
  }
  return { w, h, n, pix, types: blocs.map((b) => b.type), prof, coul };
}
// RVB 8 bits, type de couleur 2 (aucune couche alpha possible), bloc sRGB, filtrage adaptatif.
function ecrirePngRvb(rvb, w, h) {
  const ps = w * 3;
  if (rvb.length !== ps * h) throw new Error('Tampon RVB de mauvaise taille');
  const sortie = Buffer.alloc(h * (ps + 1)), essais = [0, 1, 2, 3, 4].map(() => Buffer.alloc(ps));
  for (let y = 0; y < h; y++) {
    const d = y * ps; const sommes = [0, 0, 0, 0, 0];
    for (let i = 0; i < ps; i++) {
      const x = rvb[d + i], a = i >= 3 ? rvb[d + i - 3] : 0, b = y ? rvb[d + i - ps] : 0, c = y && i >= 3 ? rvb[d + i - ps - 3] : 0;
      const p = a + b - c, pa = Math.abs(p - a), pb = Math.abs(p - b), pc = Math.abs(p - c);
      const v = [x, x - a, x - b, x - ((a + b) >> 1), x - (pa <= pb && pa <= pc ? a : pb <= pc ? b : c)];
      for (let f = 0; f < 5; f++) { const q = v[f] & 255; essais[f][i] = q; sommes[f] += q < 128 ? q : 256 - q; }
    }
    let f = 0; for (let k = 1; k < 5; k++) if (sommes[k] < sommes[f]) f = k;
    sortie[y * (ps + 1)] = f; essais[f].copy(sortie, y * (ps + 1) + 1);
  }
  const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
  return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), bloc('IHDR', ihdr), bloc('sRGB', Buffer.from([0])),
    bloc('IDAT', zlib.deflateSync(sortie, { level: 9 })), bloc('IEND', Buffer.alloc(0))]);
}
// Relit un fichier écrit et vérifie le format demandé par Apple : taille exacte, RVB 8 bits, ni alpha ni transparence.
function verifierPng(fichier, L, H) {
  const { w, h, n, prof, coul, types } = lirePng(fs.readFileSync(fichier));
  const nom = path.basename(fichier);
  if (w !== L || h !== H) throw new Error(`${nom} : ${w} × ${h} px au lieu de ${L} × ${H}`);
  if (prof !== 8 || coul !== 2 || n !== 3) throw new Error(`${nom} : attendu RVB 8 bits (type 2), lu type ${coul} en ${prof} bits`);
  if (types.includes('tRNS')) throw new Error(`${nom} : bloc de transparence tRNS présent`);
  if (!types.includes('sRGB')) throw new Error(`${nom} : bloc sRGB absent`);
  return `${w} × ${h} px, RVB 8 bits (type de couleur 2), blocs ${types.join(' ')}, ni alpha ni tRNS`;
}

// ---- Rééchantillonnage Lanczos (3 lobes, séparable) -----------------------------------------------------------------
// Même calcul que « convert -filter Lanczos -resize » d'ImageMagick 6 (sur les valeurs sRVB, largeur d'abord, résultat
// intermédiaire borné à 0 – 255) : comparé à lui sur l'écran d'accueil, l'écart ne dépasse pas un niveau sur 255.
function lanczos3(x) { if (x === 0) return 1; if (x <= -3 || x >= 3) return 0; const p = Math.PI * x; return 3 * Math.sin(p) * Math.sin(p / 3) / (p * p); }
function noyaux(src, dst) {
  const ech = src / dst, f = Math.max(ech, 1), support = 3 * f, out = [];
  for (let i = 0; i < dst; i++) {
    const c = (i + .5) * ech;
    const a = Math.max(0, Math.floor(c - support + .5)), b = Math.min(src, Math.floor(c + support + .5));
    const w = new Float64Array(b - a); let s = 0;
    for (let k = a; k < b; k++) { w[k - a] = lanczos3((k + .5 - c) / f); s += w[k - a]; }
    for (let k = 0; k < w.length; k++) w[k] /= s;
    out.push({ a, w });
  }
  return out;
}
function reechantillonne({ w, h, n, pix }, W, H) {
  const kx = noyaux(w, W), ky = noyaux(h, H);
  const tmp = new Float32Array(W * h * 3);
  for (let y = 0; y < h; y++) for (let X = 0; X < W; X++) {
    const { a, w: p } = kx[X]; let r = 0, g = 0, b = 0;
    for (let k = 0; k < p.length; k++) { const o = (y * w + a + k) * n, q = p[k]; r += pix[o] * q; g += pix[o + 1] * q; b += pix[o + 2] * q; }
    const o = (y * W + X) * 3; tmp[o] = r <= 0 ? 0 : r >= 255 ? 255 : r; tmp[o + 1] = g <= 0 ? 0 : g >= 255 ? 255 : g; tmp[o + 2] = b <= 0 ? 0 : b >= 255 ? 255 : b;
  }
  const out = Buffer.alloc(W * H * 3);
  const borne = (v) => v <= 0 ? 0 : v >= 255 ? 255 : Math.round(v);
  for (let Y = 0; Y < H; Y++) {
    const { a, w: p } = ky[Y];
    for (let X = 0; X < W; X++) {
      let r = 0, g = 0, b = 0;
      for (let k = 0; k < p.length; k++) { const o = ((a + k) * W + X) * 3, q = p[k]; r += tmp[o] * q; g += tmp[o + 1] * q; b += tmp[o + 2] * q; }
      const o = (Y * W + X) * 3; out[o] = borne(r); out[o + 1] = borne(g); out[o + 2] = borne(b);
    }
  }
  return out;
}
function recadre(rvb, L, { x, y, w, h }) {
  const out = Buffer.alloc(w * h * 3);
  for (let j = 0; j < h; j++) rvb.copy(out, j * w * 3, ((y + j) * L + x) * 3, ((y + j) * L + x + w) * 3);
  return out;
}

// ---- PREMIER PLAN : pages rendues par Chromium sur fond transparent --------------------------------------------------
const px = (n) => `${Math.round(n * 100) / 100}px`;

// Mot-symbole officiel (tracés vectorisés depuis Geist) : « Asso » et « kit » du logo blanc, repère 387,51 × 100.
function motSymbole() {
  const svg = fs.readFileSync(LOGO_BLANC, 'utf8');
  const d = [...svg.matchAll(/<path[^>]*\sd="([^"]+)"/g)].map((m) => m[1]);
  if (d.length !== 3) throw new Error('Mot-symbole inattendu dans ' + LOGO_BLANC);
  return d.slice(1).join(' ');
}

// Le symbole en relief : géométrie de la charte (rayon 22 %, point de rayon 14,94 % centré en 68,31 %),
// dégradé d'apparat de la charte, arête de lumière, reflet et halo.
function tuile(S) {
  return `<div class="tuile" style="width:${px(S)};height:${px(S)};border-radius:${px(S * .22)};
    box-shadow:
      inset 0 ${px(S * .010)} 0 rgba(255,255,255,.34),
      inset 0 0 0 ${px(S * .006)} rgba(255,255,255,.10),
      inset 0 ${px(-S * .035)} ${px(S * .07)} rgba(1,46,32,.42),
      0 ${px(S * .012)} ${px(S * .03)} rgba(1,16,10,.50),
      0 ${px(S * .13)} ${px(S * .26)} ${px(-S * .05)} rgba(1,16,10,.66),
      0 0 ${px(S * 1.1)} rgba(16,185,129,.30)">
    <i class="reflet" style="border-radius:${px(S * .22)}"></i>
    <i class="point" style="left:${px(S * (.6831 - .1494))};top:${px(S * (.6831 - .1494))};width:${px(S * .2988)};height:${px(S * .2988)};
      box-shadow:0 ${px(S * .014)} ${px(S * .035)} rgba(1,50,35,.50), 0 0 ${px(S * .16)} rgba(255,255,255,.38)"></i>
  </div>`;
}

// Socle commun. Une fois la page prête, elle publie : les rectangles des éléments clés (data-cle), le chargement de
// Geist, les caractères absents de Geist et la hauteur d'une capitale dans la police du titre.
function socle({ L, H, css, corps, polices, textes }) {
  return `<!doctype html><html lang="fr"><head><meta charset="utf-8"><style>
@font-face{font-family:'Geist';src:url('${pathToFileURL(GEIST).href}') format('woff2');font-weight:100 900;font-style:normal}
*{margin:0;padding:0;box-sizing:border-box}
html,body{width:${L}px;height:${H}px;overflow:hidden;background:transparent}
body{position:relative;font-family:'Geist',sans-serif;-webkit-font-smoothing:antialiased;text-rendering:geometricPrecision;color:#fff}
i{display:block;position:absolute;font-style:normal}
.tuile{position:relative;flex:none;background:linear-gradient(140deg,#12CE93 0%,#059669 58%,#025C43 100%)}
.reflet{inset:0;background:radial-gradient(115% 85% at 16% 0%, rgba(255,255,255,.30) 0%, rgba(255,255,255,.07) 38%, rgba(255,255,255,0) 60%)}
.point{border-radius:50%;background:radial-gradient(circle at 40% 34%, #FFFFFF 0%, #FFFFFF 58%, #E4FBF1 100%)}
${css}
</style></head><body>
${corps}
<script>
(async () => {
  const polices = ${JSON.stringify(polices)};
  for (const p of polices) { try { await document.fonts.load(p); } catch (_) { /* signalé plus bas : geist = non */ } }
  await document.fonts.ready;
  await Promise.all([...document.images].map((im) => im.decode()));
  const cles = {};
  for (const e of document.querySelectorAll('[data-cle]')) {
    let r;
    if (e.dataset.cle.startsWith('texte')) { const g = document.createRange(); g.selectNodeContents(e); r = g.getBoundingClientRect(); }
    else r = e.getBoundingClientRect();
    cles[e.dataset.cle] = [r.left, r.top, r.right, r.bottom].map((v) => Math.round(v * 100) / 100);
  }
  // Un caractère absent de Geist serait dessiné par une police de secours : sa largeur change alors avec la police de secours.
  const c = document.createElement('canvas').getContext('2d'), absents = [];
  for (const ch of new Set(${JSON.stringify(textes.join(''))})) {
    c.font = polices[0].replace('Geist', 'Geist, monospace'); const a = c.measureText(ch).width;
    c.font = polices[0].replace('Geist', 'Geist, serif'); const b = c.measureText(ch).width;
    if (Math.abs(a - b) > .01) absents.push(ch);
  }
  c.font = polices[0];
  document.body.dataset.capitale = c.measureText('V').actualBoundingBoxAscent;
  document.body.dataset.absents = absents.join('');
  document.body.dataset.cles = JSON.stringify(cles);
  const faces = [...document.fonts].filter((f) => f.family.replace(/['"]/g, '') === 'Geist');
  document.body.dataset.geist = faces.length && faces.every((f) => f.status === 'loaded') && polices.every((p) => document.fonts.check(p)) ? 'oui' : 'non';
  document.body.dataset.pret = '1';
})();
</script></body></html>`;
}

// EN-TÊTE : le logo et la signature, rien d'autre.
function pageEntete() {
  const { L, H, zs } = FORMATS.entete;
  const S = 352;                       // côté du symbole ; le mot-symbole suit les proportions du logo officiel
  const U = S / 100;
  const corps = 90;                    // signature, Geist 500
  const css = `
.bloc{position:absolute;left:${zs.x}px;top:${zs.y}px;width:${zs.w}px;height:${zs.h}px;display:flex;flex-direction:column;align-items:center;justify-content:center}
.logo{position:relative;width:${px(387.51 * U)};height:${px(S)}}
.logo .tuile{position:absolute;left:0;top:0}
.logo svg{position:absolute;left:0;top:0}
.signature{margin-top:${px(S * .225)};font-weight:500;font-size:${corps}px;line-height:1.1;letter-spacing:-.014em;white-space:nowrap;color:rgba(255,255,255,.94)}
.signature b{font-weight:500;color:${ACCENT}}`;
  return socle({
    L, H, css, polices: [`500 ${corps}px Geist`], textes: TEXTES.signature,
    corps: `
<div class="bloc">
  <div class="logo" data-cle="logo">
    ${tuile(S)}
    <svg width="${px(387.51 * U)}" height="${px(S)}" viewBox="0 0 387.51 100"><path fill="#fff" d="${motSymbole()}"/></svg>
  </div>
  <div class="signature"><span data-cle="texte-signature">${TEXTES.signature[0]} <b>${TEXTES.signature[1]}</b></span></div>
</div>`,
  });
}

// Cadre neutre, vu de face : une tranche claire, un verre noir, l'écran. Ni île, ni boutons, ni lignes d'antenne,
// ni reflet sur l'écran. Géométrie des aperçus : u = 1 point d'écran, écran de 430 × 932 points.
// L'écran est posé sur des pixels entiers : la capture réduite est copiée telle quelle, sans second lissage.
function geometrieCadre() {
  const { H, zs } = FORMATS.recherche, le = RECHERCHE.ecran;
  const u = le / 430, he = Math.round(le * 932 / 430);
  const verre = 7 * u, ti = 5.2 * u, rE = 62 * u, bord = verre + ti;
  const larg = le + 2 * bord, ht = he + 2 * bord;
  const droite = zs.x + zs.w - RECHERCHE.margeCadre;
  const ex = Math.floor(droite - larg + bord), ey = Math.floor(H / 2 - ht / 2 + bord);   // coin haut-gauche de l'écran
  return { u, le, he, verre, ti, rE, bord, larg, ht, ex, ey };
}
function cadre(ecran) {
  const { u, le, he, verre, rE, bord, ex, ey } = geometrieCadre();
  const rT = rE + bord;
  // Ombres portées : calques floutés (gaussienne complète). Un box-shadow est coupé à 2 sigma et laisse une marche.
  const calque = (rentre, dy, sigma, a) => `<i style="left:${px(rentre - bord)};right:${px(rentre - bord)};top:${px(rentre + dy - bord)};bottom:${px(rentre - dy - bord)};border-radius:${px(Math.max(rT - rentre, 0))};background:rgba(1,16,10,${a});filter:blur(${px(sigma)})"></i>`;
  return `
<div class="app" style="left:${ex}px;top:${ey}px;width:${le}px;height:${he}px">
  ${calque(0, 2 * u, 2.5 * u, .55) + calque(10 * u, 26 * u, 24 * u, .62) + calque(24 * u, 70 * u, 55 * u, .70)}
  <div class="tranche" data-cle="cadre" style="inset:${px(-bord)};border-radius:${px(rT)};
       box-shadow:inset 0 0 0 ${px(.55 * u)} rgba(255,255,255,.72), inset 0 0 0 ${px(2.3 * u)} rgba(40,34,24,.20), inset 0 0 ${px(1.2 * u)} ${px(3.6 * u)} rgba(255,255,255,.10)"></div>
  <div class="verre" style="inset:${px(-verre)};border-radius:${px(rE + verre)};
       box-shadow:0 0 0 ${px(.5 * u)} rgba(0,0,0,.55), inset 0 0 0 ${px(.6 * u)} rgba(255,255,255,.10)"></div>
  <div class="dalle" data-cle="ecran" style="border-radius:${px(rE)}"><img src="${ecran}" width="${le}" height="${he}"><i class="filet"></i></div>
</div>`;
}

// RECHERCHE : le titre de l'aperçu 1 à gauche, l'écran d'accueil réel à droite. Rien d'autre.
// Le titre passe au-dessus de l'ombre portée du cadre (z-index) : elle s'étend loin et grisait la fin de la ligne 1.
function pageRecherche(ecran) {
  const { L, H, zs } = FORMATS.recherche;
  const corps = RECHERCHE.corps;
  const css = `
.titre{position:absolute;z-index:2;left:${zs.x + RECHERCHE.margeTitre}px;top:${H / 2}px;transform:translateY(-50%);font-weight:700;font-size:${corps}px;line-height:1.07;letter-spacing:-.038em;white-space:nowrap}
.titre span{display:block}
.titre .l2{color:${ACCENT}}
.app{position:absolute}
.tranche{position:absolute;background:linear-gradient(142deg, #FBF7F0 0%, #CFC9BE 11%, #A29C92 34%, #C4BEB3 57%, #8F8A81 81%, #E4DED3 100%)}
.verre{position:absolute;background:#020303}
.dalle{position:absolute;inset:0;overflow:hidden;background:#fff}
.dalle img{display:block}
.filet{inset:0;border-radius:inherit;box-shadow:inset 0 0 0 1px rgba(0,0,0,.10)}`;
  return socle({
    L, H, css, polices: [`700 ${corps}px Geist`], textes: TEXTES.titre,
    corps: `
<div class="titre"><span class="l1" data-cle="texte-titre-1">${TEXTES.titre[0]}</span><span class="l2" data-cle="texte-titre-2">${TEXTES.titre[1]}</span></div>
${cadre(ecran)}`,
  });
}

// ---- Fusion : premier plan (RVBA 8 bits) sur fond (flottants), tramage triangulaire d'un niveau, arrondi ---------
// tramePartout = true : le tramage couvre aussi le premier plan (en-tête, fichier identique à celui validé).
// tramePartout = false : un pixel opaque du premier plan est copié tel quel (recherche : l'écran reste exact).
// Contrôle des dégradés : par pavés de 32 px sans premier plan, la moyenne de l'image finale doit suivre le fond
// calculé à moins de 0,15 niveau. C'est ce qui garantit l'absence de bandes.
function fusion(fondF, plan, L, H, tramePartout) {
  const { w, h, n, pix } = lirePng(plan);
  if (w !== L || h !== H || n !== 4) throw new Error(`Premier plan inattendu : ${w} × ${h}, ${n} canaux`);
  let s = 0x9E3779B9;                                  // générateur fixe : le rendu est reproductible
  const alea = () => { s = (s + 0x6D2B79F5) | 0; let t = Math.imul(s ^ (s >>> 15), 1 | s); t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t; return ((t ^ (t >>> 14)) >>> 0) / 4294967296; };
  const rvb = Buffer.alloc(L * H * 3);
  for (let i = 0, j = 0, q = 0; i < L * H; i++, j += 4, q += 3) {
    const a = pix[j + 3] / 255, tr = (alea() + alea() - 1) * (tramePartout ? 1 : 1 - a);   // tramage commun aux trois canaux : grain neutre
    for (let c = 0; c < 3; c++) {
      const v = pix[j + c] * a + fondF[q + c] * (1 - a) + tr;
      rvb[q + c] = v <= 0 ? 0 : v >= 255 ? 255 : Math.round(v);
    }
  }
  const P = 32; let ecartMax = 0, paves = 0;
  for (let by = 0; by + P <= H; by += P) for (let bx = 0; bx + P <= L; bx += P) {
    let libre = true; const som = [0, 0, 0];
    for (let y = by; y < by + P && libre; y++) for (let x = bx; x < bx + P; x++) {
      const i = y * L + x; if (pix[i * 4 + 3] !== 0) { libre = false; break; }
      for (let c = 0; c < 3; c++) som[c] += rvb[i * 3 + c] - fondF[i * 3 + c];
    }
    if (libre) { paves++; for (let c = 0; c < 3; c++) ecartMax = Math.max(ecartMax, Math.abs(som[c]) / (P * P)); }
  }
  if (ecartMax > .15) throw new Error(`Dégradé : écart de ${ecartMax.toFixed(3)} niveau entre l'image et le fond calculé (bandes possibles)`);
  return { rvb, plan: pix, degrade: `${paves} pavés de ${P} px sans premier plan, écart moyen maximal ${ecartMax.toFixed(3)} niveau (limite 0,15)` };
}

// Boîte englobante de l'encre du texte dans le premier plan : pixels clairs (blanc ou accent), pas les ombres.
function encre(plan, L, { x0, y0, x1, y1 }) {
  let g = Infinity, h = Infinity, d = -1, b = -1;
  for (let y = y0; y < y1; y++) for (let x = x0; x < x1; x++) {
    const o = (y * L + x) * 4;
    if (plan[o + 3] > 127 && plan[o + 1] > 127) { if (x < g) g = x; if (x > d) d = x; if (y < h) h = y; if (y > b) b = y; }
  }
  if (d < 0) throw new Error('Titre introuvable dans le rendu');
  return [g, h, d + 1, b + 1];
}

// ---- Contrôles ---------------------------------------------------------------------------------------------------
// Chaque contrôle affiche l'image FINALE (jamais recomposée) avec un cadrage et des repères.
function pageControle({ src, L, H, vue, sortieL, repères = '', fondPage = '#111', rayon = 0, marge = 0 }) {
  const k = sortieL / vue.w, sortieH = Math.round(vue.h * k);
  return {
    largeur: sortieL + 2 * marge, hauteur: sortieH + 2 * marge,
    html: `<!doctype html><html><head><meta charset="utf-8"><style>
@font-face{font-family:'Geist';src:url('${pathToFileURL(GEIST).href}') format('woff2');font-weight:100 900}
*{margin:0;padding:0;box-sizing:border-box}body{background:${fondPage};font-family:'Geist',sans-serif;width:${sortieL + 2 * marge}px;height:${sortieH + 2 * marge}px;overflow:hidden;position:relative}
.cadre{position:absolute;left:${marge}px;top:${marge}px;width:${sortieL}px;height:${sortieH}px;overflow:hidden;border-radius:${rayon}px}
.cadre img{position:absolute;left:${-vue.x * k}px;top:${-vue.y * k}px;width:${L * k}px;height:${H * k}px}
.r{position:absolute}
</style></head><body><div class="cadre"><img src="${pathToFileURL(src).href}">${typeof repères === 'function' ? repères(k) : repères}</div></body></html>`,
  };
}
function reperesZone(F, k, vue) {
  const z = F.zs, x = (z.x - vue.x) * k, y = (z.y - vue.y) * k, w = z.w * k, h = z.h * k;
  return `<div class="r" style="left:${x}px;top:${y}px;width:${w}px;height:${h}px;outline:3px solid #FF3B6B;box-shadow:0 0 0 4000px rgba(0,0,0,.38)"></div>
  <div class="r" style="left:${x}px;top:${y - 30}px;font:600 20px Geist;color:#FF3B6B;white-space:nowrap">Zone sûre ${z.w} × ${z.h} à (${z.x}, ${z.y}) · décor assombri autour</div>`;
}
function reperesZoneFine(F, k, vue) {
  const z = F.zs, x = (z.x - vue.x) * k, y = (z.y - vue.y) * k, w = z.w * k, h = z.h * k;
  return `<div class="r" style="left:${x}px;top:${y}px;width:${w}px;height:${h}px;outline:1.5px dashed rgba(255,59,107,.9)"></div>`;
}
// Téléphone en portrait : la barre d'état et les deux boutons ronds (Retour, Partager) que l'App Store pose sur
// l'en-tête. Repères schématiques d'après les illustrations d'Apple : un constat, pas un gabarit officiel.
function reperesPortrait(k, pxParPt) {
  const pt = k * pxParPt;
  const b = (g) => `<div class="r" style="${g}:${16 * pt}px;top:${59 * pt}px;width:${44 * pt}px;height:${44 * pt}px;border-radius:50%;background:rgba(255,255,255,.22);box-shadow:inset 0 0 0 1px rgba(255,255,255,.35)"></div>`;
  return `<div class="r" style="left:50%;top:${11 * pt}px;width:${125 * pt}px;height:${37 * pt}px;margin-left:${-62.5 * pt}px;border-radius:${19 * pt}px;background:#000"></div>
  <div class="r" style="left:${48 * pt}px;top:${18 * pt}px;font:600 ${17 * pt}px Geist;color:#fff">9:41</div>
  <div class="r" style="right:${34 * pt}px;top:${23 * pt}px;width:${68 * pt}px;height:${13 * pt}px;border-radius:${4 * pt}px;background:rgba(255,255,255,.9)"></div>
  ${b('left')}${b('right')}`;
}
// Écran large déplié : une colonne de boutons (heure, Retour, Partager) recouvre le bord droit.
function reperesLarge(k) {
  const d = 44 * k * 4.4, b = (t) => `<div class="r" style="right:${d * .5}px;top:${t}px;width:${d}px;height:${d}px;border-radius:50%;background:rgba(255,255,255,.22);box-shadow:inset 0 0 0 1px rgba(255,255,255,.35)"></div>`;
  return `<div class="r" style="right:${d * .55}px;top:${d * .45}px;font:600 ${d * .42}px Geist;color:#fff">9:41</div>${b(d * 1.3)}${b(d * 2.6)}`;
}
// La paire à côté des trois premiers aperçus : même famille ?
function pageFamille(srcE, srcR) {
  const ap = ['01-accueil.png', '02-boite-mail.png', '03-projet.png'].map((f) => path.join(APERCUS, f)).filter((f) => fs.existsSync(f));
  const h = 620, g = 28;
  const lr = Math.round(h * 3 / 2), la = Math.round(h * 1290 / 2796), le = lr + g + ap.length * (la + g) - g;
  return {
    largeur: le + 2 * g, hauteur: Math.round(le * 1646 / 3840) + h + 3 * g,
    html: `<!doctype html><body style="margin:0;background:#fff;padding:${g}px;font-size:0;white-space:nowrap">
<img src="${pathToFileURL(srcE).href}" style="display:block;width:${le}px;height:${Math.round(le * 1646 / 3840)}px;margin-bottom:${g}px">
<img src="${pathToFileURL(srcR).href}" style="width:${lr}px;height:${h}px;border-radius:26px;margin-right:${g}px;vertical-align:top">` +
      ap.map((f, i) => `<img src="${pathToFileURL(f).href}" style="width:${la}px;height:${h}px;border-radius:22px;vertical-align:top;${i < ap.length - 1 ? `margin-right:${g}px` : ''}">`).join('') + '</body>',
  };
}
// Contraste étiré : image réduite de moitié (moyenne de 4 pixels), chaque canal étiré sur l'étendue du fond.
// Une bande dans un dégradé y apparaîtrait comme une marche nette ; les arêtes des plateaux, elles, sont voulues.
function contrasteEtire(rvb, L, H) {
  const w = L >> 1, h = H >> 1, moy = new Float32Array(w * h * 3);
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) for (let c = 0; c < 3; c++) {
    const o = (2 * y * L + 2 * x) * 3 + c;
    moy[(y * w + x) * 3 + c] = (rvb[o] + rvb[o + 3] + rvb[o + L * 3] + rvb[o + L * 3 + 3]) / 4;
  }
  const out = Buffer.alloc(w * h * 3);
  for (let c = 0; c < 3; c++) {
    const histo = new Uint32Array(256); let total = 0;
    for (let i = 0; i < w * h; i++) { const v = moy[i * 3 + c], vert = moy[i * 3 + 1]; if (vert < 125) { histo[Math.round(v)]++; total++; } }   // le fond seulement
    let lo = 0, hi = 255, cumul = 0;
    for (let v = 0; v < 256; v++) { cumul += histo[v]; if (cumul >= total * .002) { lo = v; break; } }
    cumul = 0; for (let v = 255; v >= 0; v--) { cumul += histo[v]; if (cumul >= total * .002) { hi = v; break; } }
    const gain = 255 / Math.max(1, hi - lo);
    for (let i = 0; i < w * h; i++) { const v = (moy[i * 3 + c] - lo) * gain; out[i * 3 + c] = v <= 0 ? 0 : v >= 255 ? 255 : Math.round(v); }
  }
  return { rvb: out, w, h };
}

function verifierTextes() {
  const [s1, s2] = TEXTES.signature, [t1, t2] = TEXTES.titre;
  if (`${s1} ${s2}` !== 'Toute votre gestion. Un seul espace.') throw new Error('Signature modifiée');
  if (t1 !== 'Votre association' || t2 !== 'en un coup d’œil') throw new Error('Titre modifié (apostrophe courbe U+2019 et œ U+0153 attendus)');
  for (const t of [s1, s2, t1, t2]) for (const r of INTERDITS) if (r.test(t)) throw new Error(`Texte interdit dans « ${t} » (${r})`);
}

async function main() {
  const args = process.argv.slice(2);
  const sansControle = args.includes('--sans-controle');
  const iSortie = args.indexOf('--sortie');
  const SORTIES = iSortie >= 0 && args[iSortie + 1] ? path.resolve(args[iSortie + 1]) : path.resolve(ICI, '..');
  const CONTROLE = path.join(SORTIES, 'controle');
  const { chromium } = charge('playwright', ['/opt/node-tools/node_modules/playwright', 'playwright-core', '/opt/node-tools/node_modules/playwright-core']);
  for (const f of [GEIST, LOGO_BLANC, BRUT]) if (!fs.existsSync(f)) throw new Error('Fichier introuvable : ' + f);
  verifierTextes();
  const journal = [];
  const dire = (t) => { console.log(t); journal.push(t); };

  // L'écran : capture brute de l'accueil, réduite en Lanczos à la taille exacte de l'écran du cadre.
  const G = geometrieCadre();
  const brutPng = fs.readFileSync(BRUT), brut = lirePng(brutPng);
  if (brut.w !== 1290 || brut.h !== 2796) throw new Error(`Capture brute inattendue : ${brut.w} × ${brut.h} px au lieu de 1290 × 2796`);
  if (brut.n === 4) for (let i = 3; i < brut.pix.length; i += 4) if (brut.pix[i] !== 255) throw new Error('La capture brute contient de la transparence');
  const memeCapture = crypto.createHash('sha256').update(brutPng).digest('hex') === RECHERCHE.empreinteBrut;
  const ecranRvb = reechantillonne(brut, G.le, G.he);
  const ecranUrl = 'data:image/png;base64,' + ecrirePngRvb(ecranRvb, G.le, G.he).toString('base64');

  const TRAVAIL = fs.mkdtempSync(path.join(os.tmpdir(), 'assokit-page-produit-'));
  const exe = ['/opt/pw-browsers/chromium-1243/chrome-linux64/chrome'].find((p) => fs.existsSync(p));
  const nav = await chromium.launch(exe ? { executablePath: exe } : {});
  try {
    const ctx = await nav.newContext({ viewport: { width: 3840, height: 2560 }, deviceScaleFactor: 1 });
    const p = await ctx.newPage();
    const pages = { entete: pageEntete(), recherche: pageRecherche(ecranUrl) };
    const rendus = {};
    for (const [nom, html] of Object.entries(pages)) {
      const F = FORMATS[nom], z = F.zs;
      const f = path.join(TRAVAIL, `${nom}.html`);
      fs.writeFileSync(f, html);
      await p.setViewportSize({ width: F.L, height: F.H });
      await p.goto(pathToFileURL(f).href);
      await p.waitForFunction(() => document.body.dataset.pret === '1');
      const d = await p.evaluate(() => ({ ...document.body.dataset }));
      if (d.geist !== 'oui') throw new Error('La police Geist ne s\'est pas chargée');
      if (d.absents) throw new Error(`${nom} : caractères absents de Geist : « ${d.absents} »`);
      const cles = JSON.parse(d.cles);
      const marges = ([g, h, dr, b]) => ({ gauche: g - z.x, haut: h - z.y, droite: z.x + z.w - dr, bas: z.y + z.h - b });
      const dans = (cle, mini) => {
        const m = marges(cles[cle]), plusPetite = Math.min(...Object.values(m));
        if (plusPetite < mini - .01) throw new Error(`${nom} : « ${cle} » est à ${plusPetite.toFixed(1)} px du bord de la zone sûre (${mini} px au moins)`);
        return `${cle} : x ${cles[cle][0]} → ${cles[cle][2]}, y ${cles[cle][1]} → ${cles[cle][3]} ; marges dans la zone sûre : gauche ${m.gauche.toFixed(1)}, haut ${m.haut.toFixed(1)}, droite ${m.droite.toFixed(1)}, bas ${m.bas.toFixed(1)} px`;
      };
      const lignes = [];
      if (nom === 'entete') {
        lignes.push(dans('logo', MARGE_ENTETE), dans('texte-signature', MARGE_ENTETE));
      } else {
        lignes.push(dans('texte-titre-1', RECHERCHE.margeTitre), dans('texte-titre-2', RECHERCHE.margeTitre));
        const c = cles.cadre, e = cles.ecran;
        const gMin = z.x + RECHERCHE.margeTitre, dMax = z.x + z.w - RECHERCHE.margeCadre;
        if (c[0] < gMin - .01 || c[2] > dMax + .01) throw new Error(`recherche : le cadre (x ${c[0]} → ${c[2]}) dépasse x ${gMin} → ${dMax}`);
        if (e[0] !== G.ex || e[1] !== G.ey || e[2] - e[0] !== G.le || e[3] - e[1] !== G.he) throw new Error('recherche : l\'écran n\'est pas posé sur des pixels entiers');
        lignes.push(`cadre : x ${c[0]} → ${c[2]}, y ${c[1]} → ${c[3]} (${(c[2] - c[0]).toFixed(1)} × ${(c[3] - c[1]).toFixed(1)} px) ; écran : x ${e[0]} → ${e[2]}, y ${e[1]} → ${e[3]} (${G.le} × ${G.he} px)`);
        const kc = G.he / brut.h, haut = G.ey + RECHERCHE.chiffresCles.haut * kc, bas = G.ey + RECHERCHE.chiffresCles.bas * kc;
        if (haut < z.y || bas > z.y + z.h) throw new Error(`recherche : la rangée des chiffres clés (y ${haut.toFixed(0)} → ${bas.toFixed(0)}) sort de la zone sûre`);
        lignes.push(`quatre chiffres clés : y ${haut.toFixed(1)} → ${bas.toFixed(1)}, dans la zone sûre (y ${z.y} → ${z.y + z.h})` +
          (memeCapture ? '' : ' — ATTENTION : la capture brute a changé depuis la mesure du 13/12/2026, revérifier ces deux cotes à l\'œil'));
        const ecart = c[0] - Math.max(cles['texte-titre-1'][2], cles['texte-titre-2'][2]);
        if (ecart < RECHERCHE.ecartMin) throw new Error(`recherche : ${ecart.toFixed(1)} px entre le titre et le cadre (${RECHERCHE.ecartMin} px au moins)`);
        const cap384 = Number(d.capitale) * 384 / F.L;
        if (cap384 < RECHERCHE.capitale384) throw new Error(`recherche : capitale de ${cap384.toFixed(1)} px à 384 px de large (${RECHERCHE.capitale384} px au moins)`);
        lignes.push(`écart entre le titre et le cadre : ${ecart.toFixed(1)} px (limite ${RECHERCHE.ecartMin}) ; hauteur de capitale : ${Number(d.capitale).toFixed(1)} px, soit ${cap384.toFixed(1)} px quand l'image fait 384 px de large (limite ${RECHERCHE.capitale384})`);
      }
      const plan = await p.screenshot({ type: 'png', omitBackground: true });
      const r = fusion(fond(nom), plan, F.L, F.H, nom === 'entete');
      if (nom === 'recherche') {
        // Le titre tel qu'il est dessiné (encre), et l'écran comparé pixel à pixel à la capture réduite.
        const c = cles.cadre, en = encre(r.plan, F.L, { x0: z.x, y0: z.y, x1: Math.floor(c[0]) - 20, y1: z.y + z.h });
        const mEncre = Math.min(en[0] - z.x, en[1] - z.y, z.x + z.w - en[2], z.y + z.h - en[3]);
        if (mEncre < RECHERCHE.margeTitre || c[0] - en[2] < RECHERCHE.ecartMin) throw new Error(`recherche : encre du titre x ${en[0]} → ${en[2]}, y ${en[1]} → ${en[3]}, trop près d'un bord ou du cadre`);
        lignes.push(`encre du titre : x ${en[0]} → ${en[2]}, y ${en[1]} → ${en[3]} ; à ${(c[0] - en[2]).toFixed(1)} px du cadre`);
        const R = Math.ceil(G.rE) + 3; let ecarts = 0, compares = 0;
        for (let y = 3; y < G.he - 3; y++) for (let x = 3; x < G.le - 3; x++) {
          if ((x < R || x >= G.le - R) && (y < R || y >= G.he - R)) continue;          // coins arrondis
          const a = ((G.ey + y) * F.L + G.ex + x) * 3, b = (y * G.le + x) * 3; compares++;
          if (r.rvb[a] !== ecranRvb[b] || r.rvb[a + 1] !== ecranRvb[b + 1] || r.rvb[a + 2] !== ecranRvb[b + 2]) ecarts++;
        }
        if (ecarts) throw new Error(`recherche : ${ecarts} pixels de l'écran diffèrent de la capture réduite`);
        lignes.push(`écran : ${compares} pixels comparés à la capture réduite en Lanczos, aucun écart`);
      }
      rendus[nom] = { ...r, lignes };
    }

    // Tout est conforme : écriture, puis relecture des fichiers.
    fs.mkdirSync(SORTIES, { recursive: true });
    for (const nom of Object.keys(pages)) {
      const F = FORMATS[nom], out = path.join(SORTIES, F.fichier);
      fs.writeFileSync(out, ecrirePngRvb(rendus[nom].rvb, F.L, F.H));
      dire(`${F.fichier}  (${(fs.statSync(out).size / 1e6).toFixed(2)} Mo)\n  format : ${verifierPng(out, F.L, F.H)}\n  police Geist chargée, tous les caractères présents\n  ` +
        rendus[nom].lignes.join('\n  ') + `\n  dégradés : ${rendus[nom].degrade}`);
    }
    dire(`textes ajoutés : « ${TEXTES.signature.join(' ')} » (en-tête) ; « ${TEXTES.titre.join(' / ')} » (recherche). Aucun autre.`);

    if (!sansControle) {
      fs.mkdirSync(CONTROLE, { recursive: true });
      const E = FORMATS.entete, R = FORMATS.recherche;
      const srcE = path.join(SORTIES, E.fichier), srcR = path.join(SORTIES, R.fichier);
      const tout = (F) => ({ x: 0, y: 0, w: F.L, h: F.H });
      const iph = { x: Math.round((E.L - 2469) / 2), y: 0, w: 2469, h: E.H };          // bande centrale 3:2 (≈ 64 % de la largeur)
      const iphLarge = { x: (E.L - 3226) / 2, y: 0, w: 3226, h: E.H };                 // variante « 84 % de la largeur » (autre source)
      const large = { x: 0, y: (E.H - 1422) / 2, w: E.L, h: 1422 };                    // écran large déplié, ≈ 2,7:1
      const controles = [
        ['entete-01-zone-sure-tracee.png', { src: srcE, ...E, vue: tout(E), sortieL: 1920, repères: (k) => reperesZone(E, k, tout(E)) }],
        ['entete-03-portrait-bande-3x2.png', { src: srcE, ...E, vue: iph, sortieL: 1179, repères: (k) => reperesPortrait(k, 2469 / 393) + reperesZoneFine(E, k, iph) }],
        ['entete-04-portrait-84-pour-cent.png', { src: srcE, ...E, vue: iphLarge, sortieL: 1179, repères: (k) => reperesPortrait(k, 3226 / 393) + reperesZoneFine(E, k, iphLarge) }],
        ['entete-05-ecran-large-2,7-pour-1.png', { src: srcE, ...E, vue: large, sortieL: 1920, repères: (k) => reperesLarge(k) + reperesZoneFine(E, k, large) }],
        ['recherche-01-zone-sure-tracee.png', { src: srcR, ...R, vue: tout(R), sortieL: 1920, repères: (k) => reperesZone(R, k, tout(R)) }],
        ['recherche-03-carte-fond-blanc.png', { src: srcR, ...R, vue: tout(R), sortieL: 1095, rayon: 54, marge: 42, fondPage: '#FFFFFF' }],
        ['recherche-04-carte-fond-noir.png', { src: srcR, ...R, vue: tout(R), sortieL: 1095, rayon: 54, marge: 42, fondPage: '#000000' }],
      ];
      const rendre = async (nom, c) => {
        const f = path.join(TRAVAIL, 'controle.html');
        fs.writeFileSync(f, c.html);
        await p.setViewportSize({ width: c.largeur, height: c.hauteur });
        await p.goto(pathToFileURL(f).href);
        await p.evaluate(() => Promise.all([...document.images].map((im) => im.decode())));
        await p.evaluate(() => document.fonts.ready);
        fs.writeFileSync(path.join(CONTROLE, nom), await p.screenshot({ type: 'png' }));
      };
      for (const [nom, o] of controles) await rendre(nom, pageControle(o));
      await rendre('famille-avec-apercus.png', pageFamille(srcE, srcR));
      // Recadrages et réductions calculés ici (pixels exacts, réduction Lanczos), sans passer par le navigateur.
      const ecrire = (nom, rvb, w, h) => fs.writeFileSync(path.join(CONTROLE, nom), ecrirePngRvb(rvb, w, h));
      for (const [nom, F] of [['entete', E], ['recherche', R]]) {
        const img = { w: F.L, h: F.H, n: 3, pix: rendus[nom].rvb };
        ecrire(`${nom}-02-zone-sure-seule.png`, recadre(img.pix, F.L, F.zs), F.zs.w, F.zs.h);
        const h1200 = Math.round(1200 * F.H / F.L);
        ecrire(`${nom}-06-entiere-1200.png`, reechantillonne(img, 1200, h1200), 1200, h1200);
        const ce = contrasteEtire(img.pix, F.L, F.H);
        ecrire(`${nom}-07-degrades-contraste-etire.png`, ce.rvb, ce.w, ce.h);
        if (nom === 'recherche') ecrire('recherche-05-vignette-384.png', reechantillonne(img, 384, 256), 384, 256);
      }
      fs.writeFileSync(path.join(CONTROLE, 'mesures.txt'), `Mesures relevées par outil/compose-page-produit.js au dernier rendu (px, origine en haut à gauche).\n\n${journal.join('\n\n')}\n`);
      console.log(`contrôles écrits dans ${CONTROLE}`);
    }
  } finally {
    await nav.close();
    fs.rmSync(TRAVAIL, { recursive: true, force: true });
  }
}

if (require.main === module) main().catch((e) => { console.error(e.stack || e.message); process.exit(1); });
module.exports = { FORMATS, TEXTES, FONDS, RECHERCHE, fond, fusion, reechantillonne, lirePng, ecrirePngRvb, verifierPng, pageEntete, pageRecherche };
