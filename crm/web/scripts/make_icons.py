"""PWA icons from brand/logo/logo-icon-white-on-gold.png (DESIGN.md §11.8).

any 192/512, maskable 192/512 (the mark inside the central 80%, padded with the
same gold), apple-touch-icon 180. Run: python3 scripts/make_icons.py
"""
from pathlib import Path
from PIL import Image

here = Path(__file__).resolve().parent.parent
src = here.parent.parent / "brand" / "logo" / "logo-icon-white-on-gold.png"
out = here / "public" / "icons"
out.mkdir(parents=True, exist_ok=True)

im = Image.open(src).convert("RGB")
gold = im.getpixel((2, 2))

def any_icon(size: int) -> Image.Image:
    return im.resize((size, size), Image.LANCZOS)

def maskable(size: int) -> Image.Image:
    canvas = Image.new("RGB", (size, size), gold)
    inner = int(size * 0.78)
    mark = im.resize((inner, inner), Image.LANCZOS)
    off = (size - inner) // 2
    canvas.paste(mark, (off, off))
    return canvas

for s in (192, 512):
    any_icon(s).save(out / f"icon-{s}.png", optimize=True)
    maskable(s).save(out / f"maskable-{s}.png", optimize=True)
any_icon(180).save(out / "apple-touch-icon.png", optimize=True)
print("icons written to", out, "gold", gold)
