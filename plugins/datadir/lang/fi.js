/*
 * PLUGIN DATADIR
 *
 * Finnish language file.
 *
 * Author:
 */

 theUILang.DataDir		= "Save to";
 theUILang.DataDirMove		= "Move data files";
 theUILang.datadirDlgCaption	= "Torrent Data Directory";
 theUILang.datadirDirNotFound	= "DataDir plugin: Invalid directory";
 theUILang.datadirSetDirFail	= "DataDir plugin: Operation fail";
 theUILang.datadirStoppedAfterCheck	= "DataDir-lisäosa: Kansio vaihdettiin, mutta rTorrent pysäytti latauksen, koska tiivistetarkistus ei löytänyt kansiosta kaikkia tietoja";
 theUILang.datadirRollbackClaimInactive	= "Muutosten kumoaminen keskeytetty. Torrentin lukitus ei ole enää voimassa";
 theUILang.datadirRollbackPathsAmbiguous	= "Muutosten kumoaminen keskeytetty. Vanhan tehtävän polut ovat monitulkintaisia";
 theUILang.datadirRollbackMoveMismatch	= "Muutosten kumoaminen keskeytetty. Kuitin olemassaolo ei vastaa tiedostojen siirtoasetusta";
 theUILang.datadirRollbackDirectoryChanged	= "Siirto keskeytetty. Torrentin kansio on muuttunut";

thePlugins.get("datadir").langLoaded();
