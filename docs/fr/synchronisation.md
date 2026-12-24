# Synchroniser le wiki avec un dossier

Vous pouvez écrire vos pages et vos fiches dans un éditeur Markdown, sur votre ordinateur. Le wiki
est un serveur WebDAV : un logiciel de synchronisation en copie le contenu dans un dossier, puis
renvoie vos modifications.

## Créer un mot de passe d'application

Les plugins Obsidian et Joplin s'en chargent : passez directement à [Avec Obsidian](#avec-obsidian) ou
[Avec Joplin](#avec-joplin).

1. Connectez-vous et ouvrez **Mots de passe d'application** dans votre compte
   (`?user/app-passwords`).
2. Donnez le nom de l'application, puis cliquez sur **Créer un mot de passe**.
3. Copiez le mot de passe : il ne sera plus affiché.

L'écran donne aussi l'adresse à recopier, qui finit par `/api/dav/`, et votre nom. Le mot de passe
de votre compte est refusé ici. Si vous perdez l'ordinateur, retirez le mot de passe de cet écran.

## Ce que contient le dossier

- `pages/` contient les pages, un fichier `.md` chacune.
- Chaque formulaire a son dossier, avec un fichier par fiche.
- `files/` contient les images et les documents joints aux pages.

Vous ne voyez que ce que vous avez le droit de lire, et vous ne modifiez que ce que vous avez le
droit de modifier.

Une fiche ressemble à ceci : les champs en haut, le texte long en dessous.

```markdown
---
bf_titre: "Atelier compost"
bf_date_debut_evenement: 2027-03-14
bf_ville: Lyon
---
Venez avec vos épluchures.
```

- Une ligne effacée laisse le champ comme il était. Pour vider un champ, gardez son nom et
  effacez sa valeur.
- Les champs carte, horaires et mot de passe n'apparaissent pas. Ils restent intacts dans le
  wiki.
- Le wiki refuse le fichier et dit pourquoi si un champ obligatoire est vide, ou si une valeur ne va
  pas : date, nombre, courriel, lien, choix absent de la liste, texte trop long. La fiche reste comme
  elle était sur le wiki, et votre fichier garde votre texte : corrigez-le, il repart.
- Une date s'écrit `2027-01-31`. Pour une liste, le nom affiché convient aussi bien que la clé.
- Une propriété que le formulaire ne connaît pas est gardée dans le fichier, sans apparaître sur
  la fiche.

### Les champs image et fichier

Le champ contient le nom d'un fichier du dossier `files/` : `imagebf_image: "[[photo.png]]"`. Déposez
l'image dans `files/`, puis écrivez son nom dans le champ. Une adresse web convient aussi.

- Si l'image est obligatoire, elle doit arriver avant la fiche. Les plugins s'en chargent.
- La mise à jour vers Ectoplasme met aussi dans `files/` les images et les documents des anciennes
  fiches. Elles prennent les droits de lecture de leur fiche. Quand un fichier manque sur le serveur ou
  que le champ a ses propres droits de lecture, le champ montre l'ancien nom : laissez-le tel quel.
- Les images et les documents apportés par un import (RSS, CSV ou autre wiki) arrivent aussi dans
  `files/`.
- Changer l'image d'une fiche ne supprime pas l'ancienne de `files/`.

## Les images et les fichiers joints

Déposez l'image dans `files/`, puis écrivez `![](../files/photo.png)` ou `![[photo.png]]` dans la
page. La page peut partir avant son image : le wiki fait le lien quand l'image arrive.

- Une image envoyée n'est visible que de vous. Dès qu'une de vos pages l'affiche, les personnes qui
  lisent cette page la voient aussi.
- Seules la personne qui a envoyé un fichier et l'administration du wiki peuvent le remplacer, le
  renommer ou le supprimer. Le renommer ne casse pas les pages qui l'affichent.
- Remplacer un fichier efface l'ancien : l'historique du wiki ne garde que les textes.
- Les plugins Obsidian et Joplin préparent les nouvelles images comme les formulaires du wiki, avec ses
  réglages `image-upload-…` : en WebP et réduites à 1920 pixels au plus, sauf choix contraire. Un autre
  logiciel de synchronisation les envoie telles quelles.
- Le wiki refuse les mêmes types et les mêmes tailles de fichier que son formulaire d'envoi.

## Ce qu'il faut savoir

- Renommer un fichier par un vrai renommage garde l'adresse et l'historique de la page. Certains
  logiciels suppriment le fichier et en créent un autre : cela crée une nouvelle page.
- Supprimer un fichier met la page à la corbeille. Il faut en être propriétaire ou administrer le
  wiki.
- `[[Une page]]` devient un lien du wiki.
- Vos enregistrements successifs, pendant dix minutes, ne font qu'une version dans l'historique.
- Les dossiers ne se créent pas depuis l'éditeur.
- Le Finder de macOS et l'explorateur de Windows ne conviennent pas pour écrire : passez par un
  logiciel de synchronisation.

## Avec Obsidian

[Obsidian](https://obsidian.md) est gratuit, mais n'est pas un logiciel libre. Le plugin **YesWiki**
copie le wiki dans un coffre, échange les changements et affiche les pages comme sur le wiki. Il
n'est pas encore dans la liste d'Obsidian :

1. Copiez `main.js`, `manifest.json` et `styles.css` dans `.obsidian/plugins/yeswiki/` de votre
   coffre.
2. Activez **YesWiki** dans les modules complémentaires.
3. Une fenêtre s'ouvre : entrez l'adresse du wiki, votre nom et votre mot de passe, puis cliquez sur
   **Relier**.

Le plugin crée les dossiers et copie les pages, les fiches, les images et le style. Dans un coffre
qui contient déjà vos notes, il met le wiki dans un dossier à part et n'envoie rien d'autre.

Votre mot de passe n'est pas gardé. Le wiki crée un mot de passe d'application nommé « Obsidian »,
à retirer quand vous voulez depuis votre compte. Si votre compte passe par un autre service, créez
vous-même un mot de passe d'application et entrez-le dans la fenêtre.

Ensuite, l'échange se fait seul : au démarrage, toutes les cinq minutes et peu après chaque
changement. Le bouton **Synchroniser avec le wiki**, dans la barre de gauche, le lance tout de suite.

- Si une page a changé des deux côtés, la note prend la version du wiki. La vôtre est gardée à côté
  des dossiers, avec « ma version » dans son nom.
- Si vous supprimez une note, Obsidian demande s'il faut mettre la page à la corbeille du wiki.
- Quand le wiki refuse un fichier, le plugin dit pourquoi.

Pour ajouter une fiche, lancez la commande **Nouvelle fiche** ou son bouton dans la barre de gauche.
Choisissez le formulaire et remplissez ses champs : les obligatoires ont une étoile, et les listes
proposent leurs choix. Si le wiki refuse une valeur, la fenêtre reste ouverte et dit pourquoi. Sans
réseau, la fiche attend dans le coffre et part au prochain échange.

Pour un champ image ou fichier, choisissez un fichier de votre ordinateur : il part avec la fiche. Un
formulaire qui oblige à placer un point sur une carte ne se remplit que sur le wiki.

Les champs d'une fiche se corrigent ensuite dans le cadre **Propriétés** de la note.

Les images collées vont dans `files/`. Si le wiki est dans un dossier à part, déplacez-les dans le
dossier `files` de celui-ci : ailleurs, elles ne sont pas envoyées.

À l'échange suivant, `photo.png` devient `photo.webp` dans le coffre, et vos notes suivent. L'original
va dans la corbeille de votre ordinateur. Une image déjà sur le wiki garde son format.

Si vous utilisiez **Sync Engine** pour ce wiki, désactivez-le : le plugin le remplace.

## Avec Joplin

[Joplin](https://joplinapp.org) est libre. Il range ses notes à sa façon, donc le plugin **YesWiki**
pour Joplin fait lui-même l'échange avec le wiki :

1. Dans **Outils > Options > Plugins**, installez le fichier `yeswiki.jpl`.
2. Une fenêtre s'ouvre : entrez l'adresse du wiki, votre nom et votre mot de passe, puis cliquez sur
   **Relier**.

Comme avec Obsidian, votre mot de passe n'est pas gardé. Le carnet **Wiki** se remplit, et ses notes
s'affichent comme sur le wiki. Ensuite, l'échange part quand vous lancez **Outils > Synchroniser avec
le wiki**. Si une page a changé des
deux côtés, la note prend la version du wiki et la vôtre est gardée à côté.

Pour ajouter une fiche, lancez **Outils > Nouvelle fiche du wiki** : la fenêtre est la même que dans
Obsidian.

Une image ajoutée à une note part avec elle, et la note garde l'original. Une image redimensionnée dans Joplin n'est pas envoyée,
le wiki ne pourrait pas la lire. Supprimer une image dans Joplin ne la supprime pas du wiki.

Le bouton **Synchroniser** de Joplin ne concerne pas le wiki. Écrivez dans l'éditeur Markdown plutôt
que dans l'éditeur de texte riche.

## Avec VSCodium

[VSCodium](https://vscodium.com) est libre. Il ouvre un dossier que rclone tient à jour, voir plus
bas. L'extension **YesWiki** affiche les pages comme sur le wiki dans l'aperçu Markdown :

1. Dans **Extensions**, menu **…**, choisissez **Installer depuis un fichier VSIX** et prenez
   `yeswiki.vsix`.
2. Ouvrez le dossier, puis lancez la commande **YesWiki : Relier ce dossier à un wiki**.
3. Lancez **YesWiki : Se connecter au wiki** pour afficher aussi les listes de fiches.
4. Ouvrez une page et son aperçu avec `Ctrl+Maj+V`.

Pendant que vous écrivez, `{{` propose les composants de votre wiki, `{.` les classes et `:::` les encadrés.

## Ce que montrent les plugins

Les plugins YesWiki pour Obsidian, Joplin et VSCodium affichent la même chose :

- Les sections, colonnes, encadrés, onglets et boutons sont dessinés sur place.
- Les actions qui lisent le wiki, comme `{{entrylist}}`, `{{include}}` ou `{{recentchanges}}`, lui
  sont demandées avec votre mot de passe d'application. Vous voyez donc ce que vous avez le droit
  de lire. Le plugin garde la dernière réponse, qui s'affiche aussi sans réseau.
- Les cartes géographiques, le calendrier, les formulaires et les actions d'administration ne
  marchent que sur le wiki. Un cadre avec leurs paramètres les remplace.

Les filtres et la recherche d'une liste ne marchent que sur le wiki.

Les images viennent de votre copie du dossier `files/`, même celles qui demandent une connexion et
même sans réseau. L'image de fond d'une section fait exception : elle est lue sur le wiki, donc il
faut le réseau et une image publique.

## Avec rclone

[rclone](https://rclone.org) est libre et marche avec n'importe quel éditeur. Remplacez l'adresse,
le nom et le mot de passe :

```sh
rclone config create wiki webdav url=https://exemple.org/api/dav vendor=owncloud user=VotreNom pass=le-mot-de-passe
```

Gardez `vendor=owncloud` : c'est ce qui permet à rclone de voir une correction qui ne change pas la
taille du fichier. La première fois, ajoutez `--resync` à cette commande :

```sh
rclone bisync wiki: ~/MonWiki --compare size,checksum --conflict-resolve none --suffix-keep-extension --resilient --recover
```

Si une page a changé des deux côtés, elle garde la version du wiki. Les deux versions sont à côté,
en `.conflict1.md` et `.conflict2.md` : reportez ce qui manque, puis supprimez-les.

## Pour l'hébergement

- L'adresse `/api/dav/` doit arriver à `index.php`, avec les méthodes `PROPFIND`, `PUT`, `MOVE`,
  `COPY` et `DELETE`.
- Un wiki placé derrière une authentification HTTP Basic du serveur web ne peut pas être
  synchronisé : les deux se servent du même en-tête.
