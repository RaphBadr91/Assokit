# Page produit App Store : en-tête et résultats de recherche

Deux images prêtes à charger dans App Store Connect, rubrique **« Informations de la page
produit »** (*Product Page Information*). Faites le 13/12/2026 pour la version iOS 1.0.1.

| Emplacement dans App Store Connect | Fichier à charger | Taille |
|---|---|---|
| **En-tête** (*Header*) | `en-tete-3840x1646.png` | 3840 × 1646 px |
| **Résultats de recherche** (*Search Results*) | `recherche-3840x2560.png` | 3840 × 2560 px |

Les deux sont des PNG en couleurs RVB, sans transparence : c'est ce qu'Apple demande. Ne
les convertissez pas et ne les recompressez pas. L'en-tête doit rester un PNG.

Tout le reste du dossier sert à contrôler ou à refaire ces deux images : `controle/`
(images de vérification) et `outil/` (le script). Rien d'autre n'est à charger.

## À quoi servent ces images

Ce sont les nouvelles « ressources créatives » de l'App Store, arrivées avec iOS 27.

- **L'en-tête** s'affiche tout en haut de la fiche d'Assokit, au-dessus de l'icône, du nom
  et du bouton « Obtenir ». Apple demande d'y montrer la marque et une seule idée. L'image
  porte donc le logo Assokit et la signature « Toute votre gestion. Un seul espace. ».
- **L'image des résultats de recherche** s'affiche quand quelqu'un trouve Assokit par la
  recherche. **Elle prend la place des trois premières captures d'écran** à cet endroit.
  Apple demande qu'on comprenne tout de suite à quoi sert l'app et qu'on voie son
  interface. L'image reprend donc le titre de l'aperçu 1, « Votre association en un coup
  d’œil », et l'écran d'accueil réel de l'app.

Ces images sont **facultatives**. Sans elles, la fiche fonctionne comme avant : la
recherche affiche vos captures d'écran.

Elles ne se voient que sur les iPhone et iPad sous **iOS 27, iPadOS 27 ou plus récent**.
Les appareils plus anciens continuent de voir la fiche habituelle.

## Trois choses à vérifier avant de charger

1. **La langue.** Votre capture d'écran d'App Store Connect affiche la langue « Anglais
   (États-Unis) ». Ces images se chargent langue par langue, comme les captures d'écran.
   La fiche d'Assokit est en **Français (France)** (`../publication-ios.md`, étape 3 :
   « Langue principale : Français (France) »). Avant de glisser les fichiers, choisissez
   « Français (France) » dans le sélecteur de langue de la page. Si la page ne propose que
   l'anglais, chargez les images là où se trouve votre description en français, et
   prévenez-nous : la langue principale de la fiche serait alors à revoir.
2. **Le numéro de version.** Votre capture affiche « Version 1.0 », alors que le build
   envoyé porte **1.0.1**. Corrigez d'abord le numéro : onglet **Distribution**, version en
   préparation, champ **Version**, saisir `1.0.1`, puis **Enregistrer**
   (`../publication-ios.md`, étape 3, point 4). Sinon le build 1.0.1 (46) risque de ne pas
   être proposé.
3. **C'est la première version de l'app.** Apple écrit que, tant qu'aucune version n'a été
   approuvée, ces images doivent partir **dans le même envoi que la version**. Deux cas :
   - **La version n'est pas encore envoyée en vérification** : chargez les images
     maintenant, elles partiront avec elle.
   - **La version est déjà en vérification** : ne touchez à rien. Attendez l'approbation,
     puis envoyez les images seules depuis la bibliothèque de ressources.

   À savoir : si Apple refuse une image, tout l'envoi reste bloqué tant que l'image n'est
   pas corrigée ou retirée. Si vous ne voulez prendre aucun risque sur la date de sortie,
   envoyez la version sans les images et ajoutez-les après l'approbation.

## Où les charger, pas à pas

1. Ouvrez https://appstoreconnect.apple.com, puis **Apps**, **Assokit**, onglet
   **Distribution**, version iOS **1.0.1**.
