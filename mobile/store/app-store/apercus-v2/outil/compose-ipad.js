#!/usr/bin/env node
/**
 * compose-ipad.js — même gabarit que compose.js, sur une toile iPad 13 pouces (2064 × 2752 px).
 * ------------------------------------------------------------------------------------------------
 * Pose une capture brute de l'app (1290 × 2796, barre d'état 9:41 comprise) dans une coque d'iPhone
 * dessinée en CSS (titane naturel), ajoute le titre sur deux lignes et la phrase, et sort un PNG RVB
 * 8 bits sans couche alpha. Rien n'est redessiné dans l'écran : la « carte agrandie » est un recadrage
 * pur de la capture, posé exactement au-dessus de l'élément d'origine.
 *
 * Toute la série (depuis ce dossier) :
 *   node compose.js --batch serie.json --planche planche-300.png
 *
 * Une image :
 *   node compose.js --raw brut.png --l1 "Votre association" --l2 "en un coup d'œil" \
 *        --sub "Budget, factures en retard, adhérents et projets : l'essentiel dès l'ouverture." \
 *        --tone foret --out 01-accueil.png
 *
 * Paramètres (mêmes clés dans serie.json ; les chemins de serie.json sont relatifs à ce fichier) :
 *   raw        capture brute 1290 × 2796 (obligatoire)
 *   l1, l2     titre : ligne 1 (blanche), ligne 2 (accentuée)
 *   sub        phrase sous le titre (2 lignes au plus)
 *   tone       teinte du fond : foret (défaut) | encre | sapin
 *   zoom       carte agrandie : zone de la capture, en px de la capture : "x,y,largeur,hauteur,rayon"
 *   zoomScale  px d'aperçu par px de capture (défaut : largeur finale de 1146 px)
 *   zoomDy     décalage vertical de la carte, en px d'aperçu (défaut 0)
 *   out        fichier PNG de sortie
 *   --planche  (avec --batch) planche de contrôle : tous les aperçus à 300 px de large
 *
 * Dépendance : playwright (Chromium). La police Geist vient du dépôt (assets/app-store/).
 * La typographie française est corrigée à la volée : apostrophes courbes, espaces insécables
 * avant « : » et après « « », espaces fines avant ; ? !
 * Le corps du titre est FIXE (128 px) : une ligne trop longue arrête le rendu au lieu d'être réduite.
 */
'use strict';
const fs = require('fs');
const os = require('os');
const path = require('path');
const zlib = require('zlib');
const { pathToFileURL } = require('url');

const L = 2064, H = 2752;           // iPad 13 pouces
const RL = 1290, RH = 2796;         // captures brutes iPhone 6,9"
const ICI = __dirname;
const GEIST = process.env.GEIST_WOFF2 || path.resolve(ICI, '../../../../../assets/app-store/geist-variable.woff2');

function charge(nom, pistes) {
  for (const p of [nom, ...pistes]) { try { return require(p); } catch (_) { /* suivante */ } }
  throw new Error(`Module introuvable : ${nom} (npm install ${nom}, ou NODE_PATH)`);
}

// ---- Gabarit (identique sur toute la série) -----------------------------------------------------
const G = {
  marge: 64,            // marges latérales du texte
  texteHaut: 172,       // haut du bloc de texte
  corpsTitre: 128,      // Geist 700, fixe
  ligneMax: 1130,       // largeur maximale d'une ligne de titre
  corpsPhrase: 48,      // Geist 500
  phraseMax: 1090,
  ecran: 900,           // largeur de l'écran dans la coque (u = 900 / 430 px par point)
  bas: 64,              // marge sous la coque
  zoomLargeur: 1146,    // largeur visée de la carte agrandie
};

