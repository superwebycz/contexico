# Licence — podklad k rozhodnutí

[English](licenses.md) · Česky

Projekt je pod licencí **`AGPL-3.0-or-later`** (rozhodnutí uživatele 2026-10-17): plné znění v
[`LICENSE`](../LICENSE), pole `license` v `composer.json`, zmínka v README.

Tento dokument nehodnotí právní důsledky; jen shrnuje licence závislostí.

## Jak podklad obnovit

```
bash scripts/licenses.sh
```

Skript pracuje bez sítě (čte nainstalované balíčky Composeru a `package-lock.json`), přepíše
[`THIRD-PARTY-LICENSES.md`](../THIRD-PARTY-LICENSES.md) (úplný seznam) a níže uvedený výpis.

- *runtime* = balíček je součástí běžící aplikace (Composer bez `--dev`; npm balíčky bez příznaku `dev`),
- *development* = jen pro vývoj, testy a sestavení; do provozní instalace (`composer install --no-dev`) se nedostane.
- U výrazu `A OR B` (nebo seznamu licencí v Composeru) stačí jedna z vyjmenovaných licencí.

Součástí distribuce (adresář `public/js`) je navíc `alpine-csp-3.17.6.min.js` z npm balíčku `@alpinejs/csp` (MIT); v přehledu je
veden jako vývojová závislost, protože se do `public/js` jen kopíruje.

Ikony rozhraní (`public/icons/material.svg`, od verze 0.17) jsou **Material Icons** od Googlu, licence **Apache-2.0**
(https://github.com/google/material-design-icons). Tvary 92 ikon (a kopie ikony `error` v `public/icons/error.svg` pro chybové hlášky) jsou beze změny převzaté z fontu
`MaterialIcons-Regular` (verze z 8. 2. 2016; ikony `link`, `link_off` a `refresh` od verze 0.18, ikona `translate` od verze 0.21, ikona `corporate_fare`
od verze 0.22, ikony `filter_list` a `auto_awesome` od verze 0.23, ikona `bookmark_add` od verze 0.26 a ikona `slideshow` od verze 0.27 z novější verze téhož fontu ve formátu woff2) do SVG spritu; autorství a licence jsou uvedené i v hlavičce spritu.
Načítají se lokálně, bez CDN. V přehledu je vede `scripts/licenses.sh` jako přibalený soubor.

## Závislosti s jinou licencí než MIT / BSD / Apache-2.0 / ISC

<!-- licenses:start -->
Stav podle `scripts/licenses.sh`: 273 balíčků, z toho **24** s licencí jinou než MIT / BSD / Apache-2.0 / ISC (k posouzení autorem):

| Ekosystém | Balíček | Verze | Licence | Použití |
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
