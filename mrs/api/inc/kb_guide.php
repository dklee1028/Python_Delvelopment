<?php
/* 진단 항목별 조치 방법 (NetApp Knowledge Base · 공식 문서 기준).
   - level 'simple' : 엔지니어가 바로 할 수 있는 조치 → 단계별 명령어(steps)를 직접 안내
   - level 'docs'   : 원인이 여러 가지이거나 부품 교체·업그레이드가 필요한 경우 → 짧은 안내 + 공식 문서 URL(refs)
   URL 은 kb.netapp.com · docs.netapp.com · mysupport.netapp.com 에서 확인한 주소만 넣습니다 (2026-12 확인).
   AI 조언에서도 이 목록(kb_allowed_urls)에 있는 주소만 남기고, 없는 주소는 지웁니다 (주소를 지어내지 않도록). */

const KB_HOME = 'https://kb.netapp.com/';
const KB_EMS = 'https://docs.netapp.com/us-en/ontap-ems/';

/* [이름, 찾을 패턴(분류 + 제목), level, cDOT 단계, 7-Mode 단계, 참고 문서 [제목, URL] (7-Mode 전용은 '7:' 로 시작)] */
function kb_rules() {
    return [
        ['root_aggr', '/^용량 Root Aggregate/u', 'simple',
            ['system node run -node <노드> -command df -h vol0 으로 Root 볼륨(vol0) 여유 공간 확인', 'system node coredump show 로 남은 코어 파일 확인 후 업로드가 끝난 것은 system node coredump delete 로 정리'],
            ['df -h vol0 으로 Root 볼륨 여유 공간 확인', 'savecore -l 로 남은 코어 파일 확인 후 정리'],
            [['ONTAP 코어 덤프 관리', 'https://docs.netapp.com/us-en/ontap/system-admin/manage-core-dumps-concept.html']]],
        ['aggr_full', '/^(용량|Aggregate·볼륨|사용량) .*Aggregate/u', 'simple',
            ['storage aggregate show-space -aggregate-name <aggr> 로 공간 사용 내역(볼륨·스냅샷·메타데이터) 확인',
             'volume show -aggregate <aggr> -fields size,used,percent-used 로 큰 볼륨을 찾고, volume snapshot show -volume <vol> 로 오래된 스냅샷 정리',
             '정리로 부족하면 storage aggregate add-disks 로 디스크 증설 계획 (Spare 디스크 수 확인 후)'],
            ['df -A -h <aggr> 로 사용률 확인, snap list -A <aggr> 로 Aggregate 스냅샷 확인',
             'df -h 로 큰 볼륨을 찾고 snap list <vol> / snap delete 로 오래된 스냅샷 정리',
             '정리로 부족하면 aggr add 로 디스크 증설 계획'],
            [['Aggregate 사용률·과할당 경고 대응', 'https://docs.netapp.com/us-en/ontap/volumes/aggregate-fullness-overallocation-alerts-concept.html'],
             ['로컬 티어(Aggregate) 용량 추가', 'https://docs.netapp.com/us-en/ontap/disks-aggregates/add-disks-local-tier-aggr-task.html']]],
        ['inode', '/Inode/iu', 'simple',
            ['volume show -volume <vol> -fields files,files-used 로 사용량 확인', 'volume modify -vserver <svm> -volume <vol> -files <새 최대값> 으로 최대 파일 수 상향 (또는 불필요 파일 정리)'],
            ['df -i <vol> 로 사용량 확인', 'maxfiles <vol> <새 최대값> 으로 최대 파일 수 상향'],
            [['FlexVol 최대 파일 수(maxfiles)', 'https://docs.netapp.com/us-en/ontap/volumes/change-maximum-number-files-allowed-concept.html'],
             ['KB: 볼륨 최대 파일 수 늘리기', 'https://kb.netapp.com/on-prem/ontap/Ontap_OS/OS-KBs/How_to_increase_the_maximum_number_of_files_for_a_flexible_volume']]],
        ['vol_state', '/(offline|restricted|online 아닌)/iu', 'simple',
            ['volume show -state !online -fields state 로 online 이 아닌 볼륨 확인', '의도적으로 내린 볼륨인지 담당자에게 확인 (삭제 예정·복제 대상 등)', '필요하면 volume online -vserver <svm> -volume <vol> 로 다시 올림'],
            ['vol status 로 offline·restricted 볼륨 확인', '의도적으로 내린 볼륨인지 담당자에게 확인', '필요하면 vol online <vol> 로 다시 올림'],
            [['NetApp Knowledge Base', KB_HOME]]],
        ['vol_full', '/^(용량|Aggregate·볼륨|사용량) .*볼륨/u', 'simple',
            ['volume show -volume <vol> -fields percent-used,autosize-mode,max-autosize 로 자동 증가 설정 확인',
             'volume autosize -vserver <svm> -volume <vol> -mode grow -maximum-size <크기> 로 자동 증가 켜기 (Aggregate 여유 확인 후)',
             'volume snapshot show -volume <vol> 로 스냅샷 점유 확인, 보존 정책(snapshot policy) 검토'],
            ['df -h <vol> 로 사용률 확인', 'vol autosize <vol> -m <최대크기> on 으로 자동 증가 켜기', 'snap list <vol> 로 스냅샷 점유 확인 후 정리'],
            [['볼륨이 가득 찰 때 자동으로 공간 확보', 'https://docs.netapp.com/us-en/ontap/volumes/configure-automatic-provide-space-when-full-task.html'],
             ['volume autosize 명령어', 'https://docs.netapp.com/us-en/ontap-cli/volume-autosize.html']]],
        ['failed_disk', '/(디스크|disk).*(Failed|Broken|고장|Orphaned)|(Failed|Broken|Orphaned).*(디스크|disk)/iu', 'docs',
            ['storage disk show -broken 으로 고장 디스크와 위치(쉘프·베이) 확인', 'storage aggregate show-status 로 RAID 재구성(reconstruct) 진행 확인',
             'AutoSupport 로 케이스 생성 → 교체 디스크(RMA) 수령 후 모델별 교체 절차에 따라 Hot-swap'],
            ['vol status -f 로 고장 디스크 확인', 'aggr status -r 로 RAID 재구성 상태 확인', 'AutoSupport 로 케이스 생성 후 디스크 교체'],
            [['EMS: raid.disk 이벤트 설명', 'https://docs.netapp.com/us-en/ontap-ems/raid-disk-events.html'],
             ['KB: 고장 디스크 교체 시 Spare 선택 방식', 'https://kb.netapp.com/on-prem/ontap/OHW/OHW-KBs/How_does_ONTAP_select_spares_for_aggregate_creation_aggregate_addition_and_failed_disk_replacement']]],
        ['spare', '/Spare/iu', 'simple',
            ['storage aggregate show-spare-disks 로 노드별 Spare 확인', 'storage disk show -container-type unassigned 로 미할당 디스크 확인 후 storage disk assign -disk <disk> -owner <노드>',
             '디스크 자동 할당 설정 확인: storage disk option show'],
            ['aggr status -s 로 Spare 확인', 'disk show -n 으로 미할당 디스크 확인 후 disk assign <disk> -o <노드>'],
            [['KB: Spares Low 해결 가이드', 'https://kb.netapp.com/on-prem/ontap/OHW/OHW-KBs/Spares_Low_Resolution_guide'],
             ['디스크 소유권 수동 할당', 'https://docs.netapp.com/us-en/ontap/disks-aggregates/manual-assign-disks-ownership-prep-task.html'],
             ['7:KB: SPARES_LOW 경고 (7-Mode)', 'https://kb.netapp.com/Legacy/ONTAP/7Mode/Why_am_I_getting_a_SPARES_LOW_warning']]],
        ['takeover', '/(Takeover|HA 상|HA\(|failover|^HA )/iu', 'docs',
            ['storage failover show 와 storage failover show -instance 로 Takeover 불가 사유 확인', '사유(Interconnect·NVRAM 동기화·버전 불일치·파트너 디스크 등)에 맞는 KB 절차 진행'],
            ['cf status 로 상태와 사유 확인', 'cf monitor all 로 Interconnect 상태 확인'],
            [['KB: Takeover not possible 해결 가이드', 'https://kb.netapp.com/on-prem/ontap/Ontap_OS/OS-KBs/Takeover_not_possible_resolution_guide']]],
        ['port_down', '/(Down 포트|포트.*Down|link ?down|네트워크 오류)/iu', 'simple',
            ['network port show -link down 으로 Down 포트 확인', 'network interface show -curr-port <port> 로 실제 사용 중인 포트인지 확인 (안 쓰는 포트면 무시 규칙 등록)',
             '사용 중이면 케이블·SFP·스위치 포트를 점검하고 network port show -port <port> -instance 로 오류 카운터 확인'],
            ['ifconfig -a 로 Down 포트 확인', 'ifstat <port> 로 오류 카운터 확인', '케이블·SFP·스위치 포트 점검'],
            [['KB: 네트워크 링크·NIC 포트 Down 점검', 'https://kb.netapp.com/on-prem/ontap/OHW/OHW-KBs/ONTAP_reports_network_links_or_NIC_port_down_troubleshooter'],
             ['KB: 포트 문제 해결 가이드', 'https://kb.netapp.com/onprem/ontap/hardware/Port_Troubleshooting_Resolution_Guide']]],
        ['panic', '/(Panic|코어 덤프|core ?dump)/iu', 'docs',
            ['system node coredump show 로 코어 파일 확인', 'system node autosupport invoke-core-upload -node <노드> -core-filename <파일> 로 NetApp 에 업로드', 'NetApp 케이스를 열어 원인 분석 요청'],
            ['savecore -l 로 코어 파일 확인', 'KB 절차대로 코어 파일을 NetApp 에 업로드 후 케이스 오픈'],
            [['코어 덤프 파일 업로드', 'https://docs.netapp.com/us-en/ontap/system-admin/upload-core-dump-files-task.html'],
             ['KB: ONTAP 9 코어 파일 업로드', 'https://kb.netapp.com/on-prem/ontap/Ontap_OS/OS-KBs/How_to_upload_an_ONTAP_9_core_file_for_analysis'],
             ['7:KB: 7-Mode 코어 파일 업로드', 'https://kb.netapp.com/Legacy/ONTAP/7Mode/How_to_upload_a_Data_ONTAP_7-Mode_core_file_for_analysis']]],
        ['asup', '/AutoSupport/iu', 'simple',
            ['system node autosupport modify -node * -state enable -transport https 로 활성화', 'system node autosupport invoke -node * -type test 로 시험 전송',
             'system node autosupport history show 로 전송 결과 확인 (실패면 프록시·메일 서버 설정 확인)'],
            ['options autosupport.enable on 으로 활성화', 'options autosupport.doit test 로 시험 전송', 'options autosupport 로 메일 호스트·수신자 확인'],
            [['ONTAP AutoSupport 설정', 'https://docs.netapp.com/us-en/ontap/system-admin/setup-autosupport-task.html'],
             ['AutoSupport SMTP 전송 문제 해결', 'https://docs.netapp.com/us-en/ontap/system-admin/troubleshoot-autosupport-delivery-smtp-task.html'],
             ['7:KB: 7-Mode AutoSupport 설정', 'https://kb.netapp.com/Advice_and_Troubleshooting/Data_Storage_Software/ONTAP_OS/How_to_set_up_or_modify_AutoSupport_in_Data_ONTAP_7-mode']]],
        ['os', '/^(OS 버전|펌웨어\/OS|버전)/u', 'docs',
            ['version / cluster image show 로 현재 버전 확인', 'Digital Advisor(Active IQ) Upgrade Advisor 로 업그레이드 경로와 사전 점검 결과 확인', '정기 점검 일정에 맞춰 업그레이드 계획 수립'],
            ['version 으로 현재 버전 확인', '7-Mode 는 8.2.x 가 마지막이므로 ONTAP(cDOT) 전환(7MTT) 계획 수립'],
            [['NetApp 소프트웨어 버전 지원 기간', 'https://mysupport.netapp.com/site/info/version-support'],
             ['ONTAP 업그레이드 계획 (Upgrade Advisor)', 'https://docs.netapp.com/us-en/ontap/upgrade/create-upgrade-plan.html'],
             ['7:7-Mode 전환 도구(7MTT) 지원 대상 버전', 'https://docs.netapp.com/us-en/ontap-7mode-transition/install-admin/concept_ontap_target_releases_supported_by_7mtt.html']]],
        ['sp_fw', '/(SP 펌웨어|SP\/BMC|BMC)/u', 'docs',
            ['system service-processor show 로 노드별 SP/BMC 버전 확인', 'system service-processor image show 로 자동 업데이트 설정 확인 후 system service-processor image update 로 맞춤'],
            ['sp status 로 SP 버전 확인', '지원 사이트에서 SP 펌웨어를 받아 KB 절차대로 업데이트'],
            [['SP/BMC 펌웨어 업데이트', 'https://docs.netapp.com/us-en/ontap/system-admin/methods-manage-sp-bmc-firmware-updates-concept.html'],
             ['system service-processor image update 명령어', 'https://docs.netapp.com/us-en/ontap-cli/system-service-processor-image-update.html']]],
        ['disk_fw', '/(디스크 펌웨어|DQP)/u', 'docs',
            ['storage disk show -fields model,firmware-revision 으로 모델별 펌웨어 확인', '최신 DQP(Disk Qualification Package)를 먼저 적용한 뒤 디스크·쉘프 펌웨어 업데이트 (순서: DQP → 디스크 → 쉘프)'],
            ['sysconfig -a / disk show -v 로 펌웨어 확인', 'DQP 적용 후 disk_fw_update 로 업데이트'],
            [['Disk Qualification Package 업데이트 시점', 'https://docs.netapp.com/us-en/ontap/disks-aggregates/update-disk-qualification-package-concept.html'],
             ['NetApp 지원 사이트: DQP 설치 안내', 'https://mysupport.netapp.com/site/info/firmware/disk-qual'],
             ['KB: DQP·디스크·쉘프 펌웨어 업데이트 순서', 'https://kb.netapp.com/on-prem/ontap/OHW/OHW-KBs/What_is_the_correct_order_to_upgrade_the_DQP_disk_and_shelf_firmware']]],
        ['fw_other', '/펌웨어/u', 'docs',
            ['system node firmware show(또는 장치별 show 명령)로 현재 펌웨어 확인', '대상 장치의 펌웨어를 지원 사이트에서 받아 공식 절차대로 업데이트 (ONTAP 업그레이드 때 함께 올라가는 경우가 많음)'],
            ['sysconfig -a 로 펌웨어 확인', '지원 사이트에서 펌웨어를 받아 업데이트'],
            [['ONTAP 펌웨어 수동 업데이트', 'https://docs.netapp.com/us-en/ontap/update/firmware-task.html'],
             ['KB: ONTAP 업그레이드 때 펌웨어가 올라가는 방식', 'https://kb.netapp.com/on-prem/ontap/Upgrade/Upgrade-KBs/How_firmware_is_updated_during_the_ONTAP_upgrade']]],
        ['psu', '/(PSU|전원|Power)/iu', 'docs',
            ['system health alert show 와 system environment sensors show 로 전원 경고 확인', '전원 케이블·PDU 를 점검하고, PSU 고장이면 케이스를 열어 교체'],
            ['environment status 로 전원 상태 확인', '전원 케이블·PDU 점검 후 고장이면 케이스 오픈'],
            [['KB: 섀시 전원 문제 해결 가이드', 'https://kb.netapp.com/on-prem/ontap/OHW/OHW-KBs/Chassis_Power_Resolution_Guide']]],
        ['hw', '/(Fan|팬|Battery|배터리|NVRAM|NVMEM|온도|Temp|하드웨어)/iu', 'docs',
            ['system health alert show 와 system environment sensors show 로 경고 부품과 값 확인', '부품(FRU) 고장이면 AutoSupport 로 케이스를 열어 교체, 같은 경고가 반복되면 kb.netapp.com 에서 경고 이름으로 검색'],
            ['environment status 로 경고 부품 확인', '부품 고장이면 케이스 오픈 후 교체'],
            [['NetApp Knowledge Base', KB_HOME]]],
        ['cpu', '/(CPU|지연시간|성능)/u', 'docs',
            ['statistics show-periodic 로 CPU·지연시간 추이 확인', 'qos statistics volume latency show 로 부하가 큰 볼륨 확인', '스냅샷·SnapMirror·디덥 일정이 업무 시간과 겹치는지 확인'],
            ['sysstat -x 1 로 CPU·디스크 사용률 확인', 'priv set advanced; statit -b / statit -e 로 부하 원인 확인'],
            [['KB: CPU 사용률 높음 해결 경로', 'https://kb.netapp.com/on-prem/ontap/Perf/Perf-KBs/High_CPU_utilization_-_Resolution_Path'],
             ['KB: ONTAP 9 성능 문제 해결 가이드', 'https://kb.netapp.com/on-prem/ontap/Perf/Perf-KBs/ONTAP_9_Performance_Resolution_Guide']]],
        ['events', '/(이벤트|EMERGENCY|ALERT|ERROR)/u', 'docs',
            ['event log show -severity EMERGENCY,ALERT,ERROR 로 반복되는 이벤트 이름 확인', '이벤트 이름으로 EMS 설명서의 원인·조치를 확인하고, 반복되면 kb.netapp.com 에서 이벤트 이름으로 검색'],
            ['rdfile /etc/messages 로 반복되는 메시지 확인', 'kb.netapp.com 에서 메시지 이름으로 검색'],
            [['ONTAP EMS 이벤트 설명서', KB_EMS], ['NetApp Knowledge Base', KB_HOME]]],
    ];
}

