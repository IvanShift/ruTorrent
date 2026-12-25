/*
 * PLUGIN DATADIR
 *
 * Italian language file.
 *
 * Author: Gianni
 * Author: Marco (marco.romanelli@protonmail.ch)
 */

 theUILang.DataDir		= "Salva in";
 theUILang.DataDirMove		= "Sposta i file dati";
 theUILang.datadirDlgCaption	= "Cartella dati del torrent";
 theUILang.datadirDirNotFound	= "Plugin 'DataDir': Cartella non valida";
 theUILang.datadirSetDirFail	= "Plugin 'DataDir': Operazione fallita";
 theUILang.datadirStoppedAfterCheck	= "Plugin DataDir: la cartella è stata cambiata, ma rTorrent ha interrotto il download perché la verifica degli hash non vi ha trovato tutti i dati";
 theUILang.datadirRollbackClaimInactive	= "Ripristino sospeso. Il blocco del torrent non è più attivo";
 theUILang.datadirRollbackPathsAmbiguous	= "Ripristino sospeso. I percorsi della vecchia attività sono ambigui";
 theUILang.datadirRollbackMoveMismatch	= "Ripristino sospeso. La presenza della ricevuta non corrisponde all’opzione di spostamento dei file";
 theUILang.datadirRollbackDirectoryChanged	= "Spostamento sospeso. La cartella del torrent è cambiata";

thePlugins.get("datadir").langLoaded();
