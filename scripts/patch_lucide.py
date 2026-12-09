"""Patch Lucide icons imported with `php artisan flux:icon <name>`.

Run from the project root after importing icons:  python3 scripts/patch_lucide.py

1. "solid" variant renders as outline (Lucide has no solid style).
2. "mini" is 16px, not 20px. Flux uses mini for icon-only buttons; Lucide's edge-to-edge
   24px drawings look oversized at 20px, so mini matches micro's 16px with a lighter stroke.
Only files credited to Lucide are touched; running it twice is harmless.
"""
import glob

for f in glob.glob('resources/views/flux/icon/*.blade.php'):
    s = open(f).read()
    if 'Credit: Lucide' not in s:
        continue
    before = s
    s = s.replace("""if ($variant === 'solid') {
    throw new \\Exception('The "solid" variant is not supported in Lucide.');
}
""", """// Lucide has no solid style: "solid" renders as outline.
""").replace("""$strokeWidth = match ($variant) {
    'outline' => 2,""", """$strokeWidth = match ($variant) {
    'outline', 'solid' => 2,""")
    s = s.replace("'mini' => '[:where(&)]:size-5',", "'mini' => '[:where(&)]:size-4', // Lucide: 16px, see scripts/patch_lucide.py")
    if s != before:
        open(f, 'w').write(s)
        print('patched', f.split('/')[-1])
