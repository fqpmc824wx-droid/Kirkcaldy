"""Render a silent 8 s motion version of a static 4:5 ad.

The photo slowly zooms in (Ken Burns) while the logo box stays fixed. The text
lines fade and slide in one after another, the button pops in and gets two shine
sweeps and a small pulse, and the video ends on the finished static design.
"""
import json, subprocess, sys
import numpy as np
import cv2
from PIL import Image

cfg = json.load(open(sys.argv[1]))
src = cfg["src"]; out = cfg["out"]
FPS = 30; DUR = 8.0; N = int(FPS * DUR)

orig = np.asarray(Image.open(src).convert("RGB")).astype(np.float32)
H, W, _ = orig.shape
P_END = cfg["photo_end"]          # last row of the photo/fade area
bx0, bx1, by1 = cfg["box"]        # logo box x0, x1, bottom (top is 0)
fx, fy = cfg["focus"]             # zoom focal point (faces)

# ---- per-row background from the clean side margins (text never reaches them)
edge = np.concatenate([orig[:, :30], orig[:, W - 30:]], axis=1)
rowbg = np.median(edge, axis=1)
diff = np.abs(orig - rowbg[:, None, :]).sum(axis=2)

# ---- elements: (name, y0, y1, start, dur, kind)
elems = cfg["elements"]
lower_mask = np.zeros((H, W), np.uint8)
alphas = {}
for e in elems:
    y0, y1 = e["y"]
    a = np.zeros((H, W), np.float32)
    band = diff[y0 - 6:y1 + 7]
    a[y0 - 6:y1 + 7] = np.clip((band - 18.0) / 55.0, 0, 1)
    a[:, :34] = 0; a[:, W - 34:] = 0
    # grow slightly so anti-aliased edges and soft shadows come along
    a = cv2.dilate(a, np.ones((5, 5), np.uint8))
    a = cv2.GaussianBlur(a, (5, 5), 0)
    a = np.clip(a * 1.15, 0, 1)
    if e.get("color"):
        # gold text sitting on the photo fade: pick it out by its colour, not by
        # difference from the side margins (the photo underneath varies)
        rb = orig[..., 0] - orig[..., 2]
        a = np.zeros((H, W), np.float32)
        a[y0 - 4:y1 + 5, 34:W - 34] = np.clip((rb[y0 - 4:y1 + 5, 34:W - 34] - 45.0) / 55.0, 0, 1)
        a = cv2.GaussianBlur(cv2.dilate(a, np.ones((3, 3), np.uint8)), (3, 3), 0)
    alphas[e["name"]] = a
    lower_mask |= (a > 0.02).astype(np.uint8)

# ---- clean plate: text removed (for the moments before each line appears).
# The bands are flat side to side, so fill each masked pixel with its row's
# background colour (clean, no smudges). Only the rows right under the photo
# fade use inpainting, because they still carry a little of the photo.
mdil = cv2.dilate(lower_mask, np.ones((7, 7), np.uint8))
soft = cv2.GaussianBlur(mdil.astype(np.float32), (9, 9), 0)[..., None]
rowfill = np.repeat(rowbg[:, None, :], W, axis=1).astype(np.float32)
plate = orig * (1 - soft) + rowfill * soft
top_rows = slice(P_END - 10, P_END + 60)
inp = cv2.inpaint(orig.astype(np.uint8), (mdil * 255).astype(np.uint8), 9, cv2.INPAINT_TELEA).astype(np.float32)
plate[top_rows] = inp[top_rows]

# ---- logo box mask (rounded bottom corners), static over the zooming photo
R = 30
box = np.zeros((H, W), np.float32)
box[0:by1, bx0:bx1] = 1.0
yy, xx = np.mgrid[0:H, 0:W]
for cx in (bx0 + R, bx1 - R):
    cy = by1 - R
    corner = ((xx < bx0 + R) if cx == bx0 + R else (xx >= bx1 - R)) & (yy >= by1 - R) & (yy < by1)
    dist = np.sqrt((xx - cx) ** 2 + (yy - cy) ** 2)
    box[corner] = np.clip(R + 0.5 - dist[corner], 0, 1)
box = cv2.GaussianBlur(box, (3, 3), 0)

# ---- photo layer for zooming: the logo box is painted out first, so no second
# (zoomed) copy of the box can peek out from behind the fixed one
boxhole = (cv2.dilate((box > 0.01).astype(np.uint8), np.ones((15, 15), np.uint8)) * 255).astype(np.uint8)
photo_src = cv2.inpaint(orig.astype(np.uint8), boxhole, 15, cv2.INPAINT_TELEA).astype(np.float32)
# the address line sits on the photo fade: paint its letters out of the photo
# layer too, so one clean photo runs under it and the text is a pure overlay
for e in elems:
    if e.get("color"):
        hole = cv2.dilate((alphas[e["name"]] > 0.02).astype(np.uint8), np.ones((7, 7), np.uint8)).astype(bool)
        # The photo fades top to bottom, so fill each column's gap by blending
        # straight down from the pixel above it to the pixel below it (no blobs)
        ys_h = np.where(hole.any(axis=1))[0]
        if len(ys_h):
            ya, yb = ys_h.min() - 1, ys_h.max() + 1
            for x in np.where(hole[ya:yb + 1].any(axis=0))[0]:
                col = hole[ya:yb + 1, x]
                top = photo_src[ya, x].copy(); bot = photo_src[yb, x].copy()
                n = yb - ya
                for k in np.where(col)[0]:
                    w = k / n
                    photo_src[ya + k, x] = top * (1 - w) + bot * w
            # soften the filled band a touch so columns don't show as stripes
            band = photo_src[ya:yb + 1].copy()
            blurred = cv2.GaussianBlur(band, (7, 1), 0)
            m = hole[ya:yb + 1][..., None].astype(np.float32)
            photo_src[ya:yb + 1] = band * (1 - m) + blurred * m

