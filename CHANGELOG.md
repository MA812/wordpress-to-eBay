# Historique des versions – Export to eBay

Toutes les modifications notables de l'extension sont notées ici, de la plus récente à la plus ancienne.
Numérotation : `majeure.mineure.correctif`. Une version « correctif » ne change que le comportement fautif ; une version « mineure » ajoute des fonctions sans rien casser.

Pour mettre à jour : Extensions > Ajouter > Téléverser une extension, puis « Remplacer la version installée ». Les réglages, la connexion eBay et les annonces sont conservés.

## [1.4.0] – 2026-12-20

### Ajouté
- **Limites de vente eBay dans l'extension** (onglet Annonces, en haut) : objets et montant qu'il reste à mettre en vente ce mois-ci, sur la limite totale du compte. Ces valeurs sont lues chez eBay et relues au plus toutes les 15 minutes. Le bouton « Actualiser » les relit tout de suite, et un lien mène à la page eBay où demander une augmentation.
- **Avertissement avant de dépasser la limite.** Avant une publication, l'extension calcule ce qu'elle ajoute : toute la quantité pour une nouvelle annonce, seulement les unités ajoutées pour une annonce en ligne. Si cela dépasse ce qu'il reste :
  - action groupée « Publier / mettre à jour sur eBay » : rien n'est envoyé. Un avertissement explique le dépassement et propose « Envoyer quand même » ;
  - bouton « Publier sur eBay » d'un produit : même avertissement, avec « Publier quand même » ;
  - changement de la « Quantité maximale affichée » : un avertissement s'affiche après l'enregistrement.
- **Option « Utiliser l'UGS du produit comme numéro de pièce fabricant »** (onglet Annonces, désactivée par défaut). Elle remplit la caractéristique de référence fabricant sous le nom utilisé par le site et la catégorie eBay (*MPN*, *Numéro de pièce fabricant*, *Herstellernummer*…). Un numéro saisi dans l'onglet eBay du produit reste prioritaire.
- Les limites de vente figurent dans le rapport de diagnostic.

### Modifié
- **Les annonces en ligne suivent les réglages de prix et de quantité.** Quand on modifie la majoration, l'arrondi, le taux de change manuel, la quantité si le stock n'est pas géré ou la quantité maximale affichée, l'extension met à jour en arrière-plan le prix et la quantité de toutes les annonces en ligne. Il n'est plus nécessaire de relancer l'action groupée. Cela suit l'option « Mettre à jour automatiquement le stock et le prix sur eBay » : si elle est désactivée, un message rappelle d'utiliser l'action groupée.
- L'extension mémorise la quantité envoyée à eBay pour chaque annonce, afin de calculer ce qu'une mise à jour ajoute.

## [1.3.2] – 2026-12-20

