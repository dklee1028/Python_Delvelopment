#!/bin/bash
# Mac 용 앱(MRS_Collector.app) 만들기.  사용법: ./scripts/build_mac.sh
set -e
cd "$(dirname "$0")/.."
python3 -m venv .venv
source .venv/bin/activate
pip install -r requirements-build.txt
pyinstaller --noconfirm --clean --windowed --name MRS_Collector \
  --icon assets/icon.icns \
  --add-data "default_commands:default_commands" \
  --add-data "assets:assets" \
  --osx-bundle-identifier kr.datanex.mrs.collector \
  main.py
cd dist && ditto -c -k --keepParent MRS_Collector.app MRS_Collector-mac.zip
echo "완료: dist/MRS_Collector.app  (배포용: dist/MRS_Collector-mac.zip)"
