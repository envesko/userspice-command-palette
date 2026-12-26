"""Run from the plugin root. Chromium gets only a read-only, synthetic page and no network."""
import json
import os
import re
import subprocess
import tempfile
from pathlib import Path


source = Path("functions.php").read_text(encoding="utf-8")
start = source.index('<div id="cmdpalette-root"')
end = source.index('<script type="application/json" id="cmdpalette-data"', start)
markup = re.sub(r"<\?[^?]*\?>", "", source[start:end])
css = Path("assets/css/commandpalette.css").read_text(encoding="utf-8")
script = Path("assets/js/commandpalette.js").read_text(encoding="utf-8")

checks = r"""
const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
const expect = (value, reason) => { if (!value) throw Error(reason); };
const root = document.getElementById('cmdpalette-root');
const input = document.getElementById('cmdpalette-input');
const panel = root.querySelector('.cmdpalette__panel');
const footer = root.querySelector('.cmdpalette__footer');
const trigger = document.getElementById('trigger');
const list = document.getElementById('cmdpalette-list');
const selected = () => list.querySelector('[role=option][aria-selected=true]');
const key = (name, modifiers = {}) => {
    const event = new KeyboardEvent('keydown', {key: name, bubbles: true, cancelable: true, ...modifiers});
    document.activeElement.dispatchEvent(event);
    return event.defaultPrevented;
};
const type = text => {
    input.value = text;
    input.dispatchEvent(new Event('input', {bubbles: true}));
};
const visible = node => node.getClientRects().length > 0 &&
    getComputedStyle(node).visibility === 'visible' && getComputedStyle(node).display !== 'none';

const queries = [];
let release;
window.fetch = async url => {
    const query = new URL(url, location.href).searchParams.get('q');
    queries.push(query);
    if (query === 'slow') await new Promise(resolve => { release = resolve; });
    const id = query === 'slow' ? 88 : Number(query);
    return {ok: true, json: async () => ({state: true, results: [{id, username: 'Test', label: 'Result #' + id}]})};
};

async function run() {
    trigger.focus();
    expect((innerWidth <= 480) === mobile, 'Unexpected viewport ' + innerWidth);
    input.focus();
    expect(document.activeElement === trigger, 'Closed palette accepted keyboard focus');
    if (!enabled) {
        for (const shortcut of ['k', '/', 'p']) {
            expect(!key(shortcut, {ctrlKey: true}), 'Disabled key intercepted ' + shortcut);
            expect(document.activeElement === trigger && root.getAttribute('aria-hidden') === 'true',
                'Disabled key opened the palette');
        }
        return;
    }

    key('k', {ctrlKey: true});
    await wait(250);
    expect(document.activeElement === input && visible(input), 'Open and focus');
    const bounds = panel.getBoundingClientRect();
    expect(bounds.width > 0 && bounds.left >= -1 && bounds.right <= innerWidth + 1 &&
        bounds.top >= 0 && bounds.bottom <= innerHeight + 1 && panel.scrollWidth <= panel.clientWidth + 1,
        'Panel overflows the viewport');
    expect(visible(footer) === (hints && !mobile), 'Footer visibility');
    if (hints && !mobile) expect(footer.innerText.includes('Ctrl'), 'Shortcut hint missing');
    for (const shiftKey of [false, true]) {
        expect(key('Tab', {shiftKey}) && document.activeElement === input, 'Tab escaped the dialog');
    }
    expect(selected()?.dataset.href === '#first', 'First item selected');
    key('ArrowDown');
    expect(selected()?.querySelector('.cmdpalette__item-label').textContent === "R&D's <Tools>",
        'Custom command label must stay literal');
    key('ArrowUp');
    expect(selected()?.dataset.href === '#first', 'Up arrow selection');
    key('Escape');
    await wait(300);
    expect(document.activeElement === trigger && root.getAttribute('aria-hidden') === 'true' && !visible(root),
        'Escape returns focus');

    key('/', {ctrlKey: true});
    await wait(250);
    expect(document.activeElement === input, 'Alternate shortcut');
    type('user:');
    await wait(300);
    expect(visible(list.querySelector('.cmdpalette__hint')) && !selected() && !queries.length,
        'Prefix alone shows a hint without requesting results');
    type('user:7');
    await wait(350);
    expect(queries.join() === '7' && selected()?.textContent === 'Result #7', 'One-digit lookup');
    type('user:slow');
    key('Enter');
    expect(!selected() && !location.hash, 'Enter selected a stale account during debounce');
    await wait(350);
    expect(typeof release === 'function', 'Delayed request did not start');
    type('user:8');
    release();
    await wait(30);
    expect(!selected(), 'Late response replaced the newer query');
    await wait(350);
    expect(selected()?.textContent === 'Result #8', 'Newest search result');
    type('Tools');
    key('Enter');
    await wait(50);
    expect(location.hash === '#custom', 'Enter opens the filtered custom command');
}

window.addEventListener('load', async () => {
    try {
        await run();
        document.body.textContent = 'PASS';
    } catch (error) {
        document.body.textContent = 'FAIL ' + error.message;
    }
});
"""


def test(page, width, enabled, hints):
    config = {
        "showFooterHint": hints,
        "shortcuts": {"ctrl_k": enabled, "ctrl_slash": enabled, "custom_enabled": False, "custom_key": "p"},
        "commands": [
            {"id": "first", "label": "First", "href": "#first"},
            {"id": "custom", "label": "R&D's <Tools>", "href": "#custom"},
        ],
        "searchUrl": "lookup", "accountManagerRoot": "#account?id=", "csrf": "fixture",
    }
    options = json.dumps([width <= 480, enabled, hints])
    page.write_text(
        '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
        f'<style>{css}</style><body><button id="trigger">Start</button>{markup}'
        f'<script type="application/json" id="cmdpalette-data">{json.dumps(config)}</script>'
        f'<script>{script}</script><script>const [mobile, enabled, hints] = {options};\n{checks}</script></body>',
        encoding="utf-8",
    )
    page.chmod(0o644)
    result = subprocess.run([
        "docker", "run", "--rm", "--pull=never", "--network", "none",
        "--mount", f"type=bind,source={page},target=/tmp/palette.html,readonly",
        os.environ.get("CMDPALETTE_BROWSER_IMAGE", "commandpalette-tests:chromium"),
        f"--window-size={width},844", "--virtual-time-budget=5000",
        "file:///tmp/palette.html",
    ], capture_output=True, text=True, timeout=45)
    case = f"width={width} shortcuts={enabled} hints={hints}"
    outcome = re.search(r"<body>(PASS|FAIL [^<]*)</body>", result.stdout)
    if result.returncode or not outcome or outcome[1] != "PASS":
        reason = outcome[1] if outcome else "No test result in browser output"
        raise RuntimeError(f"{case} {reason}\n{result.stderr[-600:]}")
    print("PASS", case)


if __name__ == "__main__":
    with tempfile.TemporaryDirectory() as directory:
        for scenario in [(1280, True, True), (1280, True, False), (390, True, True), (1280, False, False)]:
            test(Path(directory) / "palette.html", *scenario)
