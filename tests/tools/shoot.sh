#!/bin/bash
# استفاده: HTML_DIR=... PNG_DIR=... shoot.sh نام‌صفحه‌ها…  (دسکتاپ ۱۲۸۰ و موبایل ۳۹۰ با iframe)
CH="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
D=${HTML_DIR:-/private/tmp/claude-501/s6/html}; O=${PNG_DIR:-/private/tmp/claude-501/s6/png}
mkdir -p $O
for n in "$@"; do
  "$CH" --headless=new --disable-gpu --hide-scrollbars --allow-file-access-from-files --force-device-scale-factor=1 --window-size=1280,${DH:-1000} --screenshot=$O/$n-desktop.png "file://$D/$n.html" >/dev/null 2>&1
  echo "<!doctype html><body style='margin:0;background:#888'><iframe src='$n.html' width='390' height='${MH:-1700}' style='border:0'></iframe></body>" > $D/_f_$n.html
  "$CH" --headless=new --disable-gpu --hide-scrollbars --allow-file-access-from-files --force-device-scale-factor=1 --window-size=500,${MH:-1700} --screenshot=$O/$n-mobile.png "file://$D/_f_$n.html" >/dev/null 2>&1
done