// ---- Teintes : une par chapitre --------------------------------------------------------------------
// foret : la gestion (aperçus 1, 3, 4, 6, 7, 8) · encre : les agents Assokit (2, 5) · sapin : collectivités (9)
const TEINTES = {
  foret: {
    ombre: '1,16,10',
    fond: `radial-gradient(120% 40% at 50% -8%, rgba(52,211,153,.36) 0%, rgba(52,211,153,0) 66%),
           radial-gradient(86% 40% at 50% 56%, rgba(16,185,129,.30) 0%, rgba(16,185,129,0) 72%),
           linear-gradient(180deg, #0C4532 0%, #093524 44%, #05221A 100%)`,
    accent: '#6EE7B7',
  },
  encre: {
    ombre: '0,8,5',
    fond: `radial-gradient(120% 40% at 50% -8%, rgba(16,185,129,.22) 0%, rgba(16,185,129,0) 66%),
           radial-gradient(86% 40% at 50% 56%, rgba(5,150,105,.42) 0%, rgba(5,150,105,0) 72%),
           linear-gradient(180deg, #0B1F17 0%, #08160F 50%, #060E0A 100%)`,
    accent: '#34D399',
  },
  sapin: {
    ombre: '2,18,20',
    fond: `radial-gradient(125% 46% at 50% -6%, rgba(45,212,191,.30) 0%, rgba(45,212,191,0) 64%),
           radial-gradient(74% 36% at 50% 66%, rgba(20,184,166,.22) 0%, rgba(20,184,166,0) 72%),
           linear-gradient(180deg, #0A3B3A 0%, #083130 42%, #052423 100%)`,
    accent: '#7EE8D2',
  },
};
const TITRE = '#FFFFFF', PHRASE = 'rgba(255,255,255,.82)';

