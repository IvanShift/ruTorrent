/*
 * PLUGIN RETRACKERS
 *
 * Czech language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Add Announce URLs";
 theUILang.retrackersDel	= "Remove Announce URLs";
 theUILang.dontAddToPrivate	= "Don't touch private torrents";
 theUILang.addToBegin		= "Add announce URLs to the beginning of the trackers list";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: úložiště relace odmítlo zařadit do fronty torrenty v počtu %s. Opravte úložiště relace, poté na serveru spusťte %s a zkontrolujte kandidáty. Příkaz pak spusťte znovu s volbou --apply. Metadata stávajících torrentů zůstanou zachována.";
 theUILang.retrackersTerminalJobs	= "Retrackers: počet úloh ve frontě, které vyčerpaly všechny pokusy: %s. Automaticky se už nespustí. Po odstranění příčiny spusťte na serveru %s a zobrazte seznam úloh. Chcete-li jednu resetovat, spusťte příkaz znovu s hashem ze seznamu a volbou --apply.";

 theUILang.retrackersSuppress	= "Neoznamovat odpovídajícím trackerům";
 theUILang.retrackersSuppressPatterns	= "Vzory URL trackerů k potlačení";
 theUILang.retrackersSuppressFailed	= "Potlačení trackerů se nepodařilo použít.";
 theUILang.retrackersSuppressAmbiguous	= "Některé kopie stejného trackeru jsou zapnuté a jiné vypnuté. Podrobnosti najdete v protokolu. Vypněte všechny kopie, nebo odstraňte duplicitu či upravte obsah pole „Vzory URL trackerů k potlačení“.";
 theUILang.retrackersSuppressBusy	= "Retrackers právě aktualizuje torrenty; nastavení nebylo uloženo. Zkuste to za chvíli znovu.";
 theUILang.retrackersSettingsBusy	= "Právě probíhá jiné ukládání nastavení Retrackers; nastavení nebylo uloženo. Zkuste to za chvíli znovu.";
 theUILang.retrackersSuppressRestart	= "Po restartu rTorrentu se torrenty přidané před dalším otevřením ruTorrentu nebo před spuštěním php/initplugins.php, pokud jej spouští rTorrent, do té doby ohlašují odpovídajícím trackerům.";

thePlugins.get("retrackers").langLoaded();
