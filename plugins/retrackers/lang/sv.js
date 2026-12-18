/*
 * PLUGIN RETRACKERS
 *
 * Swedish language file.
 *
 * Author: Magnus Holm (holmen@brasse.se)
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Lägg till meddelanden";
 theUILang.retrackersDel	= "Ta bort meddelanden";
 theUILang.dontAddToPrivate	= "Påverka ej privata torrents";
 theUILang.addToBegin		= "Lägg till meddelanden i början av listan med trackers";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: sessionslagringen nekade köläggning av %s torrenter. Reparera sessionslagringen, kör sedan %s på servern för att granska kandidaterna och kör kommandot igen med --apply. Befintliga torrenters metadata bevaras.";
 theUILang.retrackersTerminalJobs	= "Retrackers: Antal köade uppgifter som har förbrukat alla sina försök: %s. De körs inte om automatiskt. Åtgärda orsaken och kör sedan %s på servern för att visa listan. Kör kommandot igen med ett hashvärde från listan och --apply för att återställa den uppgiften.";

 theUILang.retrackersSuppress	= "Skicka inga annonseringar till matchande spårare";
 theUILang.retrackersSuppressPatterns	= "URL-mönster för spårare som ska inaktiveras";
 theUILang.retrackersSuppressFailed	= "Det gick inte att tillämpa inaktivering av spårare.";
 theUILang.retrackersSuppressAmbiguous	= "Vissa kopior av samma tracker är aktiverade och andra inaktiverade. Se loggen för detaljer. Inaktivera alla kopior, ta bort dubbletten eller ändra fältet ”URL-mönster för spårare som ska inaktiveras”.";
 theUILang.retrackersSuppressBusy	= "Retrackers uppdaterar torrenter just nu; inställningarna sparades inte. Försök igen om en stund.";
 theUILang.retrackersSettingsBusy	= "En annan sparning av Retrackers-inställningar pågår redan; inställningarna sparades inte. Försök igen om en stund.";
 theUILang.retrackersSuppressRestart	= "Efter en omstart av rTorrent skickar torrenter som läggs till innan ruTorrent öppnas igen, eller innan php/initplugins.php körs om rTorrent startar det, annonseringar till matchande spårare fram till dess.";

thePlugins.get("retrackers").langLoaded();
