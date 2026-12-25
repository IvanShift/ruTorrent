/*
 * PLUGIN DATADIR
 *
 * Spanish language file.
 *
 * Author:
 */

 theUILang.DataDir		= "Guardar en";
 theUILang.DataDirMove		= "Mover datos";
 theUILang.datadirDlgCaption	= "Directorio de datos del Torrent";
 theUILang.datadirDirNotFound	= "DataDir plugin: Directorio inválido";
 theUILang.datadirSetDirFail	= "DataDir plugin: Operación fallida";
 theUILang.datadirStoppedAfterCheck	= "Complemento DataDir: se cambió el directorio, pero rTorrent detuvo la descarga porque la comprobación de hashes no encontró todos los datos en ese directorio";
 theUILang.datadirRollbackClaimInactive	= "Reversión en pausa. El bloqueo del torrent ya no está activo";
 theUILang.datadirRollbackPathsAmbiguous	= "Reversión en pausa. Las rutas de la tarea antigua son ambiguas";
 theUILang.datadirRollbackMoveMismatch	= "Reversión en pausa. La presencia de un recibo no coincide con la opción de mover archivos";
 theUILang.datadirRollbackDirectoryChanged	= "Traslado en pausa. El directorio del torrent ha cambiado";

thePlugins.get("datadir").langLoaded();
