/*
 * PLUGIN RETRACKERS
 *
 * Finnish language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Add Announce URLs";
 theUILang.retrackersDel	= "Remove Announce URLs";
 theUILang.dontAddToPrivate	= "Don't touch private torrents";
 theUILang.addToBegin		= "Add announce URLs to the beginning of the trackers list";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: istuntotallennus esti %s torrentin lisäämisen jonoon. Korjaa istuntotallennus, tarkista sitten ehdokkaat suorittamalla palvelimella %s ja suorita komento uudelleen valitsimella --apply. Nykyisten torrentien metatiedot säilyvät.";
 theUILang.retrackersTerminalJobs	= "Retrackers: Jonossa olevia tehtäviä, joiden yrityskerrat on käytetty loppuun: %s. Niitä ei enää yritetä suorittaa automaattisesti. Korjaa syy ja suorita sitten palvelimella %s nähdäksesi luettelon. Nollaa yksittäinen tehtävä suorittamalla komento uudelleen käyttäen luettelossa olevaa tiivistettä ja valitsinta --apply.";

 theUILang.retrackersSuppress	= "Älä ilmoita täsmääville seurantapalvelimille";
 theUILang.retrackersSuppressPatterns	= "Estettävien seurantapalvelinten URL-mallit";
 theUILang.retrackersSuppressFailed	= "Seurantapalvelinten estoa ei voitu ottaa käyttöön.";

thePlugins.get("retrackers").langLoaded();
