/*
 * PLUGIN DATADIR
 *
 * Polish language file.
 *
 * Author: Dare (piczok@gmail.com)
 */

 theUILang.DataDir		= "Przenieś do";
 theUILang.DataDirMove		= "Przenieś dane";
 theUILang.datadirDlgCaption	= "Katalog danych torrenta";
 theUILang.datadirDirNotFound	= "Wtyczka datadir: Nieprawidłowy katalog";
 theUILang.datadirSetDirFail	= "Wtyczka datadir: Operacja nie powiodła się";
 theUILang.datadirStoppedAfterCheck	= "Wtyczka DataDir: katalog został zmieniony, ale rTorrent zatrzymał pobieranie, ponieważ weryfikacja sum kontrolnych nie znalazła w nim wszystkich danych";
 theUILang.datadirRollbackClaimInactive	= "Wycofywanie zmian wstrzymane. Blokada torrenta nie jest już aktywna";
 theUILang.datadirRollbackPathsAmbiguous	= "Wycofywanie zmian wstrzymane. Ścieżki w starym zadaniu są niejednoznaczne";
 theUILang.datadirRollbackMoveMismatch	= "Wycofywanie zmian wstrzymane. Obecność potwierdzenia nie zgadza się z ustawieniem przenoszenia plików";
 theUILang.datadirRollbackDirectoryChanged	= "Przenoszenie wstrzymane. Katalog torrenta się zmienił";

thePlugins.get("datadir").langLoaded();
