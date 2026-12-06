"""Separator & Placeholder Quick Insert: sections, lightbox button and release metadata."""

from __future__ import annotations

import json
import re
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/plugins/separator-placeholder-quick-insert"
LIGHTBOX = ROOT / "wordpress/mu-plugins/hs-manacost-lightbox"
PHP = shutil.which("php") or "/usr/bin/php"
NODE = shutil.which("node") or "node"


class SpqiContractTest(unittest.TestCase):
    def test_sections_rest_and_admin_only_button(self) -> None:
        result = subprocess.run(
            [PHP, "tests/fixtures/spqi.php"], cwd=ROOT, capture_output=True, text=True, timeout=30
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_scripts_parse(self) -> None:
        for name in ("admin.js", "classic.js", "editor.js", "mce-plugin.js", "lightbox-tools.js"):
            with self.subTest(name=name):
                result = subprocess.run(
                    [NODE, "--check", str(PLUGIN / "assets" / name)], capture_output=True, text=True
                )
                self.assertEqual(result.returncode, 0, result.stderr)

    def test_version_is_bumped_everywhere(self) -> None:
        main = (PLUGIN / "separator-placeholder-quick-insert.php").read_text(encoding="utf-8")
        header = re.search(r"^\s*\*\s*Version:\s*(\S+)", main, re.M).group(1)
        constant = re.search(r"define\( 'SPQI_VERSION', '([^']+)' \)", main).group(1)
        self.assertEqual(header, constant)
        inventory = json.loads((ROOT / "config/wordpress-plugins.json").read_text(encoding="utf-8"))
        entries = inventory["plugins"] if isinstance(inventory, dict) else inventory
        entry = next(item for item in entries if item["slug"] == "separator-placeholder-quick-insert")
        self.assertEqual(entry["version"], header)
        legacy = (ROOT / "config/plugins.json").read_text(encoding="utf-8")
        self.assertIn(f'"slug": "separator-placeholder-quick-insert", "version": "{header}"', legacy)

    def test_lightbox_stays_generic_and_visitor_markup_has_no_admin_code(self) -> None:
        viewer = (LIGHTBOX / "lightbox.js").read_text(encoding="utf-8")
        viewer_php = (ROOT / "wordpress/mu-plugins/hs-manacost-lightbox.php").read_text(encoding="utf-8")
        for source in (viewer, viewer_php):
            self.assertNotIn("spqi", source.lower(), "the viewer knows nothing about SPQI")
            self.assertNotIn("nonce", source.lower())
        # Extension points: a tool slot created at runtime, show/close events, key ownership.
        self.assertIn('<span class="hs-lightbox__tools"></span>', viewer)
        self.assertIn("hs-lightbox:${type}", viewer)
        self.assertIn("[data-hs-lightbox-own-keys]", viewer)
        tools = (PLUGIN / "assets/lightbox-tools.js").read_text(encoding="utf-8")
        self.assertIn("config.nonceUrl", tools, "the REST nonce is fetched when the panel opens")
        self.assertNotIn("localStorage", tools)
        php = (PLUGIN / "includes/class-spqi-lightbox.php").read_text(encoding="utf-8")
        self.assertIn("is_user_logged_in()", php)
        self.assertIn("current_user_can( SPQI_Store::CAPABILITY )", php)
        self.assertNotIn("wp_create_nonce", php)

    def test_settings_and_rest_writes_require_the_settings_capability(self) -> None:
        store = (PLUGIN / "includes/class-spqi-store.php").read_text(encoding="utf-8")
        admin = (PLUGIN / "includes/class-spqi-admin.php").read_text(encoding="utf-8")
        self.assertIn("const CAPABILITY = 'manage_options';", store)
        for handler in ("public function handle_save()", "public function handle_section()"):
            body = admin.split(handler, 1)[1][:900]
            self.assertIn("current_user_can( SPQI_Store::CAPABILITY )", body, handler)
            self.assertIn("check_admin_referer(", body, handler)
        self.assertIn("update_option( self::OPT_SECTIONS, array_values( $sections ), false )", store)

    def test_lightbox_tools_accepts_external_http_urls_and_rejects_data_blob(self) -> None:
        script_path = PLUGIN / "assets/lightbox-tools.js"
        harness = r"""
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');

class FakeClassList {
  constructor(owner) { this.owner = owner; this.set = new Set(); }
  add(...names) { names.forEach(n => this.set.add(n)); this._sync(); }
  remove(...names) { names.forEach(n => this.set.delete(n)); this._sync(); }
  toggle(name, force) {
    const on = force === undefined ? !this.set.has(name) : Boolean(force);
    if (on) this.set.add(name); else this.set.delete(name);
    this._sync();
    return on;
  }
  contains(name) { return this.set.has(name); }
  _sync() { this.owner._attrs.set('class', Array.from(this.set).join(' ')); }
}

class FakeElement {
  constructor(tag) {
    this.tagName = tag.toUpperCase();
    this._attrs = new Map();
    this.dataset = {};
    this.children = [];
    this.parent = null;
    this.hidden = false;
    this.textContent = '';
    this.title = '';
    this.href = '';
    this.type = '';
    this.classList = new FakeClassList(this);
    this.listeners = new Map();
  }
  set className(v) {
    this.classList.set = new Set(String(v || '').split(/\s+/).filter(Boolean));
    this._attrs.set('class', Array.from(this.classList.set).join(' '));
  }
  get className() { return this._attrs.get('class') || ''; }
  getAttribute(name) { return this._attrs.has(name) ? this._attrs.get(name) : null; }
  setAttribute(name, value) {
    const str = String(value);
    this._attrs.set(name, str);
    if (name === 'class') this.className = str;
  }
  removeAttribute(name) { this._attrs.delete(name); }
  addEventListener(type, fn) {
    if (!this.listeners.has(type)) this.listeners.set(type, []);
    this.listeners.get(type).push(fn);
  }
  dispatchEvent(ev) {
    (this.listeners.get(ev.type) || []).forEach(fn => fn(ev));
  }
  click() { this.dispatchEvent({ type: 'click', target: this, preventDefault() {}, stopPropagation() {} }); }
  focus() { document.activeElement = this; }
  append(...nodes) {
    nodes.forEach(n => {
      if (n instanceof FakeElement) { n.parent = this; this.children.push(n); }
      else this.textContent += String(n);
    });
  }
  prepend(...nodes) {
    nodes.reverse().forEach(n => {
      if (n instanceof FakeElement) { n.parent = this; this.children.unshift(n); }
    });
  }
  replaceChildren(...nodes) { this.children = []; this.append(...nodes); }
  contains(node) {
    let cur = node;
    while (cur) { if (cur === this) return true; cur = cur.parent; }
    return false;
  }
  closest(sel) {
    let cur = this;
    while (cur) {
      if (sel === 'dialog' && cur.tagName === 'DIALOG') return cur;
      cur = cur.parent;
    }
    return null;
  }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  querySelectorAll(sel) {
    const cls = sel.startsWith('.') ? sel.slice(1) : null;
    const out = [];
    const walk = node => {
      for (const child of node.children) {
        if (cls && child.classList.contains(cls)) out.push(child);
        walk(child);
      }
    };
    walk(this);
    return out;
  }
  set innerHTML(_html) {
    const toggle = new FakeElement('button'); toggle.className = 'spqi-lbt__toggle';
    const label = new FakeElement('span'); label.className = 'spqi-lbt__label';
    toggle.append(label);
    const panel = new FakeElement('div'); panel.className = 'spqi-lbt__panel'; panel.hidden = true;
    const heading = new FakeElement('p'); heading.className = 'spqi-lbt__heading';
    const list = new FakeElement('ul'); list.className = 'spqi-lbt__list'; list.hidden = true;
    const status = new FakeElement('p'); status.className = 'spqi-lbt__status'; status.hidden = true;
    const manage = new FakeElement('a'); manage.className = 'spqi-lbt__manage';
    panel.append(heading, list, status, manage);
    this.replaceChildren(toggle, panel);
  }
}

const docListeners = new Map();
const document = {
  activeElement: null,
  createElement(tag) { return new FakeElement(tag); },
  addEventListener(type, fn) {
    if (!docListeners.has(type)) docListeners.set(type, []);
    docListeners.get(type).push(fn);
  },
  dispatch(type, detail) {
    (docListeners.get(type) || []).forEach(fn => fn({ type, detail }));
  },
};

const fetchCalls = [];
async function fakeFetch(url, options) {
  fetchCalls.push({ url: String(url), options: options || {} });
  if (String(url).includes('action=rest-nonce')) {
    return { ok: true, status: 200, text: async () => 'a1b2c3d4e5' };
  }
  if (!options || !options.method || options.method === 'GET') {
    return {
      ok: true,
      status: 200,
      json: async () => ({
        attachment_id: 0,
        sections: [
          { key: 'separators', label: 'Разделители', builtin: true, count: 2, contains: false },
          { key: 'misc', label: 'Разное', builtin: true, count: 0, contains: false },
        ],
      }),
    };
  }
  const body = JSON.parse(options.body);
  const key = String(url).includes('/separators/') ? 'separators' : 'misc';
  const label = key === 'separators' ? 'Разделители' : 'Разное';
  return {
    ok: true,
    status: 201,
    json: async () => ({
      status: 'added',
      attachment_id: body.attachment_id || 777,
      section: { key, label, count: key === 'separators' ? 3 : 1 },
    }),
  };
}

const windowObj = {
  location: { href: 'https://hs-manacost.ru/razbojnik-na-vorovstve/' },
  spqiLightboxTools: {
    rest: '/wp-json/spqi/v1/',
    nonceUrl: '/wp-admin/admin-ajax.php?action=rest-nonce',
    manageUrl: '/wp-admin/tools.php?page=spqi',
    i18n: {
      button: 'В разделители и заглушки',
      heading: 'Добавить в секцию',
      loading: 'Загружаю секции…',
      loadError: 'Не удалось загрузить секции.',
      retry: 'Повторить',
      notInLibrary: 'Этого изображения нет в медиатеке — добавить его нельзя.',
      willImport: 'Картинка будет сохранена в медиатеку и добавлена в выбранную секцию.',
      inSection: 'уже здесь',
      adding: 'Добавляю в «%s»…',
      importing: 'Сохраняю в медиатеку и добавляю в «%s»…',
      added: 'Добавлено в «%s».',
      exists: 'Уже в этой секции: «%s».',
      addError: 'Не удалось добавить. Попробуйте ещё раз.',
      sessionError: 'Сессия истекла.',
      manage: 'Настроить секции',
    },
  },
};

const sandbox = { window: windowObj, document, Element: FakeElement, URL, fetch: fakeFetch };
vm.runInNewContext(fs.readFileSync(process.argv[1], 'utf8'), sandbox);

const dialog = new FakeElement('dialog');
const tools = new FakeElement('span');
dialog.append(tools);
const img = new FakeElement('img');
const legacyUrl = 'https://old.kolodahearthstone.ru/design/user/Classes/Rogue/%D1%81%D0%B1%D0%BE%D1%80%D0%BA%D0%B8%20%D1%80%D0%BE%D0%B3%D0%B0.png';

(async () => {
  // 1. External HTTPS legacy URL without wp-image-* or /wp-content/uploads/ shows the button.
  document.dispatch('hs-lightbox:show', { image: img, source: legacyUrl, tools });
  const root = tools.querySelector('.spqi-lbt');
  assert.ok(root, 'root created');
  assert.equal(root.hidden, false, 'legacy external HTTPS image shows the button');

  // Opening the panel shows sections and subtle import note (not error dead-end).
  root.querySelector('.spqi-lbt__toggle').click();
  await new Promise(r => setTimeout(r, 10));
  const list = root.querySelector('.spqi-lbt__list');
  const status = root.querySelector('.spqi-lbt__status');
  const buttons = list.querySelectorAll('.spqi-lbt__option');
  assert.equal(list.hidden, false, 'sections list visible for unimported external URL');
  assert.equal(buttons.length, 2, 'both sections rendered');
  assert.equal(status.hidden, false, 'import note shown');
  assert.equal(status.dataset.tone, 'info', 'import note uses info tone, not error');
  assert.equal(status.textContent, windowObj.spqiLightboxTools.i18n.willImport);

  // Clicking first section imports and saves returned attachment_id (777).
  buttons[0].click();
  await new Promise(r => setTimeout(r, 10));
  assert.equal(buttons[0].classList.contains('is-in'), true);
  assert.equal(status.textContent, 'Добавлено в «Разделители».');
  const firstPost = fetchCalls.find(c => c.options.method === 'POST');
  assert.deepEqual(JSON.parse(firstPost.options.body), { attachment_id: 0, url: legacyUrl });

  // Clicking second section in the same open panel reuses resolvedId (777).
  buttons[1].click();
  await new Promise(r => setTimeout(r, 10));
  const posts = fetchCalls.filter(c => c.options.method === 'POST');
  assert.equal(posts.length, 2);
  assert.deepEqual(JSON.parse(posts[1].options.body), { attachment_id: 777, url: legacyUrl });

  // 2. External HTTP URL is also accepted.
  document.dispatch('hs-lightbox:show', { image: img, source: 'http://legacy.example.com/banner.jpg', tools });
  assert.equal(root.hidden, false, 'external HTTP image shows the button');

  // 3. data:, blob:, javascript:, and empty URLs are rejected (button hidden).
  for (const rejected of [
    'data:image/png;base64,iVBORw0KGgo=',
    'blob:https://hs-manacost.ru/00000000-0000-4000-8000-000000000000',
    'javascript:alert(1)',
    '',
    '   ',
  ]) {
    document.dispatch('hs-lightbox:show', { image: img, source: rejected, tools });
    assert.equal(root.hidden, true, `rejected source hides button: ${rejected}`);
  }
  console.log('PASS');
})().catch(err => { console.error(err); process.exit(1); });
"""
        result = subprocess.run(
            [NODE, "-e", harness, str(script_path)],
            cwd=ROOT,
            capture_output=True,
            text=True,
            timeout=30,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")


if __name__ == "__main__":
    unittest.main()
