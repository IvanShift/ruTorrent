/*
 * PLUGIN RETRACKERS
 *
 * Serbian language file.
 *
 * Author: Zoltan Csala (zcsala021 at gmail dot com)
 */

 theUILang.retrackers		= "Ре-тракер";
 theUILang.retrackersAdd	= "Add Announce URLs";
 theUILang.retrackersDel	= "Remove Announce URLs";
 theUILang.dontAddToPrivate	= "Don't touch private torrents";
 theUILang.addToBegin		= "Add announce URLs to the beginning of the trackers list";
 theUILang.retrackersEnqueueRefusals	= "Ре-тракер: складиште сесије је одбило да стави торенте у ред чекања. Број одбијених торената: %s. Поправите складиште сесије, затим покрените %s на серверу да бисте прегледали кандидате и поновите наредбу са --apply. Метаподаци постојећих торената се чувају.";
 theUILang.retrackersTerminalJobs	= "Ре-тракер: број задатака у реду чекања који су исцрпли дозвољене покушаје: %s. Ови задаци се више неће аутоматски понављати. Када отклоните узрок, покрените %s на серверу да бисте видели списак. Да бисте ресетовали један задатак, поново покрените наредбу са његовим хешом са списка и опцијом --apply.";

 theUILang.retrackersSuppress	= "Не шаљи најаве одговарајућим трекерима";
 theUILang.retrackersSuppressPatterns	= "Обрасци URL адреса трекера за искључивање";
 theUILang.retrackersSuppressFailed	= "Није могуће применити искључивање трекера.";
 theUILang.retrackersSuppressAmbiguous	= "Неке копије истог трекера су омогућене, а неке онемогућене. Погледајте дневник за детаље. Онемогућите све копије, уклоните дупликат или промените садржај поља „Обрасци URL адреса трекера за искључивање“.";
 theUILang.retrackersSuppressBusy	= "Retrackers тренутно ажурира торенте; подешавања нису сачувана. Покушајте поново за тренутак.";
 theUILang.retrackersSettingsBusy	= "Друго чување подешавања Retrackers је већ у току; подешавања нису сачувана. Покушајте поново за тренутак.";
 theUILang.retrackersSuppressRestart	= "После поновног покретања rTorrent-а, торенти додати пре следећег отварања ruTorrent-а или пре извршавања php/initplugins.php, ако га покреће rTorrent, до тада шаљу најаве одговарајућим трекерима.";

thePlugins.get("retrackers").langLoaded();
