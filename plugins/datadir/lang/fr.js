/*
 * PLUGIN DATADIR
 *
 * French language file.
 *
 * Author: Nicobubulle (nicobubulle@gmail.com)
 */

 theUILang.DataDir		= "Chemin";
 theUILang.DataDirMove		= "Déplacer les fichiers";
 theUILang.datadirDlgCaption	= "Répertoire du torrent";
 theUILang.datadirDirNotFound	= "Plugin 'DataDir' : Répertoire invalide";
 theUILang.datadirSetDirFail	= "Plugin 'DataDir' : L'opération a échoué";
 theUILang.datadirStoppedAfterCheck	= "Extension DataDir : le dossier a été modifié, mais rTorrent a arrêté le téléchargement car la vérification des empreintes n’y a pas trouvé toutes les données";
 theUILang.datadirRollbackClaimInactive	= "Retour en arrière suspendu. Le verrou du torrent n’est plus actif";
 theUILang.datadirRollbackPathsAmbiguous	= "Retour en arrière suspendu. Les chemins de l’ancienne tâche sont ambigus";
 theUILang.datadirRollbackMoveMismatch	= "Retour en arrière suspendu. La présence d’un reçu ne correspond pas à l’option de déplacement des fichiers";
 theUILang.datadirRollbackDirectoryChanged	= "Déplacement suspendu. Le dossier du torrent a changé";

thePlugins.get("datadir").langLoaded();
