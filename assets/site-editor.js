/* site-editor.js — Confort de l'éditeur du site (mon-asso-site.php). Tout fonctionne aussi sans ce script :
   pastilles de palette, contraste en direct, compteurs, vignettes d'images, confirmations,
   alerte « modifications non enregistrées », lignes vides non envoyées. Aucune dépendance. */
(function () {
  'use strict';
  var form = document.querySelector('form[data-editor]');
  if (!form) return;
  var dirty = false;

  /* ── Couleurs : contraste WCAG (mêmes règles que le serveur) ── */
  function rgb(hex) {
    var m = /^#?([0-9a-f]{6})$/i.exec(hex || '');
    if (!m) return [0, 0, 0];
    var n = parseInt(m[1], 16);
    return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
  }
  function lum(hex) {
    var c = rgb(hex).map(function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); });
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
  }
  function ratio(a, b) {
    var x = lum(a), y = lum(b);
    return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
  }
  function onColor(hex) {
    if (ratio(hex, '#FFFFFF') >= 4.5) return '#FFFFFF';
    if (ratio(hex, '#111827') >= 4.5) return '#111827';
    return ratio(hex, '#000000') >= ratio(hex, '#FFFFFF') ? '#000000' : '#FFFFFF';
  }
  function fr(r) { return String(Math.round(r * 10) / 10).replace('.', ',') + ':1'; }

  var design = document.querySelector('[data-design]');
  if (design) {
    var bg = design.getAttribute('data-bg'), bgAlt = design.getAttribute('data-bg-alt');
    var dark = design.getAttribute('data-dark') === '1';
    var own = (design.getAttribute('data-own') || '').split(',');
    var c1 = design.querySelector('[data-color="primary"]'), c2 = design.querySelector('[data-color="accent"]');
    var custom = document.getElementById('pal-custom');
    var box = design.querySelector('[data-contrast]');
    var update = function () {
      if (!c1 || !c2 || !box) return;
      var p = c1.value.toUpperCase(), a = c2.value.toUpperCase();
      var sel = design.querySelector('input[name="design[palette]"]:checked');
      var isOwn = sel && own.indexOf(sel.value) !== -1;
      var onBg = function (c) { return Math.min(ratio(c, bg), ratio(c, bgAlt)); };
      var r = { on_primary: ratio(p, onColor(p)), primary_on_bg: onBg(p), on_accent: ratio(a, onColor(a)), accent_on_bg: onBg(a) };
      var verb = dark ? 'éclaircie' : 'assombrie';
      var set = function (k, txt) {
        var li = box.querySelector('[data-r="' + k + '"]');
        if (!li) return;
        li.querySelector('strong').textContent = fr(r[k]);
        li.querySelector('span').textContent = txt;
      };
      set('on_primary', r.on_primary >= 4.5 ? '✓ lisible' : '✗ insuffisant');
      set('on_accent', r.on_accent >= 4.5 ? '✓ lisible' : '✗ insuffisant');
      set('primary_on_bg', r.primary_on_bg >= 4.5 ? '✓ lisible' : '⚠ ajustée automatiquement pour les textes');
      set('accent_on_bg', r.accent_on_bg >= 4.5 ? '✓ lisible' : '⚠ ajustée automatiquement pour les textes');
      var w = [];
      if (!isOwn && r.primary_on_bg < 4.5) w.push('Votre couleur principale est peu contrastée sur le fond : elle sera ' + verb + ' pour les textes (contraste ' + fr(r.primary_on_bg) + ').');
      if (!isOwn && r.accent_on_bg < 4.5) w.push('Votre couleur d’accent est peu contrastée sur le fond : elle sera ' + verb + ' pour les textes (contraste ' + fr(r.accent_on_bg) + ').');
      if (r.on_primary < 4.5) w.push('Le texte posé sur votre couleur principale manque de contraste (' + fr(r.on_primary) + ').');
      if (r.on_accent < 4.5) w.push('Le texte posé sur votre couleur d’accent manque de contraste (' + fr(r.on_accent) + ').');
      var x = rgb(p), y = rgb(a);
      if (!isOwn && Math.sqrt(Math.pow(x[0] - y[0], 2) + Math.pow(x[1] - y[1], 2) + Math.pow(x[2] - y[2], 2)) < 60) {
        w.push('Vos deux couleurs sont très proches : choisissez une couleur d’accent plus différente pour faire ressortir les boutons.');
      }
      var wb = box.querySelector('[data-warnings]');
      if (wb) {
        wb.textContent = '';
        w.forEach(function (t) { var el = document.createElement('p'); el.textContent = '⚠️ ' + t; wb.appendChild(el); });
        wb.hidden = w.length === 0;
      }
    };
    design.querySelectorAll('input[name="design[palette]"]').forEach(function (r) {
      r.addEventListener('change', function () {
        var p = r.getAttribute('data-primary'), a = r.getAttribute('data-accent');
        if (p && c1) c1.value = p.toLowerCase();
        if (a && c2) c2.value = a.toLowerCase();
        update();
      });
    });
    [c1, c2].forEach(function (c) {
      if (!c) return;
      c.addEventListener('input', function () { if (custom) custom.checked = true; update(); });
    });
    // Logo : choisir une image coche « Une image du site »
    var logoSel = document.getElementById('ms-logo-img'), logoRadio = design.querySelector('[data-logo-image]');
    if (logoSel && logoRadio) logoSel.addEventListener('change', function () { if (logoSel.value) logoRadio.checked = true; });
  }

  /* ── Vignette de l'image choisie ── */
  document.querySelectorAll('select[data-imgpick]').forEach(function (s) {
    s.addEventListener('change', function () {
      var wrap = s.parentNode, old = wrap.querySelector('.ms-imgpick-thumb');
      var opt = s.options[s.selectedIndex], src = opt ? opt.getAttribute('data-src') : '';
      var el;
      if (src) {
        el = document.createElement('img');
        el.src = src; el.alt = ''; el.width = 48; el.height = 48;
        el.className = 'ms-imgpick-thumb';
      } else {
        el = document.createElement('span');
        el.className = 'ms-imgpick-thumb ms-imgpick-none';
        el.setAttribute('aria-hidden', 'true');
      }
      if (old) wrap.replaceChild(el, old); else wrap.appendChild(el);
    });
  });

  /* ── Compteurs de caractères ── */
  document.querySelectorAll('[data-counter]').forEach(function (f) {
    var max = parseInt(f.getAttribute('maxlength'), 10);
    if (!max) return;
    var out = document.createElement('span');
    out.className = 'ms-small ms-count';
    out.setAttribute('aria-live', 'polite');
    var id = (f.id || '') + '-count';
    out.id = id;
    f.setAttribute('aria-describedby', ((f.getAttribute('aria-describedby') || '') + ' ' + id).trim());
    var show = function () { out.textContent = f.value.length + ' / ' + max + ' caractères'; };
    f.insertAdjacentElement('afterend', out);
    out.style.display = 'block';
    out.style.margin = '-8px 0 12px';
    f.addEventListener('input', show);
    show();
  });

  /* ── Aperçu intégré (grand écran) : chargé à l'ouverture seulement ── */
  var live = document.querySelector('[data-live]');
  if (live) {
    var fr0 = live.querySelector('iframe[data-src]'), fb = live.querySelector('[data-live-fallback]');
    live.addEventListener('toggle', function () {
      if (!live.open || !fr0) return;
      if (!fr0.getAttribute('src')) fr0.setAttribute('src', fr0.getAttribute('data-src'));
      fr0.hidden = false;
      if (fb) fb.hidden = true;
    });
  }

  /* ── Confirmations ── */
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest ? ev.target.closest('[data-confirm]') : null;
    if (b && !window.confirm(b.getAttribute('data-confirm'))) { ev.preventDefault(); ev.stopPropagation(); }
  }, true);

  /* ── Modifications non enregistrées ── */
  form.addEventListener('input', function () { dirty = true; });
  form.addEventListener('change', function () { dirty = true; });
  window.addEventListener('beforeunload', function (ev) {
    if (!dirty) return;
    ev.preventDefault();
    ev.returnValue = '';
  });
  document.querySelectorAll('form[data-guard]').forEach(function (f) {
    f.addEventListener('submit', function (ev) {
      if (dirty && !window.confirm('Vous avez des modifications non enregistrées dans l’éditeur : elles seront perdues. Continuer ?')) {
        ev.preventDefault();
        return;
      }
      dirty = false;
    });
  });

  /* ── Envoi du formulaire : retour au panneau en cours, lignes vides non envoyées ── */
  var retour = form.querySelector('[data-retour]');
  form.addEventListener('submit', function (ev) {
    var sub = ev.submitter;
    if (sub && sub.name === 'modele') {
      var n = sub.getAttribute('data-tpl-name') || '';
      if (!window.confirm('Passer au modèle « ' + n + ' » ? Tout votre contenu est conservé ; seules la présentation, les couleurs du modèle et sa police changent.')) { ev.preventDefault(); return; }
    }
    if (retour) {
      var best = '', top = -Infinity;
      document.querySelectorAll('.ms-panel[id], .ms-sec[id]').forEach(function (p) {
        var r = p.getBoundingClientRect();
        if (r.top <= 140 && r.top > top) { top = r.top; best = p.id; }
      });
      retour.value = /^[a-z0-9-]{1,40}$/.test(best) ? best : '';
    }
    var off = [];
    form.querySelectorAll('[data-row]').forEach(function (row) {
      var fields = row.querySelectorAll('input, textarea, select');
      var empty = true;
      fields.forEach(function (f) {
        if (f.type === 'checkbox' || f.type === 'radio') { if (f.checked) empty = false; } else if (f.value.trim() !== '') empty = false;
      });
      if (empty) fields.forEach(function (f) { if (!f.disabled) { f.disabled = true; off.push(f); } });
    });
    // Champs réactivés juste après l'envoi (utile quand l'aperçu s'ouvre dans un nouvel onglet)
    setTimeout(function () { off.forEach(function (f) { f.disabled = false; }); }, 0);
    dirty = false;
  });
})();
