# Licences — a basis for the decision

English · [Česky](licenses.cs.md)

The project is licensed under **`AGPL-3.0-or-later`** (decision of the project owner, 2026-10-17): the full text is in
[`LICENSE`](../LICENSE), the `license` field in `composer.json`, a mention in the README.

This document does not assess legal consequences; it only summarises the licences of the dependencies.

## How to refresh this overview

```
bash scripts/licenses.sh
```

The script works offline (it reads the installed Composer packages and `package-lock.json`) and overwrites
[`THIRD-PARTY-LICENSES.md`](../THIRD-PARTY-LICENSES.md) (the full list) and the extract below.

- *runtime* = the package is part of the running application (Composer without `--dev`; npm packages without the `dev`
  flag),
- *development* = only for development, tests and the build; it does not get into a production installation
  (`composer install --no-dev`).
- For an expression `A OR B` (or a list of licences in Composer), one of the listed licences is enough.

The distribution (directory `public/js`) also contains `alpine-csp-3.17.6.min.js` from the npm package `@alpinejs/csp`
(MIT); the overview lists it as a development dependency, because it is only copied to `public/js`.

The interface icons (`public/icons/material.svg`, since version 0.17) are **Material Icons** by Google, licence
**Apache-2.0** (https://github.com/google/material-design-icons). The shapes of 92 icons (and a copy of the `error` icon in
`public/icons/error.svg` for error messages) are taken unchanged from the font `MaterialIcons-Regular` (version of
8 February 2016; the icons `link`, `link_off` and `refresh` since version 0.18, the icon `translate` since version 0.21,
the icon `corporate_fare` since version 0.22, the icons `filter_list` and `auto_awesome` since version 0.23, the icon
`bookmark_add` since version 0.26 and the icon `slideshow` since version 0.27 from a newer version of the same font in the
woff2 format) into an SVG sprite; the authorship and the licence are also stated in the header of the sprite.
They are loaded locally, without a CDN. In the overview, `scripts/licenses.sh` lists them as a bundled file.

## Dependencies with a licence other than MIT / BSD / Apache-2.0 / ISC

<!-- licenses:start -->
State according to `scripts/licenses.sh`: 273 packages, **24** of them with a licence other than MIT / BSD / Apache-2.0 / ISC (to be assessed by the author):

| Ecosystem | Package | Version | Licence | Use |
|---|---|---|---|---|
| npm | `lightningcss` | 1.32.0 | MPL-2.0 | development |
| npm | `lightningcss-android-arm64` | 1.32.0 | MPL-2.0 | development |
| npm | `lightningcss-darwin-arm64` | 1.32.0 | MPL-2.0 | development |
| npm | `lightningcss-darwin-x64` | 1.32.0 | MPL-2.0 | development |
| npm | `lightningcss-freebsd-x64` | 1.32.0 | MPL-2.0 | development |
| npm | `lightningcss-linux-arm-gnueabihf` | 1.32.0 | MPL-2.0 | development |
| npm | `lightningcss-linux-arm64-gnu` | 1.32.0 | MPL-2.0 | development |
| npm | `lightningcss-linux-arm64-musl` | 1.32.0 | MPL-2.0 | development |
| npm | `lightningcss-linux-x64-gnu` | 1.32.0 | MPL-2.0 | development |
| npm | `lightningcss-linux-x64-musl` | 1.32.0 | MPL-2.0 | development |
| npm | `lightningcss-win32-arm64-msvc` | 1.32.0 | MPL-2.0 | development |
| npm | `lightningcss-win32-x64-msvc` | 1.32.0 | MPL-2.0 | development |
| npm | `lightningcss` | 1.33.0 | MPL-2.0 | development |
| npm | `lightningcss-android-arm64` | 1.33.0 | MPL-2.0 | development |
| npm | `lightningcss-darwin-arm64` | 1.33.0 | MPL-2.0 | development |
| npm | `lightningcss-darwin-x64` | 1.33.0 | MPL-2.0 | development |
| npm | `lightningcss-freebsd-x64` | 1.33.0 | MPL-2.0 | development |
| npm | `lightningcss-linux-arm-gnueabihf` | 1.33.0 | MPL-2.0 | development |
| npm | `lightningcss-linux-arm64-gnu` | 1.33.0 | MPL-2.0 | development |
| npm | `lightningcss-linux-arm64-musl` | 1.33.0 | MPL-2.0 | development |
| npm | `lightningcss-linux-x64-gnu` | 1.33.0 | MPL-2.0 | development |
| npm | `lightningcss-linux-x64-musl` | 1.33.0 | MPL-2.0 | development |
| npm | `lightningcss-win32-arm64-msvc` | 1.33.0 | MPL-2.0 | development |
| npm | `lightningcss-win32-x64-msvc` | 1.33.0 | MPL-2.0 | development |
<!-- licenses:end -->
