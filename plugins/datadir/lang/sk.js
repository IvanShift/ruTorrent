/*
 * PLUGIN DATADIR
 *
 * Slovak language file.
 *
 * Author:
 */

 theUILang.DataDir		= "Save to";
 theUILang.DataDirMove		= "Move data files";
 theUILang.datadirDlgCaption	= "Torrent Data Directory";
 theUILang.datadirDirNotFound	= "DataDir plugin: Invalid directory";
 theUILang.datadirSetDirFail	= "DataDir plugin: Operation fail";
 theUILang.datadirStoppedAfterCheck	= "Doplnok DataDir: priečinok bol zmenený, ale rTorrent zastavil sťahovanie, pretože kontrola hashov v ňom nenašla všetky údaje";
 theUILang.datadirRollbackClaimInactive	= "Vrátenie zmien je pozastavené. Zámok torrentu už nie je aktívny";
 theUILang.datadirRollbackPathsAmbiguous	= "Vrátenie zmien je pozastavené. Cesty v starej úlohe sú nejednoznačné";
 theUILang.datadirRollbackMoveMismatch	= "Vrátenie zmien je pozastavené. Prítomnosť potvrdenia nezodpovedá príznaku presunu súborov";
 theUILang.datadirRollbackDirectoryChanged	= "Presun je pozastavený. Priečinok torrentu sa zmenil";

thePlugins.get("datadir").langLoaded();
