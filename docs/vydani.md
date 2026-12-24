# Vydání verze

[English](releasing.md) · Česky

Postup pro správce projektu. Nic se neodesílá automaticky; zveřejnění (vzdálený repozitář, štítek na serveru)
je samostatné rozhodnutí.

1. **Číslo verze** v `config/contexico.php` (`version`) a u obou obrazů v `docker-compose.yml`; před 1.0 `0.MILNÍK.OPRAVA` (např. `0.10.0`, opravy `0.10.1`).
2. **`CHANGELOG.md` a `CHANGELOG.cs.md`** — nový oddíl `## [x.y.z] - RRRR-MM-DD` anglicky a česky pro uživatele
   (Added / Changed / Fixed, Přidáno / Změněno / Opraveno), bez interních podrobností.
3. **Kontroly** (vše musí projít):

   ```bash
   CONTEXICO_REQUIRE_BINARIES=1 composer quality   # styl, PHPStan, testy, pokrytí, audit závislostí
   composer user-tests                             # e2e a viditelné scénáře
   composer install-check                          # čisté instalace (anglicky, česky, první nastavení v prohlížeči), dočasná databáze + kouřový test
   bash scripts/release-check.sh                   # tajemství, osobní data, nepatřičné soubory, zástupné texty
   bash scripts/licenses.sh                        # obnoví THIRD-PARTY-LICENSES.md, docs/licenses.md a docs/licenses.cs.md
   composer validate --strict
   bash scripts/docker-check.sh                    # nepovinné: obrazy pro Docker, první nastavení a přihlášení (velké stahování)
   ```

   Nálezy `release-check` v pracovním stromu opravte; nálezy jen v historii gitu posoudí správce projektu.
4. **Commit a štítek:** `git commit` (projde quality gate v pre-commit hooku) a `git tag -a vX.Y.Z -m "Contexico X.Y.Z"`.
5. **Obrazy pro Docker:** po odeslání štítku sestaví GitHub Actions (`.github/workflows/docker.yml`) oba obrazy pro amd64
   a arm64, nainstaluje z nich Contexico a zveřejní je jako `ghcr.io/superwebycz/contexico` a `contexico-web`. Dokud
   nedoběhne, `docker compose up -d` sestaví obrazy místně. Po úplně prvním zveřejnění přepněte na GitHubu oba balíky na
   veřejné (Packages → balík → Package settings → Change visibility); teprve potom je může stáhnout každý.
