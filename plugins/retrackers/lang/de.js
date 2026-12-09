/*
 * PLUGIN RETRACKERS
 *
 * German language file.
 *
 * Author: Dario Rugani (kontakt@rugani.de)
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Announces hinzufügen";
 theUILang.retrackersDel	= "Announces löschen";
 theUILang.dontAddToPrivate	= "Private Torrents ausschließen";
 theUILang.addToBegin		= "Announces zum Anfang der Trackers-Liste hinzufügen";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: Der Sitzungsspeicher hat die Aufnahme in die Warteschlange für %s Torrents abgelehnt. Reparieren Sie den Sitzungsspeicher. Führen Sie auf dem Server %s aus, um die infrage kommenden Torrents zu prüfen, und wiederholen Sie den Befehl mit --apply. Die vorhandenen Torrent-Metadaten bleiben erhalten.";
 theUILang.retrackersTerminalJobs	= "Retrackers: Anzahl der Aufgaben in der Warteschlange, deren Wiederholungsversuche ausgeschöpft sind: %s. Sie werden nicht mehr automatisch ausgeführt. Beheben Sie die Ursache, und führen Sie dann auf dem Server %s aus, um die Aufgaben aufzulisten. Führen Sie den Befehl mit einem Hash aus der Liste und --apply erneut aus, um die betreffende Aufgabe zurückzusetzen.";

 theUILang.retrackersSuppress	= "Keine Ankündigungen an passende Tracker senden";
 theUILang.retrackersSuppressPatterns	= "URL-Muster der zu deaktivierenden Tracker";
 theUILang.retrackersSuppressFailed	= "Die Tracker-Deaktivierung konnte nicht angewendet werden.";
 theUILang.retrackersSuppressAmbiguous	= "Einige Kopien desselben Trackers sind aktiviert, andere deaktiviert. Einzelheiten stehen im Protokoll. Deaktivieren Sie alle Kopien, entfernen Sie das Duplikat oder ändern Sie den Inhalt des Feldes „URL-Muster der zu deaktivierenden Tracker“.";
 theUILang.retrackersSuppressBusy	= "Retrackers aktualisiert gerade Torrents; die Einstellungen wurden nicht gespeichert. Bitte gleich noch einmal versuchen.";
 theUILang.retrackersSettingsBusy	= "Ein anderer Speichervorgang für die Retrackers-Einstellungen läuft bereits; die Einstellungen wurden nicht gespeichert. Bitte gleich noch einmal versuchen.";
 theUILang.retrackersSuppressRestart	= "Nach einem Neustart von rTorrent senden Torrents, die vor dem nächsten Öffnen von ruTorrent oder, falls rTorrent php/initplugins.php startet, vor dessen Ausführung hinzugefügt werden, bis dahin Ankündigungen an passende Tracker.";

thePlugins.get("retrackers").langLoaded();