2. Descendez à la rubrique **« Informations de la page produit »**. Vérifiez la langue
   (point 1 ci-dessus).
3. Emplacement **« En-tête »** : bouton **« Charger »**, ou glissez
   `en-tete-3840x1646.png` dans le cadre.
4. Emplacement **« Résultats de recherche »** : bouton **« Charger »**, ou glissez
   `recherche-3840x2560.png`.
5. Cliquez sur **« Aperçu »** (*Preview*) et faites les contrôles de la partie suivante.
6. Si tout est bon, **Enregistrer**.

La case « Utiliser la ressource d'en-tête dans les résultats de recherche » ne nous
concerne pas : elle ne sert qu'avec une image unique de 5244 × 2950 px. Nous avons fait
deux images séparées, parce que la partie garantie visible d'une image unique est trop
petite pour un titre et un écran lisibles.

Apple renomme parfois ces menus. En anglais : *Product Page Information*, onglet *Header
and Search Results*, *Header*, *Search Results*, *Browse Assets*, *Preview*.

## Ce qu'il faut regarder dans l'aperçu d'Apple

Apple ne publie aucune règle chiffrée sur la façon dont il recadre ces images selon
l'appareil. **Son outil d'aperçu est le seul juge.** Passez en revue l'iPhone et l'iPad,
en portrait et en paysage, en mode clair et en mode sombre.

**En-tête**

- Le logo « Assokit » et la phrase « Toute votre gestion. Un seul espace. » sont entiers
  sur chaque appareil et dans chaque orientation.
- L'heure, la batterie et les deux boutons ronds du haut (Retour et Partager) ne touchent
  ni le logo ni la phrase.
- En bas de l'image, rien ne recouvre la phrase (ni l'icône, ni le nom de l'app).

**Résultats de recherche**

- Les deux lignes du titre sont entières et se lisent sans effort sur l'iPhone.
- On voit les quatre chiffres clés de l'écran : budget engagé, en retard, adhérents,
  projets actifs.
- Les coins arrondis de la carte ne coupent ni le titre ni l'écran.
- Sur un appareil qui recadre fort, le haut et le bas du téléphone peuvent être coupés.
  C'est prévu : le titre et les chiffres clés, eux, doivent rester visibles.

Si un texte est coupé ou recouvert, **n'enregistrez pas** et dites-nous sur quel appareil.
Le script permet de déplacer les éléments.

## Ce que contiennent les images

**En-tête.** Le symbole Assokit, le mot « Assokit » (tracé du logo officiel de la charte)
et la signature « Toute votre gestion. Un seul espace. », centrés. Fond vert forêt des
aperçus, avec des cercles en relief qui rappellent le point du logo. Aucun téléphone,
aucune capture : c'est ce que montrent les exemples d'Apple pour cet emplacement.

**Recherche.** À gauche, le titre « Votre association / en un coup d’œil » (ligne 2 en vert
clair), le même que sur l'aperçu 1. À droite, l'écran d'accueil de l'app, copié de la
capture `../apercus-v2-sans-legende/01-accueil.png` sans aucune retouche, dans un cadre de
téléphone neutre vu de face.

Ce que les images ne contiennent pas : prix, essai, abonnement, classement, récompense,
adresse web, « IA », logo Apple, mention de l'App Store, nom d'une autre marque. Les seuls
textes ajoutés sont les deux phrases ci-dessus. Les montants visibles dans l'écran
(« 92,0 k€ », « 16,7 k€ ») sont les chiffres fictifs de l'association de démonstration
DEMO F, comme sur l'aperçu 1 : ce ne sont pas des prix d'Assokit.

## Choix à confirmer par vous

- **Le cadre du téléphone.** Il est volontairement neutre : pas d'îlot, pas de boutons,
  pas de reflet. Les consignes marketing d'Apple admettent les « appareils génériques »
  sans détail propre à l'iPhone. Vos neuf aperçus, eux, montrent une coque d'iPhone
  complète ; ils ne sont pas modifiés.
