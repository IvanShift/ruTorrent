/*
 * PLUGIN DATADIR
 *
 * Portuguese (Portugal) language file.
 *
 * Author:
 */

 theUILang.DataDir		= "Guardar em";
 theUILang.DataDirMove		= "Mover ficheiros de dados";
 theUILang.datadirDlgCaption	= "Diretório de dados";
 theUILang.datadirDirNotFound	= "DataDir plugin: Diretório inválido";
 theUILang.datadirSetDirFail	= "DataDir plugin: Falha na operação";
 theUILang.datadirStoppedAfterCheck	= "Plugin DataDir: a pasta foi alterada, mas o rTorrent parou a transferência porque a verificação dos hashes não encontrou todos os dados na pasta";
 theUILang.datadirRollbackClaimInactive	= "Reversão suspensa. O bloqueio do torrent já não está ativo";
 theUILang.datadirRollbackPathsAmbiguous	= "Reversão suspensa. Os caminhos da tarefa antiga são ambíguos";
 theUILang.datadirRollbackMoveMismatch	= "Reversão suspensa. A existência de um recibo não corresponde à opção de mover ficheiros";
 theUILang.datadirRollbackDirectoryChanged	= "Movimentação suspensa. A pasta do torrent foi alterada";

thePlugins.get("datadir").langLoaded();