/* 이벤트 이름(raid.disk.failed 등) → EMS 설명서의 이벤트 그룹 페이지 (cDOT) */
function kb_ems_refs($text) {
    $out = [];
    if (preg_match_all('/\b([a-z][a-z0-9]+)\.([a-z][a-zA-Z0-9]+)\.[a-zA-Z0-9.]+\b/', (string)$text, $m, PREG_SET_ORDER))
        foreach ($m as $x) { $u = KB_EMS . strtolower("$x[1]-$x[2]") . '-events.html'; $out[$u] = ['title' => "EMS: $x[1].$x[2] 이벤트", 'url' => $u]; if (count($out) >= 3) break; }
    return array_values($out);
}

/* 진단 한 건에 맞는 조치 방법. 없으면 null */
function kb_guide($f, $mode = '') {
    $s = ($f['category'] ?? '') . ' ' . ($f['title'] ?? '');
    $m7 = $mode === '7mode';
    foreach (kb_rules() as [$id, $re, $level, $cdot, $seven, $refs]) {
        if (!preg_match($re, $s)) continue;
        $r = [];
        foreach ($refs as [$t, $u]) { $only7 = strncmp($t, '7:', 2) === 0; if ($only7 && !$m7) continue; $r[] = ['title' => $only7 ? substr($t, 2) : $t, 'url' => $u]; }
        if ($id === 'events' && !$m7) $r = array_merge(kb_ems_refs($f['detail'] ?? ''), $r);
        // 7-Mode: ONTAP 9(cDOT) 설명서는 명령어가 달라 빼고, 남는 게 없으면 KB 첫 화면
        if ($m7) { $r = array_values(array_filter($r, function ($x) { return !preg_match('~docs\.netapp\.com/us-en/ontap(-ems|-cli)?/|ONTAP_9~', $x['url']); })); if (!$r) $r[] = ['title' => 'NetApp Knowledge Base (7-Mode 는 Legacy 분류에서 검색)', 'url' => KB_HOME]; }
        return ['id' => $id, 'level' => $level, 'steps' => $m7 ? $seven : $cdot, 'refs' => array_slice($r, 0, 4)];
    }
    // 점검 명령어 항목(cDOT): 명령어 설명서로 안내
    if (!$m7 && preg_match('/명령어: ([a-z][a-z\- ]+?)(?:\s+-|\s*$|;)/', $f['detail'] ?? '', $c)) {
        $u = 'https://docs.netapp.com/us-en/ontap-cli/' . str_replace(' ', '-', trim($c[1])) . '.html';
        return ['id' => 'cli', 'level' => 'docs', 'steps' => ['점검 명령어 결과에서 이상 줄을 확인하고, 명령어 설명서의 필드 의미에 맞춰 조치'], 'refs' => [['title' => trim($c[1]) . ' 명령어 설명서', 'url' => $u], ['title' => 'NetApp Knowledge Base', 'url' => KB_HOME]]];
    }
    return null;
}
function kb_attach($findings, $mode = '') {
    foreach ($findings as &$x) if (($x['severity'] ?? '') !== 'normal' && ($g = kb_guide($x, $mode))) $x['guide'] = $g;
    return $findings;
}

