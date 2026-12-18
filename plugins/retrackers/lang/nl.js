/*
 * PLUGIN RETRACKERS
 *
 * Dutch language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Add Announce URLs";
 theUILang.retrackersDel	= "Remove Announce URLs";
 theUILang.dontAddToPrivate	= "Don't touch private torrents";
 theUILang.addToBegin		= "Add announce URLs to the beginning of the trackers list";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: de sessieopslag heeft geweigerd %s torrents in de wachtrij te plaatsen. Herstel de sessieopslag, voer daarna %s uit op de server om de betrokken torrents te bekijken en voer de opdracht opnieuw uit met --apply. De metagegevens van bestaande torrents blijven behouden.";
 theUILang.retrackersTerminalJobs	= "Retrackers: aantal taken in de wachtrij waarvoor het maximumaantal pogingen is bereikt: %s. Deze taken worden niet meer automatisch opnieuw uitgevoerd. Verhelp de oorzaak en voer daarna %s uit op de server om de lijst te bekijken. Voer de opdracht opnieuw uit met een hash uit de lijst en --apply om die taak terug te zetten.";

 theUILang.retrackersSuppress	= "Geen aankondigingen naar overeenkomende trackers sturen";
 theUILang.retrackersSuppressPatterns	= "URL-patronen van uit te schakelen trackers";
 theUILang.retrackersSuppressFailed	= "Uitschakelen van trackers kon niet worden toegepast.";
 theUILang.retrackersSuppressAmbiguous	= "Sommige kopieën van dezelfde tracker zijn ingeschakeld en andere uitgeschakeld. Raadpleeg het logboek voor details. Schakel alle kopieën uit, verwijder het duplicaat of wijzig het veld “URL-patronen van uit te schakelen trackers”.";
 theUILang.retrackersSuppressBusy	= "Retrackers is bezig torrents bij te werken; de instellingen zijn niet opgeslagen. Probeer het zo opnieuw.";
 theUILang.retrackersSettingsBusy	= "Er is al een andere opslagbewerking voor de Retrackers-instellingen bezig; de instellingen zijn niet opgeslagen. Probeer het zo opnieuw.";
 theUILang.retrackersSuppressRestart	= "Na een herstart van rTorrent sturen torrents die worden toegevoegd voordat ruTorrent opnieuw wordt geopend, of voordat php/initplugins.php draait als rTorrent het start, tot dan aankondigingen naar overeenkomende trackers.";

thePlugins.get("retrackers").langLoaded();
