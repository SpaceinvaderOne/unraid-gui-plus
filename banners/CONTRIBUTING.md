# Submitting a banner

Every banner in this collection is the same size, so whichever one you pick drops straight into the Unraid header without being squashed or stretched. If you'd like to add one of yours, it needs to match the standard below.

## The standard

| | |
|---|---|
| Size | exactly 1920 x 90 pixels |
| Ratio | 64:3 |
| Format | PNG. Animated banners as animated PNG (APNG), not GIF |
| File size | under 512 KB for static banners if you can, so they still upload through the Unraid GUI |

The reason for 1920 x 90 is that Unraid stretches the banner across the full width of the browser at a fixed 90 pixels high. On a 1080p screen that's 1920 x 90, so a banner made at that size is shown exactly as you drew it. On wider or narrower windows it'll stretch a little, but far less than anything made at the old 1270 x 90 size.

## Things to bear in mind

- Keep text and logos away from the ends. The Unraid logo sits on the left and your server name and uptime sit on the right, so text or logos at either end get covered.
- Nothing with a server name, IP address or uptime baked into the image, so no screenshots of your own header.
- Animated banners get checked before they're added. Unraid stopped accepting animated banners through the GUI because of worries about what could be hidden inside them, so every animated file is scanned and inspected first. It might take a little while before yours shows up.
- Only submit your own work. By submitting a banner you're confirming you made it and you're happy for it to be shared here, with credit to you.

## How to submit

1. Fork the repo
2. Add your banner to `regular/` or `animated/`, named `what-it-shows_your-forum-name.png` in lower case with hyphens for spaces, so `red-sports-car_jimmy90.png` rather than `banner2.png`
3. Add yourself and your banner to `CREDITS.md`
4. Open a pull request with a quick line about the banner

## Removal

If you made one of the banners here and you'd rather it wasn't included, or you'd like the credit changed, open an issue and it'll be sorted.
