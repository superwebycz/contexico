# Vydání verze

[English](releasing.md) · Česky

Postup pro správce projektu. Nic se neodesílá automaticky; zveřejnění (vzdálený repozitář, štítek na serveru)
je samostatné rozhodnutí.

1. **Číslo verze** v `config/contexico.php` (`version`); před 1.0 `0.MILNÍK.OPRAVA` (např. `0.10.0`, opravy `0.10.1`).
2. **`CHANGELOG.md` a `CHANGELOG.cs.md`** — nový oddíl `## [x.y.z] - RRRR-MM-DD` anglicky a česky pro uživatele
   (Added / Changed / Fixed, Přidáno / Změněno / Opraveno), bez interních podrobností.
3. **Kontroly** (vše musí projít):

   ```bash
   CONTEXICO_REQUIRE_BINARIES=1 composer quality   # styl, PHPStan, testy, pokrytí, audit závislostí
   composer user-tests                             # e2e a viditelné scénáře
   composer install-check                          # čistá instalace anglicky a česky, dočasná databáze + kouřový test
   bash scripts/release-check.sh                   # tajemství, osobní data, nepatřičné soubory, zástupné texty
   bash scripts/licenses.sh                        # obnoví THIRD-PARTY-LICENSES.md, docs/licenses.md a docs/licenses.cs.md
   composer validate --strict
   ```

   Nálezy `release-check` v pracovním stromu opravte; nálezy jen v historii gitu posoudí správce projektu.
4. **Commit a štítek:** `git commit` (projde quality gate v pre-commit hooku) a `git tag -a vX.Y.Z -m "Contexico X.Y.Z"`.
