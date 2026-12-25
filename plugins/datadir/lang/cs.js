/*
 * PLUGIN DATADIR
 *
 * Czech language file.
 *
 * Author:
 */

 theUILang.DataDir		= "Save to";
 theUILang.DataDirMove		= "Move data files";
 theUILang.datadirDlgCaption	= "Torrent Data Directory";
 theUILang.datadirDirNotFound	= "DataDir plugin: Invalid directory";
 theUILang.datadirSetDirFail	= "DataDir plugin: Operation fail";
 theUILang.datadirStoppedAfterCheck	= "Plugin DataDir: adresář byl změněn, ale rTorrent zastavil stahování, protože kontrola hashů v něm nenašla všechna data";
 theUILang.datadirRollbackClaimInactive	= "Vrácení změn pozastaveno. Zámek torrentu už není aktivní";
 theUILang.datadirRollbackPathsAmbiguous	= "Vrácení změn pozastaveno. Cesty ve staré úloze jsou nejednoznačné";
 theUILang.datadirRollbackMoveMismatch	= "Vrácení změn pozastaveno. Přítomnost potvrzení neodpovídá příznaku přesunu souborů";
 theUILang.datadirRollbackDirectoryChanged	= "Přesun pozastaven. Adresář torrentu se změnil";

thePlugins.get("datadir").langLoaded();
