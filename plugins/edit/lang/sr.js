/*
 * PLUGIN EDIT
 *
 * Serbian language file.
 *
 * Author: Zoltan Csala (zcsala021 at gmail dot com)
 */

 theUILang.EditTrackers			= "Уреди торент...";
 theUILang.EditTorrentProperties	= "Својства торента";
 theUILang.errorAddTorrent		= "Грешка код додавања датотеке торенту";
 theUILang.errorWriteTorrent		= "Грешка код писања торент-датотеке";
 theUILang.errorReadTorrent		= "Грешка код читања торент-датотеке";
 theUILang.cantFindTorrent		= "Изворна торент-датотека за овај низтовар није нађена."

// English fallback until these recovery notices are translated.
 theUILang.editPreflightFailed		= "Измена је одбијена пре уклањања торента";
 theUILang.editEraseFailed		= "rTorrent је пријавио грешку при уклањању. Копија за опоравак са изменама је сачувана";
 theUILang.editEraseUnknown		= "Исход уклањања је непознат. Копија за опоравак са изменама је сачувана";
 theUILang.editReloadPending		= "Чека се потврда поновног учитавања. Копија за опоравак са изменама је сачувана";

thePlugins.get("edit").langLoaded();
