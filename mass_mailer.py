#!/usr/bin/env python3
"""mass_mailer.py — envio em massa personalizado via SMTP. Python 3.11+, stdlib only.

Uso:
  python mass_mailer.py --csv leads.csv --from "shop@example.com" \
      --subject "Oferta para $name" --body-file body.txt \
      --host smtp.example.com --user shop@example.com --rate 5 --workers 4

  python mass_mailer.py --csv leads.csv --from "shop@example.com" \
      --subject "Oferta para $name" --body-file body.txt --dry-run
"""
from __future__ import annotations

import argparse
import csv
import email.utils
import hashlib
import logging
import os
import queue
import re
import smtplib
import ssl
import sys
import threading
import time
from dataclasses import asdict, dataclass
from email.message import EmailMessage
from email.policy import SMTP
from pathlib import Path
from string import Template
from urllib.parse import quote

EMAIL_RE = re.compile(r"^[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}$")
RESULT_FIELDS = ["email", "status", "attempts", "error", "message_id"]


@dataclass(frozen=True)
class Recipient:
    email: str
    fields: dict[str, str]


@dataclass(frozen=True)
class Job:
    recipient: Recipient
    message: EmailMessage
    message_id: str
    index: int


@dataclass(frozen=True)
class Result:
    email: str
    status: str
    attempts: int
    error: str
    message_id: str


def setup_logging(path: Path) -> logging.Logger:
    log = logging.getLogger("mass_mailer")
    log.setLevel(logging.INFO)
    log.handlers.clear()
    log.propagate = False
    fmt = logging.Formatter("%(asctime)s %(levelname)s [%(threadName)s] %(message)s")
    stream = logging.StreamHandler(sys.stdout)
    stream.setFormatter(fmt)
    log.addHandler(stream)
    path.parent.mkdir(parents=True, exist_ok=True)
    file_handler = logging.FileHandler(path, encoding="utf-8")
    file_handler.setFormatter(fmt)
    log.addHandler(file_handler)
    return log


class RateLimiter:
    """Token bucket serializado: uma threads espera a vez, todas compartilham a taxa."""

    def __init__(self, rate: float) -> None:
        self.interval = 1.0 / rate if rate > 0 else 0.0
        self.lock = threading.Lock()
        self.next_at = 0.0

    def acquire(self) -> None:
        if self.interval <= 0.0:
            return
        with self.lock:
            now = time.monotonic()
            wait = self.next_at - now
            if wait > 0.0:
                time.sleep(wait)
                now = time.monotonic()
            self.next_at = max(now, self.next_at) + self.interval


class SmtpSession:
    """Uma conexão por worker, reciclada a cada batch_size mensagens."""

    def __init__(self, cfg: argparse.Namespace, log: logging.Logger) -> None:
        self.cfg = cfg
        self.log = log
        self.client: smtplib.SMTP | None = None
        self.sent = 0

    def reconnect(self) -> None:
        self.close()
        context = ssl.create_default_context()
        if self.cfg.mode == "ssl":
            client = smtplib.SMTP_SSL(
                self.cfg.host, self.cfg.port, timeout=self.cfg.timeout, context=context
            )
        else:
            client = smtplib.SMTP(self.cfg.host, self.cfg.port, timeout=self.cfg.timeout)
        client.ehlo()
        if self.cfg.mode == "starttls":
            client.starttls(context=context)
            client.ehlo()
        if self.cfg.user:
            client.login(self.cfg.user, self.cfg.password)
        self.client = client
        self.sent = 0
        self.log.info("SMTP session opened (mode=%s)", self.cfg.mode)

    def client_for_send(self) -> smtplib.SMTP:
        if self.client is None or self.sent >= self.cfg.batch_size:
            self.reconnect()
        assert self.client is not None
        return self.client

    def note_sent(self) -> None:
        self.sent += 1

    def invalidate(self) -> None:
        self.close()

    def close(self) -> None:
        if self.client is None:
            return
        client, self.client = self.client, None
        try:
            client.quit()
        except Exception:
            try:
                client.close()
            except Exception:
                pass


def is_transient(exc: BaseException) -> bool:
    if isinstance(exc, smtplib.SMTPResponseException):
        return 400 <= exc.smtp_code < 500
    return isinstance(
        exc, (smtplib.SMTPServerDisconnected, TimeoutError, ConnectionError, OSError)
    )