/* AI 글에 들어간 URL 검사: 넷앱 주소는 이 목록·EMS 그룹 페이지만 남기고 나머지는 지움 (주소 지어내기 방지) */
function kb_allowed_urls($findings = []) {
    $ok = [KB_HOME => 1, KB_EMS => 1];
    foreach (kb_rules() as $r) foreach ($r[5] as $x) $ok[$x[1]] = 1;
    foreach ($findings as $f) foreach ((array)($f['guide']['refs'] ?? []) as $x) $ok[$x['url']] = 1;
    return $ok;
}
function kb_clean_urls($text, $ok) {
    return preg_replace_callback('~https?://[^\s)\]>"\'，。]+~u', function ($m) use ($ok) {
        $u = rtrim($m[0], '.,;:');
        if (isset($ok[$u]) || preg_match('~^https://docs\.netapp\.com/us-en/ontap-(ems|cli)/[a-z0-9\-]+\.html$~', $u)) return $m[0];
        return preg_match('~netapp\.com~i', $u) ? '(kb.netapp.com 에서 검색 필요)' : $m[0];
    }, $text);
}

/* ── 이벤트 설명 (사용자 지시 2026-12-15 "에러 내용이 뭔지 모르겠다, 설명이 있어야 구분 가능") ──
   - ems_catalog.json : NetApp 공식 EMS 설명서(NetAppDocs/ontap-ems, docs.netapp.com/us-en/ontap-ems 의 원문)에서
     EMERGENCY·ALERT·ERROR 이벤트만 뽑은 것. e[이름] = [등급 첫 글자, Description, Corrective Action], g[그룹] = 그룹 설명. 원문 그대로(영문), 길면 문장 단위로 자름.
   - 한글 설명 = 아래 그룹별 한글 뜻(공식 그룹 설명을 우리말로 줄인 것) + 등급 뜻. 이벤트 원문 해석은 공식 설명(영문)과 AI 조언이 함께 맡음.
   - 등급 뜻은 ONTAP event log show 설명서의 -severity 정의(EMERGENCY = Disruption, ALERT = Single point of failure, ERROR = Degradation)를 옮긴 것 */