- **Le relief du symbole dans l'en-tête.** Le symbole a un léger relief et une ombre. La
  charte de marque interdit l'ombre portée sur le logo, et l'icône affichée juste en
  dessous sur la fiche est à plat. Deux autres écarts avec la charte : la signature est
  plus proche du logo que le vide demandé (environ 70 px au lieu de 176), et le symbole
  en dégradé vert est posé sur un fond sombre, ce que la charte déconseille. Le rendu est
  propre ; si vous préférez le symbole à plat ou plus d'espace, dites-le.
- **La signature.** « Toute votre gestion. Un seul espace. » reprend la promesse de la
  page d'accueil du site (sans « Zéro complexité. »), sans chiffre ni comparaison. Variante plus sobre possible : « Votre gestion. Un seul
  espace. ».
- **Le titre ne parle que d'« association ».** Les TPE sont portées par le nom de la
  fiche, « Assokit – Gestion asso & TPE », affiché juste au-dessus de l'image.
- **Taille du titre en recherche.** Pour que le titre et l'écran restent tous deux dans la
  partie garantie visible, le titre fait environ 13 points sur un iPhone. Il est lisible,
  mais plus petit que sur les aperçus.

## Ce que nous n'avons pas pu confirmer en ligne

- **Le recadrage exact par appareil.** Apple ne l'écrit nulle part. Ses gabarits officiels
  (Figma, Photoshop, Sketch) sont sur un serveur que nous n'avons pas pu ouvrir. Les
  simulations du dossier `controle/` reposent sur les illustrations d'Apple et sur des
  guides qui se contredisent (64 % ou 84 % de la largeur visible sur iPhone en portrait).
- **Ce qui se pose sur l'en-tête.** Les boutons Retour et Partager et la barre d'état se
  voient sur les illustrations d'Apple. Un seul guide parle d'une bande d'environ 200 px
  en bas où l'icône et le nom recouvriraient l'image ; Apple montre le contraire. Nous
  avons laissé cette bande sans élément important.
- **Le cadre de téléphone.** Aucune phrase d'Apple ne dit si ses consignes marketing sur
  l'image de ses produits s'appliquent à ces images. Deux exemples officiels en recherche
  montrent un iPhone. Nous avons pris l'option la plus prudente.
- **La présence du symbole de l'app dans l'image.** Ni autorisée ni interdite par écrit.
  Les exemples d'Apple affichent le nom de l'app en grand.
- **La langue.** Qu'une image se règle langue par langue se déduit du sélecteur de langue
  visible dans App Store Connect, pas d'une phrase d'Apple.
- **Les libellés français d'App Store Connect.** L'aide d'Apple n'existe qu'en anglais
  pour ces pages. Les libellés français viennent de votre capture d'écran.
- **Espace de couleur et poids maximal.** Apple ne les précise pas. Les fichiers sont en
  sRVB et pèsent 4,0 et 5,6 Mo.
- **Format de l'en-tête.** La page d'Apple dit PNG seul ; plusieurs guides disent encore
  « JPEG ou PNG ». Le PNG convient dans les deux cas.
- **Les guides non officiels** n'ont pu être lus qu'à travers des résumés de moteur de
  recherche. Ils concordent avec Apple sur les tailles et les zones garanties visibles.

## Contrôles faits

Par le script, à chaque rendu (il s'arrête au premier échec, sans rien écrire) :

- taille exacte, PNG RVB 8 bits, ni couche alpha ni transparence (relu aussi avec un second
  logiciel) ;
- police Geist chargée, tous les caractères présents ;
- en-tête : logo et signature dans la zone garantie visible d'Apple (1646 × 661 px à
  x 1097, y 493), à 56 px au moins de son bord ;
- recherche : titre dans la zone garantie visible (2168 × 1030 px à x 836, y 765), à 60 px
  au moins de son bord ; quatre chiffres clés dans cette zone ; 100 px au moins entre le
  titre et le cadre ;
