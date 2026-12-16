"""MRS 수집기 (Maintenance Report System) - NetApp MobaXterm 연동 점검 수집 (윈도우 전용) + MRS 자동 등록.

NetAppInspector(현장 점검 도구)를 바탕으로 2026-12-15 MRS 오프라인 수집기로 넓힘:
  · 로그는 바탕화면이 아니라 수집기 안 보관함에 쌓고, 인터넷이 되면 MRS 에 자동으로 올린다.
  · 고객·장비는 MRS 목록을 받아 쓰고, 없으면 수집기에서 입력 → 올릴 때 MRS 에 자동 등록.
  · 명령어는 MRS 의 정기점검/특별점검 명령어(cdot_checks·mode7_checks)를 받아 쓴다.
"""
APP_NAME = "MRSCollector"
OLD_APP_NAME = "NetAppInspector"          # 예전 도구의 고객·계정·명령어를 처음 한 번 가져옴
APP_TITLE = "MRS 수집기"
VERSION = "2.4.1"
