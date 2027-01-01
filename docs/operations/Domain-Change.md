# Domain Change Guide

How to change the production domain (e.g., `old.example.com` → `new.example.com`).

Traffic flow: `User → Cloudflare (public SSL) → nginx (origin SSL) → PHP-FPM`. Each domain needs its own Cloudflare origin certificate (that is what lets Cloudflare run in Full/strict mode instead of unencrypted "Flexible"). Production nginx vhosts are maintained in the private [`Catrobat/infrastructure`](https://github.com/Catrobat/infrastructure) repo; apply the nginx changes below there.

## Steps

### 1. Generate Cloudflare Origin Certificate for New Domain

1. Cloudflare Dashboard → select the new domain → **SSL/TLS → Origin Server → Create Certificate**
2. Let Cloudflare generate a new private key (don't reuse keys across domains)
3. Set hostnames: `*.newdomain.example, newdomain.example`
4. Copy the **certificate** (PEM) and **private key**

### 2. Install Certificate on Server

```bash
ssh user@host

# Save cert and key (use your actual filenames)
sudo nano /etc/ssl/cloudflare/newdomain-origin.pem   # paste certificate
sudo nano /etc/ssl/cloudflare/newdomain-origin.key   # paste private key

# Restrict key permissions
sudo chmod 600 /etc/ssl/cloudflare/newdomain-origin.key
```

### 3. Let the App Accept the New Domain

Do this before any nginx or DNS change: Catroweb answers 400 to a host that is not in `TRUSTED_HOSTS`.

1. Add the new host next to the old one in `.env.prod`: `TRUSTED_HOSTS='^old\.example\.com$,^new\.example\.com$'`. If `.env.prod.local` on the server sets the variable, change it there, because it wins.
2. Deploy **twice**. Env files are compiled into each release, so the second deploy makes the rollback target (the previous release) accept both hosts too.

### 4. Add the New Domain to nginx

Edit `/etc/nginx/sites-available/catroweb` and add a server block for the new domain. Leave the old domain's blocks as they are, so it keeps serving the app:

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name new.example.com;
    return 301 https://new.example.com$request_uri;
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    client_max_body_size 100M;

    ssl_certificate     /etc/ssl/cloudflare/newdomain-origin.pem;
    ssl_certificate_key /etc/ssl/cloudflare/newdomain-origin.key;
    ssl_protocols TLSv1.2 TLSv1.3;

    root /var/www/catroweb/current/public/;
    server_name new.example.com;

    # ... (existing location blocks)
}
```

### 5. Ensure sites-enabled Uses a Symlink

If `sites-enabled/catroweb` is a copy (not a symlink), changes to `sites-available` won't take effect:

```bash
# Check
ls -la /etc/nginx/sites-enabled/catroweb

# If it's a regular file (not a symlink), fix it:
sudo rm /etc/nginx/sites-enabled/catroweb
sudo ln -s /etc/nginx/sites-available/catroweb /etc/nginx/sites-enabled/catroweb
```

### 6. Test and Reload nginx

```bash
sudo nginx -t              # validate config syntax
sudo systemctl reload nginx
```

Then check on the server that the app accepts the new host, before any traffic is sent to it:

```bash
curl -sk -o /dev/null -w "%{http_code}\n" --resolve new.example.com:443:127.0.0.1 https://new.example.com/api/health
```

It must print `200`. A `400` means the running release does not accept the host yet (step 3).

### 7. Configure Cloudflare DNS

In Cloudflare Dashboard for the new domain:

1. Add an **A record**: `share` → server IP, **Proxied** (orange cloud)
2. SSL/TLS mode: **Full** or **Full (strict)**

### 8. Verify

```bash
# From any machine, check that nginx serves the correct origin cert:
echo | openssl s_client -connect YOUR_SERVER:443 -servername new.example.com 2>&1 | grep -E "NotBefore|subject="
```

Then visit `https://new.example.com` — should load the app.

### 9. Redirect the Old Domain

Once the new domain works, replace the old domain's blocks with a redirect, then test and reload nginx (step 6):

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name old.example.com;
    return 301 https://new.example.com$request_uri;
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    server_name old.example.com;

    ssl_certificate     /etc/ssl/cloudflare/olddomain-origin.pem;
    ssl_certificate_key /etc/ssl/cloudflare/olddomain-origin.key;
    ssl_protocols TLSv1.2 TLSv1.3;

    return 301 https://new.example.com$request_uri;
}
```

The old domain's SSL block still needs its original cert — Cloudflare connects via HTTPS before nginx can issue the redirect.

Visit `https://old.example.com/any/path` — should 301 redirect to `https://new.example.com/any/path`.

### 10. Update Application Config

After the redirect is live, update any app-level domain references (the first two in the same deploy, or its smoke test fails):

- `.env.prod` / `.env.prod.local`: any domain-bound values (e.g. drop the old host from `TRUSTED_HOSTS`)
- `default_uri` in `config/packages/prod/routing.php` and the `Host` header of the smoke test in `deploy.php`
- OAuth callback URLs at the providers
- Email templates referencing the old domain

## Rolling Back After the Change

`rollback` brings back a release with the env files compiled when it was deployed. The previous release accepts both hosts (step 3), but an older one may answer 400 to the new domain, which the old domain redirects to. In that case, set `TRUSTED_HOSTS` with both hosts in the shared `.env.prod.local`, run `bin/console dotenv:dump prod` in the live release and restart PHP-FPM.

## Troubleshooting

| Error           | Cause                                 | Fix                                                                                      |
| --------------- | ------------------------------------- | ---------------------------------------------------------------------------------------- |
| **526**         | Cloudflare can't validate origin cert | Check cert is for correct domain, key matches, nginx serves it (`openssl s_client` test) |
| **521**         | Cloudflare can't reach origin at all  | Check nginx is running, firewall allows 443, DNS points to correct IP                    |
| **525**         | SSL handshake failed                  | Check `ssl_protocols` includes TLSv1.2+, cert/key files are readable by nginx            |
| Old cert served | `sites-enabled` is a stale copy       | Replace with symlink (step 5), reload nginx                                              |
