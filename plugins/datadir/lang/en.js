/*
 * PLUGIN DATADIR
 *
 * English language file.
 *
 * Author:
 */

 theUILang.DataDir		= "Save to";
 theUILang.DataDirMove		= "Move data files";
 theUILang.datadirDlgCaption	= "Torrent Data Directory";
 theUILang.datadirDirNotFound	= "DataDir plugin: Invalid directory";
 theUILang.datadirSetDirFail	= "DataDir plugin: Operation failed";
 theUILang.datadirStoppedAfterCheck	= "DataDir plugin: the directory was changed, but rTorrent stopped the download because its hash check did not find the complete data there";
 theUILang.datadirRollbackClaimInactive	= "Rollback paused. The torrent lock is no longer active";
 theUILang.datadirRollbackPathsAmbiguous	= "Rollback paused. The paths in the legacy job are ambiguous";
 theUILang.datadirRollbackMoveMismatch	= "Rollback paused. The presence of a receipt does not match the file move flag";
 theUILang.datadirRollbackDirectoryChanged	= "Move on hold. The torrent directory has changed";

thePlugins.get("datadir").langLoaded();
