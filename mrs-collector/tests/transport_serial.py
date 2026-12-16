"""시험 전용: 가상 장비(socat 가상 시리얼)에 붙는 연결. 2026-12-15 사용자 지시로 수집기 프로그램에서는 직접 시리얼 연결을 없앴고, 엔진 시험에만 씀."""
import queue
import threading

import serial
from serial.tools import list_ports


def list_serial_ports():
    """[(장치경로, 설명)] - Mac 은 /dev/cu.usbserial-xxxx, Windows 는 COM3 형태."""
    ports = []
    for p in list_ports.comports():
        dev = p.device
        if dev.startswith("/dev/tty.") :      # Mac: cu.* 를 쓰는 것이 안전 (tty.* 는 대기 걸림)
            continue
        if "Bluetooth" in dev or "debug-console" in dev:
            continue
        ports.append((dev, p.description or ""))
    return ports


class SerialTransport:
    needs_probe = False
    strip_timestamps = False

    def __init__(self, port, baudrate=9600):
        self.port = port
        self.baudrate = int(baudrate)
        self.ser = None
        self._q = queue.Queue()
        self._stop = threading.Event()
        self._thread = None
        self.listeners = []          # 수신 글자를 받을 함수 (화면 콘솔용)
        self.error = None
        self.capturing = False       # 점검/접속 중일 때만 엔진용 큐에 쌓는다

    def open(self):
        self.ser = serial.Serial(self.port, self.baudrate, bytesize=8, parity="N",
                                 stopbits=1, timeout=0.1, xonxoff=False, rtscts=False)
        self._stop.clear()
        self._thread = threading.Thread(target=self._reader, daemon=True)
        self._thread.start()

    def _reader(self):
        while not self._stop.is_set():
            try:
                data = self.ser.read(self.ser.in_waiting or 1)
            except Exception as e:      # 케이블 분리 등
                self.error = str(e)
                self._q.put(None)
                for fn in list(self.listeners):
                    try:
                        fn(f"\n[연결 끊김: {e}]\n")
                    except Exception:
                        pass
                break
            if data:
                text = data.decode("utf-8", errors="replace")
                if self.capturing:
                    self._q.put(text)
                for fn in list(self.listeners):
                    try:
                        fn(text)
                    except Exception:
                        pass

    @property
    def is_open(self):
        return self.ser is not None and self.ser.is_open

    def close(self):
        self._stop.set()
        if self._thread:
            self._thread.join(timeout=1)
        if self.ser:
            try:
                self.ser.close()
            except Exception:
                pass
        self.ser = None

    def write(self, data: bytes):
        if not self.is_open:
            raise IOError("시리얼 포트가 연결되어 있지 않습니다.")
        self.ser.write(data)
        self.ser.flush()

    def send_line(self, text):
        self.write(text.encode("utf-8") + b"\r")

    def send_ctrl_c(self):
        self.write(b"\x03")

    def read(self):
        """엔진용: 쌓인 수신 글자를 모두 꺼낸다."""
        out = []
        while True:
            try:
                item = self._q.get_nowait()
            except queue.Empty:
                break
            if item is None:
                raise IOError(f"시리얼 연결이 끊어졌습니다: {self.error}")
            out.append(item)
        return "".join(out)

    def start_capture(self):
        while not self._q.empty():
            self._q.get_nowait()
        self.capturing = True

    def stop_capture(self):
        self.capturing = False
