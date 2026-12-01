# tools/wiki-screenshots/preview.py
#
# Copyright (c) 2026 Silicondust USA Inc.
# Released under the MIT License - see LICENSE
#
# Renders the wiki clone's User-Guide.md (mounted at /wiki) to /out/User-Guide-preview.html,
# GitHub-like, for a read-through before pushing - see README.md
import re, markdown
src = open('/wiki/User-Guide.md', encoding='utf-8').read()
src = re.sub(r'\[\[([^\]|]+)\|([^\]]+)\]\]', r'[\1](https://github.com/Silicondust/HDHR-DVR-docker/wiki/\2)', src)
src = re.sub(r'\[\[([^\]]+)\]\]', lambda m: '[%s](https://github.com/Silicondust/HDHR-DVR-docker/wiki/%s)' % (m.group(1), m.group(1).replace(' ', '-')), src)
src = src.replace('(images/user-guide/', '(wiki/images/user-guide/')
html = markdown.markdown(src, extensions=['extra', 'toc', 'sane_lists'])
page = """<!doctype html><html><head><meta charset="utf-8"><title>User Guide - preview</title>
<style>
body{font:16px/1.5 -apple-system,Segoe UI,Helvetica,Arial,sans-serif;color:#1f2328;background:#fff;max-width:980px;margin:0 auto;padding:32px 24px}
h1{border-bottom:1px solid #d1d9e0;padding-bottom:.3em}
h2{border-bottom:1px solid #d1d9e0;padding-bottom:.3em;margin-top:2em}
img{max-width:100%;border:1px solid #d1d9e0;border-radius:6px;margin:8px 0}
code{background:#eff1f3;padding:.2em .4em;border-radius:6px;font-size:85%}
blockquote{color:#59636e;border-left:.25em solid #d1d9e0;margin:0;padding:0 1em}
a{color:#0969da}
.banner{background:#fff8c5;border:1px solid #d4a72c;border-radius:6px;padding:8px 12px;margin-bottom:16px}
</style></head><body><div class="banner">Draft preview of the wiki page <b>User Guide</b> - not published.</div><h1>User Guide</h1>
""" + html + "</body></html>"
open('/out/User-Guide-preview.html', 'w', encoding='utf-8').write(page)
print('ok', len(page))
