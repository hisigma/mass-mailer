# 📧 Mass Mailer — personalized bulk email over SMTP

Send personalized email campaigns from your own SMTP server — with worker pool, rate
limiting, retries, batching, dry-run and a simple web panel. **Python standard library
only** for the sender, plus a small PHP panel for the console.

<p>
<img alt="python" src="https://img.shields.io/badge/python-3.11%2B-3776AB?logo=python&logoColor=white">
<img alt="php" src="https://img.shields.io/badge/php-8.0%2B-777BB4?logo=php&logoColor=white">
<img alt="deps" src="https://img.shields.io/badge/dependencies-none-brightgreen">
<img alt="license" src="https://img.shields.io/badge/license-MIT-blue">
</p>

## What it does

You give it a CSV of leads, a subject and a body. It sends through your SMTP server,
personalizing every message with fields from the row (`$name`, `$email`, and any column
you have).

What you get out of the box:

- **Worker pool** — several concurrent connections, configurable with `--workers`
- **Rate limiting** — messages per second cap (`--rate`), so providers do not throttle you
- **Batching** — messages per connection (`--batch`) before reconnecting
- **Retries** — per-message retry count with backoff (`--retries`)
- **Dry run** — full report without sending a single email
- **Unsubscribe link** — appended automatically, with a PHP endpoint that records opt-outs
- **Web panel** — form + live log, progress and per-recipient result

## Files

| File | Purpose |
|---|---|
| `mass_mailer.py` | the sender (CLI, stdlib only) |
| `index.php` | web panel: form, progress, log |
| `unsubscribe.php` | opt-out endpoint used by the generated links |
| `SMTP_SETUP.md` | full guide: Postfix + Dovecot SASL + DKIM on a VPS |

## Install

The sender needs nothing beyond Python 3.11:

```bash
python mass_mailer.py --help
```

The panel needs a PHP 8 server and the `mail`/SMTP service already configured. See
[`SMTP_SETUP.md`](SMTP_SETUP.md) for the full server-side walkthrough (DNS records, SPF,
DKIM, DMARC, SASL, ports).

## CLI usage

```bash
python mass_mailer.py --csv leads.csv \
  --from "shop@example.com" --from-name "My Shop" \
  --subject "Offer for \$name" --body-file body.txt \
  --host smtp.example.com --port 587 --mode starttls \
  --user shop@example.com --password-env SMTP_PASSWORD \
  --rate 5 --workers 4 --batch 50 --retries 2
```

Test everything without sending:

```bash
python mass_mailer.py --csv leads.csv --from shop@example.com \
  --subject "Test" --body-file body.txt --dry-run
```

### CSV format

```csv
email,name,company
alice@example.com,Alice,ACME
bob@example.com,Bob,Globex
```

Any extra column becomes a variable: `$company`, `$name`, `$email`.

### Main options

| Option | Default | What it does |
|---|---|---|
| `--csv` | — | leads file (must contain an `email` column) |
| `--from` / `--from-name` | — | sender address and display name |
| `--subject` | — | subject, supports `$name`, `$email`, any column |
| `--body` / `--body-file` | — | message body (inline or file) |
| `--host` / `--port` / `--mode` | — | SMTP server, port, `starttls`/`ssl`/`plain` |
| `--user` / `--password-env` | — | SMTP auth; the password is read from an env var, never an argument |
| `--workers` | `4` | concurrent connections |
| `--rate` | `5` | messages per second |
| `--batch` | `50` | messages per connection |
| `--retries` | `2` | retry attempts per message |
| `--dry-run` | off | report only, sends nothing |
| `--unsubscribe-base` | — | URL used to build the opt-out link |

The password is never passed as a CLI argument on purpose — it is read from the
environment variable named by `--password-env`:

```bash
export SMTP_PASSWORD='your-app-password'
```

## Web panel

Put `index.php` and `unsubscribe.php` on a PHP server, point your web server at the
folder, and open it. Configure:

| Variable | Default | Meaning |
|---|---|---|
| `MASS_MAILER_JOBS_DIR` | `/var/www/mass-mailer-jobs` | where job files and logs are written |
| `SMTP_PASSWORD` | — | fallback password when the form leaves it blank |

The panel writes the job description, runs `mass_mailer.py` as a subprocess and streams
the log back to the browser.

## Unsubscribe

Every message gets a link built from `--unsubscribe-base` with the recipient address.
`unsubscribe.php` appends the address to `unsubscribed.log` in the jobs folder, and the
sender skips addresses found there.

## Before you use it

- Only email people who gave you permission — unsolicited bulk mail is illegal in most
  countries (LGPD, GDPR, CAN-SPAM) and will get your domain blacklisted.
- Warm up a new domain slowly, keep SPF/DKIM/DMARC correct, and honour unsubscribe
  requests immediately.
- Use an app password, not your account password.

## License

MIT — see [`LICENSE`](LICENSE).
