#!/usr/bin/env python3
"""Site v2: generate resources/scss/v2/_legacy-map.scss.

The v1 stylesheets hard-code their palette and radii per component (20k lines). Site v2 keeps the markup, so this tool
remaps those values to the v2 design tokens in one systematic pass instead of hand-copying every selector:

  * every length border-radius            -> 0            (percentages and pills >= 99px = round controls stay)
  * v1 panel / well / band background hex  -> v2 surface tokens (+ an inset 1.5px keyline on plain panels)
  * v1 grey label / keyline colours        -> --v2-muted / --v2-sky / --v2-line
  * soft black drop shadows                -> none

Each source partial is compiled on its own (sass), its rules are filtered to the declarations above and re-emitted with
the selector prefixed by `.site-v2` (so the flag-off site is untouched and the v2 rule always wins on specificity).
Hand-written v2 partials are imported after this file and refine individual components.

Run after changing a mapped v1 partial:   python3 bin/site-v2-legacy-map.py        (needs node_modules: npx sass)
Check without writing:                    python3 bin/site-v2-legacy-map.py --check
"""
import os
import re
import subprocess
import sys
import tempfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SCSS = os.path.join(ROOT, 'resources', 'scss')
OUT = os.path.join(SCSS, 'v2', '_legacy-map.scss')

# v1 partials to remap. Not listed on purpose: header/footer (rewritten in v2), home/hero/scene (homepage, own v2 view),
# builder + fub + islands-builder + meme-maker (skeuomorphic machine UIs: only their chrome is restyled, by hand), vendors.
PARTIALS = [
    'layouts/common', 'layouts/mixed', 'layouts/flovatar-details', 'layouts/details', 'layouts/marketplace',
    'layouts/pagination', 'layouts/modal', 'layouts/filter-panel', 'layouts/tab-section', 'layouts/features',
    'layouts/story-world', 'layouts/featured-in', 'layouts/the-team', 'layouts/video', 'layouts/video-modal',
    'layouts/pre-sale-registration', 'layouts/pack', 'layouts/my-collection', 'layouts/explore', 'layouts/dust',
    'layouts/evm', 'layouts/passkey', 'layouts/dust-market', 'layouts/dust-swap', 'layouts/buy-dust', 'layouts/quests',
    'layouts/terrakit-check',
    # fub-v1 and pack-rewind use the islands variables: compiled as one unit
    'layouts/islands+layouts/fub-v1+layouts/pack-rewind',
]

PANEL = 'var(--v2-deep)'
WELL = 'var(--v2-pit)'
BG = {
    # panels
    '#343b5a': PANEL, '#323a5e': PANEL, '#323a5d': PANEL, '#363d5a': PANEL, '#444c70': PANEL, '#2a2f4a': PANEL,
    'rgba(52,59,90,.92)': PANEL, '#26124e': PANEL, '#230761': PANEL, '#241c45': PANEL, '#241a4d': PANEL,
    # wells
    '#1a1e2d': WELL, '#1c1f2f': WELL, '#1a1d2d': WELL, '#212741': WELL, '#0b1320': WELL, '#131726': WELL,
    # accents inside panels
    '#4d5681': 'var(--v2-indigo)', '#5a6285': 'var(--v2-indigo)',
    # page bands
    '#180835': 'var(--v2-night)', '#1a0932': 'var(--v2-night)', '#18022b': 'var(--v2-night)', '#1a083a': 'var(--v2-night-2)',
}
KEYLINED = {PANEL, WELL}
COLOR = {
    '#6e7595': 'var(--v2-muted)', '#878398': 'var(--v2-muted)', '#5d526e': 'var(--v2-muted)', '#929abf': 'var(--v2-muted)',
    '#a1a9cb': 'var(--v2-muted)', '#a89cc8': 'var(--v2-muted)', '#6e769c': 'var(--v2-muted)',
    'hsla(0,0%,100%,.5)': 'var(--v2-muted)', 'rgba(255,255,255,.5)': 'var(--v2-muted)',
    '#aed7f7': 'var(--v2-sky)',
}
BORDER = {c: 'var(--v2-line)' for c in (
    '#343b5a', '#323a5e', '#323a5d', '#484f6a', '#5d526e', '#463959', '#6e769c', '#878398', '#3a1c72', '#0b1320', '#444c70',
)}
COLOR_RE = re.compile(r'#[0-9a-f]{3,8}\b|(?:rgb|hsl)a?\([^)]*\)')
BODY_CLASSES = ('.header-transparent', '.blueprint', '.nav-active', '.jsloaded')


def norm(v):
    return re.sub(r'\s+', '', v.lower())


def compile_partial(name):
    src = ("@import 'base/breakpoints';@import 'base/functions';@import 'base/variables';@import 'base/mixins';"
           "@import 'base/helpers';@import 'vendors/include-media';" + ''.join("@import '%s';" % n for n in name.split('+')))
    with tempfile.NamedTemporaryFile('w', suffix='.scss', dir=SCSS, delete=False) as f:
        f.write(src)
        tmp = f.name
    try:
        return subprocess.run(['npx', 'sass', '--quiet', '--no-source-map', '--style=expanded', '--load-path=' + SCSS, tmp],
                              cwd=ROOT, check=True, capture_output=True, text=True).stdout
    finally:
        os.unlink(tmp)


