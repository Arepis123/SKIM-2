/**
 * Phosphor CRT 404 — vanilla JS port of the 21st.dev "phosphor-crt-404" React component (@kedhareswer).
 *
 * Usage: <x-crt-404 /> (resources/views/components/crt-404.blade.php), styled by .crt in app.css. The phosphor
 * colour is its --crt-ink; the five tones all come from it.
 *
 * The picture is a small grid (150 rows, more columns on wide screens; about 200 columns, more rows on tall ones)
 * built into a tone buffer, put on a small canvas, scaled up and masked by round dots. The small canvas is also the
 * bloom. Runs at 30 fps, stops while hidden or off screen, and is a still frame with prefers-reduced-motion.
 */

const COLS = 200;
const ROWS = 150;
const RETUNE_SECONDS = 0.62;
const BOOT_SECONDS = 0.9;
const OSD_SECONDS = 2.4;

// 5 × 7 bitmap font. Each number is one row; bit 4 is the leftmost pixel.
const FONT = {
    A: [0x0e, 0x11, 0x11, 0x1f, 0x11, 0x11, 0x11],
    B: [0x1e, 0x11, 0x11, 0x1e, 0x11, 0x11, 0x1e],
    C: [0x0e, 0x11, 0x10, 0x10, 0x10, 0x11, 0x0e],
    D: [0x1c, 0x12, 0x11, 0x11, 0x11, 0x12, 0x1c],
    E: [0x1f, 0x10, 0x10, 0x1e, 0x10, 0x10, 0x1f],
    F: [0x1f, 0x10, 0x10, 0x1e, 0x10, 0x10, 0x10],
    G: [0x0e, 0x11, 0x10, 0x17, 0x11, 0x11, 0x0f],
    H: [0x11, 0x11, 0x11, 0x1f, 0x11, 0x11, 0x11],
    I: [0x0e, 0x04, 0x04, 0x04, 0x04, 0x04, 0x0e],
    J: [0x07, 0x02, 0x02, 0x02, 0x02, 0x12, 0x0c],
    K: [0x11, 0x12, 0x14, 0x18, 0x14, 0x12, 0x11],
    L: [0x10, 0x10, 0x10, 0x10, 0x10, 0x10, 0x1f],
    M: [0x11, 0x1b, 0x15, 0x15, 0x11, 0x11, 0x11],
    N: [0x11, 0x11, 0x19, 0x15, 0x13, 0x11, 0x11],
    O: [0x0e, 0x11, 0x11, 0x11, 0x11, 0x11, 0x0e],
    P: [0x1e, 0x11, 0x11, 0x1e, 0x10, 0x10, 0x10],
    Q: [0x0e, 0x11, 0x11, 0x11, 0x15, 0x12, 0x0d],
    R: [0x1e, 0x11, 0x11, 0x1e, 0x14, 0x12, 0x11],
    S: [0x0f, 0x10, 0x10, 0x0e, 0x01, 0x01, 0x1e],
    T: [0x1f, 0x04, 0x04, 0x04, 0x04, 0x04, 0x04],
    U: [0x11, 0x11, 0x11, 0x11, 0x11, 0x11, 0x0e],
    V: [0x11, 0x11, 0x11, 0x11, 0x11, 0x0a, 0x04],
    W: [0x11, 0x11, 0x11, 0x15, 0x15, 0x15, 0x0a],
    X: [0x11, 0x11, 0x0a, 0x04, 0x0a, 0x11, 0x11],
    Y: [0x11, 0x11, 0x11, 0x0a, 0x04, 0x04, 0x04],
    Z: [0x1f, 0x01, 0x02, 0x04, 0x08, 0x10, 0x1f],
    0: [0x0e, 0x11, 0x13, 0x15, 0x19, 0x11, 0x0e],
    1: [0x04, 0x0c, 0x04, 0x04, 0x04, 0x04, 0x0e],
    2: [0x0e, 0x11, 0x01, 0x02, 0x04, 0x08, 0x1f],
    3: [0x1f, 0x02, 0x04, 0x02, 0x01, 0x11, 0x0e],
    4: [0x02, 0x06, 0x0a, 0x12, 0x1f, 0x02, 0x02],
    5: [0x1f, 0x10, 0x1e, 0x01, 0x01, 0x11, 0x0e],
    6: [0x06, 0x08, 0x10, 0x1e, 0x11, 0x11, 0x0e],
    7: [0x1f, 0x01, 0x02, 0x04, 0x08, 0x08, 0x08],
    8: [0x0e, 0x11, 0x11, 0x0e, 0x11, 0x11, 0x0e],
    9: [0x0e, 0x11, 0x11, 0x0f, 0x01, 0x02, 0x0c],
    ' ': [0, 0, 0, 0, 0, 0, 0],
    '!': [0x04, 0x04, 0x04, 0x04, 0x04, 0x00, 0x04],
    '?': [0x0e, 0x11, 0x01, 0x02, 0x04, 0x00, 0x04],
    '.': [0x00, 0x00, 0x00, 0x00, 0x00, 0x0c, 0x0c],
    ',': [0x00, 0x00, 0x00, 0x00, 0x0c, 0x04, 0x08],
    "'": [0x04, 0x04, 0x08, 0x00, 0x00, 0x00, 0x00],
    '-': [0x00, 0x00, 0x00, 0x1f, 0x00, 0x00, 0x00],
    ':': [0x00, 0x0c, 0x0c, 0x00, 0x0c, 0x0c, 0x00],
    '/': [0x01, 0x01, 0x02, 0x04, 0x08, 0x10, 0x10],
    '&': [0x0c, 0x12, 0x14, 0x08, 0x15, 0x12, 0x0d],
    '(': [0x02, 0x04, 0x08, 0x08, 0x08, 0x04, 0x02],
    ')': [0x08, 0x04, 0x02, 0x02, 0x02, 0x04, 0x08],
};

