/*
 * PLUGIN RETRACKERS
 *
 * Hungarian language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Add Announce URLs";
 theUILang.retrackersDel	= "Remove Announce URLs";
 theUILang.dontAddToPrivate	= "Don't touch private torrents";
 theUILang.addToBegin		= "Add announce URLs to the beginning of the trackers list";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: a munkamenet-tároló megtagadta %s torrent várólistára helyezését. Javítsa meg a munkamenet-tárolót, majd futtassa a kiszolgálón a következőt az érintett torrentek ellenőrzéséhez: %s. Ezután futtassa újra a parancsot az --apply kapcsolóval. A meglévő torrentek metaadatai megmaradnak.";
 theUILang.retrackersTerminalJobs	= "Retrackers: %s várólistán lévő feladat kimerítette az újrapróbálkozási lehetőségeit. Ezek a feladatok nem indulnak újra automatikusan. Hárítsa el a hiba okát, majd a lista megjelenítéséhez futtassa a kiszolgálón ezt a parancsot: %s. Egy feladat visszaállításához futtassa újra a parancsot az érintett feladat listában szereplő hash-értékével és az --apply kapcsolóval.";

 theUILang.retrackersSuppress	= "Ne küldjön bejelentést az egyező trackereknek";
 theUILang.retrackersSuppressPatterns	= "A letiltandó trackerek URL-mintái";
 theUILang.retrackersSuppressFailed	= "Nem sikerült alkalmazni a trackerek letiltását.";
 theUILang.retrackersSuppressAmbiguous	= "Ugyanannak a trackernek egyes példányai engedélyezve, mások letiltva vannak. A részletek a naplóban találhatók. Tiltsa le az összes példányt, törölje a másodpéldányt, vagy módosítsa az „A letiltandó trackerek URL-mintái” mező tartalmát.";
 theUILang.retrackersSuppressBusy	= "A Retrackers éppen torrenteket frissít; a beállítások nem lettek mentve. Próbálja újra egy kis idő múlva.";
 theUILang.retrackersSettingsBusy	= "A Retrackers beállításainak egy másik mentése már folyamatban van; a beállítások nem lettek mentve. Próbálja újra egy kis idő múlva.";
 theUILang.retrackersSuppressRestart	= "Az rTorrent újraindítása után a ruTorrent következő megnyitása vagy, ha az rTorrent indítja, a php/initplugins.php futása előtt hozzáadott torrentek addig bejelentést küldenek az egyező trackereknek.";

thePlugins.get("retrackers").langLoaded();
