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
 theUILang.retrackersSuppressAmbiguous	= "Alcune copie dello stesso tracker sono abilitate e altre disabilitate. Consulta il registro per i dettagli. Disabilita tutte le copie, rimuovi il duplicato o modifica il campo «Schemi degli URL dei tracker da disabilitare».";
 theUILang.retrackersSuppressBusy	= "Retrackers sta aggiornando i torrent; le impostazioni non sono state salvate. Riprova tra un momento.";
 theUILang.retrackersSettingsBusy	= "È già in corso un altro salvataggio delle impostazioni di Retrackers; le impostazioni non sono state salvate. Riprova tra un momento.";
 theUILang.retrackersSuppressRestart	= "Dopo un riavvio di rTorrent, i torrent aggiunti prima della successiva apertura di ruTorrent, o prima dell'esecuzione di php/initplugins.php se lo avvia rTorrent, inviano annunci ai tracker corrispondenti fino ad allora.";

thePlugins.get("retrackers").langLoaded();
