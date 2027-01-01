FROM python:3.12-slim

ENV HF_HOME=/home/app/.cache/huggingface
ENV PYTHONDONTWRITEBYTECODE=1
ENV PIP_NO_CACHE_DIR=1

RUN useradd --create-home --shell /usr/sbin/nologin app

WORKDIR /app

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

# NudeNet's 640m detector (the package ships only the small 320n model), pinned by checksum. The release's
# github.com download link redirects anonymous requests to the login page; the API asset URL serves the file.
RUN python -c "import urllib.request as u; \
r = u.urlopen(u.Request('https://api.github.com/repos/notAI-tech/NudeNet/releases/assets/176832019', \
  headers={'Accept': 'application/octet-stream'}), timeout=300); open('640m.onnx', 'wb').write(r.read())" \
  && echo "04fe3d77980780c1f8297dc6d7f942fd5b3abe6942a188f742a85241e4f634eb  640m.onnx" | sha256sum -c -

COPY app.py flatten.py test_flatten.py ./
RUN python test_flatten.py && rm test_flatten.py

# Download model at build time into the non-root user's HF cache.
# Anonymous huggingface.co requests get rate limited (HTTP 429) on shared CI runners,
# which fails the build for reasons that have nothing to do with the change under test.
# Retry with a growing backoff; the final call verifies the model really is cached.
RUN mkdir -p "$HF_HOME" \
  && for attempt in 1 2 3 4 5; do \
       python -c "from transformers import pipeline; pipeline('image-classification', model='Falconsai/nsfw_image_detection')" && break; \
       if [ "$attempt" -eq 5 ]; then break; fi; \
       echo "Model download failed (attempt $attempt/5), retrying in $((attempt * 20))s"; \
       sleep "$((attempt * 20))"; \
     done \
  && python -c "from transformers import pipeline; pipeline('image-classification', model='Falconsai/nsfw_image_detection')" \
  && chown -R app:app /home/app

USER app

EXPOSE 5000

CMD ["gunicorn", "-w", "1", "-b", "0.0.0.0:5000", "--timeout", "30", "app:app"]