def parse(css):
    """[(at-rule stack, selector, declarations)] for style rules; @keyframes / @font-face are skipped."""
    out, stack, buf, i, n = [], [], '', 0, len(css)
    while i < n:
        if css.startswith('/*', i):
            j = css.find('*/', i + 2)
            i = n if j == -1 else j + 2
            continue
        ch = css[i]
        if ch == '{':
            pre, buf = buf.strip(), ''
            if pre.startswith('@'):
                if pre.split()[0].split('(')[0] in ('@media', '@supports'):
                    stack.append(pre)
                    i += 1
                    continue
                depth, i = 1, i + 1
                while i < n and depth:
                    depth += (css[i] == '{') - (css[i] == '}')
                    i += 1
                continue
            j = css.find('}', i)
            out.append((tuple(stack), pre, css[i + 1:j]))
            i = j + 1
            continue
        if ch == '}':
            if stack:
                stack.pop()
            buf = ''
            i += 1
            continue
        buf += ch
        i += 1
    return out


def remap(decls, selector):
    props = []
    for d in decls.split(';'):
        if ':' in d:
            p, v = d.split(':', 1)
            props.append((p.strip().lower(), v.strip()))
    names = {p for p, _ in props}
    pseudo = bool(re.search(r':{1,2}(before|after)\b', selector))
    out, keyline = [], False
    for p, v in props:
        imp = ' !important' if '!important' in v else ''
        val = norm(v.replace('!important', ''))
        if p == 'border-radius' or re.fullmatch(r'border-(top|bottom)-(left|right)-radius', p):
            # pills / round controls (>= 99px: radios, toggles, scrollbars) keep their shape
            if '%' not in val and 'var(' not in val and re.search(r'[1-9]', val) and not re.search(r'\d{3,}|99px', val):
                out.append((p, '0' + imp))
        elif p in ('background', 'background-color'):
            if val in BG:
                out.append((p, BG[val] + imp))
                keyline = keyline or BG[val] in KEYLINED
        elif p == 'color':
            if val in COLOR:
                # periwinkle page / section titles become paper (titles are white in v2, sky is for kickers and labels)
                title = val == '#aed7f7' and re.search(r'(^|[\s>])h[12]$|title$', selector.split(',')[0].strip())
                out.append((p, ('var(--v2-paper)' if title else COLOR[val]) + imp))
        elif p.startswith('border') and not p.endswith('radius'):
            new = COLOR_RE.sub(lambda m: BORDER.get(norm(m.group(0)), m.group(0)), v.replace('!important', '').strip().lower())
            if new != v.replace('!important', '').strip().lower():
                out.append((p, new + imp))
        elif p == 'box-shadow':
            parts = val.split(',')
            if 'inset' not in val and all(re.search(r'(rgba\(0,0,0|#000)', s) for s in parts):
                nums = re.findall(r'-?\d*\.?\d+(?:px)?', re.sub(r'(rgba?\([^)]*\)|#[0-9a-f]+)', '', parts[0]))
                if len(nums) >= 3 and nums[2] not in ('0', '0px'):
                    out.append((p, 'none' + imp))
    if keyline and not pseudo and not ({'box-shadow', 'border'} & names) and not any(n.startswith('border-') and not n.endswith('radius') for n in names):
        out.append(('box-shadow', 'inset 0 0 0 1.5px var(--v2-line)'))
    return out


def scope(selector):
    out = []
    for s in selector.split(','):
        s = s.strip()
        if not s or s.startswith(('html', ':root', '@')):
            continue
        if s.startswith('body'):
            out.append('body.site-v2' + s[4:])
        elif s.startswith(BODY_CLASSES):
            out.append('.site-v2' + s)
        else:
            out.append('.site-v2 ' + s)
    return ',\n'.join(out)


def build():
    chunks = ['// GENERATED by bin/site-v2-legacy-map.py: do not edit by hand (see the header of that tool).\n'
              '// v1 palette + radii of the listed partials remapped to the v2 tokens; every selector is scoped to .site-v2.\n']
    total = 0
    for name in PARTIALS:
        rules = parse(compile_partial(name))
        lines, open_media = [], None
        for media, sel, decls in rules:
            mapped = remap(decls, sel)
            scoped = scope(sel)
            if not mapped or not scoped:
                continue
            key = ' and '.join(m[len('@media'):].strip() for m in media) if media else None
            if key != open_media:
                if open_media is not None:
                    lines.append('}')
                if key is not None:
                    lines.append('@media ' + key + ' {')
                open_media = key
            pad = '    ' if key else ''
            lines.append(pad + scoped.replace('\n', '\n' + pad) + ' {')
            lines += ['%s    %s: %s;' % (pad, p, v) for p, v in mapped]
            lines.append(pad + '}')
            total += 1
        if open_media is not None:
            lines.append('}')
        if lines:
            chunks.append('\n// ---- ' + name + '\n' + '\n'.join(lines) + '\n')
    return ''.join(chunks), total


def main():
    text, total = build()
    if '--check' in sys.argv:
        same = os.path.exists(OUT) and open(OUT).read() == text
        print('legacy map: %d rules, %s' % (total, 'up to date' if same else 'OUT OF DATE (run without --check)'))
        sys.exit(0 if same else 1)
    with open(OUT, 'w') as f:
        f.write(text)
    print('legacy map: %d rules -> %s' % (total, os.path.relpath(OUT, ROOT)))


if __name__ == '__main__':
    main()
