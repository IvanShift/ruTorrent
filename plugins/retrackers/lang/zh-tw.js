/*
 * PLUGIN RETRACKERS
 *
 * Chinese Traditional language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Add Announce URLs";
 theUILang.retrackersDel	= "Remove Announce URLs";
 theUILang.dontAddToPrivate	= "Don't touch private torrents";
 theUILang.addToBegin		= "Add announce URLs to the beginning of the trackers list";
 theUILang.retrackersEnqueueRefusals	= "Retrackers：工作階段儲存空間拒絕將 %s 個種子加入佇列。請修復工作階段儲存空間，然後在伺服器上執行 %s 檢查候選種子，再加上 --apply 重新執行該命令。現有種子的中繼資料會保留。";
 theUILang.retrackersTerminalJobs	= "Retrackers：佇列中已有 %s 項工作用完重試次數。這些工作將不再自動重試。排除問題後，請在伺服器上執行 %s 查看清單。若要重設其中一項工作，請加上清單中對應的雜湊值與 --apply 選項，再次執行該指令。";

 theUILang.retrackersSuppress	= "不向相符的 Tracker 傳送通告";
 theUILang.retrackersSuppressPatterns	= "要停用的 Tracker URL 比對模式";
 theUILang.retrackersSuppressFailed	= "無法套用 Tracker 停用設定。";
 theUILang.retrackersSuppressAmbiguous	= "同一個 Tracker 的部分副本已啟用，其他副本已停用。詳情請查看日誌。請停用所有副本、移除重複項目或修改「要停用的 Tracker URL 比對模式」欄位中的內容。";
 theUILang.retrackersSuppressBusy	= "Retrackers 正在更新種子，設定未儲存。請稍後再試。";
 theUILang.retrackersSettingsBusy	= "另一項 Retrackers 設定儲存作業正在進行中，設定未儲存。請稍後再試。";
 theUILang.retrackersSuppressRestart	= "rTorrent 重新啟動後，在下次開啟 ruTorrent 或執行 php/initplugins.php（若由 rTorrent 啟動）之前加入的種子，在此之前會向相符的 Tracker 傳送通告。";

thePlugins.get("retrackers").langLoaded();
