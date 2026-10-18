#!/bin/bash
# بررسی اسکرول افقی صفحه در عرض ۳۹۰ (iframe): scrollWidth باید ≤ عرض باشد. استفاده: overflow-check.sh نام‌صفحه‌ها…
CH="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
D=${HTML_DIR:-/private/tmp/claude-501/s6/html}
for n in "$@"; do
  cat > $D/_o_$n.html <<HTML
<!doctype html><body style="margin:0"><iframe id="f" src="$n.html" width="390" height="900" style="border:0"></iframe>
<script>document.getElementById('f').onload=function(){var d=this.contentDocument.documentElement;document.title='W='+d.clientWidth+' SW='+d.scrollWidth;document.body.setAttribute('data-r',document.title)}</script></body>
HTML
  r=$("$CH" --headless=new --disable-gpu --allow-file-access-from-files --virtual-time-budget=4000 --window-size=500,900 --dump-dom "file://$D/_o_$n.html" 2>/dev/null | grep -o 'data-r="[^"]*"')
  echo "$n $r"
done
