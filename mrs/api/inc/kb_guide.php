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
