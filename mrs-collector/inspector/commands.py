"""명령어 목록 파일 읽기.

파일 형식 (한 줄에 명령어 하나)
  #  으로 시작하는 줄 : 설명(주석) - 실행하지 않음
  빈 줄              : 무시
  !wait 30           : 30초 기다림 (예: statit -b 후 부하 구간 수집)
  그 밖의 줄          : 스토리지에 보낼 명령어

점검 종류 (MRS 와 같음, 2026-12-15)
  regular = 평시 버튼 = MRS 정기점검, special = 상세 버튼 = MRS 특별점검 (평시 + 상세)
  · MRS 에 연결되면 MRS 의 명령어(cdot_checks·mode7_checks)를 mrs_<모드>_<종류>.txt 로 받아 두고 그것을 씀
    (MRS 파서가 읽는 명령어와 같아야 보고서 값이 빠지지 않음).
  · 한 번도 못 받았으면 이 PC 의 기본 목록: 정기 = <모드>_normal.txt, 특별 = normal + detail.
"""
import os

from .paths import commands_dir

MODES = {"cdot": "cDOT", "7mode": "7-Mode"}
LEVELS = {"regular": "평시", "special": "상세"}          # 평시 = MRS 정기점검, 상세 = MRS 특별점검(평시+상세)
LEVEL_MRS = {"regular": "정기점검", "special": "특별점검"}
MRS_KEYS = {("regular", "cdot"): "regular", ("special", "cdot"): "special",
            ("regular", "7mode"): "regular_7mode", ("special", "7mode"): "special_7mode"}


def mrs_path(mode, level):
    return os.path.join(commands_dir(), f"mrs_{mode}_{level}.txt")


def local_paths(mode, level):
    base = [os.path.join(commands_dir(), f"{mode}_normal.txt")]
    if level == "special":
        base.append(os.path.join(commands_dir(), f"{mode}_detail.txt"))
    return base


def file_path(mode, level):
    """편집 메뉴에서 열 파일: MRS 에서 받은 것이 있으면 그것, 없으면 이 PC 기본 목록."""
    p = mrs_path(mode, level)
    return p if os.path.exists(p) else local_paths(mode, level)[0]


def source(mode, level):
    return "MRS" if os.path.exists(mrs_path(mode, level)) else "이 PC 기본 목록"


def save_mrs_scripts(cmd_scripts, at=""):
    """MRS collect/catalog 의 cmd_scripts 를 파일로 저장. 바뀐 개수를 돌려줌."""
    n = 0
    for (level, mode), key in MRS_KEYS.items():
        text = (cmd_scripts or {}).get(key)
        if not text or not text.strip():
            continue
        body = (f"# MRS 에서 받은 {MODES[mode]} {LEVEL_MRS[level]} 명령어 ({at})\n"
                "# MRS 에 다시 연결하면 MRS 목록으로 덮어씁니다. 고칠 것은 MRS 쪽 명령어를 고쳐 주세요.\n"
                + text.strip() + "\n")
        p = mrs_path(mode, level)
        try:
            with open(p, encoding="utf-8-sig") as f:
                if f.read().split("\n", 2)[-1] == body.split("\n", 2)[-1]:
                    continue
        except OSError:
            pass
        with open(p + ".tmp", "w", encoding="utf-8") as f:
            f.write(body)
        os.replace(p + ".tmp", p)
        n += 1
    return n


def _parse(path, items):
    with open(path, encoding="utf-8-sig") as f:
        for raw in f:
            line = raw.strip()
            if not line or line.startswith("#"):
                continue
            if line.lower().startswith("!wait"):
                parts = line.split()
                try:
                    items.append(("wait", float(parts[1])))
                except (IndexError, ValueError):
                    pass
                continue
            if ("cmd", line) not in items:          # 평시+상세를 이을 때 같은 명령어는 한 번만
                items.append(("cmd", line))


def load(mode, level):
    """[(kind, value)] 목록. kind 는 'cmd' 또는 'wait'."""
    items = []
    p = mrs_path(mode, level)
    for path in ([p] if os.path.exists(p) else local_paths(mode, level)):
        _parse(path, items)
    return items
