/*
 * PLUGIN RETRACKERS
 *
 * Ukrainian language file.
 *
 * Author: Oleksandr Natalenko (oleksandr@natalenko.name)
 */

 theUILang.retrackers		= "Ретрекери";
 theUILang.retrackersAdd	= "Додати анонси";
 theUILang.retrackersDel	= "Видалити анонси";
 theUILang.dontAddToPrivate	= "Не змінювати приватні торенти";
 theUILang.addToBegin		= "Додавати анонси на початок списку трекерів";
 theUILang.retrackersEnqueueRefusals	= "Ретрекери: сховище сесії відмовило в додаванні роздач до черги. Кількість відмов — %s. Відновіть сховище сесії, потім виконайте на сервері %s, щоб перевірити кандидатів, і повторіть команду з --apply. Метадані наявних роздач зберігаються.";
 theUILang.retrackersTerminalJobs	= "Ретрекери: кількість завдань у черзі, які вичерпали всі повторні спроби: %s. Вони більше не повторюватимуться автоматично. Усунувши причину, виконайте на сервері %s, щоб переглянути список. Щоб скинути одне завдання, виконайте команду ще раз із його хешем зі списку та параметром --apply.";

 theUILang.retrackersSuppress	= "Не опитувати відповідні трекери";
 theUILang.retrackersSuppressPatterns	= "Шаблони URL трекерів, які не потрібно опитувати";
 theUILang.retrackersSuppressFailed	= "Не вдалося застосувати налаштування опитування трекерів.";
 theUILang.retrackersSuppressAmbiguous	= "Деякі копії одного трекера ввімкнено, а інші вимкнено. Подробиці в журналі. Вимкніть усі копії, видаліть дублікат або змініть значення поля «Шаблони URL трекерів, які не потрібно опитувати».";
 theUILang.retrackersSuppressBusy	= "Retrackers зараз оновлює торенти; налаштування не збережено. Спробуйте ще раз трохи згодом.";
 theUILang.retrackersSettingsBusy	= "Інше збереження налаштувань Retrackers уже виконується; налаштування не збережено. Спробуйте ще раз трохи згодом.";
 theUILang.retrackersSuppressRestart	= "Після перезапуску rTorrent роздачі, додані до наступного відкриття ruTorrent або до запуску php/initplugins.php, якщо його запускає rTorrent, до того часу опитують відповідні трекери.";

thePlugins.get("retrackers").langLoaded();
