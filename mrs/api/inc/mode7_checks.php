<?php
/* Data ONTAP 7-Mode 점검 명령어 목록 (2026-11-30 사용자 정리 54항목 반영, '수정명령어'가 있으면 그것을 씀)
   - 구분 '평시' (kind base)   : 정기점검 보고서에 들어가는 항목
   - 구분 '상세' (kind detail) : 특별점검 보고서에서 평시 항목과 함께 들어가는 항목
   - 7-Mode 프롬프트는 "장비이름>" (advanced 는 "장비이름*>") 입니다. 형식은 cdot_checks.php 의 CDOT_CHECKS 와 같습니다.
   - noexcerpt: 계정 등 민감한 내용이라 보고서에 출력 일부를 싣지 않음 */

const SEVEN_CHECKS = [
    // ───── 평시 ─────
    ['id' => 'version', 'kind' => 'base', 'group' => '버전·시스템 정보', 'cmd' => 'version', 'match' => '/^version\b/', 'point' => 'ONTAP 7-Mode 버전 (지원 종료/권장 버전 여부)', 'rule' => 'custom', 'fn' => 'ck_image', 'visual' => 'partner_fw'],
    ['id' => 'sysconfig', 'kind' => 'base', 'group' => '버전·시스템 정보', 'cmd' => 'sysconfig -a', 'match' => '/^sysconfig\s+-a\b/', 'point' => '모델, 시리얼, 슬롯/카드, 펌웨어, 연결 쉘프', 'rule' => 'bad', 'bad' => '/\b(failed|fault(y|ed)?|not present|degraded)\b/i', 'sev' => 'warning', 'what' => '하드웨어 이상 표기', 'visual' => 'controller'],
    ['id' => 'sysconfig_c', 'kind' => 'base', 'group' => '구성 점검', 'cmd' => 'sysconfig -c', 'match' => '/^sysconfig\s+-c\b/', 'point' => "구성 오류 자동 점검 ('no configuration errors')", 'rule' => 'custom', 'fn' => 'ck7_config', 'visual' => 'controller'],
    ['id' => 'route', 'kind' => 'base', 'group' => '구성 점검', 'cmd' => 'route -s', 'match' => '/^route\s+-s/', 'point' => 'route 설정 정보', 'rule' => 'info', 'what' => 'route'],
    ['id' => 'etc_rc', 'kind' => 'base', 'group' => '구성 점검', 'cmd' => 'rdfile /etc/rc', 'match' => '#^rdfile\s+/etc/rc\s*$#', 'point' => 'network 설정 정보 (/etc/rc)', 'rule' => 'info', 'what' => '설정 줄'],
    ['id' => 'etc_exports', 'kind' => 'base', 'group' => '구성 점검', 'cmd' => 'rdfile /etc/exports', 'match' => '#^rdfile\s+/etc/exports#', 'point' => 'NFS(Unix) ACL 정보 (/etc/exports)', 'rule' => 'info', 'what' => 'export'],
    ['id' => 'etc_passwd', 'kind' => 'base', 'group' => '구성 점검', 'cmd' => 'rdfile /etc/passwd', 'match' => '#^rdfile\s+/etc/passwd#', 'point' => 'FTP 설정 및 계정 정보 (/etc/passwd)', 'rule' => 'info', 'what' => '계정', 'noexcerpt' => true],
    ['id' => 'etc_hosts', 'kind' => 'base', 'group' => '구성 점검', 'cmd' => 'rdfile /etc/hosts', 'match' => '#^rdfile\s+/etc/hosts#', 'point' => 'host 등록 정보 (/etc/hosts)', 'rule' => 'info', 'what' => 'host'],
    ['id' => 'etc_usermap', 'kind' => 'base', 'group' => '구성 점검', 'cmd' => 'rdfile /etc/usermap.cfg', 'match' => '#^rdfile\s+/etc/usermap\.cfg#', 'point' => 'user별 권한 mapping 정보 (/etc/usermap.cfg)', 'rule' => 'info', 'what' => 'mapping'],
    ['id' => 'env', 'kind' => 'base', 'group' => '하드웨어 상태', 'cmd' => 'environment status all', 'match' => '/^environ(ment)?\s+status/', 'point' => '전원·팬·온도·쉘프 센서 상태', 'rule' => 'bad', 'bad' => '/\b(failed|failure|fault(y|ed)?|critical|degraded|not\s+ok|is\s+off)\b/i', 'sev' => 'warning', 'what' => '센서 이상', 'visual' => 'controller'],
    ['id' => 'cf', 'kind' => 'base', 'group' => 'HA(클러스터) 상태', 'cmd' => 'cf status', 'match' => '/^cf\s+status/', 'point' => "'Cluster enabled, partner is up', takeover 상태 아님", 'rule' => 'custom', 'fn' => 'ck7_cf', 'visual' => 'controller'],
    ['id' => 'raid', 'kind' => 'base', 'group' => '디스크·RAID', 'cmd' => 'sysconfig -r', 'match' => '/^sysconfig\s+-r\b/', 'point' => 'RAID 그룹 구성, failed/reconstructing 디스크, 스페어 수량', 'rule' => 'custom', 'fn' => 'ck7_raid', 'visual' => 'logical'],
    ['id' => 'failed', 'kind' => 'base', 'group' => '디스크·RAID', 'cmd' => 'vol status -f', 'match' => '/^vol\s+status\s+-f\b/', 'point' => 'Failed 디스크 (없어야 정상)', 'rule' => 'custom', 'fn' => 'ck7_failed', 'visual' => 'hdd'],
    ['id' => 'spare', 'kind' => 'base', 'group' => '디스크·RAID', 'cmd' => 'vol status -s', 'match' => '/^vol\s+status\s+-s\b/', 'point' => '스페어 디스크 (타입/용량별 1~2개 이상)', 'rule' => 'custom', 'fn' => 'ck7_spare', 'visual' => 'hdd'],
    ['id' => 'aggr', 'kind' => 'base', 'group' => 'Aggregate·볼륨', 'cmd' => 'aggr status / aggr status -r', 'match' => '/^aggr\s+status(\s+-r)?\s*$/', 'point' => 'Aggregate online/raid_dp 상태, degraded 여부', 'rule' => 'bad', 'bad' => '/\b(degraded|failed|offline|restricted|reconstruct(ing|ion)?|partial)\b/i', 'sev' => 'critical', 'what' => '상태 이상', 'visual' => 'logical', 'merge' => true],
    ['id' => 'volstate', 'kind' => 'base', 'group' => 'Aggregate·볼륨', 'cmd' => 'vol status -v', 'match' => '/^vol\s+status(\s+-v)?\s*$/', 'point' => '볼륨 online/offline/restricted 상태', 'rule' => 'bad', 'bad' => '/^\s*\S+\s+(offline|restricted)\b/i', 'sev' => 'warning', 'what' => 'online 아닌 볼륨', 'visual' => 'volume'],
    ['id' => 'qtree', 'kind' => 'base', 'group' => 'Aggregate·볼륨', 'cmd' => 'qtree', 'match' => '/^qtree(\s+status)?\s*$/', 'point' => 'volume 하위 qtree 및 protocol type', 'rule' => 'info', 'what' => 'qtree'],
    ['id' => 'df', 'kind' => 'base', 'group' => '사용량', 'cmd' => 'df -g', 'match' => '/^df(\s+-[hgmk])?\s*$/', 'point' => '볼륨 사용률 (85% 주의, 95% 위험)', 'rule' => 'custom', 'fn' => 'ck_pct', 'visual' => 'volume'],
    ['id' => 'dfa', 'kind' => 'base', 'group' => '사용량', 'cmd' => 'df -Ag', 'match' => '/^df\s+-a/i', 'point' => 'Aggregate 사용률', 'rule' => 'custom', 'fn' => 'ck_pct'],
    ['id' => 'dfi', 'kind' => 'base', 'group' => '사용량', 'cmd' => 'df -i', 'match' => '/^df\s+-i/', 'point' => 'inode 사용률 (파일 수 과다 볼륨)', 'rule' => 'custom', 'fn' => 'ck_pct'],
    ['id' => 'ifconfig', 'kind' => 'base', 'group' => '네트워크', 'cmd' => 'ifconfig -a', 'match' => '/^ifconfig\s+-a/', 'point' => '인터페이스 IP, UP/DOWN 상태', 'rule' => 'info', 'what' => '인터페이스 줄'],
    ['id' => 'ifgrp', 'kind' => 'base', 'group' => '네트워크', 'cmd' => 'ifgrp status', 'match' => '/^(ifgrp|vif)\s+status/', 'point' => '인터페이스 그룹(LACP 등) 멤버 링크 상태 (8.0 미만은 vif status)', 'rule' => 'bad', 'bad' => '/\b(down|broken|failed)\b/i', 'sev' => 'warning', 'what' => '링크 이상', 'visual' => 'cable'],
    ['id' => 'fcadmin', 'kind' => 'base', 'group' => 'FC/iSCSI SAN', 'cmd' => 'fcadmin config', 'match' => '/^fcadmin\s+config/', 'point' => 'FC 포트 initiator/target 설정 및 상태', 'rule' => 'info', 'what' => 'FC 포트'],
    ['id' => 'fcp_init', 'kind' => 'base', 'group' => 'FC/iSCSI SAN', 'cmd' => 'fcp show initiator', 'match' => '/^fcp\s+show\s+initiators?/', 'point' => '연결 가능한 FC client WWPN', 'rule' => 'info', 'what' => 'FC initiator'],
    ['id' => 'iscsi_init', 'kind' => 'base', 'group' => 'FC/iSCSI SAN', 'cmd' => 'iscsi initiator show', 'match' => '/^iscsi\s+(initiator\s+show|show\s+initi?ators?)/', 'point' => '연결 가능한 iSCSI client', 'rule' => 'info', 'what' => 'iSCSI initiator'],
    ['id' => 'fcp_adapter', 'kind' => 'base', 'group' => 'FC/iSCSI SAN', 'cmd' => 'fcp show adapters', 'match' => '/^fcp\s+show\s+adapters?/', 'point' => 'FC target 어댑터 링크 상태·속도', 'rule' => 'bad', 'bad' => '/\b(offline|down)\b/i', 'sev' => 'warning', 'what' => '어댑터 이상', 'visual' => 'sfp'],
    ['id' => 'lun', 'kind' => 'base', 'group' => 'FC/iSCSI SAN', 'cmd' => 'lun show', 'match' => '/^lun\s+show\s*$/', 'point' => 'LUN online 상태', 'rule' => 'bad', 'bad' => '/\(offline\)|\boffline\b/i', 'sev' => 'warning', 'what' => 'offline LUN'],
    ['id' => 'lun_v', 'kind' => 'base', 'group' => 'FC/iSCSI SAN', 'cmd' => 'lun show -v', 'match' => '/^lun\s+show\s+-v/', 'point' => 'LUN 매핑 정보', 'rule' => 'info', 'what' => 'LUN'],
    ['id' => 'lun_m', 'kind' => 'base', 'group' => 'FC/iSCSI SAN', 'cmd' => 'lun show -m', 'match' => '/^lun\s+show\s+-m/', 'point' => 'LUN 소속 igroup, LUN ID', 'rule' => 'info', 'what' => 'LUN 매핑'],
    ['id' => 'igroup', 'kind' => 'base', 'group' => 'FC/iSCSI SAN', 'cmd' => 'igroup show -v', 'match' => '/^igroup\s+show/', 'point' => 'FC client WWPN 정보, 로그인 상태', 'rule' => 'bad', 'bad' => '/\(not logged in\)/i', 'sev' => 'warning', 'what' => '로그인 안 된 initiator'],
    ['id' => 'messages', 'kind' => 'base', 'group' => '이벤트 로그', 'cmd' => 'rdfile /etc/messages / rdfile /etc/messages.0', 'match' => '#^rdfile\s+/etc/messages(\.\d+)?\s*$#', 'point' => '시스템 메시지 로그 (messages.0~5 까지 1달치 보관)', 'rule' => 'custom', 'fn' => 'ck7_messages', 'visual' => 'syslog', 'merge' => true],
    ['id' => 'snap', 'kind' => 'base', 'group' => '스냅샷', 'cmd' => 'snap list', 'match' => '/^snap\s+list/', 'point' => '볼륨별 스냅샷 생성 현황·보존', 'rule' => 'info', 'what' => '스냅샷 줄'],
    ['id' => 'snapres', 'kind' => 'base', 'group' => '스냅샷', 'cmd' => 'snap reserve', 'match' => '/^snap\s+reserve/', 'point' => '스냅샷 예약 공간 설정', 'rule' => 'info', 'what' => '볼륨'],
    ['id' => 'snapmirror', 'kind' => 'base', 'group' => '복제', 'cmd' => 'snapmirror status', 'match' => '/^snapmirror\s+status/', 'point' => 'SnapMirror 상태 및 Lag 시간', 'rule' => 'bad', 'bad' => '/\b(broken-off|unknown|quiesced|uninitialized|failed|aborted)\b/i', 'sev' => 'warning', 'what' => '비정상 관계'],
    ['id' => 'snapvault', 'kind' => 'base', 'group' => '복제', 'cmd' => 'snapvault status', 'match' => '/^snapvault\s+status/', 'point' => 'SnapVault 상태 및 Lag', 'rule' => 'bad', 'bad' => '/\b(broken-off|unknown|quiesced|uninitialized|failed|aborted)\b/i', 'sev' => 'warning', 'what' => '비정상 관계'],
    ['id' => 'asup', 'kind' => 'base', 'group' => 'AutoSupport', 'cmd' => 'options autosupport', 'match' => '/^options\s+autosupport(\.enable)?\s*$/', 'point' => 'AutoSupport 활성화·메일 설정', 'rule' => 'bad', 'bad' => '/^\s*autosupport\.enable\s+off\b/i', 'sev' => 'warning', 'what' => 'AutoSupport 꺼짐'],
    ['id' => 'date', 'kind' => 'base', 'group' => '시간·라이선스', 'cmd' => 'date / license', 'match' => '/^(date|license)\s*$/', 'point' => '시스템 시간 정확성, 라이선스 현황', 'rule' => 'info', 'what' => '줄', 'merge' => true],
    // ───── 상세 (특별점검) ─────
    ['id' => 'shm', 'kind' => 'detail', 'group' => '디스크 오류 상세', 'cmd' => 'priv set advanced → disk shm_stats', 'match' => '/disk\s+shm_stats/', 'point' => '디스크별 Storage Health Monitor 오류 통계 (advanced)', 'rule' => 'info', 'what' => '디스크 줄'],
    ['id' => 'disk_a', 'kind' => 'detail', 'group' => '디스크 오류 상세', 'cmd' => 'storage show disk -a', 'match' => '/^storage\s+show\s+disk\s+-a/', 'point' => '디스크별 모델·펌웨어·시리얼 상세', 'rule' => 'info', 'what' => '디스크 줄'],
    ['id' => 'diskpath', 'kind' => 'detail', 'group' => '쉘프·경로', 'cmd' => 'storage show disk -p', 'match' => '/^storage\s+show\s+disk\s+-p/', 'point' => '디스크별 Primary/Secondary 경로 (MPHA 이중화)', 'rule' => 'custom', 'fn' => 'ck7_path', 'visual' => 'cable'],
    ['id' => 'shelf', 'kind' => 'detail', 'group' => '쉘프·경로', 'cmd' => 'storage show shelf', 'match' => '/^storage\s+show\s+shelf/', 'point' => '쉘프 모듈·펌웨어·상태', 'rule' => 'bad', 'bad' => '/\b(failed|fault(y|ed)?|degraded|critical)\b/i', 'sev' => 'warning', 'what' => '쉘프 이상', 'visual' => 'cable'],
    ['id' => 'sasadmin', 'kind' => 'detail', 'group' => '쉘프·경로', 'cmd' => 'sasadmin shelf / sasadmin expander_map', 'match' => '/^sasadmin\s+(shelf|expander_map)/', 'point' => 'SAS 쉘프 연결 구성 및 expander 맵', 'rule' => 'info', 'what' => '줄', 'merge' => true],
    ['id' => 'devmap', 'kind' => 'detail', 'group' => '쉘프·경로', 'cmd' => 'fcadmin device_map', 'match' => '/^fcadmin\s+device_map/', 'point' => 'FC-AL 루프 디스크 맵 (FC 쉘프)', 'rule' => 'info', 'what' => '줄'],
    ['id' => 'envshelf', 'kind' => 'detail', 'group' => '쉘프·경로', 'cmd' => 'environment shelf', 'match' => '/^environ(ment)?\s+shelf/', 'point' => '쉘프별 전원·팬·온도 상세', 'rule' => 'bad', 'bad' => '/\b(failed|failure|fault(y|ed)?|critical|degraded|not\s+ok)\b/i', 'sev' => 'warning', 'what' => '쉘프 센서 이상', 'visual' => 'controller'],
    ['id' => 'sysstat', 'kind' => 'detail', 'group' => '성능', 'cmd' => 'sysstat -c 10 -x 1', 'match' => '/^sysstat\b.*-x/', 'point' => 'CPU, NFS/CIFS ops, Disk util, Cache hit (-c 10: 10초 뒤 자동 종료)', 'rule' => 'custom', 'fn' => 'ck_cpu'],
    ['id' => 'sysstat_m', 'kind' => 'detail', 'group' => '성능', 'cmd' => 'sysstat -c 10 -M 1', 'match' => '/^sysstat\b.*-m/', 'point' => 'CPU 코어/도메인별 사용률', 'rule' => 'info', 'what' => '줄'],
    ['id' => 'statit', 'kind' => 'detail', 'group' => '성능', 'cmd' => 'statit -b → (부하 구간 대기) → statit -e', 'match' => '/^statit\s+-e/', 'point' => '디스크별 util·지연 상세 통계 (advanced)', 'rule' => 'info', 'what' => '줄'],
    ['id' => 'statsvol', 'kind' => 'detail', 'group' => '성능', 'cmd' => 'stats show volume', 'match' => '/^stats\s+show\s+volume/', 'point' => '볼륨별 ops·latency 통계', 'rule' => 'info', 'what' => '줄'],
    ['id' => 'lunstats', 'kind' => 'detail', 'group' => '성능', 'cmd' => 'lun stats -o', 'match' => '/^lun\s+stats/', 'point' => 'LUN별 IO·지연·partner path 사용 여부', 'rule' => 'info', 'what' => '줄'],
    ['id' => 'scrub', 'kind' => 'detail', 'group' => 'RAID·스크럽', 'cmd' => 'aggr scrub status -v', 'match' => '/^aggr\s+scrub\s+status/', 'point' => 'RAID 스크럽 진행/완료 일시', 'rule' => 'info', 'what' => '줄'],
    ['id' => 'ifstat', 'kind' => 'detail', 'group' => '네트워크 오류', 'cmd' => 'ifstat -a', 'match' => '/^ifstat\b/', 'point' => '인터페이스별 CRC/에러/드롭 카운터', 'rule' => 'custom', 'fn' => 'ck_ifstat', 'visual' => 'sfp'],
    ['id' => 'netstat', 'kind' => 'detail', 'group' => '네트워크 오류', 'cmd' => 'netstat -i', 'match' => '/^netstat\s+-i/', 'point' => '인터페이스 패킷·에러 요약', 'rule' => 'info', 'what' => '줄'],
    ['id' => 'proto', 'kind' => 'detail', 'group' => '프로토콜', 'cmd' => 'nfsstat / cifs sessions', 'match' => '/^(nfsstat|cifs\s+sessions)/', 'point' => 'NFS 호출 통계, CIFS 세션 현황', 'rule' => 'info', 'what' => '줄', 'merge' => true],
    ['id' => 'asupdoit', 'kind' => 'detail', 'group' => '전체 덤프', 'cmd' => 'options autosupport.doit "점검"', 'match' => '/autosupport\.doit/', 'point' => 'AutoSupport 즉시 전송 (NetApp 지원 분석용)', 'rule' => 'info', 'what' => '줄'],
];

