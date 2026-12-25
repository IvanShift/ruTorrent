/*
 * PLUGIN DATADIR
 *
 * Swedish language file.
 *
 * Author: Magnus Holm (holmen@brasse.se)
 */

 theUILang.DataDir		= "Spara till";
 theUILang.DataDirMove		= "Flytta filer";
 theUILang.datadirDlgCaption	= "Torrentdatakatalog";
 theUILang.datadirDirNotFound	= "DataDir insticksprogram: Felaktig katalog";
 theUILang.datadirSetDirFail	= "DataDir insticksprogram: Opreationen misslyckades";
 theUILang.datadirStoppedAfterCheck	= "DataDir-plugin: Mappen ändrades, men rTorrent stoppade hämtningen eftersom hashkontrollen inte hittade alla data där";
 theUILang.datadirRollbackClaimInactive	= "Återställningen pausad. Låset på torrenten är inte längre aktivt";
 theUILang.datadirRollbackPathsAmbiguous	= "Återställningen pausad. Sökvägarna i det gamla jobbet är tvetydiga";
 theUILang.datadirRollbackMoveMismatch	= "Återställningen pausad. Förekomsten av ett kvitto stämmer inte med inställningen för filflytt";
 theUILang.datadirRollbackDirectoryChanged	= "Flytten pausad. Torrentens mapp har ändrats";

thePlugins.get("datadir").langLoaded();