// ---- Typographie française ---------------------------------------------------------------------------
const NBSP = ' ', FINE = ' ';
function typo(s) {
  if (!s) return '';
  return String(s)
    .replace(/'/g, '’')
    .replace(/[   ]?:(?=\s|$)/g, NBSP + ':')
    .replace(/[   ]?([;?!])(?=\s|$)/g, FINE + '$1')
    .replace(/«[   ]?/g, '«' + NBSP)
    .replace(/[   ]?»/g, NBSP + '»');
}
const echap = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const px = (n) => `${Math.round(n * 100) / 100}px`;

// ---- Coque d'iPhone ------------------------------------------------------------------------------------
// Tout est proportionnel à u = 1 pt d'écran (écran de 430 × 932 pt).
function coque({ le, x, y, ombre, raw }) {
  const u = le / 430;
  const he = le * 932 / 430;
  const verre = 7 * u;          // bord noir autour de la dalle
  const ti = 5.2 * u;           // tranche de titane vue de face
  const rE = 62 * u;            // rayon de la dalle
  const larg = le + 2 * (verre + ti), haut = he + 2 * (verre + ti);
  const bout = 3.2 * u;         // saillie des boutons
  const F = { bande: `linear-gradient(142deg, #FBF7F0 0%, #CFC9BE 11%, #A29C92 34%, #C4BEB3 57%, #8F8A81 81%, #E4DED3 100%)`,
    arete: 'rgba(255,255,255,.72)', creux: 'rgba(40,34,24,.20)', bouton: 'linear-gradient(90deg,#8d887f,#d9d3c8 50%,#8d887f)', antenne: 'rgba(52,46,36,.34)' };
  const o = (a) => `rgba(${ombre},${a})`;
  const portee = `0 ${px(2 * u)} ${px(5 * u)} ${o(.55)}, 0 ${px(26 * u)} ${px(48 * u)} ${px(-10 * u)} ${o(.62)}, 0 ${px(70 * u)} ${px(110 * u)} ${px(-24 * u)} ${o(.70)}`;
  const btn = (cote, t, h) =>
    `<i class="btn" style="${cote}:${px(-bout)};top:${px(haut * t)};height:${px(haut * h)};width:${px(bout * 2.4)};border-radius:${px(1.6 * u)};background:${F.bouton}"></i>`;
  return `
<div class="app" style="left:${px(x)};top:${px(y)};width:${px(larg)};height:${px(haut)}">
  ${btn('left', .168, .034)}${btn('left', .238, .064)}${btn('left', .318, .064)}${btn('right', .272, .104)}
  <div class="ti" style="border-radius:${px(rE + verre + ti)};background:${F.bande};
       box-shadow:inset 0 0 0 ${px(.55 * u)} ${F.arete}, inset 0 0 0 ${px(2.3 * u)} ${F.creux}, inset 0 0 ${px(1.2 * u)} ${px(3.6 * u)} rgba(255,255,255,.10), ${portee}">
    <i class="ant" style="top:${px(haut * .094)};height:${px(1.5 * u)};background:${F.antenne}"></i>
    <i class="ant" style="top:${px(haut * .906)};height:${px(1.5 * u)};background:${F.antenne}"></i>
    <div class="verre" style="inset:${px(ti)};border-radius:${px(rE + verre)};
         box-shadow:0 0 0 ${px(.5 * u)} rgba(0,0,0,.55), inset 0 0 0 ${px(.6 * u)} rgba(255,255,255,.10)">
      <div class="dalle" style="inset:${px(verre)};border-radius:${px(rE)}">
        <img src="${raw}" style="width:${px(le)};height:${px(he)}">
        <i class="ile" style="width:${px(125 * u)};height:${px(37 * u)};top:${px(11.5 * u)};border-radius:${px(18.5 * u)}"></i>
        <i class="filet"></i>
      </div>
    </div>
  </div>
</div>`;
}

function page(job) {
  const T = TEINTES[job.tone || 'foret'];
  if (!T) throw new Error(`Teinte inconnue : ${job.tone}`);
  const raw = pathToFileURL(path.resolve(job.raw)).href;

  // Coque : entière, centrée, posée à G.bas px du bord inférieur.
  const u = G.ecran / 430, cadre = 2 * (7 + 5.2) * u;
  const larg = G.ecran + cadre, haut = G.ecran * 932 / 430 + cadre;
  const x = (L - larg) / 2, y = H - haut - G.bas;

  // Carte agrandie : recadrage pur de la capture, centré sur l'élément d'origine qu'il recouvre.
  let zoom = '', mesureZoom = null;
  if (job.zoom) {
    const [zx, zy, zw, zh, zr = 0] = String(job.zoom).split(',').map(Number);
    const k = Number(job.zoomScale) || G.zoomLargeur / zw;
    const e = G.ecran / RL;                       // échelle de la capture dans la coque
    const ey = y + cadre / 2;
    const cw = zw * k, ch = zh * k;
    const cx = (L - cw) / 2;
    const cy = ey + (zy + zh / 2) * e - ch / 2 + (Number(job.zoomDy) || 0);
    const oy = ey + zy * e, ob = ey + (zy + zh) * e;   // élément d'origine dans la coque
    if (cy > oy || cy + ch < ob) throw new Error('La carte agrandie ne recouvre pas l\'élément d\'origine : revoir zoomDy');
    mesureZoom = { largeur: Math.round(cw), haut: Math.round(cy), bas: Math.round(cy + ch), depasse: Math.round((cw - larg) / 2) };
    zoom = `<div class="zoom" style="left:${px(cx)};top:${px(cy)};width:${px(cw)};height:${px(ch)};border-radius:${px(zr * k)};
      background:#fff url('${raw}') ${px(-zx * k)} ${px(-zy * k)} / ${px(RL * k)} auto no-repeat"></div>`;
  }
  const html = `<!doctype html><html lang="fr"><head><meta charset="utf-8"><style>
@font-face{font-family:'Geist';src:url('${pathToFileURL(GEIST).href}') format('woff2');font-weight:100 900;font-style:normal}
*{margin:0;padding:0;box-sizing:border-box}
html,body{width:${L}px;height:${H}px;overflow:hidden}
body{position:relative;background:${T.fond};font-family:'Geist',sans-serif;-webkit-font-smoothing:antialiased;text-rendering:geometricPrecision}
i{display:block;position:absolute;font-style:normal}
.grain{position:absolute;inset:0;mix-blend-mode:soft-light;opacity:.5}
.texte{position:absolute;left:${G.marge}px;right:${G.marge}px;top:${G.texteHaut}px;text-align:center}
.titre{font-weight:700;font-size:${G.corpsTitre}px;line-height:1.07;letter-spacing:-.038em;color:${TITRE};white-space:nowrap;font-feature-settings:'liga'}
.titre span{display:block}
.titre .l2{color:${T.accent}}
.phrase{margin:36px auto 0;max-width:${G.phraseMax}px;font-weight:500;font-size:${G.corpsPhrase}px;line-height:1.37;letter-spacing:-.006em;color:${PHRASE};text-wrap:balance}
.app{position:absolute}
.ti{position:absolute;inset:0;overflow:visible}
.ant{left:0;right:0}
.verre{position:absolute;background:#020303}
.dalle{position:absolute;overflow:hidden;background:#fff}
.dalle img{display:block}
.ile{left:50%;transform:translateX(-50%);background:#000}
.filet{inset:0;border-radius:inherit;box-shadow:inset 0 0 0 1px rgba(0,0,0,.10)}
.zoom{position:absolute;z-index:5;box-shadow:0 0 0 1px rgba(11,26,19,.08), 0 6px 14px rgba(3,14,9,.16), 0 28px 56px -14px rgba(3,14,9,.42)}
</style></head><body>
<svg class="grain" width="${L}" height="${H}"><filter id="g"><feTurbulence type="fractalNoise" baseFrequency=".9" numOctaves="2" seed="7"/><feColorMatrix values="0 0 0 0 .5  0 0 0 0 .5  0 0 0 0 .5  0 0 0 .22 0"/></filter><rect width="100%" height="100%" filter="url(#g)"/></svg>
<div class="texte">
  <div class="titre"><span class="l1">${echap(typo(job.l1))}</span><span class="l2">${echap(typo(job.l2))}</span></div>
  <div class="phrase">${echap(typo(job.sub))}</div>
</div>
${coque({ le: G.ecran, x, y, ombre: T.ombre, raw })}
${zoom}
<script>
  (async () => {
    await document.fonts.load("700 ${G.corpsTitre}px Geist"); await document.fonts.load("500 ${G.corpsPhrase}px Geist"); await document.fonts.ready;
    const largeur = (s) => { const r = document.createRange(); r.selectNodeContents(s); return Math.round(r.getBoundingClientRect().width); };
    const t = document.querySelector('.titre'), p = document.querySelector('.phrase').getBoundingClientRect();
    const d = document.body.dataset;
    d.lignesTitre = [...t.children].map(largeur).join(',');
    d.lignes = Math.round(p.height / (${G.corpsPhrase} * 1.37));
    d.basTexte = Math.round(p.bottom);
    d.hautCoque = Math.round(document.querySelector('.app').getBoundingClientRect().top);
    d.geist = document.fonts.check("700 ${G.corpsTitre}px Geist") ? 'oui' : 'non';
    d.pret = '1';
  })();
</script>
</body></html>`;
  return { html, mesureZoom };
}

// ---- PNG : RVBA de Chromium → RVB 8 bits sans alpha (zlib seul, sans dépendance) -------------------
const CRC = (() => { const t = new Int32Array(256); for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; t[n] = c; } return t; })();
function crc32(buf) { let c = -1; for (let i = 0; i < buf.length; i++) c = CRC[(c ^ buf[i]) & 255] ^ (c >>> 8); return (c ^ -1) >>> 0; }
function bloc(type, data) {
  const lg = Buffer.alloc(4); lg.writeUInt32BE(data.length);
  const corps = Buffer.concat([Buffer.from(type, 'ascii'), data]);
  const crc = Buffer.alloc(4); crc.writeUInt32BE(crc32(corps));
  return Buffer.concat([lg, corps, crc]);
}
function sansAlpha(png) {
  let o = 8, ihdr = null; const idat = [];
  while (o < png.length) {
    const lg = png.readUInt32BE(o), type = png.toString('ascii', o + 4, o + 8), data = png.subarray(o + 8, o + 8 + lg);
    if (type === 'IHDR') ihdr = data; else if (type === 'IDAT') idat.push(data);
    o += 12 + lg;
  }
  const w = ihdr.readUInt32BE(0), h = ihdr.readUInt32BE(4), prof = ihdr[8], coul = ihdr[9];
  if (w !== L || h !== H) throw new Error(`Taille inattendue : ${w} × ${h}`);
  if (prof !== 8 || (coul !== 6 && coul !== 2) || ihdr[12] !== 0) throw new Error(`PNG inattendu (profondeur ${prof}, type ${coul})`);
  const n = coul === 6 ? 4 : 3, pas = w * n;
  const brut = zlib.inflateSync(Buffer.concat(idat));
  // Défiltrage des lignes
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
  // RVB, alpha contrôlé, refiltrage adaptatif (plus petite somme des écarts)
  const ps = w * 3, rvb = Buffer.alloc(h * ps);
  for (let i = 0, j = 0; i < pix.length; i += n) {
    if (n === 4 && pix[i + 3] !== 255) throw new Error('Pixel non opaque dans le rendu');
    rvb[j++] = pix[i]; rvb[j++] = pix[i + 1]; rvb[j++] = pix[i + 2];
  }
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
  const tete = Buffer.from(ihdr); tete[9] = 2;
  return Buffer.concat([png.subarray(0, 8), bloc('IHDR', tete), bloc('IDAT', zlib.deflateSync(sortie, { level: 9 })), bloc('IEND', Buffer.alloc(0))]);
}