def send_with_retry(
    session: SmtpSession,
    job: Job,
    limiter: RateLimiter,
    cfg: argparse.Namespace,
    log: logging.Logger,
) -> Result:
    last: BaseException | None = None
    for attempt in range(1, cfg.retries + 1):
        limiter.acquire()
        try:
            client = session.client_for_send()
            client.send_message(
                job.message,
                from_addr=cfg.envelope_from,
                to_addrs=[job.recipient.email],
            )
            session.note_sent()
            return Result(job.recipient.email, "sent", attempt, "", job.message_id)
        except BaseException as exc:
            if isinstance(exc, (KeyboardInterrupt, SystemExit)):
                raise
            last = exc
            session.invalidate()
            if not is_transient(exc) or attempt == cfg.retries:
                break
            delay = min(cfg.backoff * (2 ** (attempt - 1)), cfg.max_backoff)
            log.warning(
                "retry %d/%d %s in %.1fs: %s",
                attempt, cfg.retries, job.recipient.email, delay, exc,
            )
            time.sleep(delay)
    error = f"{type(last).__name__}: {last}" if last is not None else "unknown error"
    return Result(job.recipient.email, "failed", cfg.retries, error, job.message_id)


def placeholders(text: str) -> set[str]:
    names: set[str] = set()
    for match in Template.pattern.finditer(text):
        name = match.group("named") or match.group("braced")
        if name:
            names.add(name)
    return names


def validate_templates(cfg: argparse.Namespace, columns: list[str]) -> None:
    allowed = set(columns) | {"email"}
    used = (
        placeholders(cfg.subject)
        | placeholders(cfg.body)
        | placeholders(cfg.html or "")
    )
    missing = used - allowed
    if missing:
        raise ValueError(
            "placeholders sem coluna no CSV: "
            + ", ".join(sorted(missing))
            + " | colunas: "
            + ", ".join(sorted(allowed))
        )


def load_recipients(
    cfg: argparse.Namespace, log: logging.Logger
) -> tuple[list[Recipient], list[str], int]:
    recipients: list[Recipient] = []
    seen: set[str] = set()
    skipped = 0
    with cfg.csv.open(newline="", encoding="utf-8-sig") as handle:
        reader = csv.DictReader(handle)
        columns = [c.strip() for c in (reader.fieldnames or []) if c and c.strip()]
        if cfg.email_column not in columns:
            raise ValueError(
                f"coluna '{cfg.email_column}' ausente no CSV; encontradas: {columns}"
            )
        for line, row in enumerate(reader, start=2):
            address = (row.get(cfg.email_column) or "").strip()
            if not address:
                skipped += 1
                continue
            if not EMAIL_RE.fullmatch(address):
                log.warning("linha %d: email invalido '%s'", line, address)
                skipped += 1
                continue
            key = address.lower()
            if key in seen:
                skipped += 1
                continue
            seen.add(key)
            fields = {
                k.strip(): (v or "").strip()
                for k, v in row.items()
                if k is not None and k.strip()
            }
            recipients.append(Recipient(address, fields))
            if cfg.limit and len(recipients) >= cfg.limit:
                break
    if not recipients:
        raise ValueError("CSV sem destinatários válidos")
    return recipients, columns, skipped


def render_job(cfg: argparse.Namespace, rec: Recipient, index: int) -> Job:
    values = {"email": rec.email, **rec.fields}
    subject = Template(cfg.subject).substitute(values)
    body = Template(cfg.body).substitute(values)
    html = Template(cfg.html).substitute(values) if cfg.html else None

    msg = EmailMessage(policy=SMTP)
    name = cfg.from_name or ""
    msg["From"] = (
        email.utils.formataddr((name, cfg.from_addr)) if name else cfg.from_addr
    )
    msg["To"] = email.utils.formataddr((rec.fields.get("name", ""), rec.email))
    msg["Subject"] = subject
    msg["Date"] = email.utils.formatdate(localtime=True)
    digest = hashlib.sha256(rec.email.lower().encode("utf-8")).hexdigest()[:8]
    msg["Message-ID"] = email.utils.make_msgid(
        idstring=f"{index}-{digest}", domain=cfg.msgid_domain
    )
    msg["Auto-Submitted"] = "auto-generated"
    if cfg.unsubscribe_base:
        msg["List-Unsubscribe"] = (
            f"<{cfg.unsubscribe_base}{quote(rec.email, safe='')}>"
        )
    msg.set_content(body, charset="utf-8")
    if html:
        msg.add_alternative(html, subtype="html", charset="utf-8")
    return Job(rec, msg, str(msg["Message-ID"]), index)


