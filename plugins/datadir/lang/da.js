/*
 * PLUGIN DATADIR
 *
 * Danish language file.
 *
 * Author:
 */

 theUILang.DataDir		= "Save to";
 theUILang.DataDirMove		= "Move data files";
 theUILang.datadirDlgCaption	= "Torrent Data Directory";
 theUILang.datadirDirNotFound	= "DataDir plugin: Invalid directory";
 theUILang.datadirSetDirFail	= "DataDir plugin: Operation fail";
 theUILang.datadirStoppedAfterCheck	= "DataDir-plugin: Mappen blev ændret, men rTorrent stoppede downloadet, fordi hashkontrollen ikke fandt alle dataene i mappen";
 theUILang.datadirRollbackClaimInactive	= "Tilbagerulning sat på pause. Torrentens lås er ikke længere aktiv";
 theUILang.datadirRollbackPathsAmbiguous	= "Tilbagerulning sat på pause. Stierne i den gamle opgave er tvetydige";
 theUILang.datadirRollbackMoveMismatch	= "Tilbagerulning sat på pause. Tilstedeværelsen af en kvittering stemmer ikke overens med indstillingen for flytning af filer";
 theUILang.datadirRollbackDirectoryChanged	= "Flytning sat på pause. Torrentens mappe er ændret";

thePlugins.get("datadir").langLoaded();