// Thick 7 × 9 digits for the big code: two-pixel strokes read as chunky blocks once scaled.
const BIG = {
    0: ['0111110', '1111111', '1100011', '1100011', '1100011', '1100011', '1100011', '1111111', '0111110'],
    1: ['0001100', '0011100', '0111100', '0001100', '0001100', '0001100', '0001100', '0111111', '0111111'],
    2: ['0111110', '1111111', '1100011', '0000111', '0011110', '0111100', '1110000', '1111111', '1111111'],
    3: ['1111110', '1111111', '0000011', '0011110', '0011110', '0000011', '0000011', '1111111', '1111110'],
    4: ['0001110', '0011110', '0110110', '1100110', '1111111', '1111111', '0000110', '0000110', '0000110'],
    5: ['1111111', '1111111', '1100000', '1111110', '1111111', '0000011', '0000011', '1111111', '1111110'],
    6: ['0111110', '1111110', '1100000', '1111110', '1111111', '1100011', '1100011', '1111111', '0111110'],
    7: ['1111111', '1111111', '0000011', '0000110', '0001100', '0011000', '0011000', '0011000', '0011000'],
    8: ['0111110', '1111111', '1100011', '1111111', '0111110', '1100011', '1100011', '1111111', '0111110'],
    9: ['0111110', '1111111', '1100011', '1100011', '1111111', '0111111', '0000011', '0111111', '0111110'],
};

const NOTE = ['000110', '000111', '000101', '000100', '000100', '011100', '111100', '111100', '011000'];
const NOTES = ['00111111', '00111111', '00100001', '00100001', '00100001', '01100011', '11100111', '11000110'];
const CLEF = [
    '001100', '010010', '010010', '010100', '001000', '011000', '101100',
    '100110', '100101', '010101', '001110', '000100', '001100',
];
const HEART = ['011000110', '111101111', '111111111', '111111111', '011111110', '001111100', '000111000', '000010000'];
const HEART_SMALL = ['0110110', '1111111', '1111111', '0111110', '0011100', '0001000'];
const ARROW_R = ['100', '110', '111', '110', '100'];
const ARROW_L = ['001', '011', '111', '011', '001'];
const BAYER = [0, 8, 2, 10, 12, 4, 14, 6, 3, 11, 1, 9, 15, 7, 13, 5];

const LABEL_Y = 120;
const MOUNTAIN_TOP = 98;
const MOUNTAIN_BASE = 148;

// [x, y, r] for the left bank, x from the centre. Mirrored for the right bank, and repeated outward on wide screens.
const CLOUDS = [
    [-96, 144, 7], [-87, 139, 7.5], [-78, 142, 6], [-70, 145, 7], [-59, 147, 6], [-49, 149, 5],
    [-37, 148, 4], [-29, 144, 5], [-21, 146, 4], [-13, 149, 4],
];

