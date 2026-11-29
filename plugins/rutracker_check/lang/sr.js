/*
 * PLUGIN RUTRACKER_CHECK
 *
 * Serbian language file.
 *
 * Author:
 */

 theUILang.checkTorrent		= "Check for Update";
 theUILang.checkTorrentRejected	= "Неважећи захтев за проверу ажурирања";
 theUILang.checkTorrentRefused	= "Провера ажурирања није могла да се покрене";
 theUILang.checkTorrentUnexpected	= "Неочекиван одговор при провери ажурирања";
 theUILang.chkHdr		= "Torrent Update Check";
 theUILang.checkedAt		= "Last Checked";
 theUILang.checkedResult	= "Result";
 theUILang.chkResults		= [
 				  "In progress",
 				  "Updated",
 				  "No update required",
 				  "Probably deleted",
 				  "Error accessing the tracker",
 				  "Error interacting with rTorrent",
 				  "No need",
 				  "Ignored",
 				  "Чекање на метаподатке",
 				  "Припојено другој теми — реши ручно"
 				  ];
 theUILang.chkMessages		= {
 				  "superseded":	"Тренутна верзија ове теме је већ у клијенту: %s",
 				  "deleting":	"Теме нема на листи форума; циклус потврђивања %s",
 				  "topic-status": "Статус теме %s: затворена, неодобрена или дупликат",
				  "successor-missing": "Заменски торент %s недостаје. Провера ажурирања ће се поновити",
 				  "fuse":	"Изгледа да је трекер %s недоступан; провера је одложена"
 				  };

thePlugins.get("rutracker_check").langLoaded();
