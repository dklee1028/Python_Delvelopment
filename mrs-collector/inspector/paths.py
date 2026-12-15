"""운영체제(Windows / Mac)별 경로 처리."""
import os
import shutil
import sys

from . import APP_NAME, OLD_APP_NAME

IS_WINDOWS = sys.platform.startswith("win")
IS_MAC = sys.platform == "darwin"


def resource_dir():
    """프로그램과 함께 배포되는 파일(기본 명령어 목록)이 있는 폴더."""
    if getattr(sys, "frozen", False):          # exe / app 으로 빌드된 경우
        return getattr(sys, "_MEIPASS", os.path.dirname(sys.executable))
    return os.path.dirname(os.path.dirname(os.path.abspath(__file__)))


def _base_dir():
    if os.environ.get("MRS_COLLECTOR_HOME"):            # 시험용
        return os.environ["MRS_COLLECTOR_HOME"]
    if IS_WINDOWS:
        return os.environ.get("APPDATA") or os.path.expanduser("~")
    if IS_MAC:
        return os.path.expanduser("~/Library/Application Support")
    return os.environ.get("XDG_CONFIG_HOME") or os.path.expanduser("~/.config")


def config_dir():
    """사용자 설정·명령어·보관함을 두는 폴더 (Windows: %APPDATA%\\MRSCollector).
    처음 만들 때 예전 NetAppInspector 폴더가 있으면 고객·계정(customers.json)·명령어를 복사해 온다."""
    path = os.path.join(_base_dir(), APP_NAME)
    if not os.path.isdir(path):
        os.makedirs(path, exist_ok=True)
        old = os.path.join(_base_dir(), OLD_APP_NAME)
        if os.path.isdir(old):
            for name in ("customers.json",):
                if os.path.isfile(os.path.join(old, name)):
                    shutil.copyfile(os.path.join(old, name), os.path.join(path, name))
            if os.path.isdir(os.path.join(old, "commands")):
                shutil.copytree(os.path.join(old, "commands"), os.path.join(path, "commands"))
    return path


def box_dir(kind="pending"):
    """수집기 보관함: pending = MRS 에 아직 안 올린 로그, sent = 올린 로그 (지우지 않고 남김)."""
    path = os.path.join(config_dir(), "box", kind)
    os.makedirs(path, exist_ok=True)
    return path


def commands_dir():
    """명령어 목록 파일 폴더. 처음 실행할 때 기본 목록을 복사해 둔다."""
    path = os.path.join(config_dir(), "commands")
    os.makedirs(path, exist_ok=True)
    src = os.path.join(resource_dir(), "default_commands")
    if os.path.isdir(src):
        for name in os.listdir(src):
            dst = os.path.join(path, name)
            if name.endswith(".txt") and not os.path.exists(dst):
                shutil.copyfile(os.path.join(src, name), dst)
    return path


def desktop_dir():
    """바탕화면 경로 (Windows 는 OneDrive 바탕화면으로 옮겨진 경우도 찾는다)."""
    if IS_WINDOWS:
        try:
            import ctypes
            from ctypes import wintypes

            class GUID(ctypes.Structure):
                _fields_ = [("Data1", wintypes.DWORD), ("Data2", wintypes.WORD),
                            ("Data3", wintypes.WORD), ("Data4", ctypes.c_ubyte * 8)]

            # FOLDERID_Desktop {B4BFCC3A-DB2C-424C-B029-7FE99A87C641}
            fid = GUID(0xB4BFCC3A, 0xDB2C, 0x424C,
                       (ctypes.c_ubyte * 8)(0xB0, 0x29, 0x7F, 0xE9, 0x9A, 0x87, 0xC6, 0x41))
            out = ctypes.c_wchar_p()
            if ctypes.windll.shell32.SHGetKnownFolderPath(ctypes.byref(fid), 0, None,
                                                         ctypes.byref(out)) == 0:
                path = out.value
                ctypes.windll.ole32.CoTaskMemFree(out)
                if path and os.path.isdir(path):
                    return path
        except Exception:
            pass
    path = os.path.join(os.path.expanduser("~"), "Desktop")
    return path if os.path.isdir(path) else os.path.expanduser("~")


def open_in_editor(path):
    """파일/폴더를 기본 프로그램(메모장, 텍스트편집기 등)으로 연다."""
    import subprocess
    if IS_WINDOWS:
        os.startfile(path)  # noqa: S606
    elif IS_MAC:
        if os.path.isdir(path):
            subprocess.Popen(["open", path])
        else:
            subprocess.Popen(["open", "-t", path])
    else:
        subprocess.Popen(["xdg-open", path])
