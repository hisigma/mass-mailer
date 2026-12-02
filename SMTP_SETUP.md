# VPS como servidor SMTP — Postfix + Dovecot SASL + DKIM

Assunção: Ubuntu 24.04 LTS (Debian 12 usa os mesmos comandos), domínio próprio, IP público fixo, acesso root.

## 0. Variáveis — preencha antes de colar

```bash
DOMAIN="seudominio.com"
MAIL_HOST="mail.$DOMAIN"
VPS_IP="203.0.113.10"
SEL="mail"
```

`// FILL: DOMAIN, MAIL_HOST, VPS_IP — dominio, hostname do Mail e IP publico da VPS.`

## 1. DNS — publicar antes de configurar

Na zona do domínio:

```text
A     mail                 -> 203.0.113.10
MX    @                    -> 10 mail.seudominio.com
TXT   @                    -> v=spf1 a:mail.seudominio.com ip4:203.0.113.10 ~all
TXT   _dmarc               -> v=DMARC1; p=none; rua=mailto:postmaster@seudominio.com
```

No painel do provedor da VPS (não é registro DNS): configure o **PTR/reverse DNS** de `203.0.113.10` para `mail.seudominio.com`.

```bash
dig +short "$MAIL_HOST"
dig +short MX "$DOMAIN"
dig -x "$VPS_IP" +short
```

## 2. Hostname, hostname interno e firewall

```bash
hostnamectl set-hostname "$MAIL_HOST"
grep -qF "$MAIL_HOST" /etc/hosts || echo "$VPS_IP $MAIL_HOST $MAIL_HOST" >> /etc/hosts

apt update
apt install -y ufw curl gnupg
ufw allow 22/tcp
ufw allow 25/tcp
ufw allow 587/tcp
ufw allow 465/tcp
ufw allow 80/tcp
ufw allow 443/tcp
ufw --force enable
ufw status verbose
```

Porta 25 é a saída para outros servidores. Muitos provedores bloqueiam por padrão: abra um ticket pedindo o desbloqueio do SMTP outbound antes de seguir.

## 3. Instalação

```bash
DEBIAN_FRONTEND=noninteractive apt install -y \
  postfix dovecot-core dovecot-imapd mailutils opendkim opendkim-tools certbot swaks
```

Se o debconf perguntar: `Internet Site`, system mail name = `seudominio.com`. Para reinstalar com respostas limpas:

```bash
debconf-set-selections <<EOF
postfix postfix/main_mailer_type select Internet Site
postfix postfix/mailname string $DOMAIN
EOF
DEBIAN_FRONTEND=noninteractive dpkg-reconfigure -f noninteractive postfix
```

## 4. Certificado TLS

```bash
certbot certonly --standalone --preferred-challenges http \
  -d "$MAIL_HOST" --agree-tos -m "postmaster@$DOMAIN" -n

mkdir -p /etc/letsencrypt/renewal-hooks/post
cat > /etc/letsencrypt/renewal-hooks/post/reload-postfix.sh <<'EOF'
#!/bin/sh
systemctl reload postfix
systemctl reload dovecot
EOF
chmod 755 /etc/letsencrypt/renewal-hooks/post/reload-postfix.sh

certbot renew --dry-run
```

## 5. Usuário de envio

```bash
useradd -m -s /usr/sbin/nologin mailer
passwd mailer
```

A senha digitada aqui vai para `SMTP_PASSWORD` no script Python.

## 6. Dovecot SASL

```bash
cat > /etc/dovecot/conf.d/99-postfix-sasl.conf <<'EOF'
auth_mechanisms = plain login
disable_plaintext_auth = yes

service auth {
  unix_listener /var/spool/postfix/private/auth {
    mode = 0660
    user = postfix
    group = postfix
  }
}
EOF

doveconf -n | grep -E 'auth_mechanisms|private/auth'
```

`disable_plaintext_auth = yes` permite LOGIN/PLAIN somente dentro de TLS — é o comportamento correto para 587 e 465.

## 7. Postfix — main.cf

```bash
cp /etc/postfix/main.cf /etc/postfix/main.cf.orig
cat >> /etc/postfix/main.cf <<EOF

# --- identidade ---
myhostname = $MAIL_HOST
mydomain = $DOMAIN
myorigin = \$mydomain
inet_interfaces = all
inet_protocols = ipv4
mydestination = \$myhostname, localhost.\$mydomain, localhost
mynetworks = 127.0.0.0/8 [::ffff:127.0.0.0]/104 [::1]/128
relay_domains =
smtpd_banner = \$myhostname ESMTP
message_size_limit = 26214400

# --- TLS ---
smtpd_tls_cert_file = /etc/letsencrypt/live/$MAIL_HOST/fullchain.pem
smtpd_tls_key_file = /etc/letsencrypt/live/$MAIL_HOST/privkey.pem
smtpd_tls_security_level = may
smtpd_tls_loglevel = 1
smtp_tls_security_level = may
smtp_tls_note_starttls_offer = yes

# --- autenticacao ---
smtpd_sasl_auth_enable = yes
smtpd_sasl_type = dovecot
smtpd_sasl_path = private/auth
smtpd_sasl_security_options = noanonymous
smtpd_sasl_local_domain = \$myhostname

# --- relay ---
smtpd_relay_restrictions = permit_mynetworks, permit_sasl_authenticated, defer_unauth_destination
smtpd_recipient_restrictions = permit_mynetworks, permit_sasl_authenticated, reject_unauth_destination

# --- DKIM ---
smtpd_milters = inet:127.0.0.1:8891
non_smtpd_milters = inet:127.0.0.1:8891
milter_default_action = accept
EOF

postfix check
```

