/*
 * PLUGIN RUTRACKER_CHECK
 *
 * German language file.
 *
 * Author: Dario Rugani (kontakt@rugani.de)
 */

 theUILang.checkTorrent		= "Auf Update prüfen";
 theUILang.checkTorrentRejected	= "Ungültige Anfrage zur Updateprüfung";
 theUILang.checkTorrentRefused	= "Updateprüfung konnte nicht gestartet werden";
 theUILang.checkTorrentUnexpected	= "Unerwartete Antwort auf die Updateprüfung";
 theUILang.chkHdr		= "Torrent auf Update prüfen";
 theUILang.checkedAt		= "Letzte Prüfung";
 theUILang.checkedResult	= "Resultat";
 theUILang.chkResults		= [
 				  "In Bearbeitung",
 				  "Aktualisiert",
 				  "Kein Update nötig",
 				  "Wahrscheinlich gelöscht",
 				  "Fehler beim Zugriff auf Tracker",
 				  "Fehler beim Interagieren mit rTorrent",
 				  "Nicht nötig",
 				  "Ignoriert",
 				  "Warten auf Metadaten",
 				  "In einem anderen Thema aufgegangen – manuell klären"
 				  ];
 theUILang.chkMessages		= {
 				  "superseded":	"Die aktuelle Version dieses Themas ist bereits im Client: %s",
 				  "deleting":	"Das Thema fehlt in der Forumsliste; Bestätigungszyklus %s",
 				  "topic-status": "Themenstatus %s: geschlossen, nicht freigegeben oder ein Duplikat",
				  "successor-missing": "Der Ersatztorrent %s fehlt. Die Updateprüfung wird wiederholt",
 				  "fuse":	"Tracker %s ist offenbar nicht erreichbar; die Prüfung wird verschoben"
 				  };

thePlugins.get("rutracker_check").langLoaded();
