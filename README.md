# Export to eBay

Extension WordPress qui publie vos produits WooCommerce sur eBay (eBay.com par défaut), garde le stock et les prix synchronisés, et importe les commandes eBay dans WooCommerce.

## Ce que fait l'extension

- **Publication** des produits simples et variables (tailles, couleurs…), depuis la fiche produit ou en masse depuis la liste des produits.
- **Synchronisation automatique** : quand le stock ou le prix change dans WooCommerce (vente sur votre site, modification manuelle, commande eBay), eBay est mis à jour en arrière-plan.
- **Import des commandes eBay** payées, avec les adresses, les articles reliés à vos produits, les frais de port et les remises. Le stock WooCommerce est décrémenté.
- **Suivi des statuts** : une commande annulée, remboursée ou expédiée sur eBay est mise à jour dans WooCommerce. Quand vous passez une commande eBay à « Terminée » dans WooCommerce, eBay est prévenu de l'expédition avec le numéro de suivi.
- **Annonces en anglais** : titre et description en anglais saisis sur chaque produit, modèle de description modifiable, table de traduction des attributs (Couleur → Color, Rouge → Red…).
- **Taux de change automatique** : le taux de référence de la Banque centrale européenne (fichier `eurofxref-daily.xml` d'europa.eu) est téléchargé chaque jour, ou à la demande en mode manuel.
- **Mode débogage et rapport de diagnostic** : journal détaillé activable pour une durée limitée, données sensibles masquées.
- **Interface en 5 langues** : français, anglais, espagnol, allemand, italien (selon la langue de WordPress ou de votre profil).
- **Conformité eBay** : endpoint « Marketplace Account Deletion » exigé par eBay pour activer les clés de production. Les commandes d'un acheteur qui ferme son compte eBay sont anonymisées.

Installation rapide en 5 langues : fichiers `INSTALL-FR.txt`, `INSTALL-EN.txt`, `INSTALL-ES.txt`, `INSTALL-DE.txt` et `INSTALL-IT.txt`.

## Prérequis

- WordPress 6.4 ou plus, WooCommerce 8 ou plus, PHP 7.4 à 8.6.
- Un site **en ligne et en HTTPS** : eBay télécharge les photos depuis votre site et vous y renvoie après la connexion. Un site en local (localhost) ne fonctionnera pas.
- Des **permaliens activés** (Réglages > Permaliens, par exemple « Titre de la publication »).
- Un compte vendeur eBay et un compte développeur eBay (gratuit).

## 1. Installer l'extension

Extensions > Ajouter > Téléverser une extension > choisissez `wc-ebay-connector.zip` > Installer > Activer.

Le menu **WooCommerce > Export to eBay** apparaît.

## 2. Créer l'application eBay (une seule fois)

1. Inscrivez-vous sur <https://developer.ebay.com> puis ouvrez **Application Keys**.
2. Créez un jeu de clés **Sandbox** pour tester. Vous obtenez un *App ID (Client ID)* et un *Cert ID (Client Secret)*.
3. Dans **User Tokens** > *Get a Token from eBay via Your Application*, ajoutez une **eBay Redirect URL** :
   - *Your privacy policy URL*, *Your auth accepted URL* et *Your auth declined URL* : copiez les valeurs affichées dans WooCommerce > Export to eBay > Connexion (cliquez dans le champ pour copier) ;
   - choisissez **OAuth** (et non « Auth'n'Auth ») ;
   - notez le **RuName** affiché (il ressemble à `Prenom_Nom-MaBoutiq-SBX-abcdefgh`).
4. Pour la Sandbox, créez un **utilisateur de test** (menu *Sandbox* du portail) : c'est avec lui que vous vous connecterez.

Quand tout fonctionne en Sandbox, refaites les étapes 2 et 3 avec un jeu de clés **Production**. eBay demande en plus de configurer les notifications de suppression de compte avant d'activer ces clés :

- dans le portail eBay : *Alerts & Notifications* > *Marketplace account deletion* > *Notifications* ;
- indiquez un e-mail, puis collez l'**endpoint** et le **verification token** affichés en bas de l'onglet WooCommerce > Export to eBay > Connexion ;
- enregistrez : l'extension répond automatiquement au test d'eBay.

## 3. Connecter la boutique

Dans **WooCommerce > Export to eBay > Connexion** :

1. Choisissez l'environnement (Sandbox ou Production).
2. Collez l'App ID, le Cert ID et le RuName, puis cliquez sur **Enregistrer**.
3. Cliquez sur **Connecter à eBay**, connectez-vous avec votre compte vendeur et acceptez.

L'autorisation dure environ 18 mois. Un rappel s'affiche un mois avant l'expiration.

Le cadre **État de la connexion** indique la date et l'heure de la dernière vérification de la connexion, son résultat et la façon dont elle a été faite : bouton **Tester la connexion**, connexion à eBay, ou vérification automatique lors d'un échange avec eBay (import des commandes, mise à jour des annonces). En cas d'échec, le message d'eBay est affiché.

## 4. Régler les annonces

Dans **WooCommerce > Export to eBay > Annonces** :

- **Site eBay** : eBay.com (États-Unis) par défaut.
- **Politiques de livraison, paiement et retour** : ce sont vos « politiques de vente » eBay. Si eBay répond qu'elles ne sont pas activées, cliquez sur *Activer les politiques de vente sur mon compte eBay*, puis créez-les dans Mon eBay > Compte > Politiques de vente, **pour le site eBay.com**. Rechargez ensuite la page.
- **Emplacement de l'inventaire** : créez-le avec le formulaire en bas de page (pays `FR` et code postal suffisent).
- **Catégorie eBay** : par défaut ici, sur chaque catégorie WooCommerce (Produits > Catégories), ou sur chaque produit (bouton *Suggérer*).
- **Taux de change** : votre boutique est en euros et eBay.com en dollars. Deux modes au choix :
  - **Automatique** (par défaut) : l'extension télécharge chaque jour le fichier officiel de la Banque centrale européenne (`https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml`), en fin d'après-midi après sa publication vers 16 h. Le champ du taux est alors en lecture seule. Les prix eBay sont recalculés automatiquement quand le taux varie de 1 % ou plus. Si le téléchargement échoue, ou si le nouveau taux est aberrant (plus de 25 % d'écart), le taux précédent est conservé et l'erreur s'affiche.
  - **Manuel** : vous saisissez le taux vous-même. Le bouton *Télécharger le taux BCE du jour* le remplit avec le taux officiel.
  
  Le bouton est aussi présent en mode automatique : il force une mise à jour immédiate (juste après l'installation, après un échec, ou dès la publication de la BCE). L'adresse du fichier est affichée sous le taux. Les développeurs peuvent la remplacer par un miroir avec le filtre `wcec_rate_source_url`.
  
  Le calcul fonctionne aussi pour les autres sites eBay (livre sterling, dollar canadien ou australien) et pour une boutique dans une autre devise que l'euro, tant que la BCE publie les deux devises.
- **Majoration et arrondi** : ajoutez une majoration en % pour couvrir les frais eBay et les frais de conversion, et un arrondi en ,99 si vous le souhaitez.
- **Quantités** : la quantité affichée sur eBay est le stock WooCommerce, plafonné par la *Quantité maximale affichée* (0 = pas de plafond). Quand vous changez la majoration, l'arrondi, le taux manuel ou les quantités, le prix et la quantité des annonces en ligne sont mis à jour automatiquement en arrière-plan, si la mise à jour automatique du stock et du prix est activée (onglet Synchronisation & commandes).
- **Numéro de pièce fabricant** : cochez *Utiliser l'UGS du produit comme numéro de pièce fabricant* si vos UGS sont les références du fabricant. La caractéristique est alors remplie sous le nom du site eBay (*MPN*, *Numéro de pièce fabricant*, *Herstellernummer*…). Un numéro saisi dans l'onglet eBay du produit reste prioritaire.
- **Limites de vente eBay** : le cadre en haut de l'onglet indique combien d'objets et quel montant vous pouvez encore mettre en vente ce mois-ci. eBay compte chaque unité proposée dans vos annonces en ligne, plus les unités vendues dans le mois. Avant une publication qui dépasserait, l'extension vous prévient et n'envoie rien sans confirmation.
- **Modèle de description** : la page de l'annonce, en HTML. Les scripts et les liens vers d'autres sites sont retirés automatiquement, car eBay les interdit. Une case permet de rétablir le modèle par défaut.
- **Traduction des attributs** : une ligne par correspondance, `Texte WooCommerce = Texte eBay`. Indispensable pour les variations (les acheteurs américains voient « Red », pas « Rouge »). La liste par défaut dépend de la langue de la boutique (français, allemand, espagnol ou italien vers l'anglais) et n'est proposée que pour les sites eBay anglophones.

## 5. Publier un produit

Sur la fiche produit, onglet **eBay** :

- **Titre eBay (en anglais)** : 80 caractères maximum. Mettez les mots que les acheteurs tapent : marque, modèle, type de produit, taille, couleur.
- **Description eBay (en anglais)** : remplace la description du produit dans le modèle.
- **Catégorie eBay** : cliquez sur *Suggérer*, puis choisissez une catégorie dans la liste.
- **État**, **prix eBay** (facultatif, sinon prix converti automatiquement).
- **Caractéristiques (item specifics)** : cliquez sur *Charger celles demandées par la catégorie* et remplissez au moins celles marquées « obligatoire » (souvent *Brand* : mettez `Unbranded` si le produit n'a pas de marque). Les attributs WooCommerce visibles sont envoyés automatiquement.

**Enregistrez le produit**, puis cliquez sur **Publier sur eBay** dans l'encadré « eBay » à droite. Le lien vers l'annonce s'affiche. En cas de refus, le message d'eBay s'affiche dans l'encadré et dans la colonne « eBay » de la liste des produits.

Pour publier en masse : Produits > cochez les produits > Actions groupées > *Publier / mettre à jour sur eBay*. Si la sélection dépasse votre limite de vente du mois, rien n'est envoyé : un avertissement indique le dépassement et propose *Envoyer quand même*.

Pour un produit variable, chaque variation doit avoir un prix et une valeur précise pour chaque attribut. eBay n'accepte pas « N'importe quelle taille ». Le prix eBay peut aussi se régler sur chaque variation.

## 6. Synchronisation et commandes

Onglet **Synchronisation & commandes** :

- le stock et le prix sont mis à jour sur eBay automatiquement, en général en moins d'une minute ou deux ;
- la mise à jour complète de l'annonce (titre, photos, description) à chaque enregistrement est optionnelle. Sinon, utilisez le bouton *Mettre à jour sur eBay* ;
- un produit mis à la corbeille voit son annonce terminée ;
- les commandes eBay sont importées toutes les 15 minutes (réglable). Le bouton *Importer les commandes maintenant* permet de lancer un import tout de suite.

**Expédier une commande eBay** : sur la commande, encadré « eBay », saisissez le transporteur et le numéro de suivi, puis passez la commande à **Terminée**. eBay la marque comme expédiée. Les numéros saisis avec l'extension « WooCommerce Shipment Tracking » sont aussi repris.

Par défaut, les e-mails WooCommerce ne sont pas envoyés aux acheteurs eBay, puisqu'eBay les prévient déjà. Vous pouvez changer ce réglage.

## Bon à savoir

- **Photos** : envoyées telles quelles. eBay exige au moins 500 px sur le plus grand côté, recommande 1600 px et un fond blanc. Les photos plus petites sont ignorées avec un avertissement. Au moins une photo est obligatoire.
- **Textes** : l'extension n'utilise pas d'IA. Si vous ne remplissez pas le titre et la description en anglais, ce sont les textes WooCommerce (en français) qui partent sur eBay.
- **Modifiez vos annonces depuis WooCommerce**, pas directement sur eBay : la synchronisation suivante écraserait les changements faits sur eBay. Les annonces eBay déjà existantes ne sont pas reprises ; seules celles créées par l'extension sont gérées.
- **Taxes américaines** : eBay collecte et reverse lui-même la taxe de vente. Elle n'apparaît pas dans le total de la commande WooCommerce, qui correspond au montant côté vendeur.
- **Langues** : l'interface suit la langue de WordPress ou celle de votre profil (français, anglais, espagnol, allemand, italien ; les variantes comme fr_CA ou de_CH utilisent la langue principale). Les annonces restent dans la langue des textes que vous saisissez.
- **Limite eBay** : 250 révisions par annonce et par jour.
- **Variations dont le stock est géré au niveau du produit parent** : chaque variation affiche le stock total sur eBay. Gérez le stock sur chaque variation pour éviter les ventes en trop.
- **Tâches en arrière-plan** : l'extension utilise les « actions planifiées » de WooCommerce, déclenchées par les visites du site. Sur un site peu visité, demandez à votre hébergeur d'activer un vrai cron système pour WordPress.

## Dépannage

- **Journal** : WooCommerce > État > Journaux, source `wc-ebay-connector` (lien dans l'onglet Synchronisation). Chaque appel refusé par eBay y est détaillé.
- **Mode débogage** : onglet **Débogage**. Cochez *Journaliser en détail chaque échange avec eBay et la BCE* et choisissez une durée (1 heure, 24 heures, 7 jours ou sans limite). Chaque requête envoyée à eBay et à la BCE est alors écrite dans le journal `wc-ebay-connector-debug`, avec la réponse, le code HTTP et la durée. Les décisions de l'import des commandes (créée, mise à jour, ignorée et pourquoi) et les tâches en arrière-plan y figurent aussi. Les clés, les jetons et les données personnelles des acheteurs (noms, adresses, e-mails, téléphones) sont masqués. Le mode se désactive tout seul à la fin de la durée choisie, car ce journal grossit vite. Les lignes de ce journal sont en anglais, comme les réponses d'eBay.
- **Rapport de diagnostic** : bouton *Télécharger le rapport de diagnostic* dans le même onglet. Il produit un fichier texte avec les versions (WordPress, WooCommerce, PHP), les réglages sans clés ni jetons, l'état de la connexion, le taux de change, les tâches planifiées, les dernières erreurs et les dernières lignes des deux journaux. C'est le fichier à envoyer quand vous demandez de l'aide.
- **Tâches** : WooCommerce > État > Actions planifiées, recherche « wcec ». Une tâche échouée affiche le message d'eBay.
- **« Item specific … is missing »** : ajoutez cette caractéristique dans l'onglet eBay du produit.
- **Catégorie refusée** : utilisez une catégorie « feuille », c'est-à-dire la plus précise, proposée par *Suggérer*.
- **Politiques introuvables** : vérifiez qu'elles sont créées pour le bon site eBay (eBay.com), puis cliquez sur *Recharger politiques et emplacements depuis eBay*.
- **La connexion échoue** : vérifiez que l'« auth accepted URL » enregistrée sur eBay est exactement celle affichée par l'extension, en HTTPS, et que le RuName correspond au bon environnement (Sandbox ou Production).

## Désactivation et suppression

- **Désactiver** l'extension arrête la synchronisation. Les annonces restent en ligne sur eBay.
- **Supprimer** l'extension efface ses réglages et ses clés. Les informations enregistrées sur les produits sont conservées : si vous réinstallez l'extension, elle retrouve les annonces.

## Historique des versions

Les nouveautés et corrections de chaque version sont listées dans [CHANGELOG.md](CHANGELOG.md).

## Pour les développeurs

Filtres disponibles : `wcec_rate_source_url`, `wcec_price`, `wcec_quantity`, `wcec_aspects`, `wcec_description_html`, `wcec_inventory_item_payload`, `wcec_offer_payload`, `wcec_inventory_item_group_payload`, `wcec_default_mpn`.

L'extension utilise les API REST d'eBay (Inventory, Account, Fulfillment, Taxonomy, Notification) avec OAuth 2.0. Les clés et jetons sont chiffrés en base de données. Elle est compatible avec le stockage HPOS des commandes WooCommerce.
