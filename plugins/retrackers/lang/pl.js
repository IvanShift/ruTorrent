/*
 * PLUGIN RETRACKERS
 *
 * Polish language file.
 *
 * Author: Dare (piczok@gmail.com)
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Dodaj adresy trackerów";
 theUILang.retrackersDel	= "Usuń adresy trackerów";
 theUILang.dontAddToPrivate	= "Nie modyfikuj prywatnych torrentów";
 theUILang.addToBegin		= "Dodaj adresy na początku listy";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: magazyn sesji odmówił dodania do kolejki torrentów w liczbie %s. Napraw magazyn sesji, następnie uruchom %s na serwerze, aby przejrzeć kwalifikujące się torrenty, i ponownie uruchom polecenie z opcją --apply. Metadane istniejących torrentów zostają zachowane.";
 theUILang.retrackersTerminalJobs	= "Retrackers: liczba zadań w kolejce, dla których wyczerpano limit ponowień: %s. Zadania te nie będą już ponawiane automatycznie. Po usunięciu przyczyny uruchom na serwerze %s, aby wyświetlić listę. Aby zresetować wybrane zadanie, uruchom polecenie ponownie z jego hashem z listy i opcją --apply.";

 theUILang.retrackersSuppress	= "Nie wysyłaj zgłoszeń do pasujących trackerów";
 theUILang.retrackersSuppressPatterns	= "Wzorce adresów URL trackerów do wyłączenia";
 theUILang.retrackersSuppressFailed	= "Nie udało się zastosować wyłączenia trackerów.";
 theUILang.retrackersSuppressAmbiguous	= "Niektóre kopie tego samego trackera są włączone, a inne wyłączone. Szczegóły znajdziesz w dzienniku. Wyłącz wszystkie kopie, usuń duplikat lub zmień zawartość pola „Wzorce adresów URL trackerów do wyłączenia”.";
 theUILang.retrackersSuppressBusy	= "Retrackers aktualizuje teraz torrenty; ustawienia nie zostały zapisane. Spróbuj ponownie za chwilę.";
 theUILang.retrackersSettingsBusy	= "Trwa już inne zapisywanie ustawień Retrackers; ustawienia nie zostały zapisane. Spróbuj ponownie za chwilę.";
 theUILang.retrackersSuppressRestart	= "Po ponownym uruchomieniu rTorrenta torrenty dodane przed kolejnym otwarciem ruTorrenta lub przed uruchomieniem php/initplugins.php, jeśli uruchamia go rTorrent, do tego czasu wysyłają zgłoszenia do pasujących trackerów.";

thePlugins.get("retrackers").langLoaded();
