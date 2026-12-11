# Unraid community banners

A curated set of 288 header banners for the Unraid webGUI, made by members of the Unraid community and originally shared on the Unraid forums. Every banner has been standardised to exactly 1920 x 90 pixels, renamed to describe what's in it and credited to the person who first posted it.

`banners.json` is the source of truth. Anything that lists, shows or installs banners should read it rather than scanning the folders.

## What's in this folder

| Path | What it is |
|---|---|
| `regular/` | 275 static banners, PNG |
| `animated/` | 13 animated banners, animated PNG (APNG) |
| `banners.json` | The index. One entry per banner with its title, file, creator, source and checks |
| `CREDITS.md` | Every banner grouped by creator, with links to the original forum posts |
| `CONTRIBUTING.md` | The rules for anyone submitting a new banner |
| `README.md` | This file |

Every file in `regular/` and `animated/` has exactly one entry in `banners.json`, and every entry points at a file that exists. Keep it that way.

## The standard

| | |
|---|---|
| Size | exactly 1920 x 90 pixels, a 64:3 ratio |
| Format | PNG for static banners, APNG for animated ones. No GIF, no JPEG |
| File size | static banners are all under 512 KB. Six animated banners are over it (see below) |

Unraid stretches the banner image across the full browser width at a fixed 90 pixels high (newer header layouts stretch it to the header's full height). It never keeps the image's own aspect ratio, so 1920 x 90 is chosen because that's the header's shape on a 1080p screen. On other widths the banner stretches a little.

## Naming

Files are named `title_creator.png`.

- The title part describes what's in the picture, in lower case with words joined by hyphens, for example `cherry-blossom` or `gears-of-war-faded`.
- The creator part is the original forum poster's name in the same style, for example `jimmy90` or `spaceinvaderone`.
- Variants of the same design are told apart by a describing word, never a number.
- File names can change. Don't store them as a reference to a banner. Use `id`.

## banners.json

Top level fields.

| Field | Meaning |
|---|---|
| `count`, `regular`, `animated` | Totals. They match the length of `banners` and the files on disk |
| `standard` | The size, ratio and format rules above |
| `naming` | The naming pattern above, in short form |
| `generated` | The date the index was last rebuilt |
| `banners` | The list of banners. Each entry is described in the next table |
| `removed_by_curator` | Banners that were deliberately dropped. Never add these back. Match on `sha256`, or on `original_sha256` where present |
| `not_downloaded` | Banners found on the forum that couldn't be fetched, with the reason |
| `skipped_not_banners` | Images from the forum that weren't banners (screenshots, previews, icons) |

Each entry in `banners`.

| Field | Meaning |
|---|---|
| `id` | Permanent ID. The first 12 characters of the SHA-256 of the original forum file. It never changes, even if the file is renamed. Use this as the key anywhere you save a person's choice |
| `title` | Display name to show people, for example "Atlantis carbon Seahorse-white" |
| `file` | Path of the banner relative to this folder, for example `regular/cherry-blossom_joseph.png` |
| `previous_file` | The file name before the rename, kept so a banner can be traced back to its forum upload |
| `animated` | `true` for animated banners. They're always in `animated/` |
| `frames` | Number of frames. 1 for static banners |
| `format`, `width`, `height` | Always `PNG`, 1920 and 90 |
| `bytes`, `sha256` | Size and hash of the file as it is now. Use them to check a file hasn't been changed or corrupted |
| `author` | Forum name of the person who first posted the banner. This is the credit |
| `author_url` | Their Unraid forum profile, when known |
| `posted` | Date of the original post, `YYYY-MM-DD` |
| `source` | Link to the original forum post or gallery image |
| `other_sources` | Other places the same banner was posted. The earliest poster gets the credit |
| `converted_from.size` | The banner's original size before it was standardised |
| `converted_from.method` | How it was standardised. `cropped` means the top and bottom (or the sides) were trimmed to 64:3. `sides extended` means the whole original was kept at full height in the middle and the sides were filled out to 1920 |
| `converted_from.original_sha256` | Hash of the original forum file. The `id` comes from this |
| `checked` | Whether the banner has been scanned and inspected. All are `false` at the moment |

## Animated banners

Unraid stopped accepting animated banners through the webGUI upload because of concerns about what could be hidden inside an image file. That's why `checked` exists.

- Treat an animated banner as unsafe until its `checked` field is `true`.
- Don't offer or install an animated banner with `checked: false`.
- Six animated banners are over the webGUI's 512 KB upload limit: AT-AT walker, Blade Runner city, Digital Icarus, HAL 9000 Pac-Man, Ryzen logo and The Terminator title. That only matters for the webGUI upload, not for copying the file into place.

## How a banner is installed on Unraid

The custom banner lives on the flash drive at this path.

```
/boot/config/plugins/dynamix/banner.png
```

The file is always called `banner.png` whatever the source file was called. An animated PNG keeps its animation when copied there. The banner only shows when **Show banner** is set to **Yes** under **Settings → Display Settings**. Deleting the file puts the default banner back.

The webGUI header puts the Unraid logo and version on the left and the server name and uptime on the right, so detail at either end of a banner gets covered.

## Adding a banner

1. Check it against the standard and the rules in `CONTRIBUTING.md`
2. Save it to `regular/` or `animated/` as `title_creator.png`
3. Add an entry to `banners.json` with every field above. `id` is the first 12 characters of the SHA-256 of the original file as it was submitted. `sha256` and `bytes` are for the file as saved here
4. Update `count`, `regular` and `animated`
5. Add the banner to `CREDITS.md` under its creator
6. Check its SHA-256 isn't already in `removed_by_curator`

## Removing a banner

Delete the file, move its entry from `banners` to `removed_by_curator` with a `reason`, update the totals and take it out of `CREDITS.md`. Leaving it in `removed_by_curator` stops anything that rebuilds the collection from adding it back.

## Rights

Each creator keeps the rights to their banner. They're credited in `banners.json` and `CREDITS.md`, and anyone who wants their banner removed or credited differently can open an issue.
