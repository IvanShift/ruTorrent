/*
 * PLUGIN RETRACKERS
 *
 * Russian language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Ретрекеры";
 theUILang.retrackersAdd	= "Добавить анонсеры";
 theUILang.retrackersDel	= "Удалить анонсеры";
 theUILang.dontAddToPrivate	= "Не модифицировать частные раздачи";
 theUILang.addToBegin		= "Добавлять анонсеры в начало списка";
 theUILang.retrackersEnqueueRefusals	= "Ретрекеры: хранилище сессии отказало в постановке %s раздач в очередь. Восстановите хранилище сессии, затем выполните на сервере %s, чтобы проверить кандидатов, и повторите команду с --apply. Метаданные существующих раздач сохраняются.";
 theUILang.retrackersTerminalJobs	= "Ретрекеры: заданий очереди с исчерпанными попытками — %s; автоматически они больше не повторяются. Устраните причину, затем выполните на сервере %s, чтобы увидеть список, и повторите команду с хешем из списка и --apply, чтобы сбросить задание.";

 theUILang.retrackersSuppress	= "Не опрашивать подходящие трекеры";
 theUILang.retrackersSuppressPatterns	= "Шаблоны URL трекеров, которые не нужно опрашивать";
 theUILang.retrackersSuppressFailed	= "Не удалось применить настройку опроса трекеров.";
 theUILang.retrackersSuppressAmbiguous	= "Часть копий одного трекера включена, часть отключена. Подробности в журнале. Отключите все копии, удалите дубликат или измените значение поля «Шаблоны URL трекеров, которые не нужно опрашивать».";
 theUILang.retrackersSuppressBusy	= "Retrackers сейчас обновляет торренты; настройки не сохранены. Повторите попытку чуть позже.";
 theUILang.retrackersSettingsBusy	= "Другое сохранение настроек Retrackers уже выполняется; настройки не сохранены. Повторите попытку чуть позже.";
 theUILang.retrackersSuppressRestart	= "После перезапуска rTorrent раздачи, добавленные до следующего открытия ruTorrent или до запуска php/initplugins.php, если его запускает rTorrent, до этого опрашивают подходящие трекеры.";

thePlugins.get("retrackers").langLoaded();
