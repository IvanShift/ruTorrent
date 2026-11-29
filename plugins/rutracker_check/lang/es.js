/*
 * PLUGIN RUTRACKER_CHECK
 *
 * Spanish language file.
 *
 * Author:
 */

 theUILang.checkTorrent		= "Check for Update";
 theUILang.checkTorrentRejected	= "Solicitud de comprobación de actualizaciones no válida";
 theUILang.checkTorrentRefused	= "No se pudo iniciar la comprobación de actualizaciones";
 theUILang.checkTorrentUnexpected	= "Respuesta inesperada al comprobar si hay actualizaciones";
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
 				  "Esperando metadatos",
 				  "Absorbido por otro tema — resolver manualmente"
 				  ];
 theUILang.chkMessages		= {
 				  "superseded":	"La versión actual de este tema ya está en rTorrent: %s",
 				  "deleting":	"El tema no aparece en la lista del foro; ciclo de confirmación %s",
 				  "topic-status": "Estado del tema %s: cerrado, no aprobado o duplicado",
				  "successor-missing": "Falta el torrent de sustitución %s. Se volverá a comprobar si hay actualizaciones",
 				  "fuse":	"El tracker %s parece no estar disponible; la comprobación se aplaza"
 				  };

thePlugins.get("rutracker_check").langLoaded();
