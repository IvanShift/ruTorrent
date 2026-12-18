/*
 * PLUGIN RETRACKERS
 *
 * Slovak language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Add Announce URLs";
 theUILang.retrackersDel	= "Remove Announce URLs";
 theUILang.dontAddToPrivate	= "Don't touch private torrents";
 theUILang.addToBegin		= "Add announce URLs to the beginning of the trackers list";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: úložisko relácie odmietlo pridať do frontu torrenty v počte %s. Opravte úložisko relácie, potom na serveri spustite %s, skontrolujte kandidátov a príkaz spustite znova s voľbou --apply. Metadáta existujúcich torrentov zostanú zachované.";
 theUILang.retrackersTerminalJobs	= "Retrackers: počet úloh vo fronte, ktoré vyčerpali všetky pokusy: %s. Už sa automaticky nezopakujú. Po odstránení príčiny spustite na serveri %s a zobrazte zoznam úloh. Ak chcete obnoviť jednu úlohu, príkaz spustite znova s jej hashom zo zoznamu a voľbou --apply.";

 theUILang.retrackersSuppress	= "Neoznamovať zodpovedajúcim trackerom";
 theUILang.retrackersSuppressPatterns	= "Vzory URL trackerov, ktoré sa majú vypnúť";
 theUILang.retrackersSuppressFailed	= "Nepodarilo sa vypnúť trackery.";
 theUILang.retrackersSuppressAmbiguous	= "Niektoré kópie toho istého trackera sú zapnuté a iné vypnuté. Podrobnosti nájdete v protokole. Vypnite všetky kópie, odstráňte duplikát alebo zmeňte obsah poľa „Vzory URL trackerov, ktoré sa majú vypnúť“.";
 theUILang.retrackersSuppressBusy	= "Retrackers práve aktualizuje torrenty; nastavenia sa neuložili. Skúste to znova o chvíľu.";
 theUILang.retrackersSettingsBusy	= "Práve prebieha iné ukladanie nastavení Retrackers; nastavenia sa neuložili. Skúste to znova o chvíľu.";
 theUILang.retrackersSuppressRestart	= "Po reštarte rTorrentu torrenty pridané pred ďalším otvorením ruTorrentu alebo pred spustením php/initplugins.php, ak ho spúšťa rTorrent, dovtedy oznamujú zodpovedajúcim trackerom.";

thePlugins.get("retrackers").langLoaded();