function mulberry32(seed) {
    let a = seed >>> 0;
    return () => {
        a = (a + 0x6d2b79f5) >>> 0;
        let t = a;
        t = Math.imul(t ^ (t >>> 15), t | 1);
        t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
}

// Across, down (0–1 each) and phase.
const STARS = (() => {
    const random = mulberry32(404);
    return Array.from({ length: 90 }, () => [random(), random(), random() * 6.28]);
})();

// The grid being drawn: composeScene sets it from the layout.
const grid = { w: COLS, h: ROWS };

/** Grid columns and rows for a screen of this size. */
function gridSize(width, height) {
    const aspect = width / height;
    if (aspect >= COLS / ROWS) return [Math.min(420, Math.round(ROWS * aspect)), ROWS];
    const cols = Math.max(176, Math.min(COLS, Math.round(ROWS * aspect * 1.5)));
    return [cols, Math.min(560, Math.round(cols / aspect))];
}

/** How many message characters fit between the hearts on a grid this wide. */
const messageChars = (cols) => Math.max(8, Math.min(24, Math.floor((cols - 36) / 6)));

/** Upper case, without what the font can't draw, cut to `max` characters. */
function normalizeText(text, max) {
    const drawable = [...String(text || '').toUpperCase()].map((char) => (FONT[char] ? char : ' ')).join('');
    return drawable.replace(/\s+/g, ' ').trim().slice(0, max).trim();
}

const textWidth = (text) => (text.length ? text.length * 6 - 1 : 0);

/** A brightness (0–4) dithered down to a whole tone. */
function ditherTone(value, x, y) {
    const threshold = (BAYER[(y & 3) * 4 + (x & 3)] + 0.5) / 16;
    return Math.max(0, Math.min(4, Math.floor(value + threshold)));
}

const mix = (a, b, t) => a.map((value, i) => Math.round(value + (b[i] - value) * t));

/** Five phosphor tones: 0 is an unlit dot, still faintly visible as on a real tube; 4 runs hot toward white. */
function toneRamp(ink) {
    const dark = [13, 6, 8];
    return [mix(dark, ink, 0.075), mix(dark, ink, 0.3), mix(dark, ink, 0.56), mix(dark, ink, 0.84), mix(ink, [255, 255, 255], 0.28)];
}

/**
 * Where everything sits on a grid. The pyramid widens to fit its label. `dy` moves the upper group (eyebrow, code,
 * message) down, `by` the ground (pyramid, palms, clouds), which stays on the bottom edge.
 */
function layoutScene(label, cols, rows) {
    const cx = Math.round(cols / 2);
    const by = Math.max(0, rows - ROWS);
    const w = textWidth(label);
    const baseW = Math.min(cols - 4, Math.max(150, w + 60));
    const frac = (LABEL_Y + 3 - MOUNTAIN_TOP) / (MOUNTAIN_BASE - MOUNTAIN_TOP);
    const topW = Math.max(30, Math.min(baseW - 20, Math.ceil((w + 18 - baseW * frac) / (1 - frac))));
    return {
        cols,
        rows,
        cx,
        dy: Math.round(by * 0.5),
        by,
        mountain: { topY: MOUNTAIN_TOP + by, baseY: MOUNTAIN_BASE + by, topW, baseW },
        label: { x: Math.round(cx - w / 2), y: LABEL_Y + by, w, text: label },
        hit: { x: Math.round(cx - baseW / 2), y: MOUNTAIN_TOP + by - 2, w: baseW, h: ROWS - MOUNTAIN_TOP + 2 },
    };
}

function plot(buf, x, y, tone) {
    x = Math.round(x);
    y = Math.round(y);
    if (x < 0 || y < 0 || x >= grid.w || y >= grid.h) return;
    buf[y * grid.w + x] = tone;
}

function drawText(buf, text, x, y, tone) {
    for (let c = 0; c < text.length; c++) {
        const rows = FONT[text[c]] || FONT[' '];
        for (let r = 0; r < 7; r++) {
            for (let b = 0; b < 5; b++) if (rows[r] & (16 >> b)) plot(buf, x + c * 6 + b, y + r, tone);
        }
    }
}

function drawSprite(buf, rows, x, y, tone) {
    for (let r = 0; r < rows.length; r++) {
        for (let c = 0; c < rows[r].length; c++) if (rows[r][c] === '1') plot(buf, x + c, y + r, tone);
    }
}

function fillDisc(buf, cx, cy, r, tone) {
    for (let y = Math.floor(cy - r); y <= Math.ceil(cy + r); y++) {
        for (let x = Math.floor(cx - r); x <= Math.ceil(cx + r); x++) {
            if ((x - cx) * (x - cx) + (y - cy) * (y - cy) <= r * r + r * 0.6) plot(buf, x, y, tone);
        }
    }
}

/** A big glyph as rows of "0" and "1". Digits are thick; anything else falls back to the 5 × 7 font. */
function bigGlyph(char) {
    if (BIG[char]) return BIG[char];
    const rows = (FONT[char] || FONT[' ']).map((row) => `0${row.toString(2).padStart(5, '0')}0`);
    return ['0000000', ...rows, '0000000'];
}

/** Scale for the big code, so it never runs past 150 pixels. */
function codeScale(code) {
    for (let s = 4; s > 1; s--) if (code.length * 7 * s + (code.length - 1) * (s + 2) <= 150) return s;
    return 1;
}

function drawCode(buf, code, cx, y) {
    const s = codeScale(code);
    const gap = s + 2;
    const x0 = Math.round(cx - (code.length * 7 * s + (code.length - 1) * gap) / 2);
    const glyphs = [...code].map(bigGlyph);
    const at = (glyph, gx, gy) => glyph[gy]?.[gx] === '1';
    const eachBlock = (draw) => glyphs.forEach((glyph, i) => {
        for (let gy = 0; gy < 9; gy++) {
            for (let gx = 0; gx < 7; gx++) if (at(glyph, gx, gy)) draw(glyph, gx, gy, x0 + i * (7 * s + gap) + gx * s, y + gy * s);
        }
    });

    // Extrusion first, back to front: a striped side that falls down and right.
    const depth = s + 2;
    for (let d = depth; d >= 1; d--) {
        const tone = d !== depth && d % 2 ? 2 : 1;
        const ox = Math.ceil(d * 0.5);
        eachBlock((glyph, gx, gy, px, py) => {
            for (let sy = 0; sy < s; sy++) for (let sx = 0; sx < s; sx++) plot(buf, px + sx + ox, py + sy + d, tone);
        });
    }

    // The face: bright, with a hot edge along the top and the outer left, not inside a counter.
    eachBlock((glyph, gx, gy, px, py) => {
        const topEdge = !at(glyph, gx, gy - 1);
        const leftEdge = !glyph[gy].slice(0, gx).includes('1');
        for (let sy = 0; sy < s; sy++) {
            for (let sx = 0; sx < s; sx++) plot(buf, px + sx, py + sy, (topEdge && sy === 0) || (leftEdge && sx === 0) ? 4 : 3);
        }
    });
}

function drawMountain(buf, layout, hover, ox, oy) {
    const { topY, baseY, topW, baseW } = layout.mountain;
    for (let y = topY; y <= baseY + 2; y++) {
        const f = Math.min(1, (y - topY) / (baseY - topY));
        const half = (topW + (baseW - topW) * f) / 2;
        const left = layout.cx - half;
        for (let x = Math.floor(left); x <= Math.ceil(layout.cx + half); x++) {
            // Lit from the upper left; the right side falls into shade.
            const u = (x - left) / (half * 2);
            const value = y === topY || u < 0.035 ? 4 : 2.95 - 1.45 * u + 0.4 * (1 - f) + hover * 1.15;
            plot(buf, x + ox, y + oy, ditherTone(value, x, y));
        }
    }
    drawText(buf, layout.label.text, layout.label.x + ox, layout.label.y + oy, 0);
}

function drawPalm(buf, bx, by, h, dir, sway) {
    const tx = bx + dir * h * 0.3;
    const ty = by - h;
    const cx = bx + dir * h * 0.02;
    const cy = by - h * 0.55;
    const steps = Math.ceil(h * 1.6);
    for (let i = 0; i <= steps; i++) {
        const t = i / steps;
        const x = (1 - t) * (1 - t) * bx + 2 * (1 - t) * t * cx + t * t * tx;
        const y = (1 - t) * (1 - t) * by + 2 * (1 - t) * t * cy + t * t * ty;
        const w = Math.round(4 - t * 2);
        const ring = Math.round(y) % 3 === 0;
        for (let k = 0; k < w; k++) {
            const edge = dir > 0 ? k === 0 : k === w - 1;
            plot(buf, x + k - w / 2, y, ring ? 1 : edge ? 4 : k === w - 1 || k === 0 ? 2 : 3);
        }
    }

    const fronds = [[-172, 1], [-140, 0.92], [-104, 0.62], [-62, 0.95], [-22, 1], [18, 0.78], [196, 0.8]];
    fronds.forEach(([angle, length], f) => {
        const a = ((dir > 0 ? angle : 180 - angle) * Math.PI) / 180;
        const l = h * 0.55 * length;
        const n = Math.ceil(l * 1.4);
        const wobble = Math.sin(sway + f * 0.9);
        const side = Math.cos(a) >= 0 ? 1 : -1;
        for (let k = 0; k <= n; k++) {
            const t = k / n;
            const x = tx + Math.cos(a) * l * t + wobble * t * t * 1.6;
            const y = ty + Math.sin(a) * l * t + l * t * t * 0.5 + Math.cos(sway + f) * t * t * 0.8;
            plot(buf, x, y, t < 0.55 ? 4 : 3);
            if (t < 0.8) plot(buf, x, y + 1, 3);
            if (k % 2 === 0 && t > 0.12 && t < 0.97) {
                const leaf = Math.round((1 - t) * 3 + 1);
                for (let j = 1; j <= leaf; j++) plot(buf, x - side * j * 0.5, y + 1 + j, 2);
            }
        }
    });
    fillDisc(buf, tx - 1.5, ty + 2.5, 1.2, 2);
    fillDisc(buf, tx + 1.5, ty + 2.5, 1.2, 2);
}

/** Palms by distance from the centre: [distance, height, lean], more of them outward on wide screens. */
function palmsFor(layout) {
    const palms = [[64, 46, 1], [81, 27, -1]];
    for (let k = 1, d = 127; layout.cx - d >= -6; k++, d += 46) palms.push([d, k % 2 ? 36 : 27, k % 2 ? 1 : -1]);
    return palms;
}

function drawClouds(buf, layout, drift, ox, oy) {
    // One in each bottom corner, so no shape of screen leaves a corner bare.
    const discs = [[-1 + drift[0], layout.rows - 3, 7], [layout.cols + drift[1], layout.rows - 4, 7.5]];
    for (let k = 0; layout.cx - 13 - k * 88 >= -10; k++) {
        CLOUDS.forEach(([x, y, r], i) => {
            const lift = k % 2 ? (i % 3) - 1 : 0;
            discs.push([layout.cx + x - k * 88 + drift[i % 3], y + layout.by + lift, r]);
            discs.push([layout.cx - x + k * 88 - drift[(i + 2) % 3], y + layout.by + (i % 2) - lift, r]);
        });
    }
    for (const [x, y, r] of discs) fillDisc(buf, x + ox + 1, y + oy + 1, r, 2);
    for (const [x, y, r] of discs) fillDisc(buf, x + ox, y + oy, r - 0.6, 3);
    for (const [x, y, r] of discs) fillDisc(buf, x + ox - 0.8, y + oy - 0.8, r - 1.9, 4);
}

/** A striped sun rising behind the pyramid, for tall screens with sky to spare. */
function drawSun(buf, cx, cy, r, t) {
    for (let y = Math.floor(cy - r); y <= cy; y++) {
        const f = (y - (cy - r)) / r;
        if (f > 0.42 && (((y - t * 3) % 8) + 8) % 8 < (f - 0.42) * 7) continue;
        const half = Math.sqrt(Math.max(0, r * r - (cy - y) * (cy - y)));
        for (let x = Math.round(cx - half); x <= Math.round(cx + half); x++) plot(buf, x, y, ditherTone(3.5 - f * 1.3, x, y));
    }
}

/** Paints one frame of the picture into `buf` (one tone, 0–4, per grid pixel). */
function composeScene(buf, scene, layout) {
    grid.w = layout.cols;
    grid.h = layout.rows;
    buf.fill(0);
    const { t } = scene;
    // Layers shift by whole pixels, each by its own amount, as the pointer moves.
    const shift = (k, down = 0) => [Math.round(scene.px * k), Math.round(scene.py * k * 0.5) + down];

    // Sky sparkles, kept off the code.
    {
        const [ox, oy] = shift(0.6);
        const skyRows = layout.mountain.topY - 4;
        for (const [u, v, phase] of STARS.slice(0, Math.round((layout.cols * skyRows) / 840))) {
            const x = Math.round(4 + u * (layout.cols - 8));
            const y = Math.round(3 + v * (skyRows - 3));
            if (Math.abs(x - layout.cx) < 84 && y > layout.dy + 8 && y < layout.dy + 92) continue;
            const twinkle = Math.sin(t * 1.7 + phase * 3);
            if (twinkle > 0.72) {
                plot(buf, x + ox, y + oy, 4);
                for (const [dx, dy] of [[1, 0], [-1, 0], [0, 1], [0, -1]]) plot(buf, x + ox + dx, y + oy + dy, 2);
            } else {
                plot(buf, x + ox, y + oy, twinkle > 0 ? 2 : 1);
            }
        }
    }

    // Eyebrow between double rules.
    if (scene.eyebrow) {
        const [ox, oy] = shift(2, layout.dy);
        const w = textWidth(scene.eyebrow);
        const x = Math.round(layout.cx - w / 2) + ox;
        drawText(buf, scene.eyebrow, x, 12 + oy, 4);
        for (let i = 0; i < 11; i++) {
            for (const rule of [14, 16]) {
                plot(buf, x - 5 - i, rule + oy, 3);
                plot(buf, x + w + 4 + i, rule + oy, 3);
            }
        }
    }

    // Music notes, bobbing in a loose ring around the code.
    {
        const [ox, oy] = shift(3.2, layout.dy);
        const notes = [[CLEF, -60, 25], [NOTE, -78, 46], [NOTES, -68, 63], [NOTE, 64, 24], [NOTES, 68, 43], [CLEF, 56, 58]];
        notes.forEach(([sprite, x, y], i) => {
            const bob = Math.round(Math.sin(t * 2.1 + i * 1.3) * 1.6);
            drawSprite(buf, sprite, layout.cx + x + ox, y + oy + bob, Math.sin(t * 1.3 + i * 2.1) > 0.55 ? 4 : 3);
        });
    }

    {
        const [ox, oy] = shift(2.5, layout.dy);
        drawCode(buf, scene.code, layout.cx + ox, 27 + oy);
    }

    // Message between two beating hearts.
    if (scene.message) {
        const [ox, oy] = shift(1.6, layout.dy);
        const w = textWidth(scene.message);
        const x = Math.round(layout.cx - w / 2) + ox;
        const y = 81 + oy;
        drawText(buf, scene.message, x, y, 4);
        const heart = (t * 1.25) % 1 < 0.18 ? HEART : HEART_SMALL;
        const heartY = y + 3 - Math.floor(heart.length / 2);
        drawSprite(buf, heart, x - 10 - Math.ceil(heart[0].length / 2), heartY, 4);
        drawSprite(buf, heart, x + w + 10 - Math.floor(heart[0].length / 2), heartY, 4);
    }

    // On tall screens, a sun fills the sky between the message and the pyramid.
    const room = layout.mountain.topY - (layout.dy + 92);
    if (room >= 34) {
        const [ox, oy] = shift(0.8);
        drawSun(buf, layout.cx + ox, layout.mountain.topY + 8 + oy, Math.min(layout.cols * 0.34, room + 4), t);
    }

    // The pyramid: the link home.
    {
        const [ox, oy] = shift(1);
        drawMountain(buf, layout, scene.hover, ox, oy);
        if (scene.hover > 0.5 && (t * 2.4) % 1 < 0.62) {
            drawSprite(buf, ARROW_R, layout.label.x - 7 + ox, layout.label.y + 1 + oy, 0);
            drawSprite(buf, ARROW_L, layout.label.x + layout.label.w + 4 + ox, layout.label.y + 1 + oy, 0);
        }
    }

    {
        const [ox, oy] = shift(2.2);
        palmsFor(layout).forEach(([distance, h, lean], i) => {
            const base = layout.rows - (h > 40 ? 1 : 0) + oy;
            drawPalm(buf, layout.cx - distance + ox, base, h, lean, t * 0.9 + i * 1.7);
            drawPalm(buf, layout.cx + distance + ox, base, h, -lean, t * 0.9 + i * 1.7 + 0.8);
        });
    }

    // Cloud banks drift a little in front of everything.
    {
        const [ox, oy] = shift(3.6);
        drawClouds(buf, layout, [0, 1, 2].map((i) => Math.round(Math.sin(t * 0.32 + i * 2) * 2)), ox, oy);
    }

    // Channel number, top left, as a set shows it after you press CH.
    if (scene.osd) {
        drawText(buf, scene.osd, 6, 5, 4);
        for (let i = 0; i < textWidth(scene.osd); i++) plot(buf, 6 + i, 13, 2);
    }
}

/** The signal between the picture and the tube: 0 copies `src`; toward 1 it rolls, tears rows and buries it in snow. */
function applySignal(src, dst, strength, t, seed, cols, rows) {
    if (strength <= 0) {
        dst.set(src);
        return;
    }
    const random = mulberry32(seed);
    const roll = Math.round(strength * strength * rows * 0.35);
    for (let y = 0; y < rows; y++) {
        let tear = Math.round(Math.sin(y * 0.21 + t * 37) * strength * 7);
        if (random() < strength * 0.14) tear += Math.round((random() - 0.5) * 34 * strength);
        const sy = (y + roll) % rows;
        const bar = Math.abs(((t * 3) % 1) * rows - y) < 3 && strength > 0.3;
        for (let x = 0; x < cols; x++) {
            let value = src[sy * cols + ((((x - tear) % cols) + cols) % cols)];
            if (random() < strength * 0.85) {
                const r = random();
                value = r < 0.45 ? 0 : r < 0.7 ? 1 : r < 0.86 ? 2 : r < 0.95 ? 3 : 4;
            }
            dst[y * cols + x] = bar && value < 4 ? value + 1 : value;
        }
    }
}

/** The channel change: a fast hit of static that settles. `e` is 0–1 of its duration. */
function staticEnvelope(e) {
    if (e < 0 || e >= 1) return 0;
    return e < 0.15 ? e / 0.15 : Math.pow(1 - (e - 0.15) / 0.85, 1.5);
}

const channelLabel = (channel) => `CH ${String(channel % 100).padStart(2, '0')}`;

let audio = null;

/** A short burst of tube noise. Only ever called from a click, so it never plays by itself. */
function playStatic(kind, volume) {
    try {
        audio ??= new AudioContext();
        if (audio.state === 'suspended') void audio.resume();
        const now = audio.currentTime;
        const duration = kind === 'tune' ? 0.42 : 0.22;
        const buffer = audio.createBuffer(1, Math.ceil(audio.sampleRate * duration), audio.sampleRate);
        const data = buffer.getChannelData(0);
        for (let i = 0; i < data.length; i++) data[i] = Math.random() * 2 - 1;
        const noise = audio.createBufferSource();
        noise.buffer = buffer;
        const filter = audio.createBiquadFilter();
        filter.type = kind === 'off' ? 'lowpass' : 'bandpass';
        filter.frequency.value = kind === 'off' ? 900 : 2600;
        filter.Q.value = 0.7;
        const gain = audio.createGain();
        gain.gain.setValueAtTime(0, now);
        gain.gain.linearRampToValueAtTime(volume, now + 0.012);
        gain.gain.exponentialRampToValueAtTime(0.0001, now + duration);
        noise.connect(filter).connect(gain).connect(audio.destination);
        noise.start(now);
        noise.stop(now + duration);
        if (kind !== 'tune') {
            const tone = audio.createOscillator();
            const toneGain = audio.createGain();
            tone.frequency.setValueAtTime(kind === 'off' ? 140 : 70, now);
            tone.frequency.exponentialRampToValueAtTime(kind === 'off' ? 38 : 160, now + 0.2);
            toneGain.gain.setValueAtTime(volume * 0.9, now);
            toneGain.gain.exponentialRampToValueAtTime(0.0001, now + 0.24);
            tone.connect(toneGain).connect(audio.destination);
            tone.start(now);
            tone.stop(now + 0.26);
        }
    } catch {
        // No sound is fine.
    }
}

class Screen {
    motion = matchMedia('(prefers-reduced-motion: reduce)');
    stops = [];
    visible = true;
    power = true;
    message = 0;
    channel = 4;
    cols = 0;
    rows = 0;
    frame = 0;
    last = 0;
    count = 0;
    hover = 0;
    hoverGoal = 0;
    pointer = { x: 0, y: 0, goalX: 0, goalY: 0 };
    retuneAt = -1;
    swapped = true;
    offAt = -1;

    constructor(host) {
        const find = (name) => host.querySelector(`.crt-${name}`);
        this.host = host;
        this.parts = {
            picture: find('picture'), fit: find('fit'), dots: find('dots'), bloom: find('bloom'),
            link: find('link'), afterglow: find('afterglow'), led: find('led'), power: find('power'), status: find('status'),
        };
        this.dots = this.parts.dots.getContext('2d');
        this.bloom = this.parts.bloom.getContext('2d');
        this.mask = document.createElement('canvas');
        this.code = normalizeText(host.dataset.code, 5).replaceAll(' ', '') || '404';
        this.eyebrow = normalizeText(host.dataset.eyebrow, 24);
        this.label = normalizeText(host.dataset.homeLabel, 18) || 'HOME';
        this.messages = JSON.parse(host.dataset.messages);
        this.tones = toneRamp(getComputedStyle(host).getPropertyValue('--crt-ink').trim().split(/\s+/).map(Number));

        this.start = performance.now() / 1000;
        this.bootAt = this.start;
        this.osdUntil = this.start + OSD_SECONDS;
        this.showPower();
        this.announce(); // on Back, the page still has the last message shown
        this.resize();
        this.watch();
        this.frame = requestAnimationFrame(this.tick);
    }

    dispose() {
        cancelAnimationFrame(this.frame);
        for (const stop of this.stops) stop();
    }

    watch() {
        const { link, power } = this.parts;
        const resize = new ResizeObserver(() => this.resize());
        const seen = new IntersectionObserver((entries) => (this.visible = entries.at(-1).isIntersecting));
        resize.observe(this.host);
        seen.observe(this.host);
        const lit = (on) => () => (this.hoverGoal = on);
        const on = [
            [this.host, 'click', (event) => event.target.closest('a, button') || this.retune()],
            [this.host, 'pointermove', (event) => this.aim(event)],
            [this.host, 'pointerleave', () => Object.assign(this.pointer, { goalX: 0, goalY: 0 })],
            [power, 'click', () => this.togglePower()],
            [link, 'pointerenter', lit(1)],
            [link, 'pointerleave', lit(0)],
            [link, 'focus', lit(1)],
            [link, 'blur', lit(0)],
        ];
        for (const [target, type, run] of on) {
            target.addEventListener(type, run);
            this.stops.push(() => target.removeEventListener(type, run));
        }
        this.stops.push(() => [resize, seen].forEach((observer) => observer.disconnect()));
    }

    /** Fits the grid to the screen's shape and redraws the dot mask at device resolution, so the dots stay crisp. */
    resize() {
        const { width, height } = this.host.getBoundingClientRect();
        if (width < 4 || height < 4) return;
        const { fit, dots, bloom } = this.parts;
        const [cols, rows] = gridSize(width, height);
        if (cols !== this.cols || rows !== this.rows) {
            Object.assign(this, { cols, rows });
            Object.assign(bloom, { width: cols, height: rows });
            this.image = this.bloom.createImageData(cols, rows);
            this.scene = new Uint8Array(cols * rows);
            this.out = new Uint8Array(cols * rows);
            this.trail = new Float32Array(cols * rows);
            this.lines = this.messages.map((message) => normalizeText(message, messageChars(cols)));
            this.layout = layoutScene(this.label, cols, rows);
            this.placeLink();
        }

        const ratio = Math.min(window.devicePixelRatio || 1, 2);
        // The picture runs a hair past the glass, like overscan.
        const scale = Math.max(width / cols, height / rows) * 1.01;
        fit.style.width = `${cols * scale}px`;
        fit.style.height = `${rows * scale}px`;
        dots.width = this.mask.width = Math.max(cols, Math.round(cols * scale * ratio));
        dots.height = this.mask.height = Math.max(rows, Math.round(rows * scale * ratio));

        const mask = this.mask.getContext('2d');
        const cellW = dots.width / cols;
        const cellH = dots.height / rows;
        const radius = Math.min(cellW, cellH) * 0.45;
        mask.fillStyle = '#fff';
        mask.beginPath();
        for (let y = 0; y < rows; y++) {
            for (let x = 0; x < cols; x++) {
                if (cellW < 3) {
                    mask.rect(x * cellW, y * cellH, cellW * 0.7, cellH * 0.7);
                    continue;
                }
                mask.moveTo((x + 0.5) * cellW + radius, (y + 0.5) * cellH);
                mask.arc((x + 0.5) * cellW, (y + 0.5) * cellH, radius, 0, Math.PI * 2);
            }
        }
        mask.fill();
    }

    /** Lays the real link over the pyramid drawn on the canvas. */
    placeLink() {
        const { hit, mountain } = this.layout;
        const inset = 50 - (mountain.topW / hit.w) * 50;
        Object.assign(this.parts.link.style, {
            left: `${(hit.x / this.cols) * 100}%`,
            top: `${(hit.y / this.rows) * 100}%`,
            width: `${(hit.w / this.cols) * 100}%`,
            height: `${(hit.h / this.rows) * 100}%`,
            clipPath: `polygon(${inset}% 0, ${100 - inset}% 0, 100% 100%, 0 100%)`,
        });
    }

    /** The pointer leaves a phosphor trail, and shifts the layers. */
    aim(event) {
        const picture = this.parts.fit.getBoundingClientRect();
        // Switched off, the picture is scaled to a dot
        if (!this.power || picture.width < 1 || picture.height < 1) return;
        const gx = ((event.clientX - picture.left) / picture.width) * this.cols;
        const gy = ((event.clientY - picture.top) / picture.height) * this.rows;
        const reach = 6;
        for (let y = Math.max(0, Math.floor(gy - reach)); y <= Math.min(this.rows - 1, gy + reach); y++) {
            for (let x = Math.max(0, Math.floor(gx - reach)); x <= Math.min(this.cols - 1, gx + reach); x++) {
                const i = y * this.cols + x;
                this.trail[i] = Math.max(this.trail[i], 1 - Math.hypot(x - gx, y - gy) / reach);
            }
        }
        const glass = this.host.getBoundingClientRect();
        this.pointer.goalX = ((event.clientX - glass.left) / glass.width) * 2 - 1;
        this.pointer.goalY = ((event.clientY - glass.top) / glass.height) * 2 - 1;
    }

    /** Changes the channel: static, then the next message. */
    retune() {
        if (!this.power) return;
        const now = performance.now() / 1000;
        if (this.motion.matches) {
            this.nextMessage(now);
        } else {
            this.retuneAt = now;
            this.swapped = false;
        }
        const { led } = this.parts;
        led.classList.remove('is-busy');
        void led.offsetWidth; // starts the blink again
        led.classList.add('is-busy');
        playStatic('tune', 0.07);
    }

    nextMessage(now) {
        this.message = (this.message + 1) % this.messages.length;
        this.channel++;
        this.osdUntil = now + OSD_SECONDS;
        this.announce();
    }

    togglePower() {
        const now = performance.now() / 1000;
        this.power = !this.power;
        this.offAt = this.power ? -1 : now;
        if (this.power) {
            this.bootAt = now;
            this.osdUntil = now + OSD_SECONDS;
        }
        this.showPower();
        this.announce();
        playStatic(this.power ? 'on' : 'off', 0.08);
    }

    showPower() {
        this.host.dataset.power = this.power ? 'on' : 'off';
        this.parts.power.setAttribute('aria-label', this.power ? 'Turn the screen off' : 'Turn the screen on');
    }

    /** What screen readers hear in place of the picture. */
    announce() {
        this.parts.status.textContent = this.power ? this.messages[this.message] : 'Screen off';
    }

    tick = (ms) => {
        this.frame = requestAnimationFrame(this.tick);
        if (!this.visible || !this.layout || ms - this.last < 1000 / 30 - 2) return;
        const now = ms / 1000;
        if (!this.power && now - this.offAt > 0.7) return;
        this.last = ms;
        this.draw(now, this.motion.matches);
    };

    draw(now, still) {
        const { cols, rows, scene, out, trail, pointer } = this;
        const t = still ? 1.3 : now - this.start;
        this.count++;
        this.hover += (this.hoverGoal - this.hover) * (still ? 1 : 0.28);
        pointer.x += ((still ? 0 : pointer.goalX) - pointer.x) * 0.12;
        pointer.y += ((still ? 0 : pointer.goalY) - pointer.y) * 0.12;

        // The next message comes in under the thickest static.
        let strength = 0;
        if (this.retuneAt > 0) {
            const e = (now - this.retuneAt) / RETUNE_SECONDS;
            strength = staticEnvelope(e);
            if (!this.swapped && e >= 0.3) {
                this.swapped = true;
                this.nextMessage(now);
            }
            if (e >= 1) this.retuneAt = -1;
        }
        const boot = Math.min(1, (now - this.bootAt) / BOOT_SECONDS);
        strength = still ? 0 : Math.max(strength, (1 - boot) * (1 - boot) * 0.65);

        // The channel number blinks before it goes.
        const left = this.osdUntil - now;
        const osd = left > 0 && (left > 0.6 || still || (left * 4) % 1 > 0.35) ? channelLabel(this.channel) : '';
        composeScene(scene, {
            t, osd, code: this.code, eyebrow: this.eyebrow, message: this.lines[this.message], hover: this.hover, px: pointer.x, py: pointer.y,
        }, this.layout);
        applySignal(scene, out, strength, t, this.count * 7919 + 1, cols, rows);

        // The pointer's trail, a faint shimmer, then each tone's colour.
        const shimmer = still ? null : mulberry32(this.count);
        const pixels = this.image.data;
        for (let i = 0; i < out.length; i++) {
            const glow = trail[i];
            if (glow > 0.7 && out[i] < 2) out[i] = 2;
            else if (glow > 0.2 && out[i] < 4) out[i]++;
            trail[i] = glow > 0.01 ? glow * 0.86 : 0;
            if (shimmer && out[i] && out[i] < 4 && shimmer() < 0.003) out[i]++;
            const [r, g, b] = this.tones[out[i]];
            pixels[i * 4] = r;
            pixels[i * 4 + 1] = g;
            pixels[i * 4 + 2] = b;
            pixels[i * 4 + 3] = 255;
        }
        this.bloom.putImageData(this.image, 0, 0);

        const { dots, bloom } = this.parts;
        this.dots.imageSmoothingEnabled = false;
        this.dots.globalCompositeOperation = 'copy';
        this.dots.drawImage(bloom, 0, 0, dots.width, dots.height);
        this.dots.globalCompositeOperation = 'destination-in';
        this.dots.drawImage(this.mask, 0, 0);
    }
}

function mountAll() {
    document.querySelectorAll('[data-crt-404]').forEach((host) => (host._crt ??= new Screen(host)));
}

function disposeAll() {
    document.querySelectorAll('[data-crt-404]').forEach((host) => {
        host._crt?.dispose();
        delete host._crt;
    });
}

document.addEventListener('DOMContentLoaded', mountAll);
document.addEventListener('livewire:navigated', mountAll); // wire:navigate page swaps
document.addEventListener('livewire:navigating', disposeAll);
