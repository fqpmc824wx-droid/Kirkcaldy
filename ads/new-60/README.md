# New ads: woman about 60, and a couple in their 60s (NOT LIVE YET)

Made by Hamza's designer (ChatGPT) from the live Ad A layout, 15 Nov 2026.

- `ad-F-woman60-feed-4x5.png` (1080x1350): woman about 60.
- `ad-G-couple60s-feed-4x5.png` (1080x1350): couple in their 60s. The original
  was 1092x1440, too tall for 4:5. 15 px was trimmed off the bottom margin and
  24 px of the edge was mirrored on each side, then the image was resized. Nothing
  inside the design was changed.

Checked on 15 Nov, 21:55: every word matches the live Ad A ("23–25 Tolbooth Street ·
Kirkcaldy KY1 1RW", "New NHS Dental Practice – Opening Soon!", "Register your
interest – Join our waiting list", "kirkcaldydental.co.uk/register · Call 01592
214225"). The faces show no AI errors. There is no forbidden wording (no "taking on",
dates, "limited places" or private treatment).

They go live only with Hamza's yes, between 23:00 and midnight, as extra ads in
the same ad set as Ad A and D2.

## Videos (v2, 15 Nov 22:35)
- `ad-F-woman60-video-4x5.mp4` and `ad-G-couple60s-video-4x5.mp4`: 8 s, silent, 1080x1350,
  H.264. The photo slowly zooms; the address, headline, gold band and button show from
  frame 0, "Opening Soon!" and the web/phone line fade in, and the button gets a shine and
  a pulse. The last frame is the static design.
- v1 (sent at 22:19) had a grey smear on the couple video and a seam over the scarf.
  Three reviewers found these and v2 fixes them. Do not use v1.
- Made with `make_video.py` from `video-F.json` / `video-G.json`.
