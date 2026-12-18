/*
 * PLUGIN RETRACKERS
 *
 * Portuguese (Brazil) language file.
 *
 * Author:
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Adicionar URLs de Anúncio";
 theUILang.retrackersDel	= "Remover URLs de Anúncio";
 theUILang.dontAddToPrivate	= "Não tocar em torrents privados";
 theUILang.addToBegin		= "Adicionar URLs de anúncio ao início da lista de rastreadores";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: o armazenamento de sessão recusou a inclusão de %s torrent(s) na fila. Repare o armazenamento de sessão, execute %s no servidor para revisar os candidatos e repita o comando com --apply. Os metadados dos torrents existentes são preservados.";
 theUILang.retrackersTerminalJobs	= "Retrackers: tarefas na fila que esgotaram as tentativas: %s. Elas não serão tentadas novamente de forma automática. Depois de corrigir a causa, execute %s no servidor para listá-las. Para redefinir uma tarefa, execute o comando novamente com o hash correspondente na lista e a opção --apply.";

 theUILang.retrackersSuppress	= "Não enviar anúncios aos rastreadores correspondentes";
 theUILang.retrackersSuppressPatterns	= "Padrões de URL dos rastreadores a desativar";
 theUILang.retrackersSuppressFailed	= "Não foi possível aplicar a desativação dos rastreadores.";
 theUILang.retrackersSuppressAmbiguous	= "Algumas cópias do mesmo tracker estão ativadas e outras desativadas. Consulte o log para mais detalhes. Desative todas as cópias, remova a duplicata ou altere o campo “Padrões de URL dos rastreadores a desativar”.";
 theUILang.retrackersSuppressBusy	= "O Retrackers está atualizando torrents; as configurações não foram salvas. Tente novamente em instantes.";
 theUILang.retrackersSettingsBusy	= "Outro salvamento das configurações do Retrackers já está em andamento; as configurações não foram salvas. Tente novamente em instantes.";
 theUILang.retrackersSuppressRestart	= "Após reiniciar o rTorrent, os torrents adicionados antes de o ruTorrent ser aberto novamente, ou antes de o php/initplugins.php ser executado se o rTorrent o iniciar, enviam anúncios aos rastreadores correspondentes até lá.";

thePlugins.get("retrackers").langLoaded();
