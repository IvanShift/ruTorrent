/*
 * PLUGIN RETRACKERS
 *
 * Danish language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Add Announce URLs";
 theUILang.retrackersDel	= "Remove Announce URLs";
 theUILang.dontAddToPrivate	= "Don't touch private torrents";
 theUILang.addToBegin		= "Add announce URLs to the beginning of the trackers list";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: Sessionslageret afviste at sætte %s torrents i kø. Reparer sessionslageret, kør derefter %s på serveren for at gennemgå kandidaterne, og kør kommandoen igen med --apply. Metadata for eksisterende torrents bevares.";
 theUILang.retrackersTerminalJobs	= "Retrackers: Antal opgaver i køen, der har opbrugt alle forsøg: %s. Systemet forsøger ikke længere at køre dem automatisk. Ret årsagen, og kør derefter %s på serveren for at få vist listen. Nulstil en opgave ved at køre kommandoen igen med en hash fra listen og --apply.";

 theUILang.retrackersSuppress	= "Annoncér ikke til matchende trackere";
 theUILang.retrackersSuppressPatterns	= "URL-mønstre for trackere, der skal undertrykkes";
 theUILang.retrackersSuppressFailed	= "Kunne ikke anvende undertrykkelse af trackere.";
 theUILang.retrackersSuppressAmbiguous	= "Nogle kopier af samme tracker er aktiveret, mens andre er deaktiveret. Se loggen for detaljer. Deaktiver alle kopier, fjern dubletten, eller ret indholdet i feltet “URL-mønstre for trackere, der skal undertrykkes”.";
 theUILang.retrackersSuppressBusy	= "Retrackers er i gang med at opdatere torrents; indstillingerne blev ikke gemt. Prøv igen om lidt.";
 theUILang.retrackersSettingsBusy	= "En anden lagring af Retrackers-indstillinger er allerede i gang; indstillingerne blev ikke gemt. Prøv igen om lidt.";
 theUILang.retrackersSuppressRestart	= "Efter en genstart af rTorrent annoncerer torrents, der tilføjes, før ruTorrent åbnes igen eller, hvis rTorrent starter php/initplugins.php, før det kører, til matchende trackere indtil da.";

thePlugins.get("retrackers").langLoaded();
