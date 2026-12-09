/*
 * PLUGIN RETRACKERS
 *
 * Spanish language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Add Announce URLs";
 theUILang.retrackersDel	= "Remove Announce URLs";
 theUILang.dontAddToPrivate	= "Don't touch private torrents";
 theUILang.addToBegin		= "Add announce URLs to the beginning of the trackers list";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: el almacenamiento de la sesión rechazó añadir %s torrents a la cola. Repare el almacenamiento de la sesión y ejecute %s en el servidor para revisar los candidatos. Después, vuelva a ejecutar el comando con --apply. Se conservan los metadatos de los torrents existentes.";
 theUILang.retrackersTerminalJobs	= "Retrackers: tareas en cola que agotaron los reintentos: %s. Ya no se reintentarán automáticamente. Tras corregir la causa, ejecute %s en el servidor para ver la lista. Para restablecer una tarea, vuelva a ejecutar el comando con un hash de la lista y la opción --apply.";

 theUILang.retrackersSuppress	= "No enviar anuncios a los rastreadores coincidentes";
 theUILang.retrackersSuppressPatterns	= "Patrones de URL de los rastreadores que se desactivarán";
 theUILang.retrackersSuppressFailed	= "No se pudo aplicar la desactivación de rastreadores.";
 theUILang.retrackersSuppressAmbiguous	= "Algunas copias del mismo tracker están activadas y otras desactivadas. Consulta el registro para más detalles. Desactiva todas las copias, elimina el duplicado o cambia el valor del campo «Patrones de URL de los rastreadores que se desactivarán».";
 theUILang.retrackersSuppressBusy	= "Retrackers está actualizando torrents; la configuración no se ha guardado. Inténtalo de nuevo en un momento.";
 theUILang.retrackersSettingsBusy	= "Ya hay otro guardado de la configuración de Retrackers en curso; la configuración no se ha guardado. Inténtalo de nuevo en un momento.";
 theUILang.retrackersSuppressRestart	= "Tras reiniciar rTorrent, los torrents añadidos antes de volver a abrir ruTorrent, o antes de que se ejecute php/initplugins.php si rTorrent lo inicia, envían anuncios a los rastreadores coincidentes hasta entonces.";

thePlugins.get("retrackers").langLoaded();
