# Wiki screenshots

Takes the screenshots for the wiki's [User Guide](https://github.com/Silicondust/HDHR-DVR-docker/wiki/User-Guide) from a running DVR Manager. A headless browser opens each page and dialog, and saves the shots the guide uses (the names match `images/user-guide/*.png` in the wiki).

- **Blurred:** device IDs, storage IDs, IP addresses, engine URLs, and the Diagnostics content. Show and episode names are not.
- **Nothing is changed:** dialogs are cancelled, and the delete confirmations are dismissed.
- **Not part of the image:** the Dockerfile doesn't copy `tools/`.

## What it needs

- The DVR Manager running with `DVRUI_ENABLE=full`, e.g. the local test container (`docker compose -f deploy/docker-compose.yml up -d --build`, UI on port 18080).
- An account with recording rules, recordings and something in the Upcoming 14 days. The script picks:
  - the first series card on Recordings, which needs at least 2 episodes;
  - the "World Sailing Cup" rule for the Edit dialog, or the first rule if there isn't one;
  - the "Super League" search and "FA Women's Super League" for the sports rule.

  Change these in `shots.py` if the guide data has moved on.
- For the Tuner page shot, one or more tuners in use (watch or record something) before it runs. Give it a few seconds to wait for one, as below.
- Docker. The Playwright image runs the browser, so nothing is installed on the host.

## Take the screenshots

From the repo root, with the output in `out/` (any folder outside the repo is fine):

```sh
mkdir -p out/guide
docker run --rm --network host --ipc=host \
  -v "$PWD/tools/wiki-screenshots:/work" -v "$PWD/out:/out" \
  mcr.microsoft.com/playwright/python:v1.49.1-noble \
  sh -c 'pip install -q playwright==1.49.1 && python /work/shots.py http://localhost:18080/ 60'
```

`60` is how many seconds to wait for a tuner to be in use (0, or leave it out, to not wait). The shots land in `out/guide/`.

On Windows (Git Bash), prefix the command with `MSYS_NO_PATHCONV=1` and use `$(cygpath -w "$PWD/...")` for the two `-v` paths.

Look at every shot before using it. Check nothing personal is readable, and that each crop shows what the guide's text describes.

## Preview the guide

Clone the wiki (`git clone https://github.com/Silicondust/HDHR-DVR-docker.wiki.git`), copy the new shots into its `images/user-guide/`, edit `User-Guide.md`, then render a local preview:

```sh
docker run --rm -v "$PWD/tools/wiki-screenshots:/work" -v "<wiki clone>:/wiki:ro" -v "$PWD/out:/out" \
  mcr.microsoft.com/playwright/python:v1.49.1-noble \
  sh -c 'pip install -q markdown==3.7 && python /work/preview.py'
```

Open `out/User-Guide-preview.html` next to a `wiki/` folder holding the clone (the preview loads the images from `wiki/images/user-guide/`). Then commit and push the wiki clone.
