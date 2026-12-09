/**
 * Shader art backdrop — vanilla JS port of the 21st.dev "shader-art" React component (@osagi).
 *
 * Usage: <div data-shader-art data-speed="1" data-intensity="0.7" data-scale="1">…</div>
 * Colours come from CSS custom properties on the element (so they follow light/dark mode):
 *   --shader-base, --shader-accent, --shader-ink
 */

const RANGE = { intensity: [0, 1, 0.7], scale: [0.25, 4, 1], speed: [0, 4, 1] }; // min, max, default
const LIMITS = { dpr: 2, ease: 3, pixels: 2_000_000, start: 80, step: 0.1 };
const UNIFORMS = ['view', 'field', 'base', 'accent', 'ink'];

const VERTEX = `attribute vec2 position;
void main() { gl_Position = vec4(position, 0.0, 1.0); }`;

const FRAGMENT = `precision highp float;
uniform vec3 base, accent, ink;
uniform vec4 view, field; // view: size, pointer; field: time, scale, intensity, pull
vec2 hash(vec2 p) {
  vec3 q = fract(p.xyx * vec3(0.1031, 0.103, 0.0973)); q += dot(q, q.yzx + 33.33);
  return fract((q.xx + q.yz) * q.zy) * 2.0 - 1.0;
}
float noise(vec2 p) {
  vec2 i = floor(p), f = fract(p), u = f * f * f * (f * (f * 6.0 - 15.0) + 10.0), e = vec2(1, 0);
  return mix(mix(dot(hash(i), f), dot(hash(i + e), f - e), u.x),
    mix(dot(hash(i + e.yx), f - e.yx), dot(hash(i + 1.0), f - 1.0), u.x), u.y);
}
float fbm(vec2 p) {
  float sum = 0.0;
  for (int i = 0; i < 4; i++) {
    sum += 0.5 * pow(0.45, float(i)) * noise(p);
    p = mat2(1.6, 1.2, -1.2, 1.6) * p + vec2(3.1, 1.7);
  }
  return sum;
}
void main() {
  vec2 uv = (gl_FragCoord.xy - 0.5 * view.xy) / min(view.x, view.y), d = uv - view.zw;
  float near = field.w * exp(-dot(d, d) * 5.0), t = field.x * 0.04;
  vec2 p = (uv - d * near * 0.5) * 0.85 / field.y;
  vec2 q = vec2(fbm(p + vec2(0.0, t)), fbm(p + vec2(5.2, 1.3) - t));
  vec2 r = vec2(fbm(p + 3.0 * q + vec2(1.7, 9.2) + 0.6 * t), fbm(p + 3.0 * q + vec2(8.3, 2.8) - 0.5 * t));
  float v = clamp(0.5 + 1.8 * fbm(p + 2.4 * r), 0.0, 1.0), lift = v + 0.9 * (length(r) - 0.15);
  float light = smoothstep(0.35, 0.7, dot(base, vec3(0.2126, 0.7152, 0.0722)));
  vec3 shade = mix(base * 0.7, mix(base, ink, 0.08), light);
  vec3 color = mix(shade, mix(base, accent, mix(0.12, 0.08, light)), smoothstep(0.2, 0.8, v));
  float halo = pow(smoothstep(0.3, 1.0, lift), 2.0), core = pow(smoothstep(0.7, 1.05, lift), 2.0);
  float glow = (halo + core) * 0.75 * mix(1.0, 0.7, light) + near * 0.3;
  color = mix(color, accent, clamp(glow * field.z, 0.0, 1.0));
  float sheen = exp(-abs(q.x - q.y) * 18.0) * smoothstep(0.3, 0.8, v) * mix(0.1, 0.05, light);
  color = mix(color, ink, core * core * mix(0.4, 0.0, light) * field.z + sheen);
  color = mix(color, shade, smoothstep(0.35, 1.25, length(uv)) * 0.5);
  gl_FragColor = vec4(color + hash(gl_FragCoord.xy + fract(field.x) * 61.0).x / 170.0, 1.0);
}`;