const EV_V = 1; // 진단 근거(evidence) 형식 번호: 올리면 고칠 수 있는 보고서는 열 때 다시 분석
const EMS_SEV_KO = ['emergency' => '서비스 중단 (Disruption)', 'alert' => '이중화가 깨져 한 번 더 고장 나면 중단 (Single point of failure)', 'error' => '기능·성능 저하 (Degradation)', 'panic' => '시스템 Panic (재부팅)'];
function ems_catalog() {
    static $c = null;
    if ($c === null) { $f = __DIR__ . '/ems_catalog.json'; $c = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : []; $c += ['e' => [], 'g' => []]; }
    return $c;
}
/* 이벤트 이름 앞부분 → 한글 뜻 (긴 것부터 맞춤) */
function ems_group_ko() {
    return [
        'callhome.battery' => 'NVRAM/NVMEM 배터리 이상 알림', 'callhome.shlf' => '디스크 쉘프 부품(전원·팬·모듈) 이상 알림', 'callhome.disk' => '디스크 고장·교체 필요 알림',
        'callhome.raid' => 'RAID 구성 이상 알림', 'callhome.aggr' => '애그리거트 손상·오프라인 알림', 'callhome.vol' => '볼륨 이상 알림', 'callhome.sfo' => 'HA(스토리지 페일오버) 이상 알림',
        'callhome.hm' => '헬스 모니터 경고 알림', 'callhome.sp' => '서비스 프로세서(SP) 이상 알림', 'callhome.ch' => '섀시 부품 이상 알림', 'callhome.fans' => '팬 고장 알림', 'callhome.psu' => '전원 공급 장치(PSU) 이상 알림',
        'callhome' => 'AutoSupport 콜홈: 장비가 스스로 문제를 감지해 NetApp 지원으로 보낸 알림',
        'raid.disk' => 'RAID 그룹 안 디스크 상태 이상', 'raid.rg' => 'RAID 그룹 상태 이상 (degraded·재구성)', 'raid.vol' => 'RAID 볼륨·애그리거트 상태 이상', 'raid.config' => 'RAID 구성 정보 이상',
        'raid.mirror' => 'SyncMirror 상태 이상', 'raid.scrub' => 'RAID 스크럽(정합성 검사) 결과', 'raid' => 'RAID(디스크 묶음) 관련',
        'wafl.vol' => '볼륨 공간·상태 이상 (예: 가득 참)', 'wafl.aggr' => '애그리거트 공간·상태 이상', 'wafl.snap' => '스냅샷 관련 이상', 'wafl.iron' => 'WAFL 파일시스템 검사·복구(wafliron)', 'wafl.inconsistent' => 'WAFL 파일시스템 불일치',
        'wafl.memory' => 'WAFL 메모리 부족', 'wafl.dir' => '디렉터리 크기·구조 한도', 'wafl' => 'WAFL 파일시스템(볼륨·애그리거트 공간과 정합성)',
        'disk' => '디스크 장치 오류', 'diskown' => '디스크 소유권(어느 노드 디스크인지) 문제', 'shm' => '디스크 상태 감시(Storage Health Monitor) 경고', 'dfu' => '디스크 펌웨어 업데이트',
        'ses' => '쉘프 엔클로저 서비스: 쉘프 전원·팬·온도·모듈 상태', 'esh' => '쉘프 모듈(ESH) 상태', 'sas' => 'SAS 연결(컨트롤러↔쉘프 케이블·포트) 이상', 'acp' => '쉘프 관리 경로(ACP) 이상', 'shelf' => '디스크 쉘프 상태',
        'scsi' => 'SCSI 장치 경로·명령 오류', 'scsiblade' => 'SAN(SCSI) 블레이드 상태', 'scsitarget' => 'FC/iSCSI 타깃 포트 오류', 'fci' => 'FC 어댑터(이니시에이터) 오류', 'fcp' => 'FC 프로토콜 오류', 'fc' => 'FC 연결 오류', 'fcvi' => 'MetroCluster FC-VI 연결 오류',
        'monitor' => '환경 감시: 전원·팬·온도·배터리 등 하드웨어 상태', 'nvram' => 'NVRAM(쓰기 보호 메모리) 이상', 'nvmem' => 'NVMEM(쓰기 보호 메모리·배터리) 이상', 'nv' => 'NVRAM 관련', 'nvdimm' => 'NVDIMM 이상',
        'sp' => '서비스 프로세서(SP, 원격 관리 장치) 이상', 'rlm' => '원격 관리 모듈(RLM) 이상', 'platform' => '플랫폼(컨트롤러 하드웨어) 상태', 'hm' => '헬스 모니터 경고',
        'cf' => 'HA 페어(클러스터 페일오버) 상태', 'sfo' => 'HA 스토리지 페일오버', 'ha' => 'HA 구성 상태', 'arl' => 'HA 애그리거트 넘기기(ARL)', 'ic' => 'HA 인터커넥트',
        'mcc' => 'MetroCluster 상태', 'cluster' => '클러스터 상태', 'clam' => '클러스터 노드 생존 감시(CLAM)', 'rdb' => '클러스터 복제 데이터베이스(RDB)', 'nodewatchdog' => '노드 워치독(응답 없음 감시)',
        'vifmgr' => '네트워크 LIF·포트 관리 (LIF 이동·포트 down 등)', 'netif' => '네트워크 인터페이스(포트) 이상', 'net' => '네트워크 이상', 'netinet' => 'IPv4 네트워크', 'netinet6' => 'IPv6 네트워크', 'ifgrp' => '포트 묶음(ifgrp) 이상',
        'mgmt' => '관리 기능 이상', 'mgmtgwd' => '관리 데몬(mgwd) 이상', 'config' => '구성 백업·복원', 'configbr' => '구성 백업·복원', 'spm' => '프로세스 관리(데몬 재시작 등)', 'cmd' => '관리 명령 실행',
        'snapmirror' => 'SnapMirror 복제 실패·지연', 'sms' => 'SnapMirror 동기 복제', 'replication' => '복제 엔진', 'repl' => '복제 엔진', 'snapvault' => 'SnapVault 백업 복제', 'vsdr' => 'SVM 재해 복구(SVM DR)', 'sm' => 'SnapMirror 관련',
        'Nblade' => 'NAS 프로토콜(NFS·SMB) 처리 계층 오류', 'nblade' => 'NAS 프로토콜(NFS·SMB) 처리 계층 오류', 'secd' => '인증·권한(보안 데몬): AD·LDAP·Kerberos 연결', 'cifs' => 'SMB(CIFS) 서비스', 'smbc' => 'SMB 서비스', 'nfs' => 'NFS 서비스',
        'exports' => 'NFS 내보내기 규칙', 'nameserv' => '이름 서비스(DNS·LDAP·NIS)', 'nis' => 'NIS 이름 서비스', 'dns' => 'DNS', 'fpolicy' => 'FPolicy 파일 감시 연동', 'vscan' => '바이러스 검사 연동',
        'san' => 'SAN 구성', 'LUN' => 'LUN 상태', 'lun' => 'LUN 상태', 'iscsi' => 'iSCSI', 'nvme' => 'NVMe 프로토콜', 'nvmf' => 'NVMe over Fabrics', 'nvmeof' => 'NVMe over Fabrics',
        'license' => '라이선스 만료·누락', 'lic' => '라이선스', 'coredump' => '코어 덤프(장애 기록 파일)', 'dump' => 'NDMP 덤프 백업', 'ndmp' => 'NDMP 백업', 'tape' => '테이프 장치', 'tapemc' => '테이프 장치', 'smtape' => 'SMTape 백업',
        'sis' => '중복 제거·압축(효율화)', 'vserver' => 'SVM 상태', 'vs' => 'SVM 상태', 'flexcache' => 'FlexCache', 'cpeer' => '클러스터 피어링', 'gb' => '글로벌 버퍼', 'qos' => 'QoS 성능 제한', 'quota' => '쿼터 한도',
        'km' => '암호화 키 관리', 'kmip2' => '외부 키 관리(KMIP)', 'ekmip' => '외부 키 관리(KMIP)', 'crypto' => '암호화', 'certificate' => '인증서 만료·오류', 'security' => '보안 설정',
        'cloud' => 'FabricPool·클라우드 계층', 'object' => '오브젝트 스토어(FabricPool)', 'fabricpool' => 'FabricPool', 's3' => 'S3 서비스', 'aws' => 'AWS 연동', 'snaplock' => 'SnapLock(WORM)', 'arw' => '랜섬웨어 자동 탐지(ARP)',
        'asup' => 'AutoSupport 전송', 'mlm' => '로그 관리', 'boot' => '부팅', 'kern' => '커널', 'sk' => '커널', 'usb' => 'USB 장치', 'image' => 'OS 이미지·업그레이드', 'revert' => 'OS 되돌리기', 'sysmgr' => 'System Manager',
        'fg' => 'FlexGroup', 'vol' => '볼륨', 'aggr' => '애그리거트', 'ds' => '데이터 서비스', 'app' => '애플리케이션', 'reg' => '레지스트리(설정 저장소)', 'lmgr' => '잠금 관리', 'pha' => '하드웨어 상태', 'adt' => '자동 진단',
        'snmp' => 'SNMP', 'ssh' => 'SSH 접속', 'sshd' => 'SSH 접속', 'openssh' => 'SSH 접속', 'telnet' => 'Telnet 접속', 'useradmin' => '사용자 계정', 'ems' => '이벤트 관리 시스템(EMS)', 'perf' => '성능 수집',
    ];
}
/* 자주 보는 이벤트의 한글 뜻 (공식 Description 을 우리말로 줄인 것). 이름은 EMS 설명서에 있는 것만 */
function ems_event_ko() {
    return [
        'wafl.vol.full' => '볼륨이 가득 차 쓰기 요청을 처리하지 못함', 'wafl.vol.outOfInodes' => '볼륨의 inode(파일 개수 한도)가 다 참', 'wafl.vol.runningOutOfInodes' => '볼륨의 inode(파일 개수 한도)가 거의 다 참',
        'wafl.vol.fsp.full' => '볼륨 공간 부족', 'callhome.battery.low' => 'NVRAM/NVMEM 배터리 충전량 부족 (AutoSupport 알림)', 'callhome.battery.failure' => 'NVRAM/NVMEM 배터리 고장 (AutoSupport 알림)',
        'callhome.battery.warning' => 'NVRAM/NVMEM 배터리 경고 (AutoSupport 알림)', 'monitor.fan.critical' => '컨트롤러 팬 속도가 위험 범위', 'monitor.fan.failed' => '컨트롤러 팬 고장',
        'monitor.chassisPower.degraded' => '섀시 전원 공급 저하 (PSU 한쪽 이상)', 'monitor.chassisFan.degraded' => '섀시 팬 성능 저하', 'monitor.chassisFan.stop' => '섀시 팬 멈춤', 'monitor.chassisFan.removed' => '섀시 팬이 빠져 있음',
        'monitor.chassisTemperature.warm' => '섀시 온도 높음', 'monitor.globalStatus.critical' => '컨트롤러 전체 상태 위험 (하드웨어 경고 있음)', 'monitor.globalStatus.nonCritical' => '컨트롤러 전체 상태 주의 (하드웨어 경고 있음)',
        'monitor.globalStatus.nonRecoverable' => '컨트롤러 전체 상태 복구 불가', 'callhome.shlf.fan' => '쉘프 팬 고장 (AutoSupport 알림)', 'callhome.shlf.ps.fault' => '쉘프 전원 공급 장치 고장 (AutoSupport 알림)',
        'callhome.shlf.fault' => '쉘프 부품 고장 (AutoSupport 알림)', 'callhome.shlf.overtemp' => '쉘프 온도 높음 (AutoSupport 알림)', 'callhome.dsk.redun.fault' => '디스크 경로 이중화가 깨짐 (AutoSupport 알림)',
        'callhome.dsk.fault' => '디스크 고장 (AutoSupport 알림)', 'callhome.dsk.missing' => '디스크가 보이지 않음 (AutoSupport 알림)', 'callhome.dsk.predict' => '디스크 고장 예측 (AutoSupport 알림)',
        'ses.status.psError' => '쉘프 전원 공급 장치 오류', 'ses.status.fanError' => '쉘프 팬 오류', 'ses.status.temperatureError' => '쉘프 온도 오류', 'sas.link.error' => 'SAS 링크(케이블·포트) 오류',
        'sas.adapter.failed' => 'SAS 어댑터 고장', 'sas.device.timeout' => 'SAS 장치 응답 시간 초과', 'disk.senseError' => '디스크가 오류 응답(sense) 을 보냄', 'disk.writeVerifyError' => '디스크 쓰기 검증 오류',
        'vifmgr.lifs.noredundancy' => 'LIF 가 옮겨 갈 포트가 없어 이중화가 없음', 'vifmgr.lifs.lowredundancy' => 'LIF 이중화 부족', 'vifmgr.lifdown.noports' => '쓸 수 있는 포트가 없어 LIF 가 down',
        'vifmgr.port.monitor.failed' => '포트 상태 감시에서 이상 감지', 'vifmgr.portspeed.err' => '포트 속도 불일치', 'vifmgr.port.mtumismatch' => '포트 MTU 불일치',
        'sms.status.out.of.sync' => 'SnapMirror 동기 복제가 맞지 않음(out of sync)', 'asup.post.drop' => 'AutoSupport HTTPS 전송 실패로 버림', 'asup.smtp.drop' => 'AutoSupport 메일 전송 실패로 버림',
        'secd.ldap.noServers' => '연결할 수 있는 LDAP 서버가 없음', 'secd.dns.srv.lookup.failed' => 'DNS SRV 조회 실패 (도메인 컨트롤러를 찾지 못함)', 'secd.cifsAuth.problem' => 'SMB(CIFS) 인증 문제',
        'sp.network.link.down' => '서비스 프로세서(SP) 네트워크 링크 down', 'sp.dup.ip' => '서비스 프로세서(SP) IP 중복', 'sp.notConfigured' => '서비스 프로세서(SP) 미설정',
        'mgmtgwd.certificate.expired' => '관리용 인증서 만료', 'mgmtgwd.rootvolrec.low.space' => '루트 볼륨 여유 공간 부족', 'nvmem.battery.capLowWarn' => 'NVMEM 배터리 용량 낮음 경고',
        'nvmem.battery.capacity.low' => 'NVMEM 배터리 용량 낮음', 'nvram.battery.capacityLow' => 'NVRAM 배터리 용량 낮음', 'nvram.battery.fault' => 'NVRAM 배터리 고장', 'cf.takeover.disabled' => 'HA Takeover 가 꺼져 있음',
    ];
}
function ems_explain($name, $sev = '') {
    $name = (string)$name; $cat = ems_catalog(); $e = $cat['e'][$name] ?? null;
    $ko = ems_event_ko()[$name] ?? ''; $parts = explode('.', $name); $G = ems_group_ko();
    for ($n = count($parts) - 1; $n >= 1 && $ko === ''; $n--) { $p = implode('.', array_slice($parts, 0, $n)); if (isset($G[$p])) $ko = $G[$p]; }
    $grp = implode('.', array_slice($parts, 0, 2));
    return ['ko' => $ko, 'sev_ko' => EMS_SEV_KO[strtolower($sev)] ?? '', 'desc' => $e[1] ?? '', 'action' => $e[2] ?? '', 'group_desc' => $cat['g'][$grp] ?? '',
        'url' => count($parts) >= 3 && preg_match('/^[a-zA-Z0-9]+$/', $parts[0] . $parts[1]) ? KB_EMS . strtolower($parts[0] . '-' . $parts[1]) . '-events.html' : ''];
}
/* 진단 항목 근거(evidence): 화면·PDF·PPT·엑셀·AI 가 같은 내용을 씀. cols·rows = 표, line = 한 줄 요약, note = 표 아래 설명 */
function ev_evidence_events($ev, $sevs) {
    $g = array_values(array_filter((array)($ev['groups'] ?? []), function ($x) use ($sevs) { return in_array($x['severity'] ?? '', $sevs, true); }));
    if (!$g) { // 예전 형식(이름·건수만) 저장본
        $g = array_values(array_filter((array)($ev['top'] ?? []), function ($x) use ($sevs) { return in_array($x['severity'] ?? '', $sevs, true); }));
        if (!$g) return null;
    }
    $total = 0; foreach ($sevs as $s) $total += (int)($ev[$s] ?? 0);
    $rows = []; $short = [];
    foreach ($g as $x) {
        $X = ems_explain($x['event'], $x['severity']);
        $when = ($x['first'] ?? '') === '' ? '' : (($x['first'] ?? '') === ($x['last'] ?? '') ? $x['first'] : $x['first'] . ' ~ ' . $x['last']);
        $rows[] = ['event' => $x['event'], 'severity' => strtoupper($x['severity']), 'count' => (int)$x['count'], 'ko' => $X['ko'], 'when' => $when, 'nodes' => implode(', ', (array)($x['nodes'] ?? [])),
            'msg' => (string)($x['msg'] ?? ''), 'desc' => $X['desc'], 'action' => $X['action'], 'url' => $X['url']];
        if (count($short) < 3) $short[] = $x['event'] . " {$x['count']}건" . ($X['ko'] !== '' ? ": {$X['ko']}" : '');
    }
    $shown = array_sum(array_column($rows, 'count'));
    $line = implode(' / ', $short) . (count($rows) > 3 ? ' / 외 ' . (count($rows) - 3) . '종' : '');
    return ['kind' => 'events', 'line' => $line, 'rows' => $rows, 'kinds' => count($rows), 'total' => $total,
        'note' => '이벤트 이름별로 묶어 많은 순서로 보여 줍니다.' . ($total > $shown ? " 표에 없는 " . ($total - $shown) . "건은 이름을 읽지 못했거나 60종을 넘은 것입니다." : '') . ' 등급 뜻: ' . implode(' · ', array_map(function ($s) { return strtoupper($s) . ' = ' . EMS_SEV_KO[$s]; }, array_intersect(['emergency', 'alert', 'error'], $sevs))) . '. 설명은 NetApp EMS 설명서 원문입니다.'];
}
function ev_evidence_volumes($hot) {
    $rows = []; foreach ($hot as $v) $rows[] = ['name' => $v['name'], 'svm' => (string)($v['node'] ?? ''), 'aggr' => (string)($v['aggr'] ?? ''), 'pct' => $v['pct'],
        'size' => isset($v['total_gb']) && $v['total_gb'] !== null ? sprintf('%s / %s GB (남은 %s GB)', round((float)$v['used_gb'], 1), round((float)$v['total_gb'], 1), round((float)($v['avail_gb'] ?? 0), 1)) : ''];
    return ['kind' => 'volumes', 'line' => implode(', ', array_map(function ($v) { return "{$v['name']} {$v['pct']}%"; }, array_slice($hot, 0, 4))) . (count($hot) > 4 ? ' 외 ' . (count($hot) - 4) . '개' : ''), 'rows' => $rows,
        'note' => '로그의 볼륨 용량 출력에서 사용률 90% 이상인 볼륨입니다. 가득 차면 그 볼륨에 쓰기가 멈춥니다(wafl.vol.full).'];
}
/* system health alert show 결과 → 알림마다 노드·모니터·알림 ID·대상·원인·설명·조치 (출력에 있는 칸만) */
function ev_evidence_alerts($lines) {
    $lines = (array)$lines; $rows = []; $cur = null;
    $map = ['Node' => 'node', 'Monitor' => 'monitor', 'Alert ID' => 'id', 'Alerting Resource' => 'resource', 'Subsystem' => 'subsystem', 'Indication Time' => 'time', 'Perceived Severity' => 'severity',
        'Probable Cause' => 'cause', 'Description' => 'desc', 'Corrective Actions' => 'action', 'Possible Effect' => 'effect', 'Alerting Resource Name' => 'resource'];
    $last = '';
    foreach ($lines as $l) {
        if (preg_match('/^\s*([A-Z][A-Za-z ]+?)\s*:\s*(.*)$/', $l, $m) && isset($map[trim($m[1])])) {
            $k = $map[trim($m[1])]; if ($k === 'node' && $cur) { $rows[] = $cur; $cur = null; }
            $cur = $cur ?? []; $cur[$k] = trim(($cur[$k] ?? '') . ' ' . trim($m[2])); $last = $k; continue;
        }
        if ($cur && $last !== '' && preg_match('/^\s{6,}(\S.*)$/', $l, $m) && in_array($last, ['desc', 'action', 'cause', 'effect'], true)) { $cur[$last] .= ' ' . trim($m[1]); continue; }
    }
    if ($cur) $rows[] = $cur;
    if (!$rows) { // 표 형식: Node  Monitor  Alert ID  Alerting Resource  Severity
        foreach ($lines as $l) if (preg_match('/^\s*(\S+)\s+(\S+)\s+(\S+)\s+(.+?)\s+(Critical|Major|Minor|Warning|Unknown)\s*$/i', $l, $m) && strtolower($m[1]) !== 'node')
            $rows[] = ['node' => $m[1], 'monitor' => $m[2], 'id' => $m[3], 'resource' => trim($m[4]), 'severity' => $m[5]];
    }
    if (!$rows) return null;
    foreach ($rows as &$r) foreach ($r as &$v) $v = mb_substr(trim(preg_replace('/\s+/', ' ', $v)), 0, 300);
    unset($r, $v);
    return ['kind' => 'alerts', 'line' => implode(', ', array_map(function ($r) { return trim(($r['id'] ?? '') . (!empty($r['resource']) ? " ({$r['resource']})" : '')); }, array_slice($rows, 0, 3))), 'rows' => $rows,
        'note' => 'system health alert show 출력에 있는 내용입니다. 알림 ID 로 NetApp 설명서·KB 를 찾을 수 있습니다. 표 형식(-instance 아님)으로 받은 로그는 원인·조치 칸이 없습니다.'];
}
/* 점검 명령어 결과에서 이상으로 본 줄 (원문) */
function ev_evidence_lines($cmd, $hits) {
    $hits = array_values(array_filter(array_map(function ($l) { return mb_substr(rtrim($l), 0, 200); }, (array)$hits), 'strlen'));
    if (!$hits) return null;
    return ['kind' => 'lines', 'line' => '', 'rows' => array_slice($hits, 0, 12), 'note' => "명령어 $cmd 출력에서 이상으로 판단한 줄입니다 (원문)."];
}
/* 근거를 한 덩어리 글로 (PDF·PPT·엑셀·규칙 기반 초안용). $max = 표 줄 수 한도 */
function ev_evidence_text($v, $max = 8) {
    if (!$v) return '';
    $L = [];
    if ($v['kind'] === 'events') foreach (array_slice($v['rows'], 0, $max) as $r) {
        $L[] = "· {$r['event']} [{$r['severity']}] {$r['count']}건" . ($r['ko'] !== '' ? " – {$r['ko']}" : '') . ($r['when'] !== '' ? " · {$r['when']}" : '') . ($r['nodes'] !== '' ? " · {$r['nodes']}" : '');
        if ($r['msg'] !== '') $L[] = "   메시지: {$r['msg']}";
    }
    elseif ($v['kind'] === 'volumes') foreach (array_slice($v['rows'], 0, $max) as $r) $L[] = "· {$r['name']} {$r['pct']}%" . ($r['svm'] !== '' ? " · {$r['svm']}" : '') . ($r['aggr'] !== '' ? " · {$r['aggr']}" : '') . ($r['size'] !== '' ? " · {$r['size']}" : '');
    elseif ($v['kind'] === 'alerts') foreach (array_slice($v['rows'], 0, $max) as $r) {
        $L[] = '· ' . trim(($r['id'] ?? '') . (!empty($r['resource']) ? " ({$r['resource']})" : '') . (!empty($r['node']) ? " · {$r['node']}" : '') . (!empty($r['severity']) ? " · {$r['severity']}" : '') . (!empty($r['time']) ? " · {$r['time']}" : ''));
        foreach (['cause' => '원인', 'desc' => '설명', 'action' => '조치'] as $k => $t) if (!empty($r[$k])) $L[] = "   $t: {$r[$k]}";
    }
    else foreach (array_slice($v['rows'], 0, $max) as $r) $L[] = "· $r";
    $more = count($v['rows']) - $max; if ($more > 0) $L[] = "… 외 {$more}" . ($v['kind'] === 'events' ? '종' : '줄');
    return implode("\n", $L);
}
/* 근거 → 표 (머리줄 + 줄). $full = 엑셀처럼 공식 설명 원문까지 */
function ev_evidence_table($v, $max = 10, $full = false) {
    if (!$v || empty($v['rows'])) return [];
    $rs = array_slice($v['rows'], 0, $max); $o = [];
    if ($v['kind'] === 'events') {
        $o[] = $full ? ['이벤트', '등급', '건수', '뜻', '처음 ~ 마지막', '노드', '대표 메시지 (원문)', 'NetApp 설명 (원문)', 'NetApp 조치 (원문)'] : ['이벤트 · 뜻', '건수', '처음 ~ 마지막 · 노드', '대표 메시지 (원문)'];
        foreach ($rs as $r) $o[] = $full ? [$r['event'], $r['severity'], (string)$r['count'], $r['ko'], $r['when'], $r['nodes'], $r['msg'], $r['desc'], $r['action']]
            : [$r['event'] . " [{$r['severity']}]" . ($r['ko'] !== '' ? "\n{$r['ko']}" : ''), (string)$r['count'], trim($r['when'] . ($r['nodes'] !== '' ? "\n{$r['nodes']}" : '')), $r['msg']];
    } elseif ($v['kind'] === 'volumes') {
        $o[] = ['볼륨', '사용률', 'SVM/노드', '애그리거트', '사용 / 전체'];
        foreach ($rs as $r) $o[] = [$r['name'], $r['pct'] . '%', $r['svm'], $r['aggr'], $r['size']];
    } elseif ($v['kind'] === 'alerts') {
        $o[] = ['알림 ID · 대상', '노드 · 등급 · 시각', '원인 · 설명 · 조치 (원문)'];
        foreach ($rs as $r) $o[] = [trim(($r['id'] ?? '') . (!empty($r['resource']) ? "\n{$r['resource']}" : '')), trim(implode("\n", array_filter([$r['node'] ?? '', $r['severity'] ?? '', $r['time'] ?? '']))),
            implode("\n", array_filter([!empty($r['cause']) ? "원인: {$r['cause']}" : '', !empty($r['desc']) ? "설명: {$r['desc']}" : '', !empty($r['action']) ? "조치: {$r['action']}" : '']))];
    } else { $o[] = ['이상으로 본 줄 (원문)']; foreach ($rs as $r) $o[] = [$r]; }
    return $o;
}
/* 장비 한 대의 근거 있는 진단 목록 (info 제외) */
function ev_findings($e) { return array_values(array_filter((array)($e['analysis']['findings'] ?? []), function ($f) { return !empty($f['evidence']['rows']) && ($f['severity'] ?? '') !== 'info'; })); }
