const { chromium } = require('/opt/node-tools/node_modules/playwright-core');
const fs=require('fs'), path=require('path');
const G='/home/user/Assokit/mobile/store/google-play', OUT=process.argv[2];
const items=[
 ['01-accueil','01-accueil','Pilotez votre association','en un coup d’œil','Budget, factures en retard, adhérents et projets\u00a0: l’essentiel dès l’ouverture.'],
 ['02-projet','02-projet','Suivez chaque projet,','étape par étape','Avancement, budget engagé, référent et étapes validées.'],
 ['03-agenda','03-agenda','Vos événements,','reliés à vos projets','Date, lieu et projet de chaque rendez-vous de l’association.'],
 ['04-factures','04-factures','Facturez et suivez','vos encaissements','Montant, client et statut de chaque facture\u00a0: payée, en attente ou en retard.'],
 ['05-cotisations','05-cotisations','Cotisations\u00a0: qui a payé,','qui est en attente','Campagnes de cotisation et cotisations reçues, toujours à jour.'],
 ['06-messagerie','06-messagerie','Échangez avec votre équipe','et vos bénévoles','Canaux de discussion par équipe ou par projet.'],
 ['07-boite-mail','07-boite-mail','Vos agents Assokit','trient vos e-mails','Urgence, catégorie et échéance repérées dans chaque message.'],
 ['08-agent-bilan','08-coach-ia','Votre bilan de la semaine','par votre agent Assokit','Points forts, points de vigilance et actions recommandées.'],
];
(async()=>{
 const b=await chromium.launch({executablePath:'/opt/pw-browsers/chromium-1243/chrome-linux64/chrome'});
 const p=await b.newPage({viewport:{width:1920,height:1080},deviceScaleFactor:1});
 for(const [out,raw,l1,l2,sub] of items){
  const html=`<html><head><meta charset="utf-8"><style>
@font-face{font-family:G;src:url('file:///home/user/Assokit/assets/app-store/geist-variable.woff2')}
*{box-sizing:border-box;margin:0}
html,body{width:1920px;height:1080px;overflow:hidden;font-family:G;color:#fff;
 background:radial-gradient(70% 90% at 72% 45%,rgba(18,185,129,.38) 0%,rgba(18,185,129,0) 60%),linear-gradient(160deg,#0C4532 0%,#093524 45%,#05221A 100%)}
.ring{position:absolute;border-radius:50%;border:2px solid rgba(255,255,255,.06)}
.logo{position:absolute;left:150px;top:110px;display:flex;align-items:center;gap:20px}
.logo img{width:74px;height:74px}.logo b{font-size:52px;font-weight:700;letter-spacing:-.03em}
.t{position:absolute;left:150px;top:330px;width:900px}
h1{font-size:78px;line-height:1.05;font-weight:700;letter-spacing:-.035em;white-space:nowrap}
h1 em{font-style:normal;color:#6EE7B7;display:block}
p{margin-top:36px;font-size:34px;line-height:1.4;color:rgba(255,255,255,.84);font-weight:500;max-width:760px}
.ph{position:absolute;left:1240px;top:80px;width:520px;height:944px;border-radius:64px;background:#0b0f0d;padding:14px;box-shadow:0 0 0 3px #46524d}
.ph .s{width:492px;height:916px;border-radius:52px;overflow:hidden;background:#fff}
.ph img{width:100%;display:block}
.cam{position:absolute;left:50%;top:28px;width:18px;height:18px;margin-left:-9px;border-radius:50%;background:#0b0f0d}
</style></head><body>
<div class="ring" style="width:900px;height:900px;left:-420px;top:560px"></div>
<div class="ring" style="width:520px;height:520px;left:900px;top:-300px"></div>
<div class="logo"><img src="file:///home/user/Assokit/assets/brand/svg/assokit-symbole.svg"><b>Assokit</b></div>
<div class="t"><h1>${l1}<em>${l2}</em></h1><p>${sub}</p></div>
<div class="ph"><div class="s"><img src="file://${G}/captures-sans-legende/${raw}.png"></div><div class="cam"></div></div>
</body></html>`;
  const f=path.join(OUT,out+'.html'); fs.writeFileSync(f,html);
  await p.goto('file://'+f); await p.evaluate(()=>document.fonts.ready); await p.waitForTimeout(300);
  const w=await p.evaluate(()=>Math.max(...[...document.querySelectorAll('h1,h1 em')].map(e=>{const r=document.createRange();r.selectNodeContents(e);return r.getBoundingClientRect().right})));
  await p.screenshot({path:path.join(OUT,out+'.png')}); console.log(out,'texte jusqu’à x=',Math.round(w));
 }
 await b.close();
})();
