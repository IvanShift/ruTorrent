/*
 * PLUGIN RETRACKERS
 *
 * English language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Add Announce URLs";
 theUILang.retrackersDel	= "Remove Announce URLs";
 theUILang.dontAddToPrivate	= "Don't touch private torrents";
 theUILang.addToBegin		= "Add announce URLs to the beginning of the tracker list";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: session storage refused queue admission for %s torrent(s). Repair session storage, then run %s on the server to review candidates and rerun with --apply. Existing torrent metadata is preserved.";
 theUILang.retrackersTerminalJobs	= "Retrackers: queued jobs that used up their retries: %s. They are no longer retried automatically. After fixing the cause, run %s on the server to list them, then rerun it with a listed hash and --apply to reset one.";

 theUILang.retrackersSuppress	= "Do not announce to matching trackers";
 theUILang.retrackersSuppressPatterns	= "Tracker URL patterns to suppress";
 theUILang.retrackersSuppressFailed	= "Could not apply tracker suppression.";
 theUILang.retrackersSuppressAmbiguous	= "Some copies of the same tracker are enabled and others are disabled. See the log for details. Disable all copies, remove the duplicate, or change the “Tracker URL patterns to suppress” field.";
 theUILang.retrackersSuppressBusy	= "Retrackers is busy updating torrents; settings were not saved. Try again in a moment.";
 theUILang.retrackersSettingsBusy	= "Another Retrackers settings save is already in progress; settings were not saved. Try again in a moment.";
 theUILang.retrackersSuppressRestart	= "After an rTorrent restart, torrents added before ruTorrent is next opened, or before php/initplugins.php runs if rTorrent starts it, announce to matching trackers until then.";

thePlugins.get("retrackers").langLoaded();
