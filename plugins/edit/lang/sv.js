/*
 * PLUGIN EDIT
 *
 * Swedish language file.
 *
 * Author: Magnus Holm (holmen@brasse.se)
 */

 theUILang.EditTrackers			= "Redigera torrent...";
 theUILang.EditTorrentProperties	= "Torrentegenskaper";
 theUILang.errorAddTorrent		= "Fel när torrentfilen lades till";
 theUILang.errorWriteTorrent		= "Fel vid skrivning till torrentfil";
 theUILang.errorReadTorrent		= "Fel vid läsning av torrentfil";
 theUILang.cantFindTorrent		= "Källfil (.torrent) för denna nedladdning kunde inte hittas."

// English fallback until these recovery notices are translated.
 theUILang.editPreflightFailed		= "Ändringen avvisades innan torrenten togs bort";
 theUILang.editEraseFailed		= "rTorrent rapporterade ett fel vid borttagningen. Återställningskopian med ändringarna har sparats";
 theUILang.editEraseUnknown		= "Resultatet av borttagningen är okänt. Återställningskopian med ändringarna har sparats";
 theUILang.editReloadPending		= "Väntar på bekräftelse på att torrenten har lästs in på nytt. Återställningskopian med ändringarna har sparats";

thePlugins.get("edit").langLoaded();
