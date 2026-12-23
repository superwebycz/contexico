# Releasing a version

English · [Česky](vydani.md)

The procedure for the project maintainer. Nothing is sent automatically; publishing (a remote repository, a tag on the
server) is a separate decision.

1. **Version number** in `config/contexico.php` (`version`); before 1.0 `0.MILESTONE.FIX` (e.g. `0.10.0`, fixes `0.10.1`).
2. **`CHANGELOG.md` and `CHANGELOG.cs.md`** — a new section `## [x.y.z] - YYYY-MM-DD` in English and in Czech for users
   (Added / Changed / Fixed, Přidáno / Změněno / Opraveno), without internal details.
3. **Checks** (all must pass):

   ```bash
   CONTEXICO_REQUIRE_BINARIES=1 composer quality   # style, PHPStan, tests, coverage, dependency audit
   composer user-tests                             # e2e and visible scenarios
   composer install-check                          # clean installation in English and in Czech, temporary database + smoke test
   bash scripts/release-check.sh                   # secrets, personal data, files that do not belong, placeholder texts
   bash scripts/licenses.sh                        # refreshes THIRD-PARTY-LICENSES.md, docs/licenses.md and docs/licenses.cs.md
   composer validate --strict
   ```

   Fix the findings of `release-check` in the working tree; findings only in the git history are assessed by the project
   maintainer.
4. **Commit and tag:** `git commit` (passes the quality gate in the pre-commit hook) and
   `git tag -a vX.Y.Z -m "Contexico X.Y.Z"`.
