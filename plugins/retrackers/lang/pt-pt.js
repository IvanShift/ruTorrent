/*
 * PLUGIN RETRACKERS
 *
 * Portuguese (Portugal) language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Adicionar URLs de anúncio";
 theUILang.retrackersDel	= "Remover URLs de anúncio";
 theUILang.dontAddToPrivate	= "Não mexer em torrents privados";
 theUILang.addToBegin		= "Adicionar URLs de anúncio ao início da lista de rastreadores";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: o armazenamento da sessão recusou colocar %s torrent(s) na fila de espera. Repara o armazenamento da sessão, executa %s no servidor para rever os candidatos e volta a executar o comando com --apply. Os metadados dos torrents existentes são mantidos.";
 theUILang.retrackersTerminalJobs	= "Retrackers: tarefas em fila de espera que esgotaram as tentativas: %s. Estas tarefas já não serão repetidas automaticamente. Depois de resolveres o problema, executa %s no servidor para veres a lista. Para repor uma tarefa, volta a executar o comando com o hash correspondente da lista e a opção --apply.";

 theUILang.retrackersSuppress	= "Não enviar anúncios aos trackers correspondentes";
 theUILang.retrackersSuppressPatterns	= "Padrões de URL dos trackers a desativar";
 theUILang.retrackersSuppressFailed	= "Não foi possível aplicar a desativação dos trackers.";
 theUILang.retrackersSuppressAmbiguous	= "Algumas cópias do mesmo tracker estão ativadas e outras desativadas. Consulte o registo para mais detalhes. Desative todas as cópias, remova o duplicado ou altere o campo «Padrões de URL dos trackers a desativar».";
 theUILang.retrackersSuppressBusy	= "O Retrackers está a atualizar torrents; as definições não foram guardadas. Tente novamente dentro de momentos.";
 theUILang.retrackersSettingsBusy	= "Já está a decorrer outra gravação das definições do Retrackers; as definições não foram guardadas. Tente novamente dentro de momentos.";
 theUILang.retrackersSuppressRestart	= "Após reiniciar o rTorrent, os torrents adicionados antes de o ruTorrent voltar a ser aberto, ou antes de o php/initplugins.php ser executado se o rTorrent o iniciar, enviam anúncios aos trackers correspondentes até lá.";

thePlugins.get("retrackers").langLoaded();
