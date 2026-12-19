<?php
/* MRS - 공통 라이브러리 (DB, 스키마, 설정, 권한, 헬퍼)
   지원 환경: PHP 7.4 / 8.2 / 8.4, MariaDB 10.x (InnoDB, utf8mb4) — PMS 와 같은 웹호스팅
   MRS 는 공유 DB 에 mrs_ 로 시작하는 테이블만 추가하며, 기존(pms_) 테이블은 읽기만 합니다. */
date_default_timezone_set('Asia/Seoul');
mb_internal_encoding('UTF-8');
const MRS_VERSION = '1.0.0';
const SCHEMA_V = '50';

function cfg() {
    static $c = false;
    if ($c === false) {
        $f = __DIR__ . '/../config.php';
        $c = is_file($f) ? (require $f) : null;
    }
    return $c;
}
function data_dir() { $d = __DIR__ . '/../data'; if (!is_dir($d)) @mkdir($d, 0755, true); return realpath($d); }

function db_connect($c) {
    if (($c['driver'] ?? 'mysql') === 'sqlite') {
        $pdo = new PDO('sqlite:' . $c['path']);
        $pdo->exec('PRAGMA foreign_keys = ON');
    } else {
        $dsn = 'mysql:host=' . $c['host'] . ';port=' . ($c['port'] ?? 3306) . ';dbname=' . $c['name'] . ';charset=utf8mb4';
        $pdo = new PDO($dsn, $c['user'], $c['pass'], [PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4"]);
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $pdo;
}
function db($set = null) {
    static $pdo = null;
    if ($set) $pdo = $set;
    if (!$pdo) $pdo = db_connect(cfg()['db']);
    return $pdo;
}
function driver() { return db()->getAttribute(PDO::ATTR_DRIVER_NAME); }
function q($sql, $p = []) { $s = db()->prepare($sql); $s->execute(array_values($p)); return $s; }
function all($sql, $p = []) { return q($sql, $p)->fetchAll(); }
function one($sql, $p = []) { $r = q($sql, $p)->fetch(); return $r ?: null; }
function val($sql, $p = []) { $r = q($sql, $p)->fetch(PDO::FETCH_NUM); return $r ? $r[0] : null; }
function ins($t, $d) {
    $k = array_keys($d);
    q("INSERT INTO $t (" . implode(',', $k) . ") VALUES (" . implode(',', array_fill(0, count($k), '?')) . ")", $d);
    return (int)db()->lastInsertId();
}
function upd($t, $d, $id) {
    if (!$d) return;
    $set = implode(',', array_map(function ($k) { return "$k=?"; }, array_keys($d)));
    $p = array_values($d); $p[] = $id;
    q("UPDATE $t SET $set WHERE id=?", $p);
}
function now() { return date('Y-m-d H:i:s'); }
function today() { return date('Y-m-d'); }
function jd($s, $def = []) { if ($s === null || $s === '') return $def; $v = json_decode($s, true); return $v === null ? $def : $v; }
function je($v) { return json_encode($v, JSON_UNESCAPED_UNICODE); }
function s($v, $n = 255) { return mb_substr(trim((string)$v), 0, $n); }
function has_table($t) {
    try {
        if (driver() === 'sqlite') return (bool)val("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?", [$t]);
        return (bool)val("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?", [$t]);
    } catch (Throwable $e) { return false; }
}
function table_columns($t) {
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $t)) return [];
    try {
        if (driver() === 'sqlite') return array_column(all("PRAGMA table_info($t)"), 'name');
        return array_column(all("SHOW COLUMNS FROM `$t`"), 'Field');
    } catch (Throwable $e) { return []; }
}

/* ---------- 스키마 (mrs_ 테이블만) ---------- */
function schema_sql($driver) {
    $my = $driver !== 'sqlite';
    $pk = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $end = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $T = $my ? 'MEDIUMTEXT' : 'TEXT';
    $t = [];
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_user (id $pk, username VARCHAR(64) NOT NULL UNIQUE, full_name VARCHAR(100), email VARCHAR(200), phone VARCHAR(50),
        title VARCHAR(50), password_hash VARCHAR(255) NOT NULL, role VARCHAR(20) NOT NULL DEFAULT 'engineer', permissions TEXT, is_active INT NOT NULL DEFAULT 1,
        leader_id INT, dept_id INT, pw_due_at VARCHAR(19), sign_file VARCHAR(120), must_change_pw INT NOT NULL DEFAULT 0, fail_count INT NOT NULL DEFAULT 0, locked_until VARCHAR(19), last_login_at VARCHAR(19), created_at VARCHAR(19), updated_at VARCHAR(19))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_customer (id $pk, legacy_customer_id VARCHAR(64), name VARCHAR(200) NOT NULL, address VARCHAR(500), site VARCHAR(200),
        memo TEXT, created_at VARCHAR(19), updated_at VARCHAR(19), ai_off INT NOT NULL DEFAULT 0, inspect_cycle INT NOT NULL DEFAULT 0, contract_ended_at VARCHAR(19), contract_end_note VARCHAR(500), raw_purged_at VARCHAR(19), report_mode VARCHAR(10) NOT NULL DEFAULT 'mail', sign_types VARCHAR(200))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_customer_contact (id $pk, customer_id INT NOT NULL, name VARCHAR(100) NOT NULL, department VARCHAR(100), position VARCHAR(100),
        email VARCHAR(200), phone VARCHAR(50), receive_reports INT NOT NULL DEFAULT 1, is_primary INT NOT NULL DEFAULT 0, sign_role VARCHAR(10), created_at VARCHAR(19), updated_at VARCHAR(19))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_equipment (id $pk, customer_id INT NOT NULL, name VARCHAR(100) NOT NULL, vendor VARCHAR(50), model VARCHAR(100), serial VARCHAR(200),
        os_version VARCHAR(100), ha_type VARCHAR(50), disk_info VARCHAR(200), location VARCHAR(200), contract_type VARCHAR(100), memo TEXT, is_active INT NOT NULL DEFAULT 1,
        disposed_at VARCHAR(19), dispose_note VARCHAR(500), exclude_vols VARCHAR(500), mgmt_host VARCHAR(200), access_info TEXT, equip_class VARCHAR(10) NOT NULL DEFAULT 'maint', maint_off_at VARCHAR(19), maint_off_reason VARCHAR(500), created_at VARCHAR(19), updated_at VARCHAR(19))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_log_file (id $pk, customer_id INT NOT NULL, equipment_id INT, collected_at VARCHAR(19), original_name VARCHAR(300),
        stored_path VARCHAR(600), size_bytes INT NOT NULL DEFAULT 0, sha256 VARCHAR(64), parsed $T, note VARCHAR(500), uploaded_by INT,
        status VARCHAR(20), n_crit INT, n_warn INT, used_report_id INT, used_at VARCHAR(19), kind VARCHAR(10), collected_src VARCHAR(10), created_at VARCHAR(19), updated_at VARCHAR(19))$end";
    // 성능 아카이브(perf_archive.7z): 원본은 보관 기한(기본 90일)이 지나면 자동 삭제, 분석 요약은 남김
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_perf_archive (id $pk, customer_id INT NOT NULL, equipment_id INT NOT NULL, original_name VARCHAR(300), stored_path VARCHAR(600),
        size_bytes BIGINT NOT NULL DEFAULT 0, received_bytes BIGINT NOT NULL DEFAULT 0, upload_token VARCHAR(64), status VARCHAR(20) NOT NULL DEFAULT 'uploading',
        summary $T, analysis $T, ai_model VARCHAR(60), period_from VARCHAR(19), period_to VARCHAR(19), expires_at VARCHAR(19), keep_forever INT NOT NULL DEFAULT 0,
        file_deleted_at VARCHAR(19), uploaded_by INT, used_report_id INT, created_at VARCHAR(19), updated_at VARCHAR(19))$end";
    // 고객 담당 배정: kind = main(정) / sub(부). 자료는 고객에 붙어 있으므로 배정을 옮겨도 그대로 유지됩니다.
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_customer_assign (id $pk, customer_id INT NOT NULL, user_id INT NOT NULL, kind VARCHAR(10) NOT NULL DEFAULT 'sub', created_at VARCHAR(19))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_report_template (id $pk, name VARCHAR(200) NOT NULL, report_type VARCHAR(30), customer_id INT, file_format VARCHAR(10),
        stored_path VARCHAR(600), original_name VARCHAR(300), description TEXT, placeholders TEXT, is_active INT NOT NULL DEFAULT 1, created_at VARCHAR(19), updated_at VARCHAR(19))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_report (id $pk, report_no VARCHAR(40) NOT NULL UNIQUE, customer_id INT NOT NULL, report_type VARCHAR(30), work_subtype VARCHAR(30),
        template_id INT, title VARCHAR(300), variant VARCHAR(10), status VARCHAR(20) NOT NULL DEFAULT 'draft', inspection_date VARCHAR(20), inspection_src VARCHAR(10), service_codes TEXT,
        analysis $T, plan $T, ai_advice TEXT, ai_model VARCHAR(60), ai_generated_at VARCHAR(19), diagnosis TEXT, diagnosis_reviewed INT NOT NULL DEFAULT 0,
        visual_inspection TEXT, final_comment TEXT, overall_status VARCHAR(20), engineer_id INT, include_perf INT NOT NULL DEFAULT 1, revision INT NOT NULL DEFAULT 0, revision_note TEXT, approved_by INT, approved_at VARCHAR(19), approval_reminded_at VARCHAR(19), form_id INT, ai_chat TEXT, form_extra TEXT, sign_required INT NOT NULL DEFAULT 0, sign_status VARCHAR(10), signed_at VARCHAR(19), signed_name VARCHAR(100), sign_method VARCHAR(10), created_by INT, completed_at VARCHAR(19), sent_at VARCHAR(19),
        created_at VARCHAR(19), updated_at VARCHAR(19))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_report_equipment (id $pk, report_id INT NOT NULL, equipment_id INT NOT NULL, seq INT NOT NULL DEFAULT 1)$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_report_log (id $pk, report_id INT NOT NULL, log_id INT NOT NULL)$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_report_log_used (id $pk, report_id INT NOT NULL, log_id INT NOT NULL)$end"; // 보고서 분석에 실제로 쓴 로그 (직접 고른 것 + 자동으로 고른 것)
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_report_file (id $pk, report_id INT NOT NULL, file_format VARCHAR(10), kind VARCHAR(20), filename VARCHAR(300),
        stored_path VARCHAR(600), size_bytes INT NOT NULL DEFAULT 0, created_at VARCHAR(19), uploaded_by INT, pages INT, note VARCHAR(300))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_mail_log (id $pk, report_id INT NOT NULL, recipients TEXT, cc TEXT, subject VARCHAR(300), status VARCHAR(20), error TEXT,
        sent_by INT, created_at VARCHAR(19))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_audit_log (id $pk, at VARCHAR(19), user_id INT, user_name VARCHAR(110), action VARCHAR(50), target VARCHAR(150), detail TEXT, ip VARCHAR(45))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_dept (id $pk, name VARCHAR(100) NOT NULL, sort_no INT NOT NULL DEFAULT 0, created_at VARCHAR(19))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_ignore_rule (id $pk, equipment_id INT, rule_key VARCHAR(300) NOT NULL, category VARCHAR(50), title VARCHAR(300), reason VARCHAR(500),
        created_by INT, created_at VARCHAR(19))$end";
    // NetApp 부품 기준 자료 (Hardware Universe 엑셀 → parts_seed.json). 기준 파일이 바뀌면 통째로 다시 넣음
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_part_disk (id $pk, pn VARCHAR(100), type VARCHAR(60), capacity VARCHAR(40), physical VARCHAR(40), right_sized VARCHAR(40), encrypted VARCHAR(20), rpm VARCHAR(20),
        checksum VARCHAR(20), iface VARCHAR(40), eoa VARCHAR(20), eos VARCHAR(20), standards VARCHAR(100), platforms TEXT, shelves TEXT)$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_part_disk_model (id $pk, model VARCHAR(100), prefix VARCHAR(30), pn VARCHAR(100), firmware VARCHAR(300), vendor_eos VARCHAR(40))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_part_adapter (id $pk, pn VARCHAR(100), family VARCHAR(40), mfg_pn VARCHAR(40), descr VARCHAR(200), category VARCHAR(200), bus VARCHAR(40), plug VARCHAR(40),
        optical VARCHAR(10), protocols VARCHAR(300), min_os TEXT, eoa VARCHAR(20), eos VARCHAR(20))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_part_shelf (id $pk, model VARCHAR(60), specs TEXT)$end";
    $t[] = "CREATE INDEX idx_part_dm_model ON mrs_part_disk_model (model)";
    $t[] = "CREATE INDEX idx_part_dm_prefix ON mrs_part_disk_model (prefix)";
    $t[] = "CREATE INDEX idx_part_disk_pn ON mrs_part_disk (pn)";
    $t[] = "CREATE INDEX idx_part_ad_mfg ON mrs_part_adapter (mfg_pn)";
    $t[] = "CREATE INDEX idx_part_ad_pn ON mrs_part_adapter (pn)";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_os_risk (id $pk, seed_key VARCHAR(60), component VARCHAR(10) NOT NULL DEFAULT 'os', match_pat VARCHAR(200), kind VARCHAR(10) NOT NULL, family VARCHAR(10) NOT NULL, ver_from VARCHAR(30), ver_to VARCHAR(30),
        full_end VARCHAR(10), limited_end VARCHAR(10), self_end VARCHAR(10), severity VARCHAR(10), title VARCHAR(300), detail TEXT, recommendation TEXT, source VARCHAR(500),
        verified INT NOT NULL DEFAULT 0, is_active INT NOT NULL DEFAULT 1, edited INT NOT NULL DEFAULT 0, updated_at VARCHAR(19), updated_by INT)$end"; // OS 버전 위험 목록
    // 고객 점검양식 (AI 재현 양식): spec = 양식 설계 JSON, history = 이전 설계 (되돌리기용, 최근 15개)
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_form (id $pk, name VARCHAR(200) NOT NULL, customer_id INT, report_type VARCHAR(30) NOT NULL DEFAULT '', source_name VARCHAR(300), source_path VARCHAR(600),
        source_text $T, spec $T, history $T, ai_analysis $T, fill_mode VARCHAR(10), fill_map $T, variant_of INT, ai_note $T, ai_model VARCHAR(60), status VARCHAR(20) NOT NULL DEFAULT 'active', created_by INT, created_at VARCHAR(19), updated_by INT, updated_at VARCHAR(19))$end";
    // 고객별 양식 선택 기록 (가장 최근 줄이 지금 적용 중, form_id 가 비면 표준 양식으로 되돌림)
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_customer_form (id $pk, customer_id INT NOT NULL, report_type VARCHAR(30) NOT NULL DEFAULT '', form_id INT, note VARCHAR(300), selected_by INT, selected_at VARCHAR(19))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_report_revision (id $pk, report_id INT NOT NULL, revision INT NOT NULL, reason TEXT, files TEXT, created_by INT, created_at VARCHAR(19))$end"; // 정정 전 판(파일) 기록
    // 고객 서명 요청 (v23): 서명 링크는 1회용 토큰(해시만 저장)·유효기간. method = web(메일 링크)·onsite(현장 기기)·paper(종이 서명 스캔)
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_sign_request (id $pk, report_id INT NOT NULL, revision INT NOT NULL DEFAULT 0, token_hash VARCHAR(64), method VARCHAR(10) NOT NULL DEFAULT 'web', status VARCHAR(10) NOT NULL DEFAULT 'open',
        signer_name VARCHAR(100), signer_email VARCHAR(200), signer_contact_id INT, expires_at VARCHAR(19), doc_file_id INT, doc_sha256 VARCHAR(64), created_by INT, created_at VARCHAR(19), opened_at VARCHAR(19),
        signed_at VARCHAR(19), signed_name VARCHAR(100), signed_title VARCHAR(100), sign_ip VARCHAR(45), sign_ua VARCHAR(300), sign_image VARCHAR(200), signed_file_id INT, signed_sha256 VARCHAR(64), note VARCHAR(500),
        revoked_at VARCHAR(19), revoke_reason VARCHAR(200), mail_status VARCHAR(20), mail_error TEXT)$end";
    // 점검 이력 (v25): 보고서를 최종 확정하면 한 줄 자동(src=auto, report_id), MRS 이전 이력은 직접 입력(src=manual). summary = 보고서에서 읽은 요약, note = 직접 적은 주요 내용
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_inspect_history (id $pk, customer_id INT NOT NULL, inspect_date VARCHAR(10) NOT NULL DEFAULT '', kind VARCHAR(40) NOT NULL DEFAULT '', target VARCHAR(300) NOT NULL DEFAULT '',
        engineer VARCHAR(100) NOT NULL DEFAULT '', result VARCHAR(10) NOT NULL DEFAULT '', summary VARCHAR(300) NOT NULL DEFAULT '', note VARCHAR(500) NOT NULL DEFAULT '', src VARCHAR(10) NOT NULL DEFAULT 'manual',
        report_id INT, created_by INT, created_at VARCHAR(19), updated_at VARCHAR(19))$end";
    // 사이트 = 점검 이력 대장 (v30): 고객마다 보통 1개, 지역별로 나뉘면 2개 이상. 장비(mrs_equipment.site_id)·점검 이력 줄(mrs_inspect_history.site_id)·점검 건(mrs_report.site_id)이 사이트에 속함
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_site (id $pk, customer_id INT NOT NULL, name VARCHAR(100) NOT NULL, note VARCHAR(300) NOT NULL DEFAULT '', created_by INT, created_at VARCHAR(19), updated_at VARCHAR(19))$end";
    // 작업 일지 (v31): 사이트별 장애지원·작업지원·원격지원·부품교체·메일대응·기타 기록 한 줄. kind = fault/work/remote/part/mail/etc, work_at = 일이 있었던 일시
    //   incident_id·case_id = 장애 건·벤더 케이스에 덧붙인 줄일 때 그 번호 (2·3단계에서 씀)
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_worklog (id $pk, customer_id INT NOT NULL, site_id INT, equipment_id INT, kind VARCHAR(10) NOT NULL DEFAULT 'etc', body TEXT, work_at VARCHAR(19) NOT NULL DEFAULT '',
        incident_id INT, case_id INT, is_auto INT NOT NULL DEFAULT 0, created_by INT, created_name VARCHAR(100) NOT NULL DEFAULT '', created_at VARCHAR(19), updated_by INT, updated_at VARCHAR(19), client_key VARCHAR(40))$end";
    // 장애 건 · 벤더 케이스 (v32): 장애지원 기록을 저장하면 장애 건이 생기고(status open → done), 벤더 케이스는 장애 건에 붙음
    //   벤더 케이스 status = open 열림 / vendor 벤더 대기 / customer 고객 대기 / part 부품 대기 / solved 해결 / closed 종료, status_at = 상태가 바뀐 시각 (7일 넘게 그대로면 멈춘 케이스)
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_incident (id $pk, customer_id INT NOT NULL, site_id INT, equipment_id INT, title VARCHAR(200) NOT NULL DEFAULT '', kind VARCHAR(10) NOT NULL DEFAULT 'fault', status VARCHAR(10) NOT NULL DEFAULT 'open',
        opened_at VARCHAR(19) NOT NULL DEFAULT '', closed_at VARCHAR(19), owner_id INT, owner_name VARCHAR(100) NOT NULL DEFAULT '', cause VARCHAR(1000), action VARCHAR(1000), created_by INT, created_at VARCHAR(19), updated_at VARCHAR(19))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_vendor_case (id $pk, incident_id INT NOT NULL, vendor VARCHAR(50) NOT NULL DEFAULT 'NetApp', case_no VARCHAR(50) NOT NULL DEFAULT '', priority VARCHAR(4) NOT NULL DEFAULT '', status VARCHAR(10) NOT NULL DEFAULT 'open',
        opened_at VARCHAR(10) NOT NULL DEFAULT '', closed_at VARCHAR(19), status_at VARCHAR(19), next_check VARCHAR(10), rma_no VARCHAR(100), tracking_no VARCHAR(100), cause VARCHAR(1000), action VARCHAR(1000), parts VARCHAR(1000),
        created_by INT, created_at VARCHAR(19), updated_at VARCHAR(19), stale_mailed_at VARCHAR(19))$end";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_worklog_file (id $pk, worklog_id INT NOT NULL, stored_path VARCHAR(300) NOT NULL DEFAULT '', original_name VARCHAR(200) NOT NULL DEFAULT '', size_bytes INT NOT NULL DEFAULT 0,
        width INT NOT NULL DEFAULT 0, height INT NOT NULL DEFAULT 0, uploaded_by INT, uploaded_name VARCHAR(100) NOT NULL DEFAULT '', created_at VARCHAR(19))$end";
    $t[] = "CREATE INDEX idx_wlfile_w ON mrs_worklog_file (worklog_id)";
    // 지원 건 의견 (v35): 진행 기록과 따로 다는 의견. 누가 언제 썼는지 남음
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_incident_note (id $pk, incident_id INT NOT NULL, body TEXT, created_by INT, created_name VARCHAR(100) NOT NULL DEFAULT '', created_at VARCHAR(19))$end";
    $t[] = "CREATE INDEX idx_incnote_inc ON mrs_incident_note (incident_id)";
    /* v36: 의견 읽음 (사람마다 건별로 마지막으로 본 의견 번호) */
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_incident_seen (id $pk, incident_id INT NOT NULL, user_id INT NOT NULL, last_note_id INT NOT NULL DEFAULT 0, seen_at VARCHAR(19))$end";
    $t[] = "CREATE INDEX idx_incseen_user ON mrs_incident_seen (user_id, incident_id)";
    // v38: 작업 일지 기록·지원 건의 장비 여러 대 (사용자 지시 2026-12-10 "작업일지에도 장비 선택시 여러대를 선택가능하게"). 고른 장비를 모두 담고,
    //   mrs_worklog.equipment_id·mrs_incident.equipment_id 에는 그중 첫 장비를 그대로 둠 (예전 화면·엑셀이 쓰는 대표 장비)
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_worklog_equipment (id $pk, worklog_id INT NOT NULL, equipment_id INT NOT NULL)$end";
    $t[] = "CREATE INDEX idx_wleq_w ON mrs_worklog_equipment (worklog_id)";
    $t[] = "CREATE INDEX idx_wleq_e ON mrs_worklog_equipment (equipment_id)";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_incident_equipment (id $pk, incident_id INT NOT NULL, equipment_id INT NOT NULL)$end";
    $t[] = "CREATE INDEX idx_inceq_i ON mrs_incident_equipment (incident_id)";
    $t[] = "CREATE INDEX idx_inceq_e ON mrs_incident_equipment (equipment_id)";
    $t[] = "CREATE INDEX idx_incident_st ON mrs_incident (status, opened_at)";
    $t[] = "CREATE INDEX idx_incident_eq ON mrs_incident (equipment_id)";
    $t[] = "CREATE INDEX idx_vcase_inc ON mrs_vendor_case (incident_id)";
    $t[] = "CREATE INDEX idx_worklog_inc ON mrs_worklog (incident_id)";
    $t[] = "CREATE INDEX idx_worklog_cust ON mrs_worklog (customer_id, work_at)";
    $t[] = "CREATE INDEX idx_worklog_eq ON mrs_worklog (equipment_id, work_at)";
    $t[] = "CREATE INDEX idx_worklog_at ON mrs_worklog (work_at)";
    // 현장 점검표 빈 양식 구성 저장 (v26): customer_id 가 비면 공용(모든 고객). spec = 고른 항목(순서)·표별 칸 이름·빈 줄 수·추가 표 JSON
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_sheet_preset (id $pk, customer_id INT, name VARCHAR(100) NOT NULL, spec $T, created_by INT, created_at VARCHAR(19), updated_by INT, updated_at VARCHAR(19))$end";
    // 제출 회사 (v27): 점검은 우리 직원이 하지만 보고서를 다른 회사 이름으로 낼 때 쓰는 회사 목록. logo = data 아래 상대 경로
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_vendor (id $pk, name VARCHAR(100) NOT NULL, address VARCHAR(300) NOT NULL DEFAULT '', tel VARCHAR(50) NOT NULL DEFAULT '', email VARCHAR(200) NOT NULL DEFAULT '',
        logo VARCHAR(200), is_active INT NOT NULL DEFAULT 1, created_by INT, created_at VARCHAR(19), updated_at VARCHAR(19))$end";
    // 고객에 붙여 둔 스캔 (v28): 보고서가 아직 없을 때 올린 현장 점검표·빈 양식 스캔. 나중에 보고서에 연결하면 mrs_report_file(kind=sheet) 로 옮겨 갑니다
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_customer_scan (id $pk, customer_id INT NOT NULL, filename VARCHAR(300), stored_path VARCHAR(600), file_format VARCHAR(10), size_bytes INT NOT NULL DEFAULT 0,
        pages INT NOT NULL DEFAULT 0, note VARCHAR(300) NOT NULL DEFAULT '', from_report VARCHAR(60) NOT NULL DEFAULT '', uploaded_by INT, created_at VARCHAR(19))$end";
    // v43: MRS 수집기(윈도우 프로그램) 전용 열쇠. 수집기에서 한 번 로그인(메일 인증 코드 포함)하면 받는 열쇠로 collect/ 길만 씀. token_hash = sha256, 원래 값은 저장 안 함 (2026-12-15)
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_collector_token (id $pk, user_id INT NOT NULL, token_hash VARCHAR(64) NOT NULL, device VARCHAR(100) NOT NULL DEFAULT '', created_at VARCHAR(19), last_used_at VARCHAR(19), last_ip VARCHAR(45), revoked_at VARCHAR(19))$end";
    $t[] = "CREATE INDEX idx_coltok_hash ON mrs_collector_token (token_hash)";
    // v44: PMS 유지보수 대상장비 동기화 (2026-12-16). MRS 에서 지운 PMS 장비는 다시 가져오지 않게 적어 둠 (PMS 표는 바꾸지 않음)
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_pms_eq_skip (id $pk, pms_eq_id VARCHAR(64) NOT NULL, customer_id INT, name VARCHAR(100), serial VARCHAR(200), reason VARCHAR(200), by_user INT, created_at VARCHAR(19))$end";
    $t[] = "CREATE INDEX ix_mrs_pmsskip ON mrs_pms_eq_skip (pms_eq_id)";
    // v50 (MRS 2.2.0, 2026-12-19 "클릭위치마다 로그를 남겨 데이타를 누적… 관리자만… 일/주/월/년간을 모니터링… 파일을 db에 보관하고 다운로드"):
    //   mrs_click_log = 화면 클릭 하나하나(원본), mrs_click_day = 날짜·화면·누른 곳·사용자별 건수(오래 두는 합계), mrs_click_file = DB 안에 보관하는 기록 파일(엑셀, base64)
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_click_log (id $pk, at VARCHAR(19) NOT NULL, day VARCHAR(10) NOT NULL, user_id INT, user_name VARCHAR(110), role VARCHAR(20), page VARCHAR(60) NOT NULL DEFAULT '', page_title VARCHAR(100) NOT NULL DEFAULT '',
        target VARCHAR(200) NOT NULL DEFAULT '', tag VARCHAR(20) NOT NULL DEFAULT '', area VARCHAR(20) NOT NULL DEFAULT '', x INT NOT NULL DEFAULT 0, y INT NOT NULL DEFAULT 0, vw INT NOT NULL DEFAULT 0, vh INT NOT NULL DEFAULT 0, flag VARCHAR(10) NOT NULL DEFAULT '', sess VARCHAR(20) NOT NULL DEFAULT '')$end";
    $t[] = "CREATE INDEX ix_mrs_click_day ON mrs_click_log (day)";
    $t[] = "CREATE INDEX ix_mrs_click_pd ON mrs_click_log (page, day)";
    $t[] = "CREATE INDEX ix_mrs_click_ud ON mrs_click_log (user_id, day)";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_click_day (id $pk, day VARCHAR(10) NOT NULL, page VARCHAR(60) NOT NULL DEFAULT '', target VARCHAR(200) NOT NULL DEFAULT '', user_id INT NOT NULL DEFAULT 0, n INT NOT NULL DEFAULT 0, n_rage INT NOT NULL DEFAULT 0, n_err INT NOT NULL DEFAULT 0)$end";
    $t[] = "CREATE INDEX ix_mrs_clickd_d ON mrs_click_day (day, page)";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_click_file (id $pk, name VARCHAR(200) NOT NULL, d_from VARCHAR(10), d_to VARCHAR(10), kind VARCHAR(10) NOT NULL DEFAULT 'manual', fmt VARCHAR(10) NOT NULL DEFAULT 'xlsx',
        n_rows INT NOT NULL DEFAULT 0, size_bytes INT NOT NULL DEFAULT 0, content " . ($my ? 'LONGTEXT' : 'TEXT') . ", note VARCHAR(300) NOT NULL DEFAULT '', created_by INT, created_name VARCHAR(110), created_at VARCHAR(19))$end";
    $t[] = "CREATE INDEX ix_mrs_clickf_k ON mrs_click_file (kind, d_from)";
    $t[] = "CREATE TABLE IF NOT EXISTS mrs_setting (k VARCHAR(64) NOT NULL PRIMARY KEY, v TEXT, is_secret INT NOT NULL DEFAULT 0, updated_at VARCHAR(19), updated_by INT)$end";
    $ix = [
        'ix_mrs_cust_legacy ON mrs_customer (legacy_customer_id)', 'ix_mrs_contact_c ON mrs_customer_contact (customer_id)',
        'ix_mrs_eq_c ON mrs_equipment (customer_id)', 'ix_mrs_ign_e ON mrs_ignore_rule (equipment_id)', 'ix_mrs_log_c ON mrs_log_file (customer_id)', 'ix_mrs_log_e ON mrs_log_file (equipment_id)', 'ix_mrs_log_ek ON mrs_log_file (equipment_id, kind, collected_at)', 'ix_mrs_log_st ON mrs_log_file (status)', 'ix_mrs_log_cu ON mrs_log_file (customer_id, used_report_id, kind)',
        'ix_mrs_log_at ON mrs_log_file (collected_at)', 'ix_mrs_rep_c ON mrs_report (customer_id)', 'ix_mrs_rep_st ON mrs_report (status)', 'ix_mrs_rep_ov ON mrs_report (overall_status)', 'ix_mrs_rep_eng ON mrs_report (engineer_id)', 'ix_mrs_rep_up ON mrs_report (updated_at)', 'ix_mrs_rep_ct ON mrs_report (customer_id, report_type, status, inspection_date)', 'ix_mrs_rep_es ON mrs_report (engineer_id, status, inspection_date, overall_status)',
        'ux_mrs_rep_eq ON mrs_report_equipment (report_id, equipment_id)', 'ix_mrs_rep_eq_e ON mrs_report_equipment (equipment_id)', 'ux_mrs_rep_log ON mrs_report_log (report_id, log_id)', 'ux_mrs_rep_lused ON mrs_report_log_used (report_id, log_id)', 'ix_mrs_rep_lused_l ON mrs_report_log_used (log_id)',
        'ix_mrs_rfile_r ON mrs_report_file (report_id)', 'ux_mrs_assign ON mrs_customer_assign (customer_id, user_id)', 'ix_mrs_assign_u ON mrs_customer_assign (user_id)', 'ix_mrs_perf_e ON mrs_perf_archive (equipment_id)', 'ix_mrs_mail_r ON mrs_mail_log (report_id)', 'ix_mrs_audit_at ON mrs_audit_log (at)', 'ix_mrs_audit_tg ON mrs_audit_log (target)', 'ix_mrs_cform_c ON mrs_customer_form (customer_id)', 'ix_mrs_sign_r ON mrs_sign_request (report_id)', 'ix_mrs_sign_t ON mrs_sign_request (token_hash)', 'ix_mrs_rep_sign ON mrs_report (sign_status)', 'ix_mrs_ihist_c ON mrs_inspect_history (customer_id, inspect_date)', 'ix_mrs_ihist_r ON mrs_inspect_history (report_id)', 'ix_mrs_site_c ON mrs_site (customer_id)', 'ix_mrs_spreset_c ON mrs_sheet_preset (customer_id)', 'ix_mrs_cscan_c ON mrs_customer_scan (customer_id)',
    ];
    foreach ($ix as $i) $t[] = (strpos($i, 'ux_') === 0 ? 'CREATE UNIQUE INDEX ' : 'CREATE INDEX ') . $i;
    return $t;
}
function install_schema($pdo, $driver) {
    // v1 → v2: 기존 테이블에 열 추가 (데이터는 그대로)
    // v2 → v3: 팀장(leader_id), 보고서 제외 볼륨, 성능 아카이브 포함 여부
    // v4 → v5: 부서(dept_id), 비밀번호 변경 주기(pw_due_at), 부서·무시 규칙 테이블
    // v3 → v4: 장비 접속 정보 (관리 IP — 첫 로그에서 자동 수집, 직접 수정 가능)
    // v5 → v6: 정정본 (mrs_report.revision, revision_note, mrs_report_revision 테이블), 고객별 AI 끄기 (mrs_customer.ai_off)
    // v16 → v17: 응답 속도용 인덱스 (로그: 장비·종류·수집 시각 / 판정 상태 / 고객·사용 여부, 보고서: 고객·종류·상태 / 담당자·상태)
    // v15 → v16: 기타 파일 (mrs_log_file.kind = 'etc' — 사진·문서 등 로그가 아닌 파일. 분석·자동 선택에서 빠짐)
    // v14 → v15: 초기화 시각 mrs_log_file.used_at (1년 뒤 원본 자동 삭제)
    // v13 → v14: 보고서에 쓴 로그·성능 파일 표시 (mrs_log_file.used_report_id, mrs_perf_archive.used_report_id). v13 의 cycle_from/cycle_prev 는 옮긴 뒤 지움
    // v12 → v13: 보고서별 양식 추가 줄 mrs_report.form_extra
    // v11 → v12: 엔지니어 서명 이미지 (mrs_user.sign_file)
    // v10 → v11: AI 진단 의견 대화 기록 (mrs_report.ai_chat)
    // v9 → v10: 고객 점검양식 (mrs_form, mrs_customer_form), 보고서에 적용 양식 (mrs_report.form_id)
    // v8 → v9: OS 버전 위험 목록 (mrs_os_risk) + NetApp 공식 지원 종료일 기본 목록
    // v7 → v8: 목록·대시보드 속도용 인덱스 (mrs_report overall_status·engineer_id·updated_at)
    // v6 → v7: 정기점검 주기 (mrs_customer.inspect_cycle), 위험 보고서 승인 (mrs_report.approved_by, approved_at, approval_reminded_at),
    //          계약 종료 (mrs_customer.contract_ended_at, contract_end_note, raw_purged_at)
    $add = ['mrs_equipment' => ['disposed_at' => 'VARCHAR(19)', 'dispose_note' => 'VARCHAR(500)', 'exclude_vols' => 'VARCHAR(500)', 'mgmt_host' => 'VARCHAR(200)', 'access_info' => 'TEXT'], 'mrs_log_file' => ['status' => 'VARCHAR(20)', 'n_crit' => 'INT', 'n_warn' => 'INT', 'used_report_id' => 'INT', 'used_at' => 'VARCHAR(19)', 'kind' => 'VARCHAR(10)'], 'mrs_perf_archive' => ['used_report_id' => 'INT'],
        'mrs_user' => ['leader_id' => 'INT', 'dept_id' => 'INT', 'pw_due_at' => 'VARCHAR(19)', 'sign_file' => 'VARCHAR(120)'], 'mrs_report' => ['include_perf' => 'INT NOT NULL DEFAULT 1', 'revision' => 'INT NOT NULL DEFAULT 0', 'revision_note' => 'TEXT', 'approved_by' => 'INT', 'approved_at' => 'VARCHAR(19)', 'approval_reminded_at' => 'VARCHAR(19)', 'form_id' => 'INT', 'ai_chat' => 'TEXT', 'form_extra' => 'TEXT'], 'mrs_customer' => ['ai_off' => 'INT NOT NULL DEFAULT 0', 'inspect_cycle' => 'INT NOT NULL DEFAULT 0', 'contract_ended_at' => 'VARCHAR(19)', 'contract_end_note' => 'VARCHAR(500)', 'raw_purged_at' => 'VARCHAR(19)']];
    // v19 → v20: 로그 수집 일시의 근거 (mrs_log_file.collected_src: putty·date·asup = 파일 내용, input = 엔지니어 입력, 빈칸 = 확인 안 됨),
    //            보고서 점검일의 근거 (mrs_report.inspection_src: log = 로그 수집일자, input = 엔지니어 입력, 빈칸 = 확인 안 됨)
    $add['mrs_log_file']['collected_src'] = 'VARCHAR(10)'; $add['mrs_report']['inspection_src'] = 'VARCHAR(10)';
    // v20 → v21: 장비 구분 (mrs_equipment.equip_class: maint = 유지보수 대상장비, percall = 퍼콜 대상장비, adhoc = 기타 장비(예전 이름 임의 장비), v44 에서 self = 자체 지원 추가). 이미 등록된 장비는 기본값으로 유지보수
    $add['mrs_equipment']['equip_class'] = "VARCHAR(10) NOT NULL DEFAULT 'maint'";
    // v21 → v22: 유지보수 중단 (기한 만료·중도 해지): mrs_equipment.maint_off_at(중단 시각), maint_off_reason(사유). 중단된 장비는 새 보고서에 넣을 수 없음
    $add['mrs_equipment']['maint_off_at'] = 'VARCHAR(19)'; $add['mrs_equipment']['maint_off_reason'] = 'VARCHAR(500)';
    // v22 → v23: 고객 서명 확인 — 고객 보고 방식(mrs_customer.report_mode: mail = 바로 메일, sign = 서명 확인 필요, sign_types = 서명 받을 보고서 종류 JSON, 비면 모든 종류),
    //            담당자 역할(mrs_customer_contact.sign_role: ops = 운영담당자·서명, maint = 유지보수 담당자·최종 보고 수신), 보고서 서명 상태(mrs_report.sign_required, sign_status: wait/done, signed_at, signed_name, sign_method)
    $add['mrs_customer']['report_mode'] = "VARCHAR(10) NOT NULL DEFAULT 'mail'"; $add['mrs_customer']['sign_types'] = 'VARCHAR(200)';
    $add['mrs_customer_contact'] = ['sign_role' => 'VARCHAR(10)'];
    foreach (['sign_required' => 'INT NOT NULL DEFAULT 0', 'sign_status' => 'VARCHAR(10)', 'signed_at' => 'VARCHAR(19)', 'signed_name' => 'VARCHAR(100)', 'sign_method' => 'VARCHAR(10)'] as $c => $ty) $add['mrs_report'][$c] = $ty;
    // v23 → v24: 양식 깊은 AI 분석 결과(mrs_form.ai_analysis: 구조 분석서·단계 기록). 장비별 반복·작성 시 입력 칸은 설계(spec)와 mrs_report.form_extra 안에 담음
    $add['mrs_form'] = ['ai_analysis' => $driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT'];
    // v24 → v25: 포함 항목 선택 (mrs_report.include_sel = 이 보고서에서 켜고 끈 항목, mrs_customer.include_sel = 고객·종류별 기본 구성), 점검 이력 표 (mrs_inspect_history)
    $add['mrs_report']['include_sel'] = 'TEXT'; $add['mrs_customer']['include_sel'] = 'TEXT';
    // v26 → v27: 제출 회사 (mrs_vendor 테이블, mrs_customer.vendor_id = 고객 기본 제출 회사, mrs_report.vendor_id = 이 보고서의 제출 회사: 비면 고객 기본, 0 = 자사)
    $add['mrs_customer']['vendor_id'] = 'INT'; $add['mrs_report']['vendor_id'] = 'INT';
    // v27 → v28: 스캔 파일 관리 (mrs_report_file.uploaded_by = 올린 사람, pages = 쪽수, note = 메모 / mrs_customer_scan 테이블 = 보고서 없이 고객에 붙여 둔 스캔)
    $add['mrs_report_file'] = ['uploaded_by' => 'INT', 'pages' => 'INT', 'note' => 'VARCHAR(300)', 'ai_read' => 'TEXT']; // ai_read (v29) = 스캔을 AI 로 읽은 제안과 엔지니어가 확인해 반영한 기록
    // v28 → v29: 점검 건 하나로 잇기 (mrs_report.field_out_at = 현장용으로 마지막 출력한 때, field_out_mode = blank 빈 양식 / log 로그 값 포함, field_out_n = 출력 횟수)
    $add['mrs_report'] += ['field_out_at' => 'VARCHAR(19)', 'field_out_mode' => 'VARCHAR(10)', 'field_out_n' => 'INT NOT NULL DEFAULT 0',
        'std_form_id' => 'INT', 'std_form_name' => 'VARCHAR(100)']; // std_form_* = 이 점검 건에 고른 고객 표준 양식 (mrs_sheet_preset). 고른 때의 구성은 include_sel 에 복사해 둠
    // v29 → v30: 사이트별 점검 이력 대장 (mrs_site 테이블, 장비·이력 줄·점검 건의 site_id). 이미 있던 고객별 이력은 그 고객의 '기본' 대장으로 옮김
    $add['mrs_equipment']['site_id'] = 'INT'; $add['mrs_report']['site_id'] = 'INT'; $add['mrs_inspect_history'] = ['site_id' => 'INT'];
    // v30 → v31: 작업 일지 (mrs_worklog 테이블), 장비 설치일 (mrs_equipment.installed_at = YYYY-MM-DD, 오래된 장비 판단 기준)
    $add['mrs_equipment']['installed_at'] = 'VARCHAR(10)';
    // v31 → v32: 장애 건 · 벤더 케이스 (mrs_incident · mrs_vendor_case 테이블). mrs_worklog.is_auto = 1 은 케이스 열림·상태 바꿈처럼 시스템이 남긴 줄 (조회·통계 건수에서 뺌, 장애 건 진행 기록에는 보임)
    $add['mrs_worklog'] = ['is_auto' => 'INT NOT NULL DEFAULT 0'];
    // v32 → v33: 사진 붙이기 (mrs_worklog_file 테이블), 오프라인에서 적어 둔 기록을 두 번 올리지 않게 하는 표 (mrs_worklog.client_key), 멈춘 케이스 알림을 보낸 때 (mrs_vendor_case.stale_mailed_at)
    $add['mrs_worklog']['client_key'] = 'VARCHAR(40)'; $add['mrs_vendor_case'] = ['stale_mailed_at' => 'VARCHAR(19)'];
    // v33 → v34: 지원 건의 분류 (mrs_incident.kind = fault 장애지원 / work 작업지원 / remote 원격지원 / part 부품교체 / mail 메일대응). 기타가 아닌 기록은 모두 건으로 처리 (사용자 지시 2026-12-10). 이미 있던 건은 모두 fault
    $add['mrs_incident'] = ['kind' => "VARCHAR(10) NOT NULL DEFAULT 'fault'"];
    // v36 → v37: 작업 일지와 점검·보고서 잇기 (사용자 지시 2026-12-10). mrs_report.incident_id = 이 점검 건(문서)이 붙은 지원 건. 분류에 정기점검(regular)·특별점검(special) 추가 (표 변화 없음)
    $add['mrs_report']['incident_id'] = 'INT';
    // v37 → v38: 장비 여러 대 (mrs_worklog_equipment·mrs_incident_equipment 표), 벤더 케이스가 어느 장비의 것인지 (mrs_vendor_case.equipment_id, 비우면 건의 대표 장비)
    $add['mrs_vendor_case']['equipment_id'] = 'INT';
    // v38 → v39: 작업 일지에 붙인 파일을 장비별로 로그·데이터 보관함에 (사용자 지시 2026-12-10 "파일이나 자료를 올릴때도 해당 장비 별로").
    //   mrs_worklog_file.equipment_id·log_id = 이 붙임이 들어간 장비와 보관함 파일. mrs_log_file.src('worklog' = 작업 일지에서 넣음)·worklog_id·incident_id = 어느 기록·지원 건에서 왔는지
    $add['mrs_worklog_file'] = ['equipment_id' => 'INT', 'log_id' => 'INT'];
    $add['mrs_log_file']['src'] = 'VARCHAR(10)'; $add['mrs_log_file']['worklog_id'] = 'INT'; $add['mrs_log_file']['incident_id'] = 'INT';
    // v39 → v40: 완료 보고서 (장애처리 보고서·작업 완료 보고서). 작업계획서와 같은 작업 문서 틀을 쓰고 mrs_report.doc_mode = 'done' 으로 구분 (빈 값 = 작업계획서·점검 보고서 그대로)
    $add['mrs_report']['doc_mode'] = 'VARCHAR(10)';
    // v40 → v41: 원본 그대로 채우기 (mrs_form.fill_mode: original = 올린 양식 파일에 값만 넣음, rebuild = MRS 모양으로 다시 그림, 빈 값 = 원본 파일이 PPT·엑셀·워드면 original / fill_map = 채울 칸 표)
    $add['mrs_form'] += ['fill_mode' => 'VARCHAR(10)', 'fill_map' => $driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT'];
    // v41 → v42: MRS 디자인 변형본 (2026-12-11 "원본모양 그대로는 유지하고 MRS기존 디자인으로 변형을 추가"). variant_of = 원본 모양 양식 번호, ai_note = 변형에 대한 AI 의견 JSON
    $add['mrs_form'] += ['variant_of' => 'INT', 'ai_note' => $driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT'];
    // v43 → v44: PMS 장비 동기화. mrs_equipment.pms_eq_id = 이어진 PMS 장비 번호, pms_base = 지난번에 받은 PMS 값(JSON, 바뀐 칸만 덮어쓰려고), pms_synced_at = 마지막 동기화,
    //   pms_gone_at = PMS 대상에서 빠진 때, pms_echo = PMS 가 MRS 에서 가져간 줄과 이어짐(덮어쓰지 않음)
    //   (v44 의 pms_echo, v45 의 mrs_site.pms_name 은 2.1.1(v47) 에서 지움: 예전 PMS 장비 표 연동 정리)
    $add['mrs_equipment'] += ['pms_eq_id' => 'VARCHAR(64)', 'pms_base' => 'TEXT', 'pms_synced_at' => 'VARCHAR(19)', 'pms_gone_at' => 'VARCHAR(19)'];
    // v45 → v46 (MRS 2.1.0, 2026-12-19): CMS 고객장비운용현황 연동. 워런티·백계약 표시 (원본 표에서 받은 값)
    //   pms_maint = 원본에서 유지보수 대상(구분 고정), warranty_on·warranty_end = 워런티 장비·종료일, bc_on·bc_info = 백계약 중·계약 정보 JSON(번호·벤더·SLA·기간)
    $add['mrs_equipment'] += ['pms_maint' => 'INT NOT NULL DEFAULT 0', 'warranty_on' => 'INT NOT NULL DEFAULT 0', 'warranty_end' => 'VARCHAR(10)', 'bc_on' => 'INT NOT NULL DEFAULT 0', 'bc_info' => 'TEXT'];
    // v47 → v48 (MRS 2.1.2, 2026-12-19 "CMS동기화 기준값은 고객을 중심으로… CMS의 고객(사이트 기준)으로", 카드 답 "거래처 = 고객, 사이트 = 센터"):
    //   mrs_customer.cms_partner_id = 이어진 CMS 거래처 번호, mrs_site.cms_site = 이어진 CMS 설치 사이트 이름 (CMS 동기화가 그 센터에 장비를 처음 넣음)
    $add['mrs_customer'] += ['cms_partner_id' => 'INT']; $add['mrs_site'] = ($add['mrs_site'] ?? []) + ['cms_site' => 'VARCHAR(100)'];
    // v48 → v49 (MRS 2.1.3, 2026-12-19 "태평양… 2.1.2 업데이트하고 실행… 2.1.1하고 전혀 차이가 없다"): CMS 거래처 표에 없는 설치 사이트(PMS 에 없는 고객)는 사이트 이름 자체를 고객으로.
    //   mrs_customer.cms_site_key = 이어진 CMS 사이트 ('s:' + 공백 없앤 소문자 이름)
    $add['mrs_customer'] += ['cms_site_key' => 'VARCHAR(200)'];
    $v46 = (int)get_setting('schema_v', '0') < 46;
    $v47 = (int)get_setting('schema_v', '0') < 47;
    $v38 = (int)get_setting('schema_v', '0') < 38;
    $v30 = (int)get_setting('schema_v', '0') < 30;
    // v25 → v26: 현장 점검표 빈 양식 구성 저장 (mrs_sheet_preset 테이블)
    $v25 = (int)get_setting('schema_v', '0') < 25;
    $v20 = (int)get_setting('schema_v', '0') < 20 && has_table('mrs_log_file') && !in_array('collected_src', table_columns('mrs_log_file'), true);
    $addCols = function () use ($add, $pdo) {
        foreach ($add as $tb => $cols) {
            if (!has_table($tb)) continue;
            $have = table_columns($tb);
            foreach ($cols as $c => $ty) if (!in_array($c, $have, true)) $pdo->exec("ALTER TABLE $tb ADD COLUMN $c $ty");
        }
    };
    $addCols();
    if (has_table('mrs_equipment')) q("UPDATE mrs_equipment SET equip_class='maint' WHERE equip_class IS NULL OR equip_class NOT IN ('maint','self','percall','adhoc','warranty')");
    // v47 (MRS 2.1.1, 2026-12-19 "기존쓰레기가 남는 것이없도로 없애주기 바란다"): 예전 PMS 장비 표 연동 정리
    //   PMS [MRS 연동] 줄과 이어 두던 장비(pms_echo=1)는 연결만 뗌(MRS 가 원본인 장비) → pms_echo·mrs_site.pms_name 열 지움,
    //   예전 PMS 장비 번호로 적힌 '다시 가져오지 않음' 기록은 CMS 번호와 맞지 않아 지움, 예전 PMS 장비 표 설정은 CMS 원본으로 바꾸고 자동 동기화는 끔(CMS 표가 없으면 동기화 자체를 끔).
    //   예전 PMS 번호로 이어진 장비 자체는 여기서 지우지 않음 → [장비 동기화] 미리 보기에서 보여 주고 [동기화 실행] 때 정리 (pms_sync.php)
    if ($v47 && has_table('mrs_equipment')) {
        if (in_array('pms_echo', table_columns('mrs_equipment'), true)) {
            q("UPDATE mrs_equipment SET pms_eq_id=NULL, pms_base=NULL, pms_synced_at=NULL WHERE pms_echo=1");
            try { $pdo->exec("ALTER TABLE mrs_equipment DROP COLUMN pms_echo"); } catch (PDOException $e) { /* 못 지우면 쓰지 않는 열로 남김 */ }
        }
        if (has_table('mrs_site') && in_array('pms_name', table_columns('mrs_site'), true)) try { $pdo->exec("ALTER TABLE mrs_site DROP COLUMN pms_name"); } catch (PDOException $e) { /* 못 지우면 쓰지 않는 열로 남김 */ }
        if (has_table('mrs_pms_eq_skip')) foreach (all("SELECT id, pms_eq_id FROM mrs_pms_eq_skip") as $k) if (!preg_match('/^[wm]\d+$/', (string)$k['pms_eq_id'])) q("DELETE FROM mrs_pms_eq_skip WHERE id=?", [$k['id']]);
        $m = jd((string)get_setting('pms_eq_map', ''), []);
        if (is_array($m) && !empty($m['table']) && $m['table'] !== '@cms') {
            $cms = has_table('cms_mnt_equip') && has_table('cms_mnt_contracts');
            set_setting('pms_eq_map', je(['table' => $cms ? '@cms' : '', 'auto' => 0, 'v' => 3, 'from_pms' => (string)$m['table']])); // 자동 동기화는 끔: 관리자가 [미리 보기 · 동기화]로 먼저 확인한 뒤 켬
        }
    }
    // v46: 예전에 PMS 동기화로 이어진 장비는 유지보수 대상(구분 고정) 그대로
    if ($v46 && has_table('mrs_equipment')) q("UPDATE mrs_equipment SET pms_maint=1 WHERE pms_eq_id IS NOT NULL AND pms_eq_id<>'' AND (pms_gone_at IS NULL OR pms_gone_at='')");
    // v13 의 장비별 초기화 시점(cycle_from) → 그 전에 올린 로그·성능 파일을 '지난 점검'(used_report_id=0)으로 옮기고 열은 지움 (v14 로 올릴 때 한 번만)
    if ((int)get_setting('schema_v', '0') < 14 && has_table('mrs_equipment') && in_array('cycle_from', table_columns('mrs_equipment'), true)) {
        foreach (['mrs_log_file', 'mrs_perf_archive'] as $t) {
            $st = $pdo->prepare("UPDATE $t SET used_report_id=0" . ($t === 'mrs_log_file' ? ', used_at=?' : '') . " WHERE used_report_id IS NULL AND EXISTS (SELECT 1 FROM mrs_equipment e WHERE e.id=$t.equipment_id AND e.cycle_from IS NOT NULL AND $t.created_at<e.cycle_from)");
            $st->execute($t === 'mrs_log_file' ? [now()] : []);
        }
        foreach (['cycle_from', 'cycle_prev'] as $c) try { $pdo->exec("ALTER TABLE mrs_equipment DROP COLUMN $c"); } catch (PDOException $e) { /* 못 지우면 쓰지 않는 열로 남김 */ }
    }
    foreach (schema_sql($driver) as $sql) {
        try { $pdo->exec($sql); } catch (PDOException $e) {
            // 이미 있는 인덱스는 건너뜀 (MariaDB 는 CREATE INDEX IF NOT EXISTS 를 10.1.4+ 에서만 지원)
            if (stripos($sql, 'CREATE TABLE') === 0) throw $e;
        }
    }
    // v37 → v38: 이미 있던 기록·지원 건의 장비 한 대를 장비 표에 한 번 옮겨 담음 (기존 칸은 그대로 둠, 줄은 하나도 지우지 않음)
    if ($v38 && has_table('mrs_worklog_equipment') && has_table('mrs_worklog')) {
        q("INSERT INTO mrs_worklog_equipment (worklog_id, equipment_id) SELECT w.id, w.equipment_id FROM mrs_worklog w WHERE w.equipment_id IS NOT NULL AND w.is_auto=0 AND NOT EXISTS (SELECT 1 FROM mrs_worklog_equipment x WHERE x.worklog_id=w.id)");
        q("INSERT INTO mrs_incident_equipment (incident_id, equipment_id) SELECT i.id, i.equipment_id FROM mrs_incident i WHERE i.equipment_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM mrs_incident_equipment x WHERE x.incident_id=i.id)");
    }
    $addCols(); // 새로 설치할 때: 방금 만든 표에 CREATE 문에 없는 열(site_id·installed_at 등)을 채움 (v30 새 설치가 'no such column: site_id' 로 멈추던 문제)
    if (function_exists('os_risk_seed_sync') && !val("SELECT COUNT(*) FROM mrs_os_risk")) os_risk_seed_sync(); // 처음 한 번 기본 목록
    // v19 → v20: 이미 올린 로그는 보관 파일 내용에서 수집 일시를 다시 읽음 (30MB 이하, 처음 접속 때 최대 25초). 못 읽은 것은 업로드 때 입력한 값(input)으로 둠
    if ($v20 && function_exists('log_time_detect') && function_exists('extract_text')) {
        $t0 = microtime(true);
        foreach (all("SELECT id, original_name, stored_path, size_bytes FROM mrs_log_file WHERE kind IS NULL AND stored_path<>'' ORDER BY id DESC") as $l) {
            if (microtime(true) - $t0 > 25) break;
            $f = data_dir() . '/' . $l['stored_path']; if ((int)$l['size_bytes'] > 30 * 1048576 || !is_file($f)) continue;
            $lt = log_time_detect(extract_text($l['original_name'], (string)file_get_contents($f)));
            if ($lt) q("UPDATE mrs_log_file SET collected_at=?, collected_src=? WHERE id=?", [$lt['at'], $lt['src'], $l['id']]);
        }
    }
    if ($v20) { q("UPDATE mrs_log_file SET collected_src='input' WHERE collected_src IS NULL"); if (has_table('mrs_report')) q("UPDATE mrs_report SET inspection_src='input' WHERE inspection_src IS NULL"); }
    // v18 → v19: 보고서에 실제로 쓴 로그 (mrs_report_log_used). 이미 만든 보고서는 분석 결과(analysis 의 장비별 log_ids)로 한 번 채움
    if ((int)get_setting('schema_v', '0') < 19 && has_table('mrs_report') && !val("SELECT COUNT(*) FROM mrs_report_log_used")) {
        foreach (all("SELECT id FROM mrs_report") as $rr) report_used_logs_sync((int)$rr['id'], jd((string)val("SELECT analysis FROM mrs_report WHERE id=?", [$rr['id']]), []));
    }
    // v17 → v18: NetApp 부품 기준 자료 표 (mrs_part_disk·disk_model·adapter·shelf) + 기준 자료 넣기
    // v24 → v25: 이미 최종 확정한 점검 보고서를 점검 이력에 한 번 채움
    if ($v25 && function_exists('history_backfill') && has_table('mrs_report')) { try { history_backfill(); } catch (Throwable $e) { error_log('MRS 점검 이력 채우기: ' . $e->getMessage()); } }
    // v29 → v30: 고객별로 쌓여 있던 점검 이력을 그 고객의 '기본' 대장으로 옮기고, 그 고객의 점검 건도 같은 대장을 가리키게 함 (줄은 하나도 지우지 않음)
    if ($v30 && has_table('mrs_inspect_history') && has_table('mrs_site')) {
        foreach (all("SELECT DISTINCT customer_id FROM mrs_inspect_history WHERE site_id IS NULL") as $x) {
            $cid = (int)$x['customer_id']; $sid = (int)val("SELECT id FROM mrs_site WHERE customer_id=? ORDER BY id LIMIT 1", [$cid]);
            if (!$sid) $sid = (int)ins('mrs_site', ['customer_id' => $cid, 'name' => '기본', 'note' => '', 'created_at' => now(), 'updated_at' => now()]);
            q("UPDATE mrs_inspect_history SET site_id=? WHERE customer_id=? AND site_id IS NULL", [$sid, $cid]);
            if (has_table('mrs_report')) q("UPDATE mrs_report SET site_id=? WHERE customer_id=? AND site_id IS NULL", [$sid, $cid]);
        }
    }
    if (function_exists('parts_ready')) parts_ready();
    set_setting('schema_v', SCHEMA_V);
}
function ensure_schema() {
    if (get_setting('schema_v', '') !== SCHEMA_V) install_schema(db(), driver());
}

/* ---------- 설정 (mrs_setting) ---------- */
function get_setting($k, $def = null) {
    try { $r = one("SELECT v, is_secret FROM mrs_setting WHERE k=?", [$k]); } catch (Throwable $e) { return $def; }
    if (!$r || $r['v'] === null || $r['v'] === '') return $def;
    return (int)$r['is_secret'] ? decrypt_secret($r['v']) : $r['v'];
}
function set_setting($k, $v, $secret = false, $uid = null) {
    $v = (string)$v;
    $stored = $secret && $v !== '' ? encrypt_secret($v) : $v;
    if (one("SELECT k FROM mrs_setting WHERE k=?", [$k])) q("UPDATE mrs_setting SET v=?, is_secret=?, updated_at=?, updated_by=? WHERE k=?", [$stored, $secret ? 1 : 0, now(), $uid, $k]);
    else ins('mrs_setting', ['k' => $k, 'v' => $stored, 'is_secret' => $secret ? 1 : 0, 'updated_at' => now(), 'updated_by' => $uid]);
}
function del_setting($k) { q("DELETE FROM mrs_setting WHERE k=?", [$k]); }

function secret_key() { $c = cfg(); return 'mrs:' . ($c['secret'] ?? 'change-me'); }
function encrypt_secret($plain) {
    $key = hash('sha256', secret_key(), true); $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return 'v1:' . base64_encode($iv . $tag . $ct);
}
function decrypt_secret($v) {
    if (strncmp($v, 'v1:', 3) !== 0) return '';
    $b = base64_decode(substr($v, 3)); if (strlen($b) < 29) return '';
    $key = hash('sha256', secret_key(), true);
    $p = openssl_decrypt(substr($b, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16));
    return $p === false ? '' : $p;
}

// 화면에서 바꾸는 운영 설정: key => [라벨, 종류, 비밀여부, 기본값]
const SETTING_FIELDS = [
    'company_name' => ['회사명', 'text', false, 'DATANEX'],
    'company_address' => ['회사 주소', 'text', false, '서울시 구로구 디지털로34길 55 코오롱싸이언스밸리2차 1205호'],
    'mail_method' => ['발송 방식', 'select', false, 'smtp'],
    'm365_tenant' => ['디렉터리(테넌트) ID', 'text', false, ''],
    'm365_client_id' => ['애플리케이션(클라이언트) ID', 'text', false, ''],
    'm365_client_secret' => ['클라이언트 암호 (값)', 'password', true, ''],
    'smtp_host' => ['SMTP 서버', 'text', false, ''],
    'smtp_port' => ['SMTP 포트', 'number', false, '587'],
    'smtp_security' => ['보안 연결', 'select', false, 'starttls'],
    'smtp_user' => ['SMTP 계정', 'text', false, ''],
    'smtp_password' => ['SMTP 비밀번호', 'password', true, ''],
    'mail_from' => ['보내는 사람 주소', 'text', false, ''],
    'mail_from_name' => ['보내는 사람 이름', 'text', false, 'DATANEX'],
    'anthropic_key' => ['Anthropic API 키', 'password', true, ''],
    'ai_model' => ['Claude 모델', 'text', false, 'claude-opus-5-5'],
    'ai_speed' => ['AI 응답 속도', 'select', false, 'fast'],
    'ai_time_limit' => ['AI 진단 조언 제한 시간(초)', 'number', false, '20'],
    'ai_form_model' => ['양식 분석 AI 모델 (비우면 claude-fable-5-2)', 'text', false, ''],
    'legacy_table' => ['기존 고객 테이블', 'text', false, 'pms_customers'],
    'site_url' => ['MRS 접속 주소 (서명 링크·휴대폰 QR 용)', 'text', false, ''],
    'sign_days' => ['서명 링크 유효 기간(일)', 'number', false, '7'],
    'wl_stale_days' => ['멈춘 벤더 케이스 기준(일)', 'number', false, '7'],
    'wl_stale_mail' => ['멈춘 벤더 케이스 알림 메일', 'select', false, 'on'],
];
const SETTING_OPTIONS = [
    'wl_stale_mail' => ['on' => '보냄 (담당자에게 하루 한 번, 같은 케이스는 7일마다)', 'off' => '보내지 않음'],
    'ai_speed' => ['fast' => '빠른 모드 (같은 모델·출력 최대 2.5배 빠름·토큰 단가 2배)', 'standard' => '표준 속도'],
    'mail_method' => ['smtp' => '일반 SMTP (아이디·비밀번호)', 'php' => '호스팅 서버 메일 (카페24 등 · 설정 불필요)', 'm365' => 'Microsoft 365 (OAuth · Graph API)'],
    'smtp_security' => ['starttls' => 'STARTTLS (보통 587)', 'ssl' => 'SSL/TLS (보통 465)', 'none' => '사용 안 함 (보통 25)'],
];
function conf($k) { $f = SETTING_FIELDS[$k]; return get_setting($k, $f[3]); }

/* ---------- 권한 ---------- */
const PERMISSIONS = [
    'customer.view' => '고객 조회', 'customer.edit' => '고객·담당자 등록/수정/삭제', 'equipment.edit' => '장비 등록/수정/삭제',
    'log.upload' => '로그 업로드', 'log.delete' => '로그 삭제', 'report.view' => '보고서 조회', 'report.create' => '보고서 생성',
    'report.edit' => '보고서 수정', 'report.delete' => '보고서 삭제', 'report.send' => '보고서 메일 발송',
    'worklog.write' => '작업 일지 쓰기·수정·삭제',
    'template.manage' => '고객 양식 관리', 'user.manage' => '사용자·권한 관리', 'settings.manage' => '시스템 설정(SMTP·회사정보·AI 키)',
];
const ROLE_LABELS = ['admin' => '관리자', 'manager' => '팀장', 'engineer' => '엔지니어', 'viewer' => '조회자'];
function role_defaults() {
    $all = array_keys(PERMISSIONS);
    return [
        'admin' => $all,
        'manager' => array_values(array_diff($all, ['user.manage', 'settings.manage'])),
        'engineer' => ['customer.view', 'customer.edit', 'equipment.edit', 'log.upload', 'report.view', 'report.create', 'report.edit', 'report.send', 'worklog.write'],
        'viewer' => ['customer.view', 'report.view'],
    ];
}
function effective_perms($u) {
    $rd = role_defaults(); $p = array_flip($rd[$u['role']] ?? []);
    foreach (jd($u['permissions'] ?? '', []) as $k => $on) {
        if (!isset(PERMISSIONS[$k])) continue;
        if ($on) $p[$k] = 1; else unset($p[$k]);
    }
    return array_keys($p);
}
function pw_check($pw) {
    if (strlen($pw) < 8) return '비밀번호는 8자 이상이어야 합니다.';
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/[0-9]/', $pw)) return '비밀번호는 영문과 숫자를 함께 써야 합니다.';
    return '';
}

/* ---------- 파일 ---------- */
function safe_name($n) {
    $n = preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', '_', (string)$n);
    $n = trim($n, " .");
    return $n === '' ? 'file' : mb_substr($n, 0, 150);
}
function rrmdir($d) {
    if (!is_dir($d)) return;
    foreach (scandir($d) as $f) { if ($f === '.' || $f === '..') continue; $p = "$d/$f"; is_dir($p) ? rrmdir($p) : @unlink($p); }
    @rmdir($d);
}
function protect_dir($d) {
    if (!is_dir($d)) @mkdir($d, 0755, true);
    if (!is_file("$d/.htaccess")) @file_put_contents("$d/.htaccess", "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    if (!is_file("$d/index.html")) @file_put_contents("$d/index.html", '');
}

/* 보고서 분석에 실제로 쓴 로그를 mrs_report_log_used 에 맞춰 둠 ($analysis = 장비별 분석 결과, 각 항목의 log_ids) */
function report_used_logs_sync($rid, $analysis) {
    $ids = [];
    foreach ((array)$analysis as $x) foreach ((array)($x['log_ids'] ?? []) as $l) if ((int)$l > 0) $ids[(int)$l] = true;
    q("DELETE FROM mrs_report_log_used WHERE report_id=?", [$rid]);
    foreach (array_keys($ids) as $l) ins('mrs_report_log_used', ['report_id' => (int)$rid, 'log_id' => $l]);
}
/* 로그별로 실제로 쓴 보고서 목록 [log_id => [{id, no, date}...]] */
function log_used_in($ids) {
    $ids = array_values(array_filter(array_map('intval', (array)$ids))); if (!$ids) return [];
    $m = [];
    foreach (all("SELECT u.log_id, r.id, r.report_no, r.inspection_date FROM mrs_report_log_used u JOIN mrs_report r ON r.id=u.report_id WHERE u.log_id IN (" . implode(',', $ids) . ") ORDER BY r.inspection_date, r.id") as $r)
        $m[(int)$r['log_id']][] = ['id' => (int)$r['id'], 'no' => $r['report_no'], 'date' => substr((string)$r['inspection_date'], 0, 10)];
    return $m;
}
