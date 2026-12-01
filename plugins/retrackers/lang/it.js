/*
 * PLUGIN RETRACKERS
 *
 * Italian language file.
 *
 * Author: Gianni
 */

 theUILang.retrackers		= "Retracker";
 theUILang.retrackersAdd	= "Aggiungi URL Announce";
 theUILang.retrackersDel	= "Rimuovi URL Announce";
 theUILang.dontAddToPrivate	= "Non modificare torrent privati";
 theUILang.addToBegin		= "Aggiungi URL Announce all'inizio della lista dei tracker";
 theUILang.retrackersEnqueueRefusals	= "Retracker: l’archivio di sessione ha rifiutato di accodare %s torrent. Ripara l’archivio di sessione, poi esegui %s sul server per esaminare i torrent candidati e ripeti il comando con --apply. I metadati dei torrent esistenti vengono conservati.";
 theUILang.retrackersTerminalJobs	= "Retracker: attività in coda che hanno esaurito i tentativi: %s. Non verranno più eseguite automaticamente. Una volta risolta la causa, esegui %s sul server per elencarle. Per reimpostare un’attività, esegui di nuovo il comando con un hash dell’elenco e l’opzione --apply.";

 theUILang.retrackersSuppress	= "Non inviare annunci ai tracker corrispondenti";
 theUILang.retrackersSuppressPatterns	= "Schemi degli URL dei tracker da disabilitare";
 theUILang.retrackersSuppressFailed	= "Impossibile applicare la disattivazione dei tracker.";

thePlugins.get("retrackers").langLoaded();
