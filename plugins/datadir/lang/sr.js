/*
 * PLUGIN DATADIR
 *
 * Serbian language file.
 *
 * Author: Zoltan Csala (zcsala021 at gmail dot com)
 */

 theUILang.DataDir		= "Сними у";
 theUILang.DataDirMove		= "Move data files";
 theUILang.datadirDlgCaption	= "Директоријум података за торент";
 theUILang.datadirDirNotFound	= "Додатак DataDir: Погрешан директоријум";
 theUILang.datadirSetDirFail	= "Додатак DataDir: rXMLRPCRequest() није успео";
 theUILang.datadirStoppedAfterCheck	= "Додатак DataDir: директоријум је промењен, али је rTorrent зауставио преузимање јер провера хешева у њему није пронашла све податке";
 theUILang.datadirRollbackClaimInactive	= "Поништавање измена је паузирано. Закључавање торента више није активно";
 theUILang.datadirRollbackPathsAmbiguous	= "Поништавање измена је паузирано. Путање у старом задатку су двосмислене";
 theUILang.datadirRollbackMoveMismatch	= "Поништавање измена је паузирано. Постојање потврде не одговара ознаци за премештање датотека";
 theUILang.datadirRollbackDirectoryChanged	= "Премештање је паузирано. Директоријум торента је промењен";

thePlugins.get("datadir").langLoaded();