## 8. Postfix — master.cf (submission e SMTPS)

```bash
cp /etc/postfix/master.cf /etc/postfix/master.cf.orig
cat >> /etc/postfix/master.cf <<'EOF'

# submission, STARTTLS obrigatorio
submission inet n       -       y       -       -       smtpd
  -o syslog_name=postfix/submission
  -o smtpd_tls_security_level=encrypt
  -o smtpd_sasl_auth_enable=yes
  -o smtpd_client_restrictions=permit_sasl_authenticated,reject
  -o smtpd_recipient_restrictions=permit_sasl_authenticated,reject

# smtps, TLS implicito na 465
smtps     inet  n       -       y       -       -       smtps
  -o syslog_name=postfix/smtps
  -o smtpd_tls_wrappermode=yes
  -o smtpd_sasl_auth_enable=yes
  -o smtpd_client_restrictions=permit_sasl_authenticated,reject
  -o smtpd_recipient_restrictions=permit_sasl_authenticated,reject
EOF

postfix check
```

Porta 25 fica apenas para entrega recebida: sem STARTTLS obrigatório e sem relay aberto.

## 9. DKIM

```bash
mkdir -p /etc/dkimkeys
cd /etc/dkimkeys
opendkim-genkey -t -s "$SEL" -d "$DOMAIN" -D /etc/dkimkeys
chown -R opendkim:opendkim /etc/dkimkeys
chmod 600 /etc/dkimkeys/$SEL.private

cat > /etc/opendkim.conf <<EOF
Syslog                  yes
UMask                   007
Mode                    sv
Domain                  $DOMAIN
Selector                $SEL
KeyFile                 /etc/dkimkeys/$SEL.private
Socket                  inet:127.0.0.1:8891
Canonicalization        relaxed/simple
SubDomains              no
AutoRestart             yes
Background              yes
EOF

cat /etc/dkimkeys/$SEL.txt
```

Copie o valor da chave `p=` mostrado por `cat` para um registro TXT:

```text
mail._domainkey  TXT  v=DKIM1; h=sha256; k=rsa; p=COPIE_O_VALOR_INTEGRAL_DE_/etc/dkimkeys/mail.txt
```

Se o painel separar a chave em vários pedaços, cole sem aspas e sem quebras dentro do valor.

## 10. Subir os serviços

```bash
systemctl enable --now postfix dovecot opendkim
systemctl restart opendkim
systemctl restart dovecot
systemctl restart postfix
systemctl status postfix dovecot opendkim --no-pager

ss -lntp | grep -E ':(25|587|465)\b'
```

## 11. Testes

```bash
# handshake e auth na mao
openssl s_client -connect "$MAIL_HOST:587" -starttls smtp -crlf -quiet
# EHLO mailtest
# AUTH LOGIN  -> base64 de mailer e da senha

# envio completo
swaks --to "teste@gmail.com" \
      --from "mailer@$DOMAIN" \
      --server "$MAIL_HOST:587" \
      --protocol ESMTP --tls \
      --auth-user "mailer" --auth-password "$SMTP_PASSWORD" \
      --header "Subject: teste SMTP $MAIL_HOST" \
      --body "SPF/DKIM/DMARC em verificacao."

# entrega e filas
tail -f /var/log/mail.log
mailq
```

Abra o email recebido e veja os headers: `spf=pass`, `dkim=pass`, `dmarc=pass`.

## 12. Ligar ao mass_mailer.py

```powershell
$env:SMTP_PASSWORD = 'senha_do_usuario_mailer'
python mass_mailer.py `
  --csv "leads.csv" `
  --from "mailer@seudominio.com" --from-name "Loja" `
  --subject 'Oferta para $name' `
  --body-file "body.txt" `
  --host "mail.seudominio.com" --port 587 --mode starttls `
  --user "mailer" `
  --workers 4 --rate 5 --batch-size 50
```

## Tabela de falhas

| Sintoma | Causa | Correção |
|---|---|---|
| `Connection timed out` na 25 | provedor bloqueia SMTP outbound | ticket de desbloqueio ou `relayhost` |
| `550 5.7.1 Relaying denied` | IP externo em `mynetworks` ou SASL falhou | conferir `smtpd_relay_restrictions` e `AUTH LOGIN` |
| `535 5.7.8 Authentication credentials invalid` | usuário/senha errados ou Dovecot socket ausente | `passwd mailer`, checar `/var/spool/postfix/private/auth` e `systemctl restart dovecot` |
| Gmail marca como spam | PTR/SPF/DKIM/DMARC faltando | publicar os quatro registros e reenviar |
| `dkim=fail` | chave publicada errada ou seletor divergente | conferir `Selector`, `KeyFile` e o TXT `mail._domainkey` |
| `certificate verify failed` | certificado vencido ou nome divergente | `certbot renew`, host igual a `$MAIL_HOST` |
| `queue frozen` / many deferred | DNS reverso ou destino recusando | `mailq`, `postqueue -p`, `tail /var/log/mail.log` |
| Entrega cai ao subir volume | reputação do IP novo | subir `--rate` devagar, começar em 2/s e aquecer o IP |

Se o provedor não liberar a porta 25, o caminho é manter o Postfix só como submission e usar `relayhost = [smtp.provedor.com]:587` com `smtp_sasl_auth_enable = yes` no `main.cf` — o DKIM ainda sai assinado pelo seu domínio.
