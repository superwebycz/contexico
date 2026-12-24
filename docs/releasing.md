# Releasing a version

English · [Česky](vydani.md)

The procedure for the project maintainer. Nothing is sent automatically; publishing (a remote repository, a tag on the
server) is a separate decision.

1. **Version number** in `config/contexico.php` (`version`) and in both images in `docker-compose.yml`; before 1.0 `0.MILESTONE.FIX` (e.g. `0.10.0`, fixes `0.10.1`).
2. **`CHANGELOG.md` and `CHANGELOG.cs.md`** — a new section `## [x.y.z] - YYYY-MM-DD` in English and in Czech for users
   (Added / Changed / Fixed, Přidáno / Změněno / Opraveno), without internal details.
3. **Checks** (all must pass):

   ```bash
   CONTEXICO_REQUIRE_BINARIES=1 composer quality   # style, PHPStan, tests, coverage, dependency audit
   composer user-tests                             # e2e and visible scenarios
   composer install-check                          # clean installations (English, Czech, first setup in the browser), temporary database + smoke test
   bash scripts/release-check.sh                   # secrets, personal data, files that do not belong, placeholder texts
   bash scripts/licenses.sh                        # refreshes THIRD-PARTY-LICENSES.md, docs/licenses.md and docs/licenses.cs.md
   composer validate --strict
   bash scripts/docker-check.sh                    # optional: Docker images, first setup and sign-in (large download)
   ```

   Fix the findings of `release-check` in the working tree; findings only in the git history are assessed by the project
   maintainer.
4. **Commit and tag:** `git commit` (passes the quality gate in the pre-commit hook) and
   `git tag -a vX.Y.Z -m "Contexico X.Y.Z"`.
5. **Docker images:** after the tag is pushed, GitHub Actions (`.github/workflows/docker.yml`) builds both images for amd64
   and arm64, installs Contexico from them and publishes them as `ghcr.io/superwebycz/contexico` and `contexico-web`. Until
   it finishes, `docker compose up -d` builds the images locally. After the very first publication, set both packages to
   public on GitHub (Packages → the package → Package settings → Change visibility); only then can everyone download them.
