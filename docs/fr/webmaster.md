# Installer un YesWiki

::: info
**Si vous avez déjà un yeswiki en ligne**, passez directement à la section
[prise en main](prise-en-main.md)
:::

::: info
**Si vous n'avez pas d'hébergement web**, ni les connaissances techniques
pour installer vous même YesWiki, vous pouvez aussi héberger votre wiki chez un
hébergeur libre de confiance, comme
[la ferme de l'association YesWiki](https://ferme.yeswiki.net), ou un collectif
membre des [chatons](https://chatons.org).
:::

## Installation

### Installer son wiki par FTP

#### Pré-requis

- Vous avez téléchargé la dernière version de YesWiki sur le site
  [yeswiki.net](https://yeswiki.net/?PageCreer)
- Vous disposez d'un espace d'hébergement :
  - avec `PHP` 8.3 ou plus récent
  - une base de données `MariaDB` > 10.2 ou `MySQL` >= 8.0 (⚠️ il faut une
    version qui supporte JSON), `PostgreSQL` 12 ou plus récent, ou `SQLite`
    (un simple fichier, rien à installer)
  - des droits d'accès à l'hébergement (codes FTP et base de données)
  - un logiciel sur votre ordinateur pour faire du FTP (le client FTP libre
    [FileZilla](https://filezilla-project.org/) par exemple)

**Suppléments d'information :**

- [Voir les instructions spécifiques pour l'installation sur les hébergements Free.fr](https://yeswiki.net/?DocumentationInstallationFree)
- Vérifiez la présence des extensions PHP demandées. Celles qui manquent le plus
  souvent sur un hébergement mutualisé sont `gd` et `zip` (et `intl`, qui est
  facultative mais améliore la recherche). Il faut aussi
  l'extension de votre base de données : `pdo_mysql`, `pdo_pgsql` ou
  `pdo_sqlite`. La liste complète est dans le fichier `INSTALL.md`, et la liste
  de référence dans `composer.json`.
- Les extensions peuvent nécessiter des librairies supplémentaires. Vérifiez le
  contenu du fichier README.md de chacune (ex.:
  [ferme](https://github.com/YesWiki/yeswiki-extension-ferme/blob/doryphore/README.md),
  [lms](https://github.com/YesWiki/yeswiki-extension-lms/blob/doryphore/README.md)).

#### Préparation

- Décompressez le fichier téléchargé sur votre disque dur et renommez-le à votre
  convenance (par exemple monYeswiki)
- Si elle n'existe pas déjà, créez une base de données vide sur votre espace
  d'hébergement (par exemple mabase).
- Le plus souvent, il vous faudra créer un utilisateur pour cette base de donnée
  avec un identifiant et un mot de passe (par exemple identifiant = moi, mot de
  passe = oups)
- Dans la mesure du possible, évitez les identifiants avec "tiret" (genre
  moi-moi) car cela crée parfois une erreur lors de l'installation
- Notez le nom de votre base de données et les identifiants et mot de passe
  d'accès à celle-ci.

#### Téléversement par FTP

- Connectez-vous à votre espace personnel par FTP (filezilla par exemple)
- Glissez et déposez votre dossier local (monYeswiki) sur votre espace personnel
- Sur certains hébergements, il faut attribuer des droits d'accès en écriture au
  dossier principal du wiki (monYeswiki) : mettre les droits d'accès en écriture
  pour tous (chmod 777), en faisant clic droit sur le dossier puis "droits
  d'accès au dossier" dans filezilla)
- Pour éviter des erreurs futures lors de l'insertion d'images dans le wiki par
  exemple, il peut être judicieux d'attribuer dores et déjà au dossier "Cache"
  et "File" des droits d'accès en écriture pour tous (777)
- Fermez le client Ftp. Nous allons pouvoir configurer le yeswiki.

<iframe sandbox="allow-same-origin allow-scripts" src="https://videos.yeswiki.net/videos/embed/70cb02cf-606e-417d-8458-f1f265c0d3c8" allowfullscreen="" tc-textcontent="true" data-tc-id="w-0.010567584623263016" width="100%" height="315" frameborder="0"></iframe>

#### Paramétrage du YesWiki

- Ouvrez votre navigateur et tapez l'url de votre site perso jusqu'au répertoire
  créé.
- Une page de configuration s'ouvre.
- Renseignez le nom de votre serveur MySQL (donné par votre hébergeur, en
  général c'est "localhost")
- Renseignez le nom de votre base de données MySQL (dans notre exemple : mabase)
- Renseignez le nom d'utilisateur et le mot de passe de votre base de données
  MySQL (dans notre exemple : moi et oups)
- Renseignez le préfixe des tables : par défaut yeswiki\_ (vous pouvez laisser
  comme cela)
- Modifiez le nom de votre YesWiki (cela deviendra le titre de votre wiki
  affiché en grand en haut du site... modifiable par après si nécessaire - ne
  pas mettre de caractères spéciaux html, typiquement "&Eacute", "&Egrave"; )
- Renseignez la page d'accueil de votre YesWiki. Ceci doit être un
  [NomWiki](https://yeswiki.net/?NomWiki). : par défaut
  [PagePrincipale](https://yeswiki.net/?PagePrincipale) (vous pouvez laisser
  comme cela)
- Renseignez les champs mots-clés et description si vous le souhaitez (si vous
  laissez vide, cela ne posera pas de problème)
- Renseignez les champs (Administrateur, Mot de passe, Confirmation du mot de
  passe et Adresse e-mail) afin de créer un compte administrateur pour gérer
  votre wiki
- Les pages par défaut de YesWiki nécessitent du code html pour fonctionner
  **cocher la case "Autoriser l'insertion de HTML brut."**. Vous pourrez alors
  plus facilement intégrer des widgets HTML.

Les tables MySQL sont automatiquement créées.  
Si tout a bien fonctionné, vous en avez confirmation.  
Le fichier de configuration est écrit. C'est terminé.

<iframe sandbox="allow-same-origin allow-scripts" src="https://videos.yeswiki.net/videos/embed/30cc117a-db65-4539-8547-749f52008212" allowfullscreen="" tc-textcontent="true" data-tc-id="w-0.9930878636773818" width="100%" height="315" frameborder="0"></iframe>

### Autres méthodes d'installation

Si vous souhaitez installer avec Docker ou avoir des informations plus
techniques, rendez-vous dans la
[rubrique Développement](dev.md#installer-yeswiki-dans-un-environnement-de-développement-local).

## Sécuriser YesWiki

### Empêcher l'indexation de son wiki

Il faut agir sur le fichier robot.txt qui se trouve à la racine de votre wiki.

Editez ce fichier et remplacez  
`User-agent: \*` par  
`User-Agent: \*     Disallow: /`

ATTENTION - Pour une efficacité réelle (étant donné que google ne respecte plus
trop le robot.txt, il convient de donner la valeur `noindex, nofollow` au
réglage `meta[robots]` dans la page de configuration.

Vous pouvez aussi réaliser cette opération via l'onglet fichier de conf de la
page gestion du site de votre wiki (Balises meta pour l'indexation web).

### Protéger le dossier private

Il existe un dossier `private` pouvant contenir des backups et **des fichiers ne
devant pas être accessible depuis une adresse url publique**.  
Par défaut, si votre hébergement ou serveur web utilise Apache et autorise les
fichiers `.htaccess`, ce dossier est déjà protégé.  
Si vous utilisez Apache mais que votre dossier `private` est tout de même
accessible, il vous faudrait rajouter la directive `AllowOverride All` dans
votre configuration par default d'Apache.

Pour des serveurs nginx, il va falloir rajouter une ligne dans la configuration
de votre site:

```nginx
location ~* /(.*/)?private/ {
    deny all;
    return 403;
}
```

::: warning
Attention : tous les dossiers `private` n'importe où dans l'arborescence
seront inaccessibles publiquement.
:::

### Protéger le dossier files

Le dossier `files` contient les fichiers déposés par les visiteurs. Le serveur
web ne doit jamais les servir comme des pages du wiki, sinon un fichier piégé
pourrait exécuter du JavaScript dans le navigateur d'un administrateur.

Sous Apache, YesWiki écrit un fichier `files/.htaccess` à l'installation ou à la
mise à jour. Il faut que la configuration d'Apache l'autorise (`AllowOverride
All`). Activez aussi le module `mod_headers`, qui bloque les scripts des images
SVG.

Le binaire de YesWiki et l'image Docker contiennent déjà ces règles. Si vous
avez écrit votre propre configuration nginx, ajoutez ce bloc avant les autres
blocs `location` qui utilisent une expression régulière :

```nginx
location ~* ^/files/.*\.svg$ {
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox" always;
}

location ~ ^/files/.*_$ {
    types { }
    default_type application/octet-stream;
    add_header X-Content-Type-Options "nosniff" always;
}
```

### Mettre une herse sur son wiki

Il est parfois nécessaire de protéger l'accès de tout un wiki (par exemple pour
transformer tout un wiki en intranet). En bref, lors de l'accès au wiki protégé,
un pop-up s'ouvre et demande les login et mot de passe. Une fois cette porte
franchie, vous êtes sur un wiki que vous pouvez laisser en écriture ouverte à
tous. Ce qui facilite considérablement la contribution de chacun.

La procédure pour placer une herse n'est pas propre à Yeswiki et dépend de votre
serveur. Voici une ressource pour en savoir plus :
<https://ouvaton.coop/proteger-un-repertoire-par-htaccess-et-htpasswd/>

## Personnaliser YesWiki

### Ajouter les extensions

YesWiki peut s'enrichir en fonctionnalités en activant des extensions. Pour
chaque extension, une documentation est proposée. Les extensions s'activent via
la page gestion du site (onglet mise à jour / extensions) accessible via la roue
crantée. Il faut être connecté et membre du groupe admin pour pouvoir agir sur
cette page.

Cette interface d'administration permet :

- d'installer des extensions
- de mettre à jour des extensions si une nouvelle version est disponible
- de désinstaller des extensions

### Appeler des actions depuis un gabarit

Un squelette ou un gabarit Twig accepte la syntaxe des actions des pages, comme
`{{button text="Ok"}}`. Voir [Les actions dans les gabarits](actions-dans-les-gabarits.md).

### Où est la configuration

Un wiki n'a plus de fichier de configuration. Ses réglages sont à deux endroits :

- **les réglages de l'hébergeur** (base de données, `base_url`, `rewrite_mode`,
  envoi des mails et ses secrets, extensions, proxys de confiance…) sont dans
  `private/.env`, une ligne `NOM='valeur'` par réglage, ou dans les variables
  d'environnement du serveur ;
- **les réglages du wiki** (titre, langue, thème, droits par défaut…) sont dans
  sa base de données, et se changent depuis la page de configuration
  (`{{editconfig}}`).

Une variable d'environnement, ou une ligne de `private/.env`, l'emporte sur la
base de données, quel que soit le réglage. Le champ correspondant apparaît alors
en lecture seule dans la page de configuration, marqué « défini par
l'environnement », sans sa valeur.

```sh
# private/.env
DB_DRIVER='mysql'
DB_HOST='localhost'
DB_DATABASE='yeswiki'
DB_USER='yeswiki'
DB_PASSWORD='#######'
TABLE_PREFIX='yeswiki_'
BASE_URL='https://mon-wiki.example.org/?'
REWRITE_MODE='false'
TRUSTED_PROXIES='["10.0.0.0/8"]'
```

Une liste s'écrit en JSON, comme `TRUSTED_PROXIES` ci-dessus.

Un wiki est installé dès qu'il connaît sa base de données : `DB_DATABASE`, ou
`DB_DRIVER='sqlite'`. Sans ces réglages, il affiche l'installateur. Avec eux,
s'il trouve une base vide, il y crée lui-même ses tables et son contenu de
départ, avec un compte administrateur si `ADMIN_NAME`, `ADMIN_EMAIL` et
`ADMIN_PASSWORD` sont donnés. Sans eux, aucun compte n'est créé, et le journal
du serveur donne la commande pour en ajouter un :
`yeswiki user:create <nom> <email> --group admins`.

#### Variables passées par Nginx ou Apache

Un `fastcgi_param` d'Nginx ou un `SetEnv` d'Apache arrive bien jusqu'aux pages,
mais pas aux commandes (`yeswicli`, le cron, les traitements de fond) : seul le
serveur web les transmet, à chaque requête. Mettez donc les réglages de
l'hébergeur dans `private/.env`, que tout le monde lit. La page « Santé » du
wiki signale un réglage que seul le serveur web transmet.

#### Un wiki d'avant, avec son `yeswiki.config.php`

À la mise à jour, une migration déplace le fichier : les réglages du wiki vont
dans la base de données, ceux de l'hébergeur dans `private/.env`, et le fichier
est renommé `yeswiki.config.php.migrated`. Si `private/.env` ne peut pas être
écrit, le fichier reste et le wiki continue de le lire, avec un avertissement
dans la page de configuration. La commande `yeswiki config:export-env` affiche
alors les lignes à mettre dans `private/.env` ; une fois le fichier écrit,
supprimez `yeswiki.config.php`.

#### Changer les droits de lecture et d'écriture par défaut

Par défaut, les pages de votre wiki sont visibles et éditables par tout
visiteur. Pour limiter la lecture et l'écriture aux seuls administrateurices par
exemple, donnez la valeur `@admins` à `default_write_acl` et `default_read_acl`
dans la page de configuration.

#### Changer l'url de votre wiki

Mon wiki se trouve à l'adresse suivante
[http://site-coop.net/Louise,](http://site-coop.net/Louise,) je souhaiterais
qu'il se nomme maintenant
[http://site-coop.net/Mathieu](http://site-coop.net/Mathieu)  
\- Via ftp, il faut changer le nom du dossier Louise en le nommant Mathieu  
\- dans le fichier `private/.env`, il faut changer la ligne

    BASE_URL='http://site-coop.net/Louise/?'

en

    BASE_URL='http://site-coop.net/Mathieu/?'

et tester si tout fonctionne dans votre navigateur (attention les majuscules et
minuscules ont leur importance)

Pour tous les détails sur les droits d'accès :
[https://yeswiki.net/?DocumentationDroitsDAcces](https://yeswiki.net/?DocumentationDroitsDAcces)

##### Re-écriture d'url

On peut enlever le `?` des urls à condition de faire les bonnes règles de
re-écriture dans votre serveur web (configuration d'Apache, Caddy, Nginx ou
autre). Ensuite, dans le fichier `private/.env`, on peut enlever le `?`
de `BASE_URL`, et passer `REWRITE_MODE` à `true`. Attention : mettre
le paramètre `rewrite_mode` à `1` sans faire de re-écriture d'url, ni enlever le
`?` de `base_url`, pourrait entrainer un dysfonctionnement de YesWiki, il suffit
de remettre `rewrite_mode` à `0` pour corriger le problème.

##### Configuration nginx

Pour un wiki installé à la racine du domaine, partez de la configuration de
l'image Docker de YesWiki, `docker/nginx.conf`.

Pour un wiki dans un sous-dossier, ici `/test-yeswiki/`, avec les fichiers dans
`/var/www/html/test-yeswiki/` :

```nginx
server {
    listen 80;
    server_name www.example.net;
    root /var/www/html;
    index index.php;

    location /test-yeswiki/ {
        try_files $uri $uri/ /test-yeswiki/index.php$is_args$args;
    }

    location ~* /(.*/)?private/ {
        deny all;
        return 403;
    }

    location ~ [^/]\.php(/|$) {
        fastcgi_split_path_info ^(.+?\.php)(/.*)$;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param PATH_INFO $fastcgi_path_info;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }
}
```

Adaptez le nom du sous-dossier et le socket de PHP-FPM à votre serveur. Le nom
du dossier sur le disque doit être celui de l'adresse : si les fichiers sont
ailleurs, faites un lien symbolique `/var/www/html/test-yeswiki` vers eux.

La même configuration sert avec ou sans `?` dans la `base_url` :
`https://www.example.net/test-yeswiki/?` avec `rewrite_mode` à `0`, ou
`https://www.example.net/test-yeswiki/` avec `rewrite_mode` à `1`. Toute
adresse qui ne correspond pas à un fichier part vers `index.php`, qui lit la page
demandée dans l'adresse d'origine. Il n'y a donc pas de liste de dossiers à
tenir à jour. Sans `?`, seule une page qui porte le nom exact d'un fichier ou
d'un dossier du wiki (`files`, `cache`…) reste inaccessible. Les fichiers CSS et
JavaScript que le wiki publie dans `cache/assets/` passent par le même chemin
la première fois, avant d'exister sur le disque.

##### Envoyer un mail aux @admins à chaque nouvel ajout de fiche

    'BAZ_ENVOI_MAIL_ADMIN' => true

##### Changer le thème par défaut de votre wiki

      'favorite_theme' => 'yeswiki', // theme par défaut, présent dans /themes ou /tools/templates/themes
      'favorite_squelette' => 'responsive-1col.tpl.html', // squelette par défaut
      'favorite_style' => 'yellow.css', // style css par défaut
      'favorite_background_image' => 'graphy.png', // image de fond par défaut, située dans /files/backgrounds
      'hide_action_template' => '1', // Force le template par défaut et empêche la modification du thème lors de l'édition.

##### Cacher le bouton Thèmes de votre wiki en mode édition

`'hide_action_template' => '1', // Cache le bouton thème et empêche la modification du thème lors de l'édition.`

##### Changer l'affichage par défaut des cartes

Par défaut les cartes sont centrées sur le centre de la France et affiche
l'intégralité de la France. On peut forcer le centre ailleurs depuis la page de
configuration, avec ces réglages :

```php
'baz_map_center_lat' => '50.725777', //permet de caler les cartes utilisées dans le wiki sur cette latitude
'baz_map_center_lon' => '4.867795', //permet de caler les cartes utilisées dans le wiki sur cette longitude
'baz_map_zoom' => '8', //permet de caler les cartes utilisées dans le wiki sur ce niveau de zoom
```

##### Empêcher la création de pages SAUF via les formulaires

Permet de saisir une fiche formulaire même si la création de page YesWiki est
interdite i

```php
'default_write_acl' => '@admins', // ceci interdit la création de pages sauf pour les @admins
'bazarIgnoreAcls' => true, // ceci permet de passer au-dessus de cette interdiction uniquement via les formulaires
```

##### Utiliser une base sql avec autre port

Si la base mysql utilise un autre port que 3306, vous pouvez spécifier le numéro
du port privé

`'mysql_port' => 'n° du port',`

---

##### Opengraph : choisir l'image utilisée pour le partage sur Facebook

Pour ouvrir une image par défaut : il faut mettre un lien vers l'image dans la
page de configuration  
Idéalement, l'image doit faire 1200x630 selon les specs imposées par
facedebouc  
Par défaut il prend cette image, et si une image est présente dans la page (mise
avec attach) ou une fiche bazar avec bf_image , il remplace par cela

`'opengraph_image' => 'files/nomdelimage.jpg',`

Une adresse complète marche aussi :
`'opengraph_image' => 'https://domaine.ext/nomdelimage.jpg',`

##### Flux Rss : modifier le nombre d'item

Par défaut les flux RSS sont limités aux 20 dernieres pages, cette valeur peut
être modifiée :

`'BAZ_NB_ENTREES_FLUX_RSS' => 30,`

## Maintenance

### Mettre à jour YesWiki

La mise à jour du wiki s'effectue via la page gestion du site (onglet mise à
jour / extensions) accessible via la roue crantée. Il faut être connecté et
membre du groupe admin pour pouvoir agir sur cette page. Sur celle-ci, vous
trouvez :

- La version du Wiki : doryphore XXX
- La version disponible sur le dépot : doryphore YYY
- et un bouton permettant d'installer la nouvelle version si les deux versions
  diffèrent ou de réinstaller la version actuelle.
- Notes de versions : un lien qui vous emmène vers le changelog de la nouvelle
  version (présentation des ajouts de cette version)

Sur cette page, vous pouvez aussi installer, mettre à jour ou désinstaller les
thèmes ou extensions de votre wiki. Un message d'alerte vous informe si une
nouvelle version d'un thème ou d'une extension existe.

### Lutter contre le spam

[voir la rubrique dédiée](admin.md#lutter-contre-le-spams)

### Réparer les wikis qui n'envoient pas les mails

Sur certains hébergements, l'envoi de mail par défaut ne marche pas , il faut
créer un compte smtp  
et donc rajouter dans le fichier `private/.env` les lignes suivantes :

```sh
CONTACT_MAIL_FUNC='smtp'
CONTACT_SMTP_HOST='ssl://<mon serveur smtp>'
CONTACT_SMTP_PORT='465'
CONTACT_SMTP_USER='user@mail.ext'
CONTACT_SMTP_PASS='<monpassword>'
```

puis donner l'adresse d'envoi (`contact_from`) dans la page de configuration.

Attention, tous les serveurs mail n'acceptent pas de jouer ce jeu.

#### avec sendinblue

Créez-vous un compte puis allez dans les paramètres (via
[ce lien](https://account.sendinblue.com/advanced/api)) chercher votre clé smtp
(limitée à 300 mails par jour)

```php
'contact_mail_func' => 'smtp',
'contact_smtp_host' => 'smtp-relay.sendinblue.com:587',
'contact_smtp_user' => 'monmail@pourmoncomptesendinblue.com',
'contact_smtp_pass' => '<ma cle smtp>',
'contact_from' => 'monmail@pourmoncomptesendinblue.com',
```

ou

```php
'contact_mail_func' => 'smtp',
'contact_smtp_host' => 'smtp-relay.sendinblue.com',
'contact_smtp_port' => '587',
'contact_smtp_user' => 'monmail@pourmoncomptesendinblue.com',
'contact_smtp_pass' => '<ma cle smtp>',
```

#### avec gmail

Gmail le fait mais avec une limite d'envoi journalière et souvent un blocage de
sécurité à lever via un paramètre : plus d'infos ici  
[https://support.google.com/accounts/answer/6010255](https://support.google.com/accounts/answer/6010255)

```php
'contact_smtp_host' =>     'ssl://smtp.gmail.com:465',
```

Autre piste possible, achetez un nom de domaine chez gandi et utilisez le smtp
lié.

#### en cas de soucis avec votre fournisseur SMTP de mail

Il est parfois nécessaire de contacter l'organisation qui vous fournit l'accès
mail pour demander comment remplir cette configuration. Sinon, aller voir du
coté de la base d'erreur de la librairie utilisée :
[la doc de phpMailer](https://github.com/PHPMailer/PHPMailer/wiki/Troubleshooting).

#### Signer les mails avec DKIM

Certaines messageries, Gmail en tête, refusent ou classent en spam les mails
sans signature DKIM. YesWiki peut signer ses mails, quel que soit le mode
d'envoi (`mail`, `sendmail` ou `smtp`).

1. Générez une paire de clés dans le dossier `private` du wiki, que le serveur
   web ne doit pas servir (voir
   [Protéger le dossier private](#protéger-le-dossier-private)) :

   ```bash
   mkdir -p private/keys
   openssl genrsa -out private/keys/dkim.private 2048
   openssl rsa -in private/keys/dkim.private -pubout -out private/keys/dkim.public
   ```

2. Publiez la clé publique dans le DNS du domaine de l'adresse d'envoi, avec un
   enregistrement TXT nommé `<sélecteur>._domainkey`, par exemple
   `yeswiki._domainkey.mondomaine.ext`. Sa valeur est `v=DKIM1; k=rsa; p=`
   suivi du contenu de `private/keys/dkim.public`, sans les lignes
   `-----BEGIN…` et `-----END…` ni les retours à la ligne.

3. Dans `private/.env`, ou depuis la page de configuration du wiki
   (groupe « Envoi des e-mails ») :

   ```php
   'contact_from' => 'wiki@mondomaine.ext',
   'contact_dkim_domain' => 'mondomaine.ext',
   'contact_dkim_selector' => 'yeswiki',
   'contact_dkim_private_key' => 'private/keys/dkim.private',
   ```

   Les variables d'environnement `CONTACT_DKIM_DOMAIN`, `CONTACT_DKIM_SELECTOR`
   et `CONTACT_DKIM_PRIVATE_KEY` font la même chose.

Un chemin de clé relatif part du dossier du wiki et doit rester sous
`private/keys/`. Un chemin absolu sert pour une clé gardée hors du wiki. Le
domaine DKIM doit être celui de l'adresse d'envoi (`contact_from`). YesWiki ne
signe que si les trois paramètres `contact_dkim_*` sont remplis et que le
fichier de clé est lisible. Sinon les mails partent sans signature, comme avant.

Les demandes d'inscription et de désinscription à une liste de diffusion
partent de l'adresse de la personne qui les fait, et non de `contact_from`,
puisque c'est elle que la liste doit inscrire. Elles restent signées pour le
domaine du wiki, sans identité DKIM (`i=`), ce qui ne suffit pas toujours à
passer le contrôle DMARC du domaine de cette personne.

Un serveur SMTP authentifié refuse en général d'envoyer depuis une adresse qui
n'est pas celle de son compte. Ces demandes partent donc directement vers les
serveurs de mail (MX) du domaine de la liste, avec une enveloppe vide : le port
25 doit être ouvert en sortie. Si aucun de ces serveurs ne les accepte, elles
repassent par l'envoi configuré (`contact_mail_func`). Les listes ezmlm, qui
reçoivent l'adresse à inscrire dans l'adresse de destination, passent toujours
par l'envoi configuré.

### Migrer son wiki

Il est possible de déplacer son wiki d'un serveur à un autre. Pour cela, il vous
faudra :

- obtenir des gestionnaires de votre wiki
  - une copie des dossiers du wiki (qu'il faudra dézipper)
  - une copie de la base de données (qu'il faudra dézipper pour avoir un fichier
    .sql)
- avoir un espace d'hébergement chez un fournisseur
  - les codes d'accès pour vous connecter par FTP (afin de déposer les fichiers
    du wiki)
  - le nom de votre base de données, l'utilisateur lié et le mot de passe
    d'accès.
- un nom de domaine (c'est l'adresse url pour aller vers votre espace ex:
  www.monespace.be)

#### Importer la base de données

- il faut trouver les accès à la base de données (se référer aux infos reçues de
  votre hébergeur)
  - souvent, on reçoit une adresse de type "phpmyadmin" qui, une fois cliquée,
    demande le nom de la db (data base), l'utilisateur et le mot de passe
- une fois connecté à votre base de données
  - il faut chercher le bouton "importer" (dépend de chaque système)
  - cliquer sur importer, aller chercher le fichier .sql reçu de votre hébergeur
  - laisser la procédure suivre son cours et vous avertir que c'est ok
  - quand c'est ok : 7 tables existent maintenant dans votre base de données
    (prefixe_nature; prefixe_pages,...)

#### Upload par FTP

Connectez-vous à votre espace personnel par FTP (filezilla par exemple)

Glissez et déposez vos fichiers wiki (reçu des gestionnaires) dans le dossier
www ou web (le plus souvent) de votre hébergement

#### Mettre à jour le yeswiki config

Une fois tous les fichiers et dossiers arrivés sur votre hébergement, cherchez
le fichier nommé yeswiki config et ouvrez-le.

Il va falloir adapter quelques points puis sauver

- l'adresse de la db (mysql_host) : le plus souvent ça reste localhost mais
  parfois votre hébergeur vous donne une autre adresse
- le nom de votre db => mysql_database
- le nom de l'utilisateur de la db => mysql_user
- le mot de passe de la db => mysql_password
- la base de construction de l'url => base_url (laissez bien le /? à la fin ex :
  `"https://www.monespace.be/?"`)

```php
'mysql_host' => 'localhost',
'mysql_database' => 'nomdevotredb',
'mysql_user' => 'userdevotredb',
'mysql_password' => 'motdepassedevotredb',
'base_url' =>'mettreicivotrenomdedomaine/?',
```

Les images et les fichiers choisis dans le wiki suivent le nouveau nom de domaine.
Les liens vers des pages écrits avec l'adresse complète, eux, gardent l'ancien.

### Réparer la structure de vos bases de données

_Lorsque la structure de vos bases de données n'est pas correcte, des soucis
peuvent survenir en particulier lors de la création ou la modification des
listes._

1. tenter de forcer la finalisation d'une mise à jour avec le handler `/update`
   (accessible avec
   [ce lien](?GererMisesAJour/update 'Forcer la finalisation de la mise à jour :ignore'))
2. si ça ne fonctionne pas :
   1. se rendre dans l'interface de gestion de base de données du serveur
      concerné (`phpmyadmin`)
   2. ouvrir en même temps le fichier
      `templates/installation-create-tables.sql.twig` depuis votre wiki
      ([fichier à télécharger](templates/installation-create-tables.sql.twig ':ignore'),
      la partie du fichier propre à MySQL est celle du bloc `<% else %>`)
   3. vérifier dans la structure de chaque table de votre serveur (`phpmyadmin`)
      que chaque colonne est correctement définie.
   4. puis, dans cette ordre, modifier la colonne qui doit être en
      `AUTOINCREMENT` pour avoir `A.I.` cochée. Normalement, ceci corrige les
      soucis d'index pour la table concernée et définie la colonne comme
      primaire.
   5. puis, pour les index (`KEY` dans le fichier `create-tables.sql.twig`),
      définir manuellement chaque index pour la table concernée
   6. vérifier que l'affichage et la modification des fiches fonctionnes à
      nouveau

**Important** : il est vivement conseillé de faire une sauvegarde de votre base
de données avant de faire les manipulations.
