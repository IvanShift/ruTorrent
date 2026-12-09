/*
 * PLUGIN RETRACKERS
 *
 * French language file.
 *
 * Author: Nicobubulle (nicobubulle@gmail.com)
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Ajouter des URL d'annonces";
 theUILang.retrackersDel	= "Retirer des URL d'annonces";
 theUILang.dontAddToPrivate	= "Ne pas toucher aux torrents privés";
 theUILang.addToBegin		= "Ajouter les URL d'annonces au début de la liste";
 theUILang.retrackersEnqueueRefusals	= "Retrackers : le stockage de session a refusé de mettre en file d’attente %s torrent(s). Réparez le stockage de session, puis exécutez %s sur le serveur pour examiner les torrents concernés et relancez la commande avec --apply. Les métadonnées des torrents existants sont conservées.";
 theUILang.retrackersTerminalJobs	= "Retrackers : nombre de tâches en file d’attente ayant épuisé leurs tentatives : %s. Elles ne seront plus relancées automatiquement. Après avoir corrigé la cause du problème, exécutez %s sur le serveur pour les lister. Pour réinitialiser une tâche, relancez la commande avec une empreinte de la liste et l’option --apply.";

 theUILang.retrackersSuppress	= "Ne pas envoyer d’annonces aux trackers correspondants";
 theUILang.retrackersSuppressPatterns	= "Motifs d’URL des trackers à désactiver";
 theUILang.retrackersSuppressFailed	= "Impossible d’appliquer la désactivation des trackers.";
 theUILang.retrackersSuppressAmbiguous	= "Certaines copies du même tracker sont activées et d’autres désactivées. Consultez le journal pour en savoir plus. Désactivez toutes les copies, supprimez le doublon ou modifiez le contenu du champ « Motifs d’URL des trackers à désactiver ».";
 theUILang.retrackersSuppressBusy	= "Retrackers est en train de mettre à jour des torrents ; les paramètres n’ont pas été enregistrés. Réessayez dans un instant.";
 theUILang.retrackersSettingsBusy	= "Un autre enregistrement des paramètres de Retrackers est déjà en cours ; les paramètres n’ont pas été enregistrés. Réessayez dans un instant.";
 theUILang.retrackersSuppressRestart	= "Après un redémarrage de rTorrent, les torrents ajoutés avant la prochaine ouverture de ruTorrent, ou avant l'exécution de php/initplugins.php si rTorrent le lance, envoient des annonces aux trackers correspondants jusque-là.";

thePlugins.get("retrackers").langLoaded();
