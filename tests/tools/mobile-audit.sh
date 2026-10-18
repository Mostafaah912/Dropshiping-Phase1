#!/bin/bash
# سنجش موبایل در Chrome: برای هر صفحه و هر عرض (۳۶۰، ۳۹۰، ۴۳۰، ۷۶۸) اسکرول افقی صفحه، عناصر بیرون از دید،
# هدف لمسی کوچک‌تر از ۴۴ و فیلدهای کوچک‌تر از ۱۶ پیکسل را می‌شمارد. خروجی JSON در stdout.
# استفاده: HTML_DIR=... mobile-audit.sh نام‌صفحه‌ها…
CH="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
D=${HTML_DIR:-/private/tmp/claude-501/s7/html}
HERE="$(cd "$(dirname "$0")" && pwd)"
for n in "$@"; do
  cat > $D/_au_$n.html <<HTML
<!doctype html><meta charset="utf-8"><body><script src="file://$HERE/audit.js"></script><script>
var widths=[360,390,430,768], res={}, i=0;
function next(){ if(i>=widths.length){ var d=document.createElement('div'); d.id='r'; d.textContent=JSON.stringify(res); document.body.appendChild(d); return; }
 var w=widths[i++]; var f=document.createElement('iframe'); f.width=w; f.height=900; f.style.border=0; f.src="$n.html";
 f.onload=function(){ setTimeout(function(){ res[w]=hciAudit(f.contentDocument,f.contentWindow); f.remove(); next(); },150); }; document.body.appendChild(f); }
next();
</script></body>
HTML
  tmp=$(mktemp)
  "$CH" --headless=new --disable-gpu --allow-file-access-from-files --virtual-time-budget=20000 --window-size=800,900 --dump-dom "file://$D/_au_$n.html" > "$tmp" 2>/dev/null &
  pid=$!
  for i in $(seq 1 120); do grep -q '<div id="r">' "$tmp" && break; sleep 0.5; done
  kill $pid >/dev/null 2>&1; wait $pid 2>/dev/null
  out=$(grep -o '<div id="r">[^<]*</div>' "$tmp" | sed 's/<div id="r">//; s/<\/div>//'); rm -f "$tmp"
  echo "{\"page\":\"$n\",\"result\":${out:-null}}"
done