async function rendre(jobs, planche) {
  const { chromium } = charge('playwright', ['/opt/node-tools/node_modules/playwright']);
  if (!fs.existsSync(GEIST)) throw new Error(`Police Geist introuvable : ${GEIST}`);
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'apercus-'));
  const nav = await chromium.launch();
  const ctx = await nav.newContext({ viewport: { width: L, height: H }, deviceScaleFactor: 1 });
  const p = await ctx.newPage();
  const sorties = [];
  for (const [n, job] of jobs.entries()) {
    if (!job.raw || !fs.existsSync(job.raw)) throw new Error(`Capture introuvable : ${job.raw}`);
    const { html, mesureZoom } = page(job);
    const f = path.join(tmp, `page-${n}.html`);
    fs.writeFileSync(f, html);
    await p.goto(pathToFileURL(f).href);
    await p.waitForFunction(() => document.body.dataset.pret === '1');
    await p.evaluate(() => Promise.all([...document.images].map((im) => im.decode())));
    const d = await p.evaluate(() => ({ ...document.body.dataset }));
    const lignes = d.lignesTitre.split(',').map(Number);
    if (d.geist !== 'oui') throw new Error('La police Geist ne s\'est pas chargée');
    if (Math.max(...lignes) > G.ligneMax) throw new Error(`Titre trop long (${lignes.join(' et ')} px, ${G.ligneMax} px au plus) : « ${job.l1} / ${job.l2} »`);
    if (Number(d.lignes) > 2) throw new Error(`Phrase sur plus de 2 lignes : « ${job.sub} »`);
    const out = path.resolve(job.out);
    fs.mkdirSync(path.dirname(out), { recursive: true });
    fs.writeFileSync(out, sansAlpha(await p.screenshot({ type: 'png' })));
    fs.unlinkSync(f);
    sorties.push(out);
    console.log(`${path.basename(out)}  teinte ${job.tone || 'foret'}  titre ${lignes.join(' / ')} px  phrase ${d.lignes} ligne(s), bas du texte y=${d.basTexte}  coque y=${d.hautCoque}` +
      (mesureZoom ? `  carte ${mesureZoom.largeur} px (y ${mesureZoom.haut}–${mesureZoom.bas}, dépasse la coque de ${mesureZoom.depasse} px)` : ''));
  }
  if (planche) {
    // Planche de contrôle : chaque aperçu à 300 px de large, comme une vignette de l'App Store.
    const lp = 300, hp = Math.round(lp * H / L), g = 24;
    await p.setViewportSize({ width: g + sorties.length * (lp + g), height: hp + 2 * g });
    const f = path.join(tmp, 'planche.html');
    fs.writeFileSync(f, `<!doctype html><body style="margin:0;background:#fff;padding:${g}px 0 0 ${g}px;white-space:nowrap;font-size:0">` +
      sorties.map((s) => `<img src="${pathToFileURL(s).href}" style="width:${lp}px;height:${hp}px;margin-right:${g}px">`).join('') + '</body>');
    await p.goto(pathToFileURL(f).href);
    await p.evaluate(() => Promise.all([...document.images].map((im) => im.decode())));
    fs.writeFileSync(path.resolve(planche), await p.screenshot({ type: 'png' }));
    fs.unlinkSync(f);
    console.log(`planche : ${path.resolve(planche)}`);
  }
  fs.rmdirSync(tmp);
  await nav.close();
}

function arguments_() {
  const a = process.argv.slice(2), o = {};
  for (let i = 0; i < a.length; i++) if (a[i].startsWith('--')) o[a[i].slice(2)] = a[i + 1] && !a[i + 1].startsWith('--') ? a[++i] : true;
  return o;
}

if (require.main === module) {
  const o = arguments_();
  let jobs = [o], planche = null;
  if (o.batch) {
    const base = path.dirname(path.resolve(o.batch));
    jobs = JSON.parse(fs.readFileSync(o.batch, 'utf8')).map((j) => ({ ...j, raw: path.resolve(base, j.raw), out: path.resolve(base, j.out) }));
    planche = typeof o.planche === 'string' ? o.planche : null;
  }
  rendre(jobs, planche).catch((e) => { console.error(e.message); process.exit(1); });
}
module.exports = { rendre, page, typo, sansAlpha, TEINTES, G };
