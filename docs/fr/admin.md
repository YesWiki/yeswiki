# Administrer son wiki

Dans cette partie, vous trouverez de nombreuses données pour gérer votre site,
notamment la gestion des personnes utilisant le wiki et des droits d'accès, la
personnalisation graphique, la gestion du contenu indésirable et les options
avancées, la sécurisation du site.

## Gestion du site : plan de l'administration

### Accueil de gestion du site

Vous avez là un récap des menus et pages spéciales du wiki. Vous y trouverez
aussi le lien vers la page d'aide. Si vous avez utilisé des mots clés pour
qualifier vos pages wiki vous en trouvez un récap ici. Il faut être identifié
comme administrateurice modifier les informations de cet espace.

### Droits d'accès

C'est ici que vous pouvez indiquer "qui a le droit de faire quoi sur quelle
page". Il faut être identifié comme administrateurice pour visionner et modifier
les informations de cet espace.

[Voir la rubrique dédiée](admin.md#gérer-les-droits)

### Look

C'est par là que vous personnalisez le squelette et l'esthétique de votre wiki.
Il faut être identifié comme administrateurice pour visionner et modifier les
informations de cet espace.

[Voir la rubrique dédiée](admin.md#gérer-le-look)

### Utilisateurices

Ici vous visualisez les comptes utilisateurices créés et vous pouvez les
organiser en "groupes". Il faut être identifié comme administrateurice pour
visionner et modifier les informations de cet espace. Vous pourrez un
utilisateur et l'associer à un groupe, il suffira de lui envoyer ses
identifiants et de lui proposer d'aller sur mot de passe perdu pour qu'il
finalise la création de son compte.

[Voir la rubrique dédiée](admin.md#gestion-des-droits-par-utilisateurice-ou-par-groupe)

### Fichier de conf

Certains éléments de configuration peuvent être personnalisés ici : accès par
défaut, sécurité, indexation ... Il faut être identifié comme administrateurice
pour visionner et modifier les informations de cet espace.

### MAJ / extensions

Vous pouvez voir ici la version du wiki et s'il s'agit de la toute dernière. Si
vous êtes identifié.e comme administrateurice vous pouvez faire les mises à
jour, une procédure de sauvegarde sera lancée

Astuces :

- mettre à jour YesWiki mais aussi les thèmes et les tools (extensions)
- n'hésitez pas à **mettre à jour les pages de gestion**

Sur un wiki répliqué (`YESWIKI_REPLICATED=1`), le programme est construit dans
une image et rien ne s'installe depuis cet écran. Il liste toujours ce qui est
installé et ce qui est disponible, mais à la place des boutons il affiche :

- pour installer ou mettre à jour une extension ou un thème, la commande à
  lancer pendant la construction de l'image, par exemple
  `./yeswicli upgrade lms`. La commande accepte plusieurs noms à la suite et
  échoue si l'un d'eux n'a pas pu être installé ;
- pour activer ou désactiver une extension, la ligne `ACTIVE_EXTENSIONS='[…]'`
  à mettre dans les variables d'environnement de chaque réplique.

La même commande refuse de tourner quand `YESWIKI_REPLICATED` est défini :
l'image se construit sans cette variable.

### Sauvegardes

Vous pourrez ici gérer les sauvegardes de votre wiki

[Voir la rubrique dédiée](admin.md#sauvegardes)

### Traitements

Cette page dit ce que le wiki fait en dehors de l'affichage des pages (recherche,
envois, synchronisations, sauvegardes, ménage), ce qui attend ou a échoué, et si
quelque chose le traite. Une pastille rouge dans la barre d'administration vous
y envoie dès qu'un problème demande votre attention. Il faut être identifié
comme administrateurice pour la consulter.

[Voir la rubrique dédiée](async.md)

## Gérer les droits

### Introduction aux droits d'accès

YesWiki a beau être très ouvert lors de son installation (ce qui oblige à
amorcer une réflexion sur cette ouverture et se poser quelques questions), il
n'en offre pas moins une gestion fine des droits de lecture et d'écriture de son
contenu. **Cette gestion permettra :**

- de limiter l'accès de tout ou partie du wiki à certaines personnes ou
  catégories de personnes (groupes)
- de protéger certaines parties (bandeau, menu, footer...) de votre wiki contre
  les modifications involontaires (ou intempestives)
- de garder certaines parties de votre wiki cachée (mais pas réellement fermées
  en accès)

#### Un préalable pour jouer dans les droits d'accès : exister sur le wiki

En effet **seules les personnes ayant un compte sur le wiki peuvent modifier les
droits d'accès aux pages et encore avec certaines limites.** La seule personne
ayant tous les droits est celle qui a créé le wiki (le super admin). Cette
personne peut évidemment partager ses droits avec d'autres utilisateurs du wiki
(voir plus bas)

**Il est donc nécessaire de pouvoir se créer un compte sur le wiki ou de se
connecter à celui-ci.** Cela s'opère via la roue crantée du wiki / se connecter
(ou s'inscrire). En cas de perte du mot de passe, le lien "mot de passe perdu"
pourra vous le renvoyer sur le mail indiqué lors de l'inscription. \=> plus
d'infos sur
[https://yeswiki.net/?DocumentationIdentification](https://yeswiki.net/?DocumentationIdentification)

**Une fois connecté, vous possédez peu de droits** (sauf si l'administrateur du
wiki vous en a attribués) à savoir :

- créer des pages (vu précédemment)
- vous attribuer la propriété d'une page
- attribuer des droits d'accès en lecture et écriture sur les pages dont vous
  êtes propriétaire
- supprimer les pages dont vous êtes propriétaire

##### Devenir propriétaire d'une page

- On devient automatiquement propriétaire des nouvelles pages que l'on crée
  lorsque l'on est connecté sur le wiki (cela se vérifie en bas de page avec la
  mention propriétaire = vous)
- Pour devenir propriétaire d'une page sans propriétaire, il suffit de cliquer
  sur Appropriation (en bas de page) : se faisant, vous recevez des droits de
  gestion sur cette page (même si ça ne se voit pas comme ça)
- On ne peut devenir propriétaire d'une page qui a déjà un propriétaire, mais le
  propriétaire lui-même peut décider de vous nommer nouveau propriétaire de
  cette page. Si vous avez reçu des droits d'administrateurice sur le wiki, vous
  pourrez devenir propriétaire de n'importe quelle page sans l'accord du
  propriétaire !

##### Supprimer une page dont vous êtes propriétaire

Lorsque vous êtes propriétaire d'une page, un bouton "supprimer" apparaît en bas
de page. Il vous permettra de supprimer définitivement la page et son historique
(attention, c'est sans retour d'où le message de confirmation !). Si vous avez
reçu des droits d'administrateurice sur le wiki, vous pourrez modifier toutes
les pages, y compris celles dont vous n'êtes pas propriétaire.

##### Modifier les droits d'une page dont vous êtes propriétaire

En bas de page, vous allez trouver un bouton "permissions". En cliquant sur
celui-ci, une fenêtre pop-up va vous permettre de gérer les droits en lecture et
écriture.

**Voici les possibilités qui vous sont offertes :**

![image EditerPermissions.png (14.2kB)](images/M22Lectures_popuppermission_20220216161156_20220216151445.png)

**Cette gestion page par page et user par user est vite "pesante".**

**Pour dépasser cette lourdeur,**

- un module de gestion des droits des utilisateurs par groupe a été créé
- un module de gestion du droit d'accès aux pages en masse a été créé

##### Partager une page privée avec un lien

Le propriétaire d'une page ou d'une fiche, et les admins, peuvent créer des
**liens de partage** en bas de l'écran des permissions. Toute personne qui a le
lien peut lire ce contenu et ses fichiers joints, sans avoir de compte.

- **Type.** Un lien de lecture montre le contenu. Un lien d'écriture permet aussi
  de le modifier, mais pas de le supprimer, ni de changer ses droits ou sa mise
  en page.
- **Durée.** 1 jour, 1 ou 2 semaines, 1 mois, 3 mois, jusqu'à une date, ou sans
  limite.
- **Plusieurs liens.** Donnez un nom à chacun, par exemple « Relecture par la
  mairie », pour pouvoir en révoquer un sans couper les autres.
- **Prolonger.** L'adresse ne change pas. Un lien expiré reste dans la liste
  pendant 30 jours pour pouvoir être prolongé.
- **Révoquer.** Le lien cesse de marcher tout de suite, même pour les personnes
  qui ont déjà ouvert la page.

La personne qui modifie par un lien tape son nom avant d'enregistrer. L'historique
l'affiche avec la mention « non vérifié » et le nom du lien, car rien ne prouve
qui elle est. Si le lien expire pendant qu'elle écrit, rien n'est enregistré, mais
son texte reste à l'écran pour être copié.

Une fois par jour, le propriétaire reçoit un courriel qui liste les modifications
faites par ses liens. Si le contenu n'a pas de propriétaire joignable, ce sont les
admins qui le reçoivent.

Les pages incluses, les fiches listées, les champs réservés, les commentaires et
l'historique restent masqués.

### Gestion des droits par utilisateurice ou par groupe

La gestion utilisateur par utilisateur est très fine MAIS présente quelques
inconvénients :

- lorsque vous avez limité l'accès de plusieurs pages à un utilisateur et qu'un
  nouvel utilisateur doit recevoir les mêmes accès, vous voilà bon à repasser
  sur chaque page pour y ajouter son nom ;-(
- idem dans l'autre sens, si un utilisateur doit "perdre" ses droits d'accès

**Pour s'affranchir de ces limites, la notion de groupe a été introduite.** Un
groupe reprend un ou plusieurs utilisateurs wiki. Il se nomme @nomdugroupe. Un
seul groupe existe par défaut sur le wiki @admins et contient par défaut un seul
utilisateur à savoir celui qui a créé le wiki. Ce groupe @admins a TOUS les
droits sur TOUTES les pages du wiki. C'est un groupe "sensible" donc car les
utilisateurs qui s'y trouvent ont des pouvoirs importants sur le wiki et
notamment des pouvoirs de suppression (de pages, de formulaires bazar, de
listes...) avec des effets potentiellement complexes à "rattraper". Il faut donc
être vigilant avec les utilisateurs que l'on va placer dans ce groupe.

Il est possible de créer autant d'autres groupes que souhaité. **Ces autres
groupes n'ont aucun privilège sur le wiki**. Ils sont simplement un regroupement
d'utilisateurs. Ce regroupement, ce groupe (@poule, @coq, @...) pourra être
utilisé dans la gestion des droits des pages du wiki comme on le ferait pour un
utilisateur (on mettra le nom du groupe plutôt que le nom de l'utilisateur). Ce
faisant, si un utilisateur (membre du groupe @coq) quitte le projet et ne doit
plus pouvoir modifier les pages auxquelles il avait accès en écriture, il ne
faut pas repasser sur chaque page concernée mais il suffira de l'enlever du
groupe @coq.

Pour gérer les groupes (et les utilisateurs inclus), cela se passe sur la page
"utilisateurs et groupes" accessible via la roue crantée / gestion du site
(attention, il faut faire partie des administrateurs du wiki pour pouvoir
modifier, créer, supprimer des groupes)

**Voici à quoi ressemble la page :**

- pour voir le contenu des groupes : je choisis dans la liste et clique sur
  "voir/éditer"
- pour créer un nouveau groupe : j'indique son nom et clique sur "définir"
- pour supprimer un groupe (attention) : je choisis et clique sur "supprimer"

Pour info : en bas de cette page, vous découvrez et gérez (si vous êtes dans le
groupe @admins) les utilisateurs connus du wiki.

![image EditerPermissions.png (14.2kB)](images/M22GererLesDroitsDAccesEnMasse_Gerergroupe_20220223095430_20220223095106.png)

**Pour ajouter ou retirer un utilisateur d'un groupe** Lorsque j'ai cliqué sur
"voir/éditer" le groupe concerné, il me suffit dans la case qui apparaît
d'indiquer (ou de retirer) le nomwiki de l'utilisateur sur une ligne (sans
virgule) et d'enregistrer.

![image EditerPermissions.png (14.2kB)](images/M22GererLesDroitsDAccesEnMasse_ajoutgroupe_20220223095430_20220223095137.png)

### Gestion des droits des pages en masse

La gestion page par page c'est sympa mais quand on a 150 pages dans son wiki...
ça peut vite devenir très long. Heureusement, il existe une page permettant de
gérer les changements des droits d'accès de plusieurs pages (toutes les pages)
en même temps.

Cette page se nomme "Droits d'accès aux pages" et est accessible via la roue
crantée / gestion du site. (attention, il faut faire partie des administrateurs
du wiki pour avoir accès à cette page)

Sur cette page, vous pourrez aussi voir les droits qui sont attribués à chacune
des pages du wiki et pourrez cocher les pages qui doivent être modifiées et
attribuer en bas les nouveaux droits en utilisant :

#### en mode simple

via les listes déroulantes proposées (droit de lecture, droit d'écriture)

![image EditerPermissions.png (14.2kB)](images/M22GererLesDroitsDAccesEnMasse_modesimple_20220223095430_20220223094848.png)

#### en mode avancé

via les champs classiques (ceux qu'on retrouve quand on édite les droits d'une
page seule)

![image EditerPermissions.png (14.2kB)](images/M22GererLesDroitsDAccesEnMasse_modeavance_20220223095430_20220223094937.png)

### Gérer les droits d'accès des pages non encore existantes

La gestion vue jusque maintenant permet de gérer l'existant mais comment gérer
ce qui va s'ajouter au wiki ?

#### En ce qui concerne les pages

- soit en le faisant au fur et à mesure via les méthodes présentées ci-dessus
  - méthode la plus courante (mais franchement pas pratique et fastidieuse)
- soit en attribuant des droits par défaut à toutes les nouvelles pages créées
  - Pour ce faire, il faut aller dans la roue crantée/gestion du site/fichier de
    conf
    - dans l'accordéon "droit d'accès" vous pouvez déterminer quelles seront les
      accès par défaut des prochaines pages

![image Droitaccesfichierconf.png (67.1kB)](images/M22GererLesAccesDesPagesNonEncoreExi_Droitaccesfichierconf_20220223100943_20220223091008.png)

Pour le détail, voir la partie
[droit d'accès de la page Fichier de configuration](admin.md#droit-daccès)

#### En ce qui concerne les fiches bazar

Assez souvent, la contribution sur les wikis se passe via des formulaires. Par
défaut, ces fiches sont ouvertes en lecture et écriture. **On peut limiter
totalement ou partiellement l'accès aux fiches ou à certaines parties des
fiches.** Cela se réalise lors de la construction du formulaire via certains
paramètres.

Pour chaque champ de votre formulaire, vous pouvez décider des accès en lecture
et écriture afin :

- de déterminer qui peut remplir ce champ (donc la visibilité de celui-ci en
  mode "saisie")
- de déterminer qui peut voir ce champ une fois la fiche existante

![image droitchampformulaire.png (42.3kB)](images/M22GererLesAccesDesPagesNonEncoreExi_droitchampformulaire_20220223105446_20220223095555.png)

Vous pouvez aussi décider d'attribuer "par défaut" des droits particuliers à la
fiche entière afin :

- qu'elle ne soit visible QUE par tel ou tel groupe d'utilisateurices
- qu'elle ne soit modifiable QUE par tel ou tel groupe d'utilisateurices

Cette gestion s'effectue via le champ "configurer les droits d'accès" de votre
formulaire

![image confidroitaccesformulaire.png (0.1MB)](images/M22GererLesAccesDesPagesNonEncoreExi_confidroitaccesformulaire_20220223100943_20220223090956.png)

### Configurer les accès à certaines parties au sein même des pages

Il est donc possible de limiter les accès en lecture et/ou écriture aux pages du
wiki. **Mais pourrions-nous limiter les accès à certaines parties des pages ?**

Et oui !

Lorsque l'on construit sa page wiki, on utilise souvent les composants. La
plupart de ces composants proposent dans leurs paramètres avancés, des choix
permettant de limiter leur visibilité aux seuls utilisateurices autorisées.

- dans le cas d'un bouton (ou d'un onglet), vous pouvez le cacher aux
  utilisateurices qui n'ont pas reçu les droits d'accès vers la page vers
  laquelle ce bouton pointe.
- dans le cas d'une section, vous pouvez déterminer par qui elle sera "visible"
- ...

Ces opérations sont aussi réalisables pour les différents champs d'un formulaire
(nous verrons ça la semaine prochaine).

### Éditer les droits d'accès aux actions et aux modes d'affichage

L'écran **Réglages > Droits des actions** (`?admin/rights`) dit qui peut utiliser
chaque action `{{…}}` dans une page, et chaque mode d'affichage d'une page
(`/edit`, `/raw`, `/revisions`…). Choisissez l'action ou le mode d'affichage dans
la liste, puis qui y a droit, et enregistrez.

## Gérer le look

L'onglet [Look](?GererThemes ':ignore') accessible via le menu "Gestion du site"
permet de :

- [créer une configuration graphique personnalisée (variante de couleur et de police)](admin.md#créer-une-configuration-graphique-personnalisée)
- [ajouter du code CSS personnalisé](admin.md#ajouter-du-code-css-personnalisé)
- [visualiser/modifier le thème graphique affecté à chaque page](admin.md#visualisermodifier-le-thème-graphique-affecté-à-chaque-page-de-votre-wiki)
- [modifier le thème par défaut](admin.md#configuration-graphique-par-défaut)

### Créer une configuration graphique personnalisée

L'écran **Personnalisation** (menu Apparence) est une **galerie** — la page occupe
toute la largeur et montre les composants du wiki, des listes de fiches et deux mises en page
courantes — avec un **tiroir à droite** qui contient tout ce qu'on peut lui faire. Le tiroir a
deux écrans : la liste des _préréglages_, et l'éditeur qu'ouvre le crayon d'une carte. La
croix le referme et rend la largeur à la galerie ; le bouton en haut de page le rappelle.

Un préréglage décrit **tout** l'aspect du wiki : ses couleurs, celles de sa barre de menu et
de son pied de page, la couleur et la taille de chacun de ses six niveaux de titre, son
rythme d'espacement,
l'arrondi de ses coins, l'épaisseur de ses traits, la force de ses ombres et sa typographie —
sous forme de _jetons de style_ (`--yw-*`).

Trois règles à connaître :

- **Un préréglage ne décrit que des décisions.** Ce qui se déduit d'une décision est calculé
  par YesWiki : la couleur au survol se déduit de la couleur principale, le texte secondaire
  du texte, le fond et l'encre d'un message de succès de la seule couleur « succès ». Il y a
  donc 31 valeurs à régler et non 49, et il n'y a rien à maintenir en accord.
- **Un préréglage est complet ou il est en erreur.** Il déclare chaque jeton _demandé_, les
  couleurs une fois par mode d'affichage (clair et sombre), le reste une seule fois. L'écran
  indique ce qui manque plutôt que de le compléter à votre place — une couleur devinée est
  une couleur fausse que personne ne remarque.
- **Le mode clair/sombre appartient au visiteur**, le préréglage à la page. Un lecteur
  choisit clair ou sombre (ou « comme mon système ») avec le bouton de la barre du haut ;
  la page choisit le préréglage. Aucun des deux n'écrase l'autre. Comme les valeurs calculées
  se recalculent dans chaque mode, une couleur d'état choisie une fois est juste dans les deux.

Les mesures — espacements, arrondi, épaisseur des traits, force des ombres, taille des titres
— se règlent au **curseur** et jamais en tapant une longueur : ce sont des multiples de la
taille du texte, donc un wiki au texte plus grand a des pages proportionnellement plus aérées.
Trois espacements suffisent : dans un contrôle, dans un composant, entre composants — chacun
réglé **sur deux axes**, vertical et horizontal, parce qu'un texte est plus large que haut :
le blanc qui paraît juste à côté d'un mot n'est pas celui qui paraît juste au-dessus d'une
ligne de mots.

Une couleur peut **pointer vers une autre** plutôt que d'avoir une valeur à elle : le bouton
à côté du champ ouvre la palette du préréglage, et choisir « Couleur principale » écrit
`var(--yw-primary)` dans le champ. Les deux restent alors accordées — changez la couleur
principale et tous les titres qui la suivent changent avec elle. « Une couleur à elle… »
défait le lien en gardant la couleur affichée. Une boucle (A pointe vers B qui pointe vers A)
est refusée à l'enregistrement : le navigateur, lui, se contenterait de tout afficher en noir.

L'éditeur ne montre que les couleurs **du mode en cours**. Le sélecteur clair/sombre de la
barre du haut bascule la page _et_ les champs : vous modifiez donc les couleurs sombres en
regardant la page sombre. Les couleurs qui servent d'encre affichent leur **contraste** avec
le fond sur lequel elles se posent, mesuré selon WCAG 2.1 et noté AAA / AA / AA-large / ✕ —
une note par mode, car une encre qui passe sur une page blanche peut échouer sur la page
presque noire. Visez AA (4,5) pour du texte courant ; AA-large (3) ne suffit que pour un titre.

Les préréglages livrés avec le thème ne sont pas modifiables : `themes/` est du code, remplacé
à chaque mise à jour. Le bouton « copier » en fait une copie dans `custom/css-presets/`, et
c'est cette copie que l'on édite.

> **Mise à jour depuis une version antérieure** : les neuf variables `--primary-color`,
> `--neutral-color`… ont été remplacées par les jetons `--yw-*`, puis le jeu de jetons a été
> réduit à ce qui est une décision. Vos préréglages sont convertis automatiquement : ce qui
> est désormais calculé en est retiré, les onze espacements deviennent trois, et les couleurs
> de la barre, du pied de page et des titres sont déduites de ce que le fichier disait déjà —
> le wiki a donc la même allure après la mise à jour qu'avant.
>
> Le style de thème `colored-navbar` a disparu : la couleur de la barre est un réglage du
> préréglage (« Fond de la barre de menu »). Si vous l'utilisiez, la conversion donne à vos
> préréglages sa barre colorée.

#### Astuce

Pour modifier la police de caractères par défaut, 2 solutions possibles :

- choisir dans l'écran Personnalisation, où le sélecteur de police est séparé en deux :
  **Polices locales**, des piles de polices déjà présentes chez le lecteur — rien à
  télécharger, rien à attendre, et la deuxième page s'affiche comme la première ; et
  **Webfonts**, récupérées une fois chez Google au moment de l'enregistrement, stockées dans
  `custom/fonts/` et servies ensuite par votre wiki (vos lecteurs ne sont donc pas exposés à
  Google, mais le premier affichage attend le fichier). Toute police déjà téléchargée dans
  `custom/fonts/` reste proposée, même si elle n'est pas dans la liste.
- ou copier vos polices sur votre serveur dans le dossier /custom/fonts puis les déclarer
  dans le CSS personnalisé du wiki (écran « CSS personnalisé »)

Exemple

```css
/* Typo utilisée ubuntu-mono-700 - latin */
@font-face {
  font-family: 'Ubuntu Mono';
  font-style: normal;
  font-weight: 700;
  src:
    local(''),
    url('custom/fonts/ubuntu-mono-v10-latin-700.woff2') format('woff2'),
    url('custom/fonts/ubuntu-mono-v10-latin-700.woff') format('woff');
}
:root {
  --yw-font-heading: 'Ubuntu Mono', sans-serif;
}
```

### Ajouter du code CSS personnalisé

L'écran **CSS personnalisé** (menu Apparence) contient la feuille de style du wiki,
chargée après toutes les autres : c'est là que l'on surcharge ce qu'un préréglage ne dit pas.

Les règles de YesWiki ne consomment que des jetons `--yw-*`, ce qui veut dire qu'une seule
déclaration suffit pour changer quelque chose partout :

```css
:root {
  /* les trois couleurs de la charte : la principale (liens, boutons, onglet actif),
     et deux d'appoint. Leurs variantes survolée et enfoncée en sont calculées. */
  --yw-primary: #0c5d6a;
  --yw-secondary: #d8604c;
  --yw-tertiary: #7d6b9e;

  /* l'encre : une couleur pour ce qui est écrit sur un fond clair, une autre pour un
     fond sombre. On les choisit une fois, et tout le wiki s'en sert — le texte de la
     page (`--yw-text`) est l'une des deux selon le mode, et une bande de couleur pleine
     prend celle des deux qui se lit dessus. */
  --yw-ink-on-light: #26282c;
  --yw-ink-on-dark: #f2f4f7;

  /* le fond de la page, celui des cartes et panneaux posés dessus, et celui des bandes
     en creux */
  --yw-surface: #ffffff;
  --yw-surface-raised: #ffffff;
  --yw-surface-sunken: #f4f5f7;

  /* les traits. Les variantes marquée et légère en sont calculées. */
  --yw-border: #d8d9dc;
  --yw-border-width: 1px;

  /* messages : succès, erreur, avertissement, information. Une seule couleur chacun :
     le fond du message, son encre et celle d'un bouton plein en sont calculés — ce qui
     les rend justes en clair comme en sombre sans les écrire deux fois. */
  --yw-success: #1c7d71;
  --yw-danger: #c0392b;
  --yw-warning: #d99100;
  --yw-info: #1989a0;

  /* la barre de menu : ses couleurs, et son ombre portée (0 = aucune) */
  --yw-navbar-bg: #ffffff;
  --yw-navbar-text: #4e5056;
  --yw-navbar-shadow: rgb(0 0 0 / 12%);
  --yw-navbar-shadow-spread: 0px;

  /* le pied de page */
  --yw-footer-bg: #ffffff;
  --yw-footer-text: #4e5056;

  /* les titres : chaque niveau a sa couleur, sa taille, sa casse et son alignement.
     La taille est un multiple de celle du texte, la casse et l'alignement des mots-clés
     CSS (`none`/`uppercase`/`capitalize`/`lowercase`, `start`/`center`/`end`). */
  --yw-heading-1: #0c5d6a;
  --yw-heading-1-size: 2.25rem;
  --yw-heading-1-transform: none;
  --yw-heading-1-align: start;
  /* ... et de même pour les niveaux 2 à 6 */

  /* les polices, et la taille du texte du wiki */
  --yw-font-body: system-ui, sans-serif;
  --yw-font-heading: system-ui, sans-serif;
  --yw-font-mono: ui-monospace, monospace;
  --yw-font-size-base: 1rem;

  /* Le rythme : trois espacements, sur deux axes chacun, et rien d'autre. `rem` est ici
     la taille du texte du wiki, donc ce sont des multiples de celle-ci — un wiki au
     texte plus grand a des pages proportionnellement plus aérées, sans rien changer
     d'autre. */
  --yw-space-sm-y: 0.25rem; /* dans un contrôle */
  --yw-space-sm-x: 0.5rem;
  --yw-space-md-y: 0.75rem; /* dans un composant */
  --yw-space-md-x: 1rem;
  --yw-space-lg-y: 2rem; /* entre composants */
  --yw-space-lg-x: 2rem;

  /* et deux multiplicateurs : 0 donne des coins carrés et aucune ombre */
  --yw-radius-scale: 1;
  --yw-shadow-strength: 1;
}

/* Le mode sombre est un second jeu de valeurs, pas une seconde feuille de style. */
@media (prefers-color-scheme: dark) {
  :root:not([data-theme='light']) {
    --yw-surface: #14171a;
    --yw-navbar-bg: #1b1f23;
  }
}

:root[data-theme='dark'] {
  --yw-surface: #14171a;
  --yw-navbar-bg: #1b1f23;
}
```

La liste complète des jetons est en haut de `styles/yw-core.css`, qui est aussi le préréglage
par défaut de YesWiki.

> Les anciens noms (`--primary-color`, `--neutral-soft-color`, `--navbar-bg-color`,
> `--title-h1-color`…) ne sont plus lus par rien : ils ont été retirés, pas conservés en
> alias. Un CSS personnalisé qui les déclare ne fait plus rien.

### Visualiser/modifier le thème graphique affecté à chaque page de votre wiki

Il est possible d'affecter un style différent à certaines pages wiki (par
exemple pour différencier une partie intranet). La page Look permet de cocher
les pages concernées puis sélectionner le thème et affecter un nouveau thème
graphique.

Le choix du thème peut également se faire page par page (pour l'instant,
utiliser cette méthode pour sélectionner un preset pour une page seulement)
**Pour modifier ces éléments sur une page (précédemment créée ou nouvelle) :**

- Passer en mode édition (double clic ou "éditer la page") -En bas de votre
  page, apparait un gros bouton Thème graphique :

### Configuration graphique par défaut

Pour **changer le thème graphiques sur l'ensemble du site**, reportez-vous à la
rubrique "Gérer le thème par défaut du wiki" en bas de la page
[Look](/?GererThemes) Ce changement aura pour effet d'enregistrer dans la
configuration du wiki les valeurs :

'favorite_theme' => 'nom du thème correspondant au nom du sous-répertoire thème
correspondant à ce thème personnalisé', 'favorite_squelette' => 'nom du
squelette en liaison avec le thème personnalisé.tpl.html', 'favorite_style' =>
'nom de la feuille de style en liaison avec le thème personnalisé.css'

### Dossier custom

Il est possible de créer un thème personnalisé ou d'en personnaliser une partie
seulement.

- pour un template de thème graphique :
  1. identifier le fichier. Par exemple :
     `/themes/margot/squelettes/1col.tpl.html` (“margot” est le nom de dossier
     du thème utilisé)
  2. le copier dans le dossier :
     `/custom/themes/margot/squelettes/1col.tpl.html`

### Ajouter des thèmes graphiques

#### Importer un thème graphique pré-existant

_Cette partie concerne les bidouilleurs confirmés._

**Pour installer un nouveau thème graphique** :

- Récupérer le fichier compressé (par exemple depuis
  [la liste disponible sur le site de Yeswiki](https://yeswiki.net/?TelechargementTemplates))
- Le dé-compresser
- L'envoyer par ftp dans votre yeswiki, dans le dossier "thèmes" /theme .

**Pour installer une nouvelle image de fond** :

- L'envoyer par ftp dans files/backgrounds.

Seuls 2 formats d'images sont acceptés :

- .jpg pour les images de fond pleine page (limiter la résolution à moins de
  1920x1080 pixels pour éviter des temps de chargement trop longs)
- .png pour les images en mosaïque (répétées sur l'axe horizontal et vertical)

Le thème et l'image de fond seront alors accessibles (en étant connecté sur
votre wiki en mode édition) grâce au bouton "Thème graphique"

Pour définir une configuration graphique par défaut se rendre sur la partie
"[Changer de thème graphique](https://yeswiki.net/?DocumentationChangerThemeGraphique)"

### Modifier un thème graphique pré-existant

Modifier un thème graphique revient à modifier :

- Les squelettes : ils se trouvent dans le répertoire "themes/squelettes" d'un
  thème graphique donné
- La feuille de style : elle se trouve dans le répertoire "themes/styles"
- Les images de fond : elles se trouvent dans le répertoire "/files/backgrounds"

L'architecture de YesWiki est basée sur
[Bootstrap](https://fr.wikipedia.org/wiki/Twitter_Bootstrap). Pour modifier les
thèmes graphiques et squelettes de YesWiki, il convient de maîtriser cette
bibliothèque libre de mise en forme.

Modifier le thème graphique va donc revenir à adapter un squelette en modifiant
celui-ci avec la syntaxe Bootstrap adaptée et la feuille de style associée.

#### créer des mises en page plus fines

à écrire : mermaid / Izmir / bootstrap / markdown

Après avoir inséré une image, il est à nouveau possible de la modifier. Plus de
paramètres sont alors proposés, notamment l'effet Izmir dans les paramètres
avancés.

## Suivre la vie de son wiki

### Via la page tableau de bord

Le menu de votre compte mène au **tableau de bord**. Il montre ce qui attend une
action, puis les dernières modifications, les derniers commentaires et les
derniers comptes. L'index de toutes les pages est dans _Contenus_ → **Index des
pages**.

Les visiteurs ont l'écran **Vie du wiki**, sans les comptes.

### Via la page DerniersChangements

Sur cette page, vous verrez toutes les pages modifiées du wiki.

### Via les flux rss du wiki

Plusieurs flux RSS sortent du wiki :

- L'ensemble des changements du wiki
  - ce flux est accessible via la page DerniersChangementsRSS/xml de votre wiki
- les modifications de chacun des formulaires
  - ces flux sont accessibles via la page "base de données" de la roue crantée

### Recevoir le contenu d'une page par courriel

## Lutter contre le spams

Hélas, comme la plupart des wikis ouverts (MediaWiki, DokuWiki), YesWiki
n'échappe pas aux attaques de quelques ~~emmerdeurs~~ référenceurs soit-disant
professionnels et autres robots de spam, qui polluent les contenus des pages.

### Les symptômes : comment identifier les spams ?

- Vous pouvez découvrir sur une ou plusieurs pages des liens vers des sites
  externes qui semblent sans rapport avec l'objet du wiki _(qui vendent des
  robes de mariée, des sites indonésiens sans rapport, des liens commerciaux
  vers la loi Duflot, des textes en langue étrangère, etc..)_
- Il se peut aussi que de nouvelles pages soient créées, et dans certains cas de
  nouveaux utilisateurices wikis.

Dans tous les cas, il sera toujours possible de faire marche arrière, et les
informations sensibles d'accès ftp ou mysql à votre serveur ne peuvent pas être
trouvées comme cela.

### Les 10 conseils anti-spam

- **1.** Je consulte régulièrement mon wiki
- **2.** Je m'abonne à son flux RSS
  [voir plus bas / suivre la vie de mon wiki](#suivre-la-vie-de-son-wiki)
- **3.** Je consulte la page TableauDeBordDeCeWiki de mon wiki (accessible
  depuis la "roue crantée")
- **4.** Je vérifie les dernières pages modifiées dans le TableauDeBord ou sur
  la page DerniersChangements
- **5.** Je vérifie les derniers comptes crées sur la page TableauDeBord.
  (Action {{Listusers last="20"}} )
- **6.** J'édite les pages en question et je supprime les parties indésirables,
  puis je sauve. (Cela prend moins d'une minute)
- **7.** Je protège l'accès en écriture des pages spéciales du wiki (menu, roue
  crantée, footer...)
- **8.** Je maintiens mon wiki à jour
- **9.** Pour les plus endurcis, je fais le grand ménage sur l'écran Spam
  (voir plus bas)
- **10.** Je ne cède pas à la tentation de transformer mon espace collaboratif
  en bunker. Et je continue à mettre en balance les effets positifs de
  l'intelligence collective.

### Que faire si vous avez du spam ?

#### Réparer une page spéciale spammée

_Tiens, ce matin, en me baladant sur un de mes YesWiki j'ai découvert que
j'avais été spammé avec un bel écran bizarre à la place de ma page d'accueil et
impossible de pouvoir modifier quoique ce soit !_

##### Si votre wiki est ouvert en écriture

1. Identifier la page spammée en ajoutant le handler /editiframe aux pages
   spéciales : "BazaR", "GererSite", "GererDroits", "GererThemes",
   "GererMisesAJour", "GererUtilisateurs", "GererDroitsActions",
   "GererDroitsHandlers", "TableauDeBord", "PageHeader", "PageFooter",
   "MotDePassePerdu", "ParametresUtilisateur", "GererConfig", "ActuYeswiki"
2. Dès que le code malicieux est repéré, supprimer ce code et sauvegarder la
   page.
3. Revenir sur la liste des versions de cette page pour éditer la version avant
   l'apparition du code malicieux et remettre en place le contenu précédent.

##### Si votre wiki est fermé en écriture

Il peut être impossible de se connecter au wiki (la roue crantée n'apparaît
pas). Ceci peut être contourné en utilisant ce lien sans afficher les pages
spéciales avec l'url : https://www.example.com/?PageLogin/iframe Toutefois, si
la page n'existe pas encore, alors il faut tenter :
https://www.example.com/?PageLogin/editiframe pour simuler la création de la
page ce qui fera apparaître la page de connexion.

#### Utiliser les paramètres de contrôle d'accès via le yeswiki config ou la page ["Fichier de conf"](admin.md#droit-daccès)

Les formulaires (édition de page, fiches, commentaires, contact, abonnement à
une liste, inscription, mot de passe perdu) sont protégés d'office, pour les
visiteurs comme pour les membres connectés ; seuls les membres du groupe admins
en sont dispensés. Chaque formulaire porte un jeton signé à usage unique,
valable 24 heures et refusé s'il est renvoyé en moins de 3 secondes, ainsi
qu'un champ piège invisible que seuls les robots remplissent. Sur un wiki servi
en https, le navigateur résout aussi un petit calcul ALTCHA avant l'envoi, ce
qui prend moins d'une seconde. La clé qui signe les jetons est créée au premier
usage dans `private/keys/bot-guard.key`. Les envois refusés ces 7 derniers jours
sont comptés sous le réglage `altcha` de la page "Fichier de conf", et l'écran
Communauté > Spam les détaille jour par jour et par motif sur les 30
derniers jours (action `{{adminbotguard}}`, `{{adminbotguard days="7"}}` pour
une période plus courte).

1. Depuis la page de configuration du wiki, il est possible :

- de désactiver le calcul ALTCHA (le jeton et le champ piège restent actifs)
- d'ajouter un champ (mot de passe) en entrée du mode édition (+ un message
  informatif sur ce mot de passe)

Les paramètres ajoutables au yeswiki config

    'password\_for\_editing' => 'votremotdepasse',
    'password\_for\_editing\_message' => 'un message qui apparait au dessus du champ mot de passe',
    'altcha' => false,

2. A partir de la page ["Fichier de conf"](admin.md#droit-daccès) Les
paramètres ci-dessus sont aussi activables de manière simple via la page de
gestion du site, onglet "fichier de conf". Pour le détail, voir la partie
["Fichier de configuration>droits d'accès"](admin.md#droit-daccès)

#### Pour les ajouts dans une page isolée

1. Editer la page en question et supprimer la partie indésirable, puis sauver :
   cela prend moins d'une minute.

Astuce : assurer une veille à plusieurs personnes, à partir du flux RSS qui sort
de votre wiki, est plus efficace.

#### Pour de nouvelles pages indésirables créées

##### Si vous pouvez vous connecter en tant que WikiAdmin :

1.  s'identifier en tant qu'administrateurice du wiki (WikiAdmin par défaut)
2.  éditer les permissions de la page pour mettre le compte
    [WikiAdmin](https://yeswiki.net/?WikiAdmin) propriétaire de la page
3.  supprimer la page à partir du lien sur la barre d'action en bas de page

##### Si vous ne pouvez pas vous connecter en tant que WikiAdmin :\*\*

1.  éditer la page et remplacer tout le texte de spam par un caractère (il faut
    au moins un contenu autre qu'un espace dans la page pour la sauver (pour ma
    part j'utilise ".")

#### Pour limiter la création de nouveaux comptes

Pour éviter que des inconnus puissent se créer des comptes, vous pouvez limiter
l'action [UserSettings](https://yeswiki.net/?UserSettings) aux seul.es
administrateurices. Si cela a l'avantage de bloquer/réserver la création de
nouveaux comptes aux seuls admin, cela limite vraiment l'autonomie des personnes
utilisant votre wiki.

#### Pour supprimer les commentaires indésirables

1.  Ajouter l'action {{erasespamedcomments}} dans la page de votre choix. (Elle
    n'est accessible qu'aux administrateurices)
2.  Ensuite, cocher les commentaires indésirables et appuyer sur le bouton
    "Nettoyer"

#### Pour supprimer de nombreuses pages rapidement

Installer l'extension "maintenance" (Roue crantée > Gestion du site > Mise à
jour / extensions). Puis, dans une page (par exemple créer une page DeletePages)
mettre l'action {{multideletepages}}. Vous aurez alors un tableau avec la liste
de toutes les pages : vous pouvez cocher de nombreuses pages et cliquer sur
"Suppr. select." : ATTENTION, ça ne redemande pas de validation.

#### Pour les attaques massives sur de nombreuses pages

Trois options sont possibles :

- option 1 : l'écran **Communauté > Spam** (`?admin/spam`, ou l'action
  {{despam}}) liste ce qui a changé depuis 1 heure à 1 mois. Pour chaque contenu,
  choisissez de le garder, de le mettre à la corbeille ou de revenir à une version
  précédente, puis appliquez le tout en une fois
- option 2 : restaurer la base de donnée à partir d'une sauvegarde. ATTENTION,
  pour cette option, il faut avoir une sauvegarde et les accès à phpmyadmin
- option 3 : pour la suppression massive de nouvelles pages : extension
  `maintenance` (cf paragraphe ci-dessus).

#### Pour vérifier quelles pages ont été modifiées par un user suspect

Une action **listpages** permet d'obtenir la liste des pages qui ont été
modifiées par un user : {{listpages user="xxx" }} , remplacer xxx par
l'identifiant du user suspect.

#### Pour supprimer les utilisateurs non désirables (utilisateurs avancés)

- se rendre sur la page [`GererUtilisateurs`](?GererUtilisateurs ':ignore') du
  wiki, en tant qu'administrateurice
- supprimer les comptes non désirés en cliquant sur le bouton en fin de ligne.
  ATTENTION : il n'y a pas de message de confirmation. La suppression est
  définitive dès le 1er clic réalisé.

#### Activer l'extension Ipblock

Cette extension permet de bloquer l'accès à votre wiki en fontion des adresses
IP (et de leur provenance géographique). Elle s'active via l'onglet Mise à jour
/ extension de la page gestion du site de votre wiki. Les paramètres sont alors
visibles dans la partie "Blocage d'adresses IP"

#### Fermer l'accès au wiki à certaines adresses IP

Souvent les vagues de spam proviennent d'une région spécifique et on peut s'en
préserver via une fermeture des accès aux wikis à ces adresses IP spécifiques
(les IP sont spécifiques des régions/pays)

Vous pourrez régler ces détails dans la roue crantée/ gestion du site/ fichier
de conf/ blocage d'adresse IP

![image confblocageip.png (44.7kB)](images/LutterContreLeSpamsEnGerantLesDroitsDA_confblocageip_20220223102024_20220223092147.png)

Il faudra au préalable que vous ayez installé l'extension IP block via roue
crantée/gestion du site/mise à jour et extensions

![image extensionipblock.png (77.9kB)](images/LutterContreLeSpamsEnGerantLesDroitsDA_extensionipblock_20220223102024_20220223092158.png)

Pour découvrir l'ensemble des stratégies possibles face au spam =>
[https://yeswiki.net/?LutterContreLeSpam](https://yeswiki.net/?LutterContreLeSpam)

## Fichier de configuration

Cette page permet de modifier la configuration de son Yeswiki. Dans les versions
précédentes de Yeswiki, ces éléments n'étaient accessibles que par FTP, en
éditant le fichier yeswiki.config.php, se trouvant à la racine du dossier du
YesWiki. Tous les administrateurices de
Yeswiki n'ayant pas accès au serveur, cette page de configuration contourne ce
problème. Il faut être identifié comme administrateurice pour visionner et
modifier les informations de cet espace.

### Où vont les modifications

Un wiki n'a plus de fichier `yeswiki.config.php`. Ce que l'on enregistre ici
va à l'un de ces deux endroits :

- **les réglages du wiki** (titre, langue, thème, notifications, mise en
  hibernation…) vont dans la base de données. Ils l'emportent sur la valeur du
  fichier, et chaque copie du wiki les voit à la requête suivante ;
- **les réglages de l'hébergeur** (base de données, `base_url`,
  `rewrite_mode`, extensions actives ou interdites, envoi des mails et ses
  secrets, file d'attente, proxys de confiance, cache HTTP…) vont dans
  `private/.env`, une ligne `NOM='valeur'` par réglage. Une liste y est écrite
  en JSON.

Un wiki répliqué (`YESWIKI_REPLICATED=1`) refuse de changer depuis cet écran un
réglage de l'hébergeur : sur ce genre d'hébergement, ces valeurs viennent des
variables d'environnement de chaque copie, et le message d'erreur nomme les
réglages refusés.

Un réglage que fixe une variable d'environnement, ou une ligne de
`private/.env`, apparaît en lecture seule, marqué « défini par l'environnement »,
sans sa valeur : il l'emporte sur la base de données, et seul l'hébergeur peut
le changer.

Un wiki mis à jour garde tout ce qu'il avait : la mise à jour range les réglages
de son ancien `yeswiki.config.php` dans la base de données et dans
`private/.env`, puis renomme le fichier `yeswiki.config.php.migrated`. Quand
`private/.env` ne peut pas être écrit, le fichier reste lu et cet écran affiche
un avertissement (voir [la page webmaster](webmaster.md#un-wiki-davant-avec-son-yeswikiconfigphp)).

### Paramètres principaux

- **Titre de votre wiki - yeswiki_name** : c'est le titre donné à la création de
  votre wiki et qui s'affiche en haut à gauche de toutes les pages, tant que
  l'écran _Mise en page_ (`?admin/layout`) ne lui donne pas un titre à lui. Ce
  titre sera aussi utilisé par les
  moteurs de recherche comme titre de votre site. Il peut être modifié à tout
  moment.
- **Nom de la page d'accueil - root_page** : à la création du wiki, le nom donné
  à cette page est "PagePrincipale". Il peut être modifié à tout moment.
- **Langue par défaut (fr ou en ou ... auto = langue du navigateur) -
  default_language** : à la création du wiki, la langue choisie est le français.
  Le fait de modifier ce paramètre modifiera la langue pour les menus et
  paramètres en mode édition et les pages comme la page de configuration.
  C'est la langue _principale_ du wiki, choisie à l'installation et modifiable
  ici dans une liste. Ce doit être une vraie langue : `auto` n'existe plus, car
  une première visite interroge déjà le navigateur avant cette valeur (voir
  ci-dessous), et ce que `auto` ajoutait était un wiki incapable de dire dans
  quelle langue il est écrit pour la personne dont il n'a pas la langue.
- **Autres langues - other_languages** : les langues vers lesquelles une lectrice
  ou un lecteur peut basculer le wiki, en plus de la principale. Elles se cochent
  à l'installation et ici. N'en cocher aucune (le cas par défaut) donne un wiki
  en une seule langue : **aucun sélecteur de langue n'apparaît alors**, et le
  wiki ne répond plus à un `?lang=` qu'il ne propose pas. Cela traduit
  l'interface, pas les pages que vous écrivez.

  **Dans quelle langue une visiteuse ou un visiteur voit-il le wiki ?** Dans
  l'ordre : la langue demandée dans l'adresse (`?lang=`, ce que fait le sélecteur
  de langue) ; puis celle choisie la dernière fois, gardée dans un cookie pendant
  un an ; puis celle que la page déclare pour elle-même ; puis **celle du
  navigateur**, si le wiki la propose ; et enfin la langue principale. Autrement
  dit : quelqu'un qui arrive pour la première fois lit le wiki dans sa propre
  langue quand le wiki l'a, et dans la langue principale sinon.

  Le sélecteur de langue et celui du mode clair/sombre appartiennent au visiteur
  et non au wiki : ils sont à droite du séparateur dans la barre du haut, ne sont
  pas configurables dans le menu rapide de l'écran _Mise en page_, et ne peuvent
  pas en être retirés — une page dont on ne peut changer ni les couleurs ni la
  langue est une page que certaines personnes ne peuvent pas lire.

- **Icône du site (emoji ou URL vers une image PNG) - favicon** : ce paramètre
  permet de modifier l'icône qui apparaît dans l'onglet du navigateur (Chrome,
  Firefox...)
- **Activer le mode de debug (yes ou no) - debug** : ce paramètre active le mode
  de débogage s'il est passé à la valeur 'yes' (infos sur le nombre de requêtes,
  le temps écoulé et force l'affichage des erreurs php pour les développeurs).
  Astuce : on peut aussi passer &debug dans l'url pour debugguer
- **Fuseau horaire du site (ex. UTC, Europe/Paris, Europe/London) - timezone** :
  à la création du wiki, le fuseau horaire choisi est GMT et se cale sur celui
  du serveur. Cela peut amener des différences d'affichage. Il peut arriver que
  l'affichage de l'heure de début d'un évènement sur le calendrier soit décalée
  car la configuration serveur peut être en décalage par rapport au fuseau
  horaire de l'administrateurice du wiki. Pour bien configurer, on peut mettre
  dans le paramètre Fuseau horaire du site la valeur : Europe/Paris (ou sinon
  UTC).
- **Méthodes autorisées à être affichées dans les iframes
  (iframe,editiframe,bazariframe,render,all = autoriser tout) -
  allowed_methods_in_iframe** : les autres méthodes ne s'affichent dans un
  iframe que sur le wiki lui-même, comme la vue téléphone de l'éditeur.
- **Nombre maximum de versions d'une page affichées par le handler
  `/revisions`. - revisionscount** :
- **Image d'avatar par défaut pour les commentaires (URL vers une image) -
  default_comment_avatar**
- **Activer le nettoyage HTML avant sauvegarde. Attention, modifie le contenu à
  la sauvegarde ! (true ou false) - htmlPurifierActivated**

### Droit d'accès

Cette partie permet de modifier les droits d'accès pour les pages à venir. Pour
voir d'autres façons de gérer les droits d'accès, voir le paragraphe
[Gérer les droits d'accès des pages non encore existantes](admin.md#gérer-les-droits-daccès-des-pages-non-encore-existantes)

- **Droits de lecture par défaut des pages (\* pour tous, + pour personnes
  identifiées, @admins pour groupe admin) - default_read_acl** : par défaut, les
  pages à venir sont ouvertes à tous en droit de lecture grâce au symbole `*`.
  Pour limiter la lecture aux personnes ayant créé un compte, il faut mettre le
  symbole `+`. Pour limiter à un groupe d'utilisateurs en particulier, mettre le
  symbole `@` et le nom du groupe accolé. Par exemple, pour le groupe admin :
  `@admins`.
- **Droits d'écriture par défaut des pages (\* pour tous, + pour personnes
  identifiées, @admins pour groupe admin) - default_write_acl** : par défaut,
  les pages à venir sont ouvertes à tous en droit d'écriture.
- **Droits de commentaires par défaut des pages (comments-closed pour fermés, \*
  pour tous, + pour personnes identifiées, @admins pour groupe admin) -
  default_comment_acl** :
- **Droits par défaut pour suggérer une modification - default_suggest_acl** :
  vide, personne ne peut suggérer. Avec `+`, les personnes identifiées qui n'ont
  pas le droit d'écriture peuvent proposer une modification. Une page peut
  toujours choisir « Suggestions fermées » dans ses droits.
  Les personnes qui ont le droit d'écriture acceptent ou refusent chaque
  suggestion à l'adresse `NomDeLaPage/suggestions`. Le ou la propriétaire reçoit
  un courriel quand une suggestion arrive, puis un seul rappel si elle attend
  depuis plus de 7 jours. L'écran `dashboard/suggestions` rassemble ce qu'on a à
  valider et ce qu'on a suggéré.
- **Commentaires activés (true ou false) - comments_activated** :
- **Mot de passe demandé pour modifier les pages (voir doc gestion des spams) -
  password_for_editing** : ce paramètre permet de demander un mot de passe AVANT
  de rentrer en mode édition que ce soit pour les pages wiki ET les fiches
  bazar. Si vous êtes connectés, ce mot de passe ne vous est pas demandé.
  Exemple : pour entrer dans le mode édition, les utilisateurices doivent entrer
  le chiffre `6` et un message informatif leur apporte une précision pour noter
  ce mot de passe.
- **Message informatif pour demander le mot de passe (voir doc gestion des
  spams)** - password_for_editing_message : ce paramètre permet d'indiquer un
  message afin de donner aux personnes usagères une info sur le mot de passe à
  rentrer (on fait le pari que les turcs spammers ne le liront pas ;-) exemple
  :`Pour éviter les attaques de spam, merci d'indiquer en chiffre combien font t.rois fois 2...`
  La combinaison des deux paramètres donnent le résultat suivant pour l'exemple
  :

![antispam.JPG (17.5 KB)](/images/antispam.JPG)

- **Autoriser le double-clic pour éditer les menus et pages spéciales (true ou
  false) - allow_doubleclic** : par défaut, le double-clic utilisé pour
  l'édition des pages a été retiré pour les pages spéciales (PageHeader,
  PageMenu, PageFooter) afin d'éviter que ces pages soient spammées. Pour
  autoriser ce double-clic, mettre `true` pour ce paramètre.

### Envoi des e-mails

- **Remplacer le mail utilisé comme expéditeur des messages - contact_from** :
- **Message personnalisé des mails envoyés depuis l'action contact -
  mail_custom_message** :
- **Ajouter 'wiki=' aux liens vers ce wiki dans les e-mails -
  contact_use_long_wiki_urls_in_emails** :

### Barre d'édition pour les pages et les champs texte

- **Nom du champ bazar texte long pour lequel les composants doivent être
  visibles - actionbuilder_textarea_name** :

### Insertion de médias (images, vidéos)

- **Service de vidéo par défaut (peertube, youtube ou vimeo) -
  attach-video-config[default_video_service]** :
- **Adresse du serveur peertube par défaut -
  attach-video-config[default_peertube_instance]** :

#### Optimisation des images

Une image est convertie et redimensionnée **dans le navigateur**, avant d'être
envoyée : ce qui arrive sur le serveur est ce que le wiki stockera, sauvegardera
et servira ensuite. Une photo de téléphone de douze mégapixels devient une WebP
de quelques centaines de kilo-octets, sans différence visible à l'écran.

Ne sont pas touchés : les GIF (une conversion via le navigateur ne garderait que
la première image), les SVG (qui n'ont pas de résolution), et toute image déjà
plus petite que la limite — la réencoder ferait perdre de la qualité sans rien
gagner.

- **Format de conversion des images envoyées - image-upload-format** :
  `image/webp` par défaut. Mettre une chaîne vide désactive complètement la
  conversion : l'image part telle qu'elle a été choisie.
- **Largeur / hauteur maximales des images envoyées -
  image-upload-max-width, image-upload-max-height** : 1920 × 1920 par défaut.
  Une image plus grande est réduite pour tenir dans ce cadre, sans déformation.
  C'est volontairement la même valeur que la limite d'affichage ci-dessous :
  une image stockée à la taille à laquelle elle est servie n'a besoin d'aucune
  copie redimensionnée. Augmentez-la (3840 × 2160 pour de la 4K) si le wiki sert
  aussi de dépôt pour les fichiers d'origine.
- **Qualité de la conversion - image-upload-quality** : 0.82 par défaut, entre 0
  et 1.
- **Poids visé pour une image envoyée - image-upload-max-size** : 1 Mo par
  défaut, en octets. La qualité est abaissée par paliers pour essayer de passer
  sous cette valeur ; c'est un objectif, pas une garantie — la limite qui refuse
  réellement un fichier reste `attach_config[max_file_size]`.
- **Taille maximale d'affichage d'une image - image-render-max-width,
  image-render-max-height** : 1920 × 1920 par défaut. Une image insérée dans une
  page ou posée en fond d'une section est servie redimensionnée à cette taille
  au plus (une copie est fabriquée à la première demande et conservée à côté du
  fichier d'origine, derrière le même contrôle des droits). Le fichier d'origine
  n'est pas modifié et reste ce que l'on obtient en le téléchargeant.

Cette même limite s'applique aux images des flux syndiqués (`{{syndication}}`) :
l'image d'un article est téléchargée une fois, réduite, convertie en WebP, puis
rangée dans `cache/remote/` et servie par ce wiki. Vos lecteurs ne sont donc pas envoyés
chez l'éditeur du flux à chaque affichage, et une image indisponible ne fait
plus un trou dans la page. Ce dossier ne se vide pas tout seul : on peut le
supprimer sans rien casser, les images seront retéléchargées à la demande.

### Base de données

Par défaut, pour l'affichage des données sous forme cartographique, les cartes
sont centrées sur le centre de la France et affichent l'intégralité de la
France. On peut forcer le centre ailleurs en configurant les paramètres
ci-dessous.

- **Latitude par défaut des affichages cartographiques - baz_map_center_lat** :
  par défaut, la latitude pour centrer la carte sur le centre de la France est
  46.22763.
- **Longitude par défaut des affichages cartographiques - baz_map_center_lon** :
  par défaut, la longitude pour centrer la carte sur le centre de la France est
  2.213749
- **Niveau de zoom par défaut des cartes (1:monde => 15:commune) -
  baz_map_zoom** : par défaut, pour afficher l'intégralité de la France, le
  niveau de zoom est à 5. L'échelle de zoom va de `1`(vue de l'ensemble du
  monde) à `15`(vue d'une commune)
- **Hauteur par défaut en pixels des affichages cartographiques -
  baz_map_height** : par défaut, la valeur est de 300px.
- **Adresse mail de l'expéditeur des modifications des fiches bazar -
  BAZ_ADRESSE_MAIL_ADMIN** :
- **Envoyer un mail aux administrateurs à chaque modification de fiche (true ou
  false) - BAZ_ENVOI_MAIL_ADMIN** :
- **Temps (s) entre deux rafraîchissements du cache pour vérifier les ajouts et
  modifications dans les requêtes JSON -
  baz_external_service[cache_time_to_check_changes]** :
- **Temps (s) entre deux rafraîchissements du cache pour vérifier les
  suppressions dans les requêtes JSON -
  baz_external_service[cache_time_to_check_deletion]** :
- **Temps (s) entre deux rafraîchissements du cache pour formulaires nécessaires
  aux requêtes JSON - baz_external_service[cache_time_to_refresh_forms]** :
- **Permettre la création de fiches même si le wiki est fermé en écriture (true
  ou false) - bazarIgnoreAcls** :

### Sécurité

- Prévenir si l'on quitte la page sans sauvegarder (true ou false) - use_alerte
- Demander une preuve de travail ALTCHA à tous sauf les admins avant chaque
  envoi de formulaire (true ou false, activé par défaut) - altcha
- État du wiki (running ou vide = standard, hibernate = lecture seule) -
  wiki_status

### Balises meta pour l'indexation web

- **Mots clés pour le référencement (séparés par des virgules, pas plus de
  20-30) - meta_keywords** : ce paramètre permet d'ajouter des mots-clés pour
  améliorer le référencement sur les moteurs de recherche. Les mots doivent être
  séparés par une virgule et il ne faut pas dépasser 20 à 30 mots.
- **Description du site en une phrase, pour le référencement (Attention : ne pas
  mettre de "." (point)) - meta_description** : La phrase rédigée sera utilisée
  par les moteurs de recherche pour la description succincte du site. Ne pas
  mettre de point à la fin de la phrase.
- **Empêcher les robots à indexer le wiki (Mettre
  'noindex,nofollow,max-image-preview:none,noarchive,noimageindex') -
  meta[robots]** : si le site wiki est utilisé, par exemple, en tant qu'intranet
  pour un groupe de personne bien défini, il est possible d'empêcher
  l'indexation du site sur les moteurs de recherche en précisant dans ce
  paramètre `noindex,nofollow,max-image-preview:none,noarchive,noimageindex`

## Sauvegardes

Il est possible de réaliser une sauvegarde complète ou partielle de votre
YesWiki en vous rendant dans la page
[`GererSauvegardes`](?GererSauvegardes ':ignore') de votre site (aussi
accessible en passant par [`GererSite`](?GererSite ':ignore') > `Sauvegardes`).

Comme les configurations de serveurs peuvent être très différentes d'un site à
l'autre, il est peut-être nécessaire de réaliser quelques réglages au préalable
pour que ça fonctionne. Par défaut la sauvegarde concerne tous les dossiers
standard du wiki. Les paramètres avancés permettent de personnaliser la liste
des dossiers à sauvegarder

### Paramètres avancés

**Fichiers supplémentaires** Pour ajouter des fichiers personnels (par exemple,
des fichiers photos) à la sauvegarde, il faut écrire le nom du dossier ou du
fichier à partir de la racine de son wiki //Exemples d'arborescence ://
/home/user/Web/image/2023 /home/user/Web/mon-dossier /home/user/Web/charte.pdf
Dans cet exemple d'arborescence, pour sauvegarder le dossier "2023", le dossier
"mon-dossier" et le fichier "charte.pdf" , il faut écrire : image/2023,
mon-dossier, charte.pdf **Fichiers exclus** Pour exclure des fichiers de la
sauvegarde, il faut écrire le nom du dossier ou du fichier à partir de la racine
de son wiki //Exemple d'arborescence :// /home/user/Web/tools Dans cet exemple
d'arborescence, pour exclure le dossier "tools" , il faut écrire : tools

### Télécharger une sauvegarde

Sur la page [`GererSauvegardes`](?GererSauvegardes ':ignore') , la liste des
sauvegardes est disponible au téléchargement. Pour une sauvegarde complète, le
dossier archive contient les fichiers et la base de données (fichier sql présent
dans le dossier private\backups )

### Résoudre les problèmes de sauvegarde

Quelques pistes si vous rencontrez des erreurs lors de la sauvegarde :

- **sauvegarde déjà en cours** Pendant une sauvegarde, le site est en lecture
  seule (`wiki_status` vaut `archiving`), et la sauvegarde tient un verrou, le
  fichier `cache/archiving.lock`. Si elle échoue, elle remet elle-même le site
  en ligne. Si le serveur l'arrête en route, son verrou est libéré avec son
  processus, et la requête ou le passage de la file qui suit remet le site en
  ligne, sans qu'il soit besoin d'ouvrir la page
  [`GererSauvegardes`](?GererSauvegardes ':ignore') : à la prochaine visite,
  ou au plus tard dans l'heure en mode `worker` quand personne ne visite le
  site (le worker relit l'état du site une fois par passage, et un passage dure
  jusqu'à une heure, `--time-limit=3600`). Le message « Une
  sauvegarde est déjà en cours : attendez qu'elle se termine avant d'en lancer
  une autre. » ne s'affiche donc que pendant qu'une sauvegarde tourne vraiment :
  attendez qu'elle se termine. Ne changez pas `wiki_status` à la main pendant ce
  temps : le site redeviendrait modifiable en pleine sauvegarde.

- **verrou de sauvegarde impossible à prendre** Si la sauvegarde refuse de
  démarrer avec le message « La sauvegarde ne peut pas démarrer : son verrou,
  cache/archiving.lock, n'a pas pu être pris. », vérifiez que le serveur web
  peut écrire dans le dossier `cache/` et dans ce fichier, et que le système de
  fichiers prend en charge les verrous de fichiers (certains partages réseau ne
  le font pas).

- **site en hibernation** Si lors de la sauvegarde, vous avec un message comme
  quoi le site est en "hibernation" :

1.  Vérifiez qu'aucune autre sauvegarde est en cours et que le site doit bien
    être sorti d'hibernation auprès de votre communauté
2.  Rendez-vous dans la page [`GererConfig`](?GererConfig ':ignore') de votre
    site (aussi accessible en passant par [`GererSite`](?GererSite ':ignore') >
    `Fichier de conf`).
3.  Rendez-vous dans la partie `Sécurité`
4.  Recherchez le paramètre `wiki_status` (état du wiki)
5.  pour ce paramètre, videz le champ puis sauvegardez en cliquant sur `Valider`
    en bas de la page
6.  revenir vérifier que le champ est vide (ou qu'il vaut bien `running`)
7.  revenir à la page [`GererSauvegardes`](?GererSauvegardes ':ignore') pour
    relancer votre sauvegarde

- **dossier de sauvegarde non accessible en écriture** Si lors de la sauvegarde,
  vous avec un message comme quoi "dossier de sauvegarde n'est pas accessible en
  écriture" :

Les sauvegardes sont toujours dans `private/backups`, il n'y a plus de réglage
pour en changer. Vérifiez donc que ce dossier existe et que l'environnement
`php` du site a le droit d'y écrire — et qu'il n'est pas accessible depuis
internet.

- **comment la sauvegarde s'exécute, et si elle échoue ou est arrêtée en
  route** Une sauvegarde ou une restauration passe par la file des traitements
  en arrière-plan, et apparaît sur la page **Traitements** comme les autres. Qui
  l'exécute selon le mode de traitement, ce qui se passe quand elle échoue et
  comment la relancer sont décrits dans
  [sauvegardes et restaurations](async.md#sauvegardes-et-restaurations).

- **mysqldump inaccessible** Pour réaliser des sauvegardes de votre site,
  YesWiki utilise l'utilitaire `mysqldump`.

Sur certains serveurs, cet `utilitaire` n'est pas accessible à `php` par défaut.
YesWiki utilise des méthodes alternatives pour contourner ce souci mais dans
certains cas, les méthodes alternatives ne suffisent pas. Essayer de voir si
vous pouvez rendre accessible `mysqldump` sur votre serveur.

- **dossier de sauvegarde accessible sur internet** Si votre dossier de
  sauvegarde est accessible sur internet, il ne sera pas possible de lancer la
  sauvegarde. Ceci est une restriction pour éviter les fuites de données depuis
  les fichiers de sauvegardes. Pour corriger ceci:

Vérifiez que le dossier `private/backups` n'est pas accessible depuis internet
avec votre configuration de serveur.

- si le dossier est un sous-dossier de votre site internet, vous devez
  configurer votre serveur pour restreindre l'accès :
- soit en créant un fichier `.htaccess` dans le dossier concerné et en mettant
  `DENY FROM ALL` dans ce fichier
- soit en configurant votre logiciel http (`apache`, `nginx`, ...) pour qu'il
  interdise l'accès internet à ce dossier

## Traitements en arrière-plan

Recherche, e-mails récapitulatifs, synchronisations, livraisons ActivityPub,
sauvegardes et ménage régulier passent par une file d'attente, que le wiki
traite en dehors de l'affichage des pages. La page **Traitements** de
l'administration (`?admin/jobs`, menu « Système ») dit ce qui attend, ce qui a
échoué et si quelque chose traite la file.

Le choix du mode de traitement, la lecture de cette page et ce qu'il faut faire
pour chacune de ses alertes sont décrits dans
[Traitements en arrière-plan](async.md).

## Stocker les fichiers dans un bucket S3

Par défaut, un wiki garde ses fichiers sur son propre disque et il n'y a rien à
configurer. Un wiki peut aussi confier ses **fichiers publics** (`custom/`,
`files/`, les vignettes de `cache/`) et ses **fichiers protégés**
(`private/files/`, `private/backups/`) à un stockage objet compatible S3 :
SeaweedFS, Garage, Scaleway, OVH, Wasabi, R2, B2 ou AWS. C'est ce qui permet de
faire tourner un wiki dans un conteneur sans volume de données, ou derrière
plusieurs serveurs web.

Ce qui **reste toujours local**, quelle que soit la configuration : la base
SQLite, l'index de recherche, le conteneur compilé, les templates compilés, les
verrous et `custom/extensions/`. Ce sont des fichiers que quelque chose d'autre
que YesWiki lit comme de vrais fichiers ; demander à les mettre dans un bucket
est **refusé au démarrage**, avec le chemin fautif dans le message.

### Configuration

Les identifiants se mettent dans `private/.env`, hors de la racine web. Une
variable réellement présente dans l'environnement l'emporte sur le fichier.

```ini
YESWIKI_STORAGE=s3                  # local (défaut) | s3
YESWIKI_S3_BUCKET=mon-wiki
YESWIKI_S3_REGION=fr-par
YESWIKI_S3_ENDPOINT=https://s3.fr-par.scw.cloud
YESWIKI_S3_KEY=...
YESWIKI_S3_SECRET=...
YESWIKI_S3_PREFIX=                  # seulement si plusieurs wikis partagent un bucket
YESWIKI_S3_PATH_STYLE=0             # 1 pour SeaweedFS et tout ce qui n'a pas d'adressage par sous-domaine
YESWIKI_S3_PUBLIC_URL=https://cdn.example/mon-wiki   # où les objets publics sont lisibles
```

`YESWIKI_S3_PUBLIC_URL` est obligatoire : les fichiers publics sont servis
**directement par le bucket ou le CDN**, sans passer par PHP. Les fichiers
protégés, eux, continuent d'être servis par le wiki derrière son contrôle
d'accès, et n'ont jamais d'URL.

Les deux clés que le wiki crée lui-même, celle qui signe les jetons
(`private/keys/signing.key`) et celle du bot guard
(`private/keys/bot-guard.key`), peuvent aussi venir de l'environnement.
Quand plusieurs serveurs servent un même wiki, c'est le moyen sûr de leur
donner la même clé :

```ini
YESWIKI_SIGNING_KEY=...             # 64 caractères hexadécimaux, par exemple `openssl rand -hex 32`
YESWIKI_BOT_GUARD_KEY=...
```

Sans elles, la première requête crée chaque clé, et une seule création
l'emporte même si plusieurs serveurs démarrent en même temps. Changer une
de ces clés invalide les jetons et les formulaires déjà affichés.

Avec `YESWIKI_REPLICATED=1` et le stockage protégé sur le disque local, le
wiki refuse de démarrer tant que ces deux variables ne sont pas posées :
chaque serveur créerait sa propre clé dans son `private/keys/`, et celui qui
ne reconnaît pas la signature d'un autre traiterait la personne connectée en
visiteur anonyme. Avec le stockage protégé sur S3, les serveurs lisent tous la
clé du bucket et les variables restent facultatives. Le chart Helm les fournit
déjà.

Le bucket doit exister avant la première écriture (sauf sur SeaweedFS, qui le
crée tout seul, et sauf si `core:install` l'a créé, voir plus bas), et sa
politique doit autoriser la lecture anonyme des préfixes publics **et elle
seule** :

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Effect": "Allow",
      "Principal": "*",
      "Action": "s3:GetObject",
      "Resource": [
        "arn:aws:s3:::mon-wiki/custom/*",
        "arn:aws:s3:::mon-wiki/files/*",
        "arn:aws:s3:::mon-wiki/cache/*"
      ]
    }
  ]
}
```

### Créer le bucket d'un wiki à l'installation

`core:install` sait créer le bucket d'un wiki et écrire ses identifiants au bon
endroit, ce qui est ce dont une ferme a besoin : **un bucket par wiki**, pour que
l'isolation tienne à la frontière du bucket plutôt qu'à une politique IAM que
personne ne relit.

```bash
S3_ADMIN_KEY=… S3_ADMIN_SECRET=… \
./yeswicli core:install --no-interaction \
  --driver=sqlite --base-url="https://mon-wiki.example/?" --admin-password=… \
  --storage=s3 --s3-bucket=mon-wiki \
  --s3-endpoint=https://s3.fr-par.scw.cloud --s3-region=fr-par \
  --s3-key=… --s3-secret=… \
  --s3-public-url=https://cdn.example/mon-wiki
```

`S3_ADMIN_KEY` crée le bucket ; c'est une clé qui a le droit de créer des
buckets, elle n'est lue que pendant cette commande et **n'est écrite nulle
part**. `--s3-key` est la clé que le wiki garde, et elle devrait être limitée à
son propre bucket. Sans clé d'administration, c'est la clé du wiki qui crée le
bucket, ce qui suppose qu'elle en a le droit.

Ce que la commande vérifie, dans cet ordre :

- le nom est bien un nom de bucket, avant toute connexion ;
- si le bucket contient déjà des fichiers, elle **refuse** : quelque chose s'en
  sert déjà, et deux wikis dans un bucket sont deux wikis qui se lisent l'un
  l'autre. `--reuse-bucket` passe outre, ce qui est le cas quand on restaure un
  wiki dans le bucket qu'il avait déjà ;
- elle écrit puis relit un objet avec la clé du wiki, pour qu'une clé qui ne
  fonctionne pas se voie maintenant et pas au premier envoi de fichier ;
- si cette clé voit d'autres buckets, elle le **signale** : un wiki compromis
  emmène alors les autres avec lui. Créer une clé limitée à un bucket ne se fait
  pas par l'API S3 — c'est IAM chez AWS, `mc admin` chez MinIO, le fichier
  d'identités chez SeaweedFS — donc c'est à vous de la créer, et YesWiki se
  contente de vous dire quand vous ne l'avez pas fait.

Les identifiants sont écrits dans `private/.env` en `0600`.

### CORS : sans ça, les polices disparaissent

Une police servie depuis un autre domaine que la page est une requête
**cross-origin**. Si le bucket ne renvoie pas `Access-Control-Allow-Origin`, le
navigateur refuse la police **sans rien dire** et la page retombe sur une police
système. Il faut donc autoriser au moins `GET` depuis l'adresse du wiki :

```json
[
  {
    "AllowedOrigins": ["https://mon-wiki.example"],
    "AllowedMethods": ["GET"],
    "AllowedHeaders": ["*"],
    "MaxAgeSeconds": 3600
  }
]
```

### Déplacer un wiki existant

Configurer le bucket ne déplace rien : c'est la commande qui le fait, et c'est
vous qui choisissez le moment.

```bash
./yeswicli storage:sync --dry-run    # ce qui serait copié, sans rien écrire
./yeswicli storage:sync              # les fichiers publics et protégés
./yeswicli storage:sync --with-backups
```

Les sauvegardes suivent : elles sont écrites dans `private/backups`, qui est un
chemin protégé, donc dans le bucket quand il y en a un. Le wiki les sert
lui-même, derrière son contrôle d'accès — elles n'ont jamais d'URL.

Ce qui reste local pendant une sauvegarde : le fichier de progression que la
page interroge pendant que la commande travaille (`cache/archive/`), et le zip
en cours de fabrication, envoyé dans le bucket une fois refermé.

La commande est **relançable** : un objet déjà présent à la même taille est
laissé tel quel. Les sauvegardes sont hors du lot par défaut, parce qu'elles
sont en général le plus gros de ce qu'un wiki possède et le moins urgent à
déplacer.

## Avec Docker

Chaque version publiée a son image, `ghcr.io/yeswiki/yeswiki` (et
`docker.io/yeswiki/yeswiki`), pour amd64 et arm64, avec les étiquettes
`5.1.2`, `5.1` et `latest`. Elle contient le binaire de la version et rien
d'autre : elle tourne sous l'utilisateur 10001, avec un système de fichiers en
lecture seule, et n'écrit que dans `/srv/wiki` (le dossier du wiki, à mettre
dans un volume) et `/tmp`.

`deploy/compose/` contient un `compose.yaml` qui fait tourner un wiki et sa
base MariaDB sur une machine. Au premier démarrage, le conteneur installe le
wiki avec les valeurs de son `.env` ; à chaque démarrage, il le migre vers la
version de l'image avant de le servir. Le `README.md` de ce dossier dit comment
le mettre à jour et vérifier la signature d'une image.

## Exporter un site statique

`site:export` écrit dans un dossier ce qu'un visiteur non connecté lit du wiki :
les pages et les fiches publiques, avec leur thème et leurs fichiers. N'importe
quel serveur web peut servir ce dossier.

```bash
./yeswicli site:export /srv/mon-site --url https://www.exemple.org
```

Le site exporté vit seul. Il ne contient aucun lien vers le wiki, et vous pouvez
couper le wiki sans rien casser. La commande demande PHP 8.4.

Relancez-la sur le même dossier pour le mettre à jour. Elle n'écrit que ce qui a
changé et retire les pages supprimées ou devenues privées. Elle refuse un dossier
qui contient autre chose qu'un export. Si une page ne s'affiche pas, la commande
la nomme, garde sa dernière version et rend un code de sortie non nul.

### L'adresse publique

`--url` est l'adresse où le site sera servi. Les flux RSS, `sitemap.xml`, les liens
canoniques et les QR codes ont besoin d'elle. Sans `--url`, ils manquent et la
commande le dit.

### Ce que le site garde

- Les langues. La langue par défaut du wiki est à la racine, les autres dans `/en/`,
  `/es/`, etc. Seules celles de `other_languages` sont exportées.
- Les mots-clés. Chacun a sa page dans `/keywords/`, avec les contenus publics qui le
  portent.
- Les flux RSS. `feed.xml` donne les derniers changements, `feeds/form-3.xml` les
  fiches du formulaire 3. Ils ne nomment pas les auteurs.
- Les listes de fiches. Les filtres, la recherche dans la liste, le tri et la
  pagination marchent dans le navigateur. Les cartes et les calendriers suivent les
  filtres et ouvrent leurs fiches.

Un site statique ne calcule rien. Une liste limitée aux événements à venir montre
ceux qui l'étaient le jour de l'export. Relancez la commande chaque nuit si vous en
avez.

### Ce que le site perd

La connexion, les formulaires, les commentaires, les réactions, l'export PDF, la
recherche dans tout le wiki et les exports CSV, JSON et iCal disparaissent, avec
leurs boutons. Une page qui ne contient qu'un formulaire n'est pas exportée, et la
commande en donne la liste. Un lien vers une page privée devient du texte.

Si un auteur a écrit l'adresse du wiki dans son texte, l'export la remplace par
celle du site quand la page y est. Sinon il la laisse et vous la signale.

### Servir le dossier

Le serveur doit répondre `index.html` pour un dossier et `404.html` pour une page
absente. Les anciennes adresses, comme `/?MaPage`, mènent à la page exportée.

## Derrière un proxy, et sur plusieurs serveurs

### Le proxy qui termine le HTTPS

Quand un proxy (un ingress Kubernetes, Traefik, un répartiteur de charge)
reçoit le HTTPS et transmet la requête en HTTP, le wiki ne voit que le proxy.
Pour qu'il construise des adresses en `https://` et note l'adresse du vrai
visiteur dans le Journal, dites-lui quel proxy croire :

```ini
TRUSTED_PROXIES=10.0.0.0/8,192.168.0.0/16   # ou REMOTE_ADDR : celui qui se connecte, ce qui convient dans un cluster
TRUSTED_HEADERS=X-Forwarded-For,X-Forwarded-Proto,X-Forwarded-Host,X-Forwarded-Port   # la valeur par défaut
```

Ces réglages se mettent dans `private/.env` ou dans l'environnement du serveur
(`TRUSTED_PROXIES`, `TRUSTED_HEADERS`). Sans eux, les en-têtes `X-Forwarded-*` sont ignorés : un
visiteur ne peut pas se faire passer pour une autre adresse.

### Plusieurs serveurs pour un même wiki

`YESWIKI_REPLICATED=1` dit au wiki qu'il tourne sur plusieurs serveurs à la
fois. Il refuse alors de démarrer sans `base_url`, plutôt que de déduire son
adresse de la première requête reçue, et il refuse SQLite, qui est un fichier
sur une seule machine.

Un worker PHP n'ouvre sa connexion à la base que pour servir une requête,
et la rend avant d'attendre la suivante, sauf si un verrou ou une
transaction en a encore besoin. Le consommateur de la file de fond s'arrête
quand sa file est vide et repart une minute plus tard. Un wiki que personne
ne visite ne tient donc aucune connexion, ce qui compte dans une ferme de
centaines de wikis. `YESWIKI_DB_KEEP_CONNECTION=1` garde la connexion de
chaque worker ouverte, comme avant.

Au plus fort de la charge, chaque worker occupé tient une connexion. Sans
`YESWIKI_WORKERS`, le binaire en démarre deux par processeur de la machine,
même dans un conteneur limité à moins : trois serveurs sur une machine de 32
cœurs peuvent ouvrir 192 connexions, au-delà des 151 que MariaDB accepte par
défaut. Fixez `YESWIKI_WORKERS` (le chart Helm met `4`) et comptez, pour
`max_connections`, les workers de chaque serveur plus un pour son
consommateur de la file de fond, avec un serveur de plus pendant un
déploiement.

### Les sondes

Deux adresses répondent sans session, sans passe de la file de fond et sans
rien écrire au Journal :

- `/healthz` répond `ok` tant que PHP répond, même base arrêtée. C'est la
  sonde de vie : une bascule de base de données ne doit redémarrer aucun
  serveur.
- `/readyz` vérifie la base et le stockage, et répond `200` ou `503` avec le
  détail en JSON (`{"ready":false,"checks":{"database":"failed",...}}`). La
  raison exacte d'un échec va dans le journal d'erreurs du serveur, pas dans
  la réponse. Sur un wiki répliqué, elle compare aussi les migrations livrées
  avec celles que la base a reçues (`"migrations"`) : `behind` (la base n'a
  pas encore reçu les migrations de cette version) rend le serveur non prêt,
  `ahead` (une version plus récente a déjà migré la base) le laisse prêt.
  Elle vérifie enfin que le serveur démarrerait (`"configuration"`) : sans
  `base_url`, sur SQLite, ou sans les deux clés quand le stockage protégé est
  sur le disque, le wiki refuse de démarrer, et `/readyz` répond `503` au
  lieu de laisser le répartiteur lui envoyer des visiteurs.

### Mettre à jour un wiki répliqué

Sur un wiki répliqué, ni l'écran de mise à jour ni la première requête après
une arrivée depuis Doryphore ne lancent les migrations. Une mise à jour se
déroule en deux temps :

1. un Job lance `./yeswicli migrate` avec la nouvelle image. Deux `migrate`
   lancés en même temps passent l'un après l'autre, et la commande sort en
   erreur si une migration a échoué ;
2. puis on déploie la nouvelle image.

Tant que le code d'un serveur et la base ne sont pas d'accord, ce serveur
refuse toute écriture (un formulaire envoyé, un lien signé qui modifie
quelque chose) avec un `503` et `Retry-After: 10`, et continue de servir les
pages en lecture. Un ancien serveur dont la base a déjà été migrée se vide
donc doucement pendant le déploiement. Ce refus est normal pendant quelques
secondes à chaque mise à jour, et le Journal n'en garde aucune trace.

### Un cache partagé devant le wiki

`http_cache_ttl` (en secondes, `0` par défaut) laisse un cache partagé, un
CDN ou un Varnish garder les pages vues par un lecteur anonyme. Une page
n'est jamais déclarée publique quand elle est à quelqu'un : un lecteur
connecté, un formulaire qui porte un jeton, un message affiché après un
enregistrement. Le wiki répond alors `private, no-store`.

Une page publique annonce `Vary: Cookie` et, quand la langue a été choisie
d'après le navigateur, `Vary: Accept-Language`. Un cache qui ne respecte pas
`Vary` servirait la page d'une langue à un lecteur d'une autre : dans ce cas,
donnez une adresse par langue (`?lang=en`).

Rien ne purge le cache quand une page change : sa durée est ce qui borne
une page périmée. Pour un CDN qui offre une API de purge, le wiki émet
l'événement `cache.stale` à chaque page ou fiche enregistrée ou supprimée,
avec ses adresses (`tag` et `urls`). Une extension peut l'écouter et appeler
cette API. Les listes qui montrent la fiche n'en font pas partie.
