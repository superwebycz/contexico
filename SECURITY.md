# Reporting security vulnerabilities

English · [Česky](SECURITY.cs.md)

Thank you for helping to keep Contexico secure.

## How to report a vulnerability

Report vulnerabilities **privately** using GitHub's form for private vulnerability reporting:
<https://github.com/superwebycz/contexico/security/advisories/new> (a GitHub account is required).

Do not open a public issue and do not publish details until a fix has been released.

Please include:
- the version of Contexico (Administration → System status or `config/contexico.php`, key `version`),
- a description of the vulnerability and its impact,
- the steps to reproduce it (ideally on a clean installation with demo data),
- whether anyone else already knows about it.

## What to report privately

Anything an attacker could misuse: bypassing the sign-in or permissions, access to other people's documents, a leak of
passwords, tokens or module secrets, code execution, SSRF through module webhooks, SSRF through mailboxes, a leak of
mailbox passwords, a leak of the refresh token of a Microsoft 365 mailbox (in an API response, the log, the audit, the
cache, the session or the text of an error), a forged return from the sign-in at Microsoft (e.g. a foreign or replayed
code or `state` that connects someone else's mailbox, or stores the sign-in with another mailbox or for another
administrator), XSS, bypassing the security header `Content-Security-Policy` (running a script without a nonce or from a
foreign address), execution of an Alpine.js expression from data (document text, names, metadata or a module response
that a page evaluates as an Alpine attribute) and similar flaws. Report ordinary bugs without a security impact in the
usual way.

## What you can expect

- confirmation of receipt within 7 days,
- progress updates on the assessment and the fix,
- a mention in `CHANGELOG.md` with the fix (if you wish).

The project is before version 1.0; fixes are released only for the latest released version.
