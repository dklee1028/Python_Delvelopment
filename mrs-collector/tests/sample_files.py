"""시험용 NetApp 자료 파일 만들기 (AutoSupport body.7z · 성능 아카이브 perf_archive.7z · perfstat 텍스트).
고객 실제 자료는 저장소에 넣지 않고 여기서 가짜로 만든다."""
import gzip
import io
import os
import zipfile

import py7zr

HOST, SERIAL, MODEL = "fas-asup-01", "721288800777", "FAS2750"


def asup_7z(dest, host=HOST, serial=SERIAL):
    hdr = ("X-Netapp-asup-hostname: %s\nX-Netapp-asup-serial-num: %s\nX-Netapp-asup-model-name: %s\n"
           "X-Netapp-asup-os-version: NetApp Release 9.13.1P5: Tue Nov 07 2023\n"
           "X-Netapp-asup-generated-on: Mon Dec 14 09:30:00 +0900 2026\n"
           "X-Netapp-asup-subject: WEEKLY_LOG\nX-Netapp-asup-cluster-name: cl-asup\n") % (host, serial, MODEL)
    ems = ('<LR d="12/14/2026 09:00:01" n="%s" p="2"><raid_disk_fail_1 disk="1.0.3"/></LR>\n'
           '<LR d="12/14/2026 09:00:02" n="%s" p="5"><info_ok/></LR>\n') % (host, host)
    files = {
        "X-HEADER-DATA.TXT": hdr.encode(),
        "SYSCONFIG-A.txt": (f"NetApp Release 9.13.1P5\nSystem Serial Number: {serial} ({host})\nModel Name: {MODEL}\n").encode(),
        "SYSCONFIG-R.txt": b"Aggregate aggr0 (online, raid_dp)\n  spare   0b.00.5\n",
        "EMS-LOG-FILE.gz": gzip.compress(ems.encode()),
        "sp-log.txt": b"ignored\n",
    }
    with py7zr.SevenZipFile(dest, "w") as z:
        for n, b in files.items():
            z.writef(io.BytesIO(b), n)
    return dest


def perf_7z(dest):
    csv = "timestamp,instance,cpu_busy,total_ops,avg_latency\n" + "".join(
        f"2026-12-14 10:{m:02d}:00,node{m % 2 + 1},{20 + m},{1000 + m * 10},{1.5 + m / 10}\n" for m in range(30))
    stats = "Object: volume\nInstance: vol1\n    read_ops 120 /s\n    write_ops 80 /s\nNode: fas-perf-01\n"
    inner = io.BytesIO()
    with zipfile.ZipFile(inner, "w") as z:
        z.writestr("stats/volume.txt", stats)
    with py7zr.SevenZipFile(dest, "w") as z:
        z.writef(io.BytesIO(csv.encode()), "perf/system.csv")
        z.writef(io.BytesIO(inner.getvalue()), "perf/inner.zip")
        z.writef(io.BytesIO(b"\x00\x01binary"), "perf/data.bin")
    return dest


def perfstat_txt(dest):
    with open(dest, "w", encoding="utf-8") as f:
        f.write("=-=-=-=-=-= PERFSTAT for fas-perf-01 =-=-=-=-=-=\n"
                "system:system:cpu_busy:35%\nsystem:system:total_ops:1200/s\n"
                "volume:vol1:read_ops:120/s\n")
    return dest


def make_all(d):
    os.makedirs(d, exist_ok=True)
    return {"asup": asup_7z(os.path.join(d, "body.7z")), "perf": perf_7z(os.path.join(d, "perf_archive.7z")),
            "text": perfstat_txt(os.path.join(d, "perfstat_fas.txt"))}
