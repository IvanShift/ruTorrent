/*
 * PLUGIN DATADIR
 *
 * Korean language file.
 *
 * Author: Limerainne (limerainne@gmail.com)
 */

 theUILang.DataDir		= "저장 위치";
 theUILang.DataDirMove		= "데이터 파일 이동";
 theUILang.datadirDlgCaption	= "토렌트 데이터 디렉토리";
 theUILang.datadirDirNotFound	= "DataDir 플러그인: 올바르지 않은 디렉토리";
 theUILang.datadirSetDirFail	= "DataDir 플러그인: 작업 실패";
 theUILang.datadirStoppedAfterCheck	= "DataDir 플러그인: 디렉터리는 변경되었지만, 해시 검사에서 해당 위치의 데이터가 불완전한 것으로 확인되어 rTorrent가 다운로드를 중지했습니다";
 theUILang.datadirRollbackClaimInactive	= "롤백이 일시 중지되었습니다. 토렌트 잠금이 더 이상 활성 상태가 아닙니다";
 theUILang.datadirRollbackPathsAmbiguous	= "롤백이 일시 중지되었습니다. 이전 작업의 경로가 모호합니다";
 theUILang.datadirRollbackMoveMismatch	= "롤백이 일시 중지되었습니다. 확인서 유무가 파일 이동 설정과 일치하지 않습니다";
 theUILang.datadirRollbackDirectoryChanged	= "이동이 일시 중지되었습니다. 토렌트 디렉터리가 변경되었습니다";

thePlugins.get("datadir").langLoaded();