- écran identique, pixel pour pixel, à la capture réduite ;
- dégradés sans bandes (image comparée au calcul, pavé par pavé) ;
- textes relus lettre à lettre, apostrophe courbe, aucun mot interdit.

À l'œil : chaque image en entier, la zone garantie seule, des détails à taille réelle, les
recadrages simulés, la carte de recherche sur fond blanc et sur fond noir, la vignette de
384 px de large et les dégradés en contraste forcé. L'en-tête est identique, au pixel
près, à celui retenu par la direction artistique.

Le dossier `controle/` :

| Fichier | Ce qu'il montre |
|---|---|
| `entete-01-zone-sure-tracee.png`, `recherche-01-zone-sure-tracee.png` | L'image entière, la zone garantie visible encadrée en rouge |
| `entete-02-zone-sure-seule.png`, `recherche-02-zone-sure-seule.png` | Ce qui reste si Apple ne garde que cette zone |
| `entete-03-portrait-bande-3x2.png`, `entete-04-portrait-84-pour-cent.png` | En-tête sur un téléphone en portrait, selon les deux hypothèses, avec barre d'état et boutons simulés |
| `entete-05-ecran-large-2,7-pour-1.png` | En-tête sur un écran très large |
| `recherche-03-carte-fond-blanc.png`, `recherche-04-carte-fond-noir.png` | La carte de recherche à coins arrondis, modes clair et sombre |
| `recherche-05-vignette-384.png` | L'image de recherche à sa taille d'affichage sur iPhone |
| `entete-06-entiere-1200.png`, `recherche-06-entiere-1200.png` | Chaque image réduite à 1200 px |
| `entete-07-degrades-contraste-etire.png`, `recherche-07-degrades-contraste-etire.png` | Contraste forcé : une bande dans un dégradé y sauterait aux yeux |
| `famille-avec-apercus.png` | Les deux images à côté des aperçus 1 à 3 |
| `mesures.txt` | Les cotes relevées au dernier rendu |

Les barres d'état et boutons de ces simulations sont des repères dessinés par nous, pas
des gabarits d'Apple.

## Refaire les images

Il faut Node et Playwright avec Chromium. Tout le reste vient du dépôt : la police Geist
(`assets/app-store/`), le logo (`assets/brand/svg/`) et la capture de l'accueil.

```
cd mobile/store/app-store/page-produit/outil
node compose-page-produit.js
```

Comptez une minute. Si l'écran d'accueil est recapturé, le script le signale : la position
des quatre chiffres clés est alors à revérifier à l'œil.

## Sources

Pages d'Apple lues le 13/12/2026 :

- Tailles, formats et zones garanties visibles :
  https://developer.apple.com/help/app-store-connect/reference/app-information/creative-assets-specifications/
- Chargement, aperçu, langue, envoi :
  https://developer.apple.com/help/app-store-connect/manage-app-information/manage-your-app-store-assets/
- Envoi depuis la bibliothèque de ressources :
  https://developer.apple.com/help/app-store-connect/manage-submissions-to-app-review/submit-assets-from-asset-library/
- Statuts des ressources :
  https://developer.apple.com/help/app-store-connect/reference/app-information/app-store-asset-statuses/
- Bonnes pratiques (contenu, texte, exemples) :
  https://developer.apple.com/app-store/asset-best-practices/
- Règle 2.3.14 sur ces images :
  https://developer.apple.com/app-store/review/guidelines/
- Consignes marketing (image des appareils) :
  https://developer.apple.com/app-store/marketing/guidelines/
- Nouveautés de l'App Store : https://developer.apple.com/app-store/whats-new/
- Session WWDC26 205 : https://developer.apple.com/videos/play/wwdc2026/205/

Guides non officiels, connus par des résumés de recherche seulement : objectgraph.com,
storeshot.co, appdesigns.click, storeglaze.com, blakecrosley.com, pull.house,
aj-development.com, storeboard.digitalsauce.io.
