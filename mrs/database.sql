-- v42 에서 올릴 때 자동으로 추가: mrs_form.variant_of · ai_note (MRS 디자인 변형본: 원본 모양 양식과 함께 MRS 표준 디자인으로 다시 그린 양식, 변형에 대한 AI 의견). 기존 자료는 그대로입니다
-- v41 에서 올릴 때 자동으로 추가: mrs_form.fill_mode · fill_map (원본 그대로 채우기: 올린 양식 파일에 값만 넣는 방식과 채울 칸 표). 기존 자료는 그대로이고, 원본 파일(PPT·엑셀·워드)이 남아 있는 양식은 원본 그대로 채우기로 나옵니다
-- v40 에서 올릴 때 자동으로 추가: mrs_report.doc_mode ('done' = 완료 보고서: 장애처리 보고서·작업 완료 보고서. 빈 값은 지금까지와 같음). 기존 자료는 바뀌지 않음
-- v39 에서 올릴 때 자동으로 추가: mrs_worklog_file(equipment_id, log_id) (작업 일지 붙임이 들어간 장비와 보관함 파일), mrs_log_file(src, worklog_id, incident_id) (작업 일지에서 넣은 파일인지, 어느 기록·지원 건인지). 기존 자료는 바뀌지 않음
-- v38 에서 올릴 때 자동으로 추가: mrs_worklog_equipment · mrs_incident_equipment (기록·지원 건의 장비 여러 대. 이미 있던 장비 한 대는 한 번 옮겨 담고 기존 칸은 그대로 둠), mrs_vendor_case.equipment_id. 기존 자료는 바뀌지 않음
-- v37 에서 올릴 때 자동으로 추가: mrs_report.incident_id (이 점검 건·문서가 붙은 지원 건 번호). 작업 일지 분류에 regular 정기점검 / special 특별점검 추가. 기존 자료는 바뀌지 않음
-- v36 에서 올릴 때 자동으로 추가: mrs_incident_seen (지원 건 의견 읽음: 사람마다 건별로 마지막으로 본 의견 번호). 기존 자료는 바뀌지 않음
-- v35 에서 올릴 때 자동으로 추가: mrs_incident_note (지원 건 의견: 누가 언제 썼는지 남는 의견). 기존 자료는 바뀌지 않음
-- v34 에서 올릴 때 자동으로 추가: mrs_incident.kind (지원 건의 분류: fault 장애지원 / work 작업지원 / remote 원격지원 / part 부품교체 / mail 메일대응). 이미 있던 건은 모두 fault. 기존 자료는 바뀌지 않음
-- v33 에서 올릴 때 자동으로 추가: mrs_worklog_file (작업 일지 사진), mrs_worklog.client_key (오프라인에서 적어 둔 기록을 두 번 올리지 않게 하는 표), mrs_vendor_case.stale_mailed_at (멈춘 케이스 알림 메일을 보낸 때). 기존 자료는 바뀌지 않음
-- v32 에서 올릴 때 자동으로 추가: mrs_incident (장애 건: 진행 중 open → 완료 done), mrs_vendor_case (벤더 케이스: NetApp, 장애 건에 붙음), mrs_worklog.is_auto (케이스 열림·상태 바뀜처럼 시스템이 남긴 줄 = 1, 조회·통계에서 세지 않음). 기존 자료는 바뀌지 않음
-- v31 에서 올릴 때 자동으로 추가: mrs_worklog 테이블 (작업 일지: 장애지원·작업지원·원격지원·부품교체·메일대응·기타), mrs_equipment.installed_at (장비 설치일). 기존 자료는 바뀌지 않음
-- v30 에서 올릴 때 자동으로 추가: mrs_site 테이블 (사이트 = 점검 이력 대장), mrs_equipment.site_id · mrs_inspect_history.site_id · mrs_report.site_id. 이미 있던 고객별 점검 이력은 그 고객의 '기본' 대장으로 옮김
-- v29 에서 올릴 때 자동으로 추가: mrs_report.field_out_at · field_out_mode · field_out_n (현장용 출력 기록) · std_form_id · std_form_name (고른 고객 표준 양식), mrs_report_file.ai_read (스캔 자동 판독 제안과 반영 기록)
-- v28 에서 올릴 때 자동으로 추가: mrs_customer_scan 테이블 (보고서 없이 고객에 붙여 둔 스캔), mrs_report_file.uploaded_by (올린 사람) · pages (쪽수) · note (메모)
-- v27 에서 올릴 때 자동으로 추가: mrs_vendor 테이블 (제출 회사), mrs_customer.vendor_id (고객 기본 제출 회사), mrs_report.vendor_id (이 보고서의 제출 회사: 비면 고객 기본, 0 = 자사)
-- v26 에서 올릴 때 자동으로 추가: mrs_sheet_preset 테이블 (현장 점검표 빈 양식 구성 저장: 고른 항목·순서, 표별 칸 이름·빈 줄 수, 추가 표. customer_id 가 비면 공용)
-- v25 에서 올릴 때 자동으로 추가: mrs_report.include_sel, mrs_customer.include_sel (보고서 포함 항목 선택), mrs_inspect_history 테이블 (점검 이력: 최종 확정 때 자동 한 줄 + 직접 입력)
-- v24 에서 올릴 때 자동으로 추가: mrs_form.ai_analysis (양식 깊은 AI 분석 결과)
-- v13·v14 에서 올릴 때 자동으로 추가: mrs_log_file(used_report_id, used_at), mrs_perf_archive.used_report_id (보고서에 쓴 로그·성능 파일). v13 의 mrs_equipment(cycle_from, cycle_prev)는 옮긴 뒤 지움
-- v12 에서 올릴 때 자동으로 추가: mrs_report.form_extra
-- v11 에서 올릴 때 자동으로 추가: mrs_user.sign_file (엔지니어 서명 이미지)
-- v10 에서 올릴 때 자동으로 추가: mrs_report.ai_chat (AI 진단 의견 대화 기록)
-- v9 에서 올릴 때 자동으로 추가: mrs_form, mrs_customer_form 테이블 (고객 점검양식), mrs_report.form_id
-- MRS 테이블 참고용 DDL (MariaDB, 스키마 v9). install.php 와 첫 접속 시 자동으로 만들고/추가하므로 직접 실행할 필요는 없습니다.
-- v8 에서 올릴 때 자동으로 추가: mrs_os_risk 테이블 (OS 버전 위험 목록, 기본 목록은 첫 접속 때 채움)
-- 기존 pms_ 테이블은 건드리지 않고 mrs_ 테이블만 추가합니다.
-- v1 에서 올릴 때 자동으로 추가되는 열: mrs_equipment(disposed_at, dispose_note), mrs_log_file(status, n_crit, n_warn)
-- v2 에서 올릴 때 자동으로 추가: mrs_user(leader_id), mrs_equipment(exclude_vols), mrs_report(include_perf), mrs_perf_archive 테이블
-- v3 에서 올릴 때 자동으로 추가: mrs_equipment(mgmt_host, access_info)
-- v20 에서 올릴 때 자동으로 추가: mrs_equipment(equip_class: maint 유지보수 대상장비 / percall 퍼콜 대상장비 / adhoc 임의 장비, 기존 장비는 maint)
-- v21 에서 올릴 때 자동으로 추가: mrs_equipment(maint_off_at, maint_off_reason: 유지보수 중단 시각·사유, 중단 장비는 새 보고서 불가)
-- v4 에서 올릴 때 자동으로 추가: mrs_user(dept_id, pw_due_at), mrs_dept · mrs_ignore_rule 테이블
-- v5 에서 올릴 때 자동으로 추가: mrs_report(revision, revision_note, approved_by, approved_at, approval_reminded_at), mrs_customer(ai_off, inspect_cycle, contract_ended_at, contract_end_note, raw_purged_at), mrs_report_revision 테이블

