/*
 * PLUGIN RUTRACKER_CHECK
 *
 * Norwegian (nynorsk) language file.
 *
 * Author: jakobbg (jakob@grimstveit.no)
 */

 theUILang.checkTorrent		= "Søk etter oppdateringar";
 theUILang.checkTorrentRejected	= "Ugyldig førespurnad om å søkje etter oppdateringar";
 theUILang.checkTorrentRefused	= "Klarte ikkje å starte søket etter oppdateringar";
 theUILang.checkTorrentUnexpected	= "Uventa svar på søket etter oppdateringar";
 theUILang.chkHdr		= "Torrent-oppdateringssjekk";
 theUILang.checkedAt		= "Sist sjekka";
 theUILang.checkedResult	= "Resultat";
 theUILang.chkResults		= [
 				  "Pågår",
 				  "Oppdatert",
 				  "Oppdatering ikkje nødvendig",
 				  "Sannsynlegvis sletta",
 				  "Tilgangsfeil med trackeren oppstod",
 				  "Kommunikasjonsfeil med rTorrent oppstod",
 				  "Ikkje nødvendig",
 				  "Ignorert",
 				  "Waiting for metadata",
 				  "Absorbed by another topic — resolve manually"
 				  ];
 theUILang.chkMessages		= {
 				  "superseded":	"Den gjeldande versjonen av dette emnet finst allereie i klienten: %s",
 				  "deleting":	"Emnet manglar i forumlista; stadfestingsrunde %s",
 				  "topic-status": "Emnestatus %s: lukka, ikkje godkjent eller eit duplikat",
				  "successor-missing": "Erstatningstorrenten %s manglar. Søket etter oppdateringar vert gjort på nytt",
 				  "fuse":	"Trackeren %s ser ut til å vere utilgjengeleg; sjekken er utsett"
 				  };

thePlugins.get("rutracker_check").langLoaded();
