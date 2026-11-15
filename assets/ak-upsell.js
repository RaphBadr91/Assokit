/*
 * ak-upsell.js — Fenêtre « Débloquez… » des fonctions grisées (plan-upsell.php)
 * ---------------------------------------------------------------------------
 * Un élément verrouillé porte data-ak-lock="feature_x" (aria-disabled="true"). Un clic,
 * Entrée ou Espace sur lui, ou l'envoi d'un formulaire verrouillé, ouvre la fenêtre
 * #akUpsellDialog au lieu de l'action (écoute déléguée en phase de capture). Sans ce script,
 * sans configuration (window.AK_UPSELL) ou sans fenêtre, rien n'est intercepté : un lien
 * mène alors à la page verrou du serveur.
 *
 * API : window.akUpsell.open(feature, element) ; événement « ak:upsell-open » sur document
 * (detail : { feature }). Textes insérés par textContent uniquement. ES5, sans dépendance.
 */
(function () {
  'use strict';

  var CFG = window.AK_UPSELL;
  var dlg = document.getElementById('akUpsellDialog');
  if (!CFG || !CFG.features || !dlg) {
    window.akUpsell = { open: function () { return false; }, close: function () {} };
    return;
  }

  var titleEl = document.getElementById('akUpsellTitle');
  var textEl = document.getElementById('akUpsellText');
  var ctaEl = document.getElementById('akUpsellCta');
  var closeEl = document.getElementById('akUpsellClose');
  var nativeDialog = typeof dlg.showModal === 'function';
  var trigger = null;
  var isOpen = false;

  function lockedAncestor(node) {
    while (node && node !== document && node.nodeType === 1) {
      if (node.hasAttribute('data-ak-lock')) return node;
      node = node.parentNode;
    }
    return null;
  }

  function emit(feature) {
    var ev;
    try {
      ev = new CustomEvent('ak:upsell-open', { detail: { feature: feature } });
    } catch (e) {
      try {
        ev = document.createEvent('CustomEvent');
        ev.initCustomEvent('ak:upsell-open', false, false, { feature: feature });
      } catch (e2) { ev = null; }
    }
    if (ev) document.dispatchEvent(ev);
  }

  function restoreFocus() {
    var el = trigger;
    trigger = null;
    if (el && typeof el.focus === 'function') {
      try { el.focus(); } catch (e) {}
    }
  }

  function close() {
    if (!isOpen) return;
    isOpen = false;
    if (nativeDialog && dlg.open) {
      try { dlg.close(); } catch (e) {}
    }
    dlg.removeAttribute('open');
    dlg.className = dlg.className.replace(/\s*\bis-open\b/g, '');
    restoreFocus();
  }

  function open(feature, el) {
    var f = CFG.features[feature];
    if (!f) return false;
    var heading = f.heading || '';
    var custom = el && el.getAttribute ? el.getAttribute('data-ak-lock-title') : '';
    if (custom && f.plan && !CFG.hidden) heading = 'Débloquez ' + custom + ' avec ' + f.plan;
    titleEl.textContent = heading;
    textEl.textContent = f.message || '';
    if (f.cta) {
      ctaEl.setAttribute('href', f.cta);
      ctaEl.textContent = f.cta_label || '';
      ctaEl.hidden = false;
      ctaEl.style.display = '';
    } else {
      ctaEl.removeAttribute('href');
      ctaEl.textContent = '';
      ctaEl.hidden = true;
      ctaEl.style.display = 'none';
    }
    trigger = el || document.activeElement || null;
    if (!isOpen) {
      isOpen = true;
      var shown = false;
      if (nativeDialog) {
        try { if (!dlg.open) dlg.showModal(); shown = true; } catch (e) { shown = false; }
      }
      if (!shown) {
        dlg.setAttribute('open', '');
        if (!/\bis-open\b/.test(dlg.className)) dlg.className += ' is-open';
      }
    }
    try { (f.cta ? ctaEl : closeEl).focus(); } catch (e) {}
    emit(feature);
    return true;
  }

  function intercept(e, el) {
    var feature = el.getAttribute('data-ak-lock');
    if (!feature || !CFG.features[feature]) return;
    if (e.preventDefault) e.preventDefault();
    if (e.stopPropagation) e.stopPropagation();
    open(feature, el);
  }

  document.addEventListener('click', function (e) {
    var el = lockedAncestor(e.target);
    if (!el || dlg.contains(el)) return;
    intercept(e, el);
  }, true);

  document.addEventListener('keydown', function (e) {
    var key = e.key || '';
    var isEnter = key === 'Enter' || e.keyCode === 13;
    var isSpace = key === ' ' || key === 'Spacebar' || e.keyCode === 32;
    if (!isEnter && !isSpace) return;
    var t = e.target;
    if (!t || t.nodeType !== 1) return;
    // Saisie dans un champ : jamais interceptée
    var tag = (t.tagName || '').toUpperCase();
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || t.isContentEditable) return;
    var el = lockedAncestor(t);
    if (!el || dlg.contains(el)) return;
    intercept(e, el);
  }, true);

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form || form.nodeType !== 1 || !form.hasAttribute('data-ak-lock')) return;
    intercept(e, form);
  }, true);

  // Fermeture : bouton, clic sur le fond, Échap
  closeEl.addEventListener('click', function () { close(); });
  dlg.addEventListener('click', function (e) {
    if (e.target === dlg) close();
  });
  dlg.addEventListener('cancel', function (e) {
    if (e.preventDefault) e.preventDefault();
    close();
  });
  dlg.addEventListener('close', function () {
    if (isOpen) { isOpen = false; restoreFocus(); }
  });
  document.addEventListener('keydown', function (e) {
    if (!isOpen) return;
    if (e.key === 'Escape' || e.key === 'Esc' || e.keyCode === 27) {
      if (e.preventDefault) e.preventDefault();
      close();
    }
  });

  window.akUpsell = { open: open, close: close };
})();
