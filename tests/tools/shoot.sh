#!/bin/bash
# استفاده: HTML_DIR=... PNG_DIR=... shoot.sh نام‌صفحه‌ها…  (دسکتاپ ۱۲۸۰ و موبایل ۳۹۰ با iframe)
# Chrome گاهی بعد از ذخیره‌ی تصویر بسته نمی‌شود؛ پس بعد از ظاهر شدن فایل بسته می‌شود.
CH="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
D=${HTML_DIR:-/private/tmp/claude-501/s6/html}; O=${PNG_DIR:-/private/tmp/claude-501/s6/png}
mkdir -p $O
shot() { # فایل خروجی، پنجره، آدرس
  rm -f "$1"
  "$CH" --headless=new --disable-gpu --hide-scrollbars --allow-file-access-from-files --force-device-scale-factor=1 --window-size=$2 --screenshot="$1" "$3" >/dev/null 2>&1 &
  local pid=$!
  for i in $(seq 1 60); do [ -s "$1" ] && break; sleep 0.5; done
  sleep 0.3; kill $pid >/dev/null 2>&1; wait $pid 2>/dev/null
}
for n in "$@"; do
  shot "$O/$n-desktop.png" 1280,${DH:-1000} "file://$D/$n.html"
  echo "<!doctype html><body style='margin:0;background:#888'><iframe src='$n.html' width='${MW:-390}' height='${MH:-1700}' style='border:0'></iframe></body>" > $D/_f_$n.html
  shot "$O/$n-mobile.png" 500,${MH:-1700} "file://$D/_f_$n.html"
done
