/*
 * PLUGIN RETRACKERS
 *
 * Chinese Simplified language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "增加 Announce URLs";
 theUILang.retrackersDel	= "移除 Announce URLs";
 theUILang.dontAddToPrivate	= "不要修改私有的 torrents";
 theUILang.addToBegin		= "将 announce URLs 添加到 trackers 列表的开头";
 theUILang.retrackersEnqueueRefusals	= "Retrackers：会话存储拒绝将 %s 个种子加入队列。请修复会话存储，然后在服务器上运行 %s 查看候选种子，再加上 --apply 重新运行该命令。现有种子的元数据会保留。";
 theUILang.retrackersTerminalJobs	= "Retrackers：队列中已有 %s 个任务用完重试次数。这些任务不会再自动重试。解决问题后，请在服务器上运行 %s 查看列表。要重置某个任务，请带上列表中对应的哈希值和 --apply 选项再次运行该命令。";

 theUILang.retrackersSuppress	= "不向匹配的 Tracker 发送通告";
 theUILang.retrackersSuppressPatterns	= "要停用的 Tracker URL 匹配模式";
 theUILang.retrackersSuppressFailed	= "无法应用 Tracker 停用设置。";
 theUILang.retrackersSuppressAmbiguous	= "同一个 Tracker 的部分副本已启用，其他副本已禁用。详情请查看日志。请禁用所有副本、移除重复项或修改“要停用的 Tracker URL 匹配模式”字段中的内容。";
 theUILang.retrackersSuppressBusy	= "Retrackers 正在更新种子，设置未保存。请稍后重试。";
 theUILang.retrackersSettingsBusy	= "另一项 Retrackers 设置保存操作正在进行中，设置未保存。请稍后重试。";
 theUILang.retrackersSuppressRestart	= "rTorrent 重启后，在下次打开 ruTorrent 或运行 php/initplugins.php（若由 rTorrent 启动）之前添加的种子会在此之前向匹配的 Tracker 发送通告。";

thePlugins.get("retrackers").langLoaded();
