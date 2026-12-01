# tools/wiki-screenshots/shots.py
#
# Copyright (c) 2026 Silicondust USA Inc.
# Released under the MIT License - see LICENSE
#
# Screenshots for the wiki's User Guide - taken from a running DVR Manager.
# IDs and addresses (device IDs, storage IDs, IPs, engine URLs) and the Diagnostics
# content are blurred; show and episode names are not.
# Nothing is saved: dialogs are cancelled and confirmations dismissed.
#   python shots.py <base url> [wait-for-busy-tuner seconds]
import sys
from playwright.sync_api import sync_playwright

BASE = sys.argv[1] if len(sys.argv) > 1 else "http://localhost:18080/"
WAIT_BUSY = int(sys.argv[2]) if len(sys.argv) > 2 else 0
OUT = "/out/guide"
IDLE = "() => (typeof dvruiLoading == 'undefined' || dvruiLoading == 0) && !document.querySelector('.dvrui_loading')"

BLUR_CSS = """
.dvrui_blur, .recorded_engine, #recorded_engine_select, #series_engine_select,
a.tablink.tuner_page, #diagnostics_main > :not(nav) { filter: blur(7px) !important; }
"""

# IDs and addresses, wherever they are
BLUR_JS = """
() => {
  const mark = (el) => el && el.classList.add('dvrui_blur');
  const wrapAfter = (el, re) => {           // blur the part of el's text matching re
    if (el.querySelector('.dvrui_blur')) return;
    el.childNodes.forEach(n => {
      if (n.nodeType != 3) return;
      const m = n.textContent.match(re);
      if (!m) return;
      const s = document.createElement('span'); s.className = 'dvrui_blur'; s.textContent = m[0];
      const rest = document.createTextNode(n.textContent.slice(0, m.index));
      n.replaceWith(rest, s);
    });
  };
  // device cards: DeviceID, StorageID, StorageURL
  document.querySelectorAll('.hdhr_entry p').forEach(p => {
    if (/^\\s*(DeviceID|StorageID|StorageURL)/.test(p.innerText)) mark(p);
  });
  // the dashboard's StorageID
  document.querySelectorAll('#dashboard_server input, #dashboard_server .server_param').forEach(e => {
    if (/^[0-9A-F]{8}-[0-9A-F]{4}-/i.test(e.value || e.innerText || '')) mark(e);
  });
  // tuner page: Device ID, web page, and who a tuner streams to
  document.querySelectorAll('dl.tn_details dt').forEach(dt => {
    if (/Device ID|Web page/.test(dt.innerText)) mark(dt.nextElementSibling);
  });
  document.querySelectorAll('.tn_tuner_meta').forEach(m => { if (/^To /.test(m.innerText)) mark(m); });
  // an episode's engine address
  document.querySelectorAll('.series_ep_source').forEach(p => wrapAfter(p, /Engine: .*$/));
}
"""

def idle(pg, extra=800):
    pg.wait_for_timeout(300)
    pg.wait_for_function(IDLE, timeout=90000)
    pg.wait_for_timeout(extra)

def blur(pg):
    pg.evaluate(BLUR_JS)
    pg.wait_for_timeout(200)

def shot(pg, name, clip_sel=None, pad=6):
    blur(pg)
    path = f"{OUT}/{name}.png"
    if clip_sel is None:
        pg.screenshot(path=path)
    else:
        sels = clip_sel if isinstance(clip_sel, list) else [clip_sel]
        boxes = [pg.locator(s).first.bounding_box() for s in sels]
        boxes = [b for b in boxes if b]
        x0 = max(0, min(b["x"] for b in boxes) - pad); y0 = max(0, min(b["y"] for b in boxes) - pad)
        x1 = max(b["x"] + b["width"] for b in boxes) + pad; y1 = max(b["y"] + b["height"] for b in boxes) + pad
        vp = pg.viewport_size
        x1 = min(x1, vp["width"]); y1 = min(y1, vp["height"])
        pg.screenshot(path=path, clip={"x": x0, "y": y0, "width": x1 - x0, "height": y1 - y0})
    print("saved", name)