def write_dry_run(cfg: argparse.Namespace, job: Job) -> Path:
    cfg.dry_run_dir.mkdir(parents=True, exist_ok=True)
    digest = hashlib.sha256(job.recipient.email.lower().encode("utf-8")).hexdigest()[:16]
    path = cfg.dry_run_dir / f"{job.index:05d}-{digest}.eml"
    path.write_bytes(job.message.as_bytes(policy=SMTP))
    return path


def push_sentinels(jobs: queue.Queue, count: int) -> None:
    for _ in range(count):
        try:
            jobs.put_nowait(None)
        except queue.Full:
            return


def worker(
    wid: int,
    cfg: argparse.Namespace,
    jobs: queue.Queue,
    results: queue.Queue,
    limiter: RateLimiter,
    stop: threading.Event,
    log: logging.Logger,
) -> None:
    session: SmtpSession | None = None
    try:
        while not stop.is_set():
            try:
                job = jobs.get(timeout=0.2)
            except queue.Empty:
                continue
            if job is None:
                jobs.task_done()
                break
            try:
                if cfg.dry_run:
                    path = write_dry_run(cfg, job)
                    result = Result(
                        job.recipient.email, "dry-run", 1, str(path), job.message_id
                    )
                else:
                    if session is None:
                        session = SmtpSession(cfg, log)
                    result = send_with_retry(session, job, limiter, cfg, log)
            except BaseException as exc:
                if isinstance(exc, (KeyboardInterrupt, SystemExit)):
                    raise
                result = Result(
                    job.recipient.email,
                    "failed",
                    0,
                    f"{type(exc).__name__}: {exc}",
                    job.message_id,
                )
                log.exception("erro inesperado com %s", job.recipient.email)
            results.put(result)
            jobs.task_done()
    finally:
        if session is not None:
            session.close()


def run(cfg: argparse.Namespace, log: logging.Logger) -> dict[str, int]:
    recipients, columns, skipped = load_recipients(cfg, log)
    validate_templates(cfg, columns)
    log.info("destinatários=%d ignorados=%d workers=%d rate=%.2f/s",
             len(recipients), skipped, cfg.workers, cfg.rate)

    jobs: queue.Queue = queue.Queue(maxsize=max(cfg.workers * 4, 16))
    results: queue.Queue = queue.Queue()
    limiter = RateLimiter(cfg.rate)
    stop = threading.Event()

    def producer() -> None:
        try:
            for index, rec in enumerate(recipients, start=1):
                if stop.is_set():
                    break
                jobs.put(render_job(cfg, rec, index))
        except BaseException as exc:
            if not isinstance(exc, (KeyboardInterrupt, SystemExit)):
                log.exception("falha na renderização: %s", exc)
            stop.set()
        finally:
            push_sentinels(jobs, cfg.workers)

    threads: list[threading.Thread] = []
    for wid in range(cfg.workers):
        thread = threading.Thread(
            target=worker,
            args=(wid, cfg, jobs, results, limiter, stop, log),
            name=f"sender-{wid + 1}",
            daemon=True,
        )
        thread.start()
        threads.append(thread)

    producer_thread = threading.Thread(target=producer, name="producer", daemon=True)
    producer_thread.start()

    counts = {"sent": 0, "failed": 0, "dry-run": 0}
    cfg.results.parent.mkdir(parents=True, exist_ok=True)
    with cfg.results.open("w", newline="", encoding="utf-8") as handle:
        writer = csv.DictWriter(handle, fieldnames=RESULT_FIELDS)
        writer.writeheader()

        def drain(timeout: float | None) -> None:
            while True:
                try:
                    result = results.get(timeout=timeout) if timeout else results.get_nowait()
                except queue.Empty:
                    return
                writer.writerow(asdict(result))
                handle.flush()
                counts[result.status] = counts.get(result.status, 0) + 1
                if result.status == "failed":
                    log.error("FALHA %s: %s", result.email, result.error)

        try:
            while (
                any(t.is_alive() for t in threads)
                or producer_thread.is_alive()
                or not results.empty()
            ):
                drain(0.1)
        except KeyboardInterrupt:
            log.warning("interrompido; drenando resultados")
            stop.set()
            push_sentinels(jobs, cfg.workers)
            for thread in threads:
                thread.join(timeout=cfg.timeout + cfg.max_backoff + 5)
            drain(None)

    producer_thread.join(timeout=5)
    for thread in threads:
        thread.join(timeout=cfg.timeout + cfg.max_backoff + 5)
    return counts