CREATE TABLE IF NOT EXISTS mrs_user (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64) NOT NULL UNIQUE, full_name VARCHAR(100), email VARCHAR(200), phone VARCHAR(50),
        title VARCHAR(50), password_hash VARCHAR(255) NOT NULL, role VARCHAR(20) NOT NULL DEFAULT 'engineer', permissions TEXT, is_active INT NOT NULL DEFAULT 1,
        leader_id INT, dept_id INT, pw_due_at VARCHAR(19), sign_file VARCHAR(120), must_change_pw INT NOT NULL DEFAULT 0, fail_count INT NOT NULL DEFAULT 0, locked_until VARCHAR(19), last_login_at VARCHAR(19), created_at VARCHAR(19), updated_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_customer (id INT AUTO_INCREMENT PRIMARY KEY, legacy_customer_id VARCHAR(64), name VARCHAR(200) NOT NULL, address VARCHAR(500), site VARCHAR(200),
        memo TEXT, created_at VARCHAR(19), updated_at VARCHAR(19), ai_off INT NOT NULL DEFAULT 0, inspect_cycle INT NOT NULL DEFAULT 0, contract_ended_at VARCHAR(19), contract_end_note VARCHAR(500), raw_purged_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_customer_contact (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, name VARCHAR(100) NOT NULL, department VARCHAR(100), position VARCHAR(100),
        email VARCHAR(200), phone VARCHAR(50), receive_reports INT NOT NULL DEFAULT 1, is_primary INT NOT NULL DEFAULT 0, created_at VARCHAR(19), updated_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_equipment (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, name VARCHAR(100) NOT NULL, vendor VARCHAR(50), model VARCHAR(100), serial VARCHAR(200),
        os_version VARCHAR(100), ha_type VARCHAR(50), disk_info VARCHAR(200), location VARCHAR(200), contract_type VARCHAR(100), memo TEXT, is_active INT NOT NULL DEFAULT 1,
        disposed_at VARCHAR(19), dispose_note VARCHAR(500), exclude_vols VARCHAR(500), mgmt_host VARCHAR(200), access_info TEXT, equip_class VARCHAR(10) NOT NULL DEFAULT 'maint', maint_off_at VARCHAR(19), maint_off_reason VARCHAR(500), created_at VARCHAR(19), updated_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_log_file (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, equipment_id INT, collected_at VARCHAR(19), original_name VARCHAR(300),
        stored_path VARCHAR(600), size_bytes INT NOT NULL DEFAULT 0, sha256 VARCHAR(64), parsed MEDIUMTEXT, note VARCHAR(500), uploaded_by INT,
        status VARCHAR(20), n_crit INT, n_warn INT, used_report_id INT, used_at VARCHAR(19), kind VARCHAR(10), collected_src VARCHAR(10), created_at VARCHAR(19), updated_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_perf_archive (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, equipment_id INT NOT NULL, original_name VARCHAR(300), stored_path VARCHAR(600),
        size_bytes BIGINT NOT NULL DEFAULT 0, received_bytes BIGINT NOT NULL DEFAULT 0, upload_token VARCHAR(64), status VARCHAR(20) NOT NULL DEFAULT 'uploading',
        summary MEDIUMTEXT, analysis MEDIUMTEXT, ai_model VARCHAR(60), period_from VARCHAR(19), period_to VARCHAR(19), expires_at VARCHAR(19), keep_forever INT NOT NULL DEFAULT 0,
        file_deleted_at VARCHAR(19), uploaded_by INT, used_report_id INT, created_at VARCHAR(19), updated_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_customer_assign (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, user_id INT NOT NULL, kind VARCHAR(10) NOT NULL DEFAULT 'sub', created_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_report_template (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(200) NOT NULL, report_type VARCHAR(30), customer_id INT, file_format VARCHAR(10),
        stored_path VARCHAR(600), original_name VARCHAR(300), description TEXT, placeholders TEXT, is_active INT NOT NULL DEFAULT 1, created_at VARCHAR(19), updated_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_report (id INT AUTO_INCREMENT PRIMARY KEY, report_no VARCHAR(40) NOT NULL UNIQUE, customer_id INT NOT NULL, report_type VARCHAR(30), work_subtype VARCHAR(30),
        template_id INT, title VARCHAR(300), variant VARCHAR(10), status VARCHAR(20) NOT NULL DEFAULT 'draft', inspection_date VARCHAR(20), inspection_src VARCHAR(10), service_codes TEXT,
        analysis MEDIUMTEXT, plan MEDIUMTEXT, ai_advice TEXT, ai_model VARCHAR(60), ai_generated_at VARCHAR(19), diagnosis TEXT, diagnosis_reviewed INT NOT NULL DEFAULT 0,
        visual_inspection TEXT, final_comment TEXT, overall_status VARCHAR(20), engineer_id INT, include_perf INT NOT NULL DEFAULT 1, revision INT NOT NULL DEFAULT 0, revision_note TEXT, approved_by INT, approved_at VARCHAR(19), approval_reminded_at VARCHAR(19), form_id INT, ai_chat TEXT, form_extra TEXT, created_by INT, completed_at VARCHAR(19), sent_at VARCHAR(19),
        created_at VARCHAR(19), updated_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_report_equipment (id INT AUTO_INCREMENT PRIMARY KEY, report_id INT NOT NULL, equipment_id INT NOT NULL, seq INT NOT NULL DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_report_log (id INT AUTO_INCREMENT PRIMARY KEY, report_id INT NOT NULL, log_id INT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS mrs_report_log_used (id INT AUTO_INCREMENT PRIMARY KEY, report_id INT NOT NULL, log_id INT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_report_file (id INT AUTO_INCREMENT PRIMARY KEY, report_id INT NOT NULL, file_format VARCHAR(10), kind VARCHAR(20), filename VARCHAR(300),
        stored_path VARCHAR(600), size_bytes INT NOT NULL DEFAULT 0, created_at VARCHAR(19), uploaded_by INT, pages INT, note VARCHAR(300)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_mail_log (id INT AUTO_INCREMENT PRIMARY KEY, report_id INT NOT NULL, recipients TEXT, cc TEXT, subject VARCHAR(300), status VARCHAR(20), error TEXT,
        sent_by INT, created_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_audit_log (id INT AUTO_INCREMENT PRIMARY KEY, at VARCHAR(19), user_id INT, user_name VARCHAR(110), action VARCHAR(50), target VARCHAR(150), detail TEXT, ip VARCHAR(45)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_dept (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, sort_no INT NOT NULL DEFAULT 0, created_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_report_revision (id INT AUTO_INCREMENT PRIMARY KEY, report_id INT NOT NULL, revision INT NOT NULL, reason TEXT, files TEXT,
        created_by INT, created_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_form (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(200) NOT NULL, customer_id INT, report_type VARCHAR(30) NOT NULL DEFAULT '', source_name VARCHAR(300), source_path VARCHAR(600),
    source_text MEDIUMTEXT, spec MEDIUMTEXT, history MEDIUMTEXT, ai_analysis MEDIUMTEXT, fill_mode VARCHAR(10), fill_map MEDIUMTEXT, variant_of INT, ai_note MEDIUMTEXT, ai_model VARCHAR(60), status VARCHAR(20) NOT NULL DEFAULT 'active', created_by INT, created_at VARCHAR(19), updated_by INT, updated_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS mrs_customer_form (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, report_type VARCHAR(30) NOT NULL DEFAULT '', form_id INT, note VARCHAR(300), selected_by INT, selected_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX ix_mrs_cform_c ON mrs_customer_form (customer_id);
CREATE TABLE IF NOT EXISTS mrs_os_risk (id INT AUTO_INCREMENT PRIMARY KEY, seed_key VARCHAR(60), component VARCHAR(10) NOT NULL DEFAULT 'os', match_pat VARCHAR(200), kind VARCHAR(10) NOT NULL, family VARCHAR(10) NOT NULL, ver_from VARCHAR(30), ver_to VARCHAR(30),
        full_end VARCHAR(10), limited_end VARCHAR(10), self_end VARCHAR(10), severity VARCHAR(10), title VARCHAR(300), detail TEXT, recommendation TEXT, source VARCHAR(500),
        verified INT NOT NULL DEFAULT 0, is_active INT NOT NULL DEFAULT 1, edited INT NOT NULL DEFAULT 0, updated_at VARCHAR(19), updated_by INT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS mrs_ignore_rule (id INT AUTO_INCREMENT PRIMARY KEY, equipment_id INT, rule_key VARCHAR(300) NOT NULL, category VARCHAR(50), title VARCHAR(300), reason VARCHAR(500),
        created_by INT, created_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mrs_inspect_history (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, inspect_date VARCHAR(10) NOT NULL DEFAULT '', kind VARCHAR(40) NOT NULL DEFAULT '', target VARCHAR(300) NOT NULL DEFAULT '',
    engineer VARCHAR(100) NOT NULL DEFAULT '', result VARCHAR(10) NOT NULL DEFAULT '', summary VARCHAR(300) NOT NULL DEFAULT '', note VARCHAR(500) NOT NULL DEFAULT '', src VARCHAR(10) NOT NULL DEFAULT 'manual',
    report_id INT, created_by INT, created_at VARCHAR(19), updated_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX ix_mrs_ihist_c ON mrs_inspect_history (customer_id, inspect_date);
CREATE INDEX ix_mrs_ihist_r ON mrs_inspect_history (report_id);
CREATE TABLE IF NOT EXISTS mrs_site (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, name VARCHAR(100) NOT NULL, note VARCHAR(300) NOT NULL DEFAULT '', created_by INT, created_at VARCHAR(19), updated_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX ix_mrs_site_c ON mrs_site (customer_id);
-- 작업 일지 (v31)
CREATE TABLE IF NOT EXISTS mrs_worklog (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, site_id INT, equipment_id INT, kind VARCHAR(10) NOT NULL DEFAULT 'etc', body TEXT, work_at VARCHAR(19) NOT NULL DEFAULT '', incident_id INT, case_id INT, is_auto INT NOT NULL DEFAULT 0, created_by INT, created_name VARCHAR(100) NOT NULL DEFAULT '', created_at VARCHAR(19), updated_by INT, updated_at VARCHAR(19), client_key VARCHAR(40)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX idx_worklog_cust ON mrs_worklog (customer_id, work_at);
CREATE INDEX idx_worklog_eq ON mrs_worklog (equipment_id, work_at);
CREATE INDEX idx_worklog_at ON mrs_worklog (work_at);
CREATE INDEX idx_worklog_inc ON mrs_worklog (incident_id);
-- 장애 건 · 벤더 케이스 (v32). 벤더 케이스 status = open 열림 / vendor 벤더 대기 / customer 고객 대기 / part 부품 대기 / solved 해결 / closed 종료
CREATE TABLE IF NOT EXISTS mrs_incident (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, site_id INT, equipment_id INT, title VARCHAR(200) NOT NULL DEFAULT '', kind VARCHAR(10) NOT NULL DEFAULT 'fault', status VARCHAR(10) NOT NULL DEFAULT 'open',
    opened_at VARCHAR(19) NOT NULL DEFAULT '', closed_at VARCHAR(19), owner_id INT, owner_name VARCHAR(100) NOT NULL DEFAULT '', cause VARCHAR(1000), action VARCHAR(1000), created_by INT, created_at VARCHAR(19), updated_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS mrs_vendor_case (id INT AUTO_INCREMENT PRIMARY KEY, incident_id INT NOT NULL, vendor VARCHAR(50) NOT NULL DEFAULT 'NetApp', case_no VARCHAR(50) NOT NULL DEFAULT '', priority VARCHAR(4) NOT NULL DEFAULT '', status VARCHAR(10) NOT NULL DEFAULT 'open',
    opened_at VARCHAR(10) NOT NULL DEFAULT '', closed_at VARCHAR(19), status_at VARCHAR(19), next_check VARCHAR(10), rma_no VARCHAR(100), tracking_no VARCHAR(100), cause VARCHAR(1000), action VARCHAR(1000), parts VARCHAR(1000),
    created_by INT, created_at VARCHAR(19), updated_at VARCHAR(19), stale_mailed_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- 작업 일지 사진 (v33). 파일은 data/worklog/년월/ 아래에 JPG 로 보관
CREATE TABLE IF NOT EXISTS mrs_worklog_file (id INT AUTO_INCREMENT PRIMARY KEY, worklog_id INT NOT NULL, stored_path VARCHAR(300) NOT NULL DEFAULT '', original_name VARCHAR(200) NOT NULL DEFAULT '', size_bytes INT NOT NULL DEFAULT 0,
    width INT NOT NULL DEFAULT 0, height INT NOT NULL DEFAULT 0, uploaded_by INT, uploaded_name VARCHAR(100) NOT NULL DEFAULT '', created_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX idx_wlfile_w ON mrs_worklog_file (worklog_id);
-- 지원 건 의견 (v35)
CREATE TABLE IF NOT EXISTS mrs_incident_note (id INT AUTO_INCREMENT PRIMARY KEY, incident_id INT NOT NULL, body TEXT, created_by INT, created_name VARCHAR(100) NOT NULL DEFAULT '', created_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX idx_incnote_inc ON mrs_incident_note (incident_id);
CREATE TABLE IF NOT EXISTS mrs_worklog_equipment (id INT AUTO_INCREMENT PRIMARY KEY, worklog_id INT NOT NULL, equipment_id INT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX idx_wleq_w ON mrs_worklog_equipment (worklog_id);
CREATE INDEX idx_wleq_e ON mrs_worklog_equipment (equipment_id);
CREATE TABLE IF NOT EXISTS mrs_incident_equipment (id INT AUTO_INCREMENT PRIMARY KEY, incident_id INT NOT NULL, equipment_id INT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX idx_inceq_i ON mrs_incident_equipment (incident_id);
CREATE INDEX idx_inceq_e ON mrs_incident_equipment (equipment_id);
CREATE TABLE IF NOT EXISTS mrs_incident_seen (id INT AUTO_INCREMENT PRIMARY KEY, incident_id INT NOT NULL, user_id INT NOT NULL, last_note_id INT NOT NULL DEFAULT 0, seen_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX idx_incseen_user ON mrs_incident_seen (user_id, incident_id);
CREATE INDEX idx_incident_st ON mrs_incident (status, opened_at);
CREATE INDEX idx_incident_eq ON mrs_incident (equipment_id);
CREATE INDEX idx_vcase_inc ON mrs_vendor_case (incident_id);
CREATE TABLE IF NOT EXISTS mrs_sheet_preset (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT, name VARCHAR(100) NOT NULL, spec MEDIUMTEXT, created_by INT, created_at VARCHAR(19), updated_by INT, updated_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX ix_mrs_spreset_c ON mrs_sheet_preset (customer_id);
CREATE TABLE IF NOT EXISTS mrs_vendor (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, address VARCHAR(300) NOT NULL DEFAULT '', tel VARCHAR(50) NOT NULL DEFAULT '', email VARCHAR(200) NOT NULL DEFAULT '',
    logo VARCHAR(200), is_active INT NOT NULL DEFAULT 1, created_by INT, created_at VARCHAR(19), updated_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS mrs_customer_scan (id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, filename VARCHAR(300), stored_path VARCHAR(600), file_format VARCHAR(10), size_bytes INT NOT NULL DEFAULT 0,
    pages INT NOT NULL DEFAULT 0, note VARCHAR(300) NOT NULL DEFAULT '', from_report VARCHAR(60) NOT NULL DEFAULT '', uploaded_by INT, created_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX ix_mrs_cscan_c ON mrs_customer_scan (customer_id);
-- v43 (2026-12-15): MRS 수집기(윈도우 프로그램) 전용 열쇠. token_hash = sha256, 원래 값은 저장 안 함
CREATE TABLE IF NOT EXISTS mrs_collector_token (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, token_hash VARCHAR(64) NOT NULL, device VARCHAR(100) NOT NULL DEFAULT '', created_at VARCHAR(19), last_used_at VARCHAR(19), last_ip VARCHAR(45), revoked_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX idx_coltok_hash ON mrs_collector_token (token_hash);
CREATE TABLE IF NOT EXISTS mrs_setting (k VARCHAR(64) NOT NULL PRIMARY KEY, v TEXT, is_secret INT NOT NULL DEFAULT 0, updated_at VARCHAR(19), updated_by INT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX ix_mrs_cust_legacy ON mrs_customer (legacy_customer_id);

CREATE INDEX ix_mrs_contact_c ON mrs_customer_contact (customer_id);

CREATE INDEX ix_mrs_eq_c ON mrs_equipment (customer_id);

CREATE INDEX ix_mrs_ign_e ON mrs_ignore_rule (equipment_id);

CREATE INDEX ix_mrs_log_c ON mrs_log_file (customer_id);

CREATE INDEX ix_mrs_log_e ON mrs_log_file (equipment_id);
CREATE INDEX ix_mrs_log_ek ON mrs_log_file (equipment_id, kind, collected_at);
CREATE INDEX ix_mrs_log_st ON mrs_log_file (status);
CREATE INDEX ix_mrs_log_cu ON mrs_log_file (customer_id, used_report_id, kind);

CREATE INDEX ix_mrs_log_at ON mrs_log_file (collected_at);

CREATE INDEX ix_mrs_rep_c ON mrs_report (customer_id);

CREATE INDEX ix_mrs_rep_st ON mrs_report (status);
CREATE INDEX ix_mrs_rep_ov ON mrs_report (overall_status);
CREATE INDEX ix_mrs_rep_eng ON mrs_report (engineer_id);
CREATE INDEX ix_mrs_rep_up ON mrs_report (updated_at);
CREATE INDEX ix_mrs_rep_ct ON mrs_report (customer_id, report_type, status, inspection_date);
CREATE INDEX ix_mrs_rep_es ON mrs_report (engineer_id, status, inspection_date, overall_status);

CREATE UNIQUE INDEX ux_mrs_rep_eq ON mrs_report_equipment (report_id, equipment_id);

CREATE UNIQUE INDEX ux_mrs_rep_log ON mrs_report_log (report_id, log_id);
CREATE UNIQUE INDEX ux_mrs_rep_lused ON mrs_report_log_used (report_id, log_id);
CREATE INDEX ix_mrs_rep_lused_l ON mrs_report_log_used (log_id);

CREATE INDEX ix_mrs_rfile_r ON mrs_report_file (report_id);

CREATE UNIQUE INDEX ux_mrs_assign ON mrs_customer_assign (customer_id, user_id);

CREATE INDEX ix_mrs_assign_u ON mrs_customer_assign (user_id);

CREATE INDEX ix_mrs_perf_e ON mrs_perf_archive (equipment_id);

CREATE INDEX ix_mrs_mail_r ON mrs_mail_log (report_id);

CREATE INDEX ix_mrs_audit_at ON mrs_audit_log (at);
CREATE INDEX ix_mrs_audit_tg ON mrs_audit_log (target);
CREATE INDEX ix_mrs_rep_eq_e ON mrs_report_equipment (equipment_id);


-- v50 (MRS 2.2.0, 2026-12-19): 화면 클릭 기록(관리자 전용 사용 기록 모니터링). 원본 · 날짜별 합계 · DB 안에 보관하는 기록 파일(엑셀, base64)
CREATE TABLE IF NOT EXISTS mrs_click_log (id INT AUTO_INCREMENT PRIMARY KEY, at VARCHAR(19) NOT NULL, day VARCHAR(10) NOT NULL, user_id INT, user_name VARCHAR(110), role VARCHAR(20), page VARCHAR(60) NOT NULL DEFAULT '', page_title VARCHAR(100) NOT NULL DEFAULT '',
  target VARCHAR(200) NOT NULL DEFAULT '', tag VARCHAR(20) NOT NULL DEFAULT '', area VARCHAR(20) NOT NULL DEFAULT '', x INT NOT NULL DEFAULT 0, y INT NOT NULL DEFAULT 0, vw INT NOT NULL DEFAULT 0, vh INT NOT NULL DEFAULT 0, flag VARCHAR(10) NOT NULL DEFAULT '', sess VARCHAR(20) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX ix_mrs_click_day ON mrs_click_log (day);
CREATE INDEX ix_mrs_click_pd ON mrs_click_log (page, day);
CREATE INDEX ix_mrs_click_ud ON mrs_click_log (user_id, day);
CREATE TABLE IF NOT EXISTS mrs_click_day (id INT AUTO_INCREMENT PRIMARY KEY, day VARCHAR(10) NOT NULL, page VARCHAR(60) NOT NULL DEFAULT '', target VARCHAR(200) NOT NULL DEFAULT '', user_id INT NOT NULL DEFAULT 0, n INT NOT NULL DEFAULT 0, n_rage INT NOT NULL DEFAULT 0, n_err INT NOT NULL DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX ix_mrs_clickd_d ON mrs_click_day (day, page);
CREATE TABLE IF NOT EXISTS mrs_click_file (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(200) NOT NULL, d_from VARCHAR(10), d_to VARCHAR(10), kind VARCHAR(10) NOT NULL DEFAULT 'manual', fmt VARCHAR(10) NOT NULL DEFAULT 'xlsx',
  n_rows INT NOT NULL DEFAULT 0, size_bytes INT NOT NULL DEFAULT 0, content LONGTEXT, note VARCHAR(300) NOT NULL DEFAULT '', created_by INT, created_name VARCHAR(110), created_at VARCHAR(19)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE INDEX ix_mrs_clickf_k ON mrs_click_file (kind, d_from);