/** The program and its triangle; null (nothing left behind) when it does not link. */
function buildScene(gl) {
    const program = gl.createProgram();
    const buffer = gl.createBuffer();
    const stages = [[gl.VERTEX_SHADER, VERTEX], [gl.FRAGMENT_SHADER, FRAGMENT]];
    for (const [kind, source] of stages) {
        const shader = gl.createShader(kind);
        if (program && shader) {
            gl.shaderSource(shader, source);
            gl.compileShader(shader);
            gl.attachShader(program, shader);
        }
        gl.deleteShader(shader);
    }
    if (program) {
        gl.bindAttribLocation(program, 0, 'position');
        gl.linkProgram(program);
    }
    if (!(program && buffer && gl.getProgramParameter(program, gl.LINK_STATUS))) {
        gl.deleteProgram(program);
        gl.deleteBuffer(buffer);
        return null;
    }
    gl.bindBuffer(gl.ARRAY_BUFFER, buffer);
    gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 3, -1, -1, 3]), gl.STATIC_DRAW);
    gl.enableVertexAttribArray(0);
    gl.vertexAttribPointer(0, 2, gl.FLOAT, false, 0, 0);
    const at = Object.fromEntries(UNIFORMS.map((n) => [n, gl.getUniformLocation(program, n)]));
    return { at, buffer, program };
}

let paint;
/** A CSS colour as `element` computes it: sRGB + alpha, 0–1. */
function rgbaOf(element, value) {
    paint ??= document.createElement('canvas').getContext('2d', { willReadFrequently: true });
    element.style.backgroundColor = value;
    const fill = getComputedStyle(element).backgroundColor;
    element.style.backgroundColor = '';
    if (!paint) return [0, 0, 0, 0];
    paint.clearRect(0, 0, 1, 1);
    paint.fillStyle = 'transparent';
    paint.fillStyle = fill;
    paint.fillRect(0, 0, 1, 1);
    return [...paint.getImageData(0, 0, 1, 1).data].map((byte) => byte / 255);
}

/** `top` (sRGBA) laid over opaque `ground`. */
function over(top, ground) {
    const alpha = top[3] ?? 0;
    return ground.map((value, i) => (top[i] ?? 0) * alpha + value * (1 - alpha));
}

function within(live, key) {
    const [min, max, preset] = RANGE[key];
    const value = live[key] ?? Number.NaN;
    return Number.isFinite(value) ? Math.min(Math.max(value, min), max) : preset;
}

function pixelsFor({ height, width }) {
    const ratio = Math.min(window.devicePixelRatio || 1, LIMITS.dpr);
    const area = Math.max(1, width * height * ratio ** 2);
    const fit = ratio * Math.min(1, Math.sqrt(LIMITS.pixels / area));
    return [width, height].map((side) => Math.max(1, Math.floor(side * fit)));
}

class Field {
    motion = matchMedia('(prefers-reduced-motion: reduce)');
    stops = [];
    scene = null;
    live = null;
    onScreen = true;
    frame = 0;
    last = 0;
    time = LIMITS.start;
    pointer = { over: false, pull: 0, x: 0, y: 0 };

    constructor(env, scene) {
        this.env = env;
        this.release(scene);
        this.box = env.canvas.getBoundingClientRect();
        this.watch();
    }

    update(live) {
        this.live = live ?? this.live;
        const { base = '', accent = '', ink = '' } = this.live ?? {};
        const read = (value) => rgbaOf(this.env.canvas, value);
        const ground = read(base);
        const colours = { accent: read(accent), base: ground, ink: read(ink) };
        for (const [name, rgba] of Object.entries(colours)) {
            this.env.gl.uniform3fv(this.scene?.at[name] ?? null, over(rgba, ground).slice(0, 3));
        }
        this.wake();
    }

    dispose() {
        cancelAnimationFrame(this.frame);
        this.frame = 0;
        for (const stop of this.stops) stop();
        this.release(null);
    }

    release(next) {
        this.env.gl.useProgram(next?.program ?? null);
        this.env.gl.deleteProgram(this.scene?.program ?? null);
        this.env.gl.deleteBuffer(this.scene?.buffer ?? null);
        this.scene = next;
    }

    watch() {
        const root = this.env.canvas.parentElement ?? this.env.canvas;
        const resize = new ResizeObserver(() => this.see());
        const screen = new IntersectionObserver((seen) => this.see(seen));
        const theme = new MutationObserver(() => this.update(null));
        const attributeFilter = ['class', 'style', 'data-theme'];
        theme.observe(document.documentElement, { attributeFilter }); // Flux toggles .dark here
        theme.observe(root, { attributeFilter });
        try {
            resize.observe(this.env.canvas, { box: 'device-pixel-content-box' });
        } catch {
            resize.observe(this.env.canvas);
        }
        screen.observe(this.env.canvas);
        const scheme = matchMedia('(prefers-color-scheme: dark)');
        const on = [
            [this.motion, 'change', () => this.wake()],
            [scheme, 'change', () => this.update(null)],
            [document, 'visibilitychange', () => this.wake()],
            [window, 'resize', () => this.see()],
            [root, 'pointermove', (event) => this.aim(event)],
            [root, 'pointerleave', () => this.aim(null)],
            [this.env.canvas, 'webglcontextlost', (event) => this.rebuild(event)],
            [this.env.canvas, 'webglcontextrestored', (event) => this.rebuild(event)],
        ];
        for (const [target, type, run] of on) {
            target.addEventListener(type, run);
            this.stops.push(() => target.removeEventListener(type, run));
        }
        this.stops.push(() => [resize, screen, theme].forEach((o) => o.disconnect()));
    }