### Corrigé
- **Marque et référence fabricant sur eBay.fr, eBay.de, eBay.it et eBay.es.** La marque WooCommerce était toujours envoyée sous le nom anglais *Brand*. Elle l'est maintenant sous le nom du site eBay choisi : *Marque*, *Marke* ou *Marca*.
- La paire marque / référence fabricant est reconnue quelle que soit la langue des caractéristiques (*Brand*/*MPN*, *Marque*/*Numéro de pièce fabricant*, *Marke*/*Herstellernummer*…) et envoyée à eBay quand les deux sont connues.
- Sur les sites eBay non anglophones, une marque sans référence fabricant n'entraîne plus l'ajout automatique de *Does Not Apply* (valeur anglaise) : la marque reste dans les caractéristiques.

## [1.3.1] – 2026-12-20

### Corrigé
- **Import des commandes impossible dans la Sandbox.** L'extension appelait l'API Fulfillment d'eBay (lecture des commandes, envoi des numéros de suivi) sur `apiz.sandbox.ebay.com`, une adresse que la Sandbox ne sert pas : chaque import automatique échouait avec l'erreur 404 [2002]. Elle utilise maintenant `api.sandbox.ebay.com` en Sandbox et `api.ebay.com` en production, comme l'indique la documentation d'eBay.

### Ajouté
- **Échecs de l'import visibles.** Jusqu'ici, un import raté n'apparaissait que dans le journal, et la tâche planifiée restait marquée « Terminé ». Désormais :
  - l'onglet Synchronisation & commandes affiche en rouge la date de la dernière tentative ratée, le message d'eBay et depuis quand les imports échouent ;
  - un avertissement s'affiche dans l'administration quand l'import échoue depuis plus d'une heure ;
  - le rapport de diagnostic indique si l'import échoue.
- Le message disparaît dès qu'un import réussit.

## [1.3.0] – 2026-12-20

### Ajouté
- **Dernière vérification de la connexion** (onglet Connexion, cadre « État de la connexion ») : date et heure, résultat (connexion OK, ou échec avec le message d'eBay) et origine de la vérification :
  - *test manuel* : bouton « Tester la connexion » ;
  - *à la connexion* : juste après « Connecter à eBay » ;
  - *automatique* : à chaque échange avec eBay (import des commandes, mise à jour des annonces, synchronisation du stock). Une réussite est enregistrée au plus toutes les 5 minutes ; un échec l'est toujours.
- La dernière vérification figure aussi dans le rapport de diagnostic (onglet Débogage).
- Ce fichier CHANGELOG.md.

### Modifié
- L'extension s'appelle désormais **Export to eBay** : liste des extensions, menu **WooCommerce > Export to eBay**, titre de la page, messages, rapport de diagnostic et guides d'installation.
- Le dossier de l'extension (`wc-ebay-connector`), les réglages et l'adresse de retour OAuth ne changent pas : la mise à jour remplace la version installée sans reconnexion ni nouveau réglage sur developer.ebay.com.

## [1.2.1] – 2026-12-20

### Corrigé
- Publication refusée par eBay avec l'erreur **25002 (0=BrandMPN)** quand une marque (*Brand*) était renseignée sans référence fabricant (*MPN*), par exemple *Brand = Unbranded*. L'extension envoie maintenant *MPN = Does Not Apply* dans ce cas. Une vraie référence saisie dans la caractéristique *MPN* reste prioritaire.

### Ajouté
- Filtre `wcec_default_mpn` pour changer la valeur envoyée quand le MPN manque.

## [1.2.0] – 2026-12-10

### Ajouté
- **Onglet Débogage** : mode débogage activable pour 1 heure, 24 heures, 7 jours ou sans limite. Il journalise chaque échange avec eBay et la BCE (requête, réponse, code HTTP, durée), les décisions de l'import des commandes et les tâches en arrière-plan, dans le journal `wc-ebay-connector-debug`. Clés, jetons et données personnelles des acheteurs sont masqués. Désactivation automatique à la fin de la durée choisie, et rappel affiché sur les autres onglets tant qu'il est actif.
- **Rapport de diagnostic** téléchargeable en fichier texte : versions, réglages sans secrets, connexion, taux de change, tâches planifiées, erreurs récentes et dernières lignes des journaux.

## [1.1.0] – décembre 2026

### Ajouté
- **Taux de change BCE** : téléchargement quotidien du taux de référence de la Banque centrale européenne (`eurofxref-daily.xml` sur europa.eu), en mode automatique ou manuel.
- Bouton « Télécharger le taux BCE du jour », disponible dans les deux modes, et adresse du fichier BCE affichée dans les réglages (modifiable par le filtre `wcec_rate_source_url`).
- Recalcul des prix eBay quand le taux varie de 1 % ou plus ; un taux qui s'écarte de plus de 25 % du précédent est ignoré.
- **Interface traduite** en anglais, espagnol, allemand et italien, en plus du français.
- Table de traduction des attributs préremplie selon la langue de la boutique.
- **Guides d'installation** INSTALL-FR, INSTALL-EN, INSTALL-ES, INSTALL-DE et INSTALL-IT.

### Modifié
- Compatibilité **PHP 8.6** vérifiée (de PHP 7.4 à PHP 8.6).

## [1.0.0] – décembre 2026

Première version.

- Publication sur eBay des produits WooCommerce simples et variables, depuis la fiche produit ou en masse depuis la liste des produits.
- Titre et description en anglais propres à eBay, catégorie suggérée par eBay, caractéristiques (*item specifics*), état et prix eBay par produit ; modèle de description modifiable.
- Synchronisation automatique du stock et du prix en arrière-plan ; annonce terminée quand le produit est mis à la corbeille.
- Import des commandes eBay payées (adresses, articles, frais de port, remises), avec décrément du stock WooCommerce.
- Suivi des statuts (annulation, remboursement, expédition) et envoi du numéro de suivi à eBay quand la commande passe à « Terminée ».
- Prise en charge des notifications de suppression de compte eBay (obligatoires en production) avec anonymisation des commandes concernées.
- Clés et jetons chiffrés en base de données ; compatible avec le stockage HPOS des commandes.
