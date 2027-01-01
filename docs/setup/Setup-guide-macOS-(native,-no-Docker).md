# Setup guide macOS (native, no Docker)

Docker is the recommended path ([Developer Quickstart](Developer-Quickstart.md)). This is the native alternative: Homebrew nginx + PHP-FPM, MariaDB, Node and Elasticsearch. Requires Xcode Command Line Tools and [Homebrew](https://brew.sh).

## 1. Packages

```bash
brew install git php@8.5 nginx composer nvm mariadb imagemagick pkg-config librsvg sox pngquant
echo 'export PATH="$(brew --prefix php@8.5)/bin:$(brew --prefix php@8.5)/sbin:$PATH"' >> ~/.zshrc   # or ~/.bash_profile for Bash
source ~/.zshrc
pecl install imagick           # PHP Imagick extension required by Catroweb
brew services stop php 2>/dev/null || true
brew services start php@8.5    # PHP-FPM on 127.0.0.1:9000
brew services start mariadb
nvm install node && corepack enable   # after adding nvm to ~/.zshrc as brew prints
```

```sql
-- mysql -u root
ALTER USER 'root'@'localhost' IDENTIFIED BY 'root';
FLUSH PRIVILEGES;
CREATE DATABASE catroweb_dev;
CREATE DATABASE catroweb_test;
```

## 2. nginx

The vhost is the one the Docker image uses, `docker/nginx/catroweb.conf`. It serves `/var/www/catroweb/public` (hence the symlink); the copy below only switches `listen` to 8080 (Homebrew nginx runs as your user and cannot bind port 80) and `fastcgi_pass` to Homebrew PHP-FPM on `127.0.0.1:9000`.

```bash
cd /path/to/Catroweb
sudo mkdir -p /var/www && sudo ln -s "$(pwd)" /var/www/catroweb
sed -e 's/listen 80 /listen 8080 /' -e 's|unix:/run/php/php8.5-fpm.sock|127.0.0.1:9000|' \
  docker/nginx/catroweb.conf > "$(brew --prefix)/etc/nginx/servers/catroweb.conf"
sudo sh -c 'echo "127.0.0.1 catroweb" >> /etc/hosts'
nginx -t && brew services start nginx
```

## 3. Elasticsearch 9 (archive)

```bash
ARCH=$([ "$(uname -m)" = arm64 ] && echo aarch64 || echo x86_64)
V=9.4.2
cd ~/Downloads
curl -L -O https://artifacts.elastic.co/downloads/elasticsearch/elasticsearch-$V-darwin-$ARCH.tar.gz
tar -xzf elasticsearch-$V-darwin-$ARCH.tar.gz
sudo mkdir -p /usr/local/elasticsearch && sudo mv elasticsearch-$V /usr/local/elasticsearch/elasticsearch-9
```

Add to `config/elasticsearch.yml` (ES 9 enables TLS/auth by default; Catroweb expects plain `http://localhost:9200/`):

```yaml
network.host: 127.0.0.1
http.port: 9200
xpack.security.enabled: false
```

Start with `/usr/local/elasticsearch/elasticsearch-9/bin/elasticsearch`; check with `curl -s http://localhost:9200`.

## 4. Catroweb

```bash
composer install && yarn install
sh ./docker/app/init-jwt-config.sh
php bin/console catrobat:reset --hard
yarn dev
```

Open <http://catroweb:8080>.

## Troubleshooting

- **502 Bad Gateway**: PHP-FPM is not running (`brew services list`) or does not listen on `127.0.0.1:9000`.
- **"Address already in use"**: `sudo lsof -nP -iTCP:8080 -sTCP:LISTEN`.
- **ES "Unknown error:52"**: security is still enabled; set `xpack.security.enabled: false`.