function ck7_config($lines) {
    $t = implode("\n", $lines);
    if (preg_match('/no configuration errors/i', $t)) return ['normal', '구성 오류 없음'];
    $rows = array_values(array_filter($lines, function ($l) { return trim($l) !== ''; }));
    return $rows ? ['warning', '구성 오류 의심: ' . mb_substr(trim($rows[0]), 0, 70)] : ['info', '출력 확인'];
}
function ck7_cf($lines) {
    $t = implode("\n", $lines);
    if (preg_match('/(has taken over|takeover in progress|in takeover|partner is down|takeover.*(disabled|not possible))/i', $t)) return ['critical', 'Takeover 상태이거나 파트너 다운'];
    if (preg_match('/partner is up|cluster enabled,?\s+\S+\s+is up/i', $t)) return ['normal', 'Cluster enabled, partner is up'];
    if (preg_match('/cluster (not licensed|disabled)/i', $t)) return ['info', '단일 컨트롤러 또는 cluster 비활성'];
    return ['info', '출력 확인'];
}
function ck7_raid($lines) {
    $t = implode("\n", $lines);
    if (preg_match('/\b(failed|reconstruct(ing|ion)?|degraded)\b/i', $t)) return ['critical', 'failed/reconstructing 디스크 또는 degraded RAID 있음'];
    $n = preg_match_all('/^\s*spare\s/mi', $t);
    return $n ? ['normal', "RAID 정상 · Spare {$n}EA"] : (preg_match('/RAID group/i', $t) ? ['warning', 'Spare 디스크 없음'] : ['info', '출력 확인']);
}
function ck7_failed($lines) {
    $t = implode("\n", $lines);
    if (preg_match('/Broken disks\s*\(empty\)|\(empty\)/i', $t)) return ['normal', 'Failed 디스크 없음'];
    $n = preg_match_all('/^\s*(failed|broken|admin removed|bypassed)\s/mi', $t);
    return $n ? ['critical', "Failed 디스크 {$n}EA"] : ['normal', 'Failed 디스크 없음'];
}
function ck7_spare($lines) {
    $t = implode("\n", $lines); $n = preg_match_all('/^\s*spare\s/mi', $t);
    if (!$n && preg_match('/spare disks\s*\(empty\)|no spare/i', $t)) return ['warning', 'Spare 디스크 없음'];
    return $n ? ['normal', "Spare {$n}EA"] : ['info', '출력 확인'];
}
function ck7_messages($lines) {
    // 7-Mode messages 형식: "Sun Nov 29 10:00:00 KST [filer:wafl.vol.full:warning]: ..."
    $t = implode("\n", $lines);
    $e = preg_match_all('/:(emergency|alert|critical)\]/i', $t); $r = preg_match_all('/:error\]/i', $t); $w = preg_match_all('/:warning\]/i', $t);
    if ($e) return ['critical', "EMERGENCY/ALERT/CRITICAL {$e}건, ERROR {$r}건"];
    return $r ? ['warning', "ERROR {$r}건, WARNING {$w}건"] : ['normal', 'ERROR 이상 메시지 없음' . ($w ? " (WARNING {$w}건)" : '')];
}
function ck7_path($lines) {
    $single = 0; $n = 0;
    foreach ($lines as $l) if (preg_match('/^\s*\w+\.\d+(\.\d+)?\s/', $l)) { $n++; if (count(preg_split('/\s+/', trim($l))) < 6) $single++; }
    if (!$n) return ['info', '출력 확인'];
    return $single ? ['warning', "단일 경로 의심 {$single}건"] : ['normal', "경로 이중화 확인 ({$n}개 디스크)"];
}
