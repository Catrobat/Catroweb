# Media library files

Media admins (`ROLE_MEDIA_ADMIN`) upload images and sounds through the API (`POST /api/media/assets`) or the Sonata admin (`/admin/media-library/asset`). The files land in `public/resources/media/<id>.<extension>`, their thumbnails in `public/resources/media/thumbs/`, and the web server serves both as static files (`Access-Control-Allow-Origin: *`, so the player can load them as web looks).

## Uploads

- Both paths run `MediaLibraryRequestValidator::validateFile()`: the sniffed MIME type must be in `EXTENSIONS`, and the file at most 10 MB. The stored extension comes from that MIME type, never from the client's file name.
- Thumbnails: ImageMagick decodes a raster file only as the format its extension names (`RasterImage`), so a text, MVG or other file renamed to `.png` gets no thumbnail. An SVG is rendered by `rsvg-convert` from stdin, as the Scratch converter renders costumes, never by ImageMagick's own SVG/MVG/MSL coders; its thumbnail is a PNG, `thumbs/<id>.png`. A file that can't be rendered gets no thumbnail, and the asset stays usable.
- SVG assets uploaded before #8322 had their thumbnail written by ImageMagick as `thumbs/<id>.svg` and show no thumbnail. Run `bin/console catro:backfill:media-library-thumbnails` once after the deploy: it renders their PNG thumbnails with variants and removes the old ones (`--dry-run` counts them), then makes the missing variants of the other thumbnails. It is idempotent. `--limit N` stops after N rendered SVG thumbnails, and what is left of it goes to the variants of the other thumbnails. An SVG that `rsvg-convert` can't render is reported and tried again by every run; it doesn't count toward `--limit`, and it makes the command exit with a failure each time, so don't put the command in a cron job without fixing or deleting such an asset first.
- The featured banner and example project forms accept only the raster types `RasterImage` reads (`RasterImage::MIME_TYPES`, at most `RasterImage::MAX_PIXELS`); anything else is a field error.

## Web server

An SVG can carry script. Opened directly from the site's origin it would run there, so SVGs under `/resources/media/` are sent with the sandbox CSP that `ProtectedProjectFiles::SVG_CSP` sends for project files:

```nginx
location ^~ /resources/media/ {
    try_files $uri =404;
    expires 1y;
    add_header Access-Control-Allow-Origin "*";
    add_header X-Content-Type-Options "nosniff";

    # add_header here replaces the outer ones, so they are repeated.
    location ~* \.svgz?$ {
        try_files $uri =404;
        expires 1y;
        add_header Access-Control-Allow-Origin "*";
        add_header X-Content-Type-Options "nosniff";
        add_header Content-Security-Policy "sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src data:" always;
    }
}
```

The CSP doesn't change how an SVG shows in an `<img>` or as a web look. The download API (`GET /api/media/assets/{id}/download`) sends SVGs as attachments with the same CSP.

`docker/nginx/catroweb.conf` has this block for the Docker dev and test images. The production vhost lives in the private [`Catrobat/infrastructure`](https://github.com/Catrobat/infrastructure) repo and needs the same block; it doesn't depend on the application release. Check it at the origin:

```bash
curl -sI https://<host>/resources/media/<id>.svg | grep -i content-security-policy
```