# ---- vertical blend for the zoomed photo into the static area (ends below the address line)
P2 = cfg.get("blend_end", P_END)
plate[:P2] = photo_src[:P2]
pblend = np.ones(H, np.float32)
ramp0 = P2 - 130
pblend[ramp0:P2] = np.linspace(1, 0, P2 - ramp0)
pblend[P2:] = 0
pblend = pblend[:, None, None]

def ease(t):  # smoothstep-ish ease in-out
    t = np.clip(t, 0, 1); return t * t * (3 - 2 * t)
def ease_out(t):
    t = np.clip(t, 0, 1); return 1 - (1 - t) ** 3

# button gold-pill mask for the shine (only the bright gold part)
btn = alphas.get("button")
if btn is not None:
    pill = btn * ((orig[..., 0] > 150) & (orig[..., 0] - orig[..., 2] > 40)).astype(np.float32)
    ys_b, xs_b = np.where(btn > 0.5)
    bcx, bcy = xs_b.mean(), ys_b.mean()
    bxmin, bxmax = xs_b.min(), xs_b.max()

def shift_scale(img, a, dy=0.0, scale=1.0, cx=0.0, cy=0.0):
    M = np.float32([[scale, 0, (1 - scale) * cx], [0, scale, (1 - scale) * cy + dy]])
    im2 = cv2.warpAffine(img, M, (W, H), flags=cv2.INTER_CUBIC, borderMode=cv2.BORDER_REPLICATE)
    a2 = cv2.warpAffine(a, M, (W, H), flags=cv2.INTER_LINEAR, borderMode=cv2.BORDER_CONSTANT, borderValue=0)
    return im2, a2

t_all = max(e["start"] + e["dur"] for e in elems)

ff = subprocess.Popen(["ffmpeg", "-y", "-loglevel", "error", "-f", "rawvideo", "-pix_fmt", "rgb24",
                       "-s", f"{W}x{H}", "-r", str(FPS), "-i", "-",
                       "-c:v", "libx264", "-preset", "slow", "-crf", "17", "-pix_fmt", "yuv420p",
                       "-profile:v", "high", "-movflags", "+faststart", out], stdin=subprocess.PIPE)
for i in range(N):
    t = i / FPS
    # 1) photo zoom
    u = min(t / DUR, 1.0)
    s = 1.0 + cfg.get("zoom", 0.07) * (1 - (1 - u) ** 2)   # quicker start, gentle stop
    M = np.float32([[s, 0, (1 - s) * fx], [0, s, (1 - s) * fy]])
    zoomed = cv2.warpAffine(photo_src, M, (W, H), flags=cv2.INTER_CUBIC, borderMode=cv2.BORDER_REPLICATE)
    frame = zoomed * pblend + plate * (1 - pblend)
    # logo box stays put
    frame = frame * (1 - box[..., None]) + orig * box[..., None]
    if True:  # text layers are always drawn over the same background (no switch-over)
        # 2) text elements
        for e in elems:
            p = (t - e["start"]) / e["dur"]
            if p <= 0: continue
            a0 = alphas[e["name"]]
            if e["kind"] == "pop":
                k = ease_out(p); sc = 0.90 + 0.10 * k
                im2, a2 = shift_scale(orig, a0, 0, sc, bcx, bcy)
                al = a2 * np.clip(p * 1.6, 0, 1)
            else:
                k = ease_out(p); dy = 16 * (1 - k)
                im2, a2 = shift_scale(orig, a0, dy)
                al = a2 * np.clip(p * 1.3, 0, 1)
            frame = frame * (1 - al[..., None]) + im2 * al[..., None]
    # 3) button pulse + shines (after everything is in)
    if btn is not None:
        for (ps, pd) in cfg.get("pulse", []):
            p = (t - ps) / pd
            if 0 < p < 1:
                sc = 1 + 0.035 * np.sin(np.pi * p)
                im2, a2 = shift_scale(orig, btn, 0, sc, bcx, bcy)
                frame = frame * (1 - a2[..., None]) + im2 * a2[..., None]
        for (ss, sd) in cfg.get("shine", []):
            p = (t - ss) / sd
            if 0 < p < 1:
                xc = bxmin - 120 + (bxmax - bxmin + 240) * ease(p)
                band = np.exp(-(((xx - xc) + (yy - bcy) * 0.45) / 38.0) ** 2).astype(np.float32)
                g = band * pill * 0.42
                frame = frame * (1 - g[..., None]) + 255.0 * g[..., None]
    ff.stdin.write(np.clip(frame, 0, 255).astype(np.uint8).tobytes())
ff.stdin.close(); ff.wait()
print("wrote", out, "frames", N)
