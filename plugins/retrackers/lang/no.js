/*
 * PLUGIN RETRACKERS
 *
 * Norwegian language file.
 *
 * Author: nirosa (nirosax@gmail.com)
 */

 theUILang.retrackers		= "Retrackere";
 theUILang.retrackersAdd	= "Legg til Announce-lenker";
 theUILang.retrackersDel	= "Fjern Announce-lenker";
 theUILang.dontAddToPrivate	= "Ikke rør private torrenter";
 theUILang.addToBegin		= "Legg til announce-lenker til begynnelsen av listen med trackere";
 theUILang.retrackersEnqueueRefusals	= "Retrackere: øktlageret avviste å legge %s torrenter i kø. Reparer øktlageret, kjør deretter %s på serveren for å gå gjennom aktuelle torrenter, og kjør kommandoen på nytt med --apply. Metadataene til eksisterende torrenter beholdes.";
 theUILang.retrackersTerminalJobs	= "Retrackere: Antall oppgaver i køen som har brukt opp forsøkene sine: %s. De blir ikke forsøkt på nytt automatisk. Rett årsaken, og kjør deretter %s på serveren for å se listen. Kjør kommandoen på nytt med en hash fra listen og --apply for å tilbakestille den aktuelle oppgaven.";

 theUILang.retrackersSuppress	= "Ikke kunngjør til samsvarende sporere";
 theUILang.retrackersSuppressPatterns	= "URL-mønstre for sporere som skal deaktiveres";
 theUILang.retrackersSuppressFailed	= "Kunne ikke deaktivere sporere.";
 theUILang.retrackersSuppressAmbiguous	= "Noen kopier av samme sporer er slått på, andre er slått av. Se loggen for detaljer. Slå av alle kopiene, fjern duplikatet eller endre feltet «URL-mønstre for sporere som skal deaktiveres».";
 theUILang.retrackersSuppressBusy	= "Retrackers oppdaterer torrenter nå; innstillingene ble ikke lagret. Prøv igjen om litt.";
 theUILang.retrackersSettingsBusy	= "En annen lagring av Retrackers-innstillinger pågår allerede; innstillingene ble ikke lagret. Prøv igjen om litt.";
 theUILang.retrackersSuppressRestart	= "Etter en omstart av rTorrent kunngjør torrenter som legges til før ruTorrent åpnes igjen eller, hvis rTorrent starter php/initplugins.php, før det kjører, til samsvarende sporere frem til da.";

thePlugins.get("retrackers").langLoaded();
