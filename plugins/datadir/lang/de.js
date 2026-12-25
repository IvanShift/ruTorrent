/*
 * PLUGIN DATADIR
 *
 * German language file.
 *
 * Author: Dario Rugani (kontakt@rugani.de)
 */

 theUILang.DataDir		= "Speichern unter";
 theUILang.DataDirMove		= "Verschiebe Daten";
 theUILang.datadirDlgCaption	= "Torrent Daten Verzeichnis";
 theUILang.datadirDirNotFound	= "DataDir plugin: Ungültiges Verzeichnis";
 theUILang.datadirSetDirFail	= "DataDir plugin: Operation fehlgeschlagen";
 theUILang.datadirStoppedAfterCheck	= "DataDir-Plugin: Das Verzeichnis wurde geändert. rTorrent hat den Download gestoppt, weil bei der Hash-Prüfung dort Daten fehlten";
 theUILang.datadirRollbackClaimInactive	= "Rücknahme pausiert. Die Sperre für den Torrent ist nicht mehr aktiv";
 theUILang.datadirRollbackPathsAmbiguous	= "Rücknahme pausiert. Die Pfade im alten Auftrag sind mehrdeutig";
 theUILang.datadirRollbackMoveMismatch	= "Rücknahme pausiert. Ob eine Quittung vorliegt, passt nicht zur Einstellung für das Verschieben von Dateien";
 theUILang.datadirRollbackDirectoryChanged	= "Verschieben pausiert. Das Verzeichnis des Torrents hat sich geändert";

thePlugins.get("datadir").langLoaded();
