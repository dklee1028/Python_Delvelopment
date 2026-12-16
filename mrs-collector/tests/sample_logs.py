"""시험용 점검 로그 (엔진이 쓰는 모양 그대로)."""


def make(cmds, result="완료", host="cluster1", head_extra=""):
    """cmds: [(명령어, 출력 문자열 또는 None=응답 없음)]"""
    total = len(cmds)
    out = ["=" * 78, " NetApp 점검 로그 : cDOT 평시 점검", " 고객/장비    : 현장고객_fas2750",
           f" 프롬프트 이름: {host}"] + ([head_extra] if head_extra else []) + \
          [" 시작 시각    : 2026-12-15 10:00:00", f" 명령어 수    : {total}", "=" * 78, ""]
    done = 0
    for i, (cmd, body) in enumerate(cmds, 1):
        out += ["#" * 78, f"# [{i:02d}/{total:02d}] {cmd}", "# 실행 시각: 2026-12-15 10:00:0%d" % (i % 10), "#" * 78,
                f"{host}::> {cmd}"]
        if body is None:
            out += ["", "*** 60초 동안 응답이 없어 Ctrl+C 로 중지하고 다음 명령어로 넘어갔습니다 ***"]
        else:
            out += [body]
        out += ["# (소요 1.0초)", ""]
        done += 1
    if result:
        out += ["=" * 78, f" 결과 : {result}", f" 실행 : {done} / {total} 명령어",
                " 종료 시각 : 2026-12-15 10:01:00  (총 60초)", "=" * 78]
    return "\n".join(out) + "\n"


GOOD = [("version", "NetApp Release 9.13.1P5: Tue Nov 07 2023"),
        ("system node show -instance", "Node: fas2750-01\nSystem Serial Number: 721234000111\nSystem Model: FAS2750"),
        ("storage aggregate show", "Aggregate Size Available\naggr0 1TB 100GB\naggr1 10TB 5TB"),
        ("cluster date show", "Node      Date                      Time zone\nfas2750-01 12/15/2026 10:00:05 +09:00 Asia/Seoul")]

BAD = [("version", "NetApp Release 9.13.1P5: Tue Nov 07 2023"),
       ("system node show -instance", None),
       ("storage aggregate show", ""),
       ("event log show", "Error: \"evnt\" is not a recognized command"),
       ("cluster date show", "Node Date\nfas2750-01 12/15/2026 10:00:05 +09:00")]
