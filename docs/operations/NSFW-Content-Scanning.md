# NSFW Content Scanning

Images are scanned by a self-hosted model ([Falconsai/nsfw_image_detection](https://huggingface.co/Falconsai/nsfw_image_detection)) in the `docker/nsfw-scanner/` Flask service. `ContentSafetyScanner` posts the image bytes to `/scan`; a score at or above `CONTENT_SAFETY_THRESHOLD` (default 0.7) counts as unsafe.

- Profile pictures: `UserRequestValidator` rejects the upload with 422.
- Project screenshots and look images, studio covers: scanned on the `default` worker after the upload against the stricter `CONTENT_SAFETY_CONTENT_THRESHOLD`; flagged images queue the content for admin review or hide it, see [Image scans](./Content-Moderation.md#image-scans).

## Second opinion (NudeNet)

On its own the classifier scores drawn game art, anime fan art and cartoon screenshots as high as real nudity: in one month 33 of 34 reviewed automatic reports were false alarms, and their scores did not separate them from the one real case, so no threshold can. The scanner therefore also runs [NudeNet](https://github.com/notAI-tech/NudeNet) (detector model `640m`, a YOLO model that finds exposed body parts) on every image the classifier scores at or above `NSFW_CONFIRM_FLOOR` (scanner env, default 0.9: the lowest threshold the app uses, the production avatar threshold). Below the floor it does not run, so ordinary images cost nothing extra.

`/scan` returns `exposed_score`: the highest score of a detection of class `FEMALE_BREAST_EXPOSED`, `FEMALE_GENITALIA_EXPOSED`, `MALE_GENITALIA_EXPOSED`, `ANUS_EXPOSED` or `BUTTOCKS_EXPOSED` (NudeNet reports detections from 0.2 on; 0 when there is none). It is `null` when NudeNet did not run (below the floor) or failed.

Project and studio images are flagged only when both agree: the classifier at or above `CONTENT_SAFETY_CONTENT_THRESHOLD` and `exposed_score` at or above `CONTENT_SAFETY_CONFIRM_THRESHOLD` (0.25). An image the classifier flags but NudeNet does not confirm is not reported; `ScanContentImagesHandler` logs it at info level (`not confirmed`, with both scores and the content id) so the rule can be checked later. Without an `exposed_score` (older scanner, NudeNet error) the classifier decides alone, as before. Profile pictures ignore `exposed_score`: they are rejected at upload by the classifier alone, and the user can pick another picture.

Offline on the reviewed reports, a cut-off of 0.25 cleared 32 of the 33 false alarms and kept the real case (it scored 0.486). **Known weakness:** the cut-off rests on a single real case, and NudeNet is trained on photos and seems weak on drawn content, so drawn nudity may now go unreported. Check the `not confirmed` log lines and moderator reports, and lower the cut-off (or set it to 0 to switch the second opinion off) if real cases slip through.

The scanner composites transparent images (alpha, palette transparency) onto white before classifying: `convert("RGB")` alone turns transparent pixels black, and a sprite cut out on black scored as nudity (0.99; 0.53 on white). `python3 docker/nsfw-scanner/test_flatten.py` checks it (Pillow only).

**Fail-open by design:** if the scanner is down or times out (5 s), the upload goes through, nothing is hidden and `Content safety scanner unavailable` is logged, so the scanner can't take down uploads. The scan is made up for once the scanner is back, see [Scanner down](./Content-Moderation.md#scanner-down).

## Configuration

| Variable                           | Default                    | Notes                                                 |
| ---------------------------------- | -------------------------- | ----------------------------------------------------- |
| `CONTENT_SAFETY_URL`               | `http://nsfw-scanner:5000` | prod: `http://127.0.0.1:5000`, set in `.env.prod`     |
| `CONTENT_SAFETY_ENABLED`           | `true`                     | `false` in `.env.test`                                |
| `CONTENT_SAFETY_THRESHOLD`         | `0.7`                      | Avatars (prod 0.9): rejected at this score            |
| `CONTENT_SAFETY_CONTENT_THRESHOLD` | `0.97`                     | Project/studio images: flagged at this score          |
| `CONTENT_SAFETY_HIDE_THRESHOLD`    | `0.995`                    | One flagged image this sure hides the content         |
| `CONTENT_SAFETY_HIDE_MIN_IMAGES`   | `2`                        | This many different flagged looks hide the content    |
| `CONTENT_SAFETY_CONFIRM_THRESHOLD` | `0.25`                     | NudeNet `exposed_score` a flagged image needs; 0: off |
| `NSFW_CONFIRM_FLOOR` (scanner)     | `0.9`                      | Classifier score from which the scanner runs NudeNet  |

Dev: the scanner starts with `docker/docker-compose.dev.yaml` on port 5050 (`curl http://localhost:5050/health`). The first build downloads the ~500 MB classifier and the ~100 MB NudeNet model (pinned by SHA-256 in the `Dockerfile`; the build fails if the file changes).

## Production

One-time prerequisites (as root):

```bash
mkdir -p /opt/nsfw-scanner && chown -R deploy:deploy /opt/nsfw-scanner
usermod -aG docker deploy
```

After that, the `restart:nsfw-scanner` task (at the end of every deploy, after the new release is live) in `deploy.php` rsyncs `docker/nsfw-scanner/` to `/opt/nsfw-scanner/` and rebuilds the container only when the sources changed. Manual restart: `cd /opt/nsfw-scanner && docker compose -f docker-compose.prod.yaml up -d --build`.

Check it:

```bash
curl http://127.0.0.1:5000/health          # {"status": "ok"}
curl -s -X POST http://127.0.0.1:5000/scan --data-binary @image.jpg -H 'Content-Type: application/octet-stream'
docker logs nsfw-scanner --tail 50 -f
```

Needs ~2–3 GB RAM (both models in memory, `mem_limit: 4g`) and ~2 GB disk; ~50 ms per image on CPU, plus the NudeNet run for images at or above the floor. If it won't start, check free memory first.

Rebuild after changing `docker/nsfw-scanner/`: deploy does it; by hand `cd /opt/nsfw-scanner && docker compose -f docker-compose.prod.yaml up -d --build`. App and scanner can be updated in either order: the app reads `exposed_score` only when the scanner sends it.
