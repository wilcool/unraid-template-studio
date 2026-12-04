#!/usr/bin/env python3
"""
Generate the plugin icon shipped as

    plugin/source/usr/local/emhttp/plugins/template-studio/images/template-studio.png

Unraid's plugin manager looks for `plugins/<name>/images/<icon>` when the .plg
declares `icon="template-studio.png"`; without it the row falls back to the
generic puzzle piece (webGui/images/plg.png). This script exists so the icon is
reproducible without a design tool: no GD, no PIL, just a hand-rolled PNG.

Drawn at 4x and box-filtered down, so edges stay clean at 32 px where the list
renders it. Alpha is kept: the tile is opaque, the sheet and gear are white.
"""

import math
import struct
import zlib
from pathlib import Path

SIZE = 128      # final edge length
SS = 4          # supersampling factor
W = SIZE * SS

BLUE_TOP = (0x2E, 0x82, 0xD6)
BLUE_BOTTOM = (0x1E, 0x5C, 0xA8)
WHITE = (0xFF, 0xFF, 0xFF)
FOLD = (0xC9, 0xDF, 0xF6)
LINE = (0x2F, 0x7F, 0xD1)


def rounded_rect(px, x0, y0, x1, y1, radius, colour):
    """Fill an axis-aligned rounded rectangle, honouring the supersampling."""
    for y in range(max(0, int(y0)), min(W, int(y1))):
        for x in range(max(0, int(x0)), min(W, int(x1))):
            dx = max(x0 + radius - x, 0, x - (x1 - radius))
            dy = max(y0 + radius - y, 0, y - (y1 - radius))
            if dx * dx + dy * dy <= radius * radius:
                px[y][x] = colour


def rounded_bar(px, x0, y0, x1, y1, colour):
    rounded_rect(px, x0, y0, x1, y1, min((y1 - y0) / 2.0, (x1 - x0) / 2.0), colour)


def gear(px, cx, cy, r_outer, r_body, r_hole, teeth, colour):
    for y in range(int(cy - r_outer) - 2, int(cy + r_outer) + 2):
        for x in range(int(cx - r_outer) - 2, int(cx + r_outer) + 2):
            dx, dy = x - cx, y - cy
            dist = math.hypot(dx, dy)
            if dist > r_outer + 1:
                continue
            angle = math.atan2(dy, dx) + math.pi
            # Eight teeth: a wide plateau then a gap, twice per tooth pitch.
            phase = (angle % (2 * math.pi / teeth)) / (2 * math.pi / teeth)
            outer = r_outer if 0.14 < phase < 0.46 else r_body
            if r_hole <= dist <= outer and 0 <= x < W and 0 <= y < W:
                px[y][x] = colour


def triangle(px, p0, p1, p2, colour):
    (x0, y0), (x1, y1), (x2, y2) = p0, p1, p2
    area = (x1 - x0) * (y2 - y0) - (x2 - x0) * (y1 - y0)
    for y in range(int(min(y0, y1, y2)), int(max(y0, y1, y2)) + 1):
        for x in range(int(min(x0, x1, x2)), int(max(x0, x1, x2)) + 1):
            s = ((x1 - x0) * (y - y0) - (x - x0) * (y1 - y0)) / area
            t = ((x - x0) * (y2 - y0) - (x2 - x0) * (y - y0)) / area
            if s >= 0 and t >= 0 and s + t <= 1 and 0 <= y < W and 0 <= x < W:
                px[y][x] = colour


def build():
    px = [[(0, 0, 0, 0) for _ in range(W)] for _ in range(W)]

    # Tile with a vertical gradient, inset 6/128 so it breathes in a list row.
    pad = 6 * SS
    radius = 26 * SS
    for y in range(pad, W - pad):
        f = (y - pad) / float(W - 2 * pad)
        colour = tuple(int(BLUE_TOP[i] + (BLUE_BOTTOM[i] - BLUE_TOP[i]) * f) for i in range(3)) + (255,)
        for x in range(pad, W - pad):
            dx = max(pad + radius - x, 0, x - (W - pad - radius))
            dy = max(pad + radius - y, 0, y - (W - pad - radius))
            if dx * dx + dy * dy <= radius * radius:
                px[y][x] = colour

    # The sheet.
    sx0, sy0, sx1, sy1 = 32 * SS, 24 * SS, 94 * SS, 104 * SS
    rounded_rect(px, sx0, sy0, sx1, sy1, 8 * SS, WHITE + (255,))

    # Folded corner: light blue triangle over the sheet's top-right.
    fold = 22 * SS
    triangle(px, (sx1 - fold, sy0), (sx1, sy0 + fold), (sx1 - fold, sy0 + fold), FOLD + (255,))

    # Field rows. Two, not three: the gear badge sits where a third would run,
    # and at 32 px the overlap turned into one white smear.
    for i, width in enumerate((56, 44)):
        top = (44 + i * 22) * SS
        rounded_bar(px, 42 * SS, top, (42 + width) * SS, top + 10 * SS,
                    LINE + (170,))

    # Gear badge, bottom-right, overlapping the sheet's corner.
    gear(px, 92 * SS, 94 * SS, 21 * SS, 16 * SS, 7 * SS, 8, WHITE + (255,))
    # A blue core so the teeth read as a ring rather than a blob at 32 px.
    for y in range(94 * SS - 7 * SS, 94 * SS + 7 * SS):
        for x in range(92 * SS - 7 * SS, 92 * SS + 7 * SS):
            if math.hypot(x - 92 * SS, y - 94 * SS) <= 7 * SS:
                px[y][x] = tuple(int(c) for c in BLUE_BOTTOM) + (255,)

    return downsample(px)


def downsample(px):
    out = []
    for y in range(SIZE):
        row = []
        for x in range(SIZE):
            r = g = b = a = 0
            for dy in range(SS):
                for dx in range(SS):
                    sr, sg, sb, sa = px[y * SS + dy][x * SS + dx]
                    # Premultiply so transparent pixels do not darken the edge.
                    r += sr * sa
                    g += sg * sa
                    b += sb * sa
                    a += sa
            n = SS * SS
            if a == 0:
                row.append((0, 0, 0, 0))
            else:
                row.append((r // a, g // a, b // a, a // n))
        out.append(row)
    return out


def write_png(path, rows):
    raw = bytearray()
    for row in rows:
        raw.append(0)  # filter type 0
        for r, g, b, a in row:
            raw += bytes((r, g, b, a))

    def chunk(tag, data):
        return (struct.pack('>I', len(data)) + tag + data
                + struct.pack('>I', zlib.crc32(tag + data) & 0xFFFFFFFF))

    png = b'\x89PNG\r\n\x1a\n'
    png += chunk(b'IHDR', struct.pack('>IIBBBBB', SIZE, SIZE, 8, 6, 0, 0, 0))
    png += chunk(b'IDAT', zlib.compress(bytes(raw), 9))
    png += chunk(b'IEND', b'')
    Path(path).parent.mkdir(parents=True, exist_ok=True)
    Path(path).write_bytes(png)
    print('wrote', path, len(png), 'bytes')


if __name__ == '__main__':
    root = Path(__file__).resolve().parent
    write_png(root / 'source/usr/local/emhttp/plugins/template-studio/images/template-studio.png', build())
