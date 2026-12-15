# Security policy

## Reporting a vulnerability

Please **do not open a public issue**. Report it privately on GitHub: open the repository's
[Security tab](https://github.com/stokkeland/kneppetelt/security) and choose
**Report a vulnerability**. Only the maintainer sees the report.

Please include:
- the version (`php bin/kneppetelt version`)
- what an attacker could do, and what access they need first
- the steps to reproduce it

Test only on your own installation, and leave out real passwords, tokens and other people's
files.

This is a small project, so there is no guaranteed response time and no bug bounty. Fixes are
released as a new version and listed in [CHANGELOG.md](CHANGELOG.md).

## Supported versions

Only the latest release gets security fixes. To upgrade, see [INSTALL.md](INSTALL.md).

## Outside this policy

Problems in PHP, Apache, MariaDB, ClamAV or Ubuntu belong with those projects. If
Kneppetelt's code or its installation guide makes such a problem worse, please do report it
here.