    see(seen) {
        this.box = this.env.canvas.getBoundingClientRect();
        this.onScreen = seen?.at(-1)?.isIntersecting ?? this.onScreen;
        this.wake();
    }

    aim(event) {
        const { height, left, top, width } = this.env.canvas.getBoundingClientRect();
        const side = Math.max(1, Math.min(width, height));
        const [cx, cy] = [left + width / 2, top + height / 2];
        const x = event ? (event.clientX - cx) / side : this.pointer.x;
        const y = event ? (cy - event.clientY) / side : this.pointer.y;
        this.pointer = { ...this.pointer, over: event !== null, x, y };
    }

    rebuild(event) {
        event.preventDefault();
        const lost = event.type === 'webglcontextlost';
        this.release(lost ? null : buildScene(this.env.gl));
        this.env.lost(!this.scene);
        this.update(null);
    }

    wake() {
        this.frame ||= requestAnimationFrame(this.tick);
    }

    tick = (now) => {
        const { live, motion, onScreen, scene } = this;
        const held = !(live && scene && onScreen) || live.paused || motion.matches;
        const running = !(held || document.hidden);
        const step = running && this.last ? (now - this.last) / 1000 : 0;
        this.last = running ? now : 0;
        this.frame = running ? requestAnimationFrame(this.tick) : 0;
        this.draw(Math.min(step, LIMITS.step));
    };

    draw(step) {
        const { pointer, live, scene } = this;
        const { canvas, gl } = this.env;
        if (!(live && scene)) return;
        const goal = pointer.over && live.interactive ? 1 : 0;
        const ease = 1 - Math.exp(-step * LIMITS.ease);
        const pull = pointer.pull + (goal - pointer.pull) * ease;
        this.pointer = { ...pointer, pull };
        this.time += step * within(live, 'speed');
        const [width, height] = pixelsFor(this.box);
        if (canvas.width !== width || canvas.height !== height) Object.assign(canvas, { height, width });
        gl.viewport(0, 0, width, height);
        gl.uniform4fv(scene.at.view, [width, height, pointer.x, pointer.y]);
        gl.uniform4fv(scene.at.field, [this.time, within(live, 'scale'), within(live, 'intensity'), pull]);
        gl.drawArrays(gl.TRIANGLES, 0, 3);
    }
}

/** Mounts the field on one element: adds the canvas, reads settings from data-* attributes. */
function mount(host) {
    if (host._shaderArt) return;
    const canvas = document.createElement('canvas');
    canvas.className = 'shader-art-canvas';
    canvas.setAttribute('aria-hidden', 'true');
    canvas.tabIndex = -1;
    host.prepend(canvas);

    const setFallback = (on) => {
        canvas.hidden = on;
        host.dataset.renderer = on ? 'css' : 'webgl';
    };

    const gl = canvas.getContext('webgl', { antialias: false, depth: false });
    const scene = gl ? buildScene(gl) : null;
    const field = gl ? new Field({ canvas, gl, lost: setFallback }, scene) : null;
    setFallback(!scene);

    const num = (key) => (host.dataset[key] === undefined ? undefined : Number(host.dataset[key]));
    field?.update({
        base: 'var(--shader-base)',
        accent: 'var(--shader-accent)',
        ink: 'var(--shader-ink)',
        speed: num('speed'),
        intensity: num('intensity'),
        scale: num('scale'),
        interactive: host.dataset.interactive !== 'false',
        paused: host.dataset.paused === 'true',
    });

    host._shaderArt = { dispose: () => field?.dispose() };
}

function mountAll() {
    document.querySelectorAll('[data-shader-art]').forEach(mount);
}

function disposeAll() {
    document.querySelectorAll('[data-shader-art]').forEach((host) => {
        host._shaderArt?.dispose();
        delete host._shaderArt;
    });
}

document.addEventListener('DOMContentLoaded', mountAll);
document.addEventListener('livewire:navigated', mountAll); // wire:navigate page swaps
document.addEventListener('livewire:navigating', disposeAll);
