"""사용자 설정 저장/불러오기 (마지막 설정을 기억)."""
import json
import os

from .paths import IS_WINDOWS, config_dir

DEFAULTS = {
    "connection": "moba" if IS_WINDOWS else "serial",   # serial = 직접 연결, moba = MobaXterm 연동
    "serial_port": "",
    "baudrate": 9600,
    "moba_window": "",
    "moba_log_dir": "",
    "mrs_url": "https://www.datanex.io.kr/mrs",   # MRS 주소 (설정에서 바꿈)
    "mrs_user": "",              # MRS 에 연결한 사람 (표시용. 열쇠는 customers.json 에 암호화)
    "sync_seconds": 60,          # 인터넷 확인·자동 올리기 간격
    "idle_timeout": 120,         # 이 시간(초) 동안 출력이 없으면 응답 없음으로 보고 Ctrl+C
    "cdot_set_rows": True,       # cDOT 점검 시작 전에 'set -rows 0' 전송 (페이지 멈춤 방지)
    "prompt_cdot": r"^[A-Za-z0-9_.\-]+::\*?>$",
    "prompt_7mode": r"^[A-Za-z0-9_.\-]+\*?>$",
    "type_delay_ms": 4,          # MobaXterm 에 글자를 입력할 때 글자 사이 간격
    "moba_exe": "",              # MobaXterm 실행 파일 위치 (자동으로 찾음)
    "last_customer": "",
    "last_device": "",
    "last_controller": "",
    "geometry": "",
}


def _path():
    return os.path.join(config_dir(), "settings.json")


def load():
    data = dict(DEFAULTS)
    try:
        with open(_path(), encoding="utf-8") as f:
            saved = json.load(f)
        if isinstance(saved, dict):
            data.update({k: v for k, v in saved.items() if k in DEFAULTS})
    except (OSError, ValueError):
        pass
    return data


def save(data):
    tmp = _path() + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump({k: data.get(k, v) for k, v in DEFAULTS.items()}, f,
                  ensure_ascii=False, indent=2)
    os.replace(tmp, _path())
