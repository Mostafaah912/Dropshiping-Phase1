#!/bin/bash
CH="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
D=/private/tmp/claude-501/s5/shots
mkdir -p $D/png
for n in "$@"; do
  "$CH" --headless=new --disable-gpu --hide-scrollbars --force-device-scale-factor=1 --window-size=1280,1000 --screenshot=$D/png/$n-desktop.png "file://$D/html/$n.html" >/dev/null 2>&1
  echo "<!doctype html><body style='margin:0;background:#888'><iframe src='$n.html' width='400' height='${H:-1500}' style='border:0;background:#fff'></iframe></body>" > $D/html/_f_$n.html
  "$CH" --headless=new --disable-gpu --hide-scrollbars --force-device-scale-factor=1 --window-size=500,${H:-1500} --screenshot=$D/png/$n-mobile.png "file://$D/html/_f_$n.html" >/dev/null 2>&1
done