def parse_args(argv: list[str] | None = None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description="Envio em massa personalizado via SMTP (stdlib, Python 3.11+)"
    )
    parser.add_argument("--csv", required=True, type=Path, help="CSV com cabeçalho")
    parser.add_argument("--email-column", default="email", help="coluna de email")
    parser.add_argument("--from", dest="from_addr", required=True, help="remetente")
    parser.add_argument("--from-name", default="", help="nome de exibição")
    parser.add_argument("--subject", required=True, help="assunto; use $campo")
    parser.add_argument("--body-file", required=True, type=Path, help="corpo texto")
    parser.add_argument("--html-file", type=Path, help="alternativa HTML opcional")
    parser.add_argument("--host", default="localhost", help="servidor SMTP")
    parser.add_argument("--port", default=587, type=int, help="porta SMTP")
    parser.add_argument(
        "--mode", choices=("starttls", "ssl", "plain"), default="starttls"
    )
    parser.add_argument("--user", default="", help="usuário SMTP (opcional)")
    parser.add_argument(
        "--password-env", default="SMTP_PASSWORD", help="variável com a senha"
    )
    parser.add_argument("--envelope-from", default="", help="MAIL FROM")
    parser.add_argument("--msgid-domain", default="", help="domínio do Message-ID")
    parser.add_argument("--unsubscribe-base", default="", help="URL base de unsubscribe")
    parser.add_argument("--workers", default=4, type=int, help="threads/envio")
    parser.add_argument("--rate", default=5.0, type=float, help="mensagens/segundo")
    parser.add_argument("--batch-size", default=50, type=int, help="envios por conexão")
    parser.add_argument("--retries", default=3, type=int, help="tentativas por email")
    parser.add_argument("--backoff", default=2.0, type=float, help="backoff inicial")
    parser.add_argument("--max-backoff", default=30.0, type=float, help="teto do backoff")
    parser.add_argument("--timeout", default=30.0, type=float, help="timeout SMTP")
    parser.add_argument("--limit", default=0, type=int, help="limite de destinatários")
    parser.add_argument("--log", default=Path("mass_mailer.log"), type=Path)
    parser.add_argument("--results", default=Path("results.csv"), type=Path)
    parser.add_argument("--dry-run", action="store_true", help="gera .eml, não envia")
    parser.add_argument(
        "--dry-run-dir", default=Path("dry-run"), type=Path, help="saída do dry-run"
    )

    cfg = parser.parse_args(argv)
    if not EMAIL_RE.fullmatch(cfg.from_addr):
        parser.error("--from inválido")
    if cfg.workers < 1:
        parser.error("--workers deve ser >= 1")
    if cfg.rate <= 0:
        parser.error("--rate deve ser > 0")
    if cfg.batch_size < 1:
        parser.error("--batch-size deve ser >= 1")
    if cfg.retries < 1:
        parser.error("--retries deve ser >= 1")
    if cfg.backoff < 0 or cfg.max_backoff < cfg.backoff:
        parser.error("--backoff e --max-backoff inconsistentes")
    if cfg.port < 1 or cfg.port > 65535:
        parser.error("--port fora da faixa")

    cfg.body = cfg.body_file.read_text(encoding="utf-8")
    cfg.html = cfg.html_file.read_text(encoding="utf-8") if cfg.html_file else None
    cfg.envelope_from = cfg.envelope_from or cfg.from_addr
    cfg.msgid_domain = cfg.msgid_domain or cfg.from_addr.rsplit("@", 1)[-1]
    cfg.password = ""
    if not cfg.dry_run and cfg.user:
        cfg.password = os.environ.get(cfg.password_env, "")
        if not cfg.password:
            parser.error(f"variável {cfg.password_env} vazia")
    return cfg


def main(argv: list[str] | None = None) -> int:
    cfg = parse_args(argv)
    log = setup_logging(cfg.log)
    try:
        counts = run(cfg, log)
    except (ValueError, OSError) as exc:
        log.error("abort: %s", exc)
        return 2
    log.info("resultado: %s", ", ".join(f"{k}={v}" for k, v in sorted(counts.items())))
    log.info("relatório: %s", cfg.results.resolve())
    return 0 if counts.get("failed", 0) == 0 else 1


if __name__ == "__main__":
    raise SystemExit(main())
