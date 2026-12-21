=== Export to eBay ===
Tags: woocommerce, ebay, marketplace, sync, orders
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Publie les produits WooCommerce sur eBay, synchronise stock et prix, importe les commandes eBay.

== Description ==

* Publication des produits simples et variables sur eBay (eBay.com par défaut, autres sites eBay disponibles).
* Titre et description en anglais par produit, modèle de description, traduction des attributs.
* Synchronisation automatique du stock et des prix.
* Import des commandes eBay, suivi des annulations, remboursements et expéditions, envoi du numéro de suivi à eBay.
* Endpoint « Marketplace Account Deletion » exigé par eBay pour les clés de production.
* Taux de change automatique (taux de référence BCE, chaque jour) ou manuel.
* Interface en français, anglais, espagnol, allemand et italien.
* Mode débogage et rapport de diagnostic.
* Compatible HPOS, testé de PHP 7.4 à PHP 8.6.

Voir README.md pour l'installation et la configuration pas à pas.

== Changelog ==

= 1.4.0 =
* Onglet Annonces : limites de vente eBay du mois (objets et montant restants), avec un bouton pour les relire et un lien vers eBay pour les augmenter.
* Avertissement avant une publication, une action groupée ou un changement de quantité maximale qui dépasserait la limite de vente. Rien n'est envoyé sans confirmation.
* Les annonces en ligne sont mises à jour automatiquement quand on change la majoration, l'arrondi, le taux manuel ou les quantités.
* Option : utiliser l'UGS comme numéro de pièce fabricant (MPN), sous le nom propre au site eBay.

= 1.3.2 =
* Correctif : sur eBay.fr, .de, .it et .es, la marque est envoyée sous le nom local (Marque, Marke, Marca) et la paire marque / référence fabricant est reconnue dans toutes les langues. « Does Not Apply » n'est plus ajouté automatiquement hors des sites anglophones.

= 1.3.1 =
* Correctif : l'API Fulfillment d'eBay (commandes, numéros de suivi) était appelée sur apiz.sandbox.ebay.com, adresse que la Sandbox ne sert pas : chaque import échouait avec l'erreur 404 [2002]. Elle utilise maintenant api.sandbox.ebay.com en Sandbox et api.ebay.com en production.
* Les échecs de l'import des commandes sont affichés dans l'onglet Synchronisation & commandes, dans un avertissement de l'administration s'ils durent plus d'une heure, et dans le rapport de diagnostic.

= 1.3.0 =
* L'extension s'appelle désormais « Export to eBay » (menu WooCommerce > Export to eBay). Le dossier, les réglages et l'adresse de retour OAuth ne changent pas : la mise à jour remplace la version installée sans reconnexion.
* Onglet Connexion : date et heure de la dernière vérification de la connexion, avec son résultat (OK ou message d'erreur) et son origine (test manuel, connexion, ou vérification automatique lors d'un échange avec eBay). Aussi dans le rapport de diagnostic.
* Nouveau fichier CHANGELOG.md.

= 1.2.1 =
* Correctif : quand une marque (Brand) est renseignée sans référence fabricant, l'extension envoie désormais MPN « Does Not Apply ». eBay refusait la publication avec l'erreur 25002 (0=BrandMPN), constatée sur la Sandbox avec Brand = Unbranded. Une vraie référence (caractéristique MPN) reste prioritaire ; valeur modifiable par le filtre wcec_default_mpn.

= 1.2.0 =
* Onglet Débogage : mode débogage activable (1 h, 24 h, 7 jours ou sans limite) qui journalise chaque échange avec eBay et la BCE (requête, réponse, code HTTP, durée), les décisions de l'import des commandes et les tâches en arrière-plan ; clés, jetons et données personnelles masqués ; désactivation automatique.
* Rapport de diagnostic téléchargeable (versions, réglages sans secrets, connexion, taux, tâches, erreurs, dernières lignes des journaux).

= 1.1.0 =
* Taux de change : téléchargement quotidien du taux de référence de la BCE (eurofxref-daily.xml), mode automatique ou manuel, bouton « Télécharger le taux BCE du jour » (aussi en mode automatique), adresse du fichier BCE affichée et modifiable par le filtre wcec_rate_source_url, recalcul des prix eBay quand le taux varie de 1 % ou plus.
* Interface traduite en anglais, espagnol, allemand et italien (chaînes source en anglais), en plus du français.
* Table de traduction des attributs par défaut selon la langue de la boutique.
* Guides d'installation INSTALL-FR/EN/ES/DE/IT.txt.
* Compatibilité PHP 8.6 vérifiée (tests exécutés sur PHP 8.6.0).

= 1.0.0 =
* Première version.
