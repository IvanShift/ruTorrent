/*
 * PLUGIN RETRACKERS
 *
 * Korean language file.
 *
 * Author: Limerainne (limerainne@gmail.com)
 */

 theUILang.retrackers		= "Retrackers";
 theUILang.retrackersAdd	= "Announce 추가";
 theUILang.retrackersDel	= "Announce 제거";
 theUILang.dontAddToPrivate	= "비공개 토렌트에는 사용하지 않음";
 theUILang.addToBegin		= "트래커 목록 앞에 Announce 추가";
 theUILang.retrackersEnqueueRefusals	= "Retrackers: 세션 저장소에서 토렌트 %s개의 대기열 등록을 거부했습니다. 세션 저장소를 복구한 뒤 서버에서 %s 명령을 실행해 대상 토렌트를 확인하고, --apply 옵션을 붙여 다시 실행하세요. 기존 토렌트의 메타데이터는 유지됩니다.";
 theUILang.retrackersTerminalJobs	= "Retrackers: 대기열에서 재시도 횟수를 모두 소진한 작업은 %s개입니다. 이 작업은 더 이상 자동으로 재시도되지 않습니다. 원인을 해결한 뒤 서버에서 %s 명령을 실행해 목록을 확인하세요. 작업 하나를 초기화하려면 목록의 해당 해시와 --apply 옵션을 붙여 명령을 다시 실행하세요.";

 theUILang.retrackersSuppress	= "일치하는 트래커에 알리지 않기";
 theUILang.retrackersSuppressPatterns	= "비활성화할 트래커 URL 패턴";
 theUILang.retrackersSuppressFailed	= "트래커 비활성화를 적용하지 못했습니다.";
 theUILang.retrackersSuppressAmbiguous	= "같은 트래커의 일부 항목은 활성화되어 있고 일부는 비활성화되어 있습니다. 자세한 내용은 로그를 확인하세요. 모든 항목을 비활성화하거나, 중복 항목을 제거하거나, “비활성화할 트래커 URL 패턴” 필드의 내용을 변경하세요.";
 theUILang.retrackersSuppressBusy	= "Retrackers가 토렌트를 업데이트하는 중이라 설정을 저장하지 않았습니다. 잠시 후 다시 시도하세요.";
 theUILang.retrackersSettingsBusy	= "다른 Retrackers 설정 저장이 이미 진행 중이라 설정을 저장하지 않았습니다. 잠시 후 다시 시도하세요.";
 theUILang.retrackersSuppressRestart	= "rTorrent를 다시 시작한 뒤 ruTorrent를 다시 열기 전에, 또는 rTorrent가 php/initplugins.php를 실행한다면 그것이 실행되기 전에 추가된 토렌트는 그때까지 일치하는 트래커에 알립니다.";

thePlugins.get("retrackers").langLoaded();
