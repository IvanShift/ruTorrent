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
 theUILang.retrackersSuppressBusy	= "A Retrackers éppen torrenteket frissít; a beállítások nem lettek mentve. Próbálja újra egy kis idő múlva.";
 theUILang.retrackersSuppressRestart	= "Az rTorrent újraindítása után azok a torrentek, amelyeket azelőtt adnak hozzá, hogy a ruTorrent újra betöltené a bővítményeit (az rTorrenttel együtt az initplugins.php révén, vagy a ruTorrent megnyitásakor), addig bejelentést küldenek az egyező trackereknek.";

thePlugins.get("retrackers").langLoaded();