def tab(pg, name, extra=1200):
    pg.click(f"a.tablink.{name}")
    idle(pg, extra)

def confirm_shot(pg, name):
    pg.wait_for_selector("#dvrui_modal .modal_box", timeout=5000)
    pg.wait_for_timeout(300)
    shot(pg, name, "#dvrui_modal .modal_box")
    cancel = pg.locator("#dvrui_modal button", has_text="Cancel")
    if cancel.count(): cancel.first.click()
    else: pg.keyboard.press("Escape")
    pg.wait_for_timeout(400)

with sync_playwright() as p:
    b = p.chromium.launch()
    ctx = b.new_context(viewport={"width": 1280, "height": 860})
    pg = ctx.new_page()
    pg.goto(BASE, wait_until="networkidle")
    idle(pg, 1500)
    pg.add_style_tag(content=BLUR_CSS)

    # Release notes
    if not pg.locator("#release_notes").count():
        pg.click("#ui_version"); idle(pg)
    shot(pg, "release-notes", "#release_notes .modal_box")
    pg.click("#release_notes .modal_button"); idle(pg)

    # Dashboard
    shot(pg, "dashboard")
    shot(pg, "menu-bar", ["#logo", "ul.tabmenu"])
    shot(pg, "dashboard-devices", "#dashboard_hdhr")
    shot(pg, "dashboard-engine", "#dashboard_server")
    pg.click("#RecordPath"); idle(pg)
    shot(pg, "recordpath", ["#dashboard_server", ".rp_panel"])
    pg.keyboard.press("Escape"); pg.mouse.click(1250, 600); idle(pg)

    # Tuner page - waits (up to WAIT_BUSY seconds) for a tuner to be in use
    pg.locator("[onclick^='openTuner']").first.click(); idle(pg, 2500)
    if WAIT_BUSY:
        try:
            pg.wait_for_selector("#tuner_live .tn_tuner.tn_busy", timeout=WAIT_BUSY * 1000)
            pg.wait_for_timeout(6000)       # a refresh or two, so the channel's row shows it live
        except Exception:
            print("no tuner in use - tuner shot taken idle")
    # the last live channel's row in view (the scroll arrows hidden for this shot)
    pg.add_style_tag(content="#tuner_scroller .vscroll_arrow { display: none !important; }")
    pg.evaluate("""() => { const rows = document.querySelectorAll('#tuner_list tr.tn_live');
        if (rows.length) rows[rows.length - 1].scrollIntoView({block: 'end'}); }""")
    pg.wait_for_timeout(400)
    shot(pg, "tuner")
    pg.evaluate("() => { document.querySelector('#tuner_list').scrollTop = 0; }")

    # Recordings, then a series
    tab(pg, "recorded_page")
    shot(pg, "recordings")
    pg.locator("#recorded_list img.recorded_img").first.click(); idle(pg)
    checks = pg.locator(".series_episode input.series_ep_check")
    checks.nth(0).check(); checks.nth(1).check()
    pg.wait_for_timeout(300)
    shot(pg, "series-watched")
    pg.click("#series_select_all"); pg.wait_for_timeout(300)       # part ticked -> all
    if not pg.locator("#series_select_all").is_checked():
        pg.click("#series_select_all"); pg.wait_for_timeout(300)
    shot(pg, "series-select-all")
    pg.locator("#series_actions button", has_text="Remove").click()
    confirm_shot(pg, "series-remove")
    pg.locator("#series_actions button", has_text="Delete permanently").click()
    confirm_shot(pg, "series-delete")
    pg.click("#series_select_all"); pg.wait_for_timeout(200)

    # Rules
    tab(pg, "rules_page")
    shot(pg, "rules")
    pg.set_viewport_size({"width": 1280, "height": 1180})   # room for the airings
    pg.click("#rules_new"); idle(pg)
    pg.fill("#nr_search", "Super League")
    pg.click("#nr_search_button"); idle(pg, 1500)
    shot(pg, "newrule-search", ".modal_box.rule_new")
    item = pg.locator("#nr_results .nr_item", has_text="FA Women's Super League")
    (item.first if item.count() else pg.locator("#nr_results .nr_item").first).click()
    idle(pg, 1500)
    pg.evaluate("() => { const r = document.querySelector('#nr_body'); if (r) r.scrollTop = 0; }")
    teams = pg.locator(".nr_teams_choices input[type=checkbox]")
    for i in range(1, min(3, teams.count())):   # two teams (0 is All teams)
        teams.nth(i).check()
    idle(pg, 800)
    # the chosen show at the top, so the airings get the room
    pg.evaluate("() => { const s = document.querySelector('#nr_series'); const b = document.querySelector('#nr_body'); if (s && b) b.scrollTop = s.offsetTop - b.offsetTop; }")
    pg.wait_for_timeout(300)
    shot(pg, "newrule-series", ".modal_box.rule_new")
    pg.click("#nr_cancel"); idle(pg)
    pg.set_viewport_size({"width": 1280, "height": 860})

    # Edit a rule with upcoming episodes (or the first)
    entries = pg.locator(".rule_entry")
    pick = 0
    for i in range(entries.count()):
        if "Sailing" in entries.nth(i).inner_text():
            pick = i; break
    entries.nth(pick).locator("button.rule_edit").click(); idle(pg)
    shot(pg, "edit-rule", "#rule_editor .modal_box")
    pg.keyboard.press("Escape"); idle(pg)
    entries.nth(pick).locator("button.rule_delete").click()
    confirm_shot(pg, "delete-rule")

    # Upcoming
    tab(pg, "upcoming_page")
    shot(pg, "upcoming", ["#upcoming_header", "#upcoming_chart"])
    days = pg.locator("button.up_day")
    best, bi = -1, 0
    for i in range(days.count()):
        t = days.nth(i).inner_text().split()
        n = int(t[0]) if t and t[0].isdigit() else 0
        if n > best: best, bi = n, i
    days.nth(bi).click(); idle(pg)
    pg.mouse.move(5, 5)
    shot(pg, "upcoming-day")
    period = pg.locator(".up_period:visible")
    if period.count():
        period.first.scroll_into_view_if_needed(); pg.wait_for_timeout(400)
        shot(pg, "upcoming-conflicts", [".up_conflicts_title:visible", ".up_period:visible"])

    # Settings, Diagnostics, Messages
    tab(pg, "settings_page")
    shot(pg, "settings")
    tab(pg, "diagnostics_page", 2000)
    shot(pg, "diagnostics")
    msg = pg.locator("button", has_text="Messages")
    if msg.count():
        msg.first.click(); pg.wait_for_timeout(600)
        if pg.locator("#message_log").is_visible():
            shot(pg, "messages", "#message_log")
        msg.first.click(); pg.wait_for_timeout(300)

    # A phone - the Rules page
    phone = b.new_context(viewport={"width": 412, "height": 860}, device_scale_factor=2.6,
                          is_mobile=True, has_touch=True,
                          user_agent="Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36")
    mp = phone.new_page()
    mp.goto(BASE, wait_until="networkidle"); idle(mp, 1500)
    mp.add_style_tag(content=BLUR_CSS)
    if mp.locator("#release_notes").count():
        mp.click("#release_notes .modal_button"); idle(mp)
    mp.click("a.tablink.rules_page"); idle(mp, 1200)
    blur(mp)
    mp.screenshot(path=f"{OUT}/phone-rules.png")
    print("saved phone-rules")
    b.close()
