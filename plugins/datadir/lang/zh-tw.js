/*
 * PLUGIN DATADIR
 *
 * Chinese Traditional language file.
 *
 * Author:
 */

 theUILang.DataDir		= "Save to";
 theUILang.DataDirMove		= "Move data files";
 theUILang.datadirDlgCaption	= "Torrent Data Directory";
 theUILang.datadirDirNotFound	= "DataDir plugin: Invalid directory";
 theUILang.datadirSetDirFail	= "DataDir plugin: Operation fail";
 theUILang.datadirStoppedAfterCheck	= "DataDir 外掛程式：目錄已變更，但雜湊檢查未在該目錄中找到完整資料，rTorrent 已停止下載";
 theUILang.datadirRollbackClaimInactive	= "已暫停回復。Torrent 鎖定已失效";
 theUILang.datadirRollbackPathsAmbiguous	= "已暫停回復。舊工作中的路徑有歧義";
 theUILang.datadirRollbackMoveMismatch	= "已暫停回復。回條的有無與檔案移動旗標不符";
 theUILang.datadirRollbackDirectoryChanged	= "已暫停移動。Torrent 資料目錄已變更";

thePlugins.get("datadir").langLoaded();
