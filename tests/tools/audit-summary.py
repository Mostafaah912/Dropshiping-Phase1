#!/usr/bin/env python3
"""خلاصه‌ی خروجی mobile-audit.sh: برای هر صفحه و عرض، شمار مشکل‌ها و نمونه‌ها."""
import json, sys, collections
tot = collections.Counter()
for line in open(sys.argv[1], encoding='utf-8'):
    line = line.strip()
    if not line:
        continue
    try:
        d = json.loads(line)
    except Exception:
        print('؟', line[:80]); continue
    r = d['result']
    if r is None:
        print(d['page'], 'بدون نتیجه'); continue
    for w, v in r.items():
        c = (v['overflowPage'] > 0, len(v['overflowEls']), len(v['smallTargets']), len(v['smallFonts']))
        if any(c):
            print(f"{d['page']:24} {w:>4}: page-h-scroll={v['overflowPage']} out-of-view={len(v['overflowEls'])} small-targets={len(v['smallTargets'])} small-fonts={len(v['smallFonts'])}")
            tot['pages'] += 1
            if '-v' in sys.argv:
                for k in ('overflowEls', 'smallTargets', 'smallFonts'):
                    for x in v[k][:6]:
                        print('      ', k, x)
print('جمع صفحه-عرض‌های دارای مشکل:', tot['pages'])
