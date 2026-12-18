/*
 * PLUGIN RETRACKERS
 *
 * Norwegian (nynorsk) language file.
 *
 * Author: jakobbg (jakob@grimstveit.no)
 */

 theUILang.retrackers		= "Retrackerar";
 theUILang.retrackersAdd	= "Legg til Announce-URL-ar";
 theUILang.retrackersDel	= "Fjern Announce-URL-ar";
 theUILang.dontAddToPrivate	= "Ikkje rør private torrentar";
 theUILang.addToBegin		= "Legg til announce-URL-ar til byrjinga av tracker-lista";
 theUILang.retrackersEnqueueRefusals	= "Retrackerar: øktlageret avviste å leggje %s torrentar i kø. Reparer øktlageret, køyr så %s på tenaren for å sjå kva torrentar som kan leggjast til, og køyr kommandoen på nytt med --apply. Metadataa til eksisterande torrentar vert tekne vare på.";
 theUILang.retrackersTerminalJobs	= "Retrackerar: Talet på oppgåver i køen som har brukt opp forsøka sine: %s. Dei vert ikkje køyrde på nytt automatisk. Rett årsaka og køyr så %s på tenaren for å sjå lista. Køyr kommandoen på nytt med ein hash frå lista og --apply for å nullstille den oppgåva.";

 theUILang.retrackersSuppress	= "Ikkje kunngjer til sporarar som samsvarar";
 theUILang.retrackersSuppressPatterns	= "Nettadressemønster for sporarar som skal slåast av";
 theUILang.retrackersSuppressFailed	= "Klarte ikkje å slå av sporarane.";
 theUILang.retrackersSuppressAmbiguous	= "Nokre kopiar av same sporar er slått på, andre er slått av. Sjå loggen for detaljar. Slå av alle kopiane, fjern duplikatet eller endra feltet «Nettadressemønster for sporarar som skal slåast av».";
 theUILang.retrackersSuppressBusy	= "Retrackers oppdaterer torrentar no; innstillingane vart ikkje lagra. Prøv igjen om litt.";
 theUILang.retrackersSettingsBusy	= "Ei anna lagring av Retrackers-innstillingar er alt i gang; innstillingane vart ikkje lagra. Prøv igjen om litt.";
 theUILang.retrackersSuppressRestart	= "Etter at rTorrent har starta på nytt, kunngjer torrentar som vert lagde til før ruTorrent vert opna att eller, om rTorrent startar php/initplugins.php, før det køyrer, til sporarar som samsvarar fram til då.";

thePlugins.get("retrackers").langLoaded();
