/*
 * PLUGIN RETRACKERS
 *
 * Latvian language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Add Announce URLs";
 theUILang.retrackersDel	= "Remove Announce URLs";
 theUILang.dontAddToPrivate	= "Don't touch private torrents";
 theUILang.addToBegin		= "Add announce URLs to the beginning of the trackers list";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: sesijas krātuve atteicās ievietot rindā %s torrentus. Salabojiet sesijas krātuvi, pēc tam serverī izpildiet %s, lai pārskatītu kandidātus, un vēlreiz izpildiet komandu ar --apply. Esošo torrentu metadati tiek saglabāti.";
 theUILang.retrackersTerminalJobs	= "Retrackers: rindā esošo uzdevumu skaits, kuriem vairs nav atlikušu mēģinājumu: %s. Tos vairs nemēģinās izpildīt automātiski. Novērsiet cēloni un pēc tam serverī izpildiet %s, lai skatītu sarakstu. Lai atiestatītu vienu uzdevumu, izpildiet komandu vēlreiz ar tā kontrolsummu no saraksta un opciju --apply.";

 theUILang.retrackersSuppress	= "Nesūtīt paziņojumus atbilstošajiem trakeriem";
 theUILang.retrackersSuppressPatterns	= "Atspējojamo trakeru URL paraugi";
 theUILang.retrackersSuppressFailed	= "Neizdevās piemērot trakeru atspējošanu.";
 theUILang.retrackersSuppressAmbiguous	= "Dažas viena un tā paša trekera kopijas ir iespējotas, citas atspējotas. Sīkāku informāciju skatiet žurnālā. Atspējojiet visas kopijas, noņemiet dublikātu vai mainiet lauka “Atspējojamo trakeru URL paraugi” saturu.";
 theUILang.retrackersSuppressBusy	= "Retrackers pašlaik atjaunina torentus; iestatījumi netika saglabāti. Mēģiniet vēlreiz pēc brīža.";
 theUILang.retrackersSettingsBusy	= "Pašlaik jau notiek cita Retrackers iestatījumu saglabāšana; iestatījumi netika saglabāti. Mēģiniet vēlreiz pēc brīža.";
 theUILang.retrackersSuppressRestart	= "Pēc rTorrent restartēšanas torrenti, kas pievienoti pirms nākamās ruTorrent atvēršanas vai pirms php/initplugins.php izpildes, ja to palaiž rTorrent, līdz tam sūta paziņojumus atbilstošajiem trakeriem.";

thePlugins.get("retrackers").langLoaded();
